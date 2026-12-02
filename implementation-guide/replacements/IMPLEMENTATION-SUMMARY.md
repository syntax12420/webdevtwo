# WBDV v1.5 — Implementation Summary

Current runtime changes and local verification are documented in [Applied fixes](implementation-guide/APPLIED-FIXES.md). The local project is `C:\xampp\htdocs\webdevtwo`, served at `http://localhost/webdevtwo/`, with MySQL port `3307` and database `wbdv_db`.

## Source and preservation

This is an incremental update of the supplied `WBDV1.5-XAMPP(2).zip`, not a replacement storefront. The working copy retains the supplied business name, existing product text and images, original map location, and configured shipping-rate logic. Changes were made to a separate working copy; the original archive was not overwritten.

## Main updates

- **Admin workspace and security:** kept the role-based workspace and granular server-side permission checks; repaired the least-privilege path for authorized Warehouse / Logistics staff to mark an order shipped with an actual courier and tracking number. Payment, refund, staff, product, inventory, customer-data and support actions remain permission-checked on the server.
- **Products and categories:** product image upload now supports device selection and drag-and-drop, preview, clear/replacement, JPG/JPEG/PNG/WebP validation and a 5 MB limit. Uploads are validated server-side, receive generated names, and are saved as relative paths. Variant combinations retain individual price and stock; the catalog no longer falls back to product-level price/stock when variant rows exist but all variants are unavailable. Categories use database records.
- **Checkout and carts:** server-side checkout recalculates current prices, quantities, stock, shipping fees and totals, and writes order records transactionally. Inventory is reserved on order creation. Guest carts and account carts remain independent and are never merged. Selected variants and price snapshots are stored with order items.
- **Payments:** the customer-triggered `payment_complete` endpoint is disabled (HTTP 410). Receipt uploads are restricted to GCash, securely stored outside public upload paths, and only enter the review queue after server validation. Authorized staff approve/reject online payment submissions. Rejection supports a staff-selected retry, cancellation, or explicit switch to COD; none of these actions claims an external processor confirmation or transfers money. Card details are not sent to PHP or persisted. Legacy online `succeeded` states are reclassified as `awaiting_verification` by the one-time existing-database migration because the prior local button was not provider verification.
- **Orders and logistics:** fulfillment stages and payment state are independent; online-paid orders require staff approval before shipping preparation. Unique BPT shipment references are distinct from courier tracking numbers. Courier tracking is not shown to customers before `Shipped`. Warehouse waybills are restricted to authorized staff and use stored order/address data with browser Print / Save as PDF. Delayed transit/delivery changes are persisted when relevant pages are accessed; there is no background scheduler.
- **Support and refunds:** public navigation uses “Contact Us” and “General Support”. Contact Us creates database-backed tickets for authenticated customers and does not use EmailJS. Replies persist, the Customer Replied flag is separate from status, and selecting In Progress assigns the staff member performing that action. Refund Request tickets are removed from the normal Support queue and surfaced in a separate Refund Requests review view with linked order details, conversation, internal notes and customer-facing decisions.
- **Guest-order separation and notifications:** guest orders remain separate and cannot be attached to a registered customer account. Eligible guest order management stays on Track Order using the checkout reference, email, and phone verification where required. Customer notifications persist in MySQL and link to the relevant order/ticket/refund item.
- **Shared presentation:** added a site-wide footer with working Quick Links on the appropriate customer-facing pages, retained the About page's map, and added drag/drop image-picker styling. Tracking, authentication, account, ticket, checkout, and admin pages reuse the existing site palette and shared styles where practical.
- **Database and documentation:** added/updated schema and one-time existing-database migration notes, the bundled hardcoded Metro Manila Barangay options, XAMPP instructions, and this implementation/testing handoff.

## Fresh and existing database setup

Follow [`README-XAMPP.md`](README-XAMPP.md). A fresh database imports `database/schema.sql` and `database/seed.sql`. A database from the legacy ZIP requires a backup, then the updated schema, `database/migrate_from_legacy.sql` exactly once, and the seed. The migration preserves existing rows and reclassifies prior customer-clicked online `succeeded` states to `awaiting_verification`.

The first administrator is provisioned through the CLI-only `bin/create_admin.php`; additional accounts are created in Admin Workspace. The active roles are customer, staff, and admin. Admin receives all known administrative permissions automatically; departmental staff retain explicit grants. Existing installations use `database/migrations/002_admin_role.sql` to convert former superadmins to admins without changing their IDs. The optional `database/local_default_admin.sql` supplies the requested local `admin@example.com` / `admin123` account with a PHP-generated bcrypt hash only if that email is absent. It is not automatically installed by the schema, seed, or role migration and never resets an existing account.

## Known blockers and limitations

- **Barangay list is bundled locally:** `data/metro-manila-barangays.json` and `barangay-data.js` contain hardcoded options for all 17 cities in the existing shipping-rate configuration. Checkout makes no external request and requires no workbook import. The “Other / Enter manually” option allows a valid Barangay name that is not in the list; the server still validates the selected city and text limits.
- **No database driver/service in this environment:** PHP 8.4.24 is present, but `PDO::getAvailableDrivers()` returns an empty array. MySQL schema/migration imports and database-backed workflow integration could not be executed here.
- **Local payment workflow only:** there is no GCash merchant payment integration, card processor, or automatic money transfer. Staff review represents an in-site decision only. Do not enter real card credentials.
- **Initial inventory:** as the source has no reliable stock quantities, the seed stock values are local editable defaults; verify them before live use.
- **Scheduler:** automatic In Transit and Delivered transitions are evaluated when related pages are accessed, not by a continuously running worker.

See [`TESTING-REPORT.md`](TESTING-REPORT.md) for the checks actually run and those that still require XAMPP integration testing.


## Follow-on UI consistency update (2026-10-19)

Added the canonical `homestyle.css` blue-and-pink theme, migrated homepage layout rules to `.home-page`-scoped selectors, restored document scrolling, standardized shared action controls and app-header styling, and added dedicated styling for missing account/admin/order/refund components. `includes/site-ui.php` now renders native Sign In/Register and Sign Out dialogs where appropriate; `site-ui.js` enhances the existing `login.php`, `signup.php`, and CSRF-protected `logout.php` flows while leaving direct page fallbacks in place. Details and test limitations are in [`UI-IMPLEMENTATION-REPORT.md`](UI-IMPLEMENTATION-REPORT.md).
