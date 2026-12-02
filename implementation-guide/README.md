> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

> Earlier snapshot: [Final authentication, shop and checkout replacements](FINAL-POLISH.md). This includes the 12-character password rule, password visibility, shop search/categories, mobile filtering and success-link spacing.

> Current runtime fixes are applied. Use [Applied fixes and complete replacements](APPLIED-FIXES.md). The examples below are the earlier proposal; current Admin permissions and fixed two-decimal formatting supersede them.

# Implementation guide for the eight review suggestions

This guide analyzes the eight handwritten suggestions against the PHP application in C:\xampp\htdocs\webdevtwo and supplies backend, frontend, SQL, and deployment examples for its existing schema. Local settings are MySQL port 3307, database wbdv_db, and browser address http://localhost/webdevtwo/.

These are implementation proposals and copy-ready examples. The running application's files and database have not been changed. Follow the wiring steps for each feature; opening a PHP snippet inside this examples directory will not install it.

## Findings and implementation map

| Suggestion | Current implementation and gap | Implementation and code |
| --- | --- | --- |
| 1. Input validation | Checkout/signup check name presence and length, but symbols and digits pass. Phone/ZIP, stock, and server-side price checks already exist. Interpret “no symbols” as a person-name rule. | [Steps and backend/frontend wiring](workflow-notes.md#1-input-validation), [PHP helper](snippets/validation.php), [browser validation](snippets/name-validation.js) |
| 2. Turnaround time | Status history exists. Default 60/120-second delivery timers demonstrate progression; they are not estimates or proof of actual delivery. | [Estimate policy and tracking steps](workflow-notes.md#2-turnaround-time), [business-day PHP helper](snippets/turnaround.php) |
| 3. Remove Superadmin | Role exists in schema, permission bypasses, admin actions, and CLI setup. Renaming the label alone leaves its powers and provisioning path intact. | [Coordinated code and migration steps](report-roles-notes.md#3-remove-superadmin-retain-admin), [SQL preserving accounts and grants](snippets/roles.sql), [Admin CLI provisioner](snippets/create-admin.php) |
| 4. Audit trail and sales report | Audit logging/viewing already exist, but only recent events are displayed. Dashboard trends are daily over 14 days. Add date-filtered audit history and weekly/monthly reports. | [Audit transaction, filters, pagination, and report steps](report-roles-notes.md#4-audit-trail-and-weeklymonthly-sales-reports), [complete audit page](snippets/audit-report.php), [complete sales report page](snippets/sales-report.php) |
| 5. Number formatting | PHP usually groups thousands; JS uses toFixed(2), which does not. Apply display formatting consistently. | [PHP and JS replacements](report-roles-notes.md#5-number-formatting) |
| 6. Credit card payment | Browser demonstration only; no processor charge. Replace local PAN/CVV form and manual card review with hosted checkout and verified webhooks. | [Backend/frontend integration steps](payment-notes.md), [PHP helper](snippets/paymongo.php), [start endpoint](snippets/paymongo-start.php), [webhook](snippets/paymongo-webhook.php), [JS](snippets/hosted-card.js), [SQL](snippets/paymongo.sql) |
| 7. Receipt | Existing receipt endpoints upload/download payment evidence. A customer order receipt needs a separate authorized page. | [Installation, account/tracking links, and tests](receipt-notes.md), [complete printable receipt page](snippets/receipt.php) |
| 8. Free webhost | PHP, MySQL, persistent sessions/uploads, HTTPS, and webhook access are needed. Hosting credentials differ from XAMPP. | [Host comparison, deployment steps, config, and Apache rules](hosting-notes.md) |

## Configure the existing local server

1. Start Apache and MySQL in XAMPP. In PowerShell:

   ~~~powershell
   Set-Location -LiteralPath 'C:\xampp\htdocs\webdevtwo'
   if (-not (Test-Path -LiteralPath '.\config.local.php')) {
       Copy-Item -LiteralPath '.\config.example.php' -Destination '.\config.local.php'
   }
   & 'C:\xampp\php\php.exe' -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
   ~~~

2. Paste the generated secret into app_key in config.local.php. Preserve existing local credentials if already configured. The returned array should contain these database settings:

   ~~~php
   <?php
   return [
       'db_host' => '127.0.0.1',
       'db_port' => '3307',
       'db_name' => 'wbdv_db',
       'db_user' => 'root', // Assumed XAMPP default; use your actual username.
       'db_pass' => '',     // Assumed XAMPP default; use your actual password.
       'app_key' => 'PASTE_THE_RANDOM_SECRET_YOU_JUST_GENERATED',
   ];
   ~~~

   config.example.php already contains port 3307. However, includes/bootstrap.php falls back to port 3306 when there is no config.local.php or environment override. The supplied config.local.php is what makes the active settings take effect.
3. Run the read-only connection check:

   ~~~powershell
   & 'C:\xampp\php\php.exe' '.\implementation-guide\check-local.php'
   ~~~

   It verifies PHP extensions, connection settings, and required existing tables without printing credentials or customer data. No configuration, tables, users, or orders are created. It uses an existing local config when available; otherwise it checks the stated port/database with assumed XAMPP root/blank credentials.
4. Open http://localhost/webdevtwo/. This is the correct folder URL; older project documentation contains a different folder name.
5. Back up before applying role or payment SQL. Store backups outside Apache's document root. This PowerShell example asks MySQL to prompt for the password and avoids PowerShell output-encoding issues:

   ~~~powershell
   $backupFolder = Join-Path $env:USERPROFILE 'Documents\WBDV-Backups'
   New-Item -ItemType Directory -Path $backupFolder -Force | Out-Null
   $backupFile = Join-Path $backupFolder ('wbdv_db-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '.sql')
   & 'C:\xampp\mysql\bin\mysqldump.exe' --host=127.0.0.1 --port=3307 --user=root --password --single-transaction --default-character-set=utf8mb4 "--result-file=$backupFile" wbdv_db
   if ($LASTEXITCODE -ne 0) { throw 'Database backup failed.' }
   ~~~

   Omit --password if the root password is blank. Use your actual user otherwise.
6. After reading each migration and preparing its matching PHP changes, import it using phpMyAdmin or the client on port 3307. Examples below are commands for you to run as part of installation; neither has been executed:

   ~~~powershell
   & 'C:\xampp\mysql\bin\mysql.exe' --host=127.0.0.1 --port=3307 --user=root --password --default-character-set=utf8mb4 wbdv_db --execute='SOURCE C:/xampp/htdocs/webdevtwo/implementation-guide/snippets/roles.sql'
   & 'C:\xampp\mysql\bin\mysql.exe' --host=127.0.0.1 --port=3307 --user=root --password --default-character-set=utf8mb4 wbdv_db --execute='SOURCE C:/xampp/htdocs/webdevtwo/implementation-guide/snippets/paymongo.sql'
   ~~~

   Apply roles.sql only during the coordinated role/code update. Its ENUM alteration implicitly commits. CREATE TABLE IF NOT EXISTS does not repair a partially created table with the wrong columns. Do not re-import schema/seed files expecting them to alter existing tables.

## Feature implementation decisions

1. **Input validation:** use Unicode letters and spaces for names under the strict handwritten interpretation. This accepts Peña/José but excludes apostrophes/hyphens. Keep field-specific punctuation for addresses/email/passwords. Validate in PHP and show browser feedback; never rely on JavaScript alone.
2. **Turnaround time:** the example assumes 3–5 business days, weekdays only, with no holiday calendar. Start COD from placement and prepaid orders from recorded confirmation. Show an estimate and actual saved history separately. If card integration is not installed yet, omit the card-session timestamp query in the tracking snippet and use existing staff review events for prepaid orders. Real delivery requires staff/courier confirmation; see the transition-map changes in the steps.
3. **Remove Superadmin:** keep Customer, Staff, and Admin. Preserve existing account IDs and grants, remove the unconditional bypass, update every backend/UI check, and replace CLI provisioning. Protect the final active administrator and the final account/permission manager. Existing admins do not automatically receive new management privileges.
4. **Audit and sales:** critical business mutations and their audit entry should commit together. Add audit dates/pagination with audit.view authorization. Reports group approved/COD-collected, non-cancelled orders by creation week/month. They show recognized order-cohort values, including shipping separately; they do not establish settlement, net revenue, or completed refund transfers. Manual and test approvals require separate treatment for live accounting.
5. **Number formatting:** follow the note's display style: ₱1,350 for a whole amount, ₱1,350.50 for centavos. Omit only exact .00; do not round away nonzero centavos. Keep DECIMAL/integer-cent calculations and raw request values unchanged.
6. **Card payments:** use the PayMongo example after obtaining your own credentials and public webhook URL. Keep approved as the application's compatible paid state, and store provider/test-mode metadata. Block existing manual approval and COD conversion for provider-managed card orders. A success redirect does not confirm payment.
7. **Receipt:** add the provided separate receipt.php. Authorize owners, staff with orders.view, or verified guest sessions. Render saved line/price snapshots, accurate payment status, and browser Print/Save as PDF. Pending orders remain summaries; test confirmations stay visibly TEST.
8. **Free hosting:** alwaysdata's personal free plan is an option for a class/demo. Check terms before commercial use. Its hosted database credentials replace local settings only on the server. InfinityFree's free inbound-webhook restriction makes it unsuitable for this card webhook flow. See the linked official sources and deployment code in hosting-notes.md.

## Installation sequence

1. Configure and back up the existing local app.
2. Install validation and consistent number formatting.
3. Prepare role code/provisioner changes, then migrate roles and deploy together.
4. Install audit filtering/transactional logging and the read-only report page.
5. Install receipt.php and authorized account/tracking links.
6. Install card SQL/backend/frontend changes, block manual card overrides, and configure sandbox webhook delivery.
7. Install turnaround estimates using the confirmation timestamp source available in your chosen payment flow.
8. Run the checks below, finish the browser/provider sandbox scenarios in each feature guide, then deploy a sanitized demo using hosting-notes.md.

## Verification

Run these checks from the project root:

~~~powershell
& 'C:\xampp\php\php.exe' '.\implementation-guide\check-local.php'
& 'C:\xampp\php\php.exe' '.\implementation-guide\verify-examples.php'
Get-ChildItem '.\implementation-guide\snippets' -Filter '*.php' | ForEach-Object {
    & 'C:\xampp\php\php.exe' -l $_.FullName
    if ($LASTEXITCODE -ne 0) { throw "PHP syntax error in $($_.Name)" }
}
node --check '.\implementation-guide\snippets\name-validation.js'
node --check '.\implementation-guide\snippets\hosted-card.js'
~~~

Node is used only for JavaScript syntax checking; the app itself remains PHP/JavaScript.

The local connection and required-table checks pass against MySQL on port 3307. PHP and JavaScript syntax checks pass. Helper tests cover Unicode names, rejected structured/invalid names, centavo conversion, weekday estimates, hosted checkout amounts, valid/modified/stale/wrong-mode signatures, and both documented event envelopes. Read-only report queries also run against the local schema. SQL migrations, browser permission/receipt flows, and actual provider requests/webhook delivery have not been run.

Use the manual test cases in each feature guide after installation. Keep this example directory off the public host; it is documentation and source material, not an application route.
