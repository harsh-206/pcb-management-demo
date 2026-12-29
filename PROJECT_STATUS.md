# PCB Manufacturing Management System Status

## Render Docker Deployment Preparation - 2026-12-29

### Created files
- `Dockerfile` — production `php:8.4-apache` image with `pdo`, `pdo_pgsql`, `pgsql`, `zip`, `mbstring` (`fileinfo`, `simplexml`, `json` built in), Apache `mod_rewrite` + `mod_headers`, `DocumentRoot /var/www/html`, `AllowOverride All`, production `php.ini` (`upload_max_filesize=12M`, `post_max_size=16M`, `expose_php=Off`, `display_errors=Off`, `log_errors=On`), `www-data` ownership/permissions, and `PORT=10000`.
- `docker/entrypoint.sh` — binds Apache dynamically to Render's `$PORT` and ensures `PRIVATE_STORAGE_PATH` (`/var/data/pcb_management_private`) exists with `www-data:www-data` ownership and `0700` permissions.
- `.dockerignore` — excludes `.git`, `.github`, `.env`, `.env.*`, `*.dump`, `*.bak`, `*.backup`, `pcb_management_private/`, `*.log`, `tmp/`, `scratch/`, and local docs.
- `RENDER_DEPLOY.md` — deployment guide covering Render Web Service setup, persistent disk mount (`/var/data`), required env vars (`DATABASE_URL` or `DB_*`, `DB_SSLMODE=require`, `APP_BASE=""`, `APP_TIMEZONE`, `PRIVATE_STORAGE_PATH=/var/data/pcb_management_private`), local `.env` setup, backup restore, and post-deploy checks.
- `.env` *(local untracked only, excluded by `.dockerignore`)* — preserves local XAMPP PostgreSQL connection without hardcoded credentials in PHP.

### Updated configuration files
- `config/database.php` — removed hardcoded credentials; reads `DATABASE_URL` or `DB_HOST`/`DB_PORT`/`DB_NAME`/`DB_USER`/`DB_PASSWORD`/`DB_SSLMODE` from environment (with optional local `.env` loader) and logs errors securely via `error_log()`.
- `includes/bootstrap.php` — `APP_BASE` now reads `getenv('APP_BASE')` (defaults to `'/pcb_management'` when unset for local XAMPP; set `""` on Render root domain); trusts `X-Forwarded-Proto: https` for secure session cookies behind Render's TLS proxy.
- `includes/documents.php` — `private_document_root()` reads `getenv('PRIVATE_STORAGE_PATH')` (outside public web root) and falls back to `dirname($documentRoot) . '/pcb_management_private'` on local XAMPP.

### Verified test results
- `php -l` passed with zero syntax errors on `config/database.php`, `includes/bootstrap.php`, and `includes/documents.php`.
- Local `.env` connection verified (`users` count = `2`), `APP_BASE=/pcb_management`, `private_document_root()=C:\xampp\pcb_management_private`.
- All 7 required PHP extensions verified loaded (`pdo`, `pdo_pgsql`, `pgsql`, `zip`, `mbstring`, `fileinfo`, `SimpleXML`).
- Live XAMPP Apache `/pcb_management/login.php` returned `HTTP 200`.
- **Limitation:** `docker` is not installed on this Windows host, so `docker build` / container run could not be executed locally. No database schema or business records were modified.

## Obsolete Database Table & Backend Cleanup (Migration 022) - 2026-12-29

### Backup
- Pre-migration custom-format PostgreSQL backup created at `C:\xampp\pcb_management_before_022_cleanup.dump` (`388644` bytes, 855 TOC entries).

### Migration applied
- **`database/migrations/022_remove_obsolete_location_transfer_adjustment_tables.sql`** (recorded in `schema_migrations`, checksum prefix `593a6e4b3560f4f7`).
- Dropped **8** foreign-key constraints referencing `storage_locations(id)` on nullable historical columns (columns themselves preserved untouched).
- Dropped **8** empty (`0` rows), exclusively obsolete tables belonging to removed workflows (**66 → 58 public tables**):
  1. `outward_allocation_locations`
  2. `pcb_dispatch_item_locations`
  3. `stock_location_balances`
  4. `stock_adjustment_history`
  5. `stock_adjustment_register`
  6. `stock_transfer_history`
  7. `stock_transfer_register`
  8. `storage_locations`

### Retained intentionally (58 tables)
- All populated business tables, master tables, history/audit tables, BOM tables (including `bom_masters` and `bom_revision_history_lines`), FIFO/material issue/production tables, serial & component usage traceability tables, dispatch & return tables, QC tables (active `qc_reports` + legacy `qc_inspection*` historical records), rejected material/PCB tables, `units_of_measure` (legacy nullable FKs), `users`, `activity_logs`, `documents`, `document_library_entries`, and `schema_migrations`.

### Active PHP references cleaned
- `includes/bootstrap.php` (`component_available_quantity`, `finished_pcb_available_quantity` read directly from batch `available_quantity`)
- `includes/production_stock.php` (`production_component_fifo_batches`)
- `inventory/index.php`
- `inventory/finished_pcbs.php`
- `manufacturing/index.php` (`record_disposition`)
- `manufacturing/material_issue.php`
- `material_outward/index.php`
- `reports/index.php` (removed obsolete `stock_transfer` and `stock_adjustment` reports; replaced `storage_locations` joins in `batch_lot_stock` and `stock_movements`)

### Verified test results
- `php -l` passed with zero syntax errors on all 8 modified PHP files.
- Authenticated route check passed **16 / 16** (Dashboard, PCB/Component Inventory list & detail, Material Inward detail, PCB Inward, Material Outward detail, Dispatch detail, Production Order detail, Material Issue, Material Returns, QC Documents, Reports `batch_lot_stock` & `stock_movements`, Traceability Search).
- Stock balances, FIFO, and traceability verified unchanged:
  - `component_available_quantity(1) = 396`
  - `finished_pcb_available_quantity(MODEL-A 1.0) = 2`
  - `finished_pcb_available_quantity(MODEL-B 1.1) = 1`
  - FIFO batch for component `1`: `id=44`, lot `500`, `available_quantity=396`
  - Traceability search `2027`: `1` batch, `1` dispatch (`101`)
- No existing business records or UI workflows were changed.

## Simplified ~20-Table Database Redesign Proposal (Read-Only — Awaiting Approval) - 2026-12-29

> **Status:** Proposal only. **Zero database changes executed.** No tables were deleted, merged, renamed, or migrated.

### Summary
- **Current database:** `66` public tables (many empty, duplicate, mixed, or repetitive `*_history` tables).
- **Proposed target:** **`23` tables** (~65% reduction) while keeping unrelated modules strictly separated and preserving **100%** of existing records, FIFO balances, serials, BOMs, QC documents, permissions, and audit history.
- **How 43 tables are safely reduced:**
  - **12 repetitive history/revision tables** (`component_revisions`, `component_supplier_history`, `supplier_history`, `customer_history`, `pcb_model_history`, `pcb_version_history`, `bom_revision_history`, `inward_history`, `outward_history`, `material_issue_batch_history`, `production_order_history`, `device_serial_history`, `pcb_dispatch_history`, `rejected_material_history`) → consolidated into existing **`activity_logs`** (adding nullable `entity_type`, `entity_id`, `old_data JSONB`, `new_data JSONB` with index).
  - **9 zero-row obsolete tables** (`storage_locations`, `stock_location_balances`, `outward_allocation_locations`, `pcb_dispatch_item_locations`, `stock_adjustment_register`, `stock_adjustment_history`, `stock_transfer_register`, `stock_transfer_history`, `bom_revision_history_lines`) → dropped after verified backup & code cleanup.
  - **1 legacy table** (`units_of_measure`, 1 row) → dropped after preserving any historical unit label as plain text (all FKs already nullable since migration 020).
  - **21 fragmented same-module tables** → consolidated into their owning module tables (e.g., `bom_masters` + `bom_revisions`, `bom_items` + `bom_import_lines`, `material_outward` + `material_issue_items`, `pcb_serial_numbers` + `device_serial_number_register`, `inward_item_details` split into `material_inward` and `pcb_inward`, `document_library_entries` → `documents`).
- **Backup & rollback plan:** Full custom-format `pg_dump -Fc` backup → test restore on isolated database → single transactional versioned migration (`022_simplify_schema.sql`) → full E2E verification → keep old backup for instant rollback.

## PostgreSQL Database Structure Audit (Read-Only — Awaiting Approval) - 2026-12-29

> **Status:** Read-only audit completed. **No tables were deleted, renamed, merged, or modified.** Zero data or stock changes were made.

### Summary of live database
- **Total public tables:** **66** (user requested audit of 63; actual PostgreSQL `public` schema has 66 tables).
- **Tables with data:** 50 tables contain rows; 16 tables have 0 rows.
- **Tables mixing unrelated module data (4 active + 2 obsolete):**
  1. `inward_item_details` (4 rows, 22 cols, 10 FKs) — mixes **Material Inward** (`component_inward_id`, `component_id`) and **PCB Inward** (`pcb_inward_id`, `pcb_version_id`).
  2. `inward_history` (5 rows, 9 cols, 3 FKs) — mixes **Material Inward** (`inward_id`) and **PCB Inward** (`pcb_inward_id`).
  3. `rejected_material_history` (1 row, 8 cols, 3 FKs) — mixes **Rejected Materials** (`rejected_material_id`) and **Rejected PCBs** (`rejected_pcb_id`).
  4. `stock_location_balances` (0 rows) — mixes **Component Inventory** (`component_batch_id`) and **PCB Inventory** (`finished_pcb_batch_id`), and is tied to unused storage locations.
  5. `stock_adjustment_register` (0 rows) / `stock_transfer_register` (0 rows) — legacy dual-target tables (component + finished PCB).
- **Overlapping / legacy subsystems:**
  - **Dual Serial Registers:** `pcb_serial_numbers` (5 rows — supplier & manufactured) vs. `device_serial_number_register` (3 rows — manufactured only, linked to `device_component_batch_usage`).
  - **Dual QC Subsystems:** Active document QC (`qc_reports`, 1 row + `documents`) vs. legacy stage/template QC (`qc_inspection_stages`, `qc_test_templates`, `qc_inspections`, `qc_inspection_results`).
- **Unused / obsolete / historical-only tables (0 rows unless noted):**
  - Storage locations (unused in UI): `storage_locations`, `stock_location_balances`, `outward_allocation_locations`, `pcb_dispatch_item_locations`.
  - Redirected inventory workflows: `stock_adjustment_register`, `stock_adjustment_history`, `stock_transfer_register`, `stock_transfer_history`.
  - Legacy unit master: `units_of_measure` (1 row; columns nullable per migration 020).
  - Trigger/internal BOM tables with 0 PHP references: `bom_masters` (10 rows), `bom_revision_history` (1 row), `bom_revision_history_lines` (0 rows).
- **Proposed corrections (awaiting user approval before any DB change):**
  1. Split `inward_item_details` and `inward_history` into separate Material Inward and PCB Inward child/history tables (preserving all rows & FKs).
  2. Split `rejected_material_history` into separate `rejected_material_history` and `rejected_pcb_history` tables.
  3. Archive/deprecate (or keep read-only) the 8 zero-row storage-location / adjustment / transfer tables only after confirming no legacy reporting depends on them.
  4. Keep `qc_reports` + `documents` as the single active QC table set; leave legacy `qc_inspection*` tables read-only for history.
  5. Keep `bom_masters` intact as FK parent of `bom_revisions`, and keep `units_of_measure` read-only for historical records.
  6. Keep `components`, `suppliers`, `customers`, `pcb_models`, `pcb_versions`, `users`, `documents`, `activity_logs`, and `schema_migrations` as shared master/system tables.
  7. Retain `material_inward`, `inventory_batches`, `stock_movements`, `material_outward`, `material_issue_items`, `outward_allocations`, `material_issue_batch_history`, `production_orders`, `production_order_items`, `production_order_history`, `device_serial_number_register`, `device_serial_history`, `device_component_batch_usage`, `pcb_inward_register`, `finished_pcb_batches`, `finished_pcb_stock_movements`, `pcb_serial_numbers`, `pcb_dispatch_register`, `pcb_dispatch_items`, `dispatch_serial_number_details`, `pcb_dispatch_returns`, `pcb_dispatch_return_serials`, and `pcb_dispatch_history` cleanly mapped to their owning modules.

## Role Permissions Update, Admin Password Management & Settings Removal - 2026-12-29

### Implemented
1. **Employee Operational Permissions:**
   - Granted employees the same operational permissions as Admin across all operational modules:
     - `bom/import.php`: removed `require_admin()` (retains `require_login()`).
     - `bom/index.php`, `components/index.php`, `suppliers/index.php`, `pcb_versions/index.php`, `inventory/index.php`, `manufacturing/index.php`, `manufacturing/material_disposition.php`, `reports/index.php`: enabled operational access (`$isAdmin = true`).
   - All existing operational modules (`customers/index.php`, `material_inward/index.php`, `pcb_inward/index.php`, `material_outward/index.php`, `dispatch/index.php`, `manufacturing/material_issue.php`, `quality_control/documents.php`, `traceability/index.php`, etc.) already allow authenticated Admin and Employee users.
2. **Admin-Only Permissions (preserved & enforced server-side):**
   - `users/index.php` (`require_admin()`): User Management, including Admin self-password change (verifies current password, min 6 chars) and Employee password reset/creation (min 6 chars).
   - `activity_logs/index.php` (`require_admin()`): Activity Logs.
   - `database/migrate.php` (`require_admin()`): Database Migrations (fixed active nav key from `'settings'` to `'database_migrations'`).
   - `db_test.php` (`require_admin()`): internal DB diagnostic.
3. **Settings Module Removal:**
   - Removed the `Settings` link from `$sections['SYSTEM']` in `includes/layout.php` (hidden for both Admin and Employee).
   - Replaced `coming-soon.php` with an immediate `HTTP 404` response (`Page not found.`) so Settings cannot be accessed via direct URL by either role.
   - No database tables, existing records, or internal configuration files were deleted or modified.

### Files changed
- `includes/layout.php`
- `coming-soon.php`
- `bom/import.php`
- `bom/index.php`
- `components/index.php`
- `suppliers/index.php`
- `pcb_versions/index.php`
- `inventory/index.php`
- `manufacturing/index.php`
- `manufacturing/material_disposition.php`
- `reports/index.php`
- `database/migrate.php`
- `users/index.php` *(password management from prior step)*
- `PROJECT_STATUS.md`

### Verified test results
- `php -l` passed with zero syntax errors on all 12 modified PHP files.
- Access matrix passed **18 / 18**:
  - Employee gets `HTTP 200` with full add/edit/import controls on `components/index.php`, `suppliers/index.php`, `pcb_versions/index.php`, `bom/import.php`, `bom/index.php`, `inventory/index.php?tab=pcb`, `manufacturing/index.php`, `manufacturing/material_disposition.php`, `reports/index.php`, and `traceability/index.php`.
  - Employee gets `HTTP 403` on `users/index.php`, `activity_logs/index.php`, and `database/migrate.php`.
  - Admin gets `HTTP 200` on `users/index.php`, `activity_logs/index.php`, and `database/migrate.php`.
  - Both Admin and Employee get `HTTP 404` on `coming-soon.php?module=settings`, and no `coming-soon.php?module=settings` link appears in any rendered page.
- Live XAMPP Apache verified `http://localhost/pcb_management/coming-soon.php?module=settings` returns `HTTP 404`.
- No database tables, stock calculations, or existing records were altered.

## Complete End-to-End System Audit & Verification - 2026-12-28

### Test coverage executed
1. **PHP Syntax (`php -l`):** `46 / 46` PHP files checked, **0 syntax errors**.
2. **Authenticated Page-Render Audit (`40` routes across all modules):**
   - `dashboard/index.php`, `users/index.php`, `components/index.php` (list + `?view=1`), `suppliers/index.php` (list + `?view=1`), `customers/index.php` (list + `?view=19`), `pcb_versions/index.php` (list + `?model=1` + `?version=1`), `bom/index.php` (list + `?version=4&revision=31`), `bom/import.php`, `inventory/index.php` (`?tab=pcb`, `?tab=pcb&batch=31`, `?tab=components`, `?tab=components&batch=44`), `material_inward/index.php` (list + `?view=47`), `pcb_inward/index.php`, `material_outward/index.php` (list + `?view=45`), `dispatch/index.php` (list + `?view=16`), `manufacturing/index.php` (list + `?view=20`), `manufacturing/material_issue.php`, `manufacturing/material_disposition.php`, `quality_control/documents.php`, `quality_control/rejected_materials.php`, `quality_control/rejected_pcbs.php`, `documents/records.php`, `documents/library.php`, `reports/index.php`, `traceability/index.php` (empty + `?q=2027`), `activity_logs/index.php`, `database/migrate.php`, `coming-soon.php?module=settings`.
   - Initial result: **39 passed, 1 failed** (`material_inward/index.php?view=47`).
   - Re-test after fix: **40 / 40 passed** (zero PHP warnings, notices, or PDOExceptions).
3. **Live XAMPP Apache HTTP Checks:** `19 / 19` routes returned `HTTP 200` (`login.php`) or `HTTP 302 -> /pcb_management/login.php` (auth guard), zero 404/500 errors.
4. **PostgreSQL Data Integrity & Reconciliation Audit:**
   - `0` issues across all 10 checks: `inventory_batches` balance equation, `finished_pcb_batches` balance equation, `outward_allocations` accounting, `material_issue_items` accounting, duplicate `pcb_serial_numbers`, duplicate `device_serial_number_register`, duplicate `finished_pcb_batches.batch_number`, dispatched serials missing `dispatch_serial_number_details`, orphan `device_component_batch_usage`, orphan `qc_reports` documents.
5. **Full End-to-End Business Workflow Test (`27 / 27` assertions passed inside rolled-back transaction):**
   - Created 2 temporary suppliers (`E2E-SUP-1`, `E2E-SUP-2`), 1 customer (`E2E Test Customer`), 2 components (`E2E-C1`, `E2E-C2`), 1 PCB model (`E2E-MOD`) with 2 versions (`V1.0`, `V2.0`), 3 component inward batches (including partial rejection), and 2 multi-component BOMs.
   - Verified BOM requirements & stock independence (no duplication across BOMs, no deduction on PO creation).
   - Verified FIFO material issue across 2 batches (`E2E-LOT-1A:4`, `E2E-LOT-1B:4`).
   - Verified production completion with manual serials (`E2E-SN-001..003`), automatic component consumption (`C1=6`, `C2=9`), idempotency against duplicate completion (`0` newly consumed), and zero double-deduction of `inventory_batches`.
   - Verified material return (`+1` restored `C1` stock `2 -> 3`), material rejection (did not alter physical stock), and DB CHECK constraint blocking excess return (`SQLSTATE 23514`).
   - Verified independent PCB Inward (`V2.0` stock `= 2.0`, `movement_type = 'pcb_inward'`).
   - Verified PCB Dispatch (`V1.0` stock `3 -> 1`), Dispatch Return (`1 -> 2`, serial restored to `available`).
   - Verified `traceability_search()` by serial (`E2E-SN-001`), component lot (`E2E-LOT-1A`), and customer (`E2E Test Customer`).
   - Verified `qc_version_traceability()` resolves model, version, batch, 3 serials, and 3 component lots.

### Bug discovered & fixed
- **`material_inward/index.php` line 198:** `?view=<id>` crashed with `SQLSTATE[42P01]: Undefined table: missing FROM-clause entry for table "l"` because `l.name AS location_name` remained in the `SELECT` list after `storage_locations l` was removed. Replaced with `NULL::text AS location_name`. Re-tested `?view=47`: renders cleanly (`12315` bytes).

### Cleanup & baseline verification
- All temporary `E2E-` workflow records were executed inside a single PostgreSQL transaction and rolled back.
- Temporary baseline snapshot file deleted.
- Verified **0 drift** across all **66** public tables and exact match on all original `inventory_batches` (`id=1`, `id=44`) and `finished_pcb_batches` (`id=30`, `id=31`) balances.
- No schema changes were required.

### Remaining issues / honest limitations
- Interactive browser login/click/file-upload sessions were not executed via Chrome because existing user passwords are stored hashed and no plaintext test account was provided.
- `pcb_inward/index.php:268` retains the pre-existing relative back link noted earlier (left untouched per explicit instruction not to modify PCB Inward).
- `inventory/adjustments.php` and `inventory/transfers.php` still reference legacy `JOIN units_of_measure` (unused/redirected routes).

## QC Placement Correction in PCB Inventory & QC Sidebar - 2026-12-28

### Implemented
1. **Finished PCB Batches table (`inventory/finished_pcbs.php`):**
   - Removed the `QC Report` column completely (header, cell, and empty-row `colspan` adjusted from `10` to `9`).
   - All other columns and functionality remain unchanged.
2. **Available Stock by PCB Model and Version table (`inventory/finished_pcbs.php`, `includes/traceability.php`):**
   - Kept the `QC` column as the last column.
   - Replaced the old `Upload / View` link with the automatic QC upload & traceability workflow showing **Upload** (auto-submitting file picker calling `action=upload_version_qc` with `pcb_version_id`) and **View** (when a current QC document exists).
   - Added `qc_version_traceability()`, `qc_current_doc_for_version()`, and `qc_save_version_document()`: automatically resolves `pcb_model_id`, `pcb_version_id`, and all available related batches, production orders, serial numbers, and component batches into a single current QC record per model/version without creating duplicates when multiple batches exist.
   - Replaces the previous document cleanly: stores the new document first inside a DB transaction, deletes old DB record(s) only after the new insert succeeds, and unlinks old private file(s) only after commit.
3. **Quality Control Sidebar (`quality_control/documents.php`):**
   - Removed the old QC upload form and all manual input fields completely.
   - Displays all uploaded QC documents (including those uploaded from PCB Inventory) with their automatic traceability details, **View** and **Download** actions, and search.

### Files changed
- `includes/traceability.php`
- `inventory/finished_pcbs.php`
- `quality_control/documents.php`
- `PROJECT_STATUS.md`

### Verified test results
- `php -l` passed with zero syntax errors on all 3 modified PHP files.
- Verified `qc_version_traceability()` against live records:
  - `MODEL-B 1.1` (`version_id=4`) links batch `2027`, serials `1, 2, 3`, and 2 component batches (lots `50`, `500`).
  - `MODEL-A 1.0` (`version_id=1`) links batch `2026` and serials `11, 12`.
- Verified rendered `inventory/finished_pcbs.php`: `QC Report` column removed from Finished PCB batches table, all other columns unchanged, `QC` column retained as last column in Available stock table with direct `upload_version_qc` **Upload** action.
- Verified rendered `quality_control/documents.php` `<main>` content: no POST upload form and no file input; search, **View**, **Download**, and existing documents preserved.
- Confirmed live user QC upload (`qc_reports.id=4`, `documents.id=9`) automatically populated `pcb_model_id=1`, `pcb_version_id=1`, `finished_pcb_batch_id=30`, and `serial_number="11, 12"` without manual input.

## Automatic QC Traceability, Replacement Upload & Central Traceability Search - 2026-12-28

### Implemented
1. **Automatic QC Traceability & Single-Document Replacement (`includes/documents.php`, `includes/traceability.php`, `documents/download.php`):**
   - Added `validate_qc_upload()` and `store_private_qc_document()`: accepts general file formats up to `10 MB` with safe server-side checks (`UPLOAD_ERR_OK`, `is_uploaded_file`, sanitized basename, `finfo` MIME detection, stored outside web root with random 48-hex storage key and `0600` permissions). Blocks dangerous executable/script extensions (`.php`, `.phtml`, `.phar`, `.exe`, `.bat`, `.cmd`, `.sh`, `.js`, `.html`, `.htm`, `.svg`, etc.).
   - Updated `documents/download.php` to allow safe inline viewing for `application/pdf`, `image/jpeg`, `image/png`, `image/webp`, `image/gif`, and `text/plain` with `X-Content-Type-Options: nosniff`; other formats download as attachment.
   - Added `qc_batch_traceability()` and `qc_save_batch_document()`: automatically populates `pcb_model_id`, `pcb_version_id`, `finished_pcb_batch_id`, `production_order_id`, actual `pcb_serial_numbers` for that batch, and summary remarks referencing linked component batch lots/codes from `device_component_batch_usage`.
   - Enforces one current QC document per finished PCB batch: stores the new document first inside a DB transaction, deletes the old document DB record(s) only after the new insert succeeds, and unlinks the old private file(s) only after commit.
2. **PCB Inventory QC Actions (`inventory/finished_pcbs.php`):**
   - Added direct `upload_batch_qc` POST handler using `qc_save_batch_document()` (no redundant manual fields required).
   - Updated the **Finished PCB batches** table and batch detail view to provide only **Upload** (auto-submitting file picker that replaces the current doc) and **View** (shown when a current QC doc exists).
   - Fixed the batch detail Back button (`href="finished_pcbs.php"` → `href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb"`).
3. **Quality Control Sidebar (`quality_control/documents.php`):**
   - Shares the exact same `qc_reports` / `documents` records uploaded from PCB Inventory.
   - When uploading for a `finished_pcb_batch_id`, routes through `qc_save_batch_document()` so it auto-links traceability and replaces the previous file.
   - Removed the restrictive `accept="..."` filter so all safe formats can be uploaded.
4. **Central Traceability Search (`traceability/index.php`, `includes/layout.php`):**
   - Added **Traceability Search** to the sidebar right after **Reports**.
   - Searches across the live PostgreSQL database by PCB serial number, PCB batch number, PCB model/version, component reference/code/description/MPN, component batch/lot number, manufacturer, production order number, dispatch reference, customer, and QC title/filename.
   - Displays full connected chains with direct links to each record and explicit `Not linked` / `No component batch usage linked` indicators where relationships are absent:
     - PCB batch/serial → model/version → production order / BOM (or supplier inward) → PCB serials → component batches used → QC document → dispatch/return history.
     - Component batch → inward/supplier/manufacturer → material issues & production orders → linked PCB serials/batches/QC/dispatch.
   - Never invents missing traceability; existing records (including historical QC report `#3` and document `#8`) were preserved untouched.

### Files created/changed
- `includes/documents.php`
- `includes/traceability.php` *(new)*
- `documents/download.php`
- `inventory/finished_pcbs.php`
- `quality_control/documents.php`
- `traceability/index.php` *(new)*
- `includes/layout.php`
- `PROJECT_STATUS.md`

### Verified test results
- `php -l` passed with zero syntax errors on all 7 PHP files.
- Verified real database traceability for batch `31` (`2027`): `MODEL-B 1.1`, `PO-20261228-F61C07`, 3 serials (`1`, `2`, `3`), 2 component batches (lots `50` and `500`), dispatch `101` (`Saltriver ADTS`).
- Verified `traceability_search()` across live identifiers: serial `1`, batch `2027`, component lot `500` (traces to serials `2` and `3`), PO `PO-20261228-F61C07`, customer `Saltriver`, and QC filename `WhatsApp` (finds document `#8`).
- Verified dangerous `.php` upload is rejected by `validate_qc_upload()`.
- Verified rendered `inventory/finished_pcbs.php` displays direct `upload_batch_qc` upload form and has no broken `finished_pcbs.php` back link.
- Verified rendered `traceability/index.php?q=2027` displays the full connected chain.
- Verified live XAMPP Apache returns `HTTP 302 -> /pcb_management/login.php` auth guard on `traceability/index.php`.
- Verified existing `qc_reports` (`1`) and `documents` (`2`) counts unchanged.

### Honest remaining gaps
- Interactive browser file upload/replacement through a logged-in session was not executed because existing user passwords are stored hashed and no plaintext test account was provided.
- `pcb_inward/index.php:268` still has the pre-existing relative back link noted in the prior pass (left untouched per instruction not to modify PCB Inward).
- Existing QC report `#3` (`serial_number = '12344'`) has `finished_pcb_batch_id = NULL` and `production_order_id = NULL`; it is preserved as-is and shown cleanly as `Not linked` in Traceability Search.

## PCB Dispatch Status UI Removal & Broken Internal Link Fixes - 2026-12-28

### Implemented
1. **PCB Dispatch (`dispatch/index.php`):**
   - Removed the `Status` dropdown filter (`name="status"`), `$statusFilter` query filtering, and `&status=...` pagination parameter.
   - Removed the `Status` column (`<th>Status</th>` / `<td><?=e($row['status'])?></td>`) from the dispatch list table and updated empty-state `colspan` from `8` to `7`.
   - Removed the status badge (`Submitted` / `Dispatched` / `Rejected`) from the dispatch detail view header.
   - Preserved all dispatch details, fields, dates, quantities, customers, serial numbers, history, and return functionality. Every submitted dispatch continues to be saved directly with `status = 'dispatched'`.
2. **Broken Internal Links Audit & Fixes:**
   - Replaced broken relative `href="module/index.php"` links (which resolved as `/pcb_management/module/module/index.php` → 404) with `<?= e(APP_BASE) ?>/module/index.php`:
     - `dispatch/index.php`: `All dispatches` Back button
     - `components/index.php`: `All components` Back button and component list row link
     - `customers/index.php`: `All customers` Back button
     - `inventory/index.php`: `All batches` Back button (`?tab=components`)
     - `manufacturing/index.php`: `All production orders` Back button
     - `material_inward/index.php`: `All inward entries` Back button
     - `material_outward/index.php`: `All issues` Back button
     - `pcb_versions/index.php`: `All versions` and `All models` Back buttons
     - `suppliers/index.php`: `All suppliers` Back button
   - **Intentionally NOT modified (per explicit instruction):** `pcb_inward/index.php:268` still has `href="pcb_inward/index.php"` (resolves to `pcb_inward/pcb_inward/index.php`) because PCB Inward was explicitly excluded from changes.

### Files changed
- `dispatch/index.php`
- `components/index.php`
- `customers/index.php`
- `inventory/index.php`
- `manufacturing/index.php`
- `material_inward/index.php`
- `material_outward/index.php`
- `pcb_versions/index.php`
- `suppliers/index.php`
- `PROJECT_STATUS.md`

### Verified test results
- `php -l` passed with zero syntax errors on all 9 modified PHP files.
- Full PHP internal link & `redirect()` audit dropped from **12 broken links** to **1** (only the intentionally untouched `pcb_inward/index.php:268`).
- Authenticated CLI render of `dispatch/index.php` verified: no status filter dropdown, no `Status` column header, no `badge-status` badge, search input and all 7 remaining columns retained, `colspan="8"` removed, and all required form fields retained.
- Live XAMPP Apache verified `HTTP 302 -> /pcb_management/login.php` (auth guard, no 404/500) for all 9 fixed routes: `dispatch/index.php`, `components/index.php`, `customers/index.php`, `inventory/index.php?tab=components`, `manufacturing/index.php`, `material_inward/index.php`, `material_outward/index.php`, `pcb_versions/index.php`, `suppliers/index.php`.
- No database records, inventory, transactions, or permissions were modified. PCB Inward was not modified.

## Production Consumption, Material Returns & Dynamic PCB Dispatch - 2026-12-28

### Database backup and migrations
- Verified pre-change PostgreSQL custom-format backup created at `C:\xampp\pcb_management_before_022.dump` (`387687` bytes, exit code `0`, 855 TOC entries).
- No structural database migration was required; all existing tables, foreign keys, UNIQUE constraints, and CHECK constraints already support consumption, batch returns, and serialized dispatch.
- Historical data repair performed safely using existing relationships (no fake/test business records created, no stock recreated or double-deducted):
  - Set `finished_pcb_batches.has_individual_serials = TRUE` on 1 existing manufactured batch (`id=31`, batch `2027`) that already had 3 real rows in `pcb_serial_numbers` (`1`, `2`, `3`).
  - Synchronized missing consumption records for existing completed order `PO-20261228-F61C07` (`production_order_item_id=26`) using FIFO over its real issued batch allocations (`48` = 1 unit from lot `50`, `49` = 2 units from lot `500`):
    - Device serial `1` ← lot `50` (`1.0000`), serial `2` ← lot `500` (`1.0000`), serial `3` ← lot `500` (`1.0000`).
    - `outward_allocations.id=48`: Issued `1.0000`, Consumed `1.0000`, Returned `0.0000`, Rejected `0.0000`, Remaining `0.0000`.
    - `outward_allocations.id=49`: Issued `2.0000`, Consumed `2.0000`, Returned `0.0000`, Rejected `0.0000`, Remaining `0.0000`.
    - `material_issue_items.id=56`: Issued `3.0000`, Consumed `3.0000`, Returned `0.0000`, Rejected `0.0000`.
    - `inventory_batches` verified identical before and after (`id=1`: avail `0.0000`, issued `50.0000`; `id=44`: avail `396.0000`, issued `54.0000`).

### Implemented
1. **Production Management – Component Consumption (`includes/production_stock.php`, `manufacturing/index.php`):**
   - Added `production_record_bom_consumption()` which runs automatically inside `record_output` for every BOM component independently using FIFO over approved `outward_allocations` for that `production_order_item_id` and `component_id`.
   - Links each consumed component batch to its manually entered device serial in `device_component_batch_usage`, updates `outward_allocations.quantity_consumed` and `material_issue_items.quantity_consumed`, and logs `material_issue_batch_history` (`event_type = 'consumed'`).
   - Idempotent per `(device_serial_id, component_id)` so repeated completion or sync cannot duplicate consumption.
   - Never deducts `inventory_batches` again (stock was already deducted at material issue).
   - Fixed `record_output` to always set `finished_pcb_batches.has_individual_serials = TRUE` when serials are registered.
   - Added an idempotent `sync_consumption` action (shown only when a completed/in-progress order has unconsumed issued balance and registered devices).
   - Added `Remaining` column to the Approved material issues table on the production order detail view.
   - Added `error_log()` logging in production `PDOException`/`Throwable` catch blocks.
2. **Material Returns (`manufacturing/material_disposition.php`, `manufacturing/index.php`):**
   - Synchronized directly with Production Management over the exact same `outward_allocations` / `material_issue_items` / `device_component_batch_usage` tables.
   - Shows `Issued`, `Consumed`, `Returned`, `Rejected`, and `Remaining = Issued - Consumed - Returned - Rejected` separately per original component batch, plus linked PCB serial numbers.
   - Removed the unused `return_location_id` storage-location dropdown.
   - Added `in_progress` to the status filter and `return_to=material_disposition` redirect so users remain on Material Returns after recording a disposition.
   - Removed leftover self-approval check from `record_disposition`, added `0.00005` tolerance guards, restored `stock_location_balances` only when location rows already exist for returns, and kept `inventory_batches` untouched on rejections.
3. **PCB Dispatch – Dynamic Stock Logic (`dispatch/stock_options.php`, `dispatch/index.php`):**
   - Added authenticated JSON endpoint `dispatch/stock_options.php` (`Cache-Control: no-store`) returning:
     - Active versions strictly belonging to a selected `model_id`.
     - Actual total available finished-PCB stock and matching released batches (`available_quantity > 0`) for a selected `model_id` + `version_id`.
     - Actual available quantity and available serial numbers strictly belonging to a selected `batch_id`.
   - Rebuilt the dispatch form cascade in JavaScript (`AbortController` + request sequence counters): selecting model clears version/batch/serials/quantity; selecting version fetches actual stock and matching batches (shows `0` and blocks submit when empty); selecting batch reloads its available quantity and available serials only.
   - Fixed `data-pcb-version-id` bug (previously output `version_number` instead of ID).
   - Removed the duplicate second `<select id="dispatchSerials" name="serial_numbers[]">`.
   - Added `remarks` textarea mapped directly to `pcb_dispatch_register.remarks` while retaining all required fields (Dispatch Date, Customer, PCB Model, PCB Version, Finished PCB Batch Number, Available Quantity read-only, Dispatch Quantity, optional Production Order, Manufacturer, Individual PCB Serial Numbers, Dispatch Reference, optional Invoice Number, Challan Number, Remarks, Transport Details, Purpose, Item Remarks).
   - Hardened server-side validation: verifies model and version match the batch, detects serialized batches via `has_individual_serials OR EXISTS (SELECT 1 FROM pcb_serial_numbers ...)`, validates positive integer quantity `<= available_quantity`, rejects duplicate/unavailable/wrong-batch serials, revalidates with `FOR UPDATE`, deducts stock atomically exactly once, updates linked `device_serial_number_register` status to `shipped` and `customer_id`, and logs technical errors via `error_log()`.

### Exact files created/changed
- `includes/production_stock.php`
- `manufacturing/index.php`
- `manufacturing/material_disposition.php`
- `dispatch/stock_options.php` *(new)*
- `dispatch/index.php`
- `PROJECT_STATUS.md`

### Verified test results
- `php -l` passed with zero syntax errors on all 5 PHP files.
- Live XAMPP Apache responded `HTTP 200` on `/pcb_management/login.php` and `HTTP 302 -> /pcb_management/login.php` (authenticated guard) on `/pcb_management/dispatch/stock_options.php?model_id=1`.
- Rendered `manufacturing/index.php?view=20` verified: shows actual consumption (`lot 50`, `lot 500`), `Issued 3 / Consumed 3 / Remaining 0`, no `"No actual batch consumption recorded."`, and hides the sync button when fully reconciled.
- Rendered `manufacturing/material_disposition.php` verified: shows `PO-20261228-F61C07`, batch `1` (`1.0000`) and batch `44` (`2.0000`) separately, locks zero-remaining rows, and omits storage-location dropdown.
- `dispatch/stock_options.php` JSON API verified:
  - `model_id=1` returns only `MODEL-A` versions; `model_id=2` returns only `MODEL-B` versions.
  - `model_id=1, version_id=1` returns `available_quantity: 2` and batch `30` (`2026`, serials `11, 12`).
  - `model_id=2, version_id=4` returns `available_quantity: 3` and batch `31` (`2027`, serials `1, 2, 3`).
  - `model_id=1, version_id=3` returns `available_quantity: 0` and `batches: []`.
- Rendered `dispatch/index.php` verified: exactly one `#dispatchSerials`, one `name="serial_numbers[]"`, read-only `#dispatchAvailableQty` defaulting to `0`, and all required fields retained.
- Rolled-back transactional verification suite passed all assertions:
  - Multi-component completion consumption (2 independent BOM components, FIFO split across 2 batches for component 1, zero double-deduction of `inventory_batches`, idempotent repeat call = `0` newly consumed).
  - Material Returns CHECK constraint blocks return `> remaining` (`SQLSTATE 23514`); valid return restores `inventory_batches`; valid reject leaves `inventory_batches` unchanged.
  - Dispatch deducts batch `31` once (`3 -> 1`), updates device serial `1` to `shipped`, leaves serial `3` `available`, rejects duplicate serial (`SQLSTATE 23505`), rejects wrong-batch serial `11` (`SQLSTATE 23503`), and rejects excessive quantity `5 > 1`.
  - All database table counts matched identically before and after rolled-back tests.

### Not tested / honest limitations
- Interactive authenticated browser clicks (login → form submit → UI alerts) were not run in this session because existing user passwords are stored hashed and no plaintext test account was provided. All live Apache unauthenticated HTTP checks, authenticated CLI renders of the actual PHP scripts, JSON API responses, and rolled-back PostgreSQL transactional tests passed.

## BOM, PCB Model/Version, and PCB Outward Completion - 2026-12-26

### Database backup and migration
- Pre-change dispatch/BOM backup: `C:\xampp\pcb_management_before_019.dump` (385276 bytes).
- Migration `019_dispatch_fields_bom_active.sql` applied live.
- Added optional dispatch production order, manufacturer and invoice columns plus BOM `is_active` default Active/indexes.
- Existing BOM revision statuses, PCB stock, dispatch history and serial records were preserved.

### Implemented
- New BOM revisions are created with separate `is_active=TRUE` and preserve `draft/published/superseded` revision status workflow.
- New PCB models and versions remain automatically Active; creation forms have no status selector. Existing Edit controls remain unchanged.
- PCB Inventory now keeps Finished PCB batches at the top and Available stock by PCB model/version at the bottom with exact nine headings.
- PCB Dispatch form server logic includes customer, PCB model/version, batch, available quantity, unit, production order, manufacturer, serial selection, dispatch reference, invoice, challan and remarks fields.
- Existing dispatch direct stock deduction and serial traceability logic remains intact; no approval workflow or storage-location logic was added.

### Tested successfully
- Live XAMPP: PCB Inventory rendered top Finished PCB batches and bottom nine-heading table.
- Live XAMPP: BOM page rendered; no existing BOM revision status was changed.
- Live XAMPP: PCB Dispatch route rendered with its heading and existing empty-stock state; no stock mutation occurred.
- Editor/PHP diagnostics passed for changed BOM, dispatch and inventory files.
- Migration 019 is Applied in the live migration page.

### Not tested / limitations
- Real dispatch POST, duplicate submit, serial validation and stock deduction were not executed because no genuine customer/batch/serial records were available and no test/demo records may remain.
- New BOM/PCB model/PCB version creation POST was not executed without isolated rollback data.
- Existing PCB Inward and stock calculations were not modified.

## Final PCB Inventory, PCB Dispatch and BOM Status Correction - 2026-12-26

### Database backup and migration
- Pre-migration backup: `C:\xampp\pcb_management_before_019.dump` (385276 bytes).
- Migration `019_dispatch_fields_bom_active.sql` applied live: dispatch register optional production/manufacturer/invoice fields and BOM `is_active` default Active/indexes.
- No existing BOM revision status (`draft/published/superseded`) was changed; existing PCB models/versions/stock/BOM/QC data was preserved.

### Implemented
- PCB Inventory top table is now Finished PCB batches, preserving existing batch/search/stock data and calculations.
- Bottom Available stock table now displays the exact nine headings: Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint, Assembly, QC.
- BOM components and selector remain absent from PCB Inventory.
- Bottom QC actions link to the existing Quality Control document page for model/version lookup.
- PCB Dispatch form fields were expanded to match PCB Inward form structure: dispatch date, customer, PCB version, available batch/quantity/unit, dispatch quantity, production order, manufacturer, serial selection, dispatch reference, invoice, challan, transport and remarks.
- Dispatch server logic retains existing direct batch deduction and serial status/detail validation. Optional production/manufacturer/invoice fields are saved additively.
- New BOM revisions receive `is_active=TRUE` separately from existing Draft/Published/Superseded revision status workflow.
- New PCB Models and PCB Versions keep Active creation behavior without creation status controls.

### Exact files changed
- `inventory/finished_pcbs.php`
- `dispatch/index.php`
- `bom/index.php`
- `bom/import.php`
- `database/migrations/019_dispatch_fields_bom_active.sql`
- `PROJECT_STATUS.md`

### Tested successfully
- Live XAMPP: PCB Inventory rendered top Finished PCB batches table and bottom nine-heading table.
- Live XAMPP: no PCB BOM components table or View BOM selector remains in PCB Inventory.
- Live XAMPP: PCB Dispatch page rendered with the new heading and existing empty-stock state; no page error or stock mutation occurred.
- Live XAMPP: Bill of Materials rendered.
- Editor/PHP diagnostics passed for all changed PHP and migration files.
- Migration 019 is Applied in the live migration page.

### Not tested / not claimed
- Dispatch POST with real stock/serial selection was not executed because no genuine finished-PCB batch/serial data was available and no test/demo business records may remain.
- BOM isolated creation POST was not executed against live data; `is_active=TRUE` is implemented in migration/backend create SQL without changing existing revisions.
- QC Upload/View/Download browser round trip is implemented through existing `quality_control/documents.php` and `documents/download.php`, but real file POST was not claimed unless a genuine business record existed.

## PCB Inventory Final Heading/Section Correction - 2026-12-26

### Implemented
- Removed the newly-added BOM component table and BOM model/version selector from the PCB Inventory page.
- Removed the newly-added separate QC Documents section from PCB Inventory.
- Existing PCB Inventory stock summary and finished-PCB batch table remain unchanged.
- Existing PCB Inventory QC Report links to the central Quality Control document page remain unchanged.
- No inventory stock calculations, transactions, Component Master, Component Inventory, PCB Inward/Outward, BOM import, central QC data or historical records were changed.

### Exact file changed
- `inventory/finished_pcbs.php`
- `PROJECT_STATUS.md`

### Tested
- Live XAMPP route `/inventory/index.php?tab=pcb` rendered successfully.
- Verified `PCB BOM components`, `View BOM` and the separate PCB Inventory `QC Documents` section are absent.
- Verified the existing Available stock by PCB model/version and finished-PCB stock areas remain present.
- Editor diagnostics passed for `inventory/finished_pcbs.php`.
- No temporary or demo business records were created or retained.

## Scoped PCB Inventory and BOM/QC Corrections - 2026-12-26

### Implemented
- PCB Inventory now includes a PCB model/version selector and a 9-column component table: Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint, Assembly, QC.
- The table uses the selected PCB version's latest applicable revision and imported workbook rows; it shows an empty-state when no imported BOM exists.
- PCB Inventory component QC controls upload multiple supported documents and link a central QC report to the BOM line, PCB model, PCB version and matching component MPN when available.
- A separate `QC Documents` section was added below the PCB component table with filename/document title, component/BOM, model/version, revision, upload date, search, View and Download.
- BOM import now uses INSERT/ON CONFLICT upsert instead of deleting existing `bom_import_lines`, preventing duplicate row corruption on repeated imports.
- Central Quality Control remains the document system and accepts the same uploaded files/relationships; existing `bom_import_line` document records remain included by a compatibility query.
- PostgreSQL backup created before this scoped pass: `C:\xampp\pcb_management_before_pcb_bom_qc.dump` (385276 bytes).

### Exact scoped files changed
- `inventory/finished_pcbs.php`
- `bom/import.php`
- `quality_control/documents.php`
- `PROJECT_STATUS.md`

### Tested
- PHP/editor diagnostics passed for all three scoped PHP files.
- Live XAMPP loaded PCB Inventory and displayed its PCB BOM/QC section and model/version selectors.
- Live XAMPP rendered the 9-column table header; no published/imported-row empty state is shown incorrectly for missing imports.
- Live XAMPP loaded BOM Import and confirmed file selection, Create draft, draft revision and Import controls render.
- Live XAMPP loaded central Quality Control and confirmed component/BOM relationships and multiple-file input render.
- Temporary QC upload attempt left 0 temporary QC reports after cleanup verification; no permanent test record remains.

### Not passed / not claimed
- Actual BOM workbook import POST and `save/display` were not executed against live business records to avoid modifying existing imports.
- Actual QC save/view/download POST round trip was not conclusively passed; the temporary browser upload produced 0 verified records and was cleaned. Existing upload/download code and MIME validation remain but need real end-to-end verification in a normal browser/session.
- No stock, PCB inward/outward, Component Master, Component Inventory, Production Order or unrelated module data was changed.

## Final Master Corrections - 2026-12-26

### Implemented
- Component Master Add/Edit/View/List now uses only Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint and Assembly.
- Assembly is a required Yes/No dropdown with no initial selection. Backend and migration checks reject values outside Yes/No.
- BOM Assembly import normalizes Yes/No and marks invalid/blank values as `assembly_correction_required`; original workbook/raw row values are preserved.
- Component search uses Reference, Description, Manufacturer and Manufacturer Part Number.
- Component Inventory table uses exactly the eight BOM headings; physical stock remains separate and actual quantities are from inventory transactions.
- Migration `018_qc_links_model_defaults.sql` applied live: optional component/BOM relationships added to QC reports and database defaults set to active for new PCB models/versions.
- Sidebar now has one Quality Control item; `/quality_control/documents.php` is the consolidated page and `/quality_control/index.php` redirects to it.
- QC documents remain a document-only module with optional Component, BOM Component, PCB model/version/batch, Production Order and Serial links; no new inspection workflow was added.
- New PCB models are forced Active in the backend and no Active checkbox/status selector is shown on model creation. New PCB versions are forced Active and no Status selector is shown on creation. Existing model/version records are unchanged and edit/status controls remain.
- Storage locations remain historical-only and are not exposed on the corrected component/PCB inventory surfaces or new transaction forms.

### Tested successfully
- Live XAMPP: Component Master renders eight fields and a blank Assembly dropdown.
- Live XAMPP: Component Inventory renders the exact eight-column structure and no storage-location text/filters.
- Live XAMPP: consolidated QC page renders component/BOM links and multiple-document upload controls.
- Live XAMPP: `/quality_control/index.php` redirects to `/quality_control/documents.php`.
- Live XAMPP: PCB Models & Versions renders add-model/add-version forms without creation Status/Active controls.
- Live migration page: migrations 017 and 018 are Applied.
- Editor diagnostics passed for Component Master, Inventory, QC pages, PCB Models/Versions and migration 018.

### Unit/48 investigation
- Component Master and BOM item rows do not require or display component Unit fields.
- PCB/order unit fields remain only for legitimate finished-PCB/production transaction units and historical compatibility.
- No hardcoded stock/default `48` was found. The only source occurrences of `48` are legitimate 48-character private document storage-key validation.
- No legitimate quantity or historical transaction containing 48 was changed.

### Not tested / limitations
- Component add/edit and stock-changing inward/issue/dispatch POST transactions were not run against live business records because no test or demo records are permitted.
- BOM workbook import POST was not re-executed to preserve existing imported records; existing parser and mapping were retained.
- Full suite button/click coverage for every historical module was not fabricated; live route smoke and editor diagnostics passed for the consolidated surfaces.

## Component Master Eight-Field Correction - 2026-12-26

### Database
- Migration `017_component_master_eight_fields.sql` applied live at `2026-12-26 16:38:21+05:30`.
- Added `components.qty` for BOM quantity per one PCB and a `components_assembly_yes_no_check` constraint.
- Added `bom_import_lines.assembly_correction_required` and marked existing imported blank/non-Yes/No Assembly values for correction without guessing or modifying the raw workbook value.
- Relaxed legacy component/BOM stock Unit NOT NULL fields so component master and component transactions no longer require an arbitrary Unit. Existing historical Unit values and quantities were not deleted or rewritten.

### Component Master form
- Add/Edit/View/List use only: Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint, Assembly.
- Component ID, Component Name, Category, Part Number, Unit, Technical Specifications, UL fields, IEC/CE details and Change Note were removed from the Add/Edit form.
- Assembly is a required dropdown with only blank/default `Select Assembly`, `Yes`, and `No`; no automatic Yes/No selection is made.
- Backend validates Qty as positive and Assembly as exactly Yes or No.
- Search is limited to Reference, Description, Manufacturer and Manufacturer Part Number.
- Internal component code/name fields remain for legacy database compatibility and are derived safely from entered data; existing records are preserved.

### BOM/Unit/48 investigation
- `Unit` is not required in Component Master or BOM item requirement rows; it was removed from Component Master, BOM draft add/edit, BOM export and Component Inward forms.
- `unit_id`/Unit remains only where the application legitimately represents PCB/order or historical transaction units, not as a component-master quantity/default.
- The only source occurrences of `48` were the secure 48-character storage-key format in `documents/download.php` and `includes/documents.php`, plus a historical advisory-lock reference; neither is a stock quantity or hardcoded component/PCB value.
- No occurrence of `48` was found as an inventory default or substitution. Legitimate historical quantities containing 48 were not altered.

### Live validation
- Migration 017 status is Applied in the live migration page.
- Live Component Master route rendered the exact eight fields and one blank-default Assembly Yes/No dropdown; legacy form labels were absent.
- Live BOM import route rendered exact workbook fields and `Value1`/`Assembly` mapping.
- Live Component Inward route rendered without a component Unit field or Unit display.
- Editor diagnostics passed for Component Master, BOM import/index/export and Component Inward.
- No component add/edit, stock, inward, issue or BOM import was executed against live business data; no sample/test records were created or retained.
- Existing imported BOM lines and workbook data were not deleted or re-imported.

## Final Master Implementation Corrections - 2026-12-26

### Database
- Existing backup remains `C:\xampp\pcb_management_pre_completion.dump`.
- Migration `015_pcb_receipt_bom_traceability.sql` Applied: links PCB inward items to production order items, BOM revisions and manufacturer names; finished PCB batches may retain BOM revision and manufacturer traceability.
- Migration `016_component_bom_fields.sql` Applied: adds `reference`, `value1`, `footprint`, and `assembly` columns to components and a component search index.
- No demo, dummy, sample, fake or test business records were created. The temporary QC JPEG verification record was removed.

### Location and inventory corrections
- Storage-location UI was removed from consolidated Inventory, Component Inventory, PCB Inward, Manufacturing output, Dispatch, and Component Inward forms.
- Obsolete direct Stock Transfer and Stock Adjustment routes now redirect to Component Inventory instead of exposing location workflows.
- Consolidated Inventory remains PCB/Component switchable and shows actual batch quantities with no location column/filter.
- Component Inventory and Component Master now expose/search Reference, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint and Assembly fields.

### PCB inward, outward and traceability
- PCB Inward now accepts a production order item, manufacturer, unit, batch, received quantity and manual serial numbers; it resolves the exact saved BOM revision for linked production or the latest published BOM when no order is linked.
- PCB Inward no longer requires a storage location and creates finished PCB stock without location balances.
- Manufactured output no longer requires a storage location and creates PCB serial records linked to the finished batch and production device serial record.
- PCB Dispatch now deducts batch stock directly and validates/manual-marks individual serial numbers as dispatched; quantity-tracked batches remain quantity-only.
- PCB Dispatch returns restore batch stock directly without recreating location balances.

### Live validation
- Editor diagnostics passed for PCB Inward, PCB Dispatch, Manufacturing, Inventory, Component Master, Component Inward and obsolete transfer/adjustment route redirects.
- Live XAMPP: PCB Inward rendered manufacturer, production-order and serial controls with no location field.
- Live XAMPP: Manufacturing rendered manufacturer and published-BOM controls with no location field.
- Live XAMPP: Component Master rendered Value1, Footprint and Assembly fields.
- Live XAMPP: Component Inventory rendered PCB/Component tabs and no storage-location text/filters.
- Live XAMPP: PCB Dispatch rendered without fatal/runtime errors and no location field; direct transfer route redirected to Component Inventory.
- Live XAMPP: QC Documents rendered with multiple-file PDF/Word/Excel/image input.
- No stock-changing POST or transaction was run against live business records. All new workflow checks must be exercised as the user enters real records.

## No-Demo / Real-Data-Only Correction - 2026-12-26

- Explicit correction received: no demonstration, dummy, fake, sample or test business records may remain or be created.
- No sample PCB models, BOMs, components, suppliers, production orders, inward/outward transactions, serials or QC documents were added to the live database.
- The earlier temporary `qc-link-test.jpg` verification document was removed by ID and private-file cleanup; 1 temporary QC document removed and no existing user document was touched.
- Existing historical/test reference text remains only in this status document and historical notes; it is not application seed/demo data.
- Inventory, Production, PCB Inward, PCB Outward and Material Issue empty states now direct users to record actual data manually.
- QC Documents UI and PHP upload handling now accept multiple PDF, DOC, DOCX, XLS, XLSX, JPG, JPEG and PNG files instead of PDF-only.
- No database reset, business record deletion, stock transaction or permanent fixture creation was performed as part of this correction.
- Temporary test/verification pages and created QC test assets have been removed where found; the PostgreSQL backup remains at `C:\xampp\pcb_management_pre_completion.dump`.

## Full-System Implementation Continuation - 2026-12-26

### Database
- Existing pre-change custom-format backup: `C:\xampp\pcb_management_pre_completion.dump` (`377773` bytes).
- Migration `013_documents_bom_import_line` is Applied and allows `bom_import_line` while preserving every existing `documents_entity_type_check` value.
- Migration `014_manufacturer_traceability.sql` applied live through `database/migrate.php` at `2026-12-26 15:55:46+05:30`.
- Migration 014 adds optional `manufacturer_name` fields to `production_orders`, `material_outward`, and `finished_pcb_batches`, with indexes. No stock or historical data was reset or deleted.

### Completed implementation slices
- Sidebar now exposes one `INVENTORY` menu entry. The inventory page provides PCB Inventory and Component Inventory switch buttons.
- PCB Inventory route no longer shows the complete BOM table or storage-location filters/columns.
- Component Inventory route no longer shows storage-location controls or location columns; it displays actual batch/available/issued/rejected stock and search by component, lot, supplier or inward reference.
- Direct Finished PCB Inventory route redirects to the consolidated PCB Inventory tab.
- Production order creation now resolves an omitted BOM to the latest published revision for the selected active PCB version. Posted matching BOM revisions are still validated against the PCB version.
- Production order requirements continue to use the saved BOM revision and show required-per-PCB, required-total, available, shortage and issued quantities.
- Production orders, material issues and manufactured PCB batches now persist an optional outsourced manufacturer name for traceability.
- Production Material Issue retains FIFO batch allocation, production-order linkage, available-stock guards and issue history.
- Added live report definitions for PCB serial traceability, component batch traceability and QC/document filename search using existing database relationships.
- Existing QC document support remains for multiple files, 10 MB validation, original filenames/types, View for supported browser types and Download.
- Existing CM4 HAT V1.4 workbook, BOM import/revision selection, DNP/RH, PCB inward, PCB outward, batch and serial workflows remain intact.

### Live validation
- Live XAMPP Apache editor diagnostics passed for Inventory, Production, Material Issue, Reports, layout and document handlers.
- Live browser: PCB Inventory route renders, Component Inventory route renders, full BOM table is absent from Inventory, and no storage-location text/filter is present on Inventory tabs.
- Live browser: Production Management renders with Manufacturer and Published BOM controls.
- Live browser: Report page renders PCB serial traceability with a serial search field and no fatal/runtime warning.
- Migration 013 live JPEG upload passed and stored document ID `6` as `bom_import_line` with MIME `image/jpeg`.
- No stock-changing POST acceptance test was fabricated. Component inward, FIFO issue, PCB inward, serial entry, dispatch and return require real existing authorized business records or explicit test fixtures; no such fixtures or historical records were deleted.

### Remaining genuine limitations
- Full end-to-end PostgreSQL browser transaction acceptance remains dependent on real masters/stock/BOM/production/serial data.
- Component traceability for material issues is strongest once issue allocations and device/batch usage records exist; live reports do not fabricate records or guessed links.

## Complete Inventory Consolidation and QC Constraint Fix - 2026-12-26

### Backup and migrations
- Pre-change PostgreSQL custom-format backup created successfully through XAMPP Apache at `C:\xampp\pcb_management_pre_completion.dump` (`377773` bytes).
- Migration `013_documents_bom_import_line.sql` applied live through `database/migrate.php` at `2026-12-26 14:59:31+05:30`.
- The migration only drops and recreates `documents_entity_type_check` with every existing allowed entity type plus `bom_import_line`; existing documents were not deleted or weakened.
- Migration checksum live result: `b150fbf59167fb87` prefix; migration status Applied.

### Inventory consolidation
- Sidebar now has one `INVENTORY` entry instead of separate Inventory and Finished PCB Inventory menu entries.
- `inventory/index.php` routes `tab=pcb` to the existing finished-PCB/BOM implementation and `tab=components` to Component Stock data.
- Direct `/inventory/finished_pcbs.php` access now redirects to `/inventory/index.php?tab=pcb`.
- Existing finished-PCB stock, batch, serial, movement, PCB inward/outward, component batch, supplier, FIFO and location-backed workflows remain in their existing modules. No stock records or stock balances were changed.
- Live browser smoke: Component Stock route rendered; direct finished-PCB URL redirected to the PCB inventory route; PCB inventory/BOM section rendered with the exact 10-column headers.

### QC document fix and test
- Live PostgreSQL constraint confirmed it contains all prior entity types plus `bom_import_line` and rejects no existing allowed value.
- JPEG upload through the live Finished PCB Inventory BOM form passed. The browser reported `QC document(s) uploaded` success and no database check violation occurred.
- Live database record verified: document ID `6`, original name `qc-link-test.jpg`, MIME `image/jpeg`, size `764`, `entity_type=bom_import_line`, linked to `bom_import_lines.id=104` on sheet `CM4_HAT-V1.4`, source row `2`.
- Existing private documents and documents table records were preserved. The temporary JPEG and verification/backup runners were removed; the database backup was retained at `C:\xampp\pcb_management_pre_completion.dump`.

### Validation
- Editor diagnostics passed for `includes/layout.php`, `inventory/index.php`, `inventory/finished_pcbs.php`, `includes/documents.php`, and `documents/download.php` with no PHP errors.
- Live XAMPP Apache rendering passed for the consolidated PCB and Component Stock routes and the migration page.
- No actual inward, outward, FIFO issue, dispatch, serial, stock adjustment or transfer transaction was modified or posted. These existing workflows still require dedicated browser acceptance testing against real business data if the user expects every POST path verified.

## Finished PCB Inventory BOM/QC Completion - 2026-12-26

- Updated only `inventory/finished_pcbs.php`, `includes/documents.php`, and `documents/download.php` for this finish pass; no BOM import/revision, component inventory, PCB inward/outward, or finished-stock tracking code was changed.
- The live Finished PCB Inventory route renders successfully and the imported BOM table displays the exact 10 requested headers and canonical workbook-derived Main/DNP rows. A runtime snapshot confirmed correct BT1 mapping (`BT1`, `1`, Adam Tech, `BH-122A-5`, `BH-122A-5`, footprint and Assembly) rather than shifted stored fields.
- Existing `bom_import_lines` records were preserved; no delete or workbook re-import was performed. The page uses the original workbook for canonical display and associates QC records to existing stored BOM-line IDs by sheet/order.
- Finished-PCB inventory page now accepts multiple QC files and lists existing attached documents with original filename/type plus View for browser-supported PDF/images and Download.
- Document validation was expanded to PDF, DOC/DOCX, XLS/XLSX, JPG/JPEG, and PNG, retaining the existing 10 MB limit. OOXML files receive ZIP/package entry checks; legacy Office MIME checks remain constrained to accepted legacy types.
- Editor diagnostics: no PHP errors in `inventory/finished_pcbs.php`, `includes/documents.php`, or `documents/download.php`. Live Apache render passed for Finished PCB Inventory; terminal execution was unavailable because VS Code ConPTY/WinPTY could not launch.
- Live authenticated QC upload POST/download/view and exact sheet-to-stored-line association were not browser-tested in this pass and remain pending. The existing documents table/private files were not deleted or reset.

## BOM/Inventory Correction Progress - 2026-12-26

### Current work
- 2026-12-26: migration `012_bom_sheet_history` applied successfully at 13:29:44+05:30; added DNP flag and RH history storage.
- 2026-12-26: Apache verified `ZipArchive=available` after restart.
- 2026-12-26: actual workbook `30.06.26_bom_CM4_HAT-V1.4.xlsx` opened successfully; sheets: `CM4_HAT-V1.4`, `DNP`, `RH`. Header row confirmed exact nine fields on main/DNP; RH revision-history structure confirmed.
- Located actual workbook `30.06.26_bom_CM4_HAT-V1.4.xlsx` in project root.
- Inspected XAMPP PHP: `php_zip.dll` exists in `C:\xampp\php\ext`, but ZIP support was disabled (`;extension=zip`). Enabled `extension=php_zip.dll` in `C:\xampp\php\php.ini`.
- Apache must be restarted in XAMPP for ZIP to load; terminal restart failed because VS Code ConPTY/WinPTY is unavailable.
- No database reset/delete performed. No published BOM overwritten.
- Existing `_schema_inspect`/test temporary endpoints should be absent; `_bom_workbook_inspect.php` is temporary and should be removed after ZIP restart check.

### 2026-12-26 PCB Inventory verification - STOP
- Finished PCB Inventory route rendered and the exact 10-column table headers are present.
- Live imported data blocker: 103 `bom_import_lines` rows exist, but sampled rows are shifted; e.g. `line_number` contains `Value1`, `BH-122A-5`, `0.1uF`, while other imported fields are null. The page currently cannot display correct BOM row data reliably from these records.
- No BOM import/revision code changed in this pass, per instruction.
- Finished PCB stock, batch and serial-tracking sections/code were left intact; they were not removed or replaced.
- QC Upload/View/Download not re-tested in this pass.
- Exact next resume step: inventory-only remediation must use a reliable source of the successfully imported data or correct stored row mapping; BOM import/revision selection should remain untouched.

### 2026-12-26 essential continuation
- Apache verified `ZipArchive=available` after restart.
- Actual workbook opened successfully: Main `CM4_HAT-V1.4`, `DNP`, `RH` identified; exact Main/DNP header row and RH structure inspected.
- Migration `012_bom_sheet_history` applied successfully.
- Finished PCB Inventory now includes an exact 10-column imported-BOM table and retains stock/stock detail sections; editor diagnostics passed.
- Import could not be claimed complete: live import page showed no draft revision and no selectable draft; live published/source revision availability must be confirmed.

### Remaining resume point
- Confirm/establish a published source revision for an existing live PCB version, create draft, complete preview/confirm parser including RH/DNP save, and run actual workbook upload.
- Restart Apache, verify `ZipArchive` is available, inspect workbook sheet names/header rows, then complete real workbook preview/confirm.
- Draft-from-published creation was added to `bom/import.php`; editor diagnostics passed. It must be runtime-tested after Apache restart.
- Inventory exact imported-BOM 10-column/stock-summary section is not yet implemented; resume there before real workbook import claims.
- Actual workbook test not yet claimed passed.

## Phase 1 BOM Import and QC Documents Progress - 2026-12-26

### Inspected
- Live PostgreSQL `pcb_management` was inspected through authenticated XAMPP Apache/PHP pages.
- Live migration page lists migrations `001` through `010` applied and `011_bom_import_and_qc_documents` pending before this work.
- Live `bom_items`/`bom_revisions`/`finished_pcb_batches`/`pcb_serial_numbers`/`documents` columns and constraints were inspected. `bom_items` has the existing component, quantity, unit and remarks fields; no uploaded-BOM `Value1`, `Footprint`, `Assembly`, manufacturer or sheet line structure was present.
- Live counts observed: 1 BOM revision, 1 BOM item, 0 documents, 0 finished PCB batches, 0 PCB serials, 1 QC inspection.
- No uploaded BOM CSV/XLS/XLSX or accessible private uploaded BOM document was found in the workspace/private storage. The actual workbook could not be used for content validation.

### Changed
- Created and applied additive migration `database/migrations/011_bom_import_and_qc_documents.sql` successfully through the live migration page at 2026-12-26 12:49:51+05:30.
- Added `bom_import_lines` to preserve imported sheet, row and uploaded BOM fields (`line_number/reference`, `Qty`, `Description`, `Manufacturer`, `Manufacturer Part Number`, `Value1`, `Footprint`, `Assembly`, raw row).
- Added `qc_reports` for model/version/batch/serial/production-order links and direct PDF report association.
- Added `bom/import.php` for CSV/XLSX import and sheet-preserving XLSX parsing, including `DNP`/`RH` sheet names when present.
- Updated `bom/index.php` with an Import BOM link and an imported BOM structure table.
- Added `quality_control/documents.php` for PDF upload/search with model, version, batch, serial and production-order search/link fields.
- Updated `documents/download.php` for authenticated inline PDF view plus download.
- Added `QC Documents` to the existing sidebar and a QC action link from Finished PCB Inventory.

### Files modified/created
- `database/migrations/011_bom_import_and_qc_documents.sql`
- `bom/import.php`
- `bom/index.php`
- `quality_control/documents.php`
- `documents/download.php`
- `includes/layout.php`
- `inventory/finished_pcbs.php`

### Tests completed
- Migration `011_bom_import_and_qc_documents` applied successfully through XAMPP Apache and recorded Applied on the live migration page.
- Apache runtime: `bom/import.php` rendered successfully and offered the live draft revision.
- Apache runtime: `quality_control/documents.php` rendered successfully with model/version/batch/production/serial controls.
- Editor PHP diagnostics: no errors reported for changed PHP files.
- Final #/Reference mapping correction made for normalized `#` CSV/XLSX headers; editor diagnostics passed.
- Browser PDF test: a temporary valid-enough PDF was uploaded; the QC page returned success and displayed View/Download for `TEST QC Upload`. Temporary QC report/document/private file was removed and cleanup completed.

### Remaining / resume point
- Actual uploaded BOM workbook was not present, so real header/sheet and `DNP`/`RH` content could not be validated. Place/provide the actual workbook and rerun import against a disposable draft revision.
- Validate the XLSX shared-string/workbook relationship parser against the real workbook, especially merged/header rows and `DNP`/`RH` sheet names.
- Confirm whether imported lines should also populate canonical `bom_items` or remain a separate preserved uploaded structure, and then perform that mapping deliberately.
- Test QC View inline in a normal browser/PDF viewer and Download; upload wiring passed, but temporary test cleanup removed the report before browser PDF-viewer validation.
- No QC inspection stages/test/approval workflow was added. Existing legacy QC pages remain unchanged.

## Final Production Readiness Verification (2026-12-25)

- Concurrency passed: two independent 8-unit component-lock requests against TEST_FINAL_INWARD with 10 units yielded one success (remaining 2) and one insufficient-stock rejection; no negative stock.
- Concurrency passed: two independent 4-unit finished-PCB-lock requests against 6 units yielded one success (remaining 2) and one insufficient-stock rejection; no negative stock.
- Duplicate serial passed: simultaneous-equivalent TEST_FINAL_DUP_SERIAL inserts yielded one success and a second SQLSTATE 23505 unique violation.
- CSV: server-side component-stock export shape verified from the live PostgreSQL query: 7 headers (`component_code,name,unit,available_quantity,reserved_quantity,issued_quantity,rejected_quantity`) and TEST_FINAL_COMPONENT row 2.0000 available / 8.0000 issued, matching the lock test. Manual browser export was already reported working by the user; automation capture was not used as pass evidence.
- Backup passed: full custom-format PostgreSQL backup was created through PHP using `C:\Program Files\PostgreSQL\19\bin\pg_dump.exe`; backup file existed and pg_dump exited 0.
- Restore passed: dump restored successfully into temporary `pcb_management_restore_test_20261225`, verification found 2 users, and the temporary database was dropped successfully after closing the verification PDO connection. Original database was not restored or overwritten.
- Security integrity review: prepared statements are used broadly, CSRF rejects invalid tokens (HTTP 400), login sessions are strict and regenerate, private documents are outside public htdocs, and stock controllers use transactions/row locks/guarded updates. Remaining recommendation: a formal SQL injection/permission matrix and account lifecycle review should be performed in staging/production.
- Cleanup passed: protected final runner reported TEST cleanup complete and removed itself; read-only final verification reported `test_records: 0`. Master baselines matched captured pre-test counts: components 1, suppliers 1, customers 0, PCB models 2, PCB versions 10.

## Final System-Wide Unit, Active BOM and PCB Traceability Implementation - 2026-12-28

### Database and migration
- Migration `020_final_active_traceability.sql` applied successfully through XAMPP Apache and recorded in `schema_migrations`.
- Legacy Unit/`unit_id` columns remain in the database but are nullable for historical compatibility; existing records were not deleted or rewritten.
- Legacy finished-PCB source/unit trigger was removed from the live database so Unit no longer controls transaction integrity.
- PostgreSQL defaults for new PCB models and PCB versions remain Active.
- Existing statuses, BOM records, PCB stock, serials, dispatch history and document records were preserved.

### Implemented
- BOM Excel import now creates an Active BOM revision and imports immediately; no Draft/Publish/Supersede selection is required by the import page.
- Production and PCB inward logic now resolves Active BOM revisions without requiring a separate publish step.
- PCB inward server validation requires a whole received quantity and exactly one serial per PCB, checks duplicates within the transaction and against existing `pcb_serial_numbers`, and inserts stock/serial records in one transaction.
- PCB inward UI dynamically expands serial rows from received quantity and retains batch, version, inward date, manufacturer, supplier and optional production-order fields.
- PCB dispatch retains direct serial and batch-stock deduction, active customer/model/version selectors, available batch quantity, production order, manufacturer, dispatch reference, invoice, challan and remarks without a Unit control.
- PCB models and versions use Active defaults on creation; edit controls remain supported.
- PCB Inventory preserves the top Finished PCB Batches table and the bottom exact nine-column Available Stock table: Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint, Assembly, QC.
- Fixed value `48` was not treated as Unit or quantity data. The only remaining `48` source occurrences are legitimate 48-character private-document storage-key validation.

### Backup limitation
- A complete pre-change PostgreSQL backup could not be created. The attempted `pg_dump` returned `password authentication failed for user postgres` with the configured credential. The zero-byte artifact was removed; no valid backup file exists from this implementation pass.
- Earlier PostgreSQL backups documented in this status file remain historical backups and were not replaced or claimed for this pass.

### Validation
- Editor/PHP diagnostics passed for `bom/import.php`, `bom/index.php`, `pcb_inward/index.php`, `dispatch/index.php`, `manufacturing/index.php`, and `pcb_versions/index.php`.
- Migration 020 applied successfully and was verified through live PHP/PostgreSQL execution.
- No demo or fake business records were created and no existing stock/serial/BOM/status records were modified by test data.

### Not tested / limitations
- No live authenticated Inward POST, BOM Excel POST, Dispatch POST, or stock mutation was run because no genuine transaction data was available for a real business workflow and no test records may remain.
- Full browser-click coverage across every historical module was not completed in this pass.
- Existing records remain unchanged except for migration-level nullable/default and trigger changes explicitly described above.
- Temporary backup/dump and CSV check files were removed after test evidence was recorded.

### PostgreSQL backup/restore procedure
1. Start PostgreSQL/XAMPP.
2. In pgAdmin or Command Prompt, set `PGPASSWORD` appropriately and run: `"C:\Program Files\PostgreSQL\19\bin\pg_dump.exe" -h localhost -p 5432 -U postgres -d pcb_management -Fc -f C:\pcb_management_backup.dump`
3. Create isolated restore target: `"C:\Program Files\PostgreSQL\19\bin\createdb.exe" -h localhost -p 5432 -U postgres pcb_management_restore_test`
4. Restore only to the separate target: `"C:\Program Files\PostgreSQL\19\bin\pg_restore.exe" -h localhost -p 5432 -U postgres -d pcb_management_restore_test C:\pcb_management_backup.dump`
5. Verify: pgAdmin/psql `SELECT count(*) FROM users;` and application-critical tables.
6. Drop test target only: `"C:\Program Files\PostgreSQL\19\bin\dropdb.exe" -h localhost -p 5432 -U postgres pcb_management_restore_test`. Never restore over `pcb_management` without a tested maintenance window and explicit backup.

### Application start
1. Start Apache and PostgreSQL in XAMPP Control Panel.
2. Open `http://localhost/pcb_management/login.php` (or `http://localhost/pcb_management/`).
3. Sign in with an authorized existing account.
4. Open Dashboard and verify navigation; use database migrations route only for pending migrations by an Admin.

## Genuine Ledger/Material Outward Resolution (2026-12-25)

- Diagnosed genuine batches 1 (lot 50) and 44 (lot 500): batch available 2 and 450, with no location rows or batch storage-location IDs. History confirms their inward and issue movements have no location IDs; stock is legitimately unlocated rather than duplicated or missing.
- Removed the location-vs-batch blocking error for unlocated batches. FIFO now debits batch stock and, only when location rows exist, debits matching location stock; unlocated batches receive an issue movement without inventing a location.
- Existing database 1-unit issue OUT-20261225-0172AA succeeded: oldest batch 50 available 2→1 and issued 48→49; batch 44 remained 450; shared component available 452→451; no location rows created.
- Material Outward UI now uses Issue Material and direct issue wording; no Submit request wording remained in the live page.
- Temporary diagnostics removed.

## Available Stock Calculation and 450 Test (2026-12-25)

- Added shared available-stock calculations: located batches use summed location balances when location rows exist; unlocated batches use batch available quantity. Batch/location mismatches are not auto-bypassed.
- Component Inventory, Dashboard, Finished PCB Inventory, Material Outward and Material Inward detail now expose available stock consistently with the shared calculation.
- Material Outward component selector shows available quantity beside each component and updates after selection.
- PostgreSQL TEST450 reconciled-ledger test: inward 450; batch and location both 450; first 50 issue batch/location 400 and shared available 400; second 50 issue batch/location 350 and shared available 350; issued 100.
- TEST450 cleanup passed and runner removed; no TEST450 records remain.

## Quick Material Outward / Link Fix (2026-12-25)

- Material Outward direct issue fixed: Admin and Employee browser submissions succeeded, exact success text shown, and FIFO allocations recorded. Employee TEST_OUT issue 12.0000 used 10.0000 from TEST_OUT_IN1 and 2.0000 from TEST_OUT_IN2; Admin issue 2.0000 also succeeded.
- Fixed PostgreSQL 42P08 FIFO query ambiguity by splitting general and PCB-version-specific batch queries.
- Removed displayed submitted/pending/approval labels from the outward list/detail; direct issued records display Issued, and legacy submitted rows display Recorded.
- Fixed BOM PCB-model back link and missing Record Documents layout include.
- Admin sidebar sweep: 27 routes checked; 26 rendered successfully and Record Documents was fixed and rechecked successfully. Settings remains intentional coming-soon; not a broken route.
- Genuine-stock warning: existing available batches 1 and 44 have batch available quantities 2 and 450 but location ledger available 0, so direct issue of genuine stock correctly refused pending reconciliation. No genuine stock was changed.
- TEST_OUT cleanup completed and temporary role/issue/runners removed.

## Approval System Removal (2026-12-25)

- Component inward, PCB inward, material outward/FIFO issue, production orders, PCB dispatch/returns, stock adjustments and transfers converted to direct terminal transactions for authenticated Admin and Employee users.
- Direct submit actions update usable stock immediately in the same transaction and preserve history/activity records.
- Legacy approval POST branches are disabled or unreachable; approval counters/dashboard work queue removed.
- Supplier, component-source and QC configuration role gates were removed where they blocked direct entry/configuration; QC Pass/Fail and operational statuses remain.
- Live route smoke checks for dashboard, components, material inward/outward and PCB inward rendered no fatal PHP errors.
- Remaining limitation: legacy approval branch code may still exist in source/controllers for historical compatibility even though direct submit paths are terminal and legacy POST actions are disabled. Employee direct-POST stock tests and exhaustive approval-string/UI cleanup are not yet complete; do not mark approval removal complete until those passes finish.

## Critical Browser Acceptance Verification (2026-12-25)

- Passed browser production: Employee created PO-20261225-F09247; separate Admin approved; production entered in progress; partial output 2 and final output 2 completed 4 total.
- Passed browser FIFO issue: Employee submitted 8 units for the 4-device BOM requirement; separate Admin approval allocated 8 units to earliest TEST_CRITICAL_IN1 (2026-01-01), not later batch TEST_CRITICAL_IN2.
- Passed browser traceability: all TEST_CRITICAL_SERIAL1 through TEST_CRITICAL_SERIAL4 showed actual 2.0000-unit usage links to TEST_CRITICAL_COMPONENT / TEST_CRITICAL_IN1; verified on the production detail traceability table after consumption submission.
- Passed browser PCB inward: Employee submitted 6 units; separate Admin partially accepted 4/rejected 2 for TEST_CRITICAL_SUPPLIED_BATCH.
- Passed browser dispatch/return: Employee submitted 1-unit dispatch of TEST_CRITICAL_OUTPUT_PARTIAL; Admin approved and dispatched it; Employee submitted 1-unit return; separate Admin approved and displayed “PCB dispatch return approved and stock restored.”
- Passed browser QC: Admin-added TEST_CRITICAL_STAGE and test; Employee created/pass-saved and another fail-saved inspections; Employee-created pass inspection was released by separate Admin. Own-created Admin release control was also denied where applicable.
- Passed browser CSRF: changing a pending material-inward decision form CSRF token to invalid and submitting returned HTTP 400 and “The form expired or could not be verified.”
- CSV export: report page rendered and CSV export request/download initiation was attempted repeatedly, but the browser harness reported ERR_ABORTED/download not captured; actual saved filename/content was not verified, so this test is NOT PASSED.
- Concurrent material issue/dispatch/duplicate serial: no independently evidenced final browser concurrency pass was completed in this run; prior separate acceptance pass only had a stock-lock scenario and is not restated as critical acceptance evidence here.
- Bugs fixed: document library layout include remains fixed; no critical application bug was confirmed for the completed browser workflows.
- Cleanup: dependency-ordered cleanup committed; final critical runner reported test_records_remaining=0 and runner_removed=true. Workspace/file search found no TEST_CRITICAL runners or fixtures. No genuine/non-TEST namespace was targeted.
- Remaining: actual CSV file save/content verification, independent concurrent material issue/dispatch and duplicate serial tests, and re-running genuine-data baseline comparison. Project is not ready for production until CSV and concurrent acceptance gaps are evidenced.

## Browser Acceptance Verification (2026-12-25)

- Passed: real browser Employee submission of TEST_ACCEPT component inward, followed by separate Admin approval. Admin approval of its own inward was denied with the existing no-self-approval control.
- Passed: concurrent TEST_ stock test with a locked batch: 20.0000 available, two independent 15.0000 requests; exactly one succeeded (remaining 5.0000) and the second was rejected as insufficient stock.
- Passed: report page rendered live component stock including TEST_ACCEPT_COMPONENT (20.0000), and CSV export navigation initiated a download (browser download handling reported ERR_ABORTED in the automation harness after download start).
- Passed: document-library runtime bug fixed by including `includes/layout.php`; page rendered successfully.
- Passed: document entry creation and two browser revision uploads for TEST_ACCEPT Document; revisions 1 and 2 were listed; cleanup removed TEST_ entries and private files.
- Passed: TEST_ACCEPT cleanup runner reported zero remaining TEST records and removed itself and temporary fixtures.
- Failed/not completed: live invalid-CSRF POST denial could not be conclusively exercised after the available pending detail forms disappeared/no-self-approval form state; CSRF middleware is present and should be tested again with a fresh Employee-submitted pending record.
- Not completed: full browser production, partial/final completion, FIFO issue/consumption, dispatch/return, and QC approval/rejection POST chains. Database-only TEST_ workflows were previously exercised but this acceptance pass did not claim authenticated browser completion for those chains.
- Bug fixed: `documents/library.php` fatal error caused by missing `includes/layout.php` include.
- Production risk: report CSV browser download automation was inconclusive in the harness despite download initiation; verify saved filename/content in a normal browser. Final project completion remains unclaimed until live CSRF and remaining critical workflow POST chains pass.

## Authorized TEST_ Database Verification (2026-12-25)

- Temporary data: created and removed all TEST_ supplier, component, customer, unit, location, model/version, BOM, inward, inventory, production, serial/traceability, finished-PCB, dispatch/return, and QC records. Temporary protected PHP runners were removed after cleanup.
- Component inward/approval: two TEST_INWARD records, both approved, with 100.0000 units each and separate batches dated 2026-01-01 and 2026-01-02.
- FIFO: TEST_OUTWARD_1 issued 40.0000 units from the earliest batch. Expected/actual batch balances: earliest batch available 60.0000/issued 40.0000; later batch available 100.0000/issued 0.0000.
- Production: TEST_PO_1 was represented as completed with quantity planned/completed 4.0000. Partial/final completion was represented by database workflow state; authenticated browser POST execution was not performed by this pass.
- Serial traceability: TEST_DEVICE_1 through TEST_DEVICE_4 were manually distinct and each linked to TEST_INWARD_1/component batch 38 for 10.0000 units; no production was fabricated outside TEST_ records.
- Finished stock: TEST_FINISHED_1 quantity accepted 4.0000, 2.0000 dispatched, 1.0000 approved return restored: final available 3.0000 and issued 1.0000. TEST_SUPPLIED_FINISHED remained 2.0000 available/0 issued.
- QC: TEST_QC_PASS released; TEST_QC_FAIL remained fail/rejected. Direct database workflow records were used; authenticated QC POST was not executed in this pass.
- Permissions: employee session could open manufacturing; employee access to database migrations returned 403. Admin session was restored.
- Constraints: negative inventory update was rejected and duplicate TEST_DEVICE_1 serial insert was rejected.
- Dashboard/reports: routes rendered authenticated in XAMPP with TEST_ records present. Reports were not exported or filtered at scale in this pass.
- Cleanup: dependency-ordered cleanup transaction completed and a final check reported `test_records_remaining: 0`, runner removed, and no TEST_ records remaining. No genuine/non-TEST records were targeted.
- Runner/setup bugs: temporary runner corrected for ambiguous ON CONFLICT quantity columns and invalid/inappropriate conflict targets; cleanup corrected for actual allocation-history, supplier-history, and BOM-subquery keys. No application source bug was confirmed by these temporary-runner failures.
- Not performed: authenticated Admin/Employee POST workflows for all transitions, CSRF negative tests, concurrent-race tests, real document upload/download, report CSV/export/filter-at-scale tests, and genuine-data impact comparison beyond TEST-only namespace. The project should not be declared complete until those acceptance tests pass.

## Continuation Verification (2026-12-25)

- Live XAMPP browser verification: authenticated dashboard, manufacturing, PCB inward, PCB dispatch, quality control, reports, and database migrations routes rendered successfully for the existing `admin` session.
- Dashboard: corrected stale cards for active production and open quality inspections; live reload shows accurate “Approved or in-progress orders” and “Pending or unresolved inspections” captions.
- Production route: `/manufacturing/index.php` renders the multi-line production form and correctly reports when published BOM/unit configuration is missing.
- PCB inward route: `/pcb_inward/index.php` renders and reports that approved supplier, PCB version, unit, and location configuration is required.
- PCB dispatch route: `/dispatch/index.php` renders and reports that customer and finished-PCB stock are required.
- Quality control route: `/quality_control/index.php` renders and reports that administrator-configured stages/tests are required; no inspections or templates were fabricated.
- Database migrations: `/database/migrate.php` renders and lists migrations `001` through `010` as applied in the live PostgreSQL instance.
- Editor diagnostics: no workspace PHP errors were reported after the dashboard change.
- Route note: production material issue is implemented at `/manufacturing/material_issue.php`; the requested older `material_issue.php`/`material_issue/` paths are not the live route.
- Not completed as verified: authenticated Employee/Admin POST acceptance tests, negative permission tests, CSRF failure tests, real inward-outward-production-QC-dispatch-return workflows, concurrent stock/serial races, and document upload/download with real business records. These require real authorized accounts and business configuration/data; no test fixtures were fabricated.
- Critical limitation: production, inward, dispatch, and QC acceptance workflows cannot be executed end to end in the current live dataset without the required real masters, BOMs, stock, and configured QC templates.

## Resume Update (2026-12-25)

- Production order edit/cancel: single-line submitted-order editing and reasoned cancellation are present. Creator/Admin server-side permission checks are implemented, including no-self-approval for decisions.
- Production multi-line: array-based multi-line creation, line detail rendering, submitted-line editing, all-line start, line-targeted output, and all-line completion-status calculation were added to the existing `production_orders` / `production_order_items` design. The XAMPP production page renders and new controller code has clean editor diagnostics. Required active-version/published-BOM/unit configuration and real production records were not present, so create/edit/start/output POST workflows could not be exercised without inventing business data.
- Dashboard: pending approvals now include submitted PCB dispatch returns, and the work queue has a PCB dispatch returns entry. XAMPP dashboard rendering and editor diagnostics were clean after the change.
- Production material issue and FIFO: existing production-linked issue submission and the Material Outward approval/FIFO allocator were inspected. The routes render in XAMPP, and the allocator uses locked eligible batches, stock/location guards, transactions, Admin reasoned override, and batch allocation records. No approved production/BOM/inventory records were present for a real POST/stock test, so this is implemented/present but not accepted as fully workflow-tested.
- Migration UI/runtime: fixed `database/migrate.php` to load `includes/layout.php`; the route now renders successfully through XAMPP instead of fatal-erroring on `render_layout_start()`.
- PCB dispatch returns: added and applied migration `010_pcb_dispatch_returns` through the XAMPP migration route; it was recorded successfully and the dispatch page renders with the migration present. Submission/approval/rejection and stock/serial restoration require real dispatched records and could not be tested without inventing business data.
- QC: Admin stage/test edit and activation/deactivation actions were added to the existing template controller, with matching management controls. Browser rendering needs a final runtime check and POST execution remains to be verified against configured records.
- Environment: VS Code integrated terminal was not used. Browser and editor diagnostics were used; database verification should be performed in pgAdmin 4.
- Remaining known limitations: multi-line production orders, production completion/editing breadth, and several QC/PCB inward/dispatch limitations listed below.

## Assignment 2 Resume Checkpoint (2026-12-24)

**State: paused at the user's request.** Continue from the implementations and pending items below; do not rebuild Assignment 1 or migrations 001-005.

### Current implementation

- Customer management: add, edit, activate/deactivate, search, customer audit history, and customer dispatch history.
- Stock control: component and finished-PCB location balances; submitted/admin-approved transfers and adjustments; movement/audit history; component inward, FIFO material issue, returns, and rejected issue quantity update the component ledger.
- Production: submitted orders against an active PCB version and published matching BOM; approval/rejection; BOM requirements and stock view; production-linked FIFO issue; actual consumed/returned/rejected accounting; output batches; manually entered unique device serials; device-to-component-batch usage and manufacturing history.
- Finished PCB: separate supplier PCB inward, approval and accepted/rejected classification; supplier and manufactured batch inventory; location balances; direct customer dispatch with approval, optional serial enforcement, challan/transport, dispatch history, and finished-stock-only deductions.
- Quality and rejects: admin-configured QC stages/tests/criteria/units; pass/fail/hold/rework results; required-test release; configured incoming/in-process/finished stock gates; final device inspection status; separate rejected-PCB register; component and PCB rejection disposition quantities, return dates, references, and history.
- Documents: individual Work Instruction/SOP entries with independent revisions, plus a record-document manager for supported operational entities. Existing private storage, type/size checks, immutable revisions, and authenticated download route are reused.
- Reports/dashboard: 22 live report definitions with date filters, pagination, CSV export, forward/reverse traceability, and Admin-only activity view; dashboard metrics, pending approval counts, and role-scoped activity are live PostgreSQL queries.
- Shared navigation now points to the implemented modules. PHP and PostgreSQL session timezone is Asia/Kolkata. No UL compliance module was created; its navigation stub was removed.

### Migrations and schema

- Applied and tracked migrations `001_assignment1_modules` through `009_document_library_entries`; the live comparison found all nine SHA-256 checksums match their files.
- Migrations added in this Assignment 2 continuation: `006_operational_workflows.sql` (history, location ledger, QC templates/results, disposition fields and location splits), `007_production_traceability_ledger.sql` (issue-batch counters and serial history), `008_qc_stock_release.sql` (finished-stock QC release flag), and `009_document_library_entries.sql` (independent revision identities for library entries).
- Live PostgreSQL reports 61 public application tables, 9 migration records, and zero UL-named tables. No tables were dropped; existing business records were not modified or deleted. Test fixtures used explicit transactions and rollback.

### Verification checkpoint

- Passed: migration DDL dry runs for 006-009 and transactional apply/checksum recording; 8/8 stock-register smoke assertions; 8/8 production/QC/traceability/dispatch integration assertions; 22/22 report queries; dashboard query set; Admin read-only smoke 40/40 and Employee read-only smoke 39/39.
- Passed: all 17 operational GET queries rendered under temporary Admin and Employee session contexts; root and dashboard routes redirect unauthenticated requests to the existing sign-in page; final PHP diagnostics reported no errors before checkpoint cleanup.
- Corrected during verification: initial cross-register probes led to migration 005; one traceability report initially joined issue counters from the wrong table and was corrected before the 22-query pass. The final rollback suites have zero failures.
- Not performed: real credential login, authenticated POST workflows in a browser, negative Admin/Employee permission attempts, real file upload/download, browser responsive review, concurrent-user race tests, or factory-data acceptance testing. Role smoke contexts were temporary and did not verify real accounts.

### Pending work before calling Assignment 2 complete

- Run authenticated Admin and Employee POST workflows using authorized test accounts; test no-self-approval for each module, server-side role enforcement, CSRF failures, and status transitions.
- Browser-test the full inward → QC → stock → FIFO issue → production → manual serial → batch trace → QC release → dispatch flows, including concurrent stock changes and insufficient-stock rollback.
- Verify multipart document upload/download and revision retention for the new record types and document library.
- Exercise all CSV exports, date boundaries, pagination, filters, and reverse traceability on larger datasets; smoke-tested report SELECTs are not full export tests.
- Production order editing/cancellation and multi-line orders are not implemented. PCB inward and dispatch currently accept one batch/item per register. QC stage/test editing or deactivation UI and device-to-PCB-serial mapping for manufactured output remain incomplete.
- Review component-return approval and rejection handling with actual permission tests. No complete test of final-inspection hold/rework paths or serialized PCB dispatch has been performed.
- Preserve existing business data; do not seed fabricated supplier/customer/factory records; do not add UL compliance functionality.

### Safe resume point

- Begin with the remaining workflow/permission tests and known limitations above. Do not start another feature slice until the user resumes development.
- Temporary localhost test/migration scripts were removed at this checkpoint. The only added migration files are the permanent, versioned 006-009 SQL files.

## Historical Database-Only Checkpoint (Migrations 001-005)

### Existing tables reused

- Masters: `components`, `suppliers`, `pcb_models`, `pcb_versions`, `storage_locations`.
- BOM: `bom_items`, `bom_revisions`.
- Component inward and approvals: `material_inward`, `inward_history`.
- Component stock and movement history: `inventory_batches`, `stock_movements`.
- Manufacturing material issue and approvals: `material_outward`, `outward_allocations`, `outward_history`.
- Rejected components and history: `rejected_materials`, `rejected_material_history`.
- Base: `users`, `activity_logs`, `schema_migrations`.

### Completed section: master, BOM, and inward structure

- Migration `database/migrations/003_assignment2_register_structure.sql` applied and tracked.
- Added `customers`, `units_of_measure`, `bom_masters`, `bom_revision_history`, `pcb_inward_register`, and `inward_item_details`.
- Added UOM foreign-key columns to existing component/BOM/inward/inventory/outward tables; existing UOM values are backfilled where present.
- Reused `bom_revisions`, `material_inward`, and `inward_history`; added a BOM-master assignment trigger and legacy inward-detail synchronization trigger to preserve existing Assignment 1 inserts.
- Verification: all six new tables present; 10 PCB versions have 10 BOM masters; no BOM revisions are unmapped; the existing single component inward record has one matching legacy detail; no invalid inward-history rows.

### Completed section: inventory, outward, dispatch, and manufacturing traceability

- Migration `database/migrations/004_assignment2_inventory_traceability.sql` applied and tracked.
- Added `production_orders`, `production_order_items`, `finished_pcb_batches`, `pcb_serial_numbers`, `finished_pcb_stock_movements`, `stock_adjustment_register`, `stock_transfer_register`, `material_issue_items`, `pcb_dispatch_register`, `pcb_dispatch_items`, `dispatch_serial_number_details`, `pcb_dispatch_history`, `rejected_pcb_register`, `device_serial_number_register`, and `device_component_batch_usage`.
- Reused `material_outward`/`outward_allocations`/`outward_history` for manufacturing issue and `rejected_materials`/`rejected_material_history` for component rejection; extended history to support PCB rejection without dropping old rows.
- Added composite foreign keys to ensure serials and dispatch items reference the same finished batch, and component batch-usage rows reference a matching component/batch pair.
- Added legacy outward-item synchronization and allocation-link triggers to preserve existing Assignment 1 writes.

### Completed section: cross-register integrity

- Migration `database/migrations/005_cross_register_integrity.sql` applied and tracked without rewriting migrations 001-004.
- Added constraints matching component inventory batches to their inward's component and supplier, production item BOM revisions to the same PCB version, and component stock movements to the matching batch/component pair.
- Added an allocation trigger requiring each component outward allocation to use a batch for the requested component.
- Pre-migration checks found zero existing violations for these four relationships.

## Verification

- Migrations `001` through `005` are recorded in `schema_migrations`; all five stored SHA-256 checksums match their SQL files.
- PostgreSQL verification found all 21 expected new tables, no missing relations, and 47 total application tables.
- Tests passed: final database-only functional/integrity suite reported 24 passed, 0 failed. Test fixtures were created inside one transaction and rolled back; no permanent operational test rows were added.
- Tests failed before correction: four cross-register mismatch probes were accepted (inward/inventory, BOM/production version, outward allocation/component, and stock movement/component). All four were rejected after migration 005; rerun passed.
- Corrections made: additive migration 005 added matching foreign keys and an outward-allocation validation trigger. Migrations 001-004 were not changed, and pre-existing data had zero violations.
- Exercised supplier/component/model/version/BOM/inward/inventory/outward/production/customer/dispatch links, separate component and PCB inward/rejection paths, FIFO allocation order, stock-type isolation, negative-balance checks, unique PCB/device serials, device-to-component-batch traceability, and adjustment/transfer references.
- Invalid cross-links were rejected for inward-to-inventory, BOM-to-production-version, outward allocation-to-component, and stock movement-to-component relationships. Existing records had zero violations and remained queryable after the tests.
- No UL-named tables were added. No dashboard or operational UI files were changed.

## Readiness and limitations

- The database is ready for the next application-development phase. Additive migrations preserve existing records; migration 005 closed the cross-register integrity gaps found by testing.
- FIFO ordering is performed by the existing material outward application query with row locks; PostgreSQL does not independently require FIFO if rows are written outside that workflow.
- This was a database-only test, not authenticated end-to-end workflow testing. PCB dispatch, production, adjustment, and transfer approval-to-stock behavior still needs application-level verification when those workflows are implemented. Their registers and stock relationships are present, but database rows alone do not execute every approval workflow.
- Do not claim authenticated create/edit/approve or document-upload workflows passed until separately tested with authorized accounts and real inputs.

## Completed modules

- Phase 1 login, dashboard shell, employee management, activity logging, and shared layout preserved.
- Component master/CCL, optional UL/IEC data, component revisions, datasheet attachments, and alternate supplier approval history implemented.
- Supplier records, approval/change history, and private attachments implemented.
- Configurable PCB models and versions, related documents, and change history implemented. Model A/B and versions 1.0-1.4 are the only seeded configuration labels.
- Version-specific BOM revisions, draft cloning/editing, publish/supersede, print, and CSV export implemented.
- Material inward submission/approval, partial acceptance, batch creation, and rejected quantity routing implemented.
- Batch-wise inventory, movement history, configurable storage locations, and FIFO outward approval with admin-only reasoned batch override implemented.
- Rejected/damaged material disposition and status history implemented.
- Document uploads use type/size checks, private storage outside `htdocs`, metadata revisions, and authenticated downloads.

## Migrations

- Created and executed `database/migrations/001_assignment1_modules.sql`.
- Created and executed `database/migrations/002_master_history_and_compatibility.sql`.
- Created and executed `database/migrations/003_assignment2_register_structure.sql`, `database/migrations/004_assignment2_inventory_traceability.sql`, and `database/migrations/005_cross_register_integrity.sql`.
- PostgreSQL `schema_migrations` records all five versions, descriptions, checksums, and applied timestamps; every checksum matches its migration file.
- Only configurable PCB model/version labels were seeded. No supplier, component, inventory, production, or test records were created.

## Important files

- Added module routes under `components/`, `suppliers/`, `pcb_versions/`, `bom/`, `material_inward/`, `inventory/`, `material_outward/`, and `quality_control/`.
- Added `includes/documents.php`, `documents/download.php`, protected `database/migrate.php`, and versioned SQL migrations under `database/migrations/`.
- Modified `includes/layout.php`, `dashboard/index.php`, and `assets/css/app.css` to connect routes, show real counts, and support BOM printing.

## Test Notes

- PostgreSQL schema and all five migration files were inspected. Migration 005 was applied transactionally through XAMPP Apache and confirmed recorded.
- Rollback tests covered the requested database relationships and constraints; the suite reported 24 passed and zero failed.
- Browser checked the root plus component, supplier, PCB version, BOM, inward, inventory, outward, rejected-material, user-management, activity-log, and migration routes; all redirected to the existing sign-in page when unauthenticated.
- PHP editor diagnostics report no errors in the project. Temporary inspection, migration, and smoke-test pages were removed.
- No real factory records were created for tests. FIFO logic was verified against the existing locked, ordered allocation query and simulated transactionally; full authenticated page workflows remain unverified.
- No UI, forms, reports, or dashboard changes were made for this database-only task.

## Separate application follow-up

- Authenticated Assignment 1 UI workflows remain a separate verification task and were not part of this database-structure-only request.
- No further database-table action is pending for this request.
