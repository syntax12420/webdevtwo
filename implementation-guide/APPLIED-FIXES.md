> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

> Earlier snapshot: [Final authentication, shop and checkout replacements](FINAL-POLISH.md). This includes the 12-character password rule, password visibility, shop search/categories, mobile filtering and success-link spacing.

> For the final formatting and real-time input-filter changes, use [Phase 2 exact replacement snippets](PHASE2-FIXES.md). Complete replacement source copies have been refreshed.

# Applied project fixes and complete replacement files

The requested checkout, formatting, turnaround, receipt, Admin role and report changes are implemented in C:\xampp\htdocs\webdevtwo. This records an earlier implementation pass; follow AUDIT-COMPLETION.md for the current runtime. The earlier proposal documents and snippets describe an earlier design; use the complete replacement files below for these fixes.

Runtime database settings remain host 127.0.0.1, port 3307 and database wbdv_db. The changes were tested with a separate temporary database. No SQL migration or default-account insertion was executed against your existing wbdv_db.

## Open the project and complete replacements

In VS Code choose File > Open Folder > C:\xampp\htdocs\webdevtwo.

Every file under [replacements](replacements) contains complete replacement source matching the current project. To apply a file manually, open its replacement copy, select all and copy, then open the destination below, select all and paste. Save all files in a group together; PHP helpers must exist before pages that require them.

The code is already applied in this workspace. These instructions let you review the work, restore a file, or apply the same fixes to another copy. The archive [fix-replacements.zip](fix-replacements.zip) contains the same full files with their project-relative paths. It does not contain config.local.php, database backups or customer data.

## 1 Input validation

Open and review or replace these files, in order:

| Complete replacement source | Destination to open in VS Code |
| --- | --- |
| [PHP validation helpers](replacements/includes/checkout-validation.php) | includes/checkout-validation.php |
| [Browser validation](replacements/checkout-validation.js) | checkout-validation.js |
| [Checkout form](replacements/checkout.php) | checkout.php |
| [Checkout stylesheet](replacements/checkoutstyle.css) | checkoutstyle.css |
| [Checkout API](replacements/api.php) | api.php |
| [Checkout behavior](replacements/checkout-app.js) | checkout-app.js |

First Name and Last Name accept Unicode letters and spaces. Complete Address accepts letters, numbers, spaces, commas, periods, hyphens and slashes; ZIP accepts exactly four ASCII digits. All four reject &, %, $, #, @, !, ^ and *. Email is deliberately exempt because its @ character is required.

Complete Address is now an input rather than a textarea: browsers do not enforce a textarea pattern. The four inputs contain real pattern attributes. JavaScript shows inline validation errors as the user types, on blur, and when native constraint validation fails. Errors use aria-describedby and aria-invalid. The API repeats the same rules and returns HTTP 422 with field_errors when a crafted request bypasses the browser.

The complete PHP and JavaScript source is supplied above. The core allowlists are:

~~~php
// Names: Unicode letters/combining marks and spaces between words.
preg_match('/\A\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)*\z/u', $name);
// Address: the permitted punctuation is explicit.
preg_match('/\A[\p{L}\p{M}\p{N} ,.\-\/]+\z/u', $address);
// ZIP: ASCII digits only, exactly four.
preg_match('/\A[0-9]{4}\z/', $zip);
~~~

In api.php the replacement validate_order_fields() retains city/barangay and payment-method validation. Checkout continues to recalculate prices, shipping and inventory on the server. Arrays/objects in text fields are rejected.

## 2 Number formatting

Open or replace:

| Complete replacement source | Destination |
| --- | --- |
| [Cart/sidebar behavior](replacements/script.js) | script.js |
| [Checkout summary and success behavior](replacements/checkout-app.js) | checkout-app.js |

Both use this complete formatter:

~~~js
const pesoFormatter = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
  minimumFractionDigits: 2,
  maximumFractionDigits: 2
});
const money = value => pesoFormatter.format(Number(value ?? 0));
~~~

The sidebar, checkout summary, order total after success, payment panel and printable receipt now show ₱2,400.00. Values with centavos retain them. Database values and API amounts remain numeric; formatted strings are never used to calculate totals.

## 3 Turnaround time and status logs

Open or replace:

| Complete replacement source | Destination |
| --- | --- |
| [Turnaround policy](replacements/includes/turnaround.php) | includes/turnaround.php |
| [API response and initial history](replacements/api.php) | api.php |
| [Order success and payment panel](replacements/checkout-app.js) | checkout-app.js |
| [Tracking page](replacements/track.php) | track.php |
| [Staff fulfillment history](replacements/includes/order_workflow.php) | includes/order_workflow.php |

The complete shared policy function is:

~~~php
function order_turnaround_text(array $order = []): string
{
    $anchor = ($order['payment_method'] ?? 'cod') === 'cod'
        ? 'order placement'
        : 'payment approval';
    return 'Estimated Turnaround/Delivery Time: 3–5 business days after ' . $anchor
        . '. Weekends are excluded; holidays and courier delays may affect delivery.';
}
~~~

The 3–5-business-day range is an example policy; edit this one function to use your actual promised turnaround. COD starts from placement and online payment starts from approval. This is a displayed estimate, not confirmation of delivery.

Both a new order response and an idempotent retry return turnaround_text and receipt_url. Initial order history and new staff transition notes persist the estimate. Tracking shows it next to Status History, including for older orders whose original notes have no estimate. Existing demo status timers continue to work as before.

## 4 Printable receipt

Open or replace:

| Complete replacement source | Destination |
| --- | --- |
| [Complete receipt page](replacements/receipt.php) | receipt.php |
| [Checkout success links](replacements/checkout-app.js) | checkout-app.js |
| [Tracking receipt link](replacements/track.php) | track.php |
| [Account receipt links](replacements/account.php) | account.php |

Place an order, then click View / Print Receipt in the success message or payment panel. The receipt opens in a separate tab and has a Print / Save as PDF button. Adding print=1 to an authorized receipt URL opens the print dialog automatically:

~~~text
http://localhost/webdevtwo/receipt.php?ref=YOUR_SAVED_ORDER_REFERENCE&print=1
~~~

The receipt uses saved order_items prices, quantities and totals. A later catalog price change cannot alter it. Buttons are hidden when printed, and a long receipt repeats table headers.

Account owners can view their receipts. A newly placed guest order receives a session grant for that exact order, expiring after 30 minutes. Other guest sessions must verify reference, checkout email and phone through the CSRF-protected form. An order reference by itself grants no access. Orders-only staff see totals but need customers.view to see personal contact/address details.

Pending orders and uncollected COD orders are labeled Order summary. Manual approvals and processor-test confirmations are labeled accurately. This HTML document does not claim to be a registered tax invoice.

## 5 Default administrator SQL

Open [database/local_default_admin.sql](../database/local_default_admin.sql). It contains the complete insertion query below. The hash was generated with PHP password_hash and verified with password_verify against admin123; storing plaintext or an MD5 hash would not work with login.php.

~~~sql
USE wbdv_db;

INSERT INTO users (full_name,email,password_hash,role,is_active)
SELECT 'Local Administrator','admin@example.com',
       '$2y$10$tOuugKk2zAP1sLYNXAVZk.I89WBPL8l5o5iwHoPi//exGQslZ/BFy','admin',1
WHERE NOT EXISTS (SELECT 1 FROM users WHERE email='admin@example.com');
~~~

The query does not overwrite an existing account with the same email. It is an optional local-development account and is not automatically inserted by the app or seed.

After importing it, open http://localhost/webdevtwo/login.php and sign in with admin@example.com and admin123. Successful login redirects to admin.php. The Admin role now includes all known administrative permissions, so no user_permissions insert is required.

For a new installation using a unique password, [bin/create_admin.php](../bin/create_admin.php) is an alternative CLI provisioner. The old create_superadmin.php command is retired and directs you to it.

## 6 Admin role and weekly monthly reports

Open or replace:

| Complete replacement source | Destination |
| --- | --- |
| [Shared permissions and strict audit helper](replacements/includes/bootstrap.php) | includes/bootstrap.php |
| [Admin actions and navigation](replacements/admin.php) | admin.php |
| [Weekly and monthly reports](replacements/sales-report.php) | sales-report.php |
| [Filtered audit viewer](replacements/audit-report.php) | audit-report.php |
| [Fresh schema](replacements/database/schema.sql) | database/schema.sql |
| [Existing database role migration](replacements/database/migrations/002_admin_role.sql) | database/migrations/002_admin_role.sql |
| [Admin CLI provisioner](replacements/bin/create_admin.php) | bin/create_admin.php |
| [Retired CLI entry](replacements/bin/create_superadmin.php) | bin/create_superadmin.php |

Existing Superadmin rows must be converted rather than deleted. Back up your database, then run:

~~~sql
USE wbdv_db;
START TRANSACTION;
UPDATE users SET role='admin',updated_at=NOW() WHERE role='superadmin';
COMMIT;
ALTER TABLE users
    MODIFY role ENUM('customer','staff','admin') NOT NULL DEFAULT 'customer';
~~~

ALTER TABLE implicitly commits in MySQL/MariaDB. Do not rely on ROLLBACK to undo that final schema change. Existing user IDs, orders and audit references remain intact.

The runtime no longer grants a Superadmin bypass. Admin receives the complete permission list from its role; Staff retains its explicit departmental grants. Customer and inactive accounts cannot obtain admin permissions. Staff account creation, grant edits and state changes use transactions and strict audit inserts; failure to save the audit rolls back the change. Self-disable is rejected and at least one active Admin must remain.

From the Admin dashboard, open Sales Reports or Audit Trail:

~~~text
http://localhost/webdevtwo/sales-report.php
http://localhost/webdevtwo/audit-report.php
~~~

Sales reports support weekly/monthly grouping and a date range. Weeks start Monday. The end date is inclusive, implemented through an exclusive next-day boundary. The report sums approved/COD-collected non-cancelled orders by order creation date, with merchandise and shipping shown separately. It measures recorded gross order values; it does not assert bank settlement or subtract an uncompleted refund transfer.

The audit viewer requires audit.view, validates dates, escapes displayed values and paginates 50 events per page. It defaults to the past 30 days. New audit entries identify the authenticated actor, event, target and relevant changes; no password or card data is logged.

## Run the database setup on port 3307

Start Apache and MySQL in the XAMPP Control Panel. MySQL must listen on 3307; a different service on 3306 is not this project's connection.

Back up your existing database before the role migration, then run these PowerShell commands from the project root:

~~~powershell
Set-Location -LiteralPath 'C:\xampp\htdocs\webdevtwo'
& 'C:\xampp\mysql\bin\mysql.exe' --host=127.0.0.1 --port=3307 --user=root --default-character-set=utf8mb4 wbdv_db --execute='SOURCE C:/xampp/htdocs/webdevtwo/database/migrations/002_admin_role.sql'
& 'C:\xampp\mysql\bin\mysql.exe' --host=127.0.0.1 --port=3307 --user=root --default-character-set=utf8mb4 wbdv_db --execute='SOURCE C:/xampp/htdocs/webdevtwo/database/local_default_admin.sql'
~~~

These commands assume the usual local root account with a blank password. Add --password to be prompted if your local account has a password. Do not rerun seed.sql over an existing working database.

## Verification performed

- 65 HTTP workflow checks passed using the actual PHP pages/API and a separate temporary MySQL database.
- 66 PHP validation, turnaround-policy and role-permission checks passed.
- The real insertion SQL was tested through login.php using admin@example.com/admin123; rerunning it preserved an existing password.
- The role migration preserved the legacy account ID and removed Superadmin from the test schema.
- A forced audit-write failure rolled back the corresponding business change.
- PHP and JavaScript syntax checks passed. Native HTML patterns and browser-validation logic were checked with Node.

The HTTP checks covered direct API rejection, committed guest/account orders, duplicate submission, receipt ownership and guest verification, staff contact-data restrictions, tracking history, admin login, staff creation/audit, invalid report filters and weekly/monthly totals. A visual browser/print-preview inspection is still required on your machine.

The local wbdv_db was not migrated and the requested default account was not inserted there; use the two setup commands above when ready to apply the database changes.
