# PHP deployment package

This ZIP is prepared for deployment. No website has been published or hosting account changed.

The `app/` directory contains the application. Keep this guide and `manifest.json` outside the public document root. The manifest lists packaged file sizes and SHA256 hashes; it contains no credentials. The package excludes local configuration, database backups, private receipts, customer uploads, test files, old proposal copies, the unverified CNAME, and the optional development administrator account.

## 1. Prepare PHP hosting

Use PHP 8.1 or newer with `pdo_mysql`, `curl`, OpenSSL, `fileinfo`, JSON, and working PHP sessions; MySQL or MariaDB; and Apache 2.4 with `mod_rewrite` and `.htaccess` overrides enabled. Enable HTTPS. A static host cannot execute this PHP/MySQL application. A different web server needs equivalent access-denial rules for every protected path.

The host must permit outbound HTTPS to PayMongo. Default webhook confirmation also needs inbound provider POSTs without a browser/JavaScript challenge. Hosts that block incoming webhooks can use the server-verified API mode described below. Configure the PHP timezone as `Asia/Manila` and keep the database timestamp convention consistent with existing records.

Extract the package locally. Upload the **contents of `app/`**, including hidden `.htaccess` files, into the host's PHP document root or chosen application subdirectory. Use the host's SFTP/file manager. Preserve filename case. Do not upload your local `config.local.php` or any database export containing customer data as a publicly accessible file.

## 2. Configure the target database and secrets

Create a database and database user through the hosting panel. Use its exact assigned database host, database name, username, password, and port. Your local settings are `127.0.0.1:3307`, database `wbdv_db`; the host's values can differ. A host commonly uses port `3306`, but use the value it supplies.

Create `config.local.php` beside `index.php` on the target using `config.example.php` as the starting point. Replace its local DB settings and placeholder app key. Set the public HTTPS base URL, including the subdirectory if applicable. For example:

```php
<?php
return [
    'db_host' => 'YOUR_HOST_DATABASE_SERVER',
    'db_port' => 'YOUR_HOST_DATABASE_PORT',
    'db_name' => 'YOUR_HOST_ASSIGNED_DATABASE',
    'db_user' => 'YOUR_HOST_DATABASE_USER',
    'db_pass' => getenv('WBDV_DB_PASS') ?: 'YOUR_DATABASE_PASSWORD',
    'app_key' => getenv('WBDV_APP_KEY') ?: 'YOUR_NEW_RANDOM_SERVER_SECRET',
    'app_base_url' => 'https://YOUR-DOMAIN.example',
    'paymongo_secret_key' => getenv('WBDV_PAYMONGO_SECRET_KEY') ?: '',
    'paymongo_public_key' => getenv('WBDV_PAYMONGO_PUBLIC_KEY') ?: '',
    'paymongo_webhook_secret' => getenv('WBDV_PAYMONGO_WEBHOOK_SECRET') ?: '',
    'paymongo_live' => false,
];
```

Replace every `YOUR_...`/`YOUR-DOMAIN...` placeholder. Generate a new app key, for example with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`, then store it securely in the host's environment or configuration. Keep configuration readable only by the account/PHP service that needs it. Explicit `WBDV_*` process environment settings override file settings; check them when separating test and live deployments.

For a home-page promotion, configure fixed ISO8601 `flash_sale_starts_at` / `flash_sale_ends_at` timestamps with timezone and `flash_sale_label`, or use `WBDV_FLASH_SALE_STARTS_AT` / `WBDV_FLASH_SALE_ENDS_AT` / `WBDV_FLASH_SALE_LABEL`. The local campaign opens `2026-12-02T00:00:00+08:00` and closes `2026-12-12T23:59:00+08:00`. The timer counts down to opening, switches to the end automatically, and stops when the deadline passes. Reloading never moves the schedule. Copy campaign settings deliberately into the target's private configuration if still applicable; the ZIP's example leaves them unconfigured. The optional start must precede the end. It displays the campaign only; checkout still uses saved product prices. Dashboard interactive charts require access to the pinned Chart.js CDN; saved-value fallback tables remain available without it.

## 3. Import or upgrade the database

For a **fresh database**, select the host-assigned database in its SQL panel and import `database/schema.sql`, then `database/seed.sql`. The package's SQL copies omit `CREATE DATABASE` and `USE`, so they respect the selected database. The seed supplies the original product catalog and editable demonstration stock; review prices, inventory, and business information before use. It creates no default administrator.

From an SSH/terminal session in the application directory, run:

```sh
php bin/migrate_audit_fixes.php
```

This verifies/applies the role, card-checkout, and customer-wishlist schema and records completed migrations, including `005_customer_wishlist.sql`. It uses the database from configuration. MySQL/MariaDB DDL commits independently; keep a database backup before upgrading. Preserve the bundled Noto Sans font and OFL license in `app/assets/fonts/` for server-generated PDF invoices.

For an **existing current WBDV database**, take a private backup, deploy the new files/configuration, then run the same migration command. Do not re-import the seed over existing business data. A much older legacy schema may first need the separately supplied one-time `database/migrate_from_legacy.sql` or scoped repair SQL after checking which upgrades have already run. The historical `001_wbdv_v15_comprehensive.sql` is a notice, not an upgrade to execute.

## 4. Create an administrator and set directory ownership

For a fresh installation, run:

```sh
php bin/create_admin.php
```

Supply your own name, email, and a unique password containing 12 to 72 bytes. The password prompt may be visible in the terminal. The command refuses first-admin provisioning when an active administrator already exists; use Admin Workspace for additional admin/staff accounts. The weak shared local-development account is excluded from this package.

The PHP account must be able to write to `uploads/products/` and `storage/private/receipts/`. Preserve the `.htaccess` files in those directories and their parents. Private storage is empty in the package. Use the host's normal ownership and restrictive permissions; do not grant everyone write access. Do not make private receipts directly downloadable: authorized PHP endpoints serve them after checking access.

## 5. Configure card payments when ready

Keep `local_card_test_mode=false` (or `WBDV_LOCAL_CARD_TEST_MODE=false`) on the hosted server. The private XAMPP configuration enables an explicitly labeled localhost-only simulator; it is excluded from the deployment archive. That simulator never contacts PayMongo, verifies a card, or contributes to real sales. Its setup instructions are in the source workspace's README-XAMPP.md. Do not publish that private config or use simulated payments as evidence of processor activation. Actual card processing retains all signature/amount/mode checks below.

The presentation UI uses Credit/Debit Card / Payment Approved labels with a small Demo mode - no real charge indicator. Approved, amount-matched demo records may follow the normal fulfillment stages only while the localhost guard is active. The saved simulation metadata remains explicit; real revenue reports exclude these records. On a hosted or live-mode request they still fail the processor-confirmation guard. This presentation exception does not change the production payment flow.

The hosting package does not contain provider credentials. Supply your own PayMongo **test** public key, secret key, and webhook signing secret through server configuration. Set `app_base_url` to the same real public HTTPS hostname used in the customer browser flow. A localhost URL is unreachable to PayMongo.

For default webhook mode, register `https://YOUR-REAL-HOST/paymongo-webhook.php`, including an application subdirectory when used, and subscribe to `payment.paid` for inline card payments and retain `checkout_session.payment.paid` for legacy hosted orders. Configure the signing secret for that exact endpoint. Keep `paymongo_live` false while testing and use matching test credentials. API mode uses verified retrieval instead of inbound delivery and does not require a webhook signing secret. Enable live mode only with your own activated merchant account and matching live API credentials. Hosting access and payment-provider activation are separate steps.

Test an actual provider sandbox checkout with the selected confirmation method before presenting card payments as working. A success redirect does not approve a payment. Test-mode receipts identify test payments; live reports exclude processor test approvals. Keep test and live databases/credentials separate. Expired or uncertain provider sessions and payments after cancellation require reconciliation/refund review; the application does not automatically transfer refunds.

## InfinityFree server-verified confirmation

The ZIP includes a complete `INFINITYFREE-CONFIG.example.php` beside this guide. Copy it to the hosted `app/` directory as `config.local.php` and privately fill the assigned MySQL host, database name, username/password, new random app key, and your matching PayMongo API keys. The template uses `https://babiesproducts.great-site.net`, `paymongo_confirmation_mode='api'`, `paymongo_auto_processing=true`, and `local_card_test_mode=false`. Its live flag requires live merchant keys; use matching test keys plus `paymongo_live=false` for a provider sandbox rehearsal. Real card processing uses PayMongo's documented cards/keys; the local-only 4242 simulator cannot be enabled on a public hostname.

InfinityFree's mandatory browser check blocks incoming webhooks and cannot be disabled per endpoint. Same-domain browser requests and outbound API calls are supported, subject to its outbound-service limits. References: [browser security system](https://forum.infinityfree.com/t/browser-security-system-features-and-limitations/49353) and [outbound connections](https://forum.infinityfree.com/t/can-i-connect-to-other-servers-from-my-website-sockets-curl-and-apis/49348). Outbound connectivity specifically from this account to PayMongo still requires hosted verification.

The new mode retrieves `/v1/payment_intents/{saved_id}` using the secret key. Only a succeeded intent with one paid payment proceeds to `/v1/payments/{associated_payment_id}`. The server verifies payment/intent IDs, merchant key association, amount in centavos, PHP currency, card source, paid status and matching live/test mode; refunded/disputed responses fail closed for reconciliation. Raw card fields remain exclusively in the browser-to-PayMongo request. No callback URL, browser success parameter, dummy number, or form submission alone can set approval. References: [Payment Intent resource](https://docs.paymongo.com/reference/the-payment-intent-object), [retrieve payment](https://docs.paymongo.com/reference/retrieve-a-payment), and [payment verification guidance](https://docs.paymongo.com/docs/payment-acceptance-best-practices).

The existing database values are `payment_status='approved'` and `fulfillment_status='Processing'`; `paid` and lowercase `processing` are not valid replacements for these current ENUM values. No schema migration is needed. Approval, provider metadata, deduplication by actual payment ID, payment review/audit, and optional Processing history commit together. Repeated polling and later signed webhooks do not approve or process the order twice. A cancelled order remains cancelled, with a refund review if money was paid. Existing hosted Checkout Session orders retain their legacy reconciliation requirements.

Checkout checks provider state after card attachment. A 3DS return to the protected receipt performs a same-domain CSRF-protected status POST and refreshes the receipt after verified confirmation. If the customer closes the browser before confirmation, use Admin Orders -> **Verify Gateway Payment**; payment-review permission and CSRF are required. This does not create a new attempt or manually override provider results. Without customer/operator activity and without working webhooks, there is no background confirmation job in this free-host flow.

Live-mode receipts and messages use production payment wording. Processor sandbox payments and local simulations remain identified and excluded from live recognized revenue. The local summary's presentation wording does not prove merchant settlement. This implementation verifies card payment; it does not retrieve bank settlement batches or payout balances.

Upload the current `app/` files from the ZIP together; the config template belongs under the private filename above. The local private config/backup/test fixtures are excluded. The standard external `bin/verify_deployment.php` probe cannot pass through InfinityFree's browser challenge; use a real browser for `/health.php`, sign-in, ownership, checkout, receipt, and admin tests. Complete a genuine PayMongo sandbox charge, a decline, 3DS return, duplicate status checks, cancellation, and admin verification on the host before accepting real orders. No code change can supply your unknown hosting credentials or merchant activation, and this package has not been uploaded by this workspace task.

## 6. Verify the prepared deployment

After you upload and configure the site, open `https://YOUR-REAL-HOST/health.php` (with the application subdirectory when applicable). A ready app returns HTTP 200 with `runtime: "php"` and `database: true`, without exposing connection details.

Run the bundled external checker from the extracted `app/` directory on a machine with PHP/cURL:

```sh
php bin/verify_deployment.php https://YOUR-REAL-HOST
```

It checks public HTTPS/PHP/MySQL readiness, an unsigned webhook POST being rejected, and denial of private configuration/SQL/storage paths. Passing that probe does not verify a signed provider payment. Also test sign-in, staff permission denials, Shop search/categories, checkout validation, manual transit/delivery confirmation, COD collection after delivery, audit records, weekly/monthly reports, receipts, and PDF printing. Confirm a known private receipt file returns HTTP 403/404 when requested directly.

This document supplies deployment steps. It does not register a domain, create hosting, upload files, configure external services, or publish a site.

## December 1 launch updates

Deploy the PHP/HTML/JavaScript name-policy changes together. Names now accept O'Connor, D’Arcy and Anne-Marie, with punctuation between letter groups; leading/trailing or repeated punctuation remains invalid. The catalog loader `includes/catalog.php` uses one joined query, preserving hidden-option behavior and dynamic categories. Admin loaders now read substantial data only for the resolved active section, including permitted Dashboard summaries.

Back up the application/database, deploy the runtime from the ZIP's `app/` directory, and retain the existing private configuration. Do not import seed data over existing store rows. Run `php bin/migrate_audit_fixes.php` for migration `006_report_date_indexes.sql`. It checks existing leading date indexes before creating them. It was tested on isolated fixtures; this handoff has not applied it to the live local database.

The actual table name is `audit_logs`, not `audit`. For an existing schema without these indexes, the direct SQL is:

```sql
CREATE INDEX idx_orders_created_at ON orders (created_at);
CREATE INDEX idx_audit_logs_created_at ON audit_logs (created_at);
```

Prefer the rerunnable migration when uncertain whether indexes exist. They improve date-range filtering but cannot guarantee instantaneous reports at every data volume.

On the production server, set these environment variables (replace every placeholder):

```text
WBDV_APP_BASE_URL=https://YOUR-ACTUAL-DOMAIN
WBDV_PAYMONGO_PUBLIC_KEY=pk_live_YOUR_PUBLIC_KEY
WBDV_PAYMONGO_SECRET_KEY=sk_live_YOUR_SECRET_KEY
WBDV_PAYMONGO_WEBHOOK_SECRET=YOUR_LIVE_ENDPOINT_SIGNING_SECRET
WBDV_PAYMONGO_LIVE=true
WBDV_LOCAL_CARD_TEST_MODE=false
```

`includes/bootstrap.php` already reads these variables with precedence over local configuration. Include any application subdirectory in the base URL. Do not derive it from the incoming Host header. Reload PHP/Apache as required after changing the host environment. Preserve local/test settings separately and verify a real sandbox payment before activating live mode.

Alternatively edit these entries **inside the existing production config.local.php return array**, retaining its DB credentials and app key:

```php
'app_base_url' => 'https://YOUR-ACTUAL-DOMAIN',
'paymongo_public_key' => 'pk_live_YOUR_PUBLIC_KEY',
'paymongo_secret_key' => 'sk_live_YOUR_SECRET_KEY',
'paymongo_webhook_secret' => 'YOUR_LIVE_ENDPOINT_SIGNING_SECRET',
'paymongo_live' => true,
'local_card_test_mode' => false,
```

Keep secret API/signing keys out of shared source, JavaScript and deployment ZIPs. The live public key belongs in `paymongo_public_key`. The webhook signing secret must belong to the registered live endpoint; it is not the API secret.

Register `{app_base_url}/paymongo-webhook.php` with PayMongo for `payment.paid` and legacy `checkout_session.payment.paid`. The implementation verifies the raw-body signature, timestamp, amount, mode, association and duplicate IDs. Reference: [PayMongo webhook setup](https://docs.paymongo.com/docs/developer-tools-webhook-setup-management).

The root `.htaccess` now grants public access only to the callback file and stops later application rewrites for that exact path. Private-file/directory denials remain. This rule does not override a server firewall, CDN challenge or hosting-provider policy. Reference: [Apache rewrite rules](https://httpd.apache.org/docs/2.4/mod/mod_rewrite.html).

For a domain-root Apache virtual host protected by Basic Authentication, the host administrator may configure this exact public authorization exception:

```apache
<LocationMatch "^/paymongo-webhook\.php$">
    Require all granted
</LocationMatch>
```

Adjust the anchored path for a subdirectory. Configure any CDN/WAF exception only for POST to that exact path, removing browser/login challenges and maintenance redirects. For ModSecurity false positives, use the logged rule ID for a scoped host-level exception. Do not disable the entire firewall, trust a spoofable User-Agent, or invent provider IP ranges. A host that forces browser challenges before Apache cannot be fixed by `.htaccess`.

Probe the public endpoint: an unsigned POST should reach PHP and return 400 with a configured signing secret, or 503 without one. A redirect, challenge, login page or HTTP 200 is not a passed rejection check. Then verify a real signed sandbox webhook, retries and bank authentication. Replace the shared development administrator password before publishing. These source changes do not create a public domain or hosting account.

Verification passed: 39 focused admin/catalog/index HTTP checks, 45 category API checks, 89 Dashboard checks, 47 product-management checks, 36 JavaScript input checks and 1,751 pure PHP validation checks. Fixture databases/servers were removed; no real provider requests were made. The focused checks verify a constant single catalog query at different catalog sizes and isolation from unrelated admin-table failures.

## Package rebuild commands

Scoped backend repair, December 2: deploy `includes/bootstrap.php`, `login.php`, `signup.php`, both password handlers and `includes/account-security.php` together. Existing pre-update sessions must sign in again once. Password resets/changes require a transactional audit and revoke other authenticated sessions without a schema migration. Existing passwords, payment settings and API keys were preserved. PHP and application MySQL connections now use Philippine time.

`bin/order_maintenance.php` supplies GCash reservation expiry and browser-independent confirmation of stored payment intents. It defaults to preview. A trusted application-server scheduler with PHP CLI access can run `php /absolute/app/path/bin/order_maintenance.php --expire-gcash --reconcile-cards --apply --limit=25` every five minutes. No scheduler or public cron endpoint is installed. Payment evidence and uncertain reservations are held for review; existing local simulation/non-API settings are not changed and skip card reconciliation. Private cursor files require writable protected storage.

`bin/reconcile_legacy_gcash.php` and `database/reconcile_order8.sql` are optional operator tools for one exact legacy record. Actual collection verification and an evidence note are mandatory; never apply them automatically to another store. The SQL file defines a guarded procedure without an automatic CALL. The current local record is already corrected and was not reapplied during this source repair. See README-XAMPP.md for the active file map, CLI commands and verification runners.

From `C:\xampp\htdocs\webdevtwo`, run:

```powershell
python bin/package_deployment.py
python bin/package_deployment.py --inspect
```

The builder uses a curated runtime allowlist and validates every archive path, manifest hash, and SQL database-selection rule. It never connects to a database or host. ZIP paths, permissions, and manifest content are stable; source timestamps are retained so existing `filemtime()` asset cache versions change when source files change. Rebuilding an unchanged checkout with the same Python/compression runtime produces the same ZIP. Local application SQL/configuration files are not modified.
