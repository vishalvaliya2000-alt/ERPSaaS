# Phase 2.12 — External Dependencies, Credentials & Access Matrix

This document lists every external system, credential, tool, and authorization required to move Vertix ERP from verified CI/local readiness into live staging validation and final production cutover. No secrets or production endpoints are stored here.

---

## 1. Current Access Audit (Observed on Workstation `V:\Projects`)

| Dependency / Secret | Observed Status | Impact on Phase 2.12 Validation |
| :--- | :--- | :--- |
| Staging `.env.staging` & Host | **Absent (`False`)** | External Nginx/Docker staging stack cannot be started or probed over live HTTPS |
| Backblaze B2 Env Vars (`B2_*`) | **Absent (All `False`)** | Live `storage:migrate-to-b2 --check-connection` and B2 upload/download latency tests blocked |
| Remote Production DB Credentials & Dump | **Absent / Not Authorized** | Real production orphan, duplicate, and notification ownership audit cannot run remotely |
| Offline `age` Keypair & Backup Bucket | **Not Provisioned** | Automated remote off-site backup sync (`aws s3 cp`) cannot run live |
| GitHub Actions (`ubuntu-24.04` + Docker + MySQL 8.4) | **Available** | Automated Linux Docker `.dockerignore`, 6-case entrypoint, Pint, and MySQL 8.4 Pest regression verified |
| Local Windows Tools (`mysqldump.exe`, `mysql.exe`) | **Available** | Verified isolated local MySQL dump, gzip, SHA-256, and restore parity on `saas_erp_test` (`51` tables, `30` migrations) |

---

## 2. External Items Required From Project Owner / Operations

### A. Isolated Staging Compute & Ingress
- **Required:** One Linux host (VPS / VM with Docker Engine + Compose v2, Nginx, Certbot, `curl`, `bash`, `age`) OR an isolated staging web service on Render/container PaaS.
- **Networking & Security Prerequisites:**
  - DNS record pointing staging hostname (e.g., `staging.<domain>`) to the reverse proxy.
  - Valid TLS certificate (`/etc/letsencrypt/live/...` or managed edge TLS).
  - HTTP Basic Auth credentials stored in `/etc/nginx/.htpasswd_vertix_staging` (or Cloudflare Access / VPN IP allowlist).
  - Exact proxy IP/CIDR list for `TRUSTED_PROXIES`.

### B. Dedicated Staging Database & Off-Site Staging B2 Bucket
- **Staging Database:** Dedicated MySQL 8.4 database (`saas_erp_staging`) with isolated user (`vertix_staging`), distinct strong password, and separate MySQL root password (`MYSQL_ROOT_PASSWORD`). Never share credentials or schema with production.
- **Staging B2 Bucket:** Private Backblaze B2 bucket (e.g., `vertix-erp-staging-private`, default encryption enabled, public access blocked) and dedicated B2 application key restricted strictly to that staging bucket.
- **Environment Variables Needed in Staging `.env.staging`:**
  - `APP_KEY` (fresh staging key, distinct from production)
  - `APP_URL`, `TRUSTED_PROXIES`
  - `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `MYSQL_ATTR_SSL_CA`
  - `B2_APPLICATION_KEY_ID`, `B2_APPLICATION_KEY`, `B2_REGION`, `B2_BUCKET`, `B2_ENDPOINT`, `B2_USE_PATH_STYLE_ENDPOINT`
  - Optional sandbox SMTP (`MAIL_MAILER=smtp` with Mailtrap sandbox creds; otherwise `MAIL_MAILER=log`).

### C. Production Read-Only Preflight & Authorized Backup Snapshot
- **Required:** An authorized encrypted backup snapshot (`.sql.gz.age` + `backup.sha256`) taken via `ops/backups/backup-database.sh` using a read-only / `LOCK TABLES` credential, OR operator execution of `php artisan erp:migration-preflight --json` against an isolated read replica / restored clone.
- **Purpose:** Verify real production row cleanliness across the 20 FK checks, 7 cross-tenant checks, 7 composite unique checks, and `notifications` `unknown_ownership` count before scheduling production maintenance.

### D. Encrypted Backup Infrastructure & Key Custody
- **Required:**
  1. Generate an offline `age` X25519 keypair (`age-keygen`). Place **only** the public recipient key (`BACKUP_AGE_PUBLIC_KEY`) on the server; store the private identity file offline in the organization vault / password manager.
  2. Provision a dedicated private backup B2 bucket (separate from application file storage) + write-restricted key for `BACKUP_REMOTE_URI`.
  3. Provision monitoring webhook URL (`BACKUP_ALERT_WEBHOOK_URL`) and deploy `/etc/vertix-erp/backup.env` + `/etc/cron.d/vertix-erp-backup` from `ops/backups/vertix-erp-backup.cron.example`.

### E. Production Render / Origin Cutover Environment Prerequisites
Before final production cutover (separate future authorization):
- Confirm all existing Render production secrets + explicit Phase 2 settings:
  - `APP_DEBUG=false`, `FORCE_HTTPS=true`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`
  - `TRUSTED_PROXIES` set explicitly to Render/Cloudflare proxy CIDRs (no wildcard `*`)
  - `FILESYSTEM_DISK=b2`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` (after `storage:migrate-to-b2 --cleanup` finishes verified)
  - `RUN_DB_MIGRATIONS=false` during maintenance prep, enabled/run intentionally once preflight passes cleanly and backup is verified.
- Confirm operator plan for migrating/verifying the `528` existing local `storage/app/public` inventory (`492` documents, `31` LRs, `4` logos, `1` `.gitignore`) from the authoritative production file store.
