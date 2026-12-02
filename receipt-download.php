<?php
require_once __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (($user['role'] ?? '') === 'customer' || !has_permission('payments.review', $user)) { http_response_code(403); exit('You are not authorized to view payment receipt evidence.'); }
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(404); exit('Receipt not found.'); }
try {
    $pdo = db();
    $s = $pdo->prepare('SELECT id,order_id,storage_path,mime_type,file_size_bytes FROM payment_receipts WHERE id=? LIMIT 1');
    $s->execute([(int)$id]); $receipt = $s->fetch();
    if (!$receipt) { http_response_code(404); exit('Receipt not found.'); }
    $prefix = 'storage/private/receipts/';
    $relative = (string)$receipt['storage_path'];
    $name = basename($relative);
    if (!str_starts_with($relative, $prefix) || $name === '' || $name !== substr($relative, strlen($prefix)) || !preg_match('/^[a-f0-9]{48}\.(jpg|png|webp|pdf)$/', $name)) { http_response_code(404); exit('Receipt not found.'); }
    $base = realpath(__DIR__ . '/storage/private/receipts');
    $path = realpath(__DIR__ . '/' . $relative);
    if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) { http_response_code(404); exit('Receipt file is unavailable.'); }
    $allowed = ['image/jpeg','image/png','image/webp','application/pdf'];
    if (!in_array((string)$receipt['mime_type'], $allowed, true)) { http_response_code(415); exit('Unsupported receipt format.'); }
    log_audit('payment.receipt_viewed', (int)$user['id'], ['receipt_id'=>(int)$id,'order_id'=>(int)$receipt['order_id']]);
    header('Content-Type: ' . $receipt['mime_type']);
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: inline; filename="payment-receipt-' . (int)$id . '.' . (str_contains((string)$receipt['mime_type'],'pdf')?'pdf':(str_contains((string)$receipt['mime_type'],'png')?'png':(str_contains((string)$receipt['mime_type'],'webp')?'webp':'jpg'))) . '"');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    readfile($path); exit;
} catch (Throwable $ex) { http_response_code(500); exit('The receipt could not be retrieved.'); }
