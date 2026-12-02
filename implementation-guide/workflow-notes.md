> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

> Current runtime fixes are applied. Use [Applied fixes and complete replacements](APPLIED-FIXES.md). The examples below are the earlier proposal; current Admin permissions and fixed two-decimal formatting supersede them.

# Input validation and turnaround implementation

These are proposal snippets. No running application files or database rows were changed. Paths below are relative to `C:\xampp\htdocs\webdevtwo`.

## 1. Input validation

The handwritten "no symbols" note is interpreted as a rule for person names. Apply field-specific rules elsewhere: email requires `@`, addresses may contain punctuation and digits, and passwords should allow symbols. The strict name rule accepts Unicode names such as `Peña` and `José`, but rejects `Anne-Marie` and `O'Neil`. Relax the rule if legitimate name punctuation is permitted.

1. Copy `snippets/validation.php` to `includes/name-validation.php`. Its function names are new and do not replace the existing phone/ZIP helpers in `includes/validation.php`.
2. Add this near the existing `require_once` statements in both `api.php` and `signup.php`:

   ```php
   require_once __DIR__ . '/includes/name-validation.php';
   ```

3. In `api.php`, inside `validate_order_fields()`, replace the one-line loop which casts each value to a string with this block. Rejecting structured values prevents accidental `Array` strings and warnings:

   ```php
   try {
       foreach (['first_name','last_name','email','phone','address','barangay','city','zip','payment_method'] as $key) {
           $fields[$key] = wbdv_text_field($data, $key);
       }
   } catch (RuntimeException $invalidField) {
       return [[], ['Checkout fields must contain text, not arrays or objects.']];
   }
   ```

4. Replace the first-name, last-name, and combined-name checks with these checks. Unicode character counts match the meaning of the database's `VARCHAR(160)` limit more closely than the current byte counts:

   ```php
   if (!wbdv_name_is_valid($fields['first_name'], 80)) {
       $errors[] = 'First name must contain letters and spaces only (maximum 80 characters).';
   }
   if (!wbdv_name_is_valid($fields['last_name'], 80)) {
       $errors[] = 'Last name must contain letters and spaces only (maximum 80 characters).';
   }
   if (wbdv_text_length($fields['first_name'] . ' ' . $fields['last_name']) > 160) {
       $errors[] = 'Your combined name must be 160 characters or fewer.';
   }
   ```

5. Replace the email check in the same function with a bounded check:

   ```php
   if (strlen($fields['email']) > 254 || !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
       $errors[] = 'Enter a valid email address (maximum 254 characters).';
   }
   ```

   Retain the existing phone (`09` plus nine digits), ZIP (four digits), supported city/barangay, address, payment-method, server-calculated price, inventory, and CSRF checks. Apply strict parsing to booleans and item quantities separately; do not trust a browser-only validation result.

6. In `signup.php`, replace the first name-error condition (`strlen($name) < 2 || strlen($name) > 160`) with `!wbdv_name_is_valid($name, 160, 2)` and change its message to `Enter your full name using letters and spaces only (2 to 160 characters).` The helper rejects invalid UTF-8 and names containing digits or punctuation. Before the existing `$name` assignment, reject structured name values without throwing outside this page's existing `try` block:

   ```php
   if (isset($_POST['full_name']) && !is_string($_POST['full_name'])) {
       http_response_code(422);
       exit('Full name must be text.');
   }
   ```

   Keep the existing password validation, hashing, CSRF, email uniqueness, and throttling.

7. Copy `snippets/name-validation.js` to root `name-validation.js`. Add `<script src="name-validation.js" defer></script>` to the heads of `checkout.php` and `signup.php`. It enhances the existing `first-name`, `last-name`, and `full_name` inputs. Existing `reportValidity()` in `checkout-app.js` respects the new custom validity errors. Server checks still apply when JavaScript is disabled. Use the same backend name helper for staff creation/profile changes if the name policy is intended to apply there.
8. Verify accepted names (`Juan`, `Maria Clara`, `Peña`) and rejected names (`Juan123`, `<script>`, `***`). Submit an invalid checkout request directly to confirm HTTP 422; browser tests alone do not verify the backend. Confirm symbols still work in passwords and address fields.

## 2. Turnaround time

Current behavior: `includes/bootstrap.php::advance_order_statuses()` turns Shipped into In Transit after a default 60 seconds, then into Delivered after 120 seconds when a relevant page is accessed. `admin.php` exposes these delays in the settings tab. This demonstrates workflow progression; elapsed time is not evidence of real delivery.

1. Decide what the customer-facing window measures. The snippet assumes **3-5 business days, Monday-Friday, with no public-holiday calendar**. This is an example policy, not a courier commitment. For COD, start at order placement. For prepaid orders, start at an actual confirmed-payment timestamp. State the policy before checkout and on tracking.
2. Copy `snippets/turnaround.php` to `includes/turnaround.php`, then require it near the top of `track.php`:

   ```php
   require_once __DIR__ . '/includes/turnaround.php';
   ```

3. After the existing authorized order lookup has loaded `$order`, calculate an estimate. The following works with existing tables and with the current site's staff payment-review workflow. It is only an estimate; staff review is not external provider verification. Place it before the closing `try` in `track.php`, so database failures reach the existing handler:

   ```php
   $deliveryEstimate = null;
   if ($order && !in_array($order['fulfillment_status'], ['Cancelled', 'Delivered'], true)) {
       $anchor = $order['payment_method'] === 'cod' ? $order['created_at'] : null;
       if ($order['payment_method'] === 'card' && $order['payment_status'] === 'approved') {
           // Use this branch AFTER installing the card example's SQL tables.
           $confirmed = $pdo->prepare(
               'SELECT verified_at FROM card_checkout_sessions WHERE order_id=?'
           );
           $confirmed->execute([(int)$order['id']]);
           $anchor = $confirmed->fetchColumn() ?: null;
       } elseif ($order['payment_method'] !== 'cod' && $order['payment_status'] === 'approved') {
           $confirmed = $pdo->prepare(
               "SELECT MIN(created_at) FROM payment_review_events WHERE order_id=? AND to_status='approved'"
           );
           $confirmed->execute([(int)$order['id']]);
           $anchor = $confirmed->fetchColumn() ?: null;
       }
       if ($anchor !== null) {
           $deliveryEstimate = wbdv_delivery_estimate((string)$anchor, 3, 5);
       }
   }
   ```

   Initialize `$deliveryEstimate = null;` near the other initial variables too, so it exists even if lookup throws. The card-specific branch requires the optional payment SQL tables; omit that branch when installing turnaround before card integration, allowing the staff-review branch to handle prepaid orders. The card webhook records `card_checkout_sessions.verified_at`, not a staff review event. Old approved orders without a saved event should display that an estimate is unavailable rather than inventing a payment date.

4. Inside the existing `if ($order)` HTML block, add:

   ```php
   <?php if ($deliveryEstimate): ?>
       <p>Estimated delivery:
           <?= e($deliveryEstimate['earliest']->format('M j, Y')) ?>
           to <?= e($deliveryEstimate['latest']->format('M j, Y')) ?>.
           Weekdays only; holidays and courier delays may affect this estimate.
       </p>
   <?php elseif (!in_array($order['fulfillment_status'], ['Cancelled', 'Delivered'], true)): ?>
       <p>Delivery estimate available after payment confirmation is recorded.</p>
   <?php endif; ?>
   ```

   For JavaScript rendering, return `earliest` and `latest` formatted as `Y-m-d` in the authorized API response, and assign a human-readable message with `textContent`. Do not expose an order by reference alone.

5. Show the policy before ordering, for example after `checkout.php`'s delivery-area introduction: `<p>Estimated delivery: 3-5 business days after order placement for COD, or payment confirmation for prepaid orders. Weekends excluded; holidays and courier delays may affect delivery.</p>`
6. For a stable promised window, add nullable `estimated_delivery_start DATE`, `estimated_delivery_end DATE`, and `turnaround_policy_version VARCHAR(40)` columns in a reviewed migration. Persist the range transactionally when an order becomes eligible. Backfill existing eligible orders using known timestamps only. The helper above calculates a display estimate without a migration; changing its policy changes calculated estimates for existing orders.
7. Confirm timestamp conventions. Current schema uses `DATETIME` and `NOW()` without setting a connection timezone. This helper interprets raw timestamps as Manila time. If the database stores UTC, construct `new DateTimeImmutable($timestamp, new DateTimeZone('UTC'))` and pass that object. Set PHP and MySQL timezone behavior consistently before recording new events; do not reinterpret existing dates blindly.
8. Before real operation, replace timer-based delivery with authorized staff or verified courier events. Search all calls with `rg -n "advance_order_statuses" -g "*.php"` before disabling the timer helper. Update `includes/order_workflow.php::transition_order_in_transaction()` as well: its current transition map explicitly leaves `Shipped` and `In Transit` with no manual next status. Add `Shipped => ['In Transit']` and `In Transit => ['Delivered']` only with corresponding server permission checks, staff controls or verified courier event handlers, transaction locks, history insertion, audit logging, and customer notifications. Preserve courier details required when first marking Shipped.
9. Measure actual turnaround from saved events, not from the estimate. This read-only query reports placement-to-delivery elapsed minutes; divide by 1440 for elapsed calendar days. Exclude demonstration orders when assessing business performance:

   ```sql
   SELECT o.order_ref, o.created_at,
          MIN(CASE WHEN h.status='Shipped' THEN h.occurred_at END) AS shipped_at,
          MIN(CASE WHEN h.status='Delivered' THEN h.occurred_at END) AS delivered_at,
          TIMESTAMPDIFF(MINUTE, o.created_at,
              MIN(CASE WHEN h.status='Delivered' THEN h.occurred_at END)) AS turnaround_minutes
   FROM orders o
   LEFT JOIN order_status_history h ON h.order_id=o.id
   WHERE o.fulfillment_status<>'Cancelled'
   GROUP BY o.id,o.order_ref,o.created_at;
   ```

10. Verify a Friday anchor: three business days later is Wednesday; five is Friday. A Saturday anchor also reaches Wednesday/Friday. Verify pending online payment has no dated promise, cancellation/delivery suppress the estimate, custom ranges work, and invalid reversed ranges throw. Test real tracking transitions separately from date arithmetic.
