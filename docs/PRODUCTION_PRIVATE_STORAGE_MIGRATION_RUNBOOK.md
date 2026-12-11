# Production Private Storage Migration Runbook

**Status:** Draft — Pending Human Operator Approval (NOT EXECUTED)  
**Target Inventory Baseline (Observed on 2026-12-03):**
- `storage/app/public/documents`: **492** files (`22,291,556` bytes)
- `storage/app/public/shipments_lr`: **31** files (`19,136,090` bytes)
- **Confidential files eligible for migration:** **523** files (`41,427,646` bytes / `39.51 MB` reported by command)
- `storage/app/public/logos`: **4** intentional public logo files (`581,912` bytes)
- `storage/app/private`: **0** files

---

## 1. Purpose & Security Risk Addressed

Historically, customer POs, Tax Invoices, Supporting Documents, and Transport LR / Bilty proofs were written to Laravel's `public` disk (`storage/app/public`). When `php artisan storage:link` links `public/storage -> storage/app/public`, any web server (`Apache` / `Nginx`) serves those confidential files directly at unauthenticated `/storage/documents/...` and `/storage/shipments_lr/...` URLs without tenant isolation or authentication checks.

Phase 1 / 1.2 remediated new uploads (`appStorageDisk()` defaults to private `'local'` at `storage/app/private`, `'s3'` and `'b2'` have `'visibility' => 'private'`), removed `/storage/` DOM links, added a symlink guard in `docker/entrypoint.sh`, and extended `php artisan storage:migrate-to-b2` to support SHA-256 verified migration from `'public'` to private `'local'` as well as `'b2'`.

This runbook governs migrating the **523 existing confidential files** off the `public` root safely without data loss, downtime surprises, or premature public exposure.

---

## 2. Architecture Comparison: Local Private (`local`) vs. Backblaze B2 (`b2`)

**Do NOT assume `--target-disk=local` and `--target-disk=b2` behave identically.** Review the exact implemented behavior in `app/Console/Commands/MigrateStorageToB2.php` and `config/filesystems.php`:

| Behavior | Local Private Storage (`--target-disk=local`) | Backblaze B2 (`--target-disk=b2`) |
|---|---|---|
| **Default trigger** | Default when `FILESYSTEM_DISK=local` (or unset) | Default when `FILESYSTEM_DISK=b2`, or via `--target-disk=b2` |
| **Credentials required** | None (`storage/app/private`) | `B2_APPLICATION_KEY_ID`, `B2_APPLICATION_KEY`, `B2_BUCKET`, `B2_ENDPOINT`, `B2_REGION` |
| **Source disks scanned** | `['public']` only | `['local', 'public']` (every copy per relative path tracked and checksum-compared) |
| **Destination path** | `storage/app/private/<relative_path>` | `<B2_BUCKET>/<relative_path>` |
| **`logos/` handling** | **Excluded** (`Excluded Public Logos`); stays in `storage/app/public/logos/` | **Included**; uploaded to B2; existing `'storage/logos/...'` and full B2/S3 URLs resolve transparently through `GET /tenants/{tenant}/logo` (`tenants.logo`) via Flysystem streams |
| **Confidential visibility** | `'private'` inside `storage/app/private` (outside webroot) | `'visibility' => 'private'` (private B2 bucket supported; tenant branding does **not** require anonymous bucket access) |
| **Database `tenants.logo_url`** | Existing `'storage/logos/...'` values resolve safely through `tenants.logo` (`$tenant->resolved_logo_url`) | Preserved automatically: `Tenant::extractLogoStorageKey()` + `resolvePublicAssetStorageDisk()` serve both `'storage/logos/...'` and B2/S3 URLs cleanly from B2 after `--cleanup` |
| **Verification mechanism** | Local 64 KB stream SHA-256 + byte-size comparison | Upload stream + remote HTTPS re-read stream SHA-256 + byte-size comparison (~39.51 MB egress during verify) |
| **Duplicate across `local` & `public`** | N/A (`local` is destination) | **Verified Safe:** Identical duplicates (`size` + `sha256` match) verify destination & clean **both** sources; conflicting duplicates report `Duplicate source conflict`, fail (`exit 1`), and abort all deletions |

> **Recommendation:** If deploying with `FILESYSTEM_DISK=local`, run `--target-disk=local`. If deploying with `FILESYSTEM_DISK=b2`, `--target-disk=b2` safely reconciles matching duplicates across `local` and `public` and preserves branding through `tenants.logo` even with an `All Private` bucket; once migration finishes, disable legacy fallback via `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`.

---

## 3. Preconditions & Required Permissions

Before starting:

1. **Deployment & Schema Alignment:**
   - Ensure the production release containing Phase 1 / 1.2 code (`MigrateStorageToB2.php`, `helpers.php`, `filesystems.php`, `entrypoint.sh`, controllers) is deployed.
   - Ensure database migrations (specifically `2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques`) have been evaluated and scheduled in the same maintenance window *after* full DB backup.
2. **Symlink Safety Pre-check:**
   - Confirm `/storage/documents/...` and `/storage/shipments_lr/...` are **NOT** currently served publicly, or enable maintenance mode immediately before migrating.
   - **Never** run `php artisan storage:link --force` while confidential files remain under `storage/app/public/`. Note `docker/entrypoint.sh` refuses to link `public/storage` and unlinks any existing `public/storage` symlink while non-logo files exist in `storage/app/public`.
3. **Filesystem & IAM Permissions:**
   - **OS user** (e.g., `www-data` or deploy user) must have read/write/delete permissions on `storage/app/public` and read/write permissions on `storage/app/private` (and temporary backup directory outside the webroot, e.g., `/var/backups/vertix-erp/`).
   - **Disk Free Space (for `--target-disk=local` + backup):** At least `3x` current `storage/app/public` size free on disk (minimum **~150 MB** free for the current 42 MB dataset, plus safety margin for tar/zip backup).
   - **B2 Key Capabilities (for `--target-disk=b2` only):** Application key scoped to target bucket with `listBuckets`, `listFiles`, `readFiles`, `writeFiles` (and `deleteFiles` only if managing objects). Bucket must be configured **Private** (`allPrivate`) so confidential objects cannot be fetched anonymously.

---

## 4. Production Backup & Verification Procedure

Do **not** touch `storage/app/public` or run any migration command until both storage and database backups exist off-repo and are verified readable.

### 4.1 Create Storage Backup (Linux / Production Container or VM)

```bash
# Run on production host outside webroot (NOT executed here)
BACKUP_DIR="/var/backups/vertix-erp/$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$BACKUP_DIR"

# 1. Capture pre-migration source manifest (path, byte size, sha256; -print0/-z safe for spaces in filenames)
(
  cd /var/www/html/storage/app/public && \
  find . -type f ! -name '.gitignore' ! -name '.DS_Store' ! -iname 'thumbs.db' -print0 | sort -z | \
  xargs -0 -r sha256sum > "$BACKUP_DIR/public_source_sha256.txt"
)

(
  cd /var/www/html/storage/app/public && \
  find . -type f ! -name '.gitignore' ! -name '.DS_Store' ! -iname 'thumbs.db' -printf '%P\t%s\n' | LC_ALL=C sort > "$BACKUP_DIR/public_source_sizes.tsv"
)

# 2. Archive full storage/app/public + database dump
tar -C /var/www/html/storage/app -czf "$BACKUP_DIR/storage_app_public.tar.gz" public
mysqldump --single-transaction --routines --triggers -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" -p "$DB_DATABASE" | gzip > "$BACKUP_DIR/db_backup.sql.gz"
sha256sum "$BACKUP_DIR/storage_app_public.tar.gz" "$BACKUP_DIR/db_backup.sql.gz" > "$BACKUP_DIR/backup_artifacts.sha256"
```

### 4.2 Verify Backup Usability (Mandatory)

```bash
# Run before proceeding (NOT executed here)
sha256sum -c "$BACKUP_DIR/backup_artifacts.sha256"
tar -tzf "$BACKUP_DIR/storage_app_public.tar.gz" > /dev/null

# Test extract into an isolated verification directory and compare checksums against source manifest
VERIFY_TMP="$(mktemp -d)"
tar -C "$VERIFY_TMP" -xzf "$BACKUP_DIR/storage_app_public.tar.gz"
(
  cd "$VERIFY_TMP/public" && \
  sha256sum -c "$BACKUP_DIR/public_source_sha256.txt"
)
rm -rf "$VERIFY_TMP"
```

*(If running on Windows/PowerShell staging, use `Compress-Archive` + `Get-FileHash -Algorithm SHA256` and test-extract with `Expand-Archive` into a temporary directory before deleting the temp copy.)*

**Gate:** Do not continue unless `sha256sum -c "$BACKUP_DIR/public_source_sha256.txt"` reports **0 failures** and database dump test-gunzip (`gzip -t "$BACKUP_DIR/db_backup.sql.gz"`) exits `0`.

---

## 5. Pre-Migration Source & Destination Inspection

Inspect existing source counts and ensure destination disk health before running dry-run:

```bash
# Source breakdown (read-only)
cd /var/www/html
find storage/app/public/documents -type f | wc -l
find storage/app/public/shipments_lr -type f | wc -l
find storage/app/public/logos -type f | wc -l
du -sb storage/app/public/documents storage/app/public/shipments_lr storage/app/public/logos

# Verify public/storage is NOT exposing files (should return nothing or missing symlink)
ls -ld public/storage || true

# Verify destination free space & permissions
df -h storage/app/private
```

Also inspect active configuration:

```bash
php artisan about --only=environment --no-ansi
php -r "require 'vendor/autoload.php'; \$app = require 'bootstrap/app.php'; \$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo 'default=' . config('filesystems.default') . ' appStorage=' . appStorageDisk() . ' publicAsset=' . publicAssetStorageDisk() . PHP_EOL;"
```

---

## 6. Supported Dry-Run Commands & Output Interpretation

`MigrateStorageToB2` (`storage:migrate-to-b2`) supports ONLY `--target-disk=`, `--dry-run`, and `--cleanup`. There is **no** auto-delete in `--dry-run` and **no** separate `--local` command name.

### 6.1 Dry-Run for Local Private Storage (`FILESYSTEM_DISK=local`)

```bash
# Command NOT executed on production
php artisan storage:migrate-to-b2 --target-disk=local --dry-run
```

*(When `FILESYSTEM_DISK=local` in `.env`, omitting `--target-disk` also resolves to `local`.)*

### 6.2 Dry-Run for Backblaze B2 (`FILESYSTEM_DISK=b2`)

```bash
# Command NOT executed on production (requires B2_* credentials configured)
php artisan storage:migrate-to-b2 --target-disk=b2 --dry-run
```

> **Note:** If `B2_APPLICATION_KEY_ID` or `B2_BUCKET` is empty, the command exits with status `1` and outputs `Cannot connect to cloud disk [b2]: credentials missing.`.

### 6.3 Interpreting Migration Output

The summary table prints six metrics:

| Metric | Expected on Initial `--dry-run` (Local) | Expected on First Live Copy (Local, no `--cleanup`) | Expected on Idempotent Re-Run (Local) | Expected on Final `--cleanup` (Local) |
|---|---|---|---|---|
| `Total Files Scanned` | `527` | `527` | `527` | `527` |
| `Excluded Public Logos` | `4` | `4` | `4` | `4` |
| `Files To Migrate` / `Migrated & Verified (SHA-256)` | `523 (39.51 MB)` | `523 (39.51 MB)` | `0 (0.00 MB)` | `0 (0.00 MB)` |
| `Already Verified (Skipped)` | `0` | `0` | `523` | `523` |
| `Checksum / Transfer Failures` | `0` | `0` | `0` | `0` |
| `Source Files Removed` | `0` | `0` | `0` | `523` |

- Any non-zero `Checksum / Transfer Failures` exits with code `1` and **automatically aborts cleanup** (`Source Files Removed = 0`).
- Wait until `Checksum / Transfer Failures` is `0` before proceeding.

---

## 7. Controlled Maintenance Window & Execution Sequence

Execute migration inside a brief controlled maintenance window so no concurrent uploads land in limbo during verification.

### Step 1: Enter Maintenance Mode & Confirm Isolation
```bash
# Production commands — NOT EXECUTED
php artisan down --retry=60 --secret="replace-with-operator-bypass-token"

# Remove public/storage symlink if one exists while confidential files remain on public
if [ -L public/storage ]; then rm -f public/storage; fi
```

### Step 2: Copy & Verify Without Deletion (`--cleanup` OMITTED)
- **For Local Private Storage (`FILESYSTEM_DISK=local`):**
  ```bash
  php artisan storage:migrate-to-b2 --target-disk=local
  ```
- **For Backblaze B2 (`FILESYSTEM_DISK=b2`):**
  - Run `--dry-run` first to confirm zero `Duplicate source conflict` errors between `local` and `public`.
  - Confirm `GET /tenants/{tenant}/logo` (`$tenant->resolved_logo_url`) serves active logos cleanly.
  ```bash
  php artisan storage:migrate-to-b2 --target-disk=b2
  ```

### Step 3: Idempotency Re-Check
Re-run **without** `--cleanup` to confirm `Migrated & Verified (SHA-256) = 0`, `Already Verified (Skipped) = 523` (or `527` on B2), and `Checksum / Transfer Failures = 0`:
```bash
php artisan storage:migrate-to-b2 --target-disk=local
# OR for B2:
php artisan storage:migrate-to-b2 --target-disk=b2
```

### Step 4: Reconcile Counts, Byte Sizes & SHA-256 Checksums Independently

#### Local Private Verification (`storage/app/private`)
```bash
# Reconcile confidential file counts and SHA-256 digests between public backup manifest and private storage
grep -Ev '^[0-9a-f]{64} [ *]\./(logos|livewire-tmp)/' "$BACKUP_DIR/public_source_sha256.txt" \
  | sed -E 's|^([0-9a-f]{64} [ *])\./|\1|' \
  > "$BACKUP_DIR/expected_private_sha256.txt"
(
  cd /var/www/html/storage/app/private && \
  sha256sum -c "$BACKUP_DIR/expected_private_sha256.txt"
)

# Verify exact count & byte equality
PRIV_COUNT=$(find /var/www/html/storage/app/private -type f ! -name '.gitignore' ! -name '.DS_Store' ! -iname 'thumbs.db' | wc -l)
echo "Private destination file count: $PRIV_COUNT (expected: 523)"
```

#### Backblaze B2 Verification (`b2`)
Re-running `php artisan storage:migrate-to-b2 --target-disk=b2` performs `computeDiskChecksum('b2', $relativePath)` on every object via Flysystem `readStream()`. Additionally verify total object count via B2 CLI / S3 API (`aws s3 ls s3://$B2_BUCKET --recursive --summarize --endpoint-url "$B2_ENDPOINT"`).

### Step 5: Verify Application Route Access & Public URL Blocking
Before deleting source files (and again after cleanup):
1. Bring staging/canary or bypass session (`/?secret=...` or operator session) up and authenticate as a valid tenant user.
2. Verify HTTP `200` + `Content-Type` / `Content-Disposition: inline` (or `attachment`) for representative records across:
   - `GET /documents/{id}/preview` and `GET /documents/{id}/download`
   - `GET /shipments/{id}/lr-preview` (both `proof_document_url` direct path and `lrDocument` fallback)
   - `GET /invoices/{id}/pdf`
   - `GET /products/{productId}/documents/{docId}/preview` and `download`
3. Verify cross-tenant user receives `404` on the same document/LR URLs, and unauthenticated user redirects to `/login`.
4. Verify direct public paths return `404` or `403` (never `200`):
   ```bash
   curl -I -s -o /dev/null -w "%{http_code}\n" "${APP_URL}/storage/documents/<tenant_id>/<sample_file>.pdf"
   curl -I -s -o /dev/null -w "%{http_code}\n" "${APP_URL}/storage/shipments_lr/<sample_lr>.pdf"
   ```
   *(Expected: `404` while `public/storage` symlink is absent.)*

---

## 8. Handling Failed, Missing, Duplicate, or Mismatched Files

| Condition | Command / Verification Symptom | Required Operator Action |
|---|---|---|
| **Transfer failure / Stream unreadable** | `Unable to read source stream` or `Failed to write ...`; `Checksum / Transfer Failures > 0`; exit code `1` | Fix filesystem permissions, disk space, or B2 network/credentials; keep `--cleanup` OFF; inspect `$BACKUP_DIR`; re-run without `--cleanup`. |
| **Destination SHA-256 or byte mismatch** | `Checksum mismatch on existing destination [...]` or `Post-copy SHA-256 verification failed`; `--cleanup` aborted with zero deletions | **STOP.** Compare source vs destination bytes (`cmp` / `sha256sum`). Determine whether destination contains an incomplete write or a legitimate conflicting file. Do **not** blindly overwrite or delete until verified against `$BACKUP_DIR`. If destination is a corrupted partial copy, remove/quarantine only the corrupt destination file, then re-run without `--cleanup`. |
| **Duplicate paths in both `local` and `public` (B2 mode)** | `Duplicate source conflict for [...]`; `Checksum / Transfer Failures > 0`; cleanup aborted with zero deletions | **STOP.** Compare the `'local'` and `'public'` versions (`cmp` / `sha256sum`) against `$BACKUP_DIR` and the DB record (`document_versions` / `commercial_shipments` / `product_documents`). Remove or quarantine the stale copy ONLY after verifying which file matches the DB record, then re-run without `--cleanup`. (Identical duplicates pass automatically and are both cleaned up on `--cleanup`.) |
| **Missing file on disk referenced by DB** | Route returns `404` (`Document file not found in storage`) even though migration reported `0` failures | Query DB (`document_versions.file_path`, `commercial_shipments.proof_document_url`, `product_documents.file_path`) vs `$BACKUP_DIR/public_source_sha256.txt` to see if the file was already absent pre-migration; restore from prior historical backups if available. |

---

## 9. Strict Cleanup Approval Criteria (Mandatory Gate)

**Cleanup (`--cleanup`) MUST NOT be executed unless ALL SIX conditions below are verified and signed off:**

1. **Verified backup exists:** `storage_app_public.tar.gz` + `db_backup.sql.gz` created off-repo, checksummed, and test-extracted successfully (`sha256sum -c` exited `0`).
2. **Every eligible source file has a verified destination copy:** Live migration run completed with exit code `0` and `Checksum / Transfer Failures = 0`.
3. **Source and destination counts reconcile:** `523` confidential files verified in destination (`492` in `documents/`, `31` in `shipments_lr/`); `4` intentional logos accounted for in `logos/`.
4. **SHA-256 checksums match:** Independent `sha256sum -c` (or B2 re-verification + object checksum audit) passed with `0` mismatches and matching byte totals (`41,427,646` bytes for confidential files).
5. **Application access tests pass:** Authenticated previews/downloads succeed (`200 OK`) for BusinessDocuments, Shipments LR, Invoices PDF, and ProductDocuments; unauthenticated/cross-tenant access and direct `/storage/documents/...` URLs are blocked.
6. **Explicit approval by responsible operator:** Named release/operations owner reviews Sections 4–8 results and gives explicit authorization to run cleanup.

**If ANY condition above fails: STOP immediately. Do NOT run `--cleanup` and do NOT delete any source files.**

### Cleanup Execution (Only After Explicit Sign-Off)

```bash
# Command NOT EXECUTED — requires all 6 approval criteria above
php artisan storage:migrate-to-b2 --target-disk=local --cleanup
# OR (if migrating exclusively to B2 after resolving logos/ DB URLs):
# php artisan storage:migrate-to-b2 --target-disk=b2 --cleanup
```

After `--target-disk=local --cleanup` completes with `Source Files Removed = 523` and `Checksum / Transfer Failures = 0`:
- Verify `storage/app/public/documents` and `storage/app/public/shipments_lr` contain `0` remaining files.
- Verify `storage/app/public/logos` still retains all `4` public logos (local mode), or `GET /tenants/{tenant}/logo` returns `200 OK` from B2 (B2 mode).
- Only when `FILESYSTEM_DISK=local` and zero non-logo/non-`livewire-tmp` files remain in `storage/app/public/`, `php artisan storage:link` (or container restart via `docker/entrypoint.sh`) may safely link `public/storage`.

### Disable Legacy Public Fallback (`FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`)

Once cleanup is complete and all private document previews/downloads pass with zero files remaining under `storage/app/public/{documents,shipments_lr}`:
1. Set `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` in the production `.env` (and clear/rebuild config cache: `php artisan config:clear && php artisan config:cache`).
2. Note: Tenant logos (`GET /tenants/{tenant}/logo`) use `resolvePublicAssetStorageDisk()`, so branding remains completely unaffected when `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false`.

### Exit Maintenance Mode
```bash
php artisan up
```

---

## 10. Rollback & Recovery Procedure

Because copy-first migration preserves `storage/app/public` until Step 9 (`--cleanup`), rollback differs cleanly depending on stage:

### Case A: Before `--cleanup` Was Run (Low Risk)
1. Original files in `storage/app/public` are completely untouched.
2. Ensure `public/storage` symlink stays removed if confidential files remain in `storage/app/public`.
3. `resolveStorageDiskForFile()` automatically checks `appStorageDisk()` -> `'local'` -> `'public'` when `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=true` (keep enabled during rollback), so documents remain accessible. If rolling back application code only, revert release without deleting backups.

### Case B: After `--cleanup` Ran (Restore from Backup)
1. Enter maintenance mode:
   ```bash
   php artisan down --retry=60
   ```
2. Ensure `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=true` in `.env` (`php artisan config:cache`) so restored legacy `'public'` files remain readable if not yet re-copied to `'local'`/`'b2'`.
3. Remove `public/storage` symlink before restoring any files to `storage/app/public`:
   ```bash
   if [ -L /var/www/html/public/storage ]; then rm -f /var/www/html/public/storage; fi
   ```
4. Restore `storage/app/public` from verified backup (`$BACKUP_DIR/storage_app_public.tar.gz`) **or** copy missing files back from `storage/app/private`:
   ```bash
   tar -C /var/www/html/storage/app -xzf "$BACKUP_DIR/storage_app_public.tar.gz"
   (cd /var/www/html/storage/app/public && sha256sum -c "$BACKUP_DIR/public_source_sha256.txt")
   ```
5. Never re-run `php artisan storage:link` while confidential files remain in `storage/app/public`. Verify document access routes before running `php artisan up`.

---

## 11. Post-Migration Verification Checklist

- [ ] `storage/app/private` (or B2 bucket) contains all **523** confidential files (`documents/` = `492`, `shipments_lr/` = `31`), matching backup SHA-256 manifest.
- [ ] `storage/app/public/documents` and `storage/app/public/shipments_lr` contain **0** remaining files (after authorized `--cleanup`).
- [ ] `storage/app/public/logos` still contains all **4** organization logos (local mode), or tenant logo `<img>` elements load cleanly on `/organization/settings` (B2 mode).
- [ ] Direct HTTP requests to `/storage/documents/...` and `/storage/shipments_lr/...` return `404` / `403` (never `200`).
- [ ] Authenticated tenant routes (`documents.preview`, `documents.download`, `shipments.lr-preview`, `invoices.pdf`, `products.documents.preview`, `products.documents.download`) return `200 OK` with expected `Content-Type` and `Content-Disposition`.
- [ ] Cross-tenant preview requests return `404`; unauthenticated requests redirect to `/login`.
- [ ] New file upload smoke test (PO / LR / Invoice / Product Document) writes strictly to private disk (`storage/app/private` or private B2) and never to `storage/app/public`.
- [ ] `docker/entrypoint.sh` container startup check confirms zero `ERROR: Refusing to create public/storage symlink` messages after `--cleanup`.
- [ ] `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` set and config cache refreshed after verification completes.
- [ ] `GET /tenants/{tenant}/logo` returns `200 OK` on `/organization/settings` without exposing any confidential paths.
- [ ] Backup retention verified (`$BACKUP_DIR` archived securely for rollback window).

---

## 12. Verification Boundary, Remaining Risks & Pre-Approval Blockers

### 12.1 Verified vs. Untested Behavior

| Category | Status | Scope & Evidence |
|---|---|---|
| Local & B2 migration (`--target-disk=local` and `b2`), duplicate source matching/conflict abort, SHA-256 + byte verification, idempotency, `logos/`/`livewire-tmp/`/`.gitignore` exclusion, two-phase `--cleanup` | **Verified** | Isolated `Storage::fake` Pest tests + read-only `php artisan storage:migrate-to-b2 --dry-run` (`527` scanned, `4` logos excluded, `523` / `39.51 MB` eligible) |
| Dedicated `GET /tenants/{tenant}/logo` branding route (local, private B2 after cleanup, remote S3/B2 URLs, 404 on missing/confidential/traversal/non-image paths) | **Verified** | Isolated Pest tests (`saas_erp_test` + `Storage::fake`) |
| `FILESYSTEM_LEGACY_PUBLIC_FALLBACK` toggle (`true` default vs `false` cutoff blocking `'public'` fallback while keeping logo delivery working) | **Verified** | Isolated Pest tests (`saas_erp_test` + `Storage::fake`) |
| Missing private files (`404` fail-closed), unauthenticated/cross-tenant blocking (`302`/`401`/`404`) | **Verified** | Isolated Pest regression tests on `saas_erp_test` + `Storage::fake` |
| `docker/entrypoint.sh` symlink/directory/`livewire-tmp` guard across all 6 Linux container scenarios | **Untested (Static Inspection Only)** | Neither Docker nor a WSL Linux distribution is installed on this Windows workstation |
| Live Backblaze B2 network upload, HTTPS stream verification, and production bucket/IAM connectivity | **Untested (Live Network)** | Tested with `Storage::fake('b2')` only |
| Production 523-file live copy, `--cleanup`, and production DB `2026_12_01_000001` migration | **Not Executed** | Intentionally deferred pending explicit operator approval |

### 12.2 Operator Responsibilities

1. Create and verify (`tar -tzf` + `sha256sum -c` on test-extracted archive + `gzip -t`) off-repo backups of both `storage/app/public` and the production MySQL database before entering the maintenance window.
2. Execute the 6-case `docker/entrypoint.sh` test matrix (logos-only, documents, shipments_lr, `livewire-tmp`-only, existing symlink, empty & non-empty normal directory at `public/storage`) inside a staging Linux container before deploying updated containers to production.
3. Schedule database migration `2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques` cleanly within the same maintenance window.
4. Enforce all 6 Section 9 gates and obtain explicit sign-off before executing `--cleanup`, then set `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` once post-cleanup verification passes.

### 12.3 Remaining Security Risks

1. **Docker Entrypoint Guard Untested in Real Linux Container:** Hardened `docker/entrypoint.sh` rules (including `livewire-tmp` exclusion and unexpected `public/storage` directory fail-safe exit `1`) are verified by static POSIX trace only on this Windows host.
2. **Pre-Cleanup Transition Window:** Until production `--cleanup` completes and `FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false` is configured, files remaining in `storage/app/public` rely on `public/storage` staying unlinked.
3. **Production Live B2 IAM / Network Untested:** Real Backblaze B2 network latency, TLS certificates (`B2_CA_BUNDLE`), and IAM key scopes (`listFiles`, `readFiles`, `writeFiles`, `deleteFiles`) must be validated with `--dry-run` on target environment before live migration.

### 12.4 Conditions Preventing Unconditional Production Approval

Production migration execution remains **gated on operator verification** of:

- **Condition A (Both Local & B2):** Execute and verify the 6-case `docker/entrypoint.sh` test matrix in a real Linux container / CI runner (cannot run on this Windows workstation).
- **Condition B (If deploying `FILESYSTEM_DISK=b2`):** Confirm live B2 credentials and run `php artisan storage:migrate-to-b2 --target-disk=b2 --dry-run` in target staging/prod environment.
- **Condition C (Operational Gate):** Off-repo backup + SHA-256 verification and production DB migration (`2026_12_01_000001_...`) prepared for the maintenance window.
