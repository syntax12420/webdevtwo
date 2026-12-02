<?php
declare(strict_types=1);
// Copy to includes/paymongo.php. Caller loads includes/bootstrap.php first.

function wbdv_card_payload(array $order, string $baseUrl): array
{
    if (!filter_var($baseUrl, FILTER_VALIDATE_URL)
        || !in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['https', 'http'], true)) {
        throw new RuntimeException('Configure a trusted app_base_url.');
    }
    $amount = money_to_cents((string)$order['total']);
    if ($amount <= 0) throw new RuntimeException('Order total must be positive.');
    $returnUrl = rtrim($baseUrl, '/') . '/receipt.php?ref=' . rawurlencode($order['order_ref']);
    return ['data' => ['attributes' => [
        'line_items' => [[
            'name' => 'Order ' . $order['order_ref'] . ' including shipping',
            'amount' => $amount, 'currency' => 'PHP', 'quantity' => 1,
        ]],
        'payment_method_types' => ['card'],
        'success_url' => $returnUrl,
        'cancel_url' => $returnUrl,
        'reference_number' => $order['order_ref'],
        'send_email_receipt' => true,
        'pass_on_fees' => false,
    ]]];
}

function wbdv_create_card_session(array $payload, string $requestKey): array
{
    $cfg = app_config();
    $secret = (string)($cfg['paymongo_secret_key'] ?? '');
    $live = ($cfg['paymongo_live'] ?? false) === true;
    if (!str_starts_with($secret, $live ? 'sk_live_' : 'sk_test_')) {
        throw new RuntimeException('Configure the matching PayMongo secret key.');
    }
    if (!extension_loaded('curl')) throw new RuntimeException('Enable PHP curl.');
    $curl = curl_init('https://api.paymongo.com/v2/checkout_sessions');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $secret . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json', 'Accept: application/json',
            'Idempotency-Key: ' . $requestKey,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($raw === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('Payment service unavailable. Retry this saved order.');
    }
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['data'] ?? [];
    $url = $data['attributes']['checkout_url'] ?? '';
    if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
        || parse_url($url, PHP_URL_HOST) !== 'checkout.paymongo.com'
        || !is_string($data['id'] ?? null)
        || !preg_match('/\Acs_[A-Za-z0-9]+\z/', $data['id'])) {
        throw new RuntimeException('Unexpected hosted checkout response.');
    }
    return ['session_id' => $data['id'], 'checkout_url' => $url];
}

/** Verify the exact raw bytes BEFORE interpreting any payment fields. */
function wbdv_verify_card_webhook(
    string $raw, string $header, string $secret, bool $live, ?int $now = null
): array {
    if ($secret === '' || strlen($raw) > 1024 * 1024) {
        throw new RuntimeException('Invalid webhook.');
    }
    $parts = [];
    foreach (explode(',', $header) as $part) {
        $pair = explode('=', trim($part), 2);
        if (count($pair) === 2) $parts[$pair[0]] = $pair[1];
    }
    $timestamp = $parts['t'] ?? '';
    $signature = $parts[$live ? 'li' : 'te'] ?? '';
    if (!ctype_digit($timestamp) || abs(($now ?? time()) - (int)$timestamp) > 300
        || !preg_match('/\A[a-f0-9]{64}\z/i', $signature)
        || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $raw, $secret), strtolower($signature))) {
        throw new RuntimeException('Invalid webhook signature.');
    }
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    // Canonical event envelope from the Events reference.
    if (($body['data']['type'] ?? null) === 'event') {
        $event = $body['data']['attributes'] ?? [];
        $event['id'] = $body['data']['id'] ?? null;
    } else {
        // Hosted Checkout guide also documents a send.webhook envelope.
        $event = $body['data'] ?? [];
        $event['id'] = null;
    }
    if (($event['livemode'] ?? null) !== $live) {
        throw new RuntimeException('Webhook mode mismatch.');
    }
    return $event;
}

/** Called only after signature verification. All DB changes commit together. */
function wbdv_confirm_card_payment(PDO $pdo, array $event): void
{
    if (($event['type'] ?? '') !== 'checkout_session.payment.paid') return;
    $session = $event['data'] ?? [];
    $sessionId = $session['id'] ?? '';
    if (!is_string($sessionId) || !preg_match('/\Acs_[A-Za-z0-9]+\z/', $sessionId)) {
        throw new RuntimeException('Invalid session.');
    }
    $find = $pdo->prepare('SELECT order_id FROM card_checkout_sessions WHERE session_id=?');
    $find->execute([$sessionId]);
    $orderId = $find->fetchColumn();
    if (!$orderId) throw new RuntimeException('Unmapped session; retry delivery.');

    $paid = array_values(array_filter(
        $session['attributes']['payments'] ?? [],
        static fn(array $p): bool => ($p['attributes']['status'] ?? '') === 'paid'
    ));
    if (count($paid) !== 1) throw new RuntimeException('Expected one paid payment.');
    $paymentId = $paid[0]['id'] ?? '';
    $payment = $paid[0]['attributes'];
    if (!is_string($paymentId) || !preg_match('/\Apay_[A-Za-z0-9]+\z/', $paymentId)) {
        throw new RuntimeException('Invalid payment.');
    }
    $pdo->beginTransaction();
    try {
        // Consistent lock order: orders first, then checkout session.
        $query = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $query->execute([(int)$orderId]);
        $order = $query->fetch();
        $query = $pdo->prepare('SELECT * FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
        $query->execute([(int)$orderId]);
        $mapping = $query->fetch();
        if (!$order || !$mapping
            || $order['payment_method'] !== 'card'
            || $mapping['session_id'] !== $sessionId
            || ($session['attributes']['reference_number'] ?? '') !== $order['order_ref']
            || ($payment['currency'] ?? '') !== 'PHP'
            || ($payment['source']['type'] ?? '') !== 'card'
            || !is_int($payment['amount'] ?? null)
            || $payment['amount'] !== (int)$mapping['expected_amount']
            || money_to_cents((string)$order['total']) !== (int)$mapping['expected_amount']) {
            throw new RuntimeException('Payment does not match the saved order.');
        }
        if (!empty($mapping['confirmed_payment_id'])) {
            if ($mapping['confirmed_payment_id'] !== $paymentId) {
                throw new RuntimeException('Different payment already recorded.');
            }
            $pdo->commit(); // Duplicate delivery is a successful no-op.
            return;
        }
        $pdo->prepare('INSERT INTO card_webhook_payments (payment_id,event_id,order_id,session_id) VALUES (?,?,?,?)')
            ->execute([$paymentId, $event['id'] ?? null, (int)$orderId, $sessionId]);
        $safe = [
            'provider' => 'paymongo', 'provider_confirmation' => true,
            'requires_staff_review' => false, 'livemode' => $event['livemode'],
            'checkout_session_id' => $sessionId, 'payment_id' => $paymentId,
        ];
        $pdo->prepare("UPDATE orders SET payment_status='approved',updated_at=NOW() WHERE id=?")
            ->execute([(int)$orderId]);
        $query = $pdo->prepare("SELECT id FROM payment_records WHERE order_id=? AND payment_method='card' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $query->execute([(int)$orderId]);
        $recordId = $query->fetchColumn();
        if (!$recordId) throw new RuntimeException('Missing order payment record.');
        $pdo->prepare("UPDATE payment_records SET status='approved',safe_details_json=?,updated_at=NOW() WHERE id=?")
            ->execute([json_encode($safe, JSON_THROW_ON_ERROR), (int)$recordId]);
        $pdo->prepare('UPDATE card_checkout_sessions SET confirmed_payment_id=?,verified_at=NOW() WHERE order_id=?')
            ->execute([$paymentId, (int)$orderId]);
        $pdo->prepare("INSERT INTO audit_logs (actor_user_id,event_key,details_json,created_at) VALUES (NULL,'payment.provider_confirmed',?,NOW())")
            ->execute([json_encode(['order_ref'=>$order['order_ref']] + $safe, JSON_THROW_ON_ERROR)]);
        if ($order['fulfillment_status'] === 'Cancelled') {
            $order['payment_status'] = 'approved';
            ensure_refund_review($pdo, $order, null, 'Provider confirmed payment after cancellation. Review refund; no automatic transfer.');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
