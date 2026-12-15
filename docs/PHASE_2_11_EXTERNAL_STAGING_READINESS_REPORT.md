# Phase 2.11 — External Staging Readiness Report

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Starting Baseline Commit:** `3589273b932e3b32fd81261c07310e8789e4062c` (Phase 2.10)  
**Infrastructure Used:** Local Windows 11 Workstation (PHP `8.5.12`, MySQL `9.6.0` on isolated `saas_erp_test`) + GitHub Actions Ubuntu `24.04` (`PHP 8.4`, `MySQL 8.4`, `Docker Engine`)  
**Database Identity Classification:** Isolated test schemas (`saas_erp_test`, container SQLite); remote/cloud production database unreachable locally (`saas_erp` untouched)  
**Storage Identity Classification:** In-memory/ephemeral `Storage::fake('b2')` & disposable container mounts; local `storage/app/public` (`528` files) untouched  

---

## 1. Starting-State Inventory & External Environment Discovery

| Item | Pre-Phase 2.11 State | External Provisioning Status |
|---|---|---|
| **Staging Compose Blueprint** | [docker-compose.staging.yml](file:///V:/Projects/docker-compose.staging.yml) (`mysql:8.4` + `Dockerfile` PHP 8.4 Apache, `127.0.0.1:8088:80`, `APP_DEBUG=false`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`) | **Local Blueprint Ready; No External Host Running** |
| **Staging Env Template** | [.env.staging.example](file:///V:/Projects/.env.staging.example) (secret-free) | **`.env.staging` Absent; Live Secrets Unprovisioned** |
| **Entrypoint Boot Script** | [docker/entrypoint.sh](file:///V:/Projects/docker/entrypoint.sh) (**Defect found:** ignored `RUN_DB_MIGRATIONS=false` and did not sync security env flags into `.env`) | **Fixed in Phase 2.11** |
| **HTTPS & Auth Ingress** | Implicitly assumed external proxy in Phase 2.9 | **Added [docker/nginx-staging.conf.example](file:///V:/Projects/docker/nginx-staging.conf.example); External Host/DNS/Certs Unprovisioned** |
| **Production DB Backup / Clone** | Only local synthetic/empty `saas_erp` tested in Phase 2.9 | **No Cloud Production Backup Available Locally** |
| **Live Backblaze B2 Staging Bucket** | `FILESYSTEM_DISK=b2` driver configured cleanly; `B2_BUCKET` unset locally | **No Live B2 Staging Credentials Provisioned** |

---

## 2. Changes Implemented in Phase 2.11

1. **`docker/entrypoint.sh` Hardening:**
   - Fixed Section 7 so `RUN_DB_MIGRATIONS=false` skips `php artisan migrate --force` cleanly (critical so bringing up staging with a restored production clone never executes DDL before `erp:migration-preflight` finishes).
   - Added silent `upsert_env()` helper syncing `APP_URL`, `FORCE_HTTPS`, `TRUSTED_PROXIES`, `LOG_LEVEL`, `SESSION_ENCRYPT`, `SESSION_SECURE_COOKIE`, `SESSION_HTTP_ONLY`, `SESSION_SAME_SITE`, `FILESYSTEM_DISK`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK`, and `B2_*` variables into `/var/www/html/.env` without printing credential values.
2. **Staging Blueprint & HTTPS Auth Ingress:**
   - Updated [.env.staging.example](file:///V:/Projects/.env.staging.example) to set `QUEUE_CONNECTION=sync` (matching single-container topology) and `MAIL_MAILER=log` (preventing accidental external customer emails during staging smoke testing).
   - Updated [docker-compose.staging.yml](file:///V:/Projects/docker-compose.staging.yml) to forward `${RUN_DB_MIGRATIONS:-false}` cleanly and enforce loopback `127.0.0.1:8088:80`.
   - Added [docker/nginx-staging.conf.example](file:///V:/Projects/docker/nginx-staging.conf.example) with TLS 1.2/1.3, `auth_basic` gate (`/etc/nginx/.htpasswd_vertix_staging`), `client_max_body_size 30m`, and `X-Forwarded-*` headers matching [config/trustedproxy.php](file:///V:/Projects/config/trustedproxy.php).
3. **Database Preflight & B2 Safety Tooling:**
   - Created read-only `php artisan erp:migration-preflight` ([DatabaseMigrationPreflight.php](file:///V:/Projects/app/Console/Commands/DatabaseMigrationPreflight.php)) checking orphans, cross-tenant links, duplicates, and notification ownership.
   - Hardened `php artisan storage:migrate-to-b2` ([MigrateStorageToB2.php](file:///V:/Projects/app/Console/Commands/MigrateStorageToB2.php)) with `--check-connection` and uniform `'private'` ACL uploads so `allPrivate` B2 buckets do not reject logos.
4. **Backup Templates & CI Verification:**
   - Created [ops/backups/backup-database.sh](file:///V:/Projects/ops/backups/backup-database.sh) and [ops/backups/verify-restore-drill.sh](file:///V:/Projects/ops/backups/verify-restore-drill.sh); updated [DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md](file:///V:/Projects/docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md).
   - Extended [docker-security-validation.yml](file:///V:/Projects/.github/workflows/docker-security-validation.yml) to verify `RUN_DB_MIGRATIONS=false` & `SESSION_ENCRYPT=true` / `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` inside the live Linux container.
   - Added [Phase211StagingReadinessTest.php](file:///V:/Projects/tests/Feature/Phase211StagingReadinessTest.php).

---

## 3. External Dependencies Required Before Live Staging Sign-Off

1. Dedicated Linux staging VM / Render staging service running `docker-compose.staging.yml` behind Nginx/Caddy HTTPS termination.
2. TLS certificate, DNS hostname (`APP_URL`), and `.htpasswd` / SSO authentication gate on staging ingress.
3. Scoped, non-production Backblaze B2 staging bucket (`allPrivate`) + application key pair.
4. Authorized full backup dump of actual production database + remote DB TLS CA bundle (for TiDB Cloud `DB_PORT=4000`).
5. Separate off-site private backup B2 bucket + offline `age` X25519 key pair.

---

## 4. Test & Verification Summary

- **Dependency Security Patch:** Upgraded `livewire/livewire` (`v4.4.8 -> v4.4.13`) in `composer.lock` after detecting `PKSA-bgcc-gf18-7tnb` (`GHSA-vw9g-2c4c-g767`); `composer validate --strict`, `composer check-platform-reqs` (PHP `8.5.12`), and `composer audit --locked` (`No security vulnerability advisories found`) all passed.
- **Laravel Pint (`--test`):** Passed cleanly across all added/modified Phase 2.11 PHP files.
- **Vite Production Build (`npm run build`):** Built cleanly in `2.60s` (`app-BIAPJgV3.css` `114.21 kB`, `app-Uu8bUzpo.js` `1.25 kB`).
- **Full Pest Suite (`php artisan test`):** **`278 passed, 2412 assertions`** in `67.95s` (including [Phase211StagingReadinessTest.php](file:///V:/Projects/tests/Feature/Phase211StagingReadinessTest.php) and [BackblazeB2StorageIntegrationTest.php](file:///V:/Projects/tests/Feature/BackblazeB2StorageIntegrationTest.php)).
- **GitHub Actions CI:** Executed upon commit push to `origin security/critical-remediation`.

---

## 5. Production Safety Confirmation

- Production database `saas_erp` was **not** migrated or altered (`3` pending migrations remain `Pending`).
- Local/production `storage/app/public` (`528` files) was **not** moved, uploaded, or deleted.
- Zero credentials, `.env` secrets, or DB connection strings were written into Git, logs, or documentation.
