# Performance Optimization Report

**Date:** 2026-12-23  
**Branch / Base Commit:** `main` (`c989bea`)  
**Environment:** Windows, PHP 8.5.12 (OPcache enabled), MySQL 9.6.0  
**Database:** Isolated `saas_erp_test` only (`saas_erp` untouched)  
**Test Dataset (2 tenants, deterministic seed):**
- `tenants`: 2 (`perf-tenant-alpha`, `perf-tenant-beta`)
- `customers`: 25 (15 / 10)
- `products`: 30 (18 / 12)
- `transporters`: 10 (6 / 4)
- `sales_orders`: 60 (36 / 24)
- `commercial_shipments`: 100 (60 / 40)
- `invoices`: 120 (72 / 48)
- `payment_receipts`: 80 (48 / 32)
- `credit_debit_notes`: 30 (18 / 12)
- `business_documents`: 40 (25 / 15)

---

## 1. Before vs After Benchmark Results

All measurements were captured using an identical CLI HTTP-Kernel harness (`DB::listen` + `hrtime(true)`) against the exact same seeded `saas_erp_test` dataset.

| Scenario | Before Queries (Dup) | After Queries (Dup) | Query Delta | Before DB (ms) | After DB (ms) | DB Delta | Before HTTP (ms) | After HTTP (ms) | HTTP Delta |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Dashboard `/` (cold cache) | 149 (74) | 117 (50) | -32 (-21.5%) | 210.74 | 94.55 | -55.1% | 2956.52 | 340.91 | -88.5% |
| Dashboard `/` (warm cache) | 102 (28) | 80 (14) | -22 (-21.6%) | 82.29 | 58.57 | -28.8% | 251.35 | 167.32 | -33.4% |
| Clients `/customers` | 42 (9) | 31 (0) | -11 (-26.2%) | 35.50 | 21.10 | -40.6% | 483.95 | 101.42 | -79.0% |
| Client Profile `/customers/{c}` | 53 (5) | 49 (4) | -4 (-7.5%) | 38.77 | 30.17 | -22.2% | 123.85 | 88.10 | -28.9% |
| Sales Orders `/orders` | 22 (0) | 20 (0) | -2 (-9.1%) | 17.77 | 15.65 | -11.9% | 94.88 | 77.96 | -17.8% |
| Invoices `/invoices` | 57 (11) | 51 (7) | -6 (-10.5%) | 42.67 | 44.48 | +4.2% | 171.81 | 169.64 | -1.3% |
| Products `/products` | 11 (0) | 9 (0) | -2 (-18.2%) | 9.56 | 6.19 | -35.3% | 57.75 | 48.44 | -16.1% |
| Client Ledger `/customers/{c}/ledger` | 14 (1) | 12 (1) | -2 (-14.3%) | 10.36 | 7.49 | -27.7% | 28.99 | 21.52 | -25.8% |
| Transport Ledger `/transporters/{t}/ledger` | 18 (0) | 16 (0) | -2 (-11.1%) | 12.02 | 10.56 | -12.1% | 35.80 | 30.64 | -14.4% |
| Shipments `/shipments` | 29 (4) | 23 (0) | -6 (-20.7%) | 22.66 | 15.22 | -32.8% | 92.55 | 73.38 | -20.7% |
| Excel Export `/excel/export?type=master` | 11 (1) | 11 (1) | 0 (0.0%) | 9.63 | 8.79 | -8.7% | 3558.11 | 172.38 | -95.2% |
| Ledger Export `/customers/{c}/ledger/export` | 11 (1) | 11 (1) | 0 (0.0%) | 5.95 | 5.83 | -2.0% | 111.39 | 14.25 | -87.2% |

> **Note:** First-run HTTP times for Dashboard (cold) and Excel Export include PHP/Blade/PhpSpreadsheet autoloading warmup in the initial baseline pass. Query counts, duplicate counts, and DB timings are deterministic and directly comparable.

---

## 2. Demonstrated Bottlenecks Fixed

1. **Per-Request `information_schema.columns` Queries (`Schema::hasColumn`)**
   - `AppServiceProvider` called `Schema::hasColumn('notifications', 'tenant_id')` on every authenticated page render (often the single slowest query on `/orders`, `/invoices`, `/shipments`, and ledgers). Removed the redundant schema check inside the existing `try/catch`, and skipped the extra `COUNT(*)` query when fewer than 15 unread notifications are returned.
   - `DashboardAnalyticsService` called `Schema::hasColumn(...)` repeatedly for `invoices.salesperson_id`, `customers.public_id`, and `products.public_id`. Added per-instance memoization (`hasColumnCached()`).

2. **N+1 Queries Eliminated**
   - **`DashboardController::index()`**: Eager-loaded `lrDocument` on `$activeShipments`, eliminating 6x N+1 `exists(select business_documents...)` queries triggered by `CommercialShipment::getLrUrlAttribute()`.
   - **`CustomerController::index()`**: Eager-loaded `salesOrders.paymentReceipts`, eliminating 8x N+1 `SUM(amount_received)` queries inside `unadjustedAdvanceAmount()`.
   - **`InvoiceController::index()`**: Eager-loaded `salesOrder.paymentReceipts` and `items.salesOrderItem.salesOrder.paymentReceipts` on `$shipments`, eliminating 4x N+1 `payment_receipts` queries.

3. **Duplicate Eager Loads & Redundant Aggregates Consolidated**
   - **`CustomerController::index()` & `show()`**: Removed duplicate `invoices.creditNotes` + `invoices.debitNotes` eager loads where `invoices.creditDebitNotes` is already loaded (reusing `Invoice` accessor support). Reused `$customers->total()` when unfiltered instead of firing a second `COUNT(*)`.
   - **`ShipmentController::index()`**: Consolidated 5 separate `CommercialShipment::count()` queries into 1 `GROUP BY status` query.
   - **`InvoiceController::index()`**: Consolidated 3 separate `PaymentReceipt::count()` queries into 1 `selectRaw` conditional aggregate query, and narrowed `$allInvoicesForMetrics` column selects (`customer:id,public_id,company_name`, `creditDebitNotes:id,invoice_id,note_type,status,total_amount`).
   - **`DashboardController::index()`**:
     - Reused `COUNT(*)` from `$invoicePulse` for `$totalInvoicesCount`.
     - Combined `Lead` count + pipeline value sum into 1 query.
     - Narrowed column selects on `$futureTasks` and `$completedTodayTasks`.
     - Replaced full hydration of `$dispatchedNotInvoiced` with `count()` + `take(3)`.
     - Replaced full hydration of `$deliveredPendingPaymentCount` with a single SQL `whereExists` + `leftJoinSub($cdnAgg)` query.
     - Combined `$overdueInvoices` and `$dueSoonInvoices` into 1 query partitioned in PHP.
     - Passed `$includeUserSummary = false` to `DashboardAnalyticsService::getAllAnalytics()` inside `Cache::remember(...)` so user-scoped sales summary is computed only once outside the tenant cache.
   - **`DashboardAnalyticsService`**:
     - Replaced full `Invoice` hydration in `getKpis()` with a single SQL `leftJoinSub($cdnAgg)` aggregate query for `outstanding_ar` and `overdue_ar`.
     - Consolidated `sales_orders`, `sales_order_items`, and `leads` KPI `count()` + `sum()` pairs into single `selectRaw` queries.
     - Unified `creditNotes`/`debitNotes` eager loads into `creditDebitNotes` in `getTopCustomersBySales()` and `getReceivablesAging()`.

---

## 3. `EXPLAIN ANALYZE` Findings & Composite Indexes

Migration: [`database/migrations/2026_12_23_000001_add_performance_composite_indexes.php`](../database/migrations/2026_12_23_000001_add_performance_composite_indexes.php)  
All indexes are tenant-leading (`tenant_id` first) and verified reversible via `migrate` -> `migrate:rollback --step=1` -> `migrate` on `saas_erp_test`.

| Table | Index Name | Columns | Purpose |
|---|---|---|---|
| `invoices` | `idx_inv_tenant_date` | `(tenant_id, invoice_date)` | FY & monthly invoice date-range scans |
| `invoices` | `idx_inv_tenant_status_due` | `(tenant_id, status, due_date)` | Overdue/pending invoice filtering & sorting |
| `invoices` | `idx_inv_tenant_sp_date` | `(tenant_id, salesperson_id, invoice_date)` | User monthly sales summary KPI |
| `credit_debit_notes` | `idx_cdn_tenant_inv_status` | `(tenant_id, invoice_id, status)` | Invoice-note aggregation & standalone note lookup |
| `payment_receipts` | `idx_rcp_tenant_mode_date` | `(tenant_id, payment_mode, receipt_date)` | Bank collections excluding `ADVANCE_OFFSET` |
| `payment_receipts` | `idx_rcp_tenant_so_mode` | `(tenant_id, sales_order_id, payment_mode)` | PO unadjusted advance offset sums |
| `commercial_shipments` | `idx_shp_tenant_status_date` | `(tenant_id, status, shipment_date)` | Active/status shipment counts & feeds |
| `sales_orders` | `idx_so_tenant_status_date` | `(tenant_id, status, order_date)` | Open/unshipped PO filtering & ordering |
| `followup_tasks` | `idx_ft_tenant_status_due` | `(tenant_id, status, due_date)` | Decision queue pending due-date scan |
| `sales_order_items` | `idx_soi_tenant_status` | `(tenant_id, status)` | Pending/partial fulfillment aggregation |

### Verified `EXPLAIN ANALYZE` Improvements (MySQL 9.6.0)
- **`credit_debit_notes` aggregation (`cdn_by_tenant_inv` & `inv_pulse` subquery):**
  - *Before:* `Aggregate using temporary table` + `Table scan on <temporary>` using `credit_debit_notes_tenant_id_note_number_index`.
  - *After:* `Group aggregate` using `idx_cdn_tenant_inv_status (tenant_id = 1)` with Index Condition Pushdown (`status <> 'CANCELLED'`). Temporary table eliminated.
- **`commercial_shipments` status count (`shp_count_status`):**
  - *Before:* `Aggregate using temporary table` + `Table scan on <temporary>` (`0.206 ms`).
  - *After:* `Group aggregate` with **Covering index lookup** on `idx_shp_tenant_status_date` (`0.062 ms`, **3.3x faster**). Temporary table eliminated.
- **`followup_tasks` pending queue (`task_pending_due`):**
  - *Before:* `Sort: followup_tasks.due_date` + `Filter` scanning all 15 tenant rows via `followup_tasks_tenant_id_index`.
  - *After:* `Index range scan` on `idx_ft_tenant_status_due` scanning only the 8 matching rows. Filesort eliminated.
- *Cost-based optimizer note:* On the small synthetic dataset (72 invoices / 36 orders / 48 receipts), MySQL legitimately prefers the existing narrow `(tenant_id, *_number)` unique indexes when nearly all rows match the range. At production scale across multiple financial years, the new composite indexes become selective and avoid full-tenant scans.

---

## 4. MySQL Views Evaluation

**Decision: No MySQL views were added.**

- **Tenant isolation safety:** Laravel's `BelongsToTenant` global scope enforces `tenant_id` filtering on Eloquent models. Querying a MySQL view bypasses model global scopes and requires every caller to remember manual `WHERE tenant_id = ?`, creating a tenant-leak risk.
- **Optimization fidelity:** Derived SQL subqueries (`leftJoinSub($cdnAgg)` in `DashboardController` and `DashboardAnalyticsService`) push predicates directly into the base tables with full composite index usage and zero view definer/materialization overhead.

---

## 5. Caching Evaluation

- **Existing tenant-scoped cache retained:** `DashboardController::index()` caches tenant analytics under `dashboard_analytics_{$tenantId}` with a 60s TTL. User-scoped monthly sales KPIs (`getUserMonthlySalesSummary`) remain strictly **outside** the tenant cache so users never see another user's sales figures.
- **No speculative caching added to ledgers/listings:** Client ledger, transport ledger, invoices, and customer balances reflect live payments, advances, and credit/debit notes. With query counts down to 9–31 queries (6–21 ms DB time), caching these financial views would risk stale balance bugs with minimal latency gain.

---

## 6. Remaining Optimization Opportunities

1. **`DashboardAnalyticsService` SQL aggregation:** `getYearlySalesTrend`, `getMonthlySalesTrend`, `getProductMonthlySalesQty`, `getTopProductsByRevenue`, and `getCollectionsVsOutstanding` still hydrate Eloquent `Invoice`/`InvoiceItem` collections on cold cache. Converting these to `GROUP BY` SQL queries would cut cold-cache dashboard queries from 117 to ~45–55.
2. **Event-driven cache invalidation:** Explicitly forget `dashboard_analytics_{$tenantId}` on invoice/receipt/note/order mutations so dashboard charts reflect updates immediately even within the 60s TTL window.
3. **Streamed CSV/XLSX exports:** For tenants exceeding 10,000 rows, switch `CustomersExport`, `InvoicesExport`, and `SalesOrdersExport` to `FromQuery` + chunking (`WithChunkReading`) to cap peak PHP memory.
4. **Static dashboard asset/cache note:** `Dashboard (warm cache)` still executes `DashboardController`'s non-cached operational pulse queries; further deduplicating `$salesOrder` / `$product` eager loads in `DashboardController::index()` would reduce warm-cache queries further.
