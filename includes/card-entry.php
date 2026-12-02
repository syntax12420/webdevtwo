<?php
declare(strict_types=1);

/** Shared checkout/receipt card UI. Card inputs deliberately have no POST names. */
function render_inline_card_entry(bool $enabled): void
{
    ?>
<div id="card-entry" class="inline-card-module" style="display:none" aria-labelledby="inline-card-heading">
  <div class="inline-card-heading">
    <div><h3 id="inline-card-heading">Card details</h3><p>Pay with your credit or debit card.</p></div>
    <span class="inline-card-network" aria-label="Visa and Mastercard">VISA / Mastercard</span>
  </div>
  <?php if (!$enabled): ?><p class="inline-card-setup" role="status">Card processing is awaiting the store's payment configuration. You can review this form; choose GCash or Cash on Delivery to place an order now.</p><?php endif; ?>
  <?php if ($enabled && local_card_test_enabled()): ?><p class="inline-card-demo" role="status">Demo mode &mdash; no real charge</p>
  <?php elseif ($enabled && (app_config()['paymongo_live'] ?? false) !== true): ?><p class="inline-card-setup" role="status"><strong>Test mode.</strong> Use PayMongo test cards only. No real funds are charged in this mode.</p><?php endif; ?>
  <p id="inline-card-security-warning" class="inline-card-setup" role="alert" hidden>Open the HTTPS version of this store to enter and process live card details.</p>
  <div class="input-group">
    <label for="cardholder">Cardholder name</label>
    <input id="cardholder" type="text" autocomplete="cc-name" maxlength="160" pattern="[\p{L}\p{M} .'\u2019\-]{2,160}" placeholder="Name as it appears on the card" aria-describedby="cardholder-error" disabled>
    <small id="cardholder-error" class="inline-card-error" aria-live="polite" hidden></small>
  </div>
  <div class="input-group">
    <label for="card-number">Card number</label>
    <input id="card-number" class="inline-card-numeric" type="text" inputmode="numeric" autocomplete="cc-number" maxlength="23" pattern="[0-9 ]{13,23}" placeholder="0000 0000 0000 0000" aria-describedby="card-number-error" disabled>
    <small id="card-number-error" class="inline-card-error" aria-live="polite" hidden></small>
  </div>
  <div class="inline-card-row">
    <div class="input-group">
      <label for="card-expiry">Expiry date</label>
      <input id="card-expiry" class="inline-card-numeric" type="text" inputmode="numeric" autocomplete="cc-exp" maxlength="7" pattern="(0[1-9]|1[0-2])\/([0-9]{2}|[0-9]{4})" placeholder="MM/YY" aria-describedby="card-expiry-error" disabled>
      <small id="card-expiry-error" class="inline-card-error" aria-live="polite" hidden></small>
    </div>
    <div class="input-group">
      <label for="card-cvv">CVV / security code</label>
      <input id="card-cvv" class="inline-card-numeric" type="password" inputmode="numeric" autocomplete="cc-csc" minlength="3" maxlength="4" pattern="[0-9]{3,4}" placeholder="CVV" aria-describedby="card-cvv-error" disabled>
      <small id="card-cvv-error" class="inline-card-error" aria-live="polite" hidden></small>
    </div>
  </div>
  <p class="inline-card-note"><?= local_card_test_enabled()?'Card details are validated in your browser and cleared after submission.':'Your card details are sent directly to PayMongo for verification. Your bank may ask you to complete an additional verification step.' ?></p>
</div>
    <?php
}
