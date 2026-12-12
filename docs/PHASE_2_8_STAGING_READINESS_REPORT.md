# Phase 2.8 — Production & Staging Readiness Assessment Report

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Audit Date:** 2026-12-12  
**Verdict:** **READY FOR STAGING CUTOVER REHEARSAL — NOT YET DEPLOYED / PRODUCTION CUTOVER GATED**

> [!IMPORTANT]
> Automated test passes (`268 passed, 2,240 assertions`) do **not** by themselves authorize immediate production traffic switchover. Production cutover remains gated behind three pending DDL migrations on live data, migration of `523` legacy confidential public files, Backblaze B2 / SMTP / proxy credential provisioning, and execution of automated encrypted DB backups.

---

## 1. Readiness Matrix by Verification Status

| Area | Classification | Evidence & Findings |
|---|---|---|
| **Application Security, RBAC & Financial Integrity** | **Verified locally** + **Verified in GitHub Actions** | All Phase 1–2.8 code hardening verified (`268 passed, 2,240 assertions` locally; Linux MySQL 8.4 CI verified prior to final Phase 2.8 commit and re-verified on push). |
| **Composer Dependencies & PHP Platform** | **Verified locally** + **Verified in GitHub Actions** | `composer validate --strict` valid; `composer check-platform-reqs` green (`^8.4.1`, PHP `8.4.28` in CI & `8.5.12` locally); `composer audit --locked` = `0` advisories. |
| **Docker Build Context, Entrypoint & HTTP Denial** | **Verified in GitHub Actions** | Linux Ubuntu 24.04 (`Docker 28.0.4`) built Stage 1 & runtime images, verified `.dockerignore` exclusions, passed all 6 `docker/entrypoint.sh` scenarios (`PASS=6 FAIL=0`), verified HTTP `403` on unlinked confidential paths & `200` on logos, and Phase 2.8 re-verifies `chmod 775` permissions in CI. |
| **3 Pending Schema Migrations** | **Verified locally** (schema) / **Verified in GitHub Actions** (empty DB) / **Requires production data inspection & staging rehearsal** | All 3 remain **`Pending`** on `saas_erp`. Verified clean execution on fresh MySQL 8.4 / container SQLite, **but** populated production `saas_erp` must pass pre-flight orphan & duplicate checks before running `2026_12_05_000001`. |
| **528 Legacy Files in `storage/app/public`** | **Verified locally** (untouched inventory) / **Requires staging environment & cutover window** | `492` in `documents/`, `31` in `shipments_lr/`, `4` logos in `logos/`, `.gitignore` = `528` untouched files (`146` non-`.gitignore` local test files in `storage/app/private`). Not migrated on production. |
| **Backblaze B2 Bucket & Keys** | **Requires staging environment & production credentials** | Disk `b2` is properly configured (`visibility => 'private'`, TLS CA via `CaBundle`), **but** live `B2_APPLICATION_KEY_ID`, `B2_APPLICATION_KEY`, `B2_BUCKET`, `B2_ENDPOINT`, `B2_REGION` cannot be verified without real credentials in staging. |
| **Database Backup & Recovery Cron** | **Requires staging environment & production credentials** | Runbook (`docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md`) specifies `mysqldump --single-transaction --set-gtid-purged=OFF` + `age`/GPG encryption + private B2 off-site bucket (30d/12w/12m retention, RPO <=24h / <=15m with PITR, RTO <=30m), **but** no backup cron/job is provisioned on infra yet (**Blocked on infra setup**). |
| **Trusted Proxy & HTTPS Cookie Settings** | **Verified locally** (config) / **Requires staging environment** | `config/trustedproxy.php` fails closed (`TRUSTED_PROXIES=''` -> `[]`), `bootstrap/app.php` loads it cleanly, and `config/session.php` enables `secure` cookies when `APP_ENV=production` or `SESSION_SECURE_COOKIE=true`. Staging/prod `.env` must supply the real reverse proxy IP/CIDR list (`TRUSTED_PROXIES`) and `FORCE_HTTPS=true` matching ingress topology. |
| **MySQL TLS Configuration** | **Verified locally** + **Verified in GitHub Actions** | `config/database.php` (`ca176ad`) disables auto CA injection only for loopback hosts (`127.0.0.1`/`localhost`/`::1`) while defaulting to `/etc/ssl/certs/isrgrootx1.pem` or `ca-certificates.crt` + `MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=true` for remote DBs. Production TLS handshake must be verified against target TiDB Cloud / MySQL host in staging. |
| **Production Debug & Error Disclosure** | **Verified locally** + **Verified in GitHub Actions** | `config/app.php` defaults `APP_DEBUG=false`, `bootstrap/app.php` + all controllers + `CreateNewUser` redact exception messages when `APP_DEBUG=false`, and controller logs use `safeRequestLogContext()`. Production `.env` must enforce `APP_DEBUG=false`, `APP_ENV=production`, and `LOG_CHANNEL=daily` (recommended over single). |

---

## 2. Detailed Review of the 10 Staging & Production Assessment Areas

### 1. Three Pending Production Migrations (`saas_erp`)
Confirmed **`Pending`** via `php artisan migrate:status` locally (untouched):
1. `2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques`
   - *Behavior:* Adds nullable indexed `tenant_id` columns on `contacts`, `courier_shipments`, `ai_insights`, `document_versions`, and `notifications`; backfills the first 4 from owning parent tables; converts `commercial_shipments.lr_number` and `samples.awb_number` global unique indexes into `(tenant_id, ...)` composites.
   - *Risk & Gap:* Legacy `notifications` rows with no parent reference remain `tenant_id = NULL` (must not be guessed blindly; requires production row audit to prune or assign safely). `down()` aborts if cross-tenant duplicate LR/AWB numbers already exist after upgrade.
2. `2026_12_05_000001_harden_database_integrity_constraints_and_indexes`
   - *Behavior:* Executes pre-flight `assertNoOrphansBeforeFk()` and `assertNoDuplicatesBeforeUnique()`, adds missing FKs on `credit_debit_notes`, `credit_debit_note_items`, `purchase_orders`, `purchase_order_items`, adds `tenant_id` FKs across 33 tables (`restrict` for domain tables, `set null` for `notifications`), replaces 15 `cascade` FKs with `restrictOnDelete()`, adds 3 tenant-scoped unique constraints (`note_number`, `po_number`, `vendor_code`), and adds 20 composite indexes.
   - *Risk & Gap:* **Highest maintenance-window risk.** MySQL DDL statements are non-transactional—an orphan or duplicate failure mid-migration leaves earlier FKs/indexes applied (`Requires production data inspection` before running).
3. `2026_12_06_000001_add_missing_workflow_columns_phase24`
   - *Behavior:* Adds defaulted decimal columns `invoices.other_charges`, `invoices.gst_rate`, and `products.tax_rate`. Cleanly reversible via `down()`.

### 2. Database Backup & Recovery Runbook
- Reviewed [DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md](file:///V:/Projects/docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md).
- Runbook procedure is sound (`--single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF`, `chmod 600` temp `.my.cnf`, `age` asymmetric encryption, private B2 off-site bucket, restore drill validation).
- **Status:** Operational prerequisite — backup scripts/cron/bucket credentials have not yet been deployed onto production infrastructure.

### 3. Private Storage Migration Runbook
- Reviewed [PRODUCTION_PRIVATE_STORAGE_MIGRATION_RUNBOOK.md](file:///V:/Projects/docs/PRODUCTION_PRIVATE_STORAGE_MIGRATION_RUNBOOK.md).
- Documents `--dry-run`, 64 KB SHA-256 + byte-size verification, two-phase cleanup (`--cleanup`), duplicate conflict detection across `local` and `public`, and `logos/` preservation via `tenants.logo`.

### 4. Backblaze B2 Configuration & Credential Prerequisites
- Reviewed `config/filesystems.php` (`b2` disk lines 71–86):
  - Enforces `'visibility' => 'private'` and TLS verification (`B2_CA_BUNDLE` / `AWS_CA_BUNDLE` / `CaBundle::getSystemCaRootBundlePath()`).
  - Requires staging/production secrets: `B2_APPLICATION_KEY_ID`, `B2_APPLICATION_KEY`, `B2_BUCKET`, `B2_ENDPOINT`, `B2_REGION`.
  - After cutover verification, set `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` in `.env` so public disk reads never serve legacy fallback files.

### 5. Legacy Public Storage Inventory (`528` Files Intact)
Verified directly on disk:
- `storage/app/public/documents`: **492** files
- `storage/app/public/shipments_lr`: **31** files
- `storage/app/public/logos`: **4** public logo files
- `storage/app/public/.gitignore`: **1** file (`total = 528` files untouched)
- Note: `docker/entrypoint.sh` refuses to link `public/storage` and unlinks any existing `public/storage` symlink while any of the 523 confidential files remain under `storage/app/public`.

### 6. Docker Build-Context Security
- `.dockerignore` excludes `storage/app/public/documents/**`, `storage/app/public/shipments_lr/**`, `storage/app/private/**`, `.env*`, SQL/SQLite files, and `.git`.
- `Dockerfile` runs multi-stage `node:22-alpine` + `php:8.4-apache` (`chmod -R 775 storage bootstrap/cache`), and Phase 2.8 tightened `docker/entrypoint.sh:73` from `777` to `chmod -R 775` (`storage`, `bootstrap/cache`, `database`) and `664` (`database/database.sqlite`).
- GitHub Actions verified no confidential files enter either build stage.

### 7. Trusted Proxy & HTTPS Configuration
- `config/trustedproxy.php` parses `TRUSTED_PROXIES` and fails closed to `[]` when unset.
- `config/app.php` reads `FORCE_HTTPS`.
- `config/session.php` sets `'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production')`, `'http_only' => true`, `'same_site' => 'lax'`.
- **Action Required Before Staging/Prod Boot:** Set exact reverse-proxy IPs/CIDRs in `TRUSTED_PROXIES` (use `*` only on single-hop managed PaaS where ingress strips client `X-Forwarded-*` headers), set `APP_URL=https://...`, `FORCE_HTTPS=true`, and `SESSION_SECURE_COOKIE=true`.

### 8. MySQL TLS Configuration
- `config/database.php` applies `/etc/ssl/certs/isrgrootx1.pem` or `/etc/ssl/certs/ca-certificates.crt` for non-loopback `DB_HOST` values and sets `Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true` by default whenever an SSL CA path is active.
- Staging/production `.env` must confirm explicit `MYSQL_ATTR_SSL_CA` path if using a custom DB root CA and validate SSL connection during staging smoke tests.

### 9. Production Exception, Debug & Logging Settings
- `config/app.php` defaults `'debug' => (bool) env('APP_DEBUG', false)`.
- Phase 2.5 + Phase 2.8 hardened `bootstrap/app.php`, `CreateNewUser.php`, and all 18 controllers via `safeExceptionMessage()` and `safeRequestLogContext()`.
- `.env` checklist: ensure `APP_ENV=production`, `APP_DEBUG=false`, and configure `LOG_CHANNEL=daily` (or centralized syslog/stderr container stream) for log rotation & retention.

### 10. Rollback & Recovery Procedures
1. **Pre-cutover mandatory gate:** Execute full logical backup (`mysqldump --single-transaction --set-gtid-purged=OFF ...`) + verified checksum archive (`age`/GPG) **and** archive `storage/app/public` before touching DB or storage.
2. **Database migration failure recovery:** Because MySQL DDL is non-transactional, never run ad-hoc `migrate:rollback` on a half-failed populated `2026_12_05_000001` run—restore the pre-cutover snapshot cleanly (or inspect `migrations` + `INFORMATION_SCHEMA` first), whereas `2026_12_06_000001` cleanly supports `down()`.
3. **Application release rollback:** Previous Docker image tag remains deployable as long as backward-compatible columns remain intact; if rolling back across storage cutover, keep `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=true` briefly only until verification completes, and never delete backup archives before post-cutover sign-off.

---

## 3. Recommended Staging & Production Cutover Sequence

1. **Staging Provisioning:** Deploy `security/critical-remediation` image to isolated staging with production-like MySQL 8.4/TiDB, staging `B2_*` credentials, `TRUSTED_PROXIES`, `APP_DEBUG=false`, `LOG_CHANNEL=daily`.
2. **Pre-Flight Data Inspection on Cloned `saas_erp`:** Run orphan/duplicate SQL queries matching `2026_12_05_000001` pre-flight assertions + audit any `notifications` rows with `tenant_id IS NULL`.
3. **Database Cutover Rehearsal:** Take encrypted backup, run the 3 pending migrations, validate row counts, KPI parity, and login/2FA/passkey/invoice/PDF flows.
4. **Private Storage Cutover Rehearsal:** Run `php artisan storage:migrate-to-b2 --dry-run`, verify SHA-256 migration (`--target-disk=b2` or `--target-disk=local`) + `--cleanup`, verify `docker/entrypoint.sh` creates clean `public/storage` symlink only after confidential files are gone, confirm `GET /tenants/{tenant}/logo` works and direct `/storage/documents/*` returns `403`/`404`.
5. **Only After Staging Sign-Off:** Execute the exact same sequence in a scheduled production maintenance window with `php artisan down`.
