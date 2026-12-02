<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/invoice-pdf.php';
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {
        header('Allow: GET');http_response_code(405);throw new RuntimeException('Use the invoice download link in My Orders.');
    }
    $input=$_GET['ref']??'';
    $reference=is_string($input)?strtoupper(trim($input)):'';
    if(!preg_match('/\A[A-Z0-9-]{6,48}\z/D',$reference)){http_response_code(404);throw new RuntimeException('Invoice unavailable.');}
    if(!rate_limit('invoice-download-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),60,900)) {
        http_response_code(429);throw new RuntimeException('Too many invoice requests. Please try again later.');
    }
    $viewer=current_user();$pdo=db();
    $find=$pdo->prepare('SELECT * FROM orders WHERE order_ref=? LIMIT 1');$find->execute([$reference]);$order=$find->fetch();
    $owner=$viewer&&($viewer['role']??'')==='customer'&&$order&&!empty($order['user_id'])&&(int)$order['user_id']===(int)$viewer['id'];
    $staff=$viewer&&($viewer['role']??'')!=='customer'&&has_permission('orders.view',$viewer);
    $grants=$_SESSION['receipt_order_grants']??null;
    $guest=$order&&empty($order['user_id'])&&is_array($grants)&&(int)($grants[(int)$order['id']]??0)>time();
    if(!$order||(!$owner&&!$staff&&!$guest)||$order['fulfillment_status']!=='Delivered') {
        http_response_code(404);throw new RuntimeException('Invoice unavailable. Completed account orders require the owner to sign in. For a guest order, verify access through View / Print Receipt first.');
    }
    if(!$owner&&!$guest&&!has_permission('customers.view',$viewer)) {
        $order['customer_name']='Customer information restricted';
        foreach(['customer_email','phone','address','barangay','city','zip_code'] as $key)$order[$key]='';
    }
    $find=$pdo->prepare('SELECT product_name,variant_label,quantity,unit_price,line_total FROM order_items WHERE order_id=? ORDER BY id');
    $find->execute([(int)$order['id']]);$items=$find->fetchAll();
    $paymentQuery=$pdo->prepare('SELECT status,safe_details_json FROM payment_records WHERE order_id=? ORDER BY id DESC LIMIT 1');
    $paymentQuery->execute([(int)$order['id']]);$payment=$paymentQuery->fetch()?:null;
    $details=json_decode((string)($payment['safe_details_json']??'{}'),true);
    $order['_invoice_test_payment']=$order['payment_method']==='card'&&$order['payment_status']==='approved'
        &&($payment['status']??'')==='approved'&&is_array($details)&&($details['provider']??'')==='paymongo'
        &&($details['provider_confirmation']??false)===true&&($details['livemode']??null)===false;
    $order['_invoice_local_simulation']=$order['payment_method']==='card'&&$order['payment_status']==='approved'
        &&($payment['status']??'')==='approved'&&local_card_simulation_metadata($details);
    session_write_close();
    $pdf=(new CustomerInvoicePdf($reference))->render($order,$items);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="invoice-'.$reference.'.pdf"');
    header('Content-Length: '.strlen($pdf));echo $pdf;exit;
} catch(Throwable $ex) {
    if(http_response_code()<400)http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $message=$ex instanceof RuntimeException&&!($ex instanceof PDOException)?$ex->getMessage():'The invoice could not be generated. Please try again later.';
    if(http_response_code()===500)error_log('WBDV invoice generation failed ['.get_class($ex).'].');
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Invoice unavailable</title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><main class="app-page"><section class="app-panel narrow"><h1>Invoice unavailable</h1><p role="alert"><?=e($message)?></p><p><a href="account.php">My Orders</a> · <a href="receipt.php">Verify a guest receipt</a></p></section></main></body></html><?php
}
