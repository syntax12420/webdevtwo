<?php
declare(strict_types=1);
// Copy to project root. See guide for prerequisites and frontend wiring.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/paymongo.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_response(['ok'=>false,'error'=>'Use POST.'], 405);
}
require_csrf();
try {
    if (!rate_limit('card-start', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 12, 900)) {
        json_response(['ok'=>false,'error'=>'Please wait before trying again.'], 429);
    }
    $data = request_json();
    foreach (['order_ref','email','phone'] as $field) {
        if (isset($data[$field]) && !is_string($data[$field])) {
            json_response(['ok'=>false,'error'=>'Invalid order details.'], 422);
        }
    }
    $ref = trim($data['order_ref'] ?? '');
    if ($ref === '' || strlen($ref) > 48) {
        json_response(['ok'=>false,'error'=>'Invalid order details.'], 422);
    }
    $pdo = db();
    $pdo->beginTransaction();
    $query = $pdo->prepare('SELECT * FROM orders WHERE order_ref=? FOR UPDATE');
    $query->execute([$ref]);
    $order = $query->fetch();
    $user = current_user();
    $owner = $order && $user && $user['role'] === 'customer'
        && !empty($order['user_id']) && (int)$order['user_id'] === (int)$user['id'];
    $guest = $order && empty($order['user_id'])
        && strtolower($order['customer_email']) === strtolower(trim($data['email'] ?? ''))
        && hash_equals($order['phone'], trim($data['phone'] ?? ''));
    if (!$owner && !$guest) {
        $pdo->rollBack();
        json_response(['ok'=>false,'error'=>'Order could not be verified.'], 403);
    }
    if ($order['payment_method'] !== 'card' || $order['fulfillment_status'] === 'Cancelled'
        || !in_array($order['payment_status'], ['pending','awaiting_verification'], true)) {
        throw new RuntimeException('This order is not awaiting card payment.');
    }
    if ($guest) {
        // receipt.php uses the same narrow, expiring grant after provider return.
        $_SESSION['receipt_order_grants'][(int)$order['id']] = time() + 1800;
    }
    $query = $pdo->prepare('SELECT * FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
    $query->execute([(int)$order['id']]);
    $mapping = $query->fetch();
    if (!$mapping) {
        $payload = wbdv_card_payload($order, (string)(app_config()['app_base_url'] ?? ''));
        $requestKey = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO card_checkout_sessions (order_id,request_key,request_json,expected_amount) VALUES (?,?,?,?)')
            ->execute([(int)$order['id'], $requestKey, json_encode($payload, JSON_THROW_ON_ERROR), money_to_cents($order['total'])]);
        $query->execute([(int)$order['id']]);
        $mapping = $query->fetch();
    }
    $pdo->commit(); // Never hold an order lock during the external API call.
    if (empty($mapping['session_id'])) {
        // Provider keys expire after 24h; avoid an accidental duplicate after an uncertain old request.
        $age = (int)$pdo->query('SELECT TIMESTAMPDIFF(SECOND,created_at,NOW()) FROM card_checkout_sessions WHERE order_id=' . (int)$order['id'])->fetchColumn();
        if ($age >= 23 * 3600) throw new RuntimeException('An old payment attempt needs provider reconciliation before retry.');
        $session = wbdv_create_card_session(
            json_decode($mapping['request_json'], true, 512, JSON_THROW_ON_ERROR),
            $mapping['request_key']
        );
        $pdo->beginTransaction();
        $query = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $query->execute([(int)$order['id']]);
        $currentOrder = $query->fetch();
        $query = $pdo->prepare('SELECT * FROM card_checkout_sessions WHERE order_id=? FOR UPDATE');
        $query->execute([(int)$order['id']]);
        $currentMapping = $query->fetch();
        if (empty($currentMapping['session_id'])) {
            // Save the association even if cancellation happened during the HTTP call.
            // A late payment must remain reconcilable and eligible for refund review.
            $pdo->prepare('UPDATE card_checkout_sessions SET session_id=?,checkout_url=? WHERE order_id=?')
                ->execute([$session['session_id'], $session['checkout_url'], (int)$order['id']]);
            $mapping = $session;
        } else {
            $mapping = $currentMapping;
        }
        $pdo->commit();
        if (!$currentOrder || $currentOrder['payment_method'] !== 'card'
            || $currentOrder['fulfillment_status'] === 'Cancelled'
            || !in_array($currentOrder['payment_status'], ['pending','awaiting_verification'], true)) {
            throw new RuntimeException('Order changed while opening checkout.');
        }
    }
    json_response(['ok'=>true,'checkout_url'=>$mapping['checkout_url']]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('WBDV hosted card checkout failed; review provider dashboard and configuration.');
    json_response(['ok'=>false,'error'=>'Could not open card checkout. Your order is saved; retry payment for that order.'], 503);
}
