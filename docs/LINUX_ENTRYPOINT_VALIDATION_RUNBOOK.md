# Vertix ERP — Isolated Linux & Docker Entrypoint Validation Procedure

**Purpose:** Reproducible, non-production Linux validation harness for [docker/entrypoint.sh](file:///V:/Projects/docker/entrypoint.sh) and [Dockerfile](file:///V:/Projects/Dockerfile). Execute this on any Linux Docker host or CI runner (e.g., Ubuntu 22.04/24.04 with Docker Engine) where bash and Docker are available.

> **Safety Rule:** Run strictly in disposable temporary directories or isolated containers with local throwaway SQLite (`DB_CONNECTION=sqlite`) — never mount or connect production `saas_erp` or production `storage/app/public`.

---

## 1. Isolated Docker Image Build & Container Boot Check (No Deploy)

```bash
#!/usr/bin/env bash
set -euo pipefail

# Build local rehearsal image only (ensure .dockerignore / workspace contains no live secrets)
docker build -t vertix-erp:entrypoint-test .

# Verify container boots Apache cleanly when public storage has ONLY logos/temp/.gitignore
TMP_VOL="$(mktemp -d)"
trap 'docker rm -f vertix-erp-boot-check >/dev/null 2>&1 || true; rm -rf "${TMP_VOL}"' EXIT

mkdir -p "${TMP_VOL}/storage_public/logos" "${TMP_VOL}/storage_public/livewire-tmp"
touch "${TMP_VOL}/storage_public/.gitignore" \
      "${TMP_VOL}/storage_public/logos/brand.png" \
      "${TMP_VOL}/storage_public/livewire-tmp/upload.tmp"

docker run -d --name vertix-erp-boot-check \
  -p 127.0.0.1:18080:80 \
  -e APP_ENV=local \
  -e APP_DEBUG=false \
  -e APP_KEY="base64:$(openssl rand -base64 32)" \
  -e DB_CONNECTION=sqlite \
  -e DB_DATABASE=/var/www/html/database/database.sqlite \
  -e PORT=80 \
  -v "${TMP_VOL}/storage_public:/var/www/html/storage/app/public" \
  vertix-erp:entrypoint-test

sleep 8
docker exec vertix-erp-boot-check php artisan --version
docker exec vertix-erp-boot-check ls -ld /var/www/html/public/storage /var/www/html/storage/app/private
curl -s -o /dev/null -w "HTTP_UP=%{http_code}\n" http://127.0.0.1:18080/up
```

**Expected container boot verification:**
- `php artisan --version` outputs `Laravel Framework 13.46.0` (or active locked release).
- `/var/www/html/public/storage` is a symlink (`l... -> /var/www/html/storage/app/public`).
- `/var/www/html/storage/app/private` exists and is writable by `www-data`.
- `GET /up` returns `HTTP_UP=200`.

---

## 2. Six Entrypoint Scenarios + Exclusion Matrix (Disposable Sandbox Harness)

This harness extracts Section 6 of `docker/entrypoint.sh` verbatim (replacing only the `/var/www/html` base prefix with a disposable `$SANDBOX` path) and validates all **6 storage guard scenarios** plus **exclusions** (`logos/`, `livewire-tmp/`, `.gitignore`, `.DS_Store`, `Thumbs.db`) without touching any real storage or database.

```bash
#!/usr/bin/env bash
set -euo pipefail

REPO_ENTRYPOINT="${1:-./docker/entrypoint.sh}"
SANDBOX_ROOT="$(mktemp -d)"
trap 'rm -rf "${SANDBOX_ROOT}"' EXIT

mkdir -p "${SANDBOX_ROOT}/bin"
cat > "${SANDBOX_ROOT}/bin/php" <<'STUBEOF'
#!/usr/bin/env bash
if [[ "$*" == *"storage:link"* ]]; then
  ln -sfn "${SANDBOX_PUBLIC_STORAGE_DIR}" "${SANDBOX_PUBLIC_SYMLINK}"
  exit 0
fi
exit 0
STUBEOF
chmod +x "${SANDBOX_ROOT}/bin/php"

PASS=0
FAIL=0

run_case() {
  local case_name="$1"
  local setup_fn="$2"
  local expected_rc="$3"
  local check_fn="$4"

  local sandbox="${SANDBOX_ROOT}/${case_name}"
  mkdir -p "${sandbox}/storage/app/public" "${sandbox}/public"

  # Prepare case filesystem state
  "${setup_fn}" "${sandbox}"

  # Extract lines 75-118 (Section 6 guard) of docker/entrypoint.sh verbatim and scope paths to $sandbox
  local guard_script="${sandbox}/run_guard.sh"
  {
    echo '#!/usr/bin/env bash'
    echo 'set -e'
    sed -n '75,118p' "${REPO_ENTRYPOINT}" \
      | sed "s#/var/www/html#${sandbox}#g"
  } > "${guard_script}"
  chmod +x "${guard_script}"

  local out_log="${sandbox}/stdout_stderr.log"
  set +e
  PATH="${SANDBOX_ROOT}/bin:${PATH}" \
    SANDBOX_PUBLIC_STORAGE_DIR="${sandbox}/storage/app/public" \
    SANDBOX_PUBLIC_SYMLINK="${sandbox}/public/storage" \
    "${guard_script}" >"${out_log}" 2>&1
  local actual_rc=$?
  set -e

  if [[ "${actual_rc}" -ne "${expected_rc}" ]]; then
    echo "[FAIL] ${case_name}: expected exit=${expected_rc}, got exit=${actual_rc}"
    cat "${out_log}"
    FAIL=$((FAIL + 1))
    return
  fi

  if "${check_fn}" "${sandbox}" "${out_log}"; then
    echo "[PASS] ${case_name} (exit=${actual_rc})"
    PASS=$((PASS + 1))
  else
    echo "[FAIL] ${case_name}: post-condition assertion failed"
    cat "${out_log}"
    FAIL=$((FAIL + 1))
  fi
}

# --- Setup Functions ---
setup_case_1_clean() {
  local s="$1"
  mkdir -p "${s}/storage/app/public/logos" "${s}/storage/app/public/livewire-tmp"
  touch "${s}/storage/app/public/.gitignore" \
        "${s}/storage/app/public/.DS_Store" \
        "${s}/storage/app/public/Thumbs.db" \
        "${s}/storage/app/public/logos/tenant.png" \
        "${s}/storage/app/public/livewire-tmp/chunk.tmp"
}

setup_case_2_confidential_no_link() {
  local s="$1"
  mkdir -p "${s}/storage/app/public/documents/1" "${s}/storage/app/public/logos"
  echo "CONFIDENTIAL" > "${s}/storage/app/public/documents/1/invoice.pdf"
  touch "${s}/storage/app/public/logos/tenant.png"
}

setup_case_3_clean_existing_symlink() {
  local s="$1"
  setup_case_1_clean "${s}"
  ln -s "${s}/storage/app/public" "${s}/public/storage"
}

setup_case_4_confidential_existing_symlink() {
  local s="$1"
  setup_case_2_confidential_no_link "${s}"
  ln -s "${s}/storage/app/public" "${s}/public/storage"
}

setup_case_5_unexpected_dir() {
  local s="$1"
  setup_case_1_clean "${s}"
  mkdir -p "${s}/public/storage"
  echo "keep-me" > "${s}/public/storage/unrelated.txt"
}

setup_case_6_unexpected_file() {
  local s="$1"
  setup_case_1_clean "${s}"
  echo "unrelated-data" > "${s}/public/storage"
}

# --- Assertion Functions ---
assert_symlink_exists() {
  [[ -L "$1/public/storage" ]]
}

assert_no_symlink_and_refused_log() {
  [[ ! -e "$1/public/storage" && ! -L "$1/public/storage" ]] && grep -q "Refusing to create public/storage symlink" "$2"
}

assert_symlink_removed_and_refused_log() {
  [[ ! -e "$1/public/storage" && ! -L "$1/public/storage" ]] \
    && grep -q "Removing existing public/storage symlink" "$2"
}

assert_dir_preserved() {
  [[ -d "$1/public/storage" && ! -L "$1/public/storage" ]] \
    && [[ "$(cat "$1/public/storage/unrelated.txt")" == "keep-me" ]] \
    && grep -q "unexpected non-empty directory" "$2"
}

assert_file_preserved() {
  [[ -f "$1/public/storage" && ! -L "$1/public/storage" ]] \
    && [[ "$(cat "$1/public/storage")" == "unrelated-data" ]] \
    && grep -q "unexpected non-symlink file" "$2"
}

run_case "case1_clean_exclusions_creates_symlink"       setup_case_1_clean                 0 assert_symlink_exists
run_case "case2_confidential_files_blocks_symlink"      setup_case_2_confidential_no_link  0 assert_no_symlink_and_refused_log
run_case "case3_clean_existing_symlink_preserved"       setup_case_3_clean_existing_symlink 0 assert_symlink_exists
run_case "case4_confidential_existing_symlink_removed"  setup_case_4_confidential_existing_symlink 0 assert_symlink_removed_and_refused_log
run_case "case5_existing_directory_fails_closed"        setup_case_5_unexpected_dir        1 assert_dir_preserved
run_case "case6_existing_regular_file_fails_closed"     setup_case_6_unexpected_file       1 assert_file_preserved

echo "Summary: PASS=${PASS} FAIL=${FAIL}"
[[ "${FAIL}" -eq 0 ]]
```

---

## 3. Live Container Confidential Reachability Check

Inside a Linux container where synthetic `storage/app/public/documents/1/secret.pdf` exists:

```bash
# Start container mounting synthetic confidential test directory (never real storage!)
# Entrypoint unlinks/refuses public/storage; confirm Apache + Laravel return 403 or 404 (never 200)
curl -I -s -o /dev/null -w "DIRECT_CONFIDENTIAL_HTTP=%{http_code}\n" \
  http://127.0.0.1:18080/storage/documents/1/secret.pdf
# Expected: DIRECT_CONFIDENTIAL_HTTP=403 (Laravel signed local route denial) or 404
```

---

## 4. Docker Build-Context Exclusion Test (`.dockerignore`)

Execute on a Linux host with Docker Engine to verify `.dockerignore` prevents confidential files in `storage/app/public/documents/**`, `storage/app/public/shipments_lr/**`, `storage/app/public/livewire-tmp/**`, and `storage/app/private/**` from entering image layers while preserving logos and runtime `.gitignore` files:

```bash
#!/usr/bin/env bash
set -euo pipefail

CTX_TMP="$(mktemp -d)"
trap 'docker rmi -f vertix-erp:context-test >/dev/null 2>&1 || true; rm -rf "${CTX_TMP}"' EXIT

# Copy clean project tree into disposable directory and add SYNTHETIC confidential files
cp -a . "${CTX_TMP}/repo"
cd "${CTX_TMP}/repo"

mkdir -p storage/app/public/documents/999 storage/app/public/shipments_lr/999 storage/app/public/livewire-tmp storage/app/public/logos storage/app/private/documents/999
echo "SYNTHETIC_DOC" > storage/app/public/documents/999/synthetic_secret.pdf
echo "SYNTHETIC_LR" > storage/app/public/shipments_lr/999/synthetic_lr.pdf
echo "SYNTHETIC_TMP" > storage/app/public/livewire-tmp/synthetic.tmp
echo "SYNTHETIC_PRIV" > storage/app/private/documents/999/synthetic_priv.pdf
echo "SYNTHETIC_LOGO" > storage/app/public/logos/synthetic_logo.png
touch storage/app/private/.gitignore storage/app/public/.gitignore

docker build -t vertix-erp:context-test .

# Verify synthetic confidential files are ABSENT inside built image layers
for forbidden in \
  /var/www/html/storage/app/public/documents/999/synthetic_secret.pdf \
  /var/www/html/storage/app/public/shipments_lr/999/synthetic_lr.pdf \
  /var/www/html/storage/app/public/livewire-tmp/synthetic.tmp \
  /var/www/html/storage/app/private/documents/999/synthetic_priv.pdf; do
  if docker run --rm --entrypoint "" vertix-erp:context-test test -e "${forbidden}"; then
    echo "FAIL: confidential path entered image: ${forbidden}" >&2
    exit 1
  fi
done

# Verify logos and runtime .gitignore structure ARE present
docker run --rm --entrypoint "" vertix-erp:context-test test -f /var/www/html/storage/app/public/logos/synthetic_logo.png
docker run --rm --entrypoint "" vertix-erp:context-test test -f /var/www/html/storage/app/private/.gitignore
echo "PASS: .dockerignore excluded all synthetic confidential paths while preserving logos and storage structure."
```
