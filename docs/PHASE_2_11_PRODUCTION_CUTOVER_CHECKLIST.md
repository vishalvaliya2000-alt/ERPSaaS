# Phase 2.11 — Production Cutover Readiness Checklist (Stage-Gated)

**Branch:** `security/critical-remediation`  
**Current Release Decision:** **PRODUCTION CUTOVER = NOT READY** *(all gates below marked BLOCKED/PENDING must reach verified PASS on isolated external staging before scheduling production maintenance).*

---

## Pre-Cutover Gate Checklist

| # | Gate | Required Evidence Before Approval | Current Status |
|---|---|---|---|
| 1 | **External Staging Host & HTTPS Ingress** | Provisioned staging service ([docker-compose.staging.yml](file:///V:/Projects/docker-compose.staging.yml) + [nginx-staging.conf.example](file:///V:/Projects/docker/nginx-staging.conf.example)) with valid TLS cert, `FORCE_HTTPS=true`, explicit `TRUSTED_PROXIES`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HTTP auth gate. | **BLOCKED (External Host Pending)** |
| 2 | **Verified Production DB Backup** | Consistent `mysqldump --single-transaction --set-gtid-purged=OFF` of real production DB, `age`-encrypted and SHA-256 verified, stored in private backup bucket. | **BLOCKED (Prod Backup Pending)** |
| 3 | **Isolated Production Clone & Preflight** | Backup restored into `saas_erp_staging` (`RUN_DB_MIGRATIONS=false`), `php artisan erp:migration-preflight --json` reports `0` orphans, `0` cross-tenant links, `0` duplicate uniques, and audited `notifications` breakdown. | **BLOCKED (Prod Clone Pending)** |
| 4 | **3 Pending Migrations Rehearsal (Staging Clone)** | `php artisan migrate --force` succeeds on restored real production clone, measuring real DDL runtime and row-count parity (`2026_12_01_000001`, `2026_12_05_000001`, `2026_12_06_000001`). | **BLOCKED (Prod Clone Pending)** |
| 5 | **Live B2 Private Storage Rehearsal** | Dedicated `allPrivate` staging B2 bucket passes `--check-connection`, `--dry-run`, upload + SHA-256 verify, idempotency, failure-abort test, `--cleanup` with `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`, and `tenants.logo` + private doc streaming. | **BLOCKED (Staging B2 Keys Pending)** |
| 6 | **Automated Backup & Timed Restore Drill** | `ops/backups/backup-database.sh` cron scheduled, monitoring alert tested, and `ops/backups/verify-restore-drill.sh` timed within 30-minute RTO / <= 24h RPO. | **BLOCKED (External Cron/Vault Pending)** |
| 7 | **External Staging Smoke Suite** | Auth, passkeys, 2FA, tenant isolation, Phase 2.4 financial math, `/up`, Vite assets, `/storage/...` `403`, zero PHP fatal logs verified on external staging URL. | **BLOCKED (Staging Env Pending)** |
| 8 | **Application Security, Docker & CI Regression** | Local Pest (`278 passed, 2412 assertions`), `composer audit --locked` (`0` advisories after `livewire/livewire v4.4.13`), Pint (`passed`), Vite build (`2.60s`), and all 3 GitHub Actions jobs (`actionlint`, Docker security, PHP 8.4/MySQL 8.4) passing on `HEAD`. | **LOCALLY VERIFIED / CI TRIGGERED ON PUSH** |

---

## Ordered Production Maintenance Window Execution *(For Future Sign-Off Only — DO NOT EXECUTE YET)*

1. Put production in maintenance mode (`php artisan down --retry=60`).
2. Capture final `age`-encrypted pre-cutover DB snapshot + `storage/app/public` archive + verify `.sha256`.
3. Re-verify `php artisan erp:migration-preflight --json` reports `PASS` against final snapshot.
4. Set `FILESYSTEM_DISK=b2`, deploy release container image (verified by GitHub Actions Docker job).
5. Run `php artisan migrate --force` (`3` pending migrations).
6. Run `php artisan storage:migrate-to-b2 --target-disk=b2` (verify 100% SHA-256), validate private document + logo HTTP streaming, then run `--cleanup` and set `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`.
7. Confirm `docker/entrypoint.sh` symlink guard sees zero confidential files remaining in `storage/app/public`.
8. Run smoke verification (`/up`, login, customer/invoice/document/logo checks, `APP_DEBUG=false`), then run `php artisan up`.
9. **Rollback Rule:** If mid-DDL failure or integrity mismatch occurs, restore verified pre-cutover DB & storage backups rather than running `migrate:rollback`.
