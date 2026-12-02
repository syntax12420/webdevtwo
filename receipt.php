<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/turnaround.php';
require_once __DIR__ . '/includes/paymongo.php';
require_once __DIR__ . '/includes/paymongo-inline.php';
require_once __DIR__ . '/includes/card-entry.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

$viewer = current_user();
$order = null;
$items = [];
$payment = null;
$canViewCustomer = false;
$error = '';
$refInput = $_POST['order_ref'] ?? $_GET['ref'] ?? '';
$reference = is_string($refInput) ? strtoupper(trim($refInput)) : '';
$emailInput = $_POST['email'] ?? '';
$email = is_string($emailInput) ? strtolower(trim($emailInput)) : '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function receipt_money(string|int|float $value): string {
    // Display only. Saved totals remain DECIMAL; no calculations use this text.
    return "\u{20B1}" . number_format((float)$value, 2, '.', ',');
}

try {
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        throw new RuntimeException('Unsupported request method.');
    }

    if ($method === 'POST') {
        require_csrf();
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        // Both limits execute before looking up an order. rate_limit() hashes
        // these identities internally using the application's secret key.
        if (!rate_limit('receipt-lookup-ip', $ip, 20, 900)
            || !rate_limit('receipt-lookup-order', $reference . '|' . $ip, 6, 900)) {
            http_response_code(429);
            throw new RuntimeException('Too many receipt lookups. Try again later.');
        }
        $phoneInput = $_POST['phone'] ?? '';
        $phone = is_string($phoneInput) ? trim($phoneInput) : '';
        if (!preg_match('/^[A-Z0-9-]{6,48}$/D', $reference)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 254
            || !preg_match('/^09[0-9]{9}$/D', $phone)) {
            http_response_code(422);
            throw new RuntimeException('Enter the order reference, checkout email, and 11-digit checkout mobile number.');
        }
        $lookup = db()->prepare('SELECT id,user_id,customer_email,phone FROM orders WHERE order_ref=? LIMIT 1');
        $lookup->execute([$reference]);
        $candidate = $lookup->fetch();
        $savedPhone = preg_replace('/\D+/', '', (string)($candidate['phone'] ?? '')) ?? '';
        // This form serves guest orders only. Account orders use their owner
        // session, or authorized staff access, below.
        if (!$candidate || !empty($candidate['user_id'])
            || strtolower((string)$candidate['customer_email']) !== $email
            || $savedPhone === '' || !hash_equals($savedPhone, $phone)) {
            http_response_code(404);
            throw new RuntimeException('The receipt could not be verified with those details. For account orders, sign in as the order owner.');
        }
        session_regenerate_id(true);
        if (!is_array($_SESSION['receipt_order_grants'] ?? null)) {
            $_SESSION['receipt_order_grants'] = [];
        }
        $_SESSION['receipt_order_grants'][(int)$candidate['id']] = time() + 1800;
        header('Location: receipt.php?ref=' . rawurlencode($reference), true, 303);
        exit;
    }

    if ($reference !== '') {
        if (!preg_match('/^[A-Z0-9-]{6,48}$/D', $reference)) {
            http_response_code(404);
            throw new RuntimeException('Receipt unavailable.');
        }
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (!rate_limit('receipt-view-ip', $ip, 60, 900)) {
            http_response_code(429);
            throw new RuntimeException('Too many receipt lookups. Try again later.');
        }
        $lookup = db()->prepare('SELECT * FROM orders WHERE order_ref=? LIMIT 1');
        $lookup->execute([$reference]);
        $candidate = $lookup->fetch();
        $ownsOrder = $viewer && ($viewer['role'] ?? '') === 'customer'
            && $candidate && !empty($candidate['user_id'])
            && (int)$candidate['user_id'] === (int)$viewer['id'];
        $staffCanView = $viewer && ($viewer['role'] ?? '') !== 'customer'
            && has_permission('orders.view', $viewer);
        $grants = $_SESSION['receipt_order_grants'] ?? null;
        $verifiedGuest = $candidate && empty($candidate['user_id']) && is_array($grants)
            && (int)($grants[(int)$candidate['id']] ?? 0) > time();
        if (!$candidate || (!$ownsOrder && !$staffCanView && !$verifiedGuest)) {
            http_response_code(404);
            throw new RuntimeException('Receipt unavailable. Sign in as the order owner or verify a guest order below.');
        }
        $order = $candidate;
        $canViewCustomer = (bool)($ownsOrder || $verifiedGuest
            || ($viewer && has_permission('customers.view', $viewer)));
        $lineQuery = db()->prepare('SELECT product_name,variant_label,unit_price,quantity,line_total FROM order_items WHERE order_id=? ORDER BY id');
        $lineQuery->execute([(int)$order['id']]);
        $items = $lineQuery->fetchAll();
        $paymentQuery = db()->prepare('SELECT status,safe_details_json FROM payment_records WHERE order_id=? ORDER BY id DESC LIMIT 1');
        $paymentQuery->execute([(int)$order['id']]);
        $payment = $paymentQuery->fetch() ?: null;
        log_audit('receipt.viewed', !empty($order['user_id']) ? (int)$order['user_id'] : null, ['order_ref' => $order['order_ref']]);
    }
} catch (Throwable $exception) {
    if ($exception instanceof RuntimeException && !($exception instanceof PDOException)) {
        $error = $exception->getMessage();
    } else {
        http_response_code(500);
        $order = null;
        $items = [];
        $error = 'The receipt is temporarily unavailable. Check the database setup.';
        error_log('WBDV receipt could not load its records.');
    }
}

$receiptTitle = 'Order summary';
$paymentLabel = $order ? ucfirst(str_replace('_', ' ', (string)$order['payment_status'])) : '';
$testPayment = false;
$localSimulation = false;
if ($order) {
    $details = json_decode((string)($payment['safe_details_json'] ?? '{}'), true);
    $providerConfirmed = is_array($details)
        && ($details['provider'] ?? '') === 'paymongo'
        && ($details['provider_confirmation'] ?? false) === true
        && is_bool($details['livemode'] ?? null);
    if ($order['payment_status'] === 'approved') {
        $receiptTitle = 'Order receipt';
        if (local_card_simulation_metadata($details) && ($payment['status'] ?? '') === 'approved') {
            $localSimulation=true;$testPayment=true;
            $receiptTitle='Order receipt';
            $paymentLabel='Payment Approved';
        } elseif ($providerConfirmed && ($payment['status'] ?? '') === 'approved') {
            $testPayment = ($details['livemode'] ?? null) === false;
            $receiptTitle = $testPayment ? 'TEST order receipt' : 'Order receipt';
            $paymentLabel = $testPayment
                ? 'TEST payment confirmed by processor — no real funds'
                : 'Payment confirmed by processor';
        } else {
            $paymentLabel = 'Payment approved by staff (in-site review; no bank confirmation recorded)';
        }
    } elseif ($order['payment_status'] === 'cod_collected') {
        $receiptTitle = 'Payment receipt';
        $paymentLabel = 'Cash collected on delivery';
    }
}
$autoPrint = $order !== null && (($_GET['print'] ?? null) === '1');
$pendingCard = $order && wbdv_card_order_payable($order);
$showInlineCard = false;
$canContinueCard = false;
if ($pendingCard && ($ownsOrder || $verifiedGuest)) {
    // Preserve existing hosted attempts; a saved order can never start both flows.
    $hostedAttempt = db()->prepare('SELECT order_id FROM card_checkout_sessions WHERE order_id=?');
    $hostedAttempt->execute([(int)$order['id']]);
    $showInlineCard = !$hostedAttempt->fetchColumn();
    $canContinueCard = $showInlineCard ? inline_card_payments_enabled() : card_payments_enabled();
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($receiptTitle) ?> - <?= e(APP_NAME) ?></title>
  <?php if ($showInlineCard): ?><link rel="stylesheet" href="inline-card.css?v=<?= (int)filemtime(__DIR__ . '/inline-card.css') ?>"><?php endif; ?>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; padding: 1.5rem; color: #15344a; background: #edf5f8; font: 1rem/1.55 Arial, sans-serif; }
    main { max-width: 56rem; margin: auto; padding: 2rem; background: #fff; border: 1px solid #c3d4de; border-radius: .75rem; }
    h1 { margin-top: 0; }
    a { color: #075a87; }
    .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; margin-bottom: 1.5rem; }
    button { padding: .7rem 1rem; background: #075a87; color: #fff; border: 0; border-radius: .35rem; font: inherit; cursor: pointer; }
    form { display: grid; gap: .65rem; max-width: 32rem; }
    input { padding: .65rem; border: 1px solid #7894a6; border-radius: .3rem; font: inherit; }
    .alert { padding: 1rem; border: 1px solid #b44343; color: #7b2020; }
    .customer { overflow-wrap: anywhere; }
    .receipt-demo-note { color: #526c7a; font-size: .82rem; }
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: .65rem .4rem; text-align: left; border-bottom: 1px solid #c3d4de; vertical-align: top; }
    .amount { text-align: right; white-space: nowrap; }
    .totals { max-width: 25rem; margin: 1.5rem 0 0 auto; }
    .totals div { display: flex; justify-content: space-between; gap: 1.5rem; padding: .35rem 0; }
    .total { border-top: 2px solid #15344a; font-weight: bold; }
    small { display: block; font-size: .875rem; }
    @media (max-width: 600px) { body { padding: .5rem; } main { padding: 1rem; } }
    @media print {
      @page { size: A4; margin: 12mm; }
      body { padding: 0; color: #000; background: #fff; }
      main { max-width: none; padding: 0; border: 0; }
      .actions, .lookup, .alert, .receipt-inline-card { display: none !important; }
      .table-wrap { overflow: visible; }
      tr, .totals, .customer { break-inside: avoid; }
      thead { display: table-header-group; }
    }
  </style>
<?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head>
<body class="customer-experience">
<main class="receipt-sheet">
  <nav class="actions" aria-label="Receipt actions">
    <a href="account.php">My Account</a>
    <a href="track.php">Track an order</a>
    <?php if ($order): ?><button id="print-receipt" type="button">Print / Save as PDF</button><?php endif; ?>
    <?php if ($order && $order['fulfillment_status'] === 'Delivered'): ?><a class="download-invoice-button" href="invoice.php?ref=<?= rawurlencode($order['order_ref']) ?>">Download PDF Invoice</a><?php endif; ?>
    <?php if ($canContinueCard && !$showInlineCard): ?><button id="continue-card-payment" type="button" data-order-ref="<?= e($order['order_ref']) ?>">Continue card payment</button><?php endif; ?>
    <?php if ($order): ?><a href="receipt.php?ref=<?= rawurlencode($order['order_ref']) ?>">Refresh payment status</a><?php endif; ?>
  </nav>
  <p id="card-payment-message" class="actions" role="status"><?php if ($pendingCard && !$canContinueCard): ?>Card checkout is currently unavailable. Contact the store to arrange payment.<?php endif; ?></p>
  <?php if ($showInlineCard): ?>
  <section class="receipt-inline-card" aria-label="Continue saved card payment">
    <h2>Complete card payment</h2>
    <p>Payment applies to this saved order. Check its status before retrying a payment whose result is still pending.</p>
    <form id="receipt-inline-card-form" novalidate>
      <?php render_inline_card_entry($canContinueCard); ?>
      <div class="inline-card-actions">
        <button id="receipt-pay-card" type="submit" <?=$canContinueCard?'':'disabled'?>>Complete payment</button>
        <button id="receipt-check-card" type="button" <?=$canContinueCard?'':'disabled'?>>Check payment status</button>
      </div>
      <p id="receipt-card-result" role="status"></p>
    </form>
  </section>
  <?php endif; ?>
  <?php if ($error !== ''): ?><p class="alert" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if (!$order): ?>
    <section class="lookup">
      <h1>Find your receipt</h1>
      <p>For an account order, <a href="login.php?next=account.php">sign in</a> and open the receipt from My Account.</p>
      <p>For a guest order, verify the details used at checkout.</p>
      <form method="post" action="receipt.php">
        <?= csrf_field() ?>
        <label for="order-ref">Order reference</label>
        <input id="order-ref" name="order_ref" required maxlength="48" value="<?= e($reference) ?>">
        <label for="receipt-email">Checkout email</label>
        <input id="receipt-email" name="email" type="email" autocomplete="email" maxlength="254" required value="<?= e($email) ?>">
        <label for="receipt-phone">Checkout mobile number</label>
        <input id="receipt-phone" name="phone" type="tel" autocomplete="tel" inputmode="numeric" pattern="09[0-9]{9}" maxlength="11" placeholder="09XXXXXXXXX" required>
        <button type="submit">View guest receipt</button>
      </form>
    </section>
  <?php else: ?>
    <header>
      <p><?= e(APP_NAME) ?></p>
      <h1><?= e($receiptTitle) ?></h1>
      <?php if ($localSimulation): ?><p class="receipt-demo-note">Demo mode &mdash; no real charge</p>
      <?php elseif ($testPayment): ?><p><strong>TEST MODE: This record represents a processor test payment. No real funds were transferred.</strong></p><?php endif; ?>
      <p><strong>Order:</strong> <?= e($order['order_ref']) ?><br>
        <strong>Order placed:</strong> <?= e($order['created_at']) ?><br>
        <?= e(order_turnaround_text($order)) ?><br>
        <strong>Fulfillment:</strong> <?= e($order['fulfillment_status']) ?><br>
        <strong>Payment method:</strong> <?= e($order['payment_method']==='card'?'Credit/Debit Card':strtoupper((string)$order['payment_method'])) ?><br>
        <strong>Payment status:</strong> <?= e($paymentLabel) ?></p>
    </header>
    <?php if ($canViewCustomer): ?>
    <section class="customer" aria-label="Customer details">
      <h2>Customer</h2>
      <p><?= e($order['customer_name']) ?><br>
        <?= e($order['customer_email']) ?><br>
        <?= e($order['phone']) ?><br>
        <?= nl2br(e($order['address'])) ?><br>
        <?= e($order['barangay']) ?>, <?= e($order['city']) ?> <?= e($order['zip_code']) ?></p>
    </section>
    <?php else: ?>
      <p>Customer details are restricted.</p>
    <?php endif; ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th scope="col">Item</th><th scope="col" class="amount">Unit price</th><th scope="col" class="amount">Quantity</th><th scope="col" class="amount">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
          <tr>
            <td><?= e($item['product_name']) ?><?php if (!empty($item['variant_label'])): ?><small><?= e($item['variant_label']) ?></small><?php endif; ?></td>
            <td class="amount"><?= e(receipt_money((string)$item['unit_price'])) ?></td>
            <td class="amount"><?= (int)$item['quantity'] ?></td>
            <td class="amount"><?= e(receipt_money((string)$item['line_total'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="totals">
      <div><span>Subtotal</span><span><?= e(receipt_money($order['subtotal'])) ?></span></div>
      <div><span>Shipping</span><span><?= e(receipt_money($order['shipping_fee'])) ?></span></div>
      <div class="total"><span>Order total</span><span><?= e(receipt_money($order['total'])) ?></span></div>
    </div>
    <?php if (!in_array($order['payment_status'], ['approved', 'cod_collected'], true)): ?>
      <p>This order summary records the order details and current payment status. Payment has not been recorded as completed.</p>
    <?php endif; ?>
  <?php endif; ?>
</main>
<?php if ($canContinueCard && !$showInlineCard): ?><script src="hosted-card.js?v=<?= rawurlencode((string)filemtime(__DIR__ . '/hosted-card.js')) ?>"></script><?php endif; ?>
<?php if ($showInlineCard): ?>
<script>window.WBDV_INLINE_CARD=<?=json_encode(['enabled'=>$canContinueCard,'publicKey'=>inline_card_config_valid(app_config()) ? (string)app_config()['paymongo_public_key'] : '', 'livemode'=>(app_config()['paymongo_live']??false)===true,'localTest'=>local_card_test_enabled(),'confirmationMode'=>(string)(app_config()['paymongo_confirmation_mode']??'webhook')], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script>
<script src="inline-card.js?v=<?= (int)filemtime(__DIR__ . '/inline-card.js') ?>"></script>
<script>
(() => {
  const order=<?=json_encode(['order_ref'=>$order['order_ref']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
  const form=document.getElementById('receipt-inline-card-form');
  const pay=document.getElementById('receipt-pay-card');
  const check=document.getElementById('receipt-check-card');
  const result=document.getElementById('receipt-card-result');
  const enabled=window.WBDV_INLINE_CARD.enabled===true;
  window.InlineCard.setSelected(true);
  async function run(statusOnly) {
    if(!enabled || window.InlineCard.busy)return;
    pay.disabled=true;check.disabled=true;
    result.textContent=statusOnly?'Checking the saved payment status...':'Processing card payment...';
    let canRetry=false;
    try {
      const outcome=statusOnly ? await window.InlineCard.checkStatus(order) : await window.InlineCard.start(order);
      result.textContent=outcome.message;
      canRetry=outcome.retry===true;
      if(outcome.status==='confirmed') {
        form.dataset.confirmed='1';window.InlineCard.clearSensitive();
        if(window.WBDV_INLINE_CARD.confirmationMode==='api'){
          window.location.replace(window.location.href);return;
        }
        const refresh=document.createElement('a');
        refresh.href=window.location.href;refresh.textContent=' Refresh this receipt';
        result.appendChild(refresh);
      }
    } catch(error) {
      result.textContent=error.message;
      // Explicit status lookup is required after an uncertain payment request.
      canRetry=statusOnly;
    } finally {
      pay.disabled=!canRetry;
      check.disabled=form.dataset.confirmed==='1';
    }
  }
  form.addEventListener('submit',event=>{event.preventDefault();if(window.InlineCard.validate())run(false);});
  check.addEventListener('click',()=>run(true));
  if(enabled&&window.WBDV_INLINE_CARD.confirmationMode==='api')run(true);
})();
</script>
<?php endif; ?>
<script>
  document.getElementById('print-receipt')?.addEventListener('click', () => window.print());
  document.getElementById('continue-card-payment')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    const message = document.getElementById('card-payment-message');
    button.disabled = true;
    message.textContent = 'Opening secure card checkout...';
    try {
      await window.wbdvStartCardPayment({order_ref:button.dataset.orderRef});
    } catch (error) {
      message.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  });
  <?php if ($autoPrint): ?>
  window.addEventListener('load', () => window.print(), { once: true });
  <?php endif; ?>
</script>
</body>
</html>


