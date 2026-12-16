# Phase 2.12 — External Infrastructure Readiness Report

**Date:** 2026-12-16  
**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git`  
**Branch:** `security/critical-remediation`  
**Starting Baseline HEAD:** `b5db03230b4948a18e6402a099f93e228070da6f`

---

## 1. Executive Summary

Application security remediation, hardened staging IaC templates, automated Linux Docker/MySQL 8.4 CI validation, encrypted backup/restore scripts, read-only database migration preflight tooling, and private B2 migration verification tooling are complete and verified in local and CI sandboxes.

Live execution against external infrastructure remains **BLOCKED** pending operator provisioning of:
1. External staging host / DNS / TLS certificate / reverse proxy (`staging` VM or PaaS service).
2. Dedicated staging Backblaze B2 private bucket and credentials (`B2_APPLICATION_KEY_ID`, `B2_APPLICATION_KEY`, `B2_BUCKET`, `B2_ENDPOINT`).
3. Authorized, consistent read-only backup dump of the remote production database for pre-cutover rehearsal on real production rows.
4. Separate off-site encrypted backup target bucket and offline-held `age` X25519 keypair.

---

## 2. Deployment Architecture & IaC Hardening Completed

| Component | Artifact | Verified Controls & Phase 2.12 Hardening | Verification Basis |
| :--- | :--- | :--- | :--- |
| Staging Compose Stack | `docker-compose.staging.yml` | Isolated `mysql:8.4` (`staging_internal` bridge, non-public), app bound strictly to `127.0.0.1:8088:80`, `APP_DEBUG="false"`, `RUN_DB_MIGRATIONS=${RUN_DB_MIGRATIONS:-false}`, `RUN_DB_SEED="false"`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK="false"` | Validated via `docker compose --env-file ... config` in Linux CI + Pest assertions |
| Staging Env Template | `.env.staging.example` | Secret-free placeholders only; `APP_ENV=staging`, `APP_DEBUG=false`, `FORCE_HTTPS=true`, explicit `TRUSTED_PROXIES=127.0.0.1,10.0.0.0/8,172.16.0.0/12`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `FILESYSTEM_DISK=b2`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=log`. **Phase 2.12 fix:** Added `MYSQL_ROOT_PASSWORD=CHANGE_ME_STAGING_MYSQL_ROOT_PASSWORD` so `.env.staging.example` satisfies every Compose variable without hidden external overrides | Checked by CI `docker compose --env-file` & `Phase212InfrastructureReadinessTest` |
| Nginx TLS & Access Gate | `docker/nginx-staging.conf.example` | HTTP→HTTPS 301 redirect, TLSv1.2/TLSv1.3, `auth_basic` gate on `/` (exempt `/up`), explicit `X-Forwarded-*` headers, loopback upstream `http://127.0.0.1:8088`. **Phase 2.12 hardening:** Added `server_tokens off`, `X-Robots-Tag "noindex, nofollow, noarchive"`, `X-Frame-Options "SAMEORIGIN"`, `X-Content-Type-Options "nosniff"`, `Referrer-Policy`, and `location ~* ^/storage/(documents|shipments_lr|private)/ { return 403; }` | Inspected & tested in `Phase212InfrastructureReadinessTest` |
| Container Entrypoint | `docker/entrypoint.sh` | Refuses `public/storage` symlink if non-logo/non-temp files exist under `storage/app/public`; skips `migrate --force` unless `RUN_DB_MIGRATIONS=true`. **Phase 2.12 fix:** Replaced raw `sed` substitutions on `APP_KEY`, `DB_*`, and `MYSQL_ATTR_SSL_CA` with `upsert_env()` so passwords containing `&`, `\|`, or `\` do not corrupt `.env` on boot | `bash -n` syntax gate + Linux Docker CI entrypoint 6-case suite |
| Production Render Blueprint | `render.yaml` | Inspected only (no production modification authorized). Single web Docker container (`Dockerfile`), `APP_DEBUG=false`, `DB_PORT=4000`, `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/isrgrootx1.pem`, secrets via `sync: false`. Operators must confirm `FORCE_HTTPS`, `TRUSTED_PROXIES`, `SESSION_ENCRYPT`, `SESSION_SECURE_COOKIE`, and `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` are explicitly set in Render dashboard before cutover | Static file inspection (`render.yaml:1-50`) |
| Live Staging Smoke Probe | `ops/staging/smoke-test.sh` | Repeatable secret-free HTTP probe validating `/up` 200, HTTP→HTTPS redirect, Basic Auth 401 gate, login CSRF `_token` & absence of exception leaks, protected route 302 redirects, `/storage/documents` & `/storage/shipments_lr` 403/404 denial, `/tenants/{id}/logo` non-500 status, and `X-Robots-Tag: noindex` | `bash -n` CI check + Pest template test (live HTTPS target pending external host) |

---

## 3. Backup, Restore & Migration Preflight Readiness

### 3.1 Encrypted Backup & Scheduled Automation (`ops/backups/`)
- `ops/backups/backup-database.sh` enforces `--single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF`, optional TLS CA (`MYSQL_ATTR_SSL_CA`), temporary `0600` MySQL defaults file cleaned on `EXIT`, `gzip -9` + `gzip -t` integrity check, `age` public-key encryption (no private decryption key on host), `sha256sum` manifest, and failure webhook alert.
- **Phase 2.12 additions:**
  - Added `flock -n` concurrency lock (`${BACKUP_BASE}/.backup.lock`) so overlapping cron executions fail fast cleanly instead of corrupting archives.
  - Added bounded local snapshot pruning via `BACKUP_RETENTION_DAYS` (default `7`) limited strictly to timestamped backup directories excluding the current `${STAMP}`.
  - Added `ops/backups/vertix-erp-backup.cron.example` scheduling daily consistent backups at `02:15 UTC` via `/etc/vertix-erp/backup.env`.
- `ops/backups/verify-restore-drill.sh` refuses `saas_erp` and `test` as targets, verifies SHA-256 and gzip integrity, decrypts with offline private key, restores into a fresh disposable database, and verifies table + migration counts.

### 3.2 Local Isolated Backup/Restore Drill Result
Executed on local MySQL `9.6.0` using isolated `saas_erp_test` -> temporary archive -> isolated `saas_erp_p212_restore_drill` (immediately dropped afterward; local `saas_erp` untouched):
- Raw SQL dump: `95,721` bytes in `1,804 ms`
- Gzip archive: `9,646` bytes (`sha256: 4ebf62d1e8d7ec8d23c200cf64fa91df5b08a161ca6187a4282c506d8baf87c0`)
- Restore time: `4,316 ms`
- Parity check: `src_tables=51`, `dst_tables=51`, `src_migrations=30`, `dst_migrations=30`

### 3.3 Read-Only Migration Preflight (`erp:migration-preflight`)
- Strictly read-only diagnostic reporting DB version, 3 target pending migrations, 20 orphan FK checks, 7 cross-tenant parent-child mismatch checks, 7 composite unique duplicate checks, and `notifications` ownership breakdown (`authoritative_matches` vs `unknown_ownership` left fail-closed `NULL`).
- Tested in isolated suites (`Phase211StagingReadinessTest` + `Phase212InfrastructureReadinessTest`) across clean schemas, dirty cross-tenant rows (`exit 1`), FK orphan rows (`exit 1`), pre-migration tenant-scoped duplicates (`exit 1`), and unowned notifications (`--fail-on-unowned-notifications`).
- Integrated directly into GitHub Actions CI (`php artisan erp:migration-preflight --env=testing --json --fail-on-unowned-notifications`) against MySQL 8.4.

---

## 4. Private Storage & Dependency Hygiene

- **`storage:migrate-to-b2` (`app/Console/Commands/MigrateStorageToB2.php`):** Enforces uniform `'private'` ACL, 64 KB streaming SHA-256 & byte-size verification, `--check-connection`, `--dry-run`, idempotency, duplicate-source conflict detection, and two-phase `--cleanup` abort whenever `failedCount > 0`. Verified via `Storage::fake()` tests; **live B2 execution remains blocked** without staging B2 credentials.
- **Workstation / Repository Safety Preserved:** Local `saas_erp` still holds `27 Ran`, `3 Pending` migrations; `storage/app/public` remains untouched at `528` files (`492` documents, `31` LRs, `4` logos, `1` `.gitignore`).
- **Composer Security Audit Hygiene:** Identified 2 newly published low-severity advisories on `vlucas/phpdotenv` (`PKSA-z26z-pvg7-6wn1`, `PKSA-w814-cy5q-nwjc`, affecting `<5.8.1`). Upgraded `vlucas/phpdotenv` (`v5.7.0 => v5.8.1`, `composer.lock` only) returning `composer audit --locked` to **0 advisories**.

---

## 5. Honest Readiness Boundary

- **Verified locally & in CI:** Application authorization, financial workflows, Tailwind/Vite build, `composer audit --locked` (0 advisories), Linux Docker build-context `.dockerignore` exclusions, 6-case Linux entrypoint storage guard, MySQL 8.4 full Pest regression suite, `erp:migration-preflight`, local MySQL dump/SHA-256/restore parity, and template security validation.
- **NOT verified (external access required):** Remote production MySQL/TiDB row preflight & dump, live remote staging HTTPS server deployment, real Backblaze B2 upload/download latency/ACL verification, `age` encryption + B2 off-site backup sync in live shell, and interactive browser QA against the remote staging URL.
