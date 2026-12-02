<?php
require_once __DIR__ . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok'=>false,'error'=>'Unsupported request method.']); exit; }
require_csrf();
$pdo = db();
if (!rate_limit('receipt-upload', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 8, 3600)) { http_response_code(429); echo json_encode(['ok'=>false,'error'=>'Too many receipt submissions. Try again later.']); exit; }
$user = current_user();
$orderRef = strtoupper(trim((string)($_POST['order_ref'] ?? '')));
$email = strtolower(trim((string)($_POST['email'] ?? '')));
$phone = trim((string)($_POST['phone'] ?? ''));
if (!preg_match('/^[A-Z0-9-]{6,48}$/', $orderRef) || !filter_var($email, FILTER_VALIDATE_EMAIL)) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'Enter the order reference and matching checkout email.']); exit; }
if (empty($_FILES['receipt']) || !is_array($_FILES['receipt']) || (int)($_FILES['receipt']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'Choose a receipt image or PDF of 5 MB or less.']); exit; }
$file = $_FILES['receipt'];
if ((int)$file['size'] < 1 || (int)$file['size'] > 5 * 1024 * 1024 || !is_uploaded_file((string)$file['tmp_name'])) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'The receipt file must be between 1 byte and 5 MB.']); exit; }
$finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file($file['tmp_name']);
$allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
if (!isset($allowed[$mime])) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'Allowed receipt formats are JPG, PNG, WebP, or PDF.']); exit; }
if (str_starts_with($mime, 'image/') && @getimagesize($file['tmp_name']) === false) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'The uploaded image could not be validated.']); exit; }
$stmt = $pdo->prepare('SELECT id,order_ref,user_id,customer_email,phone,payment_method,payment_status,fulfillment_status FROM orders WHERE order_ref=? LIMIT 1');
$stmt->execute([$orderRef]); $order = $stmt->fetch();
$accountOwns = $user && ($user['role'] ?? '') === 'customer' && $order && !empty($order['user_id']) && (int)$order['user_id'] === (int)$user['id'];
$normalizedPhone=preg_replace('/\D+/','',$phone)??'';$savedPhone=preg_replace('/\D+/','',(string)($order['phone']??''))??'';
$matches = $order && strtolower((string)$order['customer_email']) === $email && $normalizedPhone!=='' && hash_equals($savedPhone,$normalizedPhone);
if (!$order || (!$accountOwns && !$matches)) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'The order could not be verified with the provided details.']); exit; }
if ($order['payment_method'] !== 'gcash' || $order['payment_status'] !== 'pending' || $order['fulfillment_status'] === 'Cancelled') { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'This order is not eligible for a new payment receipt.']); exit; }
$base = __DIR__ . '/storage/private/receipts';
if (!is_dir($base) && !mkdir($base, 0700, true) && !is_dir($base)) { http_response_code(500); echo json_encode(['ok'=>false,'error'=>'Receipt storage is unavailable.']); exit; }
$storedName = bin2hex(random_bytes(24)) . '.' . $allowed[$mime];
$absolute = $base . DIRECTORY_SEPARATOR . $storedName;
if (!move_uploaded_file($file['tmp_name'], $absolute)) { http_response_code(500); echo json_encode(['ok'=>false,'error'=>'The receipt could not be stored.']); exit; }
@chmod($absolute, 0600);
$pdo->beginTransaction();
try {
    $lock = $pdo->prepare('SELECT id,order_ref,payment_status,fulfillment_status,user_id FROM orders WHERE id=? FOR UPDATE'); $lock->execute([$order['id']]); $locked=$lock->fetch();
    if (!$locked || $locked['fulfillment_status']==='Cancelled' || $locked['payment_status']!=='pending') throw new RuntimeException('This order is not currently eligible for a new receipt. Wait for staff review or an explicit retry decision.');
    $pr = $pdo->prepare("SELECT id,status FROM payment_records WHERE order_id=? AND payment_method='gcash' ORDER BY id DESC LIMIT 1 FOR UPDATE"); $pr->execute([$order['id']]); $paymentRecord=$pr->fetch();
    if (!$paymentRecord || !in_array($paymentRecord['status'], ['pending','rejected'], true)) throw new RuntimeException('The related GCash payment-review record is not ready for a receipt.');
    $pdo->prepare("INSERT INTO payment_receipts (order_id,payment_record_id,storage_path,original_name,mime_type,file_size_bytes,status,uploaded_by_user_id,created_at) VALUES (?,?,?, ?,?,?,'pending',?,NOW())")
        ->execute([$order['id'],(int)$paymentRecord['id'],'storage/private/receipts/'.$storedName,substr(basename((string)$file['name']),0,180),$mime,(int)$file['size'],($accountOwns?(int)$user['id']:null)]);
    if ($locked['fulfillment_status']==='Order Received') {
        $pdo->prepare("UPDATE orders SET payment_status='awaiting_verification',fulfillment_status='Processing',status_changed_at=NOW(),updated_at=NOW() WHERE id=?")->execute([$order['id']]);
        $pdo->prepare("INSERT IGNORE INTO order_status_history (order_id,status,note,occurred_at) VALUES (?,'Processing','Payment receipt submitted; awaiting authorized staff review.',NOW())")->execute([$order['id']]);
        notify_order_status($pdo, ['id'=>(int)$order['id'],'order_ref'=>$locked['order_ref'],'user_id'=>$locked['user_id']], 'Processing');
    } else {
        $pdo->prepare("UPDATE orders SET payment_status='awaiting_verification',updated_at=NOW() WHERE id=?")->execute([$order['id']]);
    }
    $pdo->prepare("UPDATE payment_records SET status='awaiting_verification',updated_at=NOW() WHERE id=?")->execute([(int)$paymentRecord['id']]);
    $pdo->prepare("INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (?,?,'pending','awaiting_verification','receipt_submitted',?,NOW())")->execute([(int)$order['id'],(int)$paymentRecord['id'],($accountOwns?(int)$user['id']:null)]);
    if (!empty($locked['user_id'])) create_customer_notification($pdo,(int)$locked['user_id'],'payment_review','Receipt received','Your payment receipt has been received and is awaiting staff review.','order',(int)$order['id'],$orderRef,'receipt-pending:'.(int)$order['id']);
    $pdo->commit();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack(); @unlink($absolute);
    http_response_code(422); echo json_encode(['ok'=>false,'error'=>$ex instanceof RuntimeException ? $ex->getMessage() : 'The receipt could not be saved.']); exit;
}
log_audit('payment.receipt_submitted', $user['id'] ?? null, ['order_ref'=>$orderRef,'mime'=>$mime,'size'=>(int)$file['size']]);
echo json_encode(['ok'=>true,'message'=>'Your receipt was received. Payment remains pending until an authorized staff member reviews it.']);
