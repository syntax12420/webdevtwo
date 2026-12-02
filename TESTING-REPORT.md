# WBDV v1.5 — Testing Report

## Environment

- PHP CLI: 8.4.24.
- Node.js is available for JavaScript parser checks.
- Python is available for utility-script checks.
- No PDO drivers are installed (`PDO::getAvailableDrivers()` returns an empty array), including `pdo_mysql`; there is no usable MySQL connection in this environment.

## Checks performed in this environment

| Check | Result | Notes |
|---|---|---|
| PHP syntax (`php -l`) | **Passed: 33 PHP files** | Checked every `.php` file in the project, including `includes/` and `bin/`. |
| JavaScript syntax (`node --check`) | **Passed: 4 JavaScript files** | Checked every `.js` file in the project. |
| Barangay list source checks | **Passed** | Removed the workbook builder/downloader; the static JSON is parsed and compared with the embedded browser list. |
| Barangay JSON and city coverage | **Passed at source level** | Valid local JSON with hardcoded options for all 17 configured shipping cities and a manual-entry fallback. No workbook import is required. |
| Local PHP HTTP smoke checks | **Passed: 10 public pages returned HTTP 200** | Checked `index.php`, `shop.php`, `checkout.php`, `pages.php`, `terms.php`, `login.php`, `signup.php`, `track.php`, `ticket.php`, and `contact.php` through the PHP built-in server. No PHP warning, notice, parse error, fatal error or uncaught exception appeared in the server log. |
| Direct unauthenticated access smoke check | **Passed: 3 protected pages redirected** | `account.php`, `admin.php`, and `change-password.php` returned HTTP 302 when requested without authentication. This is only a simple unauthenticated GET check, not a full role/permission audit. |
| PDO / MySQL availability | **Unavailable** | PHP 8.4.24 is present, but `PDO::getAvailableDrivers()` returns an empty array. No database-backed test could execute. |
| MySQL schema/seed/migration | **Not run** | No PDO drivers or MySQL/MariaDB service are available. SQL semantics, migration compatibility and foreign-key behavior remain unverified by execution. |
| Database-backed HTTP workflows | **Not run end-to-end** | DB-backed API actions cannot be validated without MySQL. A public page can return successfully while its dependent database workflow is unavailable. |
| Browser/visual and workflow tests | **Not verified** | Headless Chromium was present but repeatedly hung during startup and produced no screenshot within the available timeout; visual interaction testing therefore could not be completed. |
| Race/concurrency tests | **Not run** | Requires MySQL and concurrent checkout/order requests. |
| Full role/permission matrix | **Not run** | Needs provisioned accounts and real DB-backed requests. |
| Barangay browser/server end-to-end tests | **Not run** | Requires a working browser and MySQL-enabled XAMPP. The current build includes static options, but these workflows still need runtime testing. |

## Static / logic review notes

- The former customer-controlled `payment_complete` action is disabled and returns HTTP 410; the request no longer accepts a client declaration as payment confirmation.
- GCash receipt upload is limited to 5 MB, checks actual MIME/image content, uses a generated private filename, checks order ownership, and keeps approval/rejection for authorized staff.
- Cardholder, card number, expiry and security-code inputs are not included in the checkout API payload; the UI clearly states that the site is not connected to a card processor and users must not enter real card information.
- Product-image uploads are validated on the server and stored below the application's uploads directory with randomized filenames. Receipt files use private storage under `storage/private/receipts` and are not served from a public upload directory.
- Legacy online-payment records with `succeeded` state are reclassified during the one-time upgrade migration because the old local success control was not external verification. This migration must be reviewed and tested on a backed-up copy of the original database before applying it to a project database.
- Support and Refund Requests are separate administrative work areas; customer replies are recorded as a separate indicator rather than a ticket status.
- Guest and account carts use separate persistence paths. Guest-to-account order linking is disabled; guest order management uses the existing tracking lookup and checkout verification details.

## Required checks after installing XAMPP

1. Enable `pdo_mysql`, create/backup `wbdv_db`, apply the correct fresh-install or one-time migration procedure in `README-XAMPP.md`, and verify all tables and foreign keys.
2. Test the static Barangay selector for all configured cities, including city changes, reset behavior, a listed selection, and “Other / Enter manually”. The project no longer needs a Barangay workbook import.
3. Create SuperAdmin from the CLI, create a customer and several least-privilege staff accounts, then attempt permitted and forbidden POST actions directly as well as through the UI.
4. Test guest and account carts across login/logout; server-side total and stock validation; valid variant combinations and unavailable variants; image upload rejection cases; successful and failed order transaction rollback; and two simultaneous checkouts for the final unit of stock.
5. Test COD, GCash receipt upload/retry/review, card pending review without card data leaving the browser, explicit staff payment approval/rejection, rejection continuation choice, notification creation, and prevention of shipment while online payment is not approved.
6. Test cancellation before shipment and refund-review linking; ensure paid cancellation never automatically transfers funds. Test shipped-order tracking visibility and BPT-versus-courier identifiers.
7. Test Support and Refund Requests separation, ticket claim/reassignment/status change, Customer Replied flag, public ticket lookup rate limiting, authenticated-only ticket creation, verified guest-order management and notification access isolation.
8. Test waybill access permissions, current recipient/address/items, print layout, configured status delays, deduplicated status history and notification delivery after repeated page loads.
9. Review all customer-facing wording and verify no workflow claims external payment verification, transfer of funds, or courier events that were not recorded.

## Limitations

The source package is not production payment software. There is no real GCash/card payment integration or automatic refund transfer. Automatic tracking progression is applied on relevant page access rather than by a background worker. The Metro Manila Barangay options are hardcoded locally; unlisted names can use the validated manual-entry fallback. Do not describe database, browser, acceptance or concurrency tests as passed until you run them against the XAMPP setup.


## Follow-on UI update checks (2026-10-19)

The additional UI pass was checked separately from the older implementation work:

| Check | Latest result | Notes |
|---|---|---|
| PHP syntax | **Passed: 34 files** | `php -l` on all PHP files in the packaged project. |
| JavaScript syntax | **Passed: 5 files** | `node --check` on all project JavaScript files, including `site-ui.js`. |
| CSS syntax parse | **Passed: 9 stylesheets** | Parsed with PostCSS; this is not visual browser testing. |
| HTTP page smoke checks | **Passed: 17 endpoints** | Public pages returned 200; protected account/admin/password/waybill routes redirected when unauthenticated, and the retired `order-link.php` endpoint returned HTTP 410. No PHP warning/notice/parse/fatal text appeared in responses. |
| Shared UI asset checks | **Passed** | `homestyle.css`, `site-ui.css`, `site-ui.js` returned 200. |
| Theme and stylesheet audit | **Passed** | Only `homestyle.css` defines root tokens; page templates with a head reference the canonical theme and shared UI stylesheet; six specified missing component selectors plus further source-discovered missing component selectors have dedicated styles. |
| Browser visual and interaction tests | **Not verified** | Chromium headless repeatedly hung at startup and did not produce a screenshot within 15 seconds; modal behavior and responsive appearance must be verified in a working browser. |
| Database-backed authentication and workflow regressions | **Not run end-to-end** | `PDO::getAvailableDrivers()` returns an empty array. A valid-CSRF sign-in POST returned the handler's controlled “temporarily unavailable” fallback without PHP warning text, but successful authentication and registration could not be exercised. |

These UI checks do not override the prior integration limitations. MySQL schema and migrations, role-permission matrices, checkout transactions, notification behavior, payment review, and concurrency still require testing against the intended XAMPP/MySQL setup. The current package includes hardcoded options for the supported shipping cities and no longer has an external Barangay-import gate. The manual-entry fallback should still be tested in XAMPP.


## Follow-up UI polish run (October 20, 2026)

- PHP syntax: 34 PHP files pass `php -l` after the follow-up edits.
- JavaScript syntax: five standalone scripts and the inline review script pass `node --check`.
- CSS: balanced-delimiter structural scan passed for nine root stylesheets; this is not a complete standards validator.
- PHP built-in-server smoke requests: `/`, `/index.php`, `/pages.php`, `/track.php`, and `/checkout.php` returned 200; unauthenticated `/account.php`, `/admin.php`, and `/change-password.php` returned 302; `/order-link.php` returned 410 on GET and POST.
- Database schemas and migration SQL were verified byte-for-byte unchanged from the source archive. PHP source has no remaining order-to-user linking update.
- Database-backed behavior remains unverified because PDO has no available database drivers. Chromium headless startup timed out, so live visual/viewport tests could not be completed. See `FOLLOW-UP-UI-TESTING-REPORT.md`.


## Static Barangay options follow-up (2026-10-20)

| Check | Result | Notes |
|---|---|---|
| Static Barangay JSON | **Passed** | Valid JSON; 17 city lists and 1,715 predefined options. |
| Shipping-city coverage | **Passed** | Keys match all cities in `includes/shipping.php`. |
| Browser data payload | **Passed** | `barangay-data.js` uses the same payload as `data/metro-manila-barangays.json`; no fetch/XHR or workbook importer is required. |
| Caloocan record names | **Passed** | 193 entries including Barangays 176-A through 176-F. The PSA page lists 193 as of 31 July 2025: https://psa.gov.ph/classification/psgc/barangays/1380100000. |
| PHP Barangay helper behavior | **Passed** | Tested listed values across all cities, manual entry for a supported city, and rejection of a city outside current shipping coverage. |
| PHP / JavaScript / CSS syntax | **Passed** | 34 PHP files, 5 JavaScript files, and 9 CSS files checked; zero CSS parse errors. |
| MySQL and browser workflow | **Not verified** | No PDO drivers/MySQL service available in this runtime; headless Chromium startup fails. Must still be exercised in local XAMPP. |

The former instruction to download/import a PSA workbook is obsolete and has been removed from the current README and setup reports. Checkout now reads the bundled list and keeps the manual-entry fallback.
