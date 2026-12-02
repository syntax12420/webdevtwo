> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

> Current runtime fixes are applied. Use [Applied fixes and complete replacements](APPLIED-FIXES.md). The examples below are the earlier proposal; current Admin permissions and fixed two-decimal formatting supersede them.

# Customer receipt example

The existing `payment-receipt.php` accepts uploaded GCash evidence. The existing `receipt-download.php` serves that evidence to authorized staff. Neither endpoint creates a customer receipt. Keep them in place; the new example supplies a separate customer document.

## Install locally

1. Ensure `config.local.php` contains `db_host = 127.0.0.1`, `db_port = 3307`, and `db_name = wbdv_db`, with your actual MySQL username and password. Start Apache and MySQL in XAMPP.
2. Copy `implementation-guide/snippets/receipt.php` to `C:\xampp\htdocs\webdevtwo\receipt.php`. The example's `require_once __DIR__ . '/includes/bootstrap.php'` intentionally expects the project root. Do not open the snippet directly from its example folder.
3. Open `http://localhost/webdevtwo/receipt.php`. A guest verification form appears. Account customers can use their saved order reference after signing in.
4. In the order loop in `account.php`, place this link beside each saved order. Adapt `$order` to the loop variable used there:

   ```php
   <a href="receipt.php?ref=<?= rawurlencode((string)$order['order_ref']) ?>">View receipt</a>
   ```

5. Inside `track.php`'s `if ($order)` section, add the owner link or guest verification link. A successful tracking lookup alone does not grant receipt access, because the receipt contains contact and delivery details:

   ```php
   <?php if ($isOwner): ?>
     <a href="receipt.php?ref=<?= rawurlencode((string)$order['order_ref']) ?>">View receipt</a>
   <?php elseif (empty($order['user_id'])): ?>
     <a href="receipt.php?ref=<?= rawurlencode((string)$order['order_ref']) ?>">Verify guest receipt</a>
   <?php endif; ?>
   ```

6. Staff with `orders.view` can use the same link from an admin order row. Substitute that row's variable, usually `$o`, for `$order`.
7. Click **Print / Save as PDF** to open the browser print dialog. PDF export uses the browser; no Composer library or PDF service is needed.
8. After installing the card example, a pending-card receipt automatically shows **Continue card payment** when hosted-card.js and paymongo-start.php exist at the project root. It reuses the saved order after a provider cancellation/reload. The backend rechecks authorization; the receipt never creates a second order. **Refresh payment status** reads the latest committed webhook result.

## Backend behavior

- A logged-in customer must match `orders.user_id`. A signed-in staff/admin account must have `orders.view`. Possessing a reference or changing a URL is never sufficient authorization.
- Guest access requires a POST containing a CSRF token, the exact reference, matching checkout email, and matching checkout mobile number. Only orders with an empty `user_id` can use this guest flow. Account orders require their owner session or authorized staff.
- Rate limiting runs before the order query. Wrong guest details produce one generic response. A successful verification rotates the session ID and records the exact order ID with a 30-minute expiry. It redirects to a GET without email or phone in the URL.
- Grants use `$_SESSION['receipt_order_grants'][$orderId] = time() + 1800`, matching the proposed hosted-checkout endpoint's verified guest access. Every GET rechecks the grant against the selected order. Editing the reference does not extend the grant to another order.
- Items, variants, unit prices, quantities, line amounts, subtotal, shipping fee, and total come from saved order snapshots. Later catalog changes do not change the receipt. Customer-supplied text is escaped using `e()`.
- Responses use `private, no-store` caching. Uploaded payment evidence remains protected by its existing endpoint and storage rules.
- Display formatting includes thousands separators and omits `.00` only for whole-peso amounts. Centavos remain visible: `1350.00` becomes `₱1,350`, while `1350.50` becomes `₱1,350.50`. Database values remain unchanged.

## Accurate payment labels

| Saved state | Document and payment label |
| --- | --- |
| `approved` with a matching approved payment record whose JSON metadata has boolean `provider_confirmation: true` and `livemode: true` | Order receipt; payment confirmed by processor |
| `approved` with matching provider confirmation and boolean `livemode: false` | TEST order receipt; TEST payment confirmed by processor, no real funds |
| `approved` without verified provider metadata | Order receipt; payment approved by staff, explicitly identified as an in-site review without recorded bank confirmation |
| `cod_collected` | Payment receipt; cash collected on delivery |
| `pending`, `awaiting_verification`, `cod_pending`, rejected, or failed | Order summary with the current saved payment state; no completed-payment assertion |

The current app has no real card processor. Its existing manual approval produces the staff-approved label. The processor-confirmed label becomes available only after a genuine backend integration verifies payment and records the boolean confirmation metadata. The PayMongo proposal records `provider`, `livemode`, `checkout_session_id`, and `payment_id` with this flag. Test-mode confirmations are prominently labeled TEST in the page and printed document. Never set that flag from frontend code or a success redirect.

This example provides an order document and does not claim to issue a tax invoice. It does not add tax registration numbers, tax calculations, or a separate invoice numbering system.

## Manual verification

1. Sign in as Customer A and open a reference belonging to A. Compare every item and total with the saved order. Change a current product price in the admin interface and confirm the existing receipt continues using the saved snapshot.
2. Change the reference to Customer B's order. Expect a generic unavailable response and no customer details or item data. Repeat in a signed-out session without a guest grant.
3. Try guest lookup with a correct reference/email but a wrong phone. Expect denial. Try the correct guest credentials and expect a redirect to the authorized receipt. Try this guest flow against an account-owned order and expect denial.
4. After authorizing Guest Order A, edit the URL to Guest Order B. Expect denial even if both are real guest orders. Confirm expiration after the 30-minute session grant, or shorten the example expiry temporarily in a disposable local copy to verify it faster.
5. Submit the guest form with a missing/wrong CSRF token. Expect HTTP 403. Repeat failed lookups to confirm the rate limit eventually returns HTTP 429.
6. Sign in as staff without `orders.view`; a reference alone must fail. Sign in as authorized staff and confirm access.
7. Compare documents for a pending online order, a staff-approved payment, a provider-confirmed test payment after integration, a COD-pending order, and a COD-collected order. Ensure pending/uncollected orders are not presented as paid receipts.
8. Inspect `₱1,350` and a value with centavos such as `₱1,350.50`. Confirm subtotal + shipping matches the saved total without rounding away centavos.
9. Print to PDF on desktop and check the item columns, unit prices, quantities, subtotal/shipping/total, customer details, and payment status. Buttons and lookup forms should not appear in the PDF. Test a narrow mobile viewport and a long order as well.
10. Confirm direct HTTP access to `storage/private/receipts/` remains denied and authorized staff can still view uploaded evidence through `receipt-download.php`.

The example is ready for PHP syntax checks. These browser/database scenarios require a populated local `wbdv_db`; completing a syntax check alone does not verify them.
