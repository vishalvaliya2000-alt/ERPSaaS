#!/usr/bin/env bash
# Repeatable Live Staging Validation Smoke Test (Secret-Free Template)
# Exercises HTTP ingress, TLS/redirect, staging access gate, storage exposure controls, and public route safety.
#
# Required env vars:
#   STAGING_BASE_URL       e.g. https://staging.example.invalid
# Optional env vars:
#   STAGING_HTTP_URL       e.g. http://staging.example.invalid (to verify 301/308 redirect to HTTPS)
#   STAGING_BASIC_AUTH     e.g. operator:password (for nginx auth_basic gate; pass via env, never commit)
#   SAMPLE_TENANT_ID       e.g. 1 (defaults to 1 for /tenants/{id}/logo smoke probe)
#   KNOWN_DOC_REL_PATH     e.g. documents/1/sample.pdf (to assert /storage/<path> returns 403/404)
#   KNOWN_LR_REL_PATH      e.g. shipments_lr/1/sample.pdf (to assert /storage/<path> returns 403/404)
set -euo pipefail

: "${STAGING_BASE_URL:?Set STAGING_BASE_URL (e.g. https://staging.example.invalid)}"
STAGING_BASE_URL="${STAGING_BASE_URL%/}"
SAMPLE_TENANT_ID="${SAMPLE_TENANT_ID:-1}"
KNOWN_DOC_REL_PATH="${KNOWN_DOC_REL_PATH:-documents/${SAMPLE_TENANT_ID}/probe.pdf}"
KNOWN_LR_REL_PATH="${KNOWN_LR_REL_PATH:-shipments_lr/${SAMPLE_TENANT_ID}/probe.pdf}"

AUTH_ARGS=()
if [[ -n "${STAGING_BASIC_AUTH:-}" ]]; then
    AUTH_ARGS=(-u "${STAGING_BASIC_AUTH}")
fi

fail() {
    echo "FAIL: $1" >&2
    exit 1
}

check_status() {
    local label="$1"
    local method="$2"
    local url="$3"
    local expected_regex="$4"
    shift 4

    local status
    status="$(curl -sS -o /dev/null -w '%{http_code}' -X "${method}" "$@" "${url}")"
    if [[ ! "${status}" =~ ${expected_regex} ]]; then
        fail "${label} returned HTTP ${status} for ${url} (expected /${expected_regex}/)"
    fi
    echo "PASS [${status}]: ${label} (${url})"
}

echo "=== Vertix ERP Live Staging Smoke Validation ==="

# 1. Health check endpoint (/up) must respond 200
check_status "Health endpoint (/up)" GET "${STAGING_BASE_URL}/up" '^200$'

# 2. HTTP -> HTTPS redirect when STAGING_HTTP_URL provided
if [[ -n "${STAGING_HTTP_URL:-}" ]]; then
    check_status "HTTP to HTTPS redirect" GET "${STAGING_HTTP_URL%/}/login" '^(301|308)$'
fi

# 3. Unauthenticated staging gate check (when Basic Auth is enabled)
if [[ -n "${STAGING_BASIC_AUTH:-}" ]]; then
    check_status "Staging access gate blocks unauthenticated access" GET "${STAGING_BASE_URL}/login" '^401$'
fi

# 4. Login screen reachable with CSRF token and no stack trace leakage
LOGIN_BODY="$(curl -fsS "${AUTH_ARGS[@]}" "${STAGING_BASE_URL}/login")"
if ! printf '%s' "${LOGIN_BODY}" | grep -q '_token'; then
    fail "Login page missing CSRF _token input"
fi
if printf '%s' "${LOGIN_BODY}" | grep -qiE 'Whoops!|Ignition|SQLSTATE\[|APP_KEY'; then
    fail "Login page leaked debug or exception internals"
fi
echo "PASS [200]: Login page renders cleanly with CSRF token and no debug leakage"

# 5. Unauthenticated protected ERP routes must redirect cleanly to /login (302)
for protected_path in /dashboard /customers /invoices /shipments /users; do
    check_status "Protected route (${protected_path}) requires auth" GET "${STAGING_BASE_URL}${protected_path}" '^302$' "${AUTH_ARGS[@]}"
done

# 6. Confidential storage paths must NEVER be publicly served via /storage/...
check_status "Public /storage/documents blocked" GET "${STAGING_BASE_URL}/storage/${KNOWN_DOC_REL_PATH}" '^(403|404)$' "${AUTH_ARGS[@]}"
check_status "Public /storage/shipments_lr blocked" GET "${STAGING_BASE_URL}/storage/${KNOWN_LR_REL_PATH}" '^(403|404)$' "${AUTH_ARGS[@]}"

# 7. App-mediated tenant logo endpoint check (200 if logo exists, 404 if tenant has no logo — never 500)
check_status "Tenant logo delivery endpoint non-500" GET "${STAGING_BASE_URL}/tenants/${SAMPLE_TENANT_ID}/logo" '^(200|404)$' "${AUTH_ARGS[@]}"

# 8. Security headers & no-index enforcement on staging
HEADERS="$(curl -sSI "${AUTH_ARGS[@]}" "${STAGING_BASE_URL}/login")"
if printf '%s' "${HEADERS}" | grep -qi '^x-robots-tag:.*noindex'; then
    echo "PASS: X-Robots-Tag noindex header present"
else
    echo "WARN: X-Robots-Tag noindex header not detected on ${STAGING_BASE_URL}/login"
fi

echo "=== Automated HTTP Surface Smoke Checks Completed ==="
echo "Next: Sign in interactively as OWNER, ACCOUNTS, SALES, DISPATCH, and VIEWER users in a browser to complete authenticated workflow QA."
