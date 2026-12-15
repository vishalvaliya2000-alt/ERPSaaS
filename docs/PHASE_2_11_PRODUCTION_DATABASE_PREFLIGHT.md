# Phase 2.11 — Production Database Preflight & Notification Ownership Analysis

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Database Identity Classification:** **Preflight Tooling Verified on Isolated `saas_erp_test` (MySQL `9.6.0`); Real Cloud Production Clone NOT Available**

---

## 1. Scope & Target Pending Migrations

This preflight covers the three pending production migrations:
1. `2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques`
2. `2026_12_05_000001_harden_database_integrity_constraints_and_indexes`
3. `2026_12_06_000001_add_missing_workflow_columns_phase24`

**Critical Blocker:** No authorized remote production database dump was provided in this environment. Running DDL or preflight on the real cloud dataset remains **externally blocked** until an operator exports a verified production snapshot and restores it into `saas_erp_staging`.

---

## 2. Automated Read-Only Preflight Command (`erp:migration-preflight`)

Phase 2.11 added [DatabaseMigrationPreflight.php](file:///V:/Projects/app/Console/Commands/DatabaseMigrationPreflight.php) (`php artisan erp:migration-preflight [--json] [--fail-on-unowned-notifications]`).

### Checks Performed Without Modifying Any Rows
- **Database Identity & Version:** Reports active driver, database name, server version, and status (`Ran` / `Pending`) for the 3 target migrations without logging credentials.
- **Orphan Foreign-Key Scan (`20` Parent-Child Relationships):** `contacts`, `ai_insights`, `courier_shipments`, `document_versions`, `sales_orders`, `invoices`, `payment_receipts`, `commercial_shipments`, `commercial_shipment_items`, `sales_order_items`, `invoice_items`, `quotation_items`, `samples`, `production_batches`, `product_documents`, `product_document_shares`, `credit_debit_notes`, and `purchase_orders`.
- **Cross-Tenant Reference Scan (`7` Links):** Verifies `child.tenant_id == parent.tenant_id` across `sales_orders`, `invoices`, `payment_receipts`, `commercial_shipments`, `credit_debit_notes`, `purchase_orders`, and `product_documents`.
- **Duplicate Tenant-Scoped Uniques (`7` Composite Unique Groups):** Checks `(tenant_id, lr_number)`, `(tenant_id, awb_number)`, `(tenant_id, note_number)`, `(tenant_id, po_number)`, `(tenant_id, vendor_code)`, `(tenant_id, invoice_number)`, `(tenant_id, customer_code)`.
- **Notification Ownership Audit:** Groups `notifications` by `category`, checks `entity_type`/`entity_id` against authoritative tenant parents (`CUSTOMER`, `INVOICE`, `SALES_ORDER`, `COMMERCIAL_SHIPMENT`, `SAMPLE`, `QUOTATION`, `LEAD`, `PRODUCT`, `CREDIT_DEBIT_NOTE`, `PURCHASE_ORDER`), and distinguishes authoritative tenant matches from unknown/global notifications (**left `NULL` / unassigned; fails closed**).

---

## 3. DDL Rollback Limitation & Recovery Strategy

Because MySQL commits DDL statements implicitly per `ALTER TABLE` / `DROP INDEX` / `ADD CONSTRAINT`:
- If `2026_12_01_000001` or `2026_12_05_000001` aborts partway through execution, running `php artisan migrate:rollback` is **unsafe** and may fail on partially applied indexes/FKs or cross-tenant duplicate data.
- **Mandatory Recovery Strategy:** Capture an `age`-encrypted + SHA-256 verified backup before running migrations (`ops/backups/backup-database.sh`) and recover from that verified snapshot (`ops/backups/verify-restore-drill.sh` pattern / runbook Section 5) rather than relying on `migrate:rollback`.

---

## 4. Exact Execution Sequence on External Staging Clone

1. Export verified remote production backup (`mysqldump --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF`) and verify `.sha256`.
2. Restore into isolated `saas_erp_staging` (`docker-compose.staging.yml` with `RUN_DB_MIGRATIONS=false`).
3. Run `php artisan erp:migration-preflight --json` and record table counts, zero blockers, and notification breakdown.
4. Execute `php artisan migrate --force` and verify all `30` migrations ran, post-migration row parity, and application smoke flows.

---

## 5. Production Safety Confirmation

- `saas_erp` was **not** modified; all `3` target migrations remain `Pending`.
