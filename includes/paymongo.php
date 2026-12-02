<?php
declare(strict_types=1);
// Callers load bootstrap.php before this helper. All provider URLs are fixed.

function wbdv_card_config_valid(array $config, bool $requiresWebhook = true): bool
{
    $live = ($config['paymongo_live'] ?? false) === true;
    $key = $config['paymongo_secret_key'] ?? null;
    $webhook = $config['paymongo_webhook_secret'] ?? null;
    $base = $config['app_base_url'] ?? null;
    if (!is_string($key) || !preg_match($live ? '/\Ask_live_[A-Za-z0-9_-]{8,}\z/' : '/\Ask_test_[A-Za-z0-9_-]{8,}\z/', $key)
        || ($requiresWebhook && (!is_string($webhook) || strlen($webhook) < 16 || preg_match('/\s/', $webhook)))
        || !is_string($base) || !filter_var($base, FILTER_VALIDATE_URL)) return false;
    $url = parse_url($base);
    $host = strtolower((string)($url['host'] ?? ''));
    if (($url['scheme'] ?? '') !== 'https' || $host === '' || !str_contains($host, '.')
        || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || filter_var($host, FILTER_VALIDATE_IP)
        || isset($url['user'], $url['pass']) || isset($url['user']) || isset($url['pass'])
        || isset($url['query']) || isset($url['fragment'])
        || (isset($url['port']) && $url['port'] !== 443)
        || preg_match('/(?:^|\.)(?:localhost|local|test|invalid|example)\z/i', $host)
        || in_array($host, ['example.com', 'example.net', 'example.org'], true)
        || preg_match('/[\x00-\x20\x7f]/', $base)
        || str_contains(rawurldecode((string)($url['path'] ?? '')), '..')) return false;
    return true;
}

function card_payments_enabled(): bool
{
    return wbdv_card_config_valid(app_config()) && extension_loaded('curl');
}

function wbdv_card_payload(array $order, string $baseUrl): array
{
    $amount = money_to_cents((string)$order['total']);
    if ($amount < 1) throw new RuntimeException('Order total must be positive.');
    $return = rtrim($baseUrl, '/') . '/receipt.php?ref=' . rawurlencode((string)$order['order_ref']);
    return ['data' => ['attributes' => [
        'line_items' => [['name' => 'Order ' . $order['order_ref'] . ' including shipping',
            'amount' => $amount, 'currency' => 'PHP', 'quantity' => 1]],
        'payment_method_types' => ['card'], 'success_url' => $return, 'cancel_url' => $return,
        'reference_number' => (string)$order['order_ref'],
        'send_email_receipt' => true, 'pass_on_fees' => false,
    ]]];
}

/** No configurable API host, redirects, or disabling of certificate checks. */
function wbdv_paymongo_request(string $method, string $path, ?array $payload = null, ?string $requestKey = null): array
{
    if (!card_payments_enabled()) throw new RuntimeException('Card checkout is currently unavailable.');
    if (!in_array($method, ['GET', 'POST'], true)
        || !preg_match('~\A/(?:v2/checkout_sessions|v1/checkout_sessions/cs_[A-Za-z0-9]+)\z~', $path)) {
        throw new LogicException('Unsupported provider operation.');
    }
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($requestKey !== null) {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $requestKey)) throw new LogicException('Invalid idempotency key.');
        $headers[] = 'Idempotency-Key: ' . $requestKey;
    }
    $curl = curl_init('https://api.paymongo.com' . $path);
    $options = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => (string)app_config()['paymongo_secret_key'] . ':', CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false];
    if ($payload !== null) $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    curl_setopt_array($curl, $options);
    $raw = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if (!is_string($raw) || $status < 200 || $status >= 300) {
        throw new RuntimeException('Could not reach card checkout. Your order is saved; retry payment for this order.');
    }
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body['data'] ?? null)) throw new RuntimeException('Unexpected provider response. Contact support.');
    return $body['data'];
}

function wbdv_checkout_url_valid(mixed $url): bool
{
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    $parsed = parse_url($url);
    return ($parsed['scheme'] ?? '') === 'https' && ($parsed['host'] ?? '') === 'checkout.paymongo.com'
        && !isset($parsed['user']) && !isset($parsed['pass'])
        && (!isset($parsed['port']) || $parsed['port'] === 443);
}

function wbdv_card_order_payable(array $order): bool
{
    return ($order['payment_method'] ?? '') === 'card' && ($order['fulfillment_status'] ?? '') !== 'Cancelled'
        && in_array($order['payment_status'] ?? '', ['pending', 'awaiting_verification'], true);
}

/** Strict system audit: never infer a webhook actor from a browser session. */
function wbdv_payment_audit(PDO $pdo, string $event, array $details, ?int $targetUserId = null): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Payment audit requires a transaction.');
    $pdo->prepare('INSERT INTO audit_logs (actor_user_id,event_key,target_user_id,details_json,created_at) VALUES (NULL,?,?,?,NOW())')
        ->execute([$event, $targetUserId, json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
}

/**
 * One immutable request/session per order. A transport callback supports isolated
 * tests; the HTTP endpoint always uses the fixed production transport above.
 */
function wbdv_open_card_checkout(PDO $pdo, int $orderId, array $config, ?callable $transport = null): string
{
    $transport ??= 'wbdv_paymongo_request';
    $live = ($config['paymongo_live'] ?? false) === true;
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $find->execute([$orderId]); $order = $find->fetch();
        if (!$order || !wbdv_card_order_payable($order)) throw new RuntimeException('This order is not awaiting card payment.');
        // Both payment flows lock the order first. Never open a second payable
        // provider session when an inline intent already exists for this order.
        $inline = $pdo->prepare('SELECT order_id FROM card_payment_intents WHERE order_id=? FOR UPDATE');
        $inline->execute([$orderId]);
        if ($inline->fetchColumn()) throw new RuntimeException('This order uses inline card payment. Return to checkout to resume the saved payment attempt.');
        $find = $pdo->prepare('SELECT *,TIMESTAMPDIFF(SECOND,created_at,NOW()) AS request_age FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
        $find->execute([$orderId]); $mapping = $find->fetch();
        if (!$mapping) {
            $payload = wbdv_card_payload($order, (string)$config['app_base_url']);
            $pdo->prepare('INSERT INTO card_checkout_sessions (order_id,request_key,request_json,expected_amount,livemode) VALUES (?,?,?,?,?)')
                ->execute([$orderId, bin2hex(random_bytes(32)), json_encode($payload, JSON_THROW_ON_ERROR), money_to_cents($order['total']), (int)$live]);
            wbdv_payment_audit($pdo, 'payment.checkout_requested', ['order_ref'=>$order['order_ref'],'livemode'=>$live]);
            $find->execute([$orderId]); $mapping = $find->fetch();
        }
        if ((bool)$mapping['livemode'] !== $live || (int)$mapping['expected_amount'] !== money_to_cents($order['total'])) {
            throw new RuntimeException('The saved payment attempt requires reconciliation. Contact support.');
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }

    $creating = empty($mapping['session_id']);
    if ($creating && (int)$mapping['request_age'] >= 23 * 3600) {
        throw new RuntimeException('An older payment attempt requires reconciliation. Contact support before paying again.');
    }
    $session = $creating
        ? $transport('POST', '/v2/checkout_sessions', json_decode($mapping['request_json'], true, 512, JSON_THROW_ON_ERROR), $mapping['request_key'])
        : $transport('GET', '/v1/checkout_sessions/' . $mapping['session_id'], null, null);
    $sessionId = $session['id'] ?? '';
    $attributes = $session['attributes'] ?? [];
    $url = $attributes['checkout_url'] ?? ($mapping['checkout_url'] ?? '');
    if (!is_string($sessionId) || !preg_match('/\Acs_[A-Za-z0-9]+\z/', $sessionId)
        || !is_array($attributes) || !wbdv_checkout_url_valid($url)
        || (!$creating && $sessionId !== $mapping['session_id'])
        || (isset($attributes['livemode']) && $attributes['livemode'] !== $live)) {
        throw new RuntimeException('The provider session requires reconciliation. Contact support.');
    }

    // Persist the association even if cancellation happened during HTTP. This
    // allows a late verified payment to be reconciled without restoring stock.
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $find->execute([$orderId]); $currentOrder = $find->fetch();
        $find = $pdo->prepare('SELECT * FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
        $find->execute([$orderId]); $currentMapping = $find->fetch();
        if (!$currentMapping || (!empty($currentMapping['session_id']) && $currentMapping['session_id'] !== $sessionId)) {
            throw new RuntimeException('Conflicting provider sessions require reconciliation. Contact support.');
        }
        if (empty($currentMapping['session_id'])) {
            $pdo->prepare('UPDATE card_checkout_sessions SET session_id=?,checkout_url=? WHERE order_id=?')->execute([$sessionId,$url,$orderId]);
            wbdv_payment_audit($pdo, 'payment.checkout_opened', ['order_ref'=>$order['order_ref'],'session_id'=>$sessionId,'livemode'=>$live]);
        }
        $payable = $currentOrder && wbdv_card_order_payable($currentOrder);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    if (!$payable) throw new RuntimeException('Order status changed. Refresh the order before continuing.');
    if (($attributes['status'] ?? '') === 'expired') {
        throw new RuntimeException('This checkout session has expired. Contact support to arrange another payment attempt.');
    }
    foreach (($attributes['payments'] ?? []) as $payment) {
        if (($payment['attributes']['status'] ?? '') === 'paid') {
            throw new RuntimeException('Payment confirmation is pending. Refresh the order status; do not pay again.');
        }
    }
    if (($attributes['status'] ?? '') !== 'active') {
        throw new RuntimeException('The payment session is not open. Contact support for reconciliation.');
    }
    return $url;
}

/** Verify the exact raw request bytes before interpreting any payment fields. */
function wbdv_verify_card_webhook(string $raw, string $header, string $secret, bool $live, ?int $now = null): array
{
    if ($secret === '' || $raw === '' || strlen($raw) > 1024 * 1024) throw new RuntimeException('Invalid webhook.');
    $parts = [];
    foreach (explode(',', $header) as $part) {
        $pair = explode('=', trim($part), 2);
        if (count($pair) !== 2) continue;
        if (isset($parts[$pair[0]])) throw new RuntimeException('Duplicate signature field.');
        $parts[$pair[0]] = $pair[1];
    }
    $timestamp = $parts['t'] ?? ''; $signature = $parts[$live ? 'li' : 'te'] ?? '';
    if (!preg_match('/\A[0-9]{1,12}\z/', $timestamp) || abs(($now ?? time()) - (int)$timestamp) > 300
        || !preg_match('/\A[a-f0-9]{64}\z/i', $signature)
        || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $raw, $secret), strtolower($signature))) {
        throw new RuntimeException('Invalid webhook signature.');
    }
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body) || !is_array($body['data'] ?? null)) throw new RuntimeException('Invalid webhook envelope.');
    if (($body['data']['type'] ?? '') === 'event') {
        $event = $body['data']['attributes'] ?? null;
        if (!is_array($event)) throw new RuntimeException('Invalid event.');
        $event['id'] = $body['data']['id'] ?? null;
    } elseif (($body['event_type'] ?? '') === 'send.webhook') {
        $event = $body['data']; $event['id'] = null;
    } else { throw new RuntimeException('Unsupported webhook envelope.'); }
    if (($event['livemode'] ?? null) !== $live || !is_string($event['type'] ?? null)
        || (isset($event['id']) && (!is_string($event['id']) || strlen($event['id']) > 100))) {
        throw new RuntimeException('Webhook mode or event mismatch.');
    }
    return $event;
}

/** Only verified webhook events call this function. Nothing commits unaudited. */
function wbdv_confirm_card_payment(PDO $pdo, array $event): void
{
    if (($event['type'] ?? '') !== 'checkout_session.payment.paid') return;
    $session = $event['data'] ?? null;
    if (!is_array($session) || !is_string($session['id'] ?? null)
        || !preg_match('/\Acs_[A-Za-z0-9]+\z/', $session['id'])
        || !is_array($session['attributes']['payments'] ?? null)) throw new RuntimeException('Invalid session event.');
    $sessionId = $session['id'];
    $paid = array_values(array_filter($session['attributes']['payments'],
        static fn($payment): bool => is_array($payment) && ($payment['attributes']['status'] ?? '') === 'paid'));
    if (count($paid) !== 1 || !is_string($paid[0]['id'] ?? null)
        || !preg_match('/\Apay_[A-Za-z0-9]+\z/', $paid[0]['id'])) throw new RuntimeException('Expected one paid payment.');
    $paymentId = $paid[0]['id']; $payment = $paid[0]['attributes'];
    $find = $pdo->prepare('SELECT order_id FROM card_checkout_sessions WHERE session_id=?');
    $find->execute([$sessionId]); $orderId = $find->fetchColumn();
    if (!$orderId) throw new RuntimeException('Unmapped session; retry after association is stored.');
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $find->execute([(int)$orderId]); $order = $find->fetch();
        $find = $pdo->prepare('SELECT * FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
        $find->execute([(int)$orderId]); $mapping = $find->fetch();
        if (!$order || !$mapping || $order['payment_method'] !== 'card' || $mapping['session_id'] !== $sessionId
            || !is_bool($event['livemode'] ?? null) || (bool)$mapping['livemode'] !== $event['livemode']
            || ($session['attributes']['reference_number'] ?? '') !== $order['order_ref']
            || ($payment['currency'] ?? '') !== 'PHP' || ($payment['source']['type'] ?? '') !== 'card'
            || !is_int($payment['amount'] ?? null) || $payment['amount'] !== (int)$mapping['expected_amount']
            || money_to_cents($order['total']) !== (int)$mapping['expected_amount']
            || (isset($session['attributes']['livemode']) && $session['attributes']['livemode'] !== $event['livemode'])
            || (isset($payment['livemode']) && $payment['livemode'] !== $event['livemode'])) {
            throw new RuntimeException('Payment does not match the saved order.');
        }
        if (!empty($mapping['confirmed_payment_id'])) {
            if ($mapping['confirmed_payment_id'] !== $paymentId) throw new RuntimeException('Another payment is already recorded.');
            $pdo->commit(); return;
        }
        $find = $pdo->prepare("SELECT id,amount FROM payment_records WHERE order_id=? AND payment_method='card' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $find->execute([(int)$orderId]); $record = $find->fetch();
        if (!$record || money_to_cents($record['amount']) !== (int)$mapping['expected_amount']) throw new RuntimeException('Missing or mismatched payment record.');
        $pdo->prepare('INSERT INTO card_webhook_payments (payment_id,event_id,order_id,session_id) VALUES (?,?,?,?)')
            ->execute([$paymentId,$event['id'] ?? null,(int)$orderId,$sessionId]);
        $safe = ['provider'=>'paymongo','provider_confirmation'=>true,'requires_staff_review'=>false,
            'livemode'=>$event['livemode'],'checkout_session_id'=>$sessionId,'payment_id'=>$paymentId];
        $pdo->prepare("UPDATE orders SET payment_status='approved',updated_at=NOW() WHERE id=?")->execute([(int)$orderId]);
        $pdo->prepare("UPDATE payment_records SET status='approved',safe_details_json=?,updated_at=NOW() WHERE id=?")
            ->execute([json_encode($safe, JSON_THROW_ON_ERROR),(int)$record['id']]);
        $pdo->prepare('UPDATE card_checkout_sessions SET confirmed_payment_id=?,verified_at=NOW() WHERE order_id=?')->execute([$paymentId,(int)$orderId]);
        $pdo->prepare("INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (?,?,?,'approved','provider_paid',NULL,NOW())")
            ->execute([(int)$orderId,(int)$record['id'],$order['payment_status']]);
        wbdv_payment_audit($pdo, 'payment.provider_confirmed', ['order_ref'=>$order['order_ref']] + $safe,
            !empty($order['user_id']) ? (int)$order['user_id'] : null);
        if ($order['fulfillment_status'] === 'Cancelled') {
            $order['payment_status'] = 'approved';
            ensure_refund_review($pdo, $order, null, 'Processor confirmed payment after cancellation. Review refund; no automatic transfer.');
        }
        if (!empty($order['user_id'])) create_customer_notification($pdo,(int)$order['user_id'],'payment_confirmed','Card payment confirmed',
            ($event['livemode'] ? 'Your card payment was confirmed for order ' : 'A TEST payment was confirmed; no real funds were transferred for order ') . $order['order_ref'] . '.',
            'order',(int)$orderId,$order['order_ref'],'provider-paid:'.$paymentId);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}
