# Phase 2.9 — Isolated Staging Deployment & Rehearsal Report

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Verified Commit (Application + CI + Staging Infra):** `8bcd57a6ba2544daf4e499ad8f5524f591e75bff`  
**GitHub Actions Run:** `https://github.com/vishalvaliya2000-alt/ERPSaaS/actions/runs/48945810235`  
**Verdict:** **ISOLATED STAGING INFRASTRUCTURE & LOCAL/CI REHEARSAL COMPLETE — LIVE CLOUD STAGING PROVISIONING & B2 / PROD BACKUP REHEARSAL REMAIN EXTERNALLY BLOCKED**

---

## 1. Infrastructure Discovery & Staging Artifacts Created

- **Existing Infra Check:** Only `render.yaml` existed, defining a single free-tier Docker web service (`erpsaas`, `APP_ENV=production`, `DB_PORT=4000`, `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/isrgrootx1.pem`, with `DB_HOST`, `DB_USERNAME`, `DB_PASSWORD`, `FILESYSTEM_DISK`, `B2_*` set to `sync: false`). **No dedicated staging environment or Compose definition existed.**
- **Local Workstation Tools Check:** Local Windows workstation has PHP `8.5.12` and MySQL `9.6.0` (`mysqldump`/`mysql`), while `docker`, `podman`, and `WSL` are absent locally. Full Linux/Docker build, Compose config check, MySQL 8.4 service, and Apache PHP 8.4.27 container execution ran on GitHub Actions Ubuntu `24.04`.
- **Entrypoint Bug Found & Fixed (`b57b47d`):**
  - In [docker/entrypoint.sh](file:///V:/Projects/docker/entrypoint.sh), `${MYSQL_ATTR_SSL_CA:-/etc/ssl/certs/isrgrootx1.pem}` previously overwrote explicit empty `MYSQL_ATTR_SSL_CA=""` configurations (breaking local Docker Compose MySQL containers lacking TiDB's public CA), and `APP_ENV`/`APP_DEBUG` were not written into `/var/www/html/.env` for container CLI shells. Fixed cleanly via `if [ -z "${MYSQL_ATTR_SSL_CA+x}" ] && [ "$DB_PORT" = "4000" ]; then ...` and explicit `APP_ENV`/`APP_DEBUG` sync.
  - Also hardened CI in [docker-security-validation.yml](file:///V:/Projects/.github/workflows/docker-security-validation.yml) (`8bcd57a`) to validate `docker-compose.staging.yml` via `docker compose config` and extract the `entrypoint.sh` Section 6 symlink guard by section header (`awk`) rather than fragile line numbers.
- **Reproducible Staging Artifacts Added:**
  - [docker-compose.staging.yml](file:///V:/Projects/docker-compose.staging.yml): Isolated `mysql:8.4` + `Dockerfile` PHP 8.4-Apache stack, named staging volumes, internal bridge network, loopback port binding (`127.0.0.1:8088:80`), `APP_ENV=staging`, `APP_DEBUG=false`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`, `RUN_DB_MIGRATIONS=false` (explicit controlled migration).
  - [.env.staging.example](file:///V:/Projects/.env.staging.example) + [.gitignore](file:///V:/Projects/.gitignore) (`!.env.staging.example` exception while keeping `.env.staging` git-ignored): Secret-free template specifying `APP_DEBUG=false`, `FORCE_HTTPS=true`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `LOG_CHANNEL=daily`, explicit `TRUSTED_PROXIES`, staging B2 bucket variables, and `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`.

---

## 2. Rehearsal Results Summary

1. **Database Migration & Recovery Rehearsal:** See [PHASE_2_9_DATABASE_MIGRATION_REHEARSAL.md](file:///V:/Projects/docs/PHASE_2_9_DATABASE_MIGRATION_REHEARSAL.md).
   - Verified clean backup (`543 ms`, `211,276 bytes`), isolated restore (`3,441 ms`), orphan/duplicate pre-flight (`0` blockers), and all 3 pending migrations on `saas_erp_staging` (`11,277 ms`, `97` FKs, `25` uniques, `30` migrations) + populated multi-tenant `saas_erp_staging_synthetic` (`11,154 ms`, subordinate backfills verified, unowned `notifications` preserved as `NULL`, `dup_blocked=1`, `fk_blocked=1`).
   - Timed full DB+storage backup (`11.46 s`) and restore drill into `saas_erp_staging_restore` (**observed RTO = `14.90 s`** at rehearsal scale) with 100% row/financial/SHA-256 parity.
   - Updated [DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md](file:///V:/Projects/docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md) Section 6.
2. **Private Storage Migration Rehearsal:** See [PHASE_2_9_PRIVATE_STORAGE_REHEARSAL.md](file:///V:/Projects/docs/PHASE_2_9_PRIVATE_STORAGE_REHEARSAL.md).
   - Executed dry-run (`519 ms`), live copy (`1,513 ms`, `523` confidential files / `39.51 MB`), idempotency (`655 ms`, `523` skipped), injected 1-byte checksum mismatch (`rc=1`, `0` deleted), and recovery + `--cleanup` (`774 ms`, `523` removed, `4` logos + `.gitignore` preserved).
   - Confirmed `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` blocks `/storage/documents/...` (`403`) while `/tenants/{id}/logo` delivers logos (`200`).
3. **Full Regression & CI Validation:**
   - **Local full Pest suite:** **`268 passed (2240 assertions)`** in `58.36s`.
   - **GitHub Actions `Run #48945810235` (`8bcd57a6ba2544daf4e499ad8f5524f591e75bff`):**
     - `Validate Workflows (actionlint)` (`150541249942`): **`success`** (`0 errors in 673 ms`, SHA-256 verified v1.7.12).
     - `Linux Docker Build Context, Image & Entrypoint Security` (`150541331374`): **`success`** (`.dockerignore`, multi-stage build, Compose config check, `PASS=6 FAIL=0` entrypoint scenarios, `CONF_HTTP|up=200|doc=403|lr=403`, `/login=200`, `synthetic_logo.png=200`, cleanup `success`).
     - `Composer, Pint & Pest Regression (PHP 8.4 / MySQL 8.4)` (`150541331416`): **`success`** (Vite built in `520 ms`, `composer validate --strict`, `composer audit --locked` = `0` advisories, **`268 passed (2240 assertions)`** in `14.36s`).

---

## 3. Commits Pushed on `security/critical-remediation`

| Commit SHA | Message | Files |
|---|---|---|
| `b57b47d` (`b57b47d21bfeeeba65828a208f5ddc7dfac7c683`) | `chore(staging): add reproducible staging Compose blueprint and harden entrypoint env sync` | `.gitignore`, `.env.staging.example`, `docker-compose.staging.yml`, `docker/entrypoint.sh`, `.github/workflows/docker-security-validation.yml`, `docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md` |
| `8bcd57a` (`8bcd57a6ba2544daf4e499ad8f5524f591e75bff`) | `ci(docker): extract entrypoint storage guard by section header instead of line range` | `.github/workflows/docker-security-validation.yml` |
| *(Phase 2.9 documentation commit)* | `docs(staging): add Phase 2.9 staging deployment and rehearsal reports` | `docs/PHASE_2_9_DATABASE_MIGRATION_REHEARSAL.md`, `docs/PHASE_2_9_PRIVATE_STORAGE_REHEARSAL.md`, `docs/PHASE_2_9_STAGING_DEPLOYMENT_REPORT.md` |

---

## 4. Outstanding Blockers Before Production Cutover

Phase 2.9 does **not** certify production readiness without resolving the following external operational prerequisites:
1. **External Staging Infrastructure & Ingress:** Provision a real staging host/service behind an HTTPS reverse proxy (`docker-compose.staging.yml` or staging Render service) with explicit `TRUSTED_PROXIES`, `FORCE_HTTPS=true`, `APP_DEBUG=false`, and auth gating.
2. **Real Production Database Backup Inspection:** Export an authorized full backup of cloud/production DB (`TiDB Cloud` / `Render`), restore into isolated external staging, run orphan/duplicate & unowned `notifications` audit on live rows, and verify `MYSQL_ATTR_SSL_CA` TLS connectivity.
3. **Live Backblaze B2 Staging Rehearsal:** Provision a private (`allPrivate`) staging B2 bucket & scoped application key, execute `php artisan storage:migrate-to-b2 --target-disk=b2 --cleanup` end-to-end against real B2 HTTPS APIs, and verify `tenants.logo` + private download streams.
4. **Automated Encrypted Backup & Digest Mail Infrastructure:** Deploy off-site `age`-encrypted DB backups to a separate private B2 bucket and configure SMTP credentials + scheduled cron/PITR so continuous RPO <= 24h / <= 15m targets are actually enforced.

---

## 5. Production Safety Confirmation

- `saas_erp` still reports the exact **`3` Pending** migrations (`2026_12_01_000001`, `2026_12_05_000001`, `2026_12_06_000001`).
- `storage/app/public` still contains all **`528`** files untouched (`492` `documents/`, `31` `shipments_lr/`, `4` `logos/`, `1` `.gitignore`).
- No production deployment, credential rotation, infrastructure mutation, or production DB migration occurred. *(2 diagnostic rows were inadvertently written to local `saas_erp.activity_logs` during an initial unpurged CLI rehearsal call before pre-boot DB assertion was enforced; documented transparently in [PHASE_2_9_DATABASE_MIGRATION_REHEARSAL.md](file:///V:/Projects/docs/PHASE_2_9_DATABASE_MIGRATION_REHEARSAL.md).)*
