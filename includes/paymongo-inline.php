<?php
declare(strict_types=1);
require_once __DIR__ . '/paymongo.php';
require_once __DIR__ . '/order_workflow.php';

/** Public and secret API keys must select the same processor mode. */
function inline_card_config_valid(array $config): bool
{
    $live = ($config['paymongo_live'] ?? false) === true;
    $public = $config['paymongo_public_key'] ?? null;
    $confirmation = $config['paymongo_confirmation_mode'] ?? 'webhook';
    return in_array($confirmation, ['webhook','api'], true)
        && wbdv_card_config_valid($config, $confirmation === 'webhook') && is_string($public)
        && preg_match($live ? '/\Apk_live_[A-Za-z0-9_-]{8,}\z/' : '/\Apk_test_[A-Za-z0-9_-]{8,}\z/', $public) === 1;
}

function inline_card_payments_enabled(): bool
{
    if ((app_config()['local_card_test_mode'] ?? false) === true) return local_card_test_enabled();
    return inline_card_config_valid(app_config()) && extension_loaded('curl');
}

/** This transport never accepts a configurable URL or raw card details. */
function wbdv_inline_paymongo_request(string $method, string $path, ?array $payload = null, ?string $requestKey = null): array
{
    if (!inline_card_payments_enabled()) throw new RuntimeException('Inline card payment is not configured yet.');
    if (!(($method === 'POST' && $path === '/v1/payment_intents')
        || ($method === 'GET' && preg_match('~\A/v1/(?:payment_intents/pi_|payments/pay_)[A-Za-z0-9]+\z~', $path)))) {
        throw new LogicException('Unsupported payment intent operation.');
    }
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($requestKey !== null) {
        if ($method !== 'POST' || !preg_match('/\A[a-f0-9]{64}\z/', $requestKey)) throw new LogicException('Invalid request key.');
        $headers[] = 'Idempotency-Key: ' . $requestKey;
    }
    $curl = curl_init('https://api.paymongo.com' . $path);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => (string)app_config()['paymongo_secret_key'] . ':', CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($payload !== null) $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    curl_setopt_array($curl, $options);
    $raw = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if (!is_string($raw) || $status < 200 || $status >= 300) {
        throw new RuntimeException('Could not prepare card payment. Your order is saved; retry payment for this order.');
    }
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body['data'] ?? null)) throw new RuntimeException('Unexpected payment processor response. Contact the store.');
    return $body['data'];
}

function wbdv_inline_payload(array $order): array
{
    $amount = money_to_cents((string)$order['total']);
    if ($amount < 100 || $amount >= 1000000000) throw new RuntimeException('This amount is outside supported card payment limits.');
    return ['data'=>['attributes'=>[
        'amount'=>$amount, 'currency'=>'PHP', 'payment_method_allowed'=>['card'],
        'capture_type'=>'automatic', 'description'=>'Order ' . $order['order_ref'],
        'metadata'=>['order_ref'=>(string)$order['order_ref']],
    ]]];
}

/** Redirect URLs originate only from an authenticated response from PayMongo. */
function wbdv_inline_next_action(array $attributes): ?array
{
    if (($attributes['status'] ?? '') !== 'awaiting_next_action') return null;
    $action = $attributes['next_action'] ?? null;
    $url = is_array($action) ? ($action['redirect']['url'] ?? null) : null;
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) throw new RuntimeException('Payment authentication requires reconciliation.');
    $parsed = parse_url($url);
    $host = strtolower((string)($parsed['host'] ?? ''));
    if (($action['type'] ?? '') !== 'redirect' || ($parsed['scheme'] ?? '') !== 'https'
        || $host === '' || !str_contains($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || filter_var($host, FILTER_VALIDATE_IP) || isset($parsed['user']) || isset($parsed['pass'])
        || (isset($parsed['port']) && $parsed['port'] !== 443)
        || preg_match('/(?:^|\.)(?:localhost|local|test|invalid|example)\z/i', $host)
        || in_array($host, ['example.com','example.net','example.org'], true)) {
        throw new RuntimeException('Unexpected payment authentication destination.');
    }
    return ['type'=>'redirect','redirect'=>['url'=>$url]];
}

function wbdv_inline_client_response(array $order, array $mapping, array $config, string $status, ?array $nextAction = null): array
{
    $confirmed = $order['payment_status'] === 'approved'
        && !empty($mapping['confirmed_payment_id']) && !empty($mapping['verified_at']);
    return [
        'intent_id'=>(string)($mapping['intent_id'] ?? ''),
        'client_key'=>$confirmed ? '' : (string)($mapping['client_key'] ?? ''),
        'public_key'=>(string)$config['paymongo_public_key'],
        'return_url'=>rtrim((string)$config['app_base_url'], '/') . '/receipt.php?ref=' . rawurlencode((string)$order['order_ref']),
        'status'=>$status, 'next_action'=>$nextAction,
        'payment_confirmed'=>$confirmed, 'order_status'=>(string)$order['fulfillment_status'],
    ];
}

/**
 * One immutable intent request per order. Network calls never hold SQL locks.
 * The optional transport is only for isolated integration tests, never HTTP input.
 * Status reads pass allowCreate=false, so polling cannot start a charge attempt.
 */
function wbdv_open_card_intent(PDO $pdo, int $orderId, array $config, ?callable $transport = null, bool $allowCreate = true): array
{
    if (!inline_card_config_valid($config)) throw new RuntimeException('Inline card payment is not configured yet.');
    $transport ??= 'wbdv_inline_paymongo_request';
    $live = ($config['paymongo_live'] ?? false) === true;
    $apiConfirmation = ($config['paymongo_confirmation_mode'] ?? 'webhook') === 'api';
    $merchantKeyHash = hash('sha256', (string)$config['paymongo_secret_key']);
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $find->execute([$orderId]); $order = $find->fetch();
        if (!$order || $order['payment_method'] !== 'card') throw new RuntimeException('This is not a card payment order.');
        $find = $pdo->prepare('SELECT *,TIMESTAMPDIFF(SECOND,created_at,NOW()) AS request_age FROM card_payment_intents WHERE order_id=? FOR UPDATE');
        $find->execute([$orderId]); $mapping = $find->fetch();
        if ($mapping && ((bool)$mapping['livemode'] !== $live
            || (int)$mapping['expected_amount'] !== money_to_cents((string)$order['total'])
            || !hash_equals((string)$mapping['merchant_key_hash'],$merchantKeyHash))) {
            throw new RuntimeException('The saved card attempt requires reconciliation. Contact the store.');
        }
        if ($mapping && !empty($mapping['confirmed_payment_id']) && $order['payment_status'] === 'approved') {
            $pdo->commit();
            return wbdv_inline_client_response($order,$mapping,$config,'succeeded');
        }
        $cancelledLookup = $apiConfirmation && !$allowCreate
            && $order['fulfillment_status'] === 'Cancelled' && !empty($mapping['intent_id']);
        if ($order['fulfillment_status'] === 'Cancelled' && !$allowCreate && !$cancelledLookup) {
            $pdo->commit();
            return wbdv_inline_client_response($order,$mapping ?: [],$config,'cancelled');
        }
        if (!wbdv_card_order_payable($order) && !$cancelledLookup) throw new RuntimeException('This order is not awaiting card payment.');
        // Both implementations lock the order before checking the other mapping.
        $hosted = $pdo->prepare('SELECT order_id FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
        $hosted->execute([$orderId]);
        if ($hosted->fetchColumn()) throw new RuntimeException('A hosted payment attempt already exists. Continue payment from the saved receipt.');
        if (!$mapping) {
            if (!$allowCreate) throw new RuntimeException('No card payment has been started for this order.');
            $payload = wbdv_inline_payload($order);
            $pdo->prepare('INSERT INTO card_payment_intents (order_id,request_key,request_json,expected_amount,livemode,merchant_key_hash) VALUES (?,?,?,?,?,?)')
                ->execute([$orderId,bin2hex(random_bytes(32)),json_encode($payload,JSON_THROW_ON_ERROR),money_to_cents((string)$order['total']),(int)$live,$merchantKeyHash]);
            wbdv_payment_audit($pdo,'payment.intent_requested',['order_ref'=>$order['order_ref'],'livemode'=>$live]);
            $find->execute([$orderId]); $mapping = $find->fetch();
        }
        if ((bool)$mapping['livemode'] !== $live || (int)$mapping['expected_amount'] !== money_to_cents((string)$order['total'])
            || !hash_equals((string)$mapping['merchant_key_hash'],$merchantKeyHash) || !empty($mapping['confirmed_payment_id'])) {
            throw new RuntimeException('The saved card attempt requires reconciliation. Contact the store.');
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $creating = empty($mapping['intent_id']);
    if ($creating && (int)$mapping['request_age'] >= 23*3600) {
        throw new RuntimeException('An older card attempt needs reconciliation before another payment. Contact the store.');
    }
    if ($creating && !$allowCreate) throw new RuntimeException('Card preparation is pending. Retry the original saved order.');
    $intent = $creating
        ? $transport('POST','/v1/payment_intents',json_decode($mapping['request_json'],true,512,JSON_THROW_ON_ERROR),$mapping['request_key'])
        : $transport('GET','/v1/payment_intents/' . $mapping['intent_id'],null,null);
    $intentId = $intent['id'] ?? null;
    $attributes = $intent['attributes'] ?? null;
    $clientKey = is_array($attributes) ? ($attributes['client_key'] ?? null) : null;
    if (!is_string($intentId) || !preg_match('/\Api_[A-Za-z0-9]+\z/',$intentId)
        || !is_array($attributes) || !is_string($clientKey) || strlen($clientKey)>512
        || !str_starts_with($clientKey,$intentId . '_client_') || preg_match('/\s/',$clientKey)
        || (!$creating && $intentId !== $mapping['intent_id'])
        || ($attributes['livemode'] ?? null) !== $live || ($attributes['currency'] ?? null) !== 'PHP'
        || ($attributes['amount'] ?? null) !== (int)$mapping['expected_amount']
        || ($attributes['payment_method_allowed'] ?? null) !== ['card']
        || (isset($attributes['capture_type']) && $attributes['capture_type'] !== 'automatic')
        || (isset($attributes['metadata']['order_ref']) && $attributes['metadata']['order_ref'] !== $order['order_ref'])
        || !in_array($attributes['status'] ?? '',['awaiting_payment_method','awaiting_next_action','processing','succeeded','cancelled'],true)) {
        throw new RuntimeException('The processor intent does not match the saved order. Contact the store.');
    }
    $nextAction = wbdv_inline_next_action($attributes);
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $find->execute([$orderId]); $currentOrder = $find->fetch();
        $find = $pdo->prepare('SELECT * FROM card_payment_intents WHERE order_id=? FOR UPDATE');
        $find->execute([$orderId]); $currentMapping = $find->fetch();
        if (!$currentMapping || (!empty($currentMapping['intent_id']) && $currentMapping['intent_id'] !== $intentId)) {
            throw new RuntimeException('Conflicting card attempts require reconciliation.');
        }
        // Persist even if cancellation happened during HTTP, to reconcile late paid webhooks.
        if (empty($currentMapping['intent_id'])) {
            $pdo->prepare('UPDATE card_payment_intents SET intent_id=?,client_key=? WHERE order_id=?')->execute([$intentId,$clientKey,$orderId]);
            wbdv_payment_audit($pdo,'payment.intent_opened',['order_ref'=>$order['order_ref'],'intent_id'=>$intentId,'livemode'=>$live]);
            $currentMapping['intent_id']=$intentId; $currentMapping['client_key']=$clientKey;
        } elseif (!hash_equals((string)$currentMapping['client_key'],$clientKey)) {
            throw new RuntimeException('The saved card token requires reconciliation.');
        }
        $payable = $currentOrder && wbdv_card_order_payable($currentOrder);
        $confirmed = $currentOrder && $currentOrder['payment_status'] === 'approved' && !empty($currentMapping['confirmed_payment_id']);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    if ($confirmed) return wbdv_inline_client_response($currentOrder,$currentMapping,$config,'succeeded');
    if ($apiConfirmation && $attributes['status'] === 'succeeded') {
        wbdv_reconcile_inline_payment($pdo, $currentOrder, $currentMapping, $config, $intent, $transport);
        $find=$pdo->prepare('SELECT * FROM orders WHERE id=?');$find->execute([$orderId]);$currentOrder=$find->fetch();
        $find=$pdo->prepare('SELECT * FROM card_payment_intents WHERE order_id=?');$find->execute([$orderId]);$currentMapping=$find->fetch();
        return wbdv_inline_client_response($currentOrder,$currentMapping,$config,'succeeded');
    }
    if (!$payable) {
        if (!$allowCreate && $currentOrder && $currentOrder['fulfillment_status'] === 'Cancelled') {
            return wbdv_inline_client_response($currentOrder,$currentMapping,$config,'cancelled');
        }
        throw new RuntimeException('Order status changed. Refresh the saved order before continuing.');
    }
    return wbdv_inline_client_response($currentOrder,$currentMapping,$config,(string)$attributes['status'],$nextAction);
}

/** Only an already signature-verified payment.paid event reaches this handler. */
function wbdv_confirm_inline_card_payment(PDO $pdo, array $event): void
{
    if (($event['type'] ?? '') !== 'payment.paid') return;
    $resource = $event['data'] ?? null;
    $payment = is_array($resource) ? ($resource['attributes'] ?? null) : null;
    // The same merchant webhook may receive unrelated wallet payments.
    if (is_array($payment) && ($payment['source']['type'] ?? '') !== 'card') return;
    if (!is_array($resource) || !is_bool($event['livemode'] ?? null)) throw new RuntimeException('Invalid paid card event.');
    wbdv_commit_verified_inline_payment($pdo, $resource, $event['livemode'], $event['id'] ?? null,
        'signed_webhook', null, (app_config()['paymongo_auto_processing'] ?? false) === true);
}

/** Only authenticated provider responses or signature-verified events reach this writer. */
function wbdv_commit_verified_inline_payment(PDO $pdo, array $resource, bool $live, ?string $eventId,
    string $source, ?string $merchantHash, bool $autoProcessing): void
{
    if (!in_array($source,['signed_webhook','server_api'],true)
        || ($source==='server_api' && (!is_string($merchantHash) || !preg_match('/\A[a-f0-9]{64}\z/',$merchantHash)))) {
        throw new LogicException('A verified provider confirmation source is required.');
    }
    $payment=$resource['attributes']??null;
    $paymentId = is_array($resource) ? ($resource['id'] ?? null) : null;
    $intentId = is_array($payment) ? ($payment['payment_intent_id'] ?? null) : null;
    if (!is_string($paymentId) || !preg_match('/\Apay_[A-Za-z0-9]+\z/',$paymentId)
        || !is_string($intentId) || !preg_match('/\Api_[A-Za-z0-9]+\z/',$intentId)
        || ($resource['type'] ?? '') !== 'payment' || !is_array($payment) || ($payment['source']['type'] ?? '') !== 'card'
        || ($payment['status'] ?? '') !== 'paid') throw new RuntimeException('Invalid paid card confirmation.');
    $find = $pdo->prepare('SELECT order_id FROM card_payment_intents WHERE intent_id=?');
    $find->execute([$intentId]); $orderId = $find->fetchColumn();
    if (!$orderId) {
        $find = $pdo->prepare('SELECT session_id FROM card_webhook_payments WHERE payment_id=?');
        $find->execute([$paymentId]); $recorded = $find->fetchColumn();
        // A hosted-card payment.paid event can follow its checkout-session event.
        if (is_string($recorded) && str_starts_with($recorded,'cs_')) return;
        throw new RuntimeException('Unmapped card intent; retry after association is stored.');
    }
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $find->execute([(int)$orderId]); $order = $find->fetch();
        $find = $pdo->prepare('SELECT * FROM card_payment_intents WHERE order_id=? FOR UPDATE');
        $find->execute([(int)$orderId]); $mapping = $find->fetch();
        if (!$order || !$mapping || $order['payment_method'] !== 'card' || $mapping['intent_id'] !== $intentId
            || (bool)$mapping['livemode'] !== $live || ($payment['livemode'] ?? null) !== $live
            || ($source==='server_api' && !hash_equals((string)$mapping['merchant_key_hash'],(string)$merchantHash))
            || ($payment['currency'] ?? null) !== 'PHP' || !is_int($payment['amount'] ?? null)
            || $payment['amount'] !== (int)$mapping['expected_amount']
            || money_to_cents((string)$order['total']) !== (int)$mapping['expected_amount']) {
            throw new RuntimeException('Card payment does not match the saved order.');
        }
        if (!empty($mapping['confirmed_payment_id'])) {
            if ($mapping['confirmed_payment_id'] !== $paymentId) throw new RuntimeException('Another card payment is already recorded.');
            $pdo->commit(); return;
        }
        $find = $pdo->prepare("SELECT id,amount FROM payment_records WHERE order_id=? AND payment_method='card' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $find->execute([(int)$orderId]); $record = $find->fetch();
        if (!$record || money_to_cents((string)$record['amount']) !== (int)$mapping['expected_amount']) {
            throw new RuntimeException('Missing or mismatched card payment record.');
        }
        $pdo->prepare('INSERT INTO card_webhook_payments (payment_id,event_id,order_id,session_id) VALUES (?,?,?,?)')
            ->execute([$paymentId,$eventId,(int)$orderId,$intentId]);
        $safe = ['provider'=>'paymongo','provider_confirmation'=>true,'requires_staff_review'=>false,
            'livemode'=>$live,'payment_intent_id'=>$intentId,'payment_id'=>$paymentId,'confirmation_source'=>$source];
        $pdo->prepare("UPDATE orders SET payment_status='approved',updated_at=NOW() WHERE id=?")->execute([(int)$orderId]);
        $pdo->prepare("UPDATE payment_records SET status='approved',safe_details_json=?,updated_at=NOW() WHERE id=?")
            ->execute([json_encode($safe,JSON_THROW_ON_ERROR),(int)$record['id']]);
        $pdo->prepare('UPDATE card_payment_intents SET confirmed_payment_id=?,verified_at=NOW() WHERE order_id=?')->execute([$paymentId,(int)$orderId]);
        $pdo->prepare("INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (?,?,?,'approved','provider_paid',NULL,NOW())")
            ->execute([(int)$orderId,(int)$record['id'],$order['payment_status']]);
        wbdv_payment_audit($pdo,'payment.provider_confirmed',['order_ref'=>$order['order_ref']] + $safe,
            !empty($order['user_id']) ? (int)$order['user_id'] : null);
        $order['payment_status']='approved';
        if ($order['fulfillment_status'] === 'Cancelled') {
            $order['payment_status']='approved';
            ensure_refund_review($pdo,$order,null,'Processor confirmed card payment after cancellation. Review refund; no automatic transfer.');
        } elseif ($autoProcessing && $order['fulfillment_status']==='Order Received') {
            $pdo->prepare("UPDATE orders SET fulfillment_status='Processing',status_changed_at=NOW(),updated_at=NOW() WHERE id=?")
                ->execute([(int)$orderId]);
            $pdo->prepare("INSERT INTO order_status_history(order_id,status,note,changed_by_user_id,occurred_at) VALUES (?,'Processing',?,NULL,NOW())")
                ->execute([(int)$orderId,'Processing started after verified card payment.']);
            wbdv_payment_audit($pdo,'order.payment_processing_started',['order_ref'=>$order['order_ref'],'payment_id'=>$paymentId,'confirmation_source'=>$source]);
            $order['fulfillment_status']='Processing';
            notify_order_status($pdo,$order,'Processing');
        }
        if (!empty($order['user_id'])) create_customer_notification($pdo,(int)$order['user_id'],'payment_confirmed','Card payment confirmed',
            ($live ? 'Your card payment was confirmed for order ' : 'A TEST payment was confirmed; no real funds were transferred for order ') . $order['order_ref'] . '.',
            'order',(int)$orderId,$order['order_ref'],'provider-paid:'.$paymentId);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

/** Secret-key retrieval replaces webhook delivery, never verification of payment. */
function wbdv_reconcile_inline_payment(PDO $pdo, array $order, array $mapping, array $config,
    array $intent, callable $transport): void
{
    if (($config['paymongo_confirmation_mode'] ?? '')!=='api' || !inline_card_config_valid($config)
        || ($intent['id'] ?? '')!==($mapping['intent_id'] ?? null)
        || ($intent['type'] ?? '')!=='payment_intent') throw new RuntimeException('Invalid provider reconciliation context.');
    $attrs=$intent['attributes']??null;$live=($config['paymongo_live']??false)===true;
    $hash=hash('sha256',(string)$config['paymongo_secret_key']);
    if (!is_array($attrs) || ($attrs['status']??'')!=='succeeded'
        || ($attrs['amount']??null)!==(int)$mapping['expected_amount'] || ($attrs['currency']??'')!=='PHP'
        || ($attrs['livemode']??null)!==$live || (bool)$mapping['livemode']!==$live
        || !hash_equals((string)$mapping['merchant_key_hash'],$hash)
        || (int)$order['id']!==(int)$mapping['order_id'] || ($order['payment_method']??'')!=='card'
        || money_to_cents((string)$order['total'])!==(int)$mapping['expected_amount']
        || !is_array($attrs['payments']??null)) throw new RuntimeException('Provider payment is not ready for confirmation.');
    $paid=array_values(array_filter($attrs['payments'],static fn($p)=>is_array($p)&&($p['attributes']['status']??'')==='paid'));
    if(count($paid)!==1 || !is_string($paid[0]['id']??null) || !preg_match('/\Apay_[A-Za-z0-9]+\z/',$paid[0]['id'])) {
        throw new RuntimeException('No unique paid card payment was found. Recheck the saved order before retrying.');
    }
    if($pdo->inTransaction())throw new LogicException('Provider retrieval cannot hold database locks.');
    $fresh=$transport('GET','/v1/payments/'.$paid[0]['id'],null,null);
    $payment=$fresh['attributes']??null;
    if (($fresh['id']??null)!==$paid[0]['id'] || ($fresh['type']??'')!=='payment'
        || !is_array($payment) || ($payment['payment_intent_id']??'')!==$mapping['intent_id']
        || ($payment['status']??'')!=='paid' || ($payment['source']['type']??'')!=='card'
        || ($payment['amount']??null)!==(int)$mapping['expected_amount']
        || ($payment['currency']??'')!=='PHP' || ($payment['livemode']??null)!==$live
        || !empty($payment['refunds']) || !empty($payment['disputed'])) {
        throw new RuntimeException('The retrieved payment does not match the saved order.');
    }
    wbdv_commit_verified_inline_payment($pdo,$fresh,$live,null,'server_api',$hash,
        ($config['paymongo_auto_processing']??false)===true);
}
