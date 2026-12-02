<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/paymongo.php';
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); json_response(['ok'=>false,'error'=>'Use POST.'],405);
}
require_csrf();
if (!card_payments_enabled()) json_response(['ok'=>false,'error'=>'Card checkout is currently unavailable. Please contact the store.'],503);
try {
    if (!rate_limit('card-start-ip',(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'),12,900)) {
        json_response(['ok'=>false,'error'=>'Too many payment attempts. Try again later.'],429);
    }
    $data = request_json();
    $reference = $data['order_ref'] ?? null;
    if (!is_string($reference) || !preg_match('/\A[A-Z0-9-]{6,48}\z/', $reference)) {
        json_response(['ok'=>false,'error'=>'Invalid order reference.'],422);
    }
    $user = current_user();
    $pdo = db();
    $find = $pdo->prepare('SELECT id,user_id FROM orders WHERE order_ref=? LIMIT 1');
    $find->execute([$reference]); $order = $find->fetch();
    $owner = $order && $user && ($user['role'] ?? '') === 'customer'
        && !empty($order['user_id']) && (int)$order['user_id'] === (int)$user['id'];
    $grants = $_SESSION['receipt_order_grants'] ?? [];
    $guest = $order && empty($order['user_id']) && is_array($grants)
        && (int)($grants[(int)$order['id']] ?? 0) > time();
    if (!$owner && !$guest) json_response(['ok'=>false,'error'=>'Sign in as the order owner or verify the guest order from its receipt page.'],403);
    $url = wbdv_open_card_checkout($pdo,(int)$order['id'],app_config());
    json_response(['ok'=>true,'checkout_url'=>$url]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('WBDV hosted card checkout requires retry or provider reconciliation.');
    $message = $error instanceof RuntimeException && !($error instanceof PDOException)
        ? $error->getMessage() : 'Could not open card checkout. Your order is saved. Contact the store if retrying does not help.';
    json_response(['ok'=>false,'error'=>$message],503);
}
