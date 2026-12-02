<?php
declare(strict_types=1);
// Copy to project root. Provider requests use signatures instead of browser CSRF.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/order_workflow.php';
require_once __DIR__ . '/includes/paymongo.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_response(['ok'=>false], 405);
}
$cfg = app_config();
$raw = file_get_contents('php://input', false, null, 0, 1024 * 1024 + 1);
try {
    $event = wbdv_verify_card_webhook(
        is_string($raw) ? $raw : '',
        (string)($_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? ''),
        (string)($cfg['paymongo_webhook_secret'] ?? ''),
        ($cfg['paymongo_live'] ?? false) === true
    );
} catch (Throwable $error) {
    json_response(['ok'=>false], 400);
}
try {
    wbdv_confirm_card_payment(db(), $event);
    json_response(['ok'=>true]);
} catch (Throwable $error) {
    error_log('WBDV card webhook not committed; retry/reconciliation required.');
    json_response(['ok'=>false], 500);
}
