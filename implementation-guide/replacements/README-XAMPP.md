# WBDV v1.5 — XAMPP / MySQL Setup

This project upgrades the existing Babies Baby Products Trading website while retaining its page structure, local product imagery, product names/descriptions/prices, shipping-rate table, About page map, and Terms page. It requires a local PHP + MySQL stack. No EmailJS, external CRM, login provider, or real payment gateway is required.

See [Applied fixes and local verification](implementation-guide/APPLIED-FIXES.md) for the current validation, turnaround estimates, administrator roles, reports, formatting, card checkout, receipts, and hosting setup.

> **Barangay checkout:** a static local list of Barangay options is included in the project. No workbook download, external API, or import step is required. For a valid Barangay not shown in the options, choose “Other / Enter manually.”

## Requirements

- XAMPP with Apache, MySQL/MariaDB, and PHP 8.1 or newer.
- PHP extensions enabled in the XAMPP PHP configuration: `pdo_mysql`, `openssl`, and `json` (the standard XAMPP PHP distribution includes these; confirm `pdo_mysql` is enabled).
- A modern browser with JavaScript and localStorage enabled for guest cart persistence.

## Install into XAMPP

1. Place the project in `C:\xampp\htdocs\webdevtwo\` (the folder containing `index.php`, `api.php`, and `database\`).
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin/` and select the SQL import option, or use the MySQL command line.
4. For a fresh database, import `database/schema.sql`, then `database/seed.sql`. For an existing database created from the original WBDV ZIP, first make a full backup, import the updated `database/schema.sql`, run `database/migrate_from_legacy.sql` exactly once, then import `database/seed.sql`. The migration adds columns and constraints while preserving existing rows; do not run it on a fresh or already-upgraded database. For existing installations, also apply `database/migrations/002_admin_role.sql` during the coordinated PHP update: it converts former superadmin accounts to admin, preserving IDs, then removes the old ENUM value. Its `ALTER TABLE` is separate DDL and implicitly commits. If a prior migration attempt partially completed, do not rerun the one-time legacy migration blindly; use the schema inspection and scoped repair guidance in Troubleshooting.
5. The seed retains the six original products, image paths, price and copy; configured shipping rates remain in `includes/shipping.php`, and the seed adds category-routing labels and default tracking delays.
6. Copy `config.example.php` to `config.local.php`. This local installation uses host `127.0.0.1`, MySQL port `3307`, and database `wbdv_db`. The example username is `root` with a blank password; set your actual local credentials if they differ. Replace `app_key` with a long random secret. `config.local.php` is ignored by Git and should not be published.
7. Create the first administrator using the CLI-only provisioner described below.
8. Open `http://localhost/webdevtwo/`.

Command Prompt alternative for SQL import (run from the extracted project directory in `cmd.exe`):

```bat
C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3307 -u root -p < database\schema.sql
C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3307 -u root -p wbdv_db < database\seed.sql
```

For a blank XAMPP root password, omit `-p`. Existing legacy tables are not upgraded by `CREATE TABLE IF NOT EXISTS`, so use the migration flow above for the original ZIP schema. Back up the database before any migration. The migration is intentionally one-time and records its version in `schema_migrations`. The migration also reclassifies legacy online `succeeded` values as `awaiting_verification`, because the original checkout let customers click a local success button and did not obtain provider confirmation. Staff must review such orders before new fulfillment steps can proceed; existing fulfillment history is retained.

For an existing installation, after backing up and preparing the PHP role changes, apply the role migration from `cmd.exe`:

```bat
C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3307 -u root -p wbdv_db < database\migrations\002_admin_role.sql
```

## Administrator provisioning

The first-administrator command is CLI-only and asks for your own name, email, and password. In PowerShell, run:

```powershell
Set-Location 'C:\xampp\htdocs\webdevtwo'
C:\xampp\php\php.exe bin\create_admin.php
```

The command checks that no active administrator exists, stores a bcrypt password hash, and writes its audit record transactionally. Choose a password containing 12 to 72 bytes. The terminal password prompt may echo typed characters on some systems. Once an active administrator exists, create additional admin/staff accounts in Admin Workspace. Sign in at `http://localhost/webdevtwo/login.php`; users can update their own passwords from Change Password after signing in.

For the explicitly requested local test credentials, `database/local_default_admin.sql` provides **admin@example.com / admin123** with a real PHP-generated bcrypt hash. This optional file is not imported by `schema.sql`, `seed.sql`, or the role migration. It inserts only when that email is absent; it leaves an existing account's role, state, and password unchanged. Apply the role migration first on an older installation, then optionally import the local account from `cmd.exe`:

```bat
C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3307 -u root -p wbdv_db < database\local_default_admin.sql
```

Use that shared password only for local testing and change it afterward. The application does not install it automatically.

## Key workflows

- **Customers:** `signup.php` / `login.php` use PHP sessions and `password_hash` / `password_verify`. Customer carts are in MySQL. Guest carts use the independent `wbdv_guest_cart_v1` browser localStorage key and are never merged into an account cart.
- **Catalog/inventory:** product information comes from MySQL. The seed imports the six products from the source website and preserves their current prices, copy, and image paths. Because the original source has no stock records, seed stock starts at 20 units per product as editable local demo inventory; change it in Admin Workspace before demonstrating.
- **Checkout:** `api.php?action=checkout_create` recalculates item prices, stock, shipping, and total on the server and saves order/order-items/history in a transaction. Guest orders remain trackable by order reference plus checkout email; account orders appear in `account.php`.
  Guest orders are never attached to customer accounts. Use `track.php` with the checkout reference/email, and verify the checkout phone for eligible guest order actions. The legacy `order-link.php` endpoint returns HTTP 410 and performs no order or account update.
- **Payments:** GCash receipt evidence can be uploaded for staff review; the locally rendered QR is an order-specific reference display and is not a payable merchant QR. Card checkout does not connect to a card processor and must not use real card credentials; payment remains pending until a staff decision. Neither receipt uploads nor staff approval represent confirmation from GCash, a bank or a card processor. COD is recorded separately. No actual financial transfer takes place.
- **Order tracking:** the lifecycle is Order Received → Preparing for Shipment → Waiting for Courier Pickup → Shipped → In Transit → Delivered. Authorized staff manage the first four states sequentially. Admin-configured delays are stored under `app_settings`. Delays are evaluated when a tracking, order-account, or admin page is accessed; no cron/background service runs and transitions are not guaranteed at the exact second of a configured deadline.
- **Contact Us / Support:** the dedicated Contact Us page requires an authenticated customer account and creates an unassigned `New` ticket and initial message transactionally. No email is sent. Customers use `ticket.php` with ticket reference plus matching email to view/reply. Staff with View tickets permission see the shared unresolved queue. Claiming assigns the ticket to the claimant. A manual change to `In Progress` assigns the ticket to the staff member making that change. `Customer Replied` is an indicator separate from status.
- **Returns/refunds:** Refund Requests have a separate administrative review queue and persist decisions, reviewer/timestamps, customer-facing decision messages and internal notes. Paid pre-shipment cancellations create or link a refund-review record. No review automatically transfers money or claims that a payment provider issued a refund.
- **Staff access:** roles are customer, staff, and admin. The `admin` role receives every known administrative permission automatically, including account management, permission delegation, password recovery, sales reporting, and audit access. This applies regardless of department or whether `user_permissions` has rows for the administrator. Staff remain limited to explicit grants; use `staff` for a restricted departmental account. Delegated staff account managers can manage staff only and cannot create administrators or grant permissions outside their own authority. Account changes reject self-management and protect the last active administrator. All checks are enforced in PHP and in the UI. Sales reports are at `sales-report.php`; date-filtered audit records are at `audit-report.php`.
- **Password management:** signed-in users can change their own password after verifying the current password. Authorized staff can also initiate a single-use reset token for customer accounts, valid for 30 minutes. The stored value is a hash; existing passwords can never be viewed. As this build intentionally has no email delivery, staff should share the one-time link only through a previously verified channel.
- **Abuse prevention:** login, registration, checkout, contact submission, ticket lookup, and ticket replies use database-backed rate limits. Ticket references and staff actions are checked on the server.

## Testing the major workflows

Run these integration checks in XAMPP after importing schema/migration/seed data. The Barangay selector uses bundled options with a manual-entry fallback. The build-environment report separately lists static checks and the tests that were not possible here.

1. Create a customer with `signup.php`; sign out and verify invalid login credentials are rejected. Sign in and test the Change Password page with both a correct and incorrect current password.
2. As a guest, add products, navigate/reload, and verify the guest cart remains. Register/sign in and confirm the account cart starts independently. Add an account-cart item, sign out, and confirm it was not copied into the guest cart.
3. Submit a guest COD order, then track it at `track.php` with the returned order reference and checkout email. Confirm subtotal/shipping/total and status history persist after reload.
4. Test GCash by placing the order and uploading receipt evidence, then sign in as an authorized reviewer and explicitly approve or reject it. Test card checkout only with dummy/non-real values: the form stays in the browser, no card details are sent to PHP, and the order remains pending for an authorized staff decision. The retired customer-controlled `payment_complete` action returns HTTP 410. A rejection must be followed by a staff-selected retry, cancellation, or explicit COD continuation.
5. Move an order through the first four states from Admin Workspace. Set delays to a small number of seconds and open a tracking/admin page again to observe transitions to In Transit and Delivered.
6. Submit Contact Us, copy the ticket reference, look it up on `ticket.php`, reply as customer, then sign in as staff and verify the shared queue, Customer Replied indicator, claim, assignment, status, and reply flows.
7. Use an administrator to create a staff account with a limited permission set; sign in as that staff account and test both allowed and denied actions by navigating directly to `admin.php` and submitting unauthorized requests. Confirm staff cannot gain administrator access by changing a submitted role. Test sales-report and audit-viewer access with granted and denied accounts.
8. Confirm a Delivered order enables a product review for its matching account/order/product. Create a return/refund request and verify that it creates a support ticket without setting the order to refunded.

## Database entities

The schema includes users, per-user permissions, products/inventory, carts/cart items, orders/order items/status history, reviews, tickets/messages/events, category-routing labels, app settings, payment-review records, manually recorded refund actions, hashed password-reset tokens, audit logs, and rate-limit counters. Monetary amounts use DECIMAL database fields; order totals are calculated in integer cents on the server.

## Barangay options / checkout behavior

The project ships a static local JSON list at `data/metro-manila-barangays.json`, and `barangay-data.js` embeds the same options for the browser. Checkout does not download a workbook, query an outside service, or require a Barangay-data import. Choose a city to display the built-in options. If a valid address uses a Barangay that is not present in the static list, choose **Other / Enter manually** and enter its name.

The server still validates that the city is one of the supported Metro Manila cities, that the Barangay name is non-empty and within the existing 120-character limit, and that a normal dropdown selection belongs to that city's built-in list. Manual entry is explicitly opted into by the customer and is not represented as a PSA-verified lookup. The built-in option list is a convenience list, not a live official directory.

## Troubleshooting

- **SQLSTATE 42S22 / `Unknown column 'variant_label'` / dashboard schema warning:** first back up `wbdv_db`. In phpMyAdmin, run `SHOW COLUMNS FROM order_items;` and inspect `SELECT version, applied_at FROM schema_migrations WHERE version='2026-10-wbdv-v15-upgrade';` (if `schema_migrations` exists). If this database is still the original legacy schema and the migration has never been applied, follow the full existing-database migration flow above exactly once. If the database is otherwise upgraded but the order-item variant columns are missing, import/run `database/repair_order_item_variants.sql`, which adds only missing variant columns and conditionally adds the index/foreign key without dropping rows. Do not import `schema.sql` or `seed.sql` expecting them to alter existing table definitions, and do not run the full legacy migration a second time if it is already recorded.
- **Database connection message:** confirm MySQL is running on port `3307`, `pdo_mysql` is enabled, the `wbdv_db` database and schema exist, and `config.local.php` credentials are correct.
- **Empty shop:** import `database/seed.sql`; verify the six records exist in `products`.
- **Cannot provision the first administrator:** use `bin/create_admin.php` from the CLI and confirm the schema/configuration are available. If an active administrator already exists, sign in and create additional accounts through Admin Workspace. Existing installations require the role migration; re-importing the schema alone does not change an existing role ENUM.
- **CSRF/session error:** ensure cookies are enabled and open the site consistently through the same localhost hostname, then refresh the page.
- **Image not found:** run from the project root so existing `images/...` relative paths resolve.
- **Tracking delay appears late:** automatic transitions are processed only when a relevant page is accessed, by design.

This package is intended for local demonstration. Do not deploy the sample configuration publicly without security review, TLS, production-grade secrets, and appropriate operational controls.
