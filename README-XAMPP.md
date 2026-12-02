# WBDV v1.5 - Current XAMPP setup and hosting handoff

This is the setup guide for the current runtime in `C:\xampp\htdocs\webdevtwo`. See [Audit completion and remaining configuration](implementation-guide/AUDIT-COMPLETION.md) for the eight review items. Older snippets and replacement archives under `implementation-guide/` are historical snapshots; use the current project files for deployment.

| Local setting | Value |
| --- | --- |
| Project directory | `C:\xampp\htdocs\webdevtwo` |
| MySQL host / port | `127.0.0.1` / `3307` |
| Database | `wbdv_db` |
| Browser URL | `http://localhost/webdevtwo/` |

Inline PayMongo card processing is implemented. The Credit / Debit Card option is selectable and displays its card form. Actual processing requires matching API keys, a webhook signing secret, and a public HTTPS application URL. GCash receipt review and COD remain available locally. Hosting preparation does not publish the application or configure your account.

## Requirements

- XAMPP with Apache, MySQL/MariaDB, and PHP 8.1 or newer.
- PHP extensions `pdo_mysql`, `openssl`, `json`, `fileinfo`, `mbstring`, and `zlib`; `curl` is also required for actual PayMongo card payments. The local simulator makes no provider calls. PDF invoices use `mbstring`/`zlib` and the bundled Noto Sans font.
- Working PHP sessions and writable application storage/upload directories.
- A modern browser with JavaScript and localStorage for the guest cart.

## Set up locally

1. Place the project in `C:\xampp\htdocs\webdevtwo` and start Apache and MySQL in XAMPP.
2. Copy `config.example.php` to `config.local.php` if you do not already have local configuration. Keep the existing file when upgrading. Confirm host `127.0.0.1`, port `3307`, database `wbdv_db`, and your own database username/password. Replace the sample `app_key` with a long random secret.
3. For a **fresh database**, import `database/schema.sql`, then `database/seed.sql`, using phpMyAdmin or the commands below. The current schema includes the three-role model and card-payment tables. Seed inventory and shipping rates are demonstration values; review them before accepting orders.
4. For the **existing local database**, keep its saved users, products, orders, and payments. Do not import seed data over an existing store. Apply outstanding migrations using the CLI runner below after taking a backup.
5. Provision the first administrator with the CLI command below if no active administrator exists. Existing administrators can create additional admin/staff accounts through Admin Workspace.
6. Open `http://localhost/webdevtwo/`.

Fresh imports from **Command Prompt (`cmd.exe`)**, run from the project directory:

```bat
C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3307 -u root -p < database\schema.sql
C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3307 -u root -p wbdv_db < database\seed.sql
```

For a blank local root password, omit `-p`. Use your actual database credentials when they differ from XAMPP defaults. Shell input redirection above is for Command Prompt, not PowerShell.

## Database upgrades

Migrations `002_admin_role.sql`, `003_card_checkout.sql`, `004_inline_cards.sql`, and `005_customer_wishlist.sql` have already been applied to this workspace's `wbdv_db`. For another installation, or to verify migration state after restoring a backup, use the version-tracked runner from PowerShell:

```powershell
Set-Location 'C:\xampp\htdocs\webdevtwo'
& 'C:\xampp\php\php.exe' .\bin\migrate_audit_fixes.php
```

The runner uses the configured database connection, records versions in `app_migrations`, skips recorded versions, and verifies the role ENUM, card tables, and wishlist table. `002` converts former superadmin accounts to admin while retaining account IDs, then removes the old ENUM value. `003` creates `card_checkout_sessions` and `card_webhook_payments`; `004` adds `card_payment_intents` for inline processing; `005` adds account-owned `customer_wishlist` rows. They do not charge cards or rewrite order/payment statuses.

Back up before running migrations. MySQL DDL commits independently; a later failure cannot roll back an earlier `ALTER TABLE`. These migration files are restartable, but inspect a failed run before restoring or retrying it. Explicit environment variables override `config.local.php`, so verify which database your process selects before running the command.

A database from the original legacy ZIP may still need the earlier v1.5 upgrade in `database/migrate_from_legacy.sql`, or the scoped `database/repair_order_item_variants.sql` repair. Migrations `002`/`003`/`004`/`005`/`006` do not replace that upgrade. Do not rerun a recorded one-time legacy migration or expect `CREATE TABLE IF NOT EXISTS` to add missing columns to an existing table.

## Administrator access

To create the first administrator, run:

```powershell
Set-Location 'C:\xampp\htdocs\webdevtwo'
& 'C:\xampp\php\php.exe' .\bin\create_admin.php
```

The CLI provisioner asks for your own name, email, and password, requires that no active administrator exists, hashes the password, and writes the account and audit event transactionally. Its terminal password prompt can echo characters on some systems. Sign in at `http://localhost/webdevtwo/login.php`.

The optional `database/local_default_admin.sql` is only a local demonstration fixture and is not installed automatically. Use your own credentials for hosting; exclude that fixture and any shared demonstration credentials from a public deployment.

Roles are **customer**, **staff**, and **admin**. Admin receives all known administrative permissions from its role. Staff receives explicit grants and cannot delegate authority it does not hold. Self-management and disabling the last active administrator are rejected by the backend.

## Local and hosted configuration

`config.example.php` lists the supported keys. You can set them in an untracked `config.local.php` or through the PHP process environment. Explicit environment variables take precedence, including empty values.

| PHP configuration key | Environment variable | Purpose |
| --- | --- | --- |
| `db_host` | `WBDV_DB_HOST` | Database server supplied by XAMPP or your host |
| `db_port` | `WBDV_DB_PORT` | Local `3307`; use the host's assigned port when deployed |
| `db_name` | `WBDV_DB_NAME` | Local `wbdv_db`; use your hosted database name remotely |
| `db_user` | `WBDV_DB_USER` | Database account |
| `db_pass` | `WBDV_DB_PASS` | Database password |
| `app_key` | `WBDV_APP_KEY` | Private application secret |
| `app_base_url` | `WBDV_APP_BASE_URL` | Canonical public HTTPS URL, including any application subdirectory |
| `paymongo_secret_key` | `WBDV_PAYMONGO_SECRET_KEY` | Private provider secret API key for the selected mode |
| `paymongo_public_key` | `WBDV_PAYMONGO_PUBLIC_KEY` | Matching public key used for browser-side card tokenization |
| `paymongo_webhook_secret` | `WBDV_PAYMONGO_WEBHOOK_SECRET` | Signing secret for your registered webhook endpoint |
| `paymongo_live` | `WBDV_PAYMONGO_LIVE` | Boolean `false` for test mode; `true` for live mode |
| `local_card_test_mode` | `WBDV_LOCAL_CARD_TEST_MODE` | Explicit loopback-only simulation; keep `false` on every hosted installation |
| `paymongo_confirmation_mode` | `WBDV_PAYMONGO_CONFIRMATION_MODE` | `webhook` by default; `api` verifies the saved intent/payment through secret-key provider retrieval |
| `paymongo_auto_processing` | `WBDV_PAYMONGO_AUTO_PROCESSING` | Explicitly start Processing after verified processor payment; default `false` |

Keep secrets on the server. Do not add them to JavaScript, a shared archive, screenshots, or tracked files. Create a separate hosted configuration instead of uploading your local database credentials. Reload PHP/Apache as needed after changing its process environment.

## Local card simulator (no public server required)

The current private local configuration explicitly uses `http://localhost/webdevtwo`, `paymongo_live=false`, and `local_card_test_mode=true`. Existing DB credentials and the application key were retained. This is an application simulator: it exercises checkout, saved payment state, receipts, and admin order management without contacting PayMongo or proving that a card can be charged.

Inside an existing `config.local.php` configuration array, the relevant settings are:

```php
'app_base_url' => 'http://localhost/webdevtwo',
'paymongo_live' => false,
'local_card_test_mode' => true,
// Optional for genuine processor testing; the simulator does not use API keys.
'paymongo_public_key' => getenv('WBDV_PAYMONGO_TEST_PUBLIC_KEY') ?: '',
'paymongo_secret_key' => getenv('WBDV_PAYMONGO_TEST_SECRET_KEY') ?: '',
```

To use genuine PayMongo test keys, replace the empty fallbacks above locally with your own `pk_test_...` and `sk_test_...` values. Never replace the entire existing config file with this fragment. The current private file preserves its existing test secret and supports the two `WBDV_PAYMONGO_TEST_*` aliases; no public test key was supplied during this update. Standard `WBDV_PAYMONGO_PUBLIC_KEY` / `WBDV_PAYMONGO_SECRET_KEY` process overrides still take precedence through bootstrap. Live keys or live mode disable local simulation.

1. Start Apache/MySQL in XAMPP and hard-refresh `http://localhost/webdevtwo/` with Ctrl+F5. Use this exact hostname; a LAN address or public tunnel cannot enable the simulator.
2. Add an in-stock item, complete the shipping form, and select Credit / Debit Card. The form has a small **Demo mode - no real charge** indicator and a clean card layout; dummy-card instructions are kept in this guide.
3. Enter any valid dummy cardholder name, **4242 4242 4242 4242**, a future expiry such as **12/30**, and CVV **123**. Accept the terms and select **Place Order**. Never enter a real card in this simulator.
4. Expect one green confirmation: **Payment approved! Your order has been placed and is ready for processing.** The card form and completed-payment buttons close. The auxiliary subtext beneath the card radio option and confirmation turnaround message is empty and hidden. The saved `orders.payment_status` and latest card `payment_records.status` use the existing `approved` value, with explicit non-provider simulation metadata. Refresh Admin Workspace's Dashboard or Orders view; the **Digital Gateway Summary** uses the requested presentation labels for these local demo totals. Its settlement wording is display copy; no gateway settlement is retrieved or verified by this local summary. Real recognized sales and charts exclude these payments.
5. Receipts, account history, and tracking display **Credit/Debit Card** and **Payment Approved**, accompanied by **Demo mode - no real charge**. Admin Orders displays the approved badge without subtext. A delivered demo order's PDF invoice retains its demo indication. Stock follows the existing checkout reservation rules; payment confirmation does not deduct it a second time, and fulfillment is not automatically advanced.
6. In Admin Workspace, open Orders, select the matching order's **Update Fulfillment**, and save the existing stages: **Processing -> Preparing for Shipment -> Waiting for Courier Pickup -> Shipped -> In Transit -> Delivered**. Enter presentation courier details when marking Shipped, such as `Demo Courier` / `DEMO-LOCAL-001`; these are demonstration values, not an actual courier shipment. The local exception accepts only a saved approved demo payment whose amount matches the order. Mode alone does not approve or fulfill an unpaid order. Permissions, CSRF, courier fields, audit rollback, and status history remain enforced.

Both the configured base URL and actual request must be loopback. CSRF, ownership/guest verification, cancellation, saved-amount, idempotency, and transactional audit checks remain enforced. An existing real processor attempt cannot be converted to a simulation. The raw dummy card number/CVV stay in the browser and are cleared after simulation; the application receives only the order reference and explicit local action. Production fulfillment continues to require an approved PayMongo payment record with verified confirmation and the matching mode. Public requests, live keys, live mode, or disabling the local flag cannot use the demo exception.

For **genuine PayMongo sandbox processing**, set `local_card_test_mode=false`, configure matching provider test keys and the webhook signing secret, and use your public HTTPS test URL as described below. A public HTTPS development tunnel can avoid paid hosting; it is still separate from the localhost simulator. Keep the local flag false in production. The deployment example defaults to false, and the package excludes `config.local.php` and private backups.

Simulator verification: `C:\xampp\php\php.exe tests/local-card-testing.php`, `python tests/local-card-http.py`, and `node --test --test-isolation=none tests/inline-card.test.js`. Database/HTTP checks create and remove a marked disposable database and disable outbound provider calls. They do not place orders in `wbdv_db`.

## Configure actual PayMongo inline card payment

The selectable Credit / Debit Card option expands a responsive Cardholder Name, Card Number, Expiry Date, and masked CVV form. It uses regex validation, a card-number checksum, and an expiry-month check. Fields are enabled only while card payment is selected. Raw card fields have no native form-submit names and are never included in this application's checkout or payment-intent JSON requests.

The browser creates a Payment Method directly with PayMongo using the public key. The server creates one saved-amount Payment Intent per order, and the browser attaches the method using that intent's client key. Bank verification can redirect to the provider's 3DS page. By default, a matching signed `payment.paid` webhook records approval. Optional `api` confirmation retrieves both the saved Payment Intent and its associated paid card payment using the secret key, checks their IDs/amount/currency/mode/merchant association, and commits the same protected approval. A valid-looking number, successful redirect, or browser-provided success flag cannot approve an order. See [PayMongo's verification guidance](https://docs.paymongo.com/docs/payment-acceptance-best-practices).

1. In the existing `config.local.php` return array, set `paymongo_secret_key`, `paymongo_public_key`, `app_base_url`, and the confirmation mode. `webhook` mode also requires `paymongo_webhook_secret`; `api` mode does not require incoming webhook delivery. Use matching test keys and `paymongo_live=false` first. The environment-variable alternatives are listed above. Do not post private keys in chat or include them in a deployment ZIP.
2. Set `app_base_url` to the actual public HTTPS application URL, including its subdirectory. Confirm PHP cURL is available. The option and form remain selectable when setup is incomplete, but submission displays a setup message and creates no unpaid stock reservation for an unavailable processor.
3. In `webhook` mode, register the endpoint at your base URL plus `/paymongo-webhook.php`, subscribing to **`payment.paid`**. Retain **`checkout_session.payment.paid`** for legacy hosted orders. The signing secret belongs to this exact endpoint; it is distinct from the API secret. In `api` mode, the browser's status checks and protected receipt return request server-side verification. Admin payment reviewers can also select **Verify Gateway Payment** on pending orders. That action retrieves the provider state; it cannot manually mark a card paid or create an unstarted intent.
4. Test a test-mode card payment, declines, 3DS authentication and cancellation, repeat clicks, saved-order retry, and duplicate webhook delivery. Test mode is labeled in the form and receipts. Test payments do not contribute to real sales totals. Live card entry requires an HTTPS page.
5. Use **Check payment status** after an uncertain response. The receipt also provides the shared inline form for an owned or verified guest pending order. Retry reuses its existing intent and order. A pending intent prevents a second hosted payment attempt for that order, and an existing hosted attempt prevents a parallel inline attempt.
6. Select live mode after merchant activation and genuine sandbox verification through the selected confirmation method. Configure matching live public/secret keys and `paymongo_live=true`; supply the live endpoint signing secret when using webhooks. `paymongo_auto_processing=true` starts Processing once, in the same audited transaction as payment approval. Cancellation remains intact and late payments open a refund review.

`includes/paymongo-inline.php`, `paymongo-intent.php`, `inline-card.js`, `inline-card.css`, and `includes/card-entry.php` implement the new flow. Legacy hosted orders continue through `includes/paymongo.php`, `paymongo-start.php`, and `hosted-card.js`. Card data is cleared after the browser's Payment Method request and on page departure; it is not written to application storage, logs, or browser storage. Receipt printouts exclude the card-entry form.

Staff cannot manually approve card payments. Late processor confirmation for a cancelled order preserves cancellation and creates a refund review. This application does not automatically transfer a refund.

For `babiesproducts.great-site.net`, the complete server configuration template is [INFINITYFREE-CONFIG.example.php](implementation-guide/INFINITYFREE-CONFIG.example.php). It selects API confirmation, the actual HTTPS domain, live mode, automatic Processing, and no public simulation. Fill the host-assigned database values, a new app key, and matching merchant keys privately. Install it as `config.local.php` on the host; preserve the separate XAMPP configuration. The deployment ZIP includes the template outside `app/`. See the [InfinityFree deployment section](implementation-guide/DEPLOYMENT.md#infinityfree-server-verified-confirmation).

Local fixture tests use controlled provider responses and make no provider calls. Completing those checks does not verify your real credentials or public webhook delivery. Provider references: [card workflow and test cards](https://docs.paymongo.com/docs/payment-acceptance-cards), and [webhook signatures](https://docs.paymongo.com/docs/developer-tools-webhook-setup-management).

## Current workflows

- **Input validation:** checkout names, signup/contact names, and staff names use the shared Unicode policy allowing letters, spaces, apostrophes and hyphens. Phone is exactly 11 ASCII digits starting `09`; ZIP is exactly four ASCII digits. Address and manually entered barangay allow letters, numbers, spaces, commas, periods, hyphens, and slashes. Built-in barangay choices remain city-specific. Browser typing/paste filters have accessible feedback, and PHP validates direct requests independently. Email and password punctuation is allowed.
- **Accounts and shop:** registration requires at least 12 characters, with a 72-byte password limit. Password visibility controls and the Forgot password route remain available. Account carts and guest localStorage carts stay independent. Shop search/category filters, product options, and current stock checks remain in place.
- **Checkout and formatting:** the server recalculates prices, stock, shipping, and totals in integer centavos and saves order-item snapshots. Display amounts use comma grouping and exactly two decimals, such as `PHP 2,400.00` with the peso symbol in the UI.
- **Turnaround:** the displayed policy is an estimated 3-5 business days after COD placement or prepaid payment approval. Payment selection updates the checkout wording. Weekends are excluded; holidays and courier delays can affect delivery. This is a policy window, not a calendar-date promise or confirmation of delivery.
- **Fulfillment:** authorized staff record `Order Received -> Processing -> Preparing for Shipment -> Waiting for Courier Pickup -> Shipped -> In Transit -> Delivered`. Marking Shipped requires real courier details. In Transit and Delivered require explicit staff updates based on actual shipment information. Automatic delivery timers are disabled; visiting tracking/account/admin pages never advances delivery. Old timer values are retained only as historical configuration.
- **GCash and COD:** GCash uploads are evidence for staff review; the reference QR is not a payable merchant QR, and staff review is not provider confirmation. For a delivered COD order whose cash has actually been received, an authorized payment reviewer uses **Record COD Collected** in Admin Workspace. Delivery alone does not record cash receipt. Pending COD remains unpaid in sales reporting.
- **Audit and reports:** critical order, account, fulfillment, payment, and support changes include audit records in the same database transaction. A failed strict audit insert rolls back the associated change. Use `audit-report.php` for date filters/pagination and `sales-report.php` for weekly/monthly reporting. Permissions apply in both PHP and the interface.
- **Receipts:** `receipt.php` uses saved order prices/totals and displays the actual stored payment state. Customers can print or save as PDF. Account owners require sign-in; guest access uses an expiring order-specific session grant or checkout-detail verification. Staff access follows permissions. GCash evidence uploads/downloads remain separate from the customer receipt.
- **Support and refunds:** Contact Us requires an authenticated customer, creates the ticket/message/audit transactionally, and preserves the shared staff queue and reply history. Returns/refunds remain an administrative review workflow; approval does not automatically send money. Password-reset links are hashed, expiring, and single-use; this app does not send recovery emails.

## Verify before use

The home page now has three promotional slides with automatic rotation, manual controls, and pause behavior for hover, keyboard focus, hidden tabs, and reduced-motion preferences. Trending items use available stock and recorded sales from the last 30 days, with recent catalog entries as the fallback. Product cards link to the matching shop item; products with options use available variant prices and stock.

The flash sale uses a fixed schedule, not a countdown restarted by each visit. This local campaign starts **December 2, 2026 at 12:00 AM PHT** and ends **December 12, 2026 at 11:59 PM PHT**, with the supplied text: **Flash Sale! Get up to 30% OFF on all premium Baby Essentials. Limited time only!** Before opening, **Sale starts in** counts down every second to the start. At opening, the same page switches automatically to **Time remaining**, counting total hours, minutes, and seconds until closing. At closing, it stops at zero and displays that the sale has ended. The clock uses server time plus elapsed browser time, so reloads, browser timezones, and hidden tabs cannot restart the offer.

Set `flash_sale_starts_at`, `flash_sale_ends_at`, and `flash_sale_label` inside the existing private configuration array. Use fixed ISO8601 timestamps with timezone; resolve "tomorrow" to a specific date when configuring the campaign. For this local schedule:

```php
'flash_sale_starts_at' => '2026-12-02T00:00:00+08:00',
'flash_sale_ends_at' => '2026-12-12T23:59:00+08:00',
```

The environment alternatives are `WBDV_FLASH_SALE_STARTS_AT`, `WBDV_FLASH_SALE_ENDS_AT`, and `WBDV_FLASH_SALE_LABEL`; explicit process values override the private file. An absent start preserves an end-only campaign. Missing/invalid end dates, invalid start dates, or a start at/after the end display Coming soon with no ticking timer. The deployment example leaves the campaign unconfigured. This promotion display does not recalculate catalog or checkout prices. Verify schedule logic with `C:\xampp\php\php.exe tests/home-merchandising.php` and `node --test --test-isolation=none tests/home-experience.test.js`.

The admin dashboard includes an interactive 14-day sales line chart and an all-time category merchandise-value pie chart. Both follow the recognized-payment rules used by reports; missing days are zero-filled. Charts use the pinned Chart.js 4.5.1 CDN and keep readable fallback tables if the CDN or JavaScript is unavailable. Inventory Watch marks zero stock in soft red, 1–4 units in amber, and 5 or more as healthy, with text labels as well as color. Products with options use combined variant inventory. See the official [Chart.js installation](https://www.chartjs.org/docs/latest/getting-started/installation.html), [responsive layout](https://www.chartjs.org/docs/latest/configuration/responsive.html), and [accessibility guidance](https://www.chartjs.org/docs/latest/general/accessibility.html).

1. Test registration/login, password visibility/policy, password recovery, shop search/categories, and separate guest/account carts.
2. Try invalid names, address symbols, a malformed phone, and a non-four-digit ZIP through both the browser and direct JSON requests. Confirm manual barangay validation and listed options.
3. Place a guest COD order and an account order. Check stock, saved prices/totals, grouped money, estimate wording, tracking, receipt access, and Print/Save as PDF.
4. Move a real test order through the permitted staff stages. Confirm page reloads do not advance statuses. Record confirmed COD cash collection after Delivered and check its report/audit entries. Repeating collection must not add a second collection.
5. Verify GCash evidence review separately from configured provider card confirmation. Test signed webhook rejection, duplicate processing, ownership checks, cancellation, retry, and provider mode/amount mismatches before enabling live card payments.
6. In My Account, expand **Request Refund** on a Delivered order, enter a reason, and submit. Check the saved request under My Return / Refund Requests, then sign in as an administrator and open **Refund Requests**. Confirm the reason is visible, save a review decision, and verify the customer sees that decision. Pending, information-requested, and approved requests reuse the existing review. Undelivered orders and another customer's orders cannot be submitted through account history.
7. Test direct permission denials, staff delegation, weekly/monthly reports, audit filters, refunds, and receipt privacy using separate accounts.

Pure/local regression checks are under `tests/`, including `shared-inputs.php`, `shared-inputs-and-checkout.test.js`, `checkout-filter.test.js`, and the money/receipt tests. Tests that create fixtures or submit orders belong on an isolated database, not the store's live data. Read each test's setup before running it.

The self-contained refund regression command is `python tests/account-refund-http.py`. It creates a marked disposable database and local PHP server, tests customer submission through admin review, then removes its fixtures and server. It uses the configured local MySQL connection and XAMPP PHP; it does not submit requests to the live store database.

Shop category buttons come from distinct saved `products.category` values for visible products. The server renders these buttons and `api.php?action=catalog` returns the same list for frontend refresh. Filtering matches category names directly and combines with the current search; product names no longer imply a category. A new category appears when a visible product is assigned to it and the collection is reloaded. To use a new label through the admin interface, create it under Categories, then select it when adding/editing the product. Categories with no visible products are omitted; blank labels display as Uncategorized. Run `node --test --test-isolation=none tests/shop-filters.test.js` and `python tests/shop-categories-http.py` for the corresponding interaction and isolated database checks.

Renaming an existing category through Admin also updates its linked products' saved category labels in the same audited transaction. The approved local assignments are four Mattresses, two Pillows, and one Baby Lotion; product prices and stock were preserved.

## Customer shopping and order tools

The collection's Sort by control supports numeric Price: Low to High, Price: High to Low, and Newest. Newest uses saved creation time and product ID; option products sort by their displayed option price. Sorting combines with search, categories, and the Wishlist view while retaining the original product nodes and modal/cart handlers.

Save products with the heart on Shop or home-page recommendations, then use **Wishlist** in the collection or shared footer (`shop.php?wishlist=1`). Signed-in customer wishlists persist in `customer_wishlist`, scoped to the current account through `wishlist-api.php`. Guest lists use the separate browser key `wbdv_guest_wishlist_v1`; they are not merged into account lists or carts on sign-in. Account writes require a valid session and CSRF token. Staff accounts do not save customer wishlists.

In **My Orders**, delivered orders provide a real **Download PDF Invoice** attachment, also available through authorized tracking/receipt views. `invoice.php` uses saved line items, quantities, totals, and actual stored payment state. A delivered unpaid COD order is not labeled paid. The PDF is an order record, not an invented tax certification. Owner, permitted staff, or verified guest receipt access is required. The offline renderer embeds the bundled Noto Sans font and preserves names such as Renée Peña and peso amounts; keep `assets/fonts/NotoSans-Regular.ttf` and its OFL license in a deployment.

**Quick Reorder** on delivered/cancelled account orders adds the original products and options to the current account cart. It checks current visibility, stock, existing cart quantities, and the 99-unit limit. Missing/hidden options are skipped rather than substituted; constrained quantities are reported. Checkout uses current catalog prices. A session-bound token prevents the same POST from adding twice. Reorder does not create or pay for an order and does not reserve stock. Review the result and use the Shop/Cart link to continue.

Track Order now includes a horizontal Order Placed → Processing → Shipped → Delivered overview. Preparing/pickup stages map to Processing, and In Transit maps to Shipped. Cancellation has a separate message and never completes delivery. The full saved timeline and courier details remain available.

Contact Us includes a keyboard-accessible FAQ using native collapsible details. Answers use the current 3–5 business-day estimate and explain delivery coverage and the refund review workflow without promising an automatic refund. Shared customer styling in `customer-experience.css` adds stable slate borders, 300ms transitions, blue accent edges, 4px mouse-hover lift, and ambient shadows. Nested frames lift only once; touch, reduced-motion, and print views stay stationary. Customer forms retain their original fields and behavior.

For local review, start XAMPP, sign in, and hard-refresh with Ctrl+F5. Test sorting and hearts in Shop, open the Wishlist link, reorder a past order, download a delivered order's PDF, inspect tracking, and expand the Contact FAQ. Test guest saved products separately from the account list. The wishlist migration was applied after the private backup `storage/private/backups/before-customer-experience-20261130-235229.sql`.

Verification passed **46 customer integration HTTP checks**, **92 invoice/reorder/tracking HTTP/PDF checks**, **105 actual Chrome checks**, **87 existing refund-workflow checks**, and **30 JavaScript regressions**. All 66 runtime/CLI PHP files passed syntax checks. PDF verification included a seven-page saved-order document, accented names, peso amounts, sandbox labeling, and access restrictions. Browser checks covered sorting, original card/modal handlers, heart focus, account/guest separation, FAQ keyboard access, desktop/phone layouts, hover, reduced motion, and printing. No payment-provider requests were made. Disposable databases/servers and the isolated browser profile were removed; private verification tools/artifacts are excluded from deployment.

Run `python tests/customer-experience-http.py`, `python tests/customer-orders-http.py`, and `python tests/account-refund-http.py` sequentially for isolated workflow checks. The PDF test optionally uses a private development-only `pypdf` parser when available; the deployed PHP site has no Python dependency. Frontend regression checks: `node --test --test-isolation=none tests/shop-filters.test.js tests/phase2-money.test.js tests/home-experience.test.js tests/checkout-success.test.js`.

## Navbar profile pictures

The home-page Welcome button uses `assets/images/male-avatar.png` or `assets/images/female-avatar.png` as a 28px circular photo, with its existing dropdown behavior retained. These are generated fictional portraits. `includes/user-avatar.php` prioritizes an explicit `gender` value when supplied to the helper, then selects artwork by an exact, case-insensitive first-name map. Elton selects the male image; Anna, Anne, Jane, Maria, Mary, Sarah, and Sophia select the female image. The current account schema does not store gender, and this update does not change accounts or authentication queries.

For other names, extend `navbar_avatar_name_map` in the existing private configuration array, for example `'navbar_avatar_name_map' => ['elton' => 'male', 'alex' => 'female']`. Unmapped names use `navbar_avatar_default` (initially `male`); that artwork choice does not establish the customer's gender. Both keys are illustrated in `config.example.php`. Asset and stylesheet URLs include modification-time cache keys. Sign in, open the home page, and press Ctrl+F5 to review.

## Admin workspace appearance

All Admin Workspace pages and the standalone Sales reports/Audit date viewer share the responsive navy-and-teal theme in `admin-workspace.css`. The presentation helper `includes/admin-presentation.php` supplies decorative navigation icons and consistent report navigation. Existing headings, fields, options, buttons, form destinations, permission checks, and backend handlers are retained. This visual update requires no database migration or live-data changes.

Main panels, metrics, product cards, table frames, filtering panels, categories, routing forms, and report filter cards share a subtle slate border and a 300ms hover transition. A mouse hover lifts the innermost card by 4px and adds a blue accent with ambient shadow. The accent thickens inward, keeping widths, heights, table columns, and neighboring content aligned. Keyboard focus receives the accent without moving the input. Touch, reduced-motion, and print views keep the containers stationary; print also removes the shadow. Layout grids and navigation retain their existing positions.

`admin-workspace.js` adds soft glowing status badges, decorative action icons, and search/status filter controls to Orders, Products, and Audit views. These controls filter only the records already loaded on the page; the existing server-side filters and pagination remain available. **Reset view** restores the loaded records, and original form validation restores a filtered record if one of its inputs needs attention. The presentation script makes no network requests or storage changes.

Products badges also reflect inventory: a visible product with zero stock displays a red **Out of Stock** badge; positive stock displays green **Available**. Products with options use the sum of their saved variant stock, matching Dashboard Inventory Watch, and each option badge uses its own saved stock. Explicitly hidden products/options retain **Hidden**. This display rule does not change stock quantities or availability checkboxes. The Products filter automatically includes Out of Stock when such records are loaded.

To review locally, sign in at `http://localhost/webdevtwo/admin.php`, press **Ctrl+F5**, and visit every sidebar destination, including Sales reports and Audit date viewer. Try the new filter tabs, search, and Reset view; then check the existing edit/review forms. Reduce the browser width to check the scrolling navigation, cards, and table containers. Dashboard charts, inventory alerts, and currency values remain readable on phones.

Verification passed **107 isolated HTTP preservation/permission checks** across 14 routes and **16 JavaScript tests**, including the existing dashboard tests. Actual Chrome checks covered 13 page views at desktop and phone widths and verified that all **326 original form controls** retained their nodes, form owners, attributes, values, and options after enhancement. No runtime JavaScript exceptions or horizontal page overflow were observed. Fixture databases, temporary servers, and the isolated browser profile were removed afterward.

Run `python tests/admin-workspace-http.py` for the self-contained baseline/current preservation checks and `node --test --test-isolation=none tests/admin-workspace.test.js tests/admin-dashboard.test.js` for presentation/chart regression tests. The HTTP test uses protected source snapshots in `storage/private/deployment/admin-visual-baseline/` and a disposable database; it does not write to the live store.

## Hosting preparation checklist

The sanitized [deployment ZIP](implementation-guide/deployment-package.zip) contains the current runtime, host-neutral SQL, and an integrity manifest. Follow the [deployment instructions](implementation-guide/DEPLOYMENT.md). Local credentials, backups, private receipts, tests, and demonstration administrator SQL are excluded.

- Choose hosting that runs PHP/MySQL, allows `curl` and HTTPS, accepts automated webhook POSTs, and provides writable private storage. Static-only hosting cannot execute this app. Confirm the provider's current terms and limits before choosing a free plan.
- Create a dedicated hosted database/account and import a sanitized schema/data copy under the host's actual database name. Adapt local `CREATE DATABASE`/`USE wbdv_db` statements when the host requires a prefixed database. Apply the current migrations to that configured database.
- Upload the current runtime source with its relative paths and case preserved. Exclude local configuration/secrets, database dumps, `.git`, agent metadata, tests, historical examples/replacement archives, and optional default-admin fixtures from public web access.
- Preserve the supplied access-denial rules for configuration, private uploads/storage, SQL, CLI scripts, and internal folders. If the host does not honor Apache `.htaccess`, configure equivalent rules and test direct HTTP access is denied.
- Set hosted DB credentials, a new private `app_key`, the canonical HTTPS URL, and provider settings in the host's environment or private configuration. Use your own administrator password. Keep secrets out of the deployment archive.
- Enable HTTPS, ensure PHP detects secure requests, configure `Asia/Manila` time consistently with the database timestamp convention, and test sessions, private file access, uploads, backups, and restore procedures.
- Run the workflow checks above on the hosted test copy. Complete a real provider test-mode delivery before advertising card acceptance. Publishing, domain setup, key entry, and live activation remain your configuration steps.

See [hosting notes](implementation-guide/hosting-notes.md) for additional host-specific considerations; the current runtime behavior and migration instructions in this README take precedence over historical examples.

## Scoped backend corrections - December 2, 2026

These corrections preserve `config.local.php`, the existing payment configuration/API keys and every existing account password. PHP uses `Asia/Manila`; each application MySQL connection uses `+08:00`. Global server configuration and historical timestamps are unchanged.

| Item | Active files | Result |
| --- | --- | --- |
| Legacy GCash order 8 | `includes/payment-reconciliation.php`, `bin/reconcile_legacy_gcash.php`, optional `database/reconcile_order8.sql` | Exact identity/amount/state guards, explicit verified collection, mandatory review/audit and atomic updates to `approved`. No change to sales predicates, inventory or fulfillment. Repeats make no change. |
| Unpaid stock expiry | `includes/order-maintenance.php`, `bin/order_maintenance.php` | Expires safe, unshipped unpaid GCash reservations older than 24 hours. Evidence, previous approvals, ambiguous metadata and missing reservation history hold the order for review. Stock/history/notification/audit commit together. |
| Closed-browser fallback | Same maintenance files | Checks stored processor intents through the existing server API confirmation flow, without creating new attempts or relying on a browser. Individual failures do not block later orders. |
| Safe database errors | `api.php`, `change-password.php`, `reset-password.php`, bootstrap logging helper | Detailed PDO diagnostics stay in the server log; customers receive generic failure messages. |
| Audited password reset/change | `includes/account-security.php`, both password handlers, `includes/bootstrap.php`, `login.php`, `signup.php` | Password and reset-token writes roll back if audit fails. Password-hash session fingerprints revoke old authenticated sessions on their next protected request. |
| Honest dashboard copy | `admin.php` | Simulated Card Summary, Simulated Card Transactions and Simulated Gross Revenue; explicit no-real-funds wording. |
| Checkout assertion | `tests/shared-inputs-and-checkout.test.js` | Expects Complete payment. |
| Time alignment | `includes/bootstrap.php` | PHP Asia/Manila and application MySQL +08:00. |

**Deploy the bootstrap, login/signup, password handlers and new account-security helper together. Existing pre-update sessions must sign in again once.** A successful customer password reset revokes all previous authenticated sessions. A successful password change refreshes the initiating session and revokes other devices. No session table/schema migration is required; old session files cannot authorize a protected request after revocation.

From the project folder, preview maintenance (no updates or provider requests):

```powershell
& 'C:\xampp\php\php.exe' .\bin\order_maintenance.php
```

Apply either job explicitly:

```powershell
& 'C:\xampp\php\php.exe' .\bin\order_maintenance.php --expire-gcash --apply
& 'C:\xampp\php\php.exe' .\bin\order_maintenance.php --reconcile-cards --apply --limit=25
```

For recurring operation, a trusted scheduler on the application server can run this every five minutes:

```text
C:\xampp\php\php.exe C:\xampp\htdocs\webdevtwo\bin\order_maintenance.php --expire-gcash --reconcile-cards --apply --limit=25
```

In Windows Task Scheduler, use `C:\xampp\php\php.exe` as the program and the rest of the command as arguments. Adapt absolute paths on a Linux host. The tool does not install a scheduler or expose a public cron URL. A host needs PHP CLI/scheduler access or an authenticated internal integration that invokes the PHP functions. Recurring apply runs use a private locked cursor to reach later rows and revisit pending/errors after wrapping. Preview does not advance that cursor. Use `--after-id=0` to override a saved starting position.

The card job uses existing configuration as-is. It deliberately skips the current local simulation mode and installations not already configured for API confirmation. It never fabricates a payment or starts a new charge. Genuine confirmation still requires valid saved intent/payment associations, amount, currency and processor mode.

Inspect the guarded Order 8 correction:

```powershell
& 'C:\xampp\php\php.exe' .\bin\reconcile_legacy_gcash.php
```

The current local database already has both statuses `approved`, one correction review and one matching audit after the project owner's confirmation of actual collection. It is recognized by the unchanged sales rules. Orders 4 and 7 are already Cancelled with their expiry audits. These completed business changes were verified and were not applied a second time in this source repair. The private snapshot for this pass is `storage/private/backups/before-scoped-backend-confirmation-20261202.json`; original source copies are under `storage/private/deployment/before-scoped-backend-20261202-089f58/`.

For a separate copy still containing the exact unreconciled record, apply only after independent collection verification:

```powershell
& 'C:\xampp\php\php.exe' .\bin\reconcile_legacy_gcash.php --apply --payment-verified --evidence="Actual verified collection reference and review note"
```

An optional `--actor-id=ID` must be an active authorized payment reviewer. The SQL file only defines a guarded procedure; it has no automatic CALL and is not an automatic migration. It requires routine privileges. Prefer the CLI/PHP helper on restricted hosts. No uploaded receipt or provider confirmation is invented.

Focused verification:

```powershell
node --test --test-isolation=none --test-reporter=dot tests/*.test.js
python tests/backend-operations.py
python tests/account-security-http.py
```

The Python runners create and remove marked disposable databases and disable external provider execution. The security tests use separate cookie jars to verify actual cross-device revocation and inject database/audit failures to verify rollback and generic frontend errors. The package includes the helpers, CLI tools and optional SQL but excludes private credentials, backups, sessions and maintenance cursors.

## Troubleshooting

- **Database connection fails:** confirm MySQL listens on `3307`, `pdo_mysql` is enabled, `wbdv_db` exists, and neither process environment nor `config.local.php` selects a different database.
- **Unknown column or missing table:** back up and inspect the schema/version markers. Use the audit migration runner for `002`/`003`; use the scoped order-item repair for missing variant columns on an otherwise upgraded database. Do not reseed or rerun a one-time legacy upgrade blindly.
- **Card form shows setup required / intent returns 503:** check PHP `curl`, the public HTTPS `app_base_url`, matching test/live public and secret keys, webhook signing secret, and effective environment overrides. The option remains selectable for preview. Live card entry is blocked on HTTP pages; use test mode with test cards for local form tests.
- **Card return page still pending:** the redirect is not payment proof. Check the provider webhook delivery log and server error log; reconcile the saved session/provider state before creating another payment attempt or changing an order manually.
- **Tracking stays Shipped or In Transit:** an authorized staff member must record the next confirmed stage. The old seconds-based settings cannot advance orders.
- **COD sales absent:** record actual cash collection on the Delivered COD order using an account with payment-review permission. A pending or merely delivered order is not a recorded cash collection.
- **CSRF/session error:** use the same hostname consistently, allow cookies, and refresh the page. For hosting, confirm HTTPS and PHP session storage work.
- **Old UI after update:** upload the current PHP/JS together and hard-refresh once. Current core script references include modification-time cache keys.


Launch-update handoff (December 1): the current source and deployment ZIP include synchronized name validation, a single-query catalog JOIN loader, active-section admin loaders, and scoped webhook routing. Migration `006_report_date_indexes.sql` is available through the runner but has not been applied to the live local database. Production keys/domain remain supplied by the operator. See [the exact SQL, configuration and webhook instructions](implementation-guide/DEPLOYMENT.md#december-1-launch-updates). Source-only rollback snapshots are protected under `storage/private/deployment/before-launch-updates/`.
