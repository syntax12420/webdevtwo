# WBDV v1.5 — Database and Static Barangay Setup Repair

## Changes made

- Added `database/repair_order_item_variants.sql`, a repeatable, non-destructive repair for missing `order_items.variant_id`, `variant_attributes_json`, and `variant_label` columns. It adds missing columns, adds the lookup index if absent, and adds the variant foreign key only when the target table exists and no orphan IDs are detected.
- Updated `admin.php` to log the underlying schema exception server-side and show an actionable schema-update message when dashboard data cannot load.
- Updated `api.php` so SQLSTATE `42S22` returns an actionable schema-update message without exposing internal SQL details to the browser; the detailed exception is logged for local debugging.
- Bundled hardcoded Barangay options in `data/metro-manila-barangays.json` and `barangay-data.js` for all 17 cities already covered by the existing shipping configuration. There is no workbook downloader, import step, or runtime network request.
- Added the “Other / Enter manually” fallback. The server still enforces supported Metro Manila cities, non-empty names, and the existing field length limit.
- Corrected the Caloocan list to use Barangay 1–188 with Barangay 176 represented by its 176-A through 176-F subdivisions, for 193 records in the bundled list.
- Updated `README-XAMPP.md` to remove the old dataset-import blocker while retaining the database migration/repair safety instructions.

## Required action for the database column error

1. Back up `wbdv_db`.
2. Inspect `order_items` and `schema_migrations` to determine whether the legacy migration already ran.
3. If the database is still on the original legacy schema, follow the full migration path in `README-XAMPP.md` exactly once. If the database is otherwise upgraded but variant snapshot columns are missing, run `database/repair_order_item_variants.sql` instead.
4. Do not blindly rerun a one-time legacy migration, and do not expect importing `schema.sql` again to alter an already-existing table.

## Barangay behavior

The hardcoded list is ready to use immediately after extracting the project. Checkout loads the JSON and browser script from local files and does not need an official workbook or import. Customers can select a predefined Barangay or use “Other / Enter manually” when a valid name is not listed. This fallback intentionally permits manual names for a supported city, so it is not an authoritative geographic eligibility lookup.

## Verification limits

Static source, syntax, JSON consistency, and archive checks can be run in this environment. MySQL migration execution and database-backed checkout/dashboard tests require a working XAMPP MySQL service and `pdo_mysql`; those could not be performed here.
