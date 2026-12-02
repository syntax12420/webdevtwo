<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/order_workflow.php';
require_once __DIR__ . '/includes/paymongo.php';
require_once __DIR__ . '/includes/paymongo-inline.php';
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); json_response(['ok'=>false],405);
}
$config = app_config();
$secret = $config['paymongo_webhook_secret'] ?? '';
if (!is_string($secret) || $secret === '') json_response(['ok'=>false],503);
$raw = file_get_contents('php://input',false,null,0,1024*1024+1);
try {
    $event = wbdv_verify_card_webhook(is_string($raw) ? $raw : '',
        (string)($_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? ''),$secret,($config['paymongo_live'] ?? false) === true);
} catch (Throwable $error) { json_response(['ok'=>false],400); }
if (!in_array($event['type'] ?? '',['checkout_session.payment.paid','payment.paid'],true)) json_response(['ok'=>true]);
try {
    if ($event['type']==='payment.paid') wbdv_confirm_inline_card_payment(db(),$event);
    else wbdv_confirm_card_payment(db(),$event);
    json_response(['ok'=>true]);
} catch (Throwable $error) {
    error_log('WBDV signed card webhook was not committed; provider retry/reconciliation required.');
    json_response(['ok'=>false],500);
}
