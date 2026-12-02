<?php
declare(strict_types=1);

// Copy this example to the project root as receipt.php before opening it.
require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

$viewer = current_user();
$order = null;
$items = [];
$payment = null;
$error = '';
$refInput = $_POST['order_ref'] ?? $_GET['ref'] ?? '';
$reference = is_string($refInput) ? strtoupper(trim($refInput)) : '';
$emailInput = $_POST['email'] ?? '';
$email = is_string($emailInput) ? strtolower(trim($emailInput)) : '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function receipt_example_money(string $value): string {
    // Display only. Saved totals remain DECIMAL; no calculations use this text.
    $formatted = number_format((float)$value, 2, '.', ',');
    return '₱' . (str_ends_with($formatted, '.00') ? substr($formatted, 0, -3) : $formatted);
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
        error_log('WBDV receipt example could not load its records.');
    }
}

$receiptTitle = 'Order summary';
$paymentLabel = $order ? ucfirst(str_replace('_', ' ', (string)$order['payment_status'])) : '';
$testPayment = false;
if ($order) {
    $details = json_decode((string)($payment['safe_details_json'] ?? '{}'), true);
    $providerConfirmed = is_array($details)
        && ($details['provider_confirmation'] ?? false) === true
        && is_bool($details['livemode'] ?? null);
    if ($order['payment_status'] === 'approved') {
        $receiptTitle = 'Order receipt';
        if ($providerConfirmed && ($payment['status'] ?? '') === 'approved') {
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
$canContinueCard = $order && $order['payment_method'] === 'card'
    && in_array($order['payment_status'], ['pending','awaiting_verification'], true)
    && $order['fulfillment_status'] !== 'Cancelled'
    && is_file(__DIR__ . '/hosted-card.js')
    && is_file(__DIR__ . '/paymongo-start.php');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($receiptTitle) ?> - <?= e(APP_NAME) ?></title>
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
      .actions, .lookup, .alert { display: none !important; }
      .table-wrap { overflow: visible; }
      tr, .totals, .customer { break-inside: avoid; }
      thead { display: table-header-group; }
    }
  </style>
</head>
<body>
<main>
  <nav class="actions" aria-label="Receipt actions">
    <a href="account.php">My Account</a>
    <a href="track.php">Track an order</a>
    <?php if ($order): ?><button id="print-receipt" type="button">Print / Save as PDF</button><?php endif; ?>
    <?php if ($canContinueCard): ?>
      <button id="continue-card-payment" type="button"
              data-ref="<?= e($order['order_ref']) ?>"
              data-email="<?= e($order['customer_email']) ?>"
              data-phone="<?= e($order['phone']) ?>">Continue card payment</button>
    <?php endif; ?>
    <?php if ($order): ?><a href="receipt.php?ref=<?= rawurlencode($order['order_ref']) ?>">Refresh payment status</a><?php endif; ?>
  </nav>
  <p id="card-retry-result" class="actions" role="status"></p>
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
      <?php if ($testPayment): ?><p><strong>TEST MODE: This record represents a processor test payment. No real funds were transferred.</strong></p><?php endif; ?>
      <p><strong>Order:</strong> <?= e($order['order_ref']) ?><br>
        <strong>Order placed:</strong> <?= e($order['created_at']) ?><br>
        <strong>Fulfillment:</strong> <?= e($order['fulfillment_status']) ?><br>
        <strong>Payment method:</strong> <?= e(strtoupper((string)$order['payment_method'])) ?><br>
        <strong>Payment status:</strong> <?= e($paymentLabel) ?></p>
    </header>
    <section class="customer" aria-label="Customer details">
      <h2>Customer</h2>
      <p><?= e($order['customer_name']) ?><br>
        <?= e($order['customer_email']) ?><br>
        <?= e($order['phone']) ?><br>
        <?= nl2br(e($order['address'])) ?><br>
        <?= e($order['barangay']) ?>, <?= e($order['city']) ?> <?= e($order['zip_code']) ?></p>
    </section>
    <div class="table-wrap">
      <table>
        <thead><tr><th scope="col">Item</th><th scope="col" class="amount">Unit price</th><th scope="col" class="amount">Quantity</th><th scope="col" class="amount">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
          <tr>
            <td><?= e($item['product_name']) ?><?php if (!empty($item['variant_label'])): ?><small><?= e($item['variant_label']) ?></small><?php endif; ?></td>
            <td class="amount"><?= e(receipt_example_money((string)$item['unit_price'])) ?></td>
            <td class="amount"><?= (int)$item['quantity'] ?></td>
            <td class="amount"><?= e(receipt_example_money((string)$item['line_total'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="totals">
      <div><span>Subtotal</span><span><?= e(receipt_example_money((string)$order['subtotal'])) ?></span></div>
      <div><span>Shipping</span><span><?= e(receipt_example_money((string)$order['shipping_fee'])) ?></span></div>
      <div class="total"><span>Order total</span><span><?= e(receipt_example_money((string)$order['total'])) ?></span></div>
    </div>
    <?php if (!in_array($order['payment_status'], ['approved', 'cod_collected'], true)): ?>
      <p>This order summary records the order details and current payment status. Payment has not been recorded as completed.</p>
    <?php endif; ?>
  <?php endif; ?>
</main>
<?php if ($canContinueCard): ?><script src="hosted-card.js"></script><?php endif; ?>
<script>
  document.getElementById('print-receipt')?.addEventListener('click', () => window.print());
  document.getElementById('continue-card-payment')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    button.disabled = true;
    const message = document.getElementById('card-retry-result');
    try {
      message.textContent = 'Opening secure card checkout...';
      await window.wbdvStartCardPayment(
        {order_ref: button.dataset.ref},
        {email: button.dataset.email, phone: button.dataset.phone}
      );
    } catch (failure) {
      message.textContent = failure.message;
    } finally {
      button.disabled = false;
    }
  });
</script>
</body>
</html>
