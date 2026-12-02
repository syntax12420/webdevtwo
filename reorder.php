<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-orders.php';
header('Cache-Control: private, no-store, max-age=0');
if (($_SERVER['REQUEST_METHOD']??'GET') !== 'POST') {
    header('Allow: POST');http_response_code(405);exit('Use Quick Reorder in My Orders.');
}
$user = require_login();
if ($user['role'] !== 'customer') { http_response_code(403);exit('Quick Reorder requires a customer account.'); }
require_csrf();
$orderId = filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT);
$token = $_POST['reorder_token']??'';
$orderId = $orderId && $orderId>0 ? (int)$orderId : 0;
try {
    if (!$orderId || !is_string($token) || !preg_match('/\A[a-f0-9]{48}\z/D',$token)) {
        throw new RuntimeException('Refresh My Orders and use Quick Reorder again.');
    }
    $tokenKey = hash('sha256',$token);
    $completed = $_SESSION['quick_reorder_completed'][$tokenKey] ?? null;
    if (is_array($completed) && (int)($completed['expires']??0)>time()
        && (int)($completed['user_id']??0)===(int)$user['id']
        && (int)($completed['result']['order_id']??0)===$orderId) {
        $_SESSION['account_reorder_result'] = $completed['result']+['duplicate'=>true];
        header('Location: account.php#order-'.$orderId,true,303);exit;
    }
    $entry = $_SESSION['quick_reorder_tokens'][$orderId]??null;
    if (!is_array($entry) || (int)($entry['expires']??0)<=time() || (int)($entry['user_id']??0)!==(int)$user['id']
        || !is_string($entry['token']??null) || !hash_equals($entry['token'],$token)) {
        throw new RuntimeException('This reorder link has expired. Refresh My Orders and try again.');
    }
    if (!rate_limit('quick-reorder',(string)$user['id'],30,900)) throw new RuntimeException('Too many reorder attempts. Please wait and try again.');
    $pdo = db();$pdo->beginTransaction();
    $result = customer_reorder_in_transaction($pdo,(int)$user['id'],$orderId);
    $pdo->commit();
    unset($_SESSION['quick_reorder_tokens'][$orderId]);
    if (!is_array($_SESSION['quick_reorder_completed']??null)) $_SESSION['quick_reorder_completed']=[];
    foreach ($_SESSION['quick_reorder_completed'] as $key=>$value) {
        if (!is_array($value) || (int)($value['expires']??0)<=time()) unset($_SESSION['quick_reorder_completed'][$key]);
    }
    $_SESSION['quick_reorder_completed'][$tokenKey] = ['expires'=>time()+1800,'user_id'=>(int)$user['id'],'result'=>$result];
    $_SESSION['account_reorder_result'] = $result;
} catch (Throwable $ex) {
    if (isset($pdo)&&$pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['account_reorder_error'] = $ex instanceof RuntimeException && !($ex instanceof PDOException)
        ? $ex->getMessage() : 'Your cart could not be updated. Please try again.';
}
header('Location: account.php'.($orderId?'#order-'.$orderId:''),true,303);exit;
