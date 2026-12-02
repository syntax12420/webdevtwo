# WBDV 1.5 — Follow-Up UI Testing Report

## Passed checks

- PHP syntax: all **34 PHP files** passed `php -l` after the edits.
- JavaScript syntax: all **5 standalone JavaScript files** passed `node --check`; the inline review JavaScript extracted from `account.php` also passed.
- CSS structural scan: all **9 root CSS files** had balanced braces, brackets, parentheses, strings and comments. This is a structural scan, not a full CSS standards validator.
- Source assertions passed for the radio-star rating, selected-radio JSON payload, unchanged review API/CSRF header, dedicated tracking CTA, removal of account/order-link navigation, HTTP 410 retired endpoint, phone verification for guest returns, removal of the About navigation duplicate, order-panel controls, table styling, checkbox sizing, and typed/rounded checkout card fields.
- The application PHP source contains no guest-order association update (`UPDATE orders SET user_id=...`). The schema and migration SQL files were checked byte-for-byte against the source archive and remain unchanged.
- PHP built-in-server smoke requests returned HTTP 200 for `/`, `/index.php`, `/pages.php`, `/track.php`, and `/checkout.php`; `/order-link.php` returned HTTP 410 with the retired-feature message.

## Not verified end to end

- PDO is present, but `PDO::getAvailableDrivers()` is empty; MySQL/PDO persistence and transaction workflows cannot be tested in this environment. A direct API request that touched the database returned HTTP 500 due to the unavailable PDO driver and is **not** counted as a passed test.
- Headless Chromium was available but timed out after 12 seconds during startup (DBus/service errors); no screenshot-based or real-browser viewport tests were completed.
- Successful/failed star review submissions, CSRF behavior against the running database, guest cancellation and return/refund submissions, staff permission updates, payment-review actions and shipment state handling need verification in XAMPP with MySQL configured.
- Responsive visual checks at 360–390px, 430px, 768px, 1024px and 1440px remain outstanding.

## Recommended local regression pass

1. Import/configure the project's existing `wbdv_db` in XAMPP using the documented setup; do not apply a new migration for this UI update.
2. Sign in as a customer with a delivered order. Test all five ratings, keyboard arrows, hover preview, invalid submission, duplicate review protection, and successful save.
3. Confirm each account tracking CTA preserves its order reference and checkout email.
4. Attempt GET and POST requests to `order-link.php`; both should return 410 and leave database rows untouched. Confirm guest orders remain unassociated after account registration/sign-in.
5. Test guest order tracking/cancellation and a shipped guest return/refund request using reference, checkout email, and phone. Confirm the resulting ticket/refund entry has no customer account association and that the provided ticket reference opens the existing ticket portal.
6. Test staff permission checkboxes and each order action with authorized and unauthorized staff roles. Confirm server-side outcomes/CSRF checks remain authoritative.
7. Inspect checkout card fields and the account/admin pages at the viewports listed above, checking focus indicators, no page-wide overflow, and `prefers-reduced-motion` behavior.
