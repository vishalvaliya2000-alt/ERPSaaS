# Phase 2.8 — Remaining Audit Findings Register & Prioritization

**Repository:** `V:\Projects`  
**Branch:** `security/critical-remediation`  
**Baseline Audited:** `05f404f` / `ca176ad7060a1f19e953e63140d9e7a7a90afc2b`  
**Reference Baseline:** [PROJECT_COMPREHENSIVE_AUDIT_REPORT.md](file:///V:/Projects/PROJECT_COMPREHENSIVE_AUDIT_REPORT.md) (98 consolidated findings) + Phase 2.5 / 2.6.1 / 2.7.2.3 state

---

## 1. Reconciliation Summary (Baseline Entering Phase 2.8 Step 4)

Historical Phase 2.5 counts (`55 Resolved / 13 Partially Resolved / 29 Open / 0 Not Reproducible / 1 Operational Manual`) were re-verified directly against current source code, tests, migrations, and CI results:

- **`DB-M07` (`config/database.php` MySQL SSL / portable config):** Already moved from historical Partial/Resolved to **RESOLVED** after Phase 2.7.2.3 commit `ca176ad` (loopback vs remote SSL CA handling, `ATTR_SSL_VERIFY_SERVER_CERT => true` default when CA active, portable `/etc/ssl/certs/...`, and verified on MySQL 8.4 Linux CI).
- **Previously `55` Resolved findings verified intact** across Phases 1.0–2.7.2.3 (zero regressions introduced; 261/261 Pest tests passing on both local SQL/MySQL test environment and GitHub Actions MySQL 8.4).
- **Remaining non-resolved items entering Phase 2.8 Step 4:**
  - **Partially Resolved:** `12` finding groups (with `DB-M07` fully resolved, plus `API-M11` / `SEC-M02` / `SEC-M06` / `SEC-M05` / `FUNC-M01` / `FUNC-M04` / `FUNC-M06` / `UI-C03` / `UI-H09` / `UI-H10` / `PERF-H07` / `SEC-L02..L04`)
  - **Open:** `29` finding groups (plus operational staging/production items)
  - **Not Reproducible (with confirmed framework protection):** `0` (+ `orWhere` TenantScope note verified safe in Laravel 13)
  - **Needs Manual / Staging Validation:** Execution of the `3` pending production migrations + migration of `523` confidential files out of `storage/app/public`.

*(Note: Individual Low sub-items grouped in the original 98-row table under `SEC-L01..L04`, `DB-L01..L04`, `API-L01..L06`, `UI-L01..L06` are tracked explicitly below alongside every parent ID so zero findings are skipped.)*

---

## 2. Already-Resolved Findings (56 Historical Groups Verified Intact)

All of the following original audit findings have verified implementations and/or regression tests on `security/critical-remediation` and were **not reopened**:

- **Security & Auth:** `SEC-C01` *(code/new writes private `local`/`b2`, storage route hardened, `entrypoint.sh` symlink guard verified in Linux CI; legacy 523 file cutover tracked operationally)*, `SEC-C02` (`TenantPolicy` + `TenantController` RBAC), `SEC-C03` (`/cache-clear` removed from web routes), `SEC-H01` (RBAC + controller authorization helpers across domain controllers), `SEC-H02` (SVG sanitized / raster hardening + `tenants.logo` delivery), `SEC-H03` (`@js()` / `Js::from()` XSS hardening in Blade), `SEC-H04` (`throttle:share-verify` on public PIN verification), `SEC-H05` (`tenantExists`/`tenantUnique` across controllers), `SEC-H06` (Spatie roles authoritative over legacy `users.role`), `SEC-H07` (2FA secret/recovery codes gated behind `password.confirm` / enrollment flow), `SEC-H08` (`trustProxies` env-configurable without wildcard default, `$user->is_active` enforced at middleware & passkey auth, Passkey login/profile UI integrated), `SEC-M01` (`sanitizeZipFilename()` Zip Slip guard), `SEC-M03` (TLS peer/host verification + `CaBundle` in `TransporterTrackingService`), `SEC-M08` (`sanitizeExcelCell()` formula neutralization across all 4 exports), `SEC-L01` (tenant-scoped tracking cache key + URL encoding).
- **Database Integrity & Financial Math:** `DB-C01`–`DB-C06` (Phase 2.3/2.4 migrations + `BelongsToTenant` CLI explicit-tenant support + `TenantSequenceService` + `restrictOnDelete` + `lockForUpdate`), `DB-H01` (`SalesOrder::totalInvoicedAmount()`, negative AR preserved without clamping to 0, C/D note validation, missing `product_id` rejected), `DB-H04` (`User::tenants()` fixed to `BelongsToMany` + Spatie/pivot sync), `DB-M01` (`DB::afterCommit` file deletion in `DocumentController`/`ProductDocumentController`), `DB-M03` (20 composite `(tenant_id, ...)` indexes in `2026_12_05_000001`), `DB-M06` (multi-PO `ShipmentController::update`), `DB-M07` (`config/database.php` portable TLS + loopback MySQL 8.4 fix in `ca176ad`).
- **Functional & Workflow:** `FUNC-C01` (`has_specification`/`has_spec` & `primaryPhoto` fixed), `FUNC-C02` (`CommandPalette` `salesOrder.customer`), `FUNC-C03` (Quotation `customer_id` capture & SO conversion), `FUNC-C04` (Invoice edit `material_subtotal`, `other_charges`, PDF regen), `FUNC-H01` (Quick-Add prospect `next_action`), `FUNC-H02` (Sample `next_action`/`lead_id`/`remarks`), `FUNC-H03` (Production batches visible + same-day sequence + dispatch inventory deduction), `FUNC-H04` (`ADVANCE_PENDING` preservation on SO update), `FUNC-H06` (`products.tax_rate`), `FUNC-H07` (`AssistantController` column names `production_date`/`batch_qty`/`product_code`/`gst_number`), `FUNC-M03` (`PipelineController` conversion & `logActivity`).
- **API, Performance & UI:** `API-H01` (`bootstrap/app.php` exception redaction), `API-H08` (`GenerateDailyActionsCommand` preserves completed/snoozed tasks), `API-M01` (most mutating routes validated; remaining 3 minor endpoints tracked below), `API-M02` (`GET /` & `GET /customers/{id}` write-free), `API-M10` (`CreditDebitNoteController` customer-invoice equality check), `PERF-C01`–`PERF-C04` (`DashboardAnalyticsService` SQL rewrite, single-pass `ExecutivePulse`, write-free `GET /`, `InvoiceController::index` N+1 fix), `PERF-H04` (domain cache invalidation), `PERF-H06` (write-free `Customer::show()`), `PERF-H08` (`GenerateDailyActionsCommand` eager load), `PERF-M01` (targeted `AppServiceProvider` composer without static state), `UI-C02` (Product Share modal on `products/show`), `UI-C04` (Orders validation `newItems` restore), `UI-H06` (Tasks `quickAddTab`), `UI-H07` (Receipt `step="0.01"`), `UI-H08` (Shipment conditional required fields), `UI-H12` (C/D Note print voucher total), `QA-H01` (261-test Pest + MySQL 8.4 GitHub Actions suite).

---

## 3. Detailed Remaining Findings Register (`PARTIALLY RESOLVED`, `OPEN`, `MANUAL/STAGING`)

### A. Security, Auth & Infrastructure

| ID | Category | Historical Status | Verified Status Before Step 4 | Current Evidence in `V:\Projects` | Target Phase 2.8 Action |
|---|---|---|---|---|---|
| **SEC-M02** | High Security / Error Handling | Partial | **PARTIALLY RESOLVED** | `bootstrap/app.php:67-76` gates global exceptions on `config('app.debug')`, **but** `CreateNewUser.php:116` and 15+ controller `catch` blocks (`CreditDebitNoteController:374,378,475`, `CustomerController`, `DocumentController`, `ExcelController`, `InvoiceController`, `OrderController`, `PipelineController`, `ProductController`, `ProductDocumentController`, `ProductionController`, `QuotationController`, `SampleController`, `ShipmentController`, `TaskController`, `TenantController`, `TransporterController`, `VendorController`) still return raw `$e->getMessage()` when `APP_DEBUG=false`. | **Fix in Step 4** via shared `Controller::safeExceptionMessage()` + redact `CreateNewUser` message. |
| **SEC-M04** | Medium Security / Crypto | Open | **OPEN** | `app/Services/WhatsAppSignalCryptoService.php:26,44,90` still has fallback `'base64:SAAS_ERP_ENCRYPTION_KEY_2026'`, uses `openssl_random_pseudo_bytes()`, and trusts attacker-supplied envelope `aad`. `organization/settings.blade.php:236-247` displays a static `Signal Protocol Active` card. | **Fix in Step 4**: fail closed on missing `app.key`, switch to `random_bytes()`, enforce active-tenant AAD verification, and clarify settings status label. |
| **SEC-M05** | Medium Security / Headers & Content-Disposition | Partial | **PARTIALLY RESOLVED** | `SecurityHeaders` (`nosniff`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `HSTS`) is live in `web`. Still open: `ProductDocumentController:440` (`addslashes` in `Content-Disposition` instead of `HeaderUtils::makeDisposition`), no `CSP`, and layouts use unpinned Tailwind/Chart.js CDNs without SRI (`@vite` migration deferred). | **Partial Fix in Step 4** (`HeaderUtils::makeDisposition`); CDN/`@vite` CSP deferred to UI build track. |
| **SEC-M06** | Auth & Password Lifecycle | Partial | **PARTIALLY RESOLVED** | Fortify `UpdateUserPassword`/`ResetUserPassword` check `Password::default()` & inactive tenants; `AuthController::logout` invalidates session. Still open: `CreateNewUser.php:41` (`min:6`), `AuthController.php:71,176` (`min:6`), `TenantController.php:168` (`min:6`), password update/reset does not rotate `remember_token`, and `MustVerifyEmail` is not enabled. | **Fix in Step 4**: enforce `min:8` (`Password::default()`) across `CreateNewUser`, `AuthController`, `TenantController`; rotate `remember_token` on password change/reset; keep `MustVerifyEmail` documented as product/SMTP prerequisite. |
| **SEC-M07** | Infrastructure / Container | Open | **OPEN** | `docker/entrypoint.sh:73` still runs `chmod -R 777 /var/www/html/storage /var/www/html/bootstrap/cache /var/www/html/database`. | **Fix in Step 4** (`chmod -R 775` matching `www-data:www-data` ownership, `664` on SQLite file), verified by GitHub Actions Docker job. |
| **SEC-M09** | Security / Mass Assignment | Open | **OPEN** | `app/Models/User.php:22-34` still exposes `tenant_id`, `role`, `is_active`, `two_factor_secret`, `two_factor_recovery_codes`, `two_factor_confirmed_at` in `$fillable`. | **Fix in Step 4**: remove privileged fields from `User::$fillable` and update authorized callers (`CreateNewUser`, `AuthController`, `TenantController`, seeders/tests) to explicit `forceFill()`. |
| **SEC-L02** | Low Security / Links | Open *(grouped)* | **OPEN** | `33` `target="_blank"` anchors across Blade views lack `rel="noopener noreferrer"`. | **Fix in Step 4**. |
| **SEC-L03** | Low Security / Share Scope | Open *(grouped)* | **OPEN** | `ProductDocumentShare::getDocuments()` (`:86`) and `ProductDocumentController` (`:801,832`) treat `selected_document_ids = []` identically to `null` (all documents allowed). | **Fix in Step 4**: treat `is_array($selected_document_ids) && empty(...)` as zero documents while preserving `null` = all documents. |
| **SEC-L04** | Low Security / Upload Ext | Open *(grouped)* | **OPEN** | `DocumentController:109,364`, `DocumentTransactionService:62,136,199`, `DocumentParserService:24` use `$file->getClientOriginalExtension()` before fallback rather than MIME-derived `$file->extension()`. | **Fix in Step 4** where `UploadedFile::extension()` is available. |

### B. Functional, Backend & Validation

| ID | Category | Historical Status | Verified Status Before Step 4 | Current Evidence in `V:\Projects` | Target Phase 2.8 Action |
|---|---|---|---|---|---|
| **FUNC-M01** | Functional / Documents | Partial | **PARTIALLY RESOLVED** | `DocumentController::{parse,store,newVersion}` and much of `DocumentParserService` remain unrouted; `DocumentParserService:259` uses `rand(100,999)` fallback code and logs exceptions cleanly. | **Fix in Step 4**: harden remaining `DocumentParserService` helpers (`Str::upper(Str::random(4))`), cap decompress size if called; keep UI document upload parser redesign out of scope. |
| **FUNC-M02** | Functional / C/D Notes | Open | **OPEN** | `CreditDebitNoteController.php:29` captures `$request->query('customer_id')` and never filters `$query`; `credit_debit_notes/show.blade.php:21` links to `/invoices?q=...` while `invoices/index.blade.php:1363` hardcodes `searchQuery: ''`. | **Fix in Step 4** + regression test! |
| **FUNC-M04** | Functional / Dashboard | Partial | **PARTIALLY RESOLVED** | Hardcoded `'po-132'` was removed, and analytics math uses DB queries; regex inference on task titles (`DashboardController:157-170`) & hidden `SCHEDULED` widget details remain low-risk design behavior. | **Leave as PARTIALLY RESOLVED / Low** (avoid altering dashboard UX semantics without product sign-off). |
| **FUNC-M05** | Functional / Tasks | Open | **OPEN** | `TaskController` & `tasks/index.blade.php` lack task edit, delete, snooze controls (`snooze_until` column unused), and priority filter UI. | **Defer** (feature expansion / UI workflow). |
| **FUNC-M06** | Core / Random Refs | Partial | **PARTIALLY RESOLVED** | Core Orders/Invoices/Quotations/Shipments/Production now use atomic `TenantSequenceService`, **but** `CreateNewUser.php:60` and `DocumentParserService.php:259` still use `rand(100, 999)`. | **Fix in Step 4** using `Str::random(...)`. |
| **FUNC-M08** | Excel Scope | Open | **OPEN** | Exports cover 4 modules (`Customers`, `Products`, `SalesOrders`, `Invoices`); no import workflows. | **Chunked streaming fixed via `PERF-H07`**; additional module sheets / importers deferred as feature scope. |
| **API-H07** | Backend / Latency | Open | **OPEN** | Live carrier HTTP scraping, DomPDF rendering, and ZIP generation execute synchronously inside web requests (carrier timeouts reduced vs initial audit, but no queue worker setup). | **Defer** (requires production queue workers + Supervisor/Horizon infra). |
| **API-H09** | Backend / Cron | Open | **OPEN** | `SendDailyDigestCommand.php:191-200` writes executive summary to console stdout and `ActivityLog` only; zero Mail/WhatsApp notification dispatch. | **Defer** (requires configured SMTP/Mailtrap/WhatsApp credentials in staging/prod). |
| **API-M01** | Backend / Validation | Partial | **PARTIALLY RESOLVED** | `PipelineController::updateStage`, `TaskController::complete`, `ProductDocumentController::createShare` now validate inputs. Still unvalidated: `DocumentController::checkDuplicate`, `ProductDocumentController::reorderPhotos`, `DashboardController::analytics`. | **Fix in Step 4**: add strict request validation on those 3 endpoints. |
| **API-M03** | Backend / REST | Open | **OPEN** | Mixed JSON response shapes and `POST` verbs used for legacy updates/deletes tied to Blade forms. | **Defer** (breaking route contract refactor). |
| **API-M05** | Backend / Logs | Open | **OPEN** | 10+ controllers log `$request->all()` on catch, potentially logging passwords/tokens/PII to single unrotated log (`config/logging.php` defaults to `single`). | **Fix in Step 4**: add `Controller::safeRequestLogContext()` replacing raw `$request->all()` in controllers. |
| **API-M06** | Dashboard / Math | Open | **OPEN** | Minor edge-case filter discrepancies (`product_id` not applied on collection series, funnel percentage normalization). | **Defer** to preserve Phase 2.4/2.5 locked dashboard KPI parity (`KPI_CHECK`). |
| **API-M11** | Product Docs | Partial | **PARTIALLY RESOLVED** | `getDocuments()` (`:45,63`) already safely returns `$previewUrl` for private/local disks. Still open: `Storage::get()` buffering (tracked under `PERF-H07`) and orphan disk cleanup on DB transaction failure. | **Fix in Step 4** (clean up uploaded file on catch + stream responses). |
| **API-L01..L06** | Backend / Hygiene | Open *(grouped)* | **OPEN** | `routes/console.php` lacks `->withoutOverlapping()`, empty `catch` blocks, dead legacy `AuthController` UI stubs (`showLogin`/`showRegister`), `config/mail.php` null timeout. | **Partial Fix in Step 4**: add `->withoutOverlapping()` in `routes/console.php`; leave legacy method pruning careful where routes/tests may inspect them. |

### C. Database Integrity & Performance

| ID | Category | Historical Status | Verified Status Before Step 4 | Current Evidence in `V:\Projects` | Target Phase 2.8 Action |
|---|---|---|---|---|---|
| **DB-M04** | Database / Lifecycle | Open | **OPEN** | Zero `SoftDeletes` columns/traits on domain models (mitigated for data safety by `restrictOnDelete()` FKs in `2026_12_05_000001`). | **Defer** (broad schema/query-scope impact across 35 models). |
| **DB-M05** | Operational Readiness | Open *(Staging/Prod)* | **OPEN** | [DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md](file:///V:/Projects/docs/DATABASE_BACKUP_AND_RECOVERY_RUNBOOK.md) created in Phase 2.6, but automated encrypted cron/managed backups are not yet provisioned on host/cloud. | **Tracked in Staging Readiness Report** (operational prerequisite). |
| **DB-L01..L04** | Low DB Hygiene | Open *(grouped)* | **OPEN** | Historical duplicate migration timestamp `2026_10_03_000001`, seeding inside `2026_09_12_165000`, `decimal(12/14/15,2)` mix. | **Accept as historical** (already applied on production `saas_erp`; never rewrite historical migrations). |
| **PERF-H01** | Performance / Pagination | Open | **OPEN** | Only `CustomerController` (`12`) and `CreditDebitNoteController` (`25`) paginate; other 12 index controllers load full tenant rows (`->get()`). | **Defer** (couples tightly with Blade `@js(...)` client search arrays across 12 views; pagination without updating client search filters would hide unrendered pages). |
| **PERF-H02** | Performance / Assistant | Open | **OPEN** | `AssistantController.php:51,66` loads all `Customer` (with orders/items/invoices/samples) and `Product` rows into PHP before text matching. | **Fix in Step 4** (pre-filter / lightweight matching or limit eager loads safely while preserving exact intent matching). |
| **PERF-H03** | Performance / Assets | Open | **OPEN** | Layouts (`app.blade.php`, `guest.blade.php`) load Tailwind Play CDN + global Chart.js instead of built `@vite` bundle. | **Defer** (paired with `UI-C01` Tailwind v4 migration). |
| **PERF-H05** | Performance / Views | Open | **OPEN** | Dual Cards+Table DOM rendering & repeated inline `@js($model)` serialization in large Blade views. | **Defer** (UI architecture refactor). |
| **PERF-H07** | Performance / Streaming | Partial | **PARTIALLY RESOLVED** | `DocumentController::preview`, `InvoiceController`, `ShipmentController`, `TenantController` stream with `readStream()`, **but** `ProductDocumentController::preview` (`:436`) & ZIP builders (`:491`) use `Storage::get()`, and all 4 `App\Exports\*` use `FromCollection`/`FromArray` (`all()`/`get()`). | **Fix in Step 4**: stream `ProductDocumentController` previews & temp-file ZIPs (`readStream()`); convert all 4 exports to `FromQuery` + `WithCustomChunkSize(500)`. |

### D. UI / UX (Consolidated Open / Partial Groups)

| ID | Category | Historical Status | Verified Status Before Step 4 | Current Evidence in `V:\Projects` | Disposition |
|---|---|---|---|---|---|
| **UI-C01** | UI / CSS Pipeline | Open | **OPEN** | Layouts load Tailwind v3 Play CDN (`cdn.tailwindcss.com`); views still contain Tailwind v4 classes (`shadow-2xs`, etc.). | **Defer** to dedicated Frontend/Vite sprint (outside security/integrity closure scope). |
| **UI-C03** | UI / Search | Partial | **PARTIALLY RESOLVED** | Livewire `CommandPalette` fixed in Phase 2.4; legacy header search DOM remnants remain in `layouts/app.blade.php`. | **Defer** (non-blocking layout cleanup). |
| **UI-H01..H05** | UI / A11y, Forms, Tables, Contrast, Nav | Open | **OPEN** | Teleported modals lack consistent `role="dialog"`/`Escape`; POST forms lack uniform `isSubmitting`; 14 views still use `<table>`; `quotations/samples/production` use `text-brand-600`; 5 modules absent from primary nav. | **Defer** (UI overhaul; track contrast quick-wins separately if low-risk). |
| **UI-H09..H11, H13** | UI / Placeholders, Errors, Theme, Components | Partial / Open | **PARTIAL / OPEN** | Dummy GSTIN in Pipeline already removed (Phase 2.5); hardcoded personal defaults/WhatsApp placeholder strings remain in a few templates; `$tenantTheme` unused; ~95% component library unused. | **Fix misleading Signal badge** with `SEC-M04`; rest deferred to UI polish track. |
| **UI-M01..M05, UI-L01..L06** | UI / Medium & Low Polish | Open | **OPEN** | `slate-*`/`neutral-*` drift, native `confirm()`, mobile responsive table spacing, minor dead Alpine properties. | **Defer** (non-security visual polish). |

### E. Operational / Staging Validation Gate

| ID | Category | Verified Status | Evidence |
|---|---|---|---|
| **OPS-STAGING-01** | Database & Storage Cutover | **NEEDS MANUAL / STAGING VALIDATION** | `3` pending migrations (`2026_12_01_000001`, `2026_12_05_000001`, `2026_12_06_000001`) unexecuted on `saas_erp`; `523` confidential files + `4` logos (`528` total files) remain in `storage/app/public`; B2 credentials/bucket cutover & backup cron require staging/production environment. *(Details in `docs/PHASE_2_8_STAGING_READINESS_REPORT.md`.)* |

---

## 4. Prioritized Implementation Plan for Phase 2.8 Step 4

Ordered strictly by security impact and regression safety (preserving all Phase 2.1–2.7.2.3 tenant isolation, RBAC, and financial rules):

1. **Priority 1 — Security & Auth Hardening:**
   - `SEC-M09`: Remove `tenant_id`, `role`, `is_active`, `two_factor_*` from `User::$fillable`; update authorized creation paths (`CreateNewUser`, `AuthController`, `TenantController`, seeders, test fixtures) to explicit `forceFill()`.
   - `SEC-M04`: Harden `WhatsAppSignalCryptoService` (fail-closed `app.key`, `random_bytes()`, tenant AAD validation) + update deceptive `Signal Protocol Active` UI label.
   - `SEC-M02` + `API-M05`: Add `Controller::safeExceptionMessage()` and `Controller::safeRequestLogContext()`; remove raw `$e->getMessage()` leaks (`CreateNewUser` + controllers) and raw `$request->all()` logs.
   - `SEC-M06`: Enforce `Password::default()` (`min:8`) across `CreateNewUser`, `AuthController::updatePassword`, `TenantController::inviteMember`; replace `rand(100, 999)` tenant slug generation (`CreateNewUser` & `DocumentParserService` `FUNC-M06`).
   - `SEC-M07`: Replace `chmod -R 777` in `docker/entrypoint.sh` with `775` (directories/runtime) and `664` (`database.sqlite`).
2. **Priority 2 — Authorization Scope, Validation & Upload/Link Hygiene:**
   - `SEC-L03`: Fix `ProductDocumentShare::getDocuments()` and `ProductDocumentController` empty `selected_document_ids` array (`[]`) behavior.
   - `SEC-M05` (`HeaderUtils::makeDisposition`) + `SEC-L04` (`extension()`) + `SEC-L02` (`rel="noopener noreferrer"` on `target="_blank"` anchors).
   - `API-M01`: Validate `DocumentController::checkDuplicate`, `ProductDocumentController::reorderPhotos`, and `DashboardController::analytics`.
   - `API-M11`: Clean up orphaned uploaded files in `ProductDocumentController` on transaction failure.
3. **Priority 3 — Functional & Performance / Streaming Closures:**
   - `FUNC-M02`: Honor `?customer_id=` filter in `CreditDebitNoteController::index()` and initialize `?q=` in `invoices/index.blade.php`.
   - `PERF-H07`: Stream `ProductDocumentController::preview` & `previewSharedDocument` + ZIP archive assembly via `readStream()`; migrate all 4 `App\Exports\*` classes to `FromQuery` + `WithCustomChunkSize(500)`.
   - `PERF-H02`: Optimize `AssistantController` customer/product lookup so it queries lightweight candidate columns / scoped queries before full hydration.
   - `API-L02`: Add `->withoutOverlapping()` to scheduled commands in `routes/console.php`.

---

## 5. Post-Step-4 Closure Update (Reconciled After 268-Test Suite Pass)

All prioritized Phase 2.8 application/security closures above were implemented and verified by [Phase28ClosureRegressionTest.php](file:///V:/Projects/tests/Feature/Phase28ClosureRegressionTest.php) and the full 268-test Pest suite (`268 passed, 2240 assertions`):

### Newly Moved to `RESOLVED` in Phase 2.8 (`12` groups / sub-items)
1. **`SEC-M02`** — Redacted `CreateNewUser.php:116` and controller exception messages (`Controller::safeExceptionMessage()`) behind `config('app.debug')` across 18 controllers.
2. **`SEC-M04`** — Hardened `WhatsAppSignalCryptoService` (removed hardcoded `'base64:SAAS_ERP_ENCRYPTION_KEY_2026'` fallback, switched to `random_bytes()`, bound `decrypt()` to active-tenant AAD) and replaced the misleading `"Signal Protocol Active"` UI badge in `organization/settings.blade.php`.
3. **`SEC-M07`** — Replaced `chmod -R 777` in `docker/entrypoint.sh` with `775` (`storage`, `bootstrap/cache`, `database`) and `664` (`database.sqlite`).
4. **`SEC-M09`** — Restricted `User::$fillable` strictly to `['name', 'email', 'password', 'designation', 'phone']` with explicit `User::provision()` / `forceFill()` across authorized creation flows (`CreateNewUser`, `AuthController`, `TenantController`, seeders).
5. **`SEC-L02`** — Added `rel="noopener noreferrer"` across all 33 remaining `target="_blank"` anchors (enforced by automated Blade test check).
6. **`SEC-L03`** — Distinguished explicit `selected_document_ids = []` (`0` docs allowed / `403` on share download/preview) from `null` (all product docs) in `ProductDocumentShare::getDocuments()` and `ProductDocumentController`.
7. **`SEC-L04`** — Switched upload storage extension derivation from raw client extension to `$file->extension() ?: $file->getClientOriginalExtension()` across `ProductDocumentController`, `DocumentController`, `DocumentParserService`, and `DocumentTransactionService`.
8. **`FUNC-M02`** — Applied `?customer_id=` filter in `CreditDebitNoteController::index()` and prefilled `?q=` into `searchQuery` on `/invoices`.
9. **`FUNC-M06`** — Eliminated remaining `rand(100, 999)` reference generation in `CreateNewUser` (`Str::random(6)`) and `DocumentParserService` (`Str::upper(Str::random(4))`).
10. **`API-M01`** — Added strict validation on `DocumentController::checkDuplicate`, `ProductDocumentController::reorderPhotos`, and `DashboardController::analytics`.
11. **`API-M05`** — Replaced raw `$request->all()` error logging across controllers with redacted `Controller::safeRequestLogContext()`.
12. **`API-M11` & `PERF-H07`** — Streamed `ProductDocumentController::preview` / `previewSharedDocument` via `readStream()` + `HeaderUtils::makeDisposition()`, converted ZIP downloads (`downloadAllZip` / `downloadSharedZip`) to streamed temporary files via a shared helper, and migrated all 4 `App\Exports\*` classes to `FromQuery` + `WithCustomChunkSize(500)`.
13. **`PERF-H02`** — Updated `AssistantController` customer and product matching to load lightweight identifier columns first and hydrate heavy relations only on the matched record.

### Updated Post-Phase-2.8 Register Summary (`98` Historical Groups)
- **Resolved:** `67` parent finding groups *(56 entering Phase 2.8 + `SEC-M02`, `SEC-M04`, `SEC-M07`, `SEC-M09`, `FUNC-M02`, `FUNC-M06`, `API-M01`, `API-M05`, `API-M11`, `PERF-H02`, `PERF-H07`, plus `SEC-L02`/`SEC-L03`/`SEC-L04` sub-items)*
- **Partially Resolved:** `6` groups (`SEC-M05` CDN/SRI/@vite CSP pending UI build track; `SEC-M06` min-8 passwords & `remember_token` rotation done, `MustVerifyEmail` SMTP/product gate open; `API-L02` `withoutOverlapping()` added while legacy unused methods/timeout hygiene remain under `API-L*`; `FUNC-M01` dead parser routes; `FUNC-M04` dashboard regex task inference; `UI-C03` / `UI-H09`)
- **Open (Deferred UI Redesign, Feature Expansion, Sync Infra & Historical DB Design):** `25` groups (`FUNC-M05`, `FUNC-M08`, `API-H07`, `API-H09`, `API-M03`, `API-M06`, `DB-M04`, `DB-M05` *(operational)*, `DB-L01..L04` *(historical immutable)*, `PERF-H01`, `PERF-H03`, `PERF-H05`, `UI-C01`, `UI-H01..H05`, `UI-H10..H11`, `UI-H13`, `UI-M01..M05`, `UI-L01..L06`)
- **Not Reproducible:** `0` *(plus `orWhere` safe in Laravel 13)*
- **Needs Manual / Staging Validation:** `1` operational track (`3` pending migrations + `523` legacy confidential storage files cutover + B2 / backup provisioning).

---

## 6. Post-Phase-2.10 Reconciliation Update

Phase 2.10 closed the majority of remaining application-level UI, Vite bundling, task workflow, server-side pagination, analytics filter consistency, multi-sheet export, and hygiene findings. Full evidence is recorded in [PHASE_2_10_REMAINING_APPLICATION_FINDINGS_REPORT.md](file:///V:/Projects/docs/PHASE_2_10_REMAINING_APPLICATION_FINDINGS_REPORT.md).

### Reclassified During Phase 2.10

| ID | Prior Status | Phase 2.10 Verified Status | Resolution / Evidence |
|---|---|---|---|
| **UI-C01 / PERF-H03** | Open | **RESOLVED** | Removed all 4 `cdn.tailwindcss.com` references (`app`, `guest`, `products/share`, `credit_debit_notes/print`), migrated full ERPSaaS design system tokens (`#091315`, `#D7FF53`, `#F5F6F8`, fonts, breakpoints, `[x-cloak]`) into Tailwind v4 `resources/css/app.css`, wired `@vite(...)`, and moved Chart.js 4.4.4 to `@push('head')` / lazy loader in `dashboard.blade.php` only. |
| **UI-C03** | Partial | **RESOLVED** | Removed dead `isSearchOpen` modal and `searchModal()` / `executeSearch()` stubs from `layouts/app.blade.php` (`CommandPalette` Livewire component is the single search UI). |
| **UI-H01, H02, H04, H05, H11** | Open | **RESOLVED** | Added global `Escape` dismissal & `role="dialog"` / `aria-modal="true"` on core overlays (`UI-H01`); added `resources/js/app.js` double-submit guard preserving button payloads on native POST forms (`UI-H02`); fixed low-contrast `text-brand-600` classes across Quotations, Samples, Production, Invoices (`UI-H04`); added Quotations, Samples, Production, Tasks, Vendors, and permission-gated Excel Reports via shared `nav-icon.blade.php` across desktop & mobile drawers (`UI-H05`); removed unused `#4f46e5` `AppServiceProvider` theme variables (`UI-H11`). |
| **UI-L01..L05** | Open | **RESOLVED** | Removed unused `isSaving` (`organization/settings`), replaced `x-text` with `:value` on transporter `<textarea>`, used composite `:key` in revision comparison (`orders/index`), replaced hardcoded `GST (5%)` label (`customers/show`), and added `!res.ok` error checking + container auto-scroll in `assistant/index`. |
| **PERF-H01** | Open | **RESOLVED** | Added `->paginate(25)->withQueryString()` (`20` on Production batches & Payment Receipts), server-side `?q=` search filters, full-dataset SQL KPI counts before pagination, and `->links()` across `OrderController`, `InvoiceController`, `ShipmentController`, `ProductController`, `QuotationController`, `SampleController`, `TaskController`, `ProductionController`, `VendorController`, `TransporterController`, `TenantController::team`, plus `limit(250)` + `?q=` on `PipelineController`. |
| **FUNC-M05** | Open | **RESOLVED** | Added `tasks.update`, `tasks.snooze` (`snooze_until` rescheduling), `tasks.destroy`, priority/snoozed filters, search, RBAC/tenant isolation checks, and corresponding UI modals in `tasks/index.blade.php`. |
| **FUNC-M08** | Open | **RESOLVED** | Expanded `MasterWorkbookExport` from 4 to 8 tenant-isolated, formula-safe, chunked (`500`) `FromQuery` sheets (`Quotations`, `Shipments`, `Credit Debit Notes`, `Purchase Orders` added) with updated `ExcelController` / `excel/index.blade.php` metrics *(Excel bulk upload importers remain out of scope by ERP single-source-of-truth design)*. |
| **API-M06** | Open | **RESOLVED** | Aligned `product_id` filtering across `getTopProductsByRevenue`, `getYearlySalesTrend`, `getMonthlySalesTrend`, and `getCollectionsVsOutstanding` (invoice side), and normalized active pipeline funnel `share_pct` to 100% while surfacing `lost_leads_count`, preserving Phase 2.4 locked KPI accounting formulas. |
| **SEC-M05 / API-L02** | Partial / Open | **PARTIALLY RESOLVED / RESOLVED** | Removed external Tailwind CDN dependency (`SEC-M05` runtime CSP still constrained by Livewire/Alpine inline expressions; tracked cleanly); set bounded `MAIL_TIMEOUT` (`10`s) in `config/mail.php`. |
| **DB-M04 (`SoftDeletes`)** | Open | **DEFERRED (ANALYZED)** | Explicit impact analysis completed against all 34 tenant tables & 15 `restrictOnDelete()` FKs in `2026_12_05_000001`. Blanket `SoftDeletes` omitted intentionally to prevent ledger/unique-index conflicts and query-scope leaks without product archival requirements. |
| **API-H07 / API-H09 (Queues)** | Open | **DEFERRED (INFRA GATED)** | `render.yaml` (`QUEUE_CONNECTION=sync`), `Dockerfile`, and `docker-compose.staging.yml` deploy a single web container without a queue worker daemon. Sync compatibility preserved rather than creating dead-letter `jobs` rows. |
| **UI-H03, H09, H10, H13, UI-M01..M05, PERF-H05** | Open | **DEFERRED** | Cosmetic/structural design-system rewrites (e.g., rewriting all 14 table views to responsive div cards or building Blade component library abstractions) deferred as low-risk visual/frontend architecture backlog. |
| **DB-L01..L04** | Open | **ACCEPTED (HISTORICAL)** | Already applied on production `saas_erp`; historical migration timestamps and column precision mix kept immutable to prevent migration checksum/history drift. |
| **SEC-M06 (`MustVerifyEmail`), FUNC-M01, FUNC-M04, API-M03** | Partial / Open | **DEFERRED** | Require product/SMTP verification policy, parser UX design, or breaking REST verb contract changes. |

### Updated Post-Phase-2.10 Summary (`98` Historical Parent Groups + `OPS-STAGING-01`)
- **Resolved:** `76` parent finding groups *(67 entering Phase 2.10 + `FUNC-M05`, `FUNC-M08`, `API-M06`, `PERF-H01`, `PERF-H03`, `UI-C01`, `UI-C03`, `UI-H01..H05`/`H11` UI hardening cluster, `UI-L01..L05`)*
- **Partially Resolved:** `5` groups (`SEC-M05` CSP inline script boundary, `SEC-M06` `MustVerifyEmail` SMTP gate, `API-L*` dead `AuthController` stubs, `FUNC-M01` dead parser controller methods, `FUNC-M04` regex task inference)
- **Open / Deferred (Architecture, Infra, Design Polish, Accepted Historical):** `17` groups (`API-H07`, `API-H09`, `API-M03`, `DB-M04` *(analyzed)*, `DB-M05` *(operational)*, `DB-L01..L04` *(accepted immutable)*, `PERF-H05`, `UI-H03`, `UI-H09..H10`, `UI-H13`, `UI-M01..M05`, `UI-L06`)
- **Not Reproducible:** `0`
- **Needs Manual / Staging Validation:** `1` (`OPS-STAGING-01`: `3` pending migrations + `523` confidential public files -> private B2 cutover + automated backups)

