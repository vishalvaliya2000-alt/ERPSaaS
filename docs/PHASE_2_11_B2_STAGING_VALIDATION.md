# Phase 2.11 — Backblaze B2 Private Storage Readiness Report

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Storage Identity Classification:** **Code, Fake-Disk B2 Tests & Linux Entrypoint Verified; Live Cloud B2 Staging Bucket Externally Blocked (No B2 Keys Provisioned)**

---

## 1. Local Baseline Inventory (Untouched Reference Only)

- `storage/app/public/documents`: `492` files
- `storage/app/public/shipments_lr`: `31` files
- `storage/app/public/logos`: `4` public logo files
- `storage/app/public/.gitignore`: `1` file
- **Total:** `528` files (`523` confidential files eligible for migration). *(Production remote/container storage counts must be re-inventoried on staging/production rather than assuming parity with local workspace files.)*

---

## 2. Phase 2.11 Storage Hardening & Defect Fixed

During review of [MigrateStorageToB2.php](file:///V:/Projects/app/Console/Commands/MigrateStorageToB2.php) against strict `allPrivate` Backblaze B2 buckets:
1. **Private ACL Fix:** Previously, lines 222–224 passed `'visibility' => 'public'` (`ACL: public-read`) for `logos/...` files on `b2`/`s3`. Private B2 S3-compatible buckets configured as `allPrivate` reject `public-read` ACL requests, whereas tenant branding already streams securely from Laravel via `GET /tenants/{tenant}/logo` (`TenantController::logo()` + `Tenant::extractLogoStorageKey()`). Updated `MigrateStorageToB2` to enforce `'visibility' => 'private'` uniformly.
2. **Safe Connectivity Probe:** Added `--check-connection` flag (`php artisan storage:migrate-to-b2 --target-disk=b2 --check-connection`) to validate cloud credentials, endpoint resolution, TLS root CA (`CaBundle`), and `listFiles` permissions without modifying files.

---

## 3. Verification Matrix (`Storage::fake('b2')` vs Live B2)

| Check | Status | Evidence |
|---|---|---|
| Missing B2 credentials fail-closed check | **Verified (Automated)** | `Phase211StagingReadinessTest` & `BackblazeB2StorageIntegrationTest`: `--check-connection` & migration exit `1`. |
| Connectivity check with disk driver | **Verified (`Storage::fake('b2')`)** | Exits `0` reporting `visibility=private`. |
| Logo private upload + `GET /tenants/{tenant}/logo` stream | **Verified (`Storage::fake('b2')`)** | Streams PNG (`200`) with `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` while `/storage/documents/...` returns `403`. |
| Confidential upload, SHA-256 verification, idempotency, failure abort cleanup | **Verified (Phase 2.9 + Automated Tests)** | Tested on disposable 523-file mirror & injected 1-byte corruption (`exit 1`, `0` deleted). |
| Linux container `public/storage` symlink refusal + HTTP `403`/`404` | **Verified (Linux CI Docker)** | GitHub Actions `docker-security-validation` runs 6 entrypoint scenarios (`PASS=6 FAIL=0`) + Apache HTTP denial tests. |
| **Live Backblaze B2 HTTPS connectivity, `allPrivate` bucket policy, real ~39.5 MB upload & restore** | **EXTERNALLY BLOCKED** | `B2_APPLICATION_KEY_ID`, `B2_APPLICATION_KEY`, `B2_BUCKET`, `B2_ENDPOINT` unprovisioned in staging. |

---

## 4. Exact Operator Staging B2 Procedure

Once an external `allPrivate` staging B2 bucket (`vertix-erp-staging-private`) and scoped key are configured in `.env.staging`:
1. `php artisan storage:migrate-to-b2 --target-disk=b2 --check-connection`
2. `php artisan storage:migrate-to-b2 --target-disk=b2 --dry-run`
3. `php artisan storage:migrate-to-b2 --target-disk=b2` *(keep source files intact during first pass; inspect uploaded object privacy and stream delivery via `tenants.logo` + authenticated document preview/download)*
4. Inject a test mismatch on one non-production object or copy on staging only, confirm cleanup aborts (`exit 1`), then test `php artisan storage:migrate-to-b2 --target-disk=b2 --cleanup` with `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`.

---

## 5. Production Safety Confirmation

- Zero files in `storage/app/public` (`528` total) were moved, modified, uploaded, or deleted.
- No production B2 credentials were used or recorded.
