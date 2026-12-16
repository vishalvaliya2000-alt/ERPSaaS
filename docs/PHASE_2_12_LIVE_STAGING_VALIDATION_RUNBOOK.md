# Phase 2.12 — Live Staging Validation & Pre-Cutover Runbook

Execute this sequence only after external staging infrastructure, isolated staging MySQL 8.4, and staging Backblaze B2 credentials are provisioned per [PHASE_2_12_EXTERNAL_DEPENDENCIES_AND_ACCESS.md](PHASE_2_12_EXTERNAL_DEPENDENCIES_AND_ACCESS.md). Never run these commands against production `saas_erp` or production B2 buckets.

---

## Step 1 — Provision Isolated Staging Host & `.env.staging`

1. On the staging Linux host (Docker + Docker Compose v2 + Nginx + Certbot + `age` + AWS CLI/rclone), check out branch `security/critical-remediation` (clean worktree).
2. Create secret-bearing `.env.staging` (`chmod 600`) from `.env.staging.example`:
   - Generate fresh staging `APP_KEY`: `php -r 'echo "base64:".base64_encode(random_bytes(32))."\n";'`
   - Set isolated `DB_DATABASE=saas_erp_staging`, dedicated staging `DB_USERNAME`, strong `DB_PASSWORD`, and `MYSQL_ROOT_PASSWORD`.
   - Set dedicated staging B2 bucket (`B2_BUCKET=vertix-erp-staging-private`) and staging-scoped B2 keys.
   - Set `APP_URL=https://<staging-domain>`, `FORCE_HTTPS=true`, `APP_DEBUG=false`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`, `RUN_DB_MIGRATIONS=false`.
   - Set `TRUSTED_PROXIES` strictly to the staging reverse-proxy CIDR/IP (never `*`).
3. Configure Nginx from `docker/nginx-staging.conf.example` with real Let's Encrypt certs and `/etc/nginx/.htpasswd_vertix_staging`. Confirm raw port `127.0.0.1:8088` is firewalled externally.

---

## Step 2 — Stage Sanitized Production Clone & Run Read-Only Preflight

1. Obtain an authorized encrypted production backup (`.sql.gz.age` + `backup.sha256`) created via `ops/backups/backup-database.sh`.
2. Verify restore integrity into the isolated staging database (`saas_erp_staging`) using `ops/backups/verify-restore-drill.sh` (with `RESTORE_DB_NAME=saas_erp_staging`).
3. Run the **read-only** preflight before migrating:
   ```bash
   docker compose --env-file .env.staging -f docker-compose.staging.yml exec app-staging \
     php artisan erp:migration-preflight --json --fail-on-unowned-notifications
   ```
4. **Decision Gate:**
   - **Exit `0`:** Zero orphans, cross-tenant mismatches, or duplicate tenant-scoped keys; notifications either mapped or explicitly accounted for. Proceed to Step 3.
   - **Exit `1` (Non-zero blockers):** STOP. Resolve orphan/cross-tenant/duplicate rows deterministically in SQL on staging, document exact corrective SQL for the production cutover runbook, and re-run `erp:migration-preflight`. Do NOT guess tenant ownership for `unknown_ownership` notifications — leave `tenant_id = NULL` (fail-closed).

---

## Step 3 — Execute Staging Migrations

Only after Step 2 exits cleanly:
```bash
docker compose --env-file .env.staging -f docker-compose.staging.yml exec app-staging \
  php artisan migrate --force
```
Record execution duration, check `php artisan migrate:status` shows `30 Ran / 0 Pending`, and re-run `php artisan erp:migration-preflight --json` to confirm post-migration structural cleanliness.

---

## Step 4 — Private Storage Migration to Dedicated Staging B2 Bucket

1. Verify staging B2 credentials without uploading files:
   ```bash
   docker compose --env-file .env.staging -f docker-compose.staging.yml exec app-staging \
     php artisan storage:migrate-to-b2 --target-disk=b2 --check-connection
   ```
2. Preview object discovery on staging volumes:
   ```bash
   docker compose --env-file .env.staging -f docker-compose.staging.yml exec app-staging \
     php artisan storage:migrate-to-b2 --target-disk=b2 --dry-run
   ```
3. Run SHA-256 verified copy **without** cleanup first, verify zero failures, then run idempotent check:
   ```bash
   docker compose --env-file .env.staging -f docker-compose.staging.yml exec app-staging \
     php artisan storage:migrate-to-b2 --target-disk=b2
   ```
4. Once copy parity passes 100%, run two-phase cleanup in staging only:
   ```bash
   docker compose --env-file .env.staging -f docker-compose.staging.yml exec app-staging \
     php artisan storage:migrate-to-b2 --target-disk=b2 --cleanup
   ```
5. Confirm confidential directories (`documents/`, `shipments_lr/`) no longer exist on public disk, logos stream via `GET /tenants/{id}/logo`, and restart `app-staging` to confirm clean boot with `entrypoint.sh` Section 6 passing.

---

## Step 5 — Automated Surface Smoke Validation

Run `ops/staging/smoke-test.sh` against the live staging HTTPS URL (never committing credentials):
```bash
STAGING_BASE_URL="https://<staging-domain>" \
STAGING_HTTP_URL="http://<staging-domain>" \
STAGING_BASIC_AUTH="<user>:<pass>" \
SAMPLE_TENANT_ID=1 \
bash ops/staging/smoke-test.sh
```
Verify every check passes: `/up` `200`, HTTP→HTTPS `301`, unauthenticated Basic Auth `401`, CSRF token on `/login` with zero stack-trace strings, `/dashboard`, `/customers`, `/invoices`, `/shipments`, `/users` redirect `302`, `/storage/documents/...` & `/storage/shipments_lr/...` return `403`/`404`, `/tenants/{id}/logo` does not `500`, and `X-Robots-Tag: noindex` is present.

---

## Step 6 — Authenticated Multi-Role Functional & Financial QA Checklist

Sign in interactively through HTTPS + Basic Auth on staging and verify:

| Role / Workflow | Required Verification | Expected Result |
| :--- | :--- | :--- |
| Login / Registration / Reset / 2FA / Passkeys | Inactive user rejected; QR setup secret hidden post-enrollment; password confirmation enforced on disable/regeneration; WebAuthn passkey enroll + sign-in | Clean fail-closed checks; passkey auth works on HTTPS origin |
| Tenant Isolation (`Tenant A` vs `Tenant B`) | Attempt URL/ID access across tenants for customers, orders, invoices, shipments, documents, and logos | Strict `403` / `404` |
| Role Matrix (`OWNER`, `ADMIN`, `SALES`, `DISPATCH`, `ACCOUNTS`, `VIEWER`) | Create/edit/delete permissions and UI visibility match Spatie RBAC | `VIEWER` read-only enforced (`403` on writes); financial/team actions gated accurately |
| Quotation → Sales Order → Production → Shipment → Invoice → Receipt | Convert quotation, create batch, link shipment LR + invoice `other_charges`, record partial payment + credit/debit note | Totals, `customer_id`, `other_charges`, GST, and outstanding balance match Phase 2.4 formulas |
| Private Document Share PIN & Downloads | Wrong PIN throttled (`429`), valid PIN scopes to current share/session, document download & PDF generation succeed (`QUEUE_CONNECTION=sync`) | Downloads stream securely through controller; raw `/storage/...` blocked |
| Dashboard Analytics & Exports | Date range filters update metrics consistently; Excel/CSV exports contain active-tenant data only | No slow N+1 regressions or cross-tenant leakage |
| Error Redaction & Logs | Trigger deliberate `404` and `403` responses with `APP_DEBUG=false` | Generic error pages; zero SQL/env leakage in browser or logs |

---

## Step 7 — Rollback & Sign-Off Gate

- **App / Schema Rollback:** Restore pre-migration snapshot via `ops/backups/verify-restore-drill.sh` (disposable verification) or point staging DB back to pre-migration dump, and redeploy previous Git tag. Never run `migrate:rollback` unverified on populated production data.
- **Sign-Off Criterion:** Every step (`1`–`6`) must pass with captured log timestamps, `erp:migration-preflight` JSON summary, `storage:migrate-to-b2` checksum output, and `ops/staging/smoke-test.sh` pass log before scheduling production cutover.
