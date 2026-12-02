<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/paymongo-inline.php';
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); json_response(['ok'=>false,'error'=>'Use POST.'],405);
}
require_csrf();
try {
    $data=request_json();
    if (array_diff(array_keys($data),['order_ref','action'])) {
        json_response(['ok'=>false,'error'=>'Only the saved order reference and action are accepted. Do not submit card details to this endpoint.'],422);
    }
    $reference=$data['order_ref']??null;$action=$data['action']??'prepare';
    if (!is_string($reference) || !preg_match('/\A[A-Z0-9-]{6,48}\z/',$reference)
        || !is_string($action) || !in_array($action,['prepare','status','local_test_pay'],true)) {
        json_response(['ok'=>false,'error'=>'Choose a valid saved order and card action.'],422);
    }
    if (!inline_card_payments_enabled()) {
        json_response(['ok'=>false,'error'=>'Card processing needs matching PayMongo public/secret keys, a public HTTPS URL, and a valid confirmation configuration.'],503);
    }
    if (!rate_limit('inline-card-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),60,900)) {
        json_response(['ok'=>false,'error'=>'Too many card attempts. Wait before trying again.'],429);
    }
    $user=current_user();$pdo=db();
    $find=$pdo->prepare('SELECT id,user_id FROM orders WHERE order_ref=? LIMIT 1');
    $find->execute([$reference]);$order=$find->fetch();
    $owner=$order && $user && ($user['role']??'')==='customer'
        && !empty($order['user_id']) && (int)$order['user_id']===(int)$user['id'];
    $grants=$_SESSION['receipt_order_grants']??[];
    $guest=$order && empty($order['user_id']) && is_array($grants)
        && (int)($grants[(int)$order['id']]??0)>time();
    if (!$owner && !$guest) json_response(['ok'=>false,'error'=>'Sign in as the order owner or verify the guest order from its receipt page.'],403);
    if (local_card_test_enabled()) {
        $intent=local_card_test_intent($pdo,(int)$order['id'],$action==='local_test_pay',$owner?(int)$user['id']:null);
    } else {
        if($action==='local_test_pay')json_response(['ok'=>false,'error'=>'Local test payments are disabled.'],403);
        $intent=wbdv_open_card_intent($pdo,(int)$order['id'],app_config(),null,$action==='prepare');
    }
    json_response(['ok'=>true,'intent'=>$intent]);
} catch (Throwable $error) {
    if (isset($pdo)&&$pdo->inTransaction()) $pdo->rollBack();
    error_log('WBDV inline card intent requires retry or reconciliation.');
    $message=$error instanceof RuntimeException && !($error instanceof PDOException)
        ? $error->getMessage() : 'Card processing is temporarily unavailable. Your saved order can be retried.';
    json_response(['ok'=>false,'error'=>$message],503);
}
