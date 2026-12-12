# Phase 2.7.2.3 — Commit, Push, GitHub Actions Execution & CI Remediation Report

**Repository:** `https://github.com/vishalvaliya2000-alt/ERPSaaS.git` (`V:\Projects`)  
**Branch:** `security/critical-remediation`  
**Verified Remote `HEAD`:** `ca176ad7060a1f19e953e63140d9e7a7a90afc2b`  
**Final Passing GitHub Actions Run:** `https://github.com/vishalvaliya2000-alt/ERPSaaS/actions/runs/48941115602`  
**Verdict:** **COMPLETE — ALL THREE GITHUB ACTIONS JOBS PASSED**

---

## 1. Initial Git State

Before Phase 2.7.2.3 commits:
- Active branch was verified as `security/critical-remediation`.
- Working tree contained the accumulated uncommitted Phase 1.0–2.6.1 security, RBAC, database integrity, financial workflow, and dependency fixes alongside Phase 2.7 / 2.7.1 / 2.7.2 / 2.7.2.2 Linux Docker & CI validation files, plus untracked `scratch/` helper scripts.
- Untracked local scratch files (`scratch/`), local environment files (`.env*`), local database files, and the 528 files under `storage/app/public` were preserved and excluded from staging.

---

## 2. Commits & Files Pushed to `origin/security/critical-remediation`

All commits were pushed cleanly with fast-forward `git push origin security/critical-remediation` (no `--force`, no history rewrites):

| Order | Commit SHA | Commit Message | Files Included |
|---|---|---|---|
| 1 | `0d763f3` (`0d763f3fef9cab611d0ee6c66a4a74eab6dbf307`) | `fix(security): apply Phases 1.0-2.6.1 ERP security, RBAC, integrity, and dependency remediations` | 115 files from Phases 1.0–2.6.1 (excluding CI/Docker pipeline files, `scratch/`, `.env`, storage, DB files) |
| 2 | `898b86e` (`898b86e62a3697188cf44311ce00cd9d3273689d`) | `ci(security): harden Linux Docker validation pipeline` | `.dockerignore`, `.github/workflows/docker-security-validation.yml`, `docker/entrypoint.sh`, `docs/LINUX_ENTRYPOINT_VALIDATION_RUNBOOK.md` |
| 3 | `28b2d8f` (`28b2d8f527746f05c2dc4f77c0141e2d58676e49`) | `ci(security): fix shellcheck SC2016 in workflow testing env setup` | `.github/workflows/docker-security-validation.yml` |
| 4 | `8e5e4dd` (`8e5e4ddcc931fb61fea4ab0cfaca6d77c4869e3c`) | `ci(security): handle absent package lockfile and assert 403/404 storage denial` | `.github/workflows/docker-security-validation.yml`, `docs/LINUX_ENTRYPOINT_VALIDATION_RUNBOOK.md` |
| 5 | `d40a260` (`d40a26000cc9379dbb79e0e7fb4b45c2d750659f`) | `ci(security): force IPv4-first DNS resolution and retry for Vite fonts build` | `.github/workflows/docker-security-validation.yml` |
| 6 | `ca176ad` (`ca176ad7060a1f19e953e63140d9e7a7a90afc2b`) | `fix(db): skip auto-detecting system SSL CA for loopback MySQL hosts` | `config/database.php` |

---

## 3. Remote Branch & Push Verification

Verified directly after final push:
- Local `git rev-parse HEAD`: `ca176ad7060a1f19e953e63140d9e7a7a90afc2b`
- Remote `git ls-remote origin refs/heads/security/critical-remediation`: `ca176ad7060a1f19e953e63140d9e7a7a90afc2b	refs/heads/security/critical-remediation`

---

## 4. GitHub Actions Run Summary (`Run #48941115602`)

- **Workflow:** `.github/workflows/docker-security-validation.yml`
- **Run URL:** `https://github.com/vishalvaliya2000-alt/ERPSaaS/actions/runs/48941115602`
- **Head SHA:** `ca176ad7060a1f19e953e63140d9e7a7a90afc2b`
- **Overall Conclusion:** `success`

| Job ID | Job Name | Runner / Environment | Status | Conclusion |
|---|---|---|---|---|
| `150526051310` | `Validate Workflows (actionlint)` | GitHub-hosted Linux runner | `completed` | `success` |
| `150526083464` | `Linux Docker Build Context, Image & Entrypoint Security` | Ubuntu 24.04 (`Linux runnervmdxvd2 7.0.0-1020-azure`, `Docker 28.0.4`, `buildx v0.39.1`) | `completed` | `success` |
| `150526083424` | `Composer, Pint & Pest Regression (PHP 8.4 / MySQL 8.4)` | Ubuntu 24.04, `PHP 8.4.28`, `Node v22.23.5`, `MySQL 8.4.13` service | `completed` | `success` |

### Job 1 Details (`actionlint`)
- Verified archive SHA-256 for `actionlint_1.7.12_linux_amd64.tar.gz` (`8aca8db96f1b94770f1b0d72b6dddcb1ebb8123cb3712530b08cc387b349a3d8: OK`).
- Output: `Found 0 parse errors in 0 ms` and `Found total 0 errors in 606 ms for .github/workflows/docker-security-validation.yml`.

---

## 5. Docker Build, Image Inspection & Live HTTP Security Results (`Job 150526083464`)

- **Build context & multi-stage builds:**
  - Built disposable synthetic context containing synthetic confidential PDFs/LRs, private storage files, SQL/SQLite files, `.env` secrets, and a synthetic organization logo (`synthetic_logo.png`).
  - Built both `vertix-erp:ci-frontend` (`Stage 1`, `node:22-alpine`) and `vertix-erp:ci-runtime` (`Apache/2.4.69 (Debian) PHP/8.4.27`).
- **Image inspection:**
  - `PASS: Build context exclusion, stage contents, and runtime permissions verified.` (confirmed `.dockerignore` excluded confidential `documents/`, `shipments_lr/`, SQL/SQLite dumps, and `.env` while retaining required app files, `logos/`, and executable `docker/entrypoint.sh`).
- **Live container HTTP security checks:**
  - **Confidential mount container (`vertix-ci-conf`):** `CONF_HTTP|up=200|doc=403|lr=403` (`/up` returned `200`; `/storage/documents/999/synthetic_invoice.pdf` returned `403` via Laravel's blocked `storage.local` route because `public/storage` symlink was withheld; `/storage/shipments_lr/999/synthetic_lr.pdf` returned `403`).
  - **Clean mount container (`vertix-ci-clean`):** Ran all 30 migrations including all 3 pending production migrations (`2026_12_01_000001`, `2026_12_05_000001`, `2026_12_06_000001`), cached config/routes/views cleanly, created `public/storage` symlink, and served `GET /up` (`200`), `GET /login` (`200`), and `GET /storage/logos/synthetic_logo.png` (`200`).
  - **Non-empty `public/storage` directory fail-closed (`vertix-ci-dirfail`):** Refused startup with `ERROR: /var/www/html/public/storage is an unexpected non-empty directory; refusing to silently delete or overwrite it before linking storage.`
- **Cleanup:** Always-run cleanup removed disposable build context, containers, and temporary images (`vertix-erp:ci-frontend`, `vertix-erp:ci-runtime`).

---

## 6. Six Linux Entrypoint Validation Scenarios

Executed directly against the repository's `docker/entrypoint.sh` guard block on Linux:

| # | Scenario | Expected Exit Code | Actual Result |
|---|---|---|---|
| 1 | `case1_clean_storage_creates_symlink` | `0` | `PASS: case1_clean_storage_creates_symlink` (`rc=0`) |
| 2 | `case2_confidential_blocks_symlink` | `0` | `PASS: case2_confidential_blocks_symlink` (`rc=0`; refused symlink creation with diagnostic error) |
| 3 | `case3_existing_clean_symlink_preserved` | `0` | `PASS: case3_existing_clean_symlink_preserved` (`rc=0`) |
| 4 | `case4_existing_symlink_removed_if_secret` | `0` | `PASS: case4_existing_symlink_removed_if_secret` (`rc=0`; removed existing symlink to prevent exposure) |
| 5 | `case5_existing_dir_fails_safely` | `1` | `PASS: case5_existing_dir_fails_safely` (`rc=1`; refused to delete non-empty directory) |
| 6 | `case6_existing_regular_file_fails_safely` | `1` | `PASS: case6_existing_regular_file_fails_safely` (`rc=1`; refused to overwrite unexpected non-symlink file) |

Summary output verbatim from CI log:
`Entrypoint scenarios summary: PASS=6 FAIL=0`

---

## 7. PHP, Composer, Vite, Pint & Pest Results

### Remote CI (`Job 150526083424` — Ubuntu 24.04 / PHP 8.4.28 / Node v22.23.5 / MySQL 8.4.13)
- **Vite frontend build:** `✓ built in 362ms` (IPv4-first DNS ordering enabled).
- **Composer validate (`composer validate --strict`):** `./composer.json is valid`
- **Composer platform check (`composer check-platform-reqs`):** `success` across all PHP/extension constraints.
- **Composer audit (`composer audit --locked`):** `No security vulnerability advisories found.`
- **Laravel Pint (`pint --test` on diff `d40a260...HEAD`):** `PASS` (`1 file`: `config/database.php`).
- **Pest suite on isolated MySQL 8.4.13 (`saas_erp_test`):**
  - `[TEST DATABASE VERIFICATION]` confirmed `Active PDO Driver: mysql` and `Active Database Name: saas_erp_test`.
  - `Tests: 261 passed (2154 assertions)` in `22.43s`.

### Local Workstation Post-Change Verification
After the final edit (`ca176ad`):
- `composer validate --strict`: `./composer.json is valid`
- `composer check-platform-reqs`: all platform requirements succeeded (`php 8.5.12`)
- `composer audit --locked`: `No security vulnerability advisories found.`
- `php vendor/bin/pint --test config/database.php`: `{"tool":"pint","result":"passed"}`
- `php artisan test --filter=TenantIsolationFailClosedTest`: `30 passed (85 assertions)`

---

## 8. Failures Encountered During CI Remediation & Root-Cause Fixes

1. **Run `48789572942` (`workflow-lint` failure — ShellCheck `SC2016`):**
   - *Cause:* `$env...` inside single quotes in an inline `php -r '...'` command in `.github/workflows/docker-security-validation.yml` triggered `actionlint` ShellCheck `SC2016`.
   - *Fix (`28b2d8f`):* Replaced inline PHP regex `.env` mutation with standard `sed` substitutions, resolving all `actionlint` findings (`0 errors`).

2. **Run `48937575985` (`php-security-and-regression` failure — missing `package-lock.json`):**
   - *Cause:* `actions/setup-node` had `cache: 'npm'`, which requires a committed `package-lock.json` or `npm-shrinkwrap.json`.
   - *Fix (`8e5e4dd`):* Removed `cache: 'npm'` and handled missing lockfile cleanly via `(npm ci --ignore-scripts || npm install --ignore-scripts)`.

3. **Run `48937575985` (`docker-security-validation` Step 8 — `403` vs `404` on unlinked `/storage/...`):**
   - *Cause:* When `public/storage` symlink is withheld, requests to `/storage/documents/...` and `/storage/shipments_lr/...` hit Laravel 13's `storage.local` signed route handler without a valid signature, which properly denies access with HTTP `403` rather than `404`.
   - *Fix (`8e5e4dd`):* Updated the container HTTP test and `docs/LINUX_ENTRYPOINT_VALIDATION_RUNBOOK.md` to accept explicit denial (`403` or `404`), preserving strict public access denial.

4. **Run `48938078679` (`php-security-and-regression` Step 6 — `[plugin laravel:fonts] TypeError: fetch failed / AggregateError [ETIMEDOUT]`):**
   - *Cause:* Node `v22.23.5` on GitHub's dual-stack `ubuntu-24.04` runner timed out connecting to `fonts.bunny.net` during `vite build` under Happy Eyeballs IPv6 selection.
   - *Fix (`d40a260`):* Configured `NODE_OPTIONS: --dns-result-order=ipv4first` with a 3-attempt build retry loop; Vite built cleanly in `362ms`.

5. **Run `48940619426` (`php-security-and-regression` Step 12 — `SQLSTATE[HY000] [2002] Cannot connect to MySQL using SSL`):**
   - *Cause:* On Linux runners where `/etc/ssl/certs/ca-certificates.crt` exists on disk, `config/database.php` unconditionally fell back to `Mysql::ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt'` even when `DB_HOST=127.0.0.1` and `MYSQL_ATTR_SSL_CA` was unset. PHP 8.4 `pdo_mysql` therefore rejected MySQL 8.4's auto-generated self-signed local certificate.
   - *Fix (`ca176ad`):* Updated `config/database.php` so `/etc/ssl/certs/...` is auto-detected only when `DB_HOST` is non-loopback (`!in_array($dbHost, ['127.0.0.1', 'localhost', '::1'], true)`) and empty-string `MYSQL_ATTR_SSL_CA` values are filtered out, while preserving explicit `MYSQL_ATTR_SSL_CA` overrides and default `ATTR_SSL_VERIFY_SERVER_CERT => true` for TLS connections.

---

## 9. Remaining Operational Blockers & Staging/Production Prerequisites

All CI and Phase 2.7.2.3 automated validation blockers are **resolved**. Remaining deployment/cutover actions intentionally outside this phase's authorization:
1. **Production DB migrations (`saas_erp`) remain unexecuted (`3` Pending):**
   - `2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques`
   - `2026_12_05_000001_harden_database_integrity_constraints_and_indexes`
   - `2026_12_06_000001_add_missing_workflow_columns_phase24`
2. **Legacy public storage migration has NOT been executed:** 528 files remain in `storage/app/public` (`LOCAL_PUBLIC_FILES=528`). Confidential files must be migrated to private storage (`local` or `b2`) with `--cleanup` before `public/storage` symlink creation is allowed in production.
3. **Production/staging Backblaze B2 & populated DB rehearsal:** Verified B2 connectivity, backup/restore cutover, and populated DB migration execution belong to the authorized staging/production maintenance window.
4. **Local working tree note:** `docs/PHASE_2_7_2_3_CI_EXECUTION_REPORT.md` (this report) and untracked `scratch/` remain local to the workspace so remote `HEAD` (`ca176ad7060a1f19e953e63140d9e7a7a90afc2b`) stays byte-for-byte identical to the tested CI commit unless you choose to commit this report separately.

---

## 10. Production Safety Confirmation

No production deployment, production database write/migration (`saas_erp` retains the exact `3` Pending migrations), production storage move/deletion (`storage/app/public` retains `528` files untouched), or secret/credential exposure occurred during Phase 2.7.2.3.
