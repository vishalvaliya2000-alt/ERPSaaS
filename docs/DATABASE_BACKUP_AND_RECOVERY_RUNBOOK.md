# Vertix ERP — Production Database Backup & Recovery Runbook

**Status:** Draft — Prepared in Phase 2.6 Rehearsal (No production cron jobs or remote uploads configured yet)  
**Target Engine:** MySQL 8.x / 9.x / TiDB Cloud (`InnoDB`, `utf8mb4_unicode_ci`)  
**Applies To:** `saas_erp` (or configured production `$DB_DATABASE`)

---

## 1. Recovery Objectives

| Metric | Target | Rationale |
|---|---|---|
| **RPO (Recovery Point Objective)** | **<= 24 hours** (Baseline Daily Logical Dump) · **<= 15 minutes** (Recommended Managed PITR / Binlog) | Daily `02:00 IST` full consistent logical dump caps maximum unrecoverable window at 24h; enabling provider Point-in-Time Recovery (TiDB Cloud / RDS / Percona binary logs) tightens RPO to <= 15m. |
| **RTO (Recovery Time Objective)** | **<= 30 minutes** (at current schema/dataset scale) · **<= 60 minutes** (at up to 5 GB dataset) | Includes downloading encrypted archive, decrypting, SHA-256 verification, restoring via `mysql --defaults-extra-file`, running `migrate:status`, and verifying HTTP health & financial checksums. |

---

## 2. Backup Scope & Security Controls

1. **Consistent Snapshot:** Every logical backup uses `mysqldump --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF` so InnoDB tables dump consistently without blocking active web reads/writes, and restores cleanly across hosts without `ERROR 3546 (@@GLOBAL.GTID_PURGED)` conflicts (observed & fixed during Phase 2.6 rehearsal).
2. **Encryption at Rest & Transit:** Compress with `gzip -9` and encrypt immediately on-host using **age** (X25519 asymmetric public key, private decryption key stored **only** in the operator password manager / offline vault) or AES-256 symmetric GPG (`--cipher-algo AES256`) before uploading. Server/cron nodes hold the **encryption public key only**, never the private decryption key.
3. **Off-Site Storage (3-2-1 Rule):** Upload encrypted `.sql.gz.age` + `.sha256` manifest to a dedicated **private Backblaze B2 / S3 backup bucket** (`allPrivate`, Versioning enabled, Object Lock / Immutability recommended for ransomware protection, write-only IAM key separate from application runtime bucket).
4. **Retention Policy:**
   - **Daily snapshots:** Keep **30 days** (`02:00 IST`)
   - **Weekly snapshots (Sunday):** Keep **12 weeks** (`~3 months`)
   - **Monthly snapshots (1st of month / pre-deployment gates):** Keep **12 months** (statutory GST & audit alignment)
   - **Pre-migration snapshots:** Keep manually locked for **at least 30 days** post-cutover.
5. **Credential Hygiene:** Never pass DB passwords on the CLI (`-pSECRET` exposes passwords in `ps aux` / shell history). Use a `chmod 600` temporary `--defaults-extra-file` readable only by the backup user.

---

## 3. Standard Backup Procedure (Linux Host / Cron Template — Do Not Run Automatically Without Ops Review)

```bash
#!/usr/bin/env bash
set -euo pipefail

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_ROOT="/var/backups/vertix-erp/db/${STAMP}"
mkdir -p "${BACKUP_ROOT}"
chmod 700 "${BACKUP_ROOT}"

MY_CNF="$(mktemp)"
chmod 600 "${MY_CNF}"
trap 'rm -f "${MY_CNF}"' EXIT

cat > "${MY_CNF}" <<EOF
[client]
host=${DB_HOST}
port=${DB_PORT:-3306}
user=${DB_USERNAME}
password=${DB_PASSWORD}
EOF

# Include --ssl-ca="${MYSQL_ATTR_SSL_CA}" when targeting TLS-enforced MySQL/TiDB hosts
mysqldump \
  --defaults-extra-file="${MY_CNF}" \
  --single-transaction \
  --routines \
  --triggers \
  --hex-blob \
  --set-gtid-purged=OFF \
  "${DB_DATABASE}" | gzip -9 > "${BACKUP_ROOT}/${DB_DATABASE}_${STAMP}.sql.gz"

gzip -t "${BACKUP_ROOT}/${DB_DATABASE}_${STAMP}.sql.gz"

# Encrypt with offline public key (holder cannot decrypt on server)
age -r "${BACKUP_AGE_PUBLIC_KEY}" \
  -o "${BACKUP_ROOT}/${DB_DATABASE}_${STAMP}.sql.gz.age" \
  "${BACKUP_ROOT}/${DB_DATABASE}_${STAMP}.sql.gz"

rm -f "${BACKUP_ROOT}/${DB_DATABASE}_${STAMP}.sql.gz"
(cd "${BACKUP_ROOT}" && sha256sum "${DB_DATABASE}_${STAMP}.sql.gz.age" > "backup.sha256")

# Upload encrypted artifact & checksum manifest to isolated backup bucket
# rclone / aws s3 cp "${BACKUP_ROOT}/" "b2-backup:${BACKUP_BUCKET}/db/${STAMP}/"
```

---

## 4. Mandatory Backup Integrity Verification & Monthly Restore Drill

A backup is **unverified** until restored cleanly and checksummed:

1. Download latest `.sql.gz.age` and `backup.sha256` into an isolated staging/restore host.
2. Verify encrypted file integrity (`sha256sum -c backup.sha256`).
3. Decrypt using the offline private key (`age -d -i backup.key -o restore.sql.gz ...`) and test gzip stream (`gzip -t restore.sql.gz`).
4. Restore into an **isolated** rehearsal database (`CREATE DATABASE saas_erp_restore_drill`) and confirm:
   - Expected table count (`51` tables on current release) and row counts on `tenants`, `users`, `customers`, `sales_orders`, `commercial_shipments`, `invoices`, `credit_debit_notes`, `payment_receipts`.
   - Zero `CHECKSUM TABLE` errors and clean `php artisan migrate:status`.
5. Schedule automated monthly restore drill review and record drill duration against the **30-minute RTO**.

---

## 5. Production Restore & Emergency Rollback Procedure

> **Rule:** Never run `migrate:rollback` on production if `2026_12_01_000001` or `2026_12_05_000001` partially failed mid-DDL (MySQL DDL commits implicitly per statement) or if cross-tenant duplicate `lr_number` / `awb_number` data has already been created. In those scenarios, **restore from the verified pre-migration full backup**.

1. **Enter Maintenance Mode:**
   ```bash
   php artisan down --retry=60
   ```
2. **Capture Safety Snapshot (If DB Is Reachable):** Take a diagnostic dump of current production DB to `/var/backups/vertix-erp/incident_${STAMP}/` before overwriting anything.
3. **Decrypt & Verify Pre-Migration Artifact:**
   ```bash
   sha256sum -c backup.sha256
   age -d -i /offline-vault/backup.key -o db_restore.sql.gz "${DB_DATABASE}_${STAMP}.sql.gz.age"
   gzip -t db_restore.sql.gz
   ```
4. **Restore Clean Database (Target Fresh Schema or Staging Failover DB Preferred):**
   ```bash
   zcat db_restore.sql.gz | mysql --defaults-extra-file="${MY_CNF}" "${DB_DATABASE}"
   ```
5. **Reconcile Code & Caches:** Deploy matching pre-migration release tag if schema reverted, clear/rebuild caches (`php artisan optimize:clear`), and verify:
   - `php artisan migrate:status`
   - Row counts and `SUM(total_amount)` on `invoices` & `customers.outstanding_amount` match pre-incident totals.
6. **Exit Maintenance Mode:**
   ```bash
   php artisan up
   ```

---

## 6. Observed Backup & Restore Rehearsal Metrics (Phase 2.9 — 2026-12-12)

Executed on an isolated local MySQL clone (`saas_erp_staging_synthetic` -> `saas_erp_staging_restore`) and isolated `523`-file private storage copy (`39.51 MB`):

- **Backup Creation Duration:** `11.46 s` (`11,462 ms`) total for consistent `mysqldump` + `gzip -9` (`18,722 bytes`, SHA-256 `B5C821610B087848750BCE8C213D97AAB2ECAE2EEE48459F1E21C45980392C83`) and private storage archive (`40,419,026 bytes`, SHA-256 `78DFA6BD833C7EDE57B8F490C497A4D46DF8E971BC4B99A9B9C31F0D733E1CCE`). *(Initial pre-migration logical `mysqldump` of `saas_erp`: `543 ms`, `211,276 bytes`, SHA-256 `567407CD53344A47C62226F80977BF4FFEB7E5F01E0F9B1950E9998EFF907C90`.)*
- **Measured Restore Duration (Observed RTO at Rehearsal Scale):** `14.90 s` (`14,898 ms`) total for gunzip + isolated schema recreation (`30` migrations) + `523`-file private storage restoration. *(Note: Production RTO under real cloud network egress + encrypted `age` decrypt at larger row/storage volume will exceed local disk times and must be benchmarked on staging once provisioned.)*
- **Achieved RPO:** Manual pre-cutover snapshot (`RPO = 0` at snapshot boundary). Ongoing scheduled `<= 24h` daily RPO / `<= 15m` PITR **remains NOT active** until off-site private B2 backup bucket, encryption public key, and scheduled cron/managed PITR are provisioned in staging/production infrastructure.
- **Post-Restore Verification:** Matched pre-backup `migrations` count (`30`), `purchase_orders` row count (`2`) and sum (`3150.00`), private object count (`523`), and PDF SHA-256 digest (`sha_match=YES`).

---

## 7. Operational Script Templates & Readiness Classification (Phase 2.11)

Runnable, secret-free Linux backup and verification script templates are stored under [ops/backups/backup-database.sh](file:///V:/Projects/ops/backups/backup-database.sh) and [ops/backups/verify-restore-drill.sh](file:///V:/Projects/ops/backups/verify-restore-drill.sh):

| Capability | Status | Evidence / Blocker |
|---|---|---|
| **Consistent Snapshot + Gzip Compression** | **Implemented / Tested Locally** | `mysqldump --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF \| gzip -9` validated in Phase 2.9 (`11.46 s` archive, `14.90 s` isolated restore). |
| **At-Rest Encryption (`age`) & SHA-256 Manifest** | **Implemented (Script Template Ready)** | `ops/backups/backup-database.sh` encrypts with operator public `BACKUP_AGE_PUBLIC_KEY` only; **Blocked externally** on host `age` installation & offline private key generation. |
| **Off-Site Private B2 Backup Bucket (`allPrivate`)** | **Configured via Template / Blocked Externally** | `BACKUP_REMOTE_URI` upload hook prepared; **Blocked externally** until dedicated immutable B2 backup bucket & write-only IAM credentials exist. |
| **Automated Daily Cron (`02:00 IST`) / PITR (`<= 15m`)** | **Documented / Not Scheduled** | Cron schedule & PITR documented; **Blocked** intentionally until operator provisions staging/production backup infrastructure. |
| **Failure Webhook Alerting** | **Implemented (Hook Ready)** | `BACKUP_ALERT_WEBHOOK_URL` exit-trap webhook in `ops/backups/backup-database.sh`; **Blocked externally** pending monitoring webhook URL. |
| **30/60-Min RTO Verified on Real Dataset** | **Tested Locally on Small Scale / Unverified on Cloud Prod Scale** | Measured `14.90 s` locally; real cloud DB dump download & `age` decrypt timing requires external production clone drill. |
