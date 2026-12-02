> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

# Hosted credit card payment implementation

The current form checks card-shaped values in the browser and records a pending order. No card charge occurs. Replace that demonstration with provider-hosted checkout; card numbers and CVV then stay on the provider's page.

The example uses PayMongo Checkout API v2 and the application's existing approved payment state. It requires your own test API key, webhook secret, and publicly reachable HTTPS webhook. These cannot be generated from local MySQL settings. Use test mode while developing; a live merchant account and enabled card capability are separate requirements. See the [Hosted Checkout guide](https://docs.paymongo.com/docs/payment-channels-hosted-checkout) and [webhook setup](https://docs.paymongo.com/docs/developer-tools-webhook-setup-management).

## Install backend and frontend files

1. Complete the local configuration in README.md first. Install receipt.php using receipt-notes.md; both provider return URLs point to that page. Keep test and live environments separate.
2. Review/import snippets/paymongo.sql into the existing wbdv_db on port 3307. It only creates session-mapping and webhook-deduplication tables. Do not re-import the seed.
3. Copy these files to their destinations:

   | Example | Destination relative to the project |
   | --- | --- |
   | snippets/paymongo.php | includes/paymongo.php |
   | snippets/paymongo-start.php | paymongo-start.php |
   | snippets/paymongo-webhook.php | paymongo-webhook.php |
   | snippets/hosted-card.js | hosted-card.js |

4. Add the following entries to the returned array in your untracked config.local.php. Use the public HTTPS address through which your test instance is reachable. Store secrets server-side; never place them in JavaScript or HTML.

   ~~~php
   'app_base_url' => 'https://YOUR-TEST-HOST/webdevtwo',
   'paymongo_secret_key' => getenv('WBDV_PAYMONGO_SECRET_KEY') ?: '',
   'paymongo_webhook_secret' => getenv('WBDV_PAYMONGO_WEBHOOK_SECRET') ?: '',
   'paymongo_live' => false,
   ~~~

   Supply the test secret key (sk_test_...) and endpoint signing secret through Apache's environment or replace the two empty fallback strings in this local, untracked file. Restart Apache if its environment changed. For a host serving the app at its domain root, omit /webdevtwo from app_base_url. The API helper keeps TLS certificate verification enabled; fix a local CA configuration error in php.ini rather than disabling verification.
5. Register https://YOUR-TEST-HOST/webdevtwo/paymongo-webhook.php in the PayMongo test dashboard and subscribe to checkout_session.payment.paid. Configure the exact secret for that endpoint. A provider cannot call localhost on your PC; use an HTTPS development tunnel to Apache or deploy the test app on an accessible PHP host. Use the same hostname throughout the browser flow so the session cookie survives the return. The tunnel must not impose a browser challenge on webhook POSTs.
6. In checkout.php, replace the contents of #card-entry with an explanation such as the following. Keep the card-entry container because togglePayment() uses it. Remove the old cardholder, number, expiry, and CVV inputs. Change the card option label in includes/payment.php to Credit or debit card.

   ~~~html
   <p>You will enter your card details on PayMongo's secure checkout page.</p>
   ~~~

7. Remove validateCardLocally() from checkout-app.js. Change the final return validateCardLocally() in validForm() to return true. Remove all event listeners referencing card-number, card-expiry, and card-cvv, because those elements no longer exist.
8. In checkout.php, load the helper before the existing checkout-app.js script. Inside the existing online-payment panel add a retry button:

   ~~~html
   <script src="hosted-card.js"></script>
   <!-- Load checkout-app.js after the helper above. -->
   <button id="retry-card-payment" type="button" hidden>Open card checkout</button>
   ~~~

9. In the existing submitOrder() function, retain order creation and guest-cart cleanup. Replace its COD/online branch with the following. Do not create another order when payment startup fails:

   ~~~js
   if (activeOrder.payment_method === 'cod') {
     showOrderConfirmation('Your order was received. Payment is Cash on Delivery.');
   } else {
     showPaymentPanel();
     if (activeOrder.payment_method === 'card') {
       await window.wbdvStartCardPayment(activeOrder, collectFields());
     }
   }
   ~~~

10. In showPaymentPanel(), keep the existing GCash branch. Replace the card branch's demonstration messages with: Your order is saved. Open secure card checkout to pay; payment remains pending until the processor confirms it. Keep its QR/receipt-upload elements hidden for card. At the end of the function set:

    ~~~js
    $('retry-card-payment').hidden = activeOrder.payment_method !== 'card';
    ~~~

    Replace the card-specific payment-result-message and title text too so no remaining label says that staff will approve card payments. Keep the retry button visible on startup failure. Add this listener inside the existing closure:

    ~~~js
    $('retry-card-payment').addEventListener('click', async event => {
      const button = event.currentTarget;
      if (!activeOrder || activeOrder.payment_method !== 'card') return;
      button.disabled = true;
      try {
        await window.wbdvStartCardPayment(activeOrder, collectFields());
      } catch (failure) {
        error(failure.message);
      } finally {
        button.disabled = false;
      }
    });
    ~~~

    The initial submit and retry use the same persisted order/session. The supplied receipt page also provides Continue card payment for authorized pending card orders once these backend/helper files are installed. This supports the provider cancellation return and browser reload without creating another order. Guest grants expire after 30 minutes; the receipt form verifies the guest details again when required.

## Prevent manual overrides

11. In api.php's checkout_create, adjust the initial metadata:

    ~~~php
    $safeDetails = json_encode([
        'requires_staff_review' => $fields['payment_method'] === 'gcash',
        'provider_confirmation' => false,
        'payment_method' => $fields['payment_method'],
        'provider' => $fields['payment_method'] === 'card' ? 'paymongo' : null,
    ], JSON_UNESCAPED_SLASHES);
    ~~~

12. In both admin.php actions payment_review and payment_rejection_action, immediately after loading/locking $o, reject card orders:

    ~~~php
    if ($o && $o['payment_method'] === 'card') {
        throw new RuntimeException(
            'Card payments are managed by the processor. Reconcile the provider session.'
        );
    }
    ~~~

    Hide approve/reject/retry/COD-conversion controls for card in the corresponding admin HTML. Enforce this on the server even if controls are hidden. This blocks uncharged manual approval and switching an open provider payment to COD. Review existing demonstration card orders separately; do not classify old manual approvals as processor-confirmed.
13. Keep the existing payment_complete action disabled. The success/cancel return page reads saved state only. A redirect, JavaScript click, receipt upload, or URL parameter must not set payment to approved.

## Confirmation and operational behavior

The backend charges the saved orders.total in integer centavos, including shipping. It persists an immutable request and a single provider session per order. Retries reuse the same idempotency key, following [PayMongo's idempotency rules](https://docs.paymongo.com/reference/idempotent-requests). After an uncertain creation failure older than 23 hours, the example stops for reconciliation because provider idempotency retention is 24 hours.

The webhook verifies a fresh raw-body HMAC with Paymongo-Signature, checks test/live mode, session mapping, reference, card source, PHP currency, and exact amount. It locks the order and mapping, deduplicates by unique payment ID, updates the existing payment record, writes an audit record, and commits together. A duplicate delivery is a successful no-op. [The signature reference](https://docs.paymongo.com/docs/developer-tools-webhook-setup-management) defines the signed timestamp/body and separate te/li fields.

Verified payments remain approved for compatibility with fulfillment, refunds, and reports. Their payment_records.safe_details_json contains provider_confirmation: true, livemode, provider, session ID, and payment ID. Test-mode receipts clearly state that no real funds were transferred. card_checkout_sessions.verified_at supplies the confirmation time for turnaround estimates.

The example does not automatically replace expired sessions, issue refunds, or release abandoned reservations. Add these operations only with provider reconciliation: confirm an old session is expired before creating a replacement; an expiry operation may refuse a paid/in-progress payment. On cancellation, attempt provider expiry as part of the operational workflow. A verified late payment preserves Cancelled and creates the app's refund-review record, since cancellation already restored stock. It never automatically ships or transfers a refund.

Monitor provider delivery logs and reconcile database failures/unmapped sessions. A transient 500 asks the provider to retry; repeatedly failing endpoints need attention before retries are exhausted. Do not log raw card/billing payloads or API secrets.

## Verify

1. Run verify-examples.php and syntax checks from the main guide.
2. Use the provider's test payment flow. Confirm the stored total equals the charged total and that the order stays pending until a signed webhook is committed.
3. Send a forged signature, modified body, wrong currency/amount, wrong mode, and unrelated session in a disposable test environment. None may approve an order.
4. Redeliver the same valid event and open the same order in two tabs. Confirm one paid record, no duplicate confirmation, and the same checkout session.
5. Cancel during payment startup and confirm no newly returned payable link for the cancelled order. Test a valid late-paid event and confirm the order stays cancelled with a refund review.
6. Attempt direct admin approval and COD conversion of card orders; expect denial. Verify GCash review and COD remain functional.
7. Follow the success URL directly without paying; it must show a pending summary. Confirm test payments print TEST on receipts.

Local helper tests do not verify an external charge, webhook delivery, expired-session recovery, or browser integration. Complete these sandbox scenarios with your account before enabling live keys.
