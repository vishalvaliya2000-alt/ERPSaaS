# Phase 2.9 — Database Migration & Recovery Rehearsal Report

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Verified CI Commit:** `8bcd57a6ba2544daf4e499ad8f5524f591e75bff`  
**GitHub Actions Validation:** `https://github.com/vishalvaliya2000-alt/ERPSaaS/actions/runs/48945810235`  
**Date:** 2026-12-12

---

## 1. Executive Summary & Production Boundary Status

All three pending schema migrations were successfully rehearsed against **isolated MySQL clones only**:
1. `2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques`
2. `2026_12_05_000001_harden_database_integrity_constraints_and_indexes`
3. `2026_12_06_000001_add_missing_workflow_columns_phase24`

**Production / External Data Status:**
- Local `saas_erp` retains the exact **`3` Pending** migrations (unexecuted).
- External/cloud production database (e.g., TiDB Cloud referenced by `render.yaml`) backup could **not** be obtained without remote production credentials; therefore, **real populated cloud production DB migration rehearsal remains EXTERNALLY BLOCKED**.
- All migration, constraint, backfill, and backup/restore rehearsals below executed against:
  1. An isolated dump-and-restore clone (`saas_erp_staging`) of local `saas_erp`.
  2. A populated multi-tenant synthetic clone (`saas_erp_staging_synthetic`) seeded at the pre-migration #27 schema.
  3. Fresh MySQL 8.4.13 (`saas_erp_test`) and container SQLite in GitHub Actions Run `#48945810235`.

> [!NOTE]
> **Full Transparency on Local `saas_erp` Incident During Script Development:** During initial execution of a temporary rehearsal helper (`task-36508`) prior to binding `DB_DATABASE` before framework bootstrap, `erp:send-daily-digest` wrote 2 activity log entries (`activity_logs` IDs `1` and `2`) into local `saas_erp` before `Tenant::findOrFail(101)` aborted cleanly. Zero schema migrations ran on `saas_erp`, zero commercial/financial/user tables were modified, and pre-boot `DB_DATABASE` assertion guards prevented any subsequent fallback.

---

## 2. Clone Backup, Restore & Pre-Flight Verification (`saas_erp_staging`)

- **Pre-migration dump command:** `mysqldump -u root --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF saas_erp`
- **Dump artifact integrity:** `543 ms`, `211,276 bytes`, SHA-256 `567407CD53344A47C62226F80977BF4FFEB7E5F01E0F9B1950E9998EFF907C90`.
- **Isolated restore into `saas_erp_staging`:** `3,441 ms` (`51` tables, `27` migrations, exact table counts matched: `tenants=2`, `users=3`, `customers=1`, `invoices=3`, `credit_debit_notes=3`, `payment_receipts=1`, `notifications=0`).
- **Pre-flight orphan & duplicate checks on `saas_erp_staging`:**
  - `cdn_missing_customer`: `0`
  - `cdn_missing_invoice`: `0`
  - `inv_missing_customer`: `0`
  - `pr_missing_invoice`: `0`
  - `dup_cdn_note_num`: `0`
  - `dup_po_num`: `0`
  - `dup_vendor_code`: `0`
  - `null_notifications`: `0`

---

## 3. Migration Execution & Constraint Verification Results

### A. Cloned Staging Database (`saas_erp_staging`)
- **Target verification:** `DB::connection()->getDatabaseName() === 'saas_erp_staging'` enforced prior to migration.
- **Execution command:** `php artisan migrate --force`
- **Total execution duration:** `11,277 ms` (`~11.28 s` including Artisan bootstrap).
- **Post-migration state:**
  - `migrations_applied`: `30` (`2026_12_01_000001`, `2026_12_05_000001`, `2026_12_06_000001` marked `[2] Ran`)
  - Foreign key constraints (`table_constraints` `FOREIGN KEY`): **`97`**
  - Unique constraints (`table_constraints` `UNIQUE`): **`25`**
  - Preserved business rows: `tenants=2`, `customers=1`, `invoices=3`, `credit_debit_notes=3`, `payment_receipts=1` (`0` data loss).

### B. Populated Multi-Tenant Synthetic Rehearsal (`saas_erp_staging_synthetic`)
Populated pre-migration schema with two tenants (`101`, `102`), customers (`201`, `202`), subordinate rows (`contacts` `301`/`302`, `ai_insights` `401`/`402`), duplicate cross-tenant `vendor_code='VND-001'` & `po_number='PO-SHARED-1'`, and an unowned global notification (`id=701`, `entity_type=NULL`):
- **Migration execution duration:** `11,154 ms` (`0` errors).
- **Backfill & NULL-tenant verification:**
  - `contacts.tenant_id`: `301 -> 101`, `302 -> 102` (exact parent tenant backfill)
  - `ai_insights.tenant_id`: `401 -> 101`, `402 -> 102` (exact parent tenant backfill)
  - `notifications.tenant_id`: `701 -> NULL` (**unowned notifications left `NULL`, zero guessed tenant assignments**)
- **Enforced constraint verification:**
  - Cross-tenant `VND-001` and `PO-SHARED-1` across Tenant `101` & Tenant `102`: **ALLOWED** (tenant-scoped uniqueness working)
  - Intra-tenant duplicate `PO-SHARED-1` insert on Tenant `101`: **REJECTED** (`dup_blocked=1`)
  - Orphan `vendor_id=999999` insert on `purchase_orders`: **REJECTED** (`fk_blocked=1`)

---

## 4. Backup & Disaster Recovery Rehearsal (`RTO` / `RPO`)

Executed timed backup-and-restore drill against migrated `saas_erp_staging_synthetic` + isolated `523`-file private storage:
- **Backup archive duration (`mysqldump` + `gzip -9` + storage ZIP):** `11,462 ms` (`11.46 s`)
  - DB archive size / SHA-256: `18,722 bytes` / `B5C821610B087848750BCE8C213D97AAB2ECAE2EEE48459F1E21C45980392C83`
  - Private storage archive size / SHA-256: `40,419,026 bytes` / `78DFA6BD833C7EDE57B8F490C497A4D46DF8E971BC4B99A9B9C31F0D733E1CCE`
- **Restore & verification duration into fresh `saas_erp_staging_restore` + restored storage (`Observed RTO at rehearsal scale`):** **`14,898 ms` (`14.90 s`)**
- **Post-restore parity checks:**
  - `migrations`: `pre=30`, `post=30`
  - `purchase_orders` count & sum: `pre=2 | 3150.00`, `post=2 | 3150.00`
  - `priv_count`: `pre=523`, `post=523`
  - Restored sample PDF SHA-256 vs source PDF: `sha_match=YES`
  - Post-restore application smoke (`APP_DEBUG=false`, `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`): `/up -> 200`, `/storage/documents/... -> 403`, `/tenants/101/logo -> 200`, `erp:generate-daily-actions -> rc=0`, `erp:send-daily-digest -> rc=0`.
- **Cleanup:** Disposable rehearsal schemas (`saas_erp_staging`, `saas_erp_staging_synthetic`, `saas_erp_staging_restore`) dropped after verification.
- **Runbook Updated:** [DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md](file:///V:/Projects/docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md) (Section 6).

---

## 5. Outstanding Blockers Before Production DB Migration

1. Obtain an authorized full backup dump of the real cloud/production database (`TiDB Cloud` / `Render` production DB), run `assertNoOrphansBeforeFk()` / `assertNoDuplicatesBeforeUnique()` queries against a real staging clone, and audit any existing non-null/null `notifications` rows in live production.
2. Verify MySQL TLS handshake (`MYSQL_ATTR_SSL_CA=/etc/ssl/certs/isrgrootx1.pem`, `MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=true`) from the staging container directly against the real remote DB host (`DB_PORT=4000`).
3. Provision automated encrypted off-site backups (`age`/GPG + private B2 backup bucket) before executing DDL on production.
