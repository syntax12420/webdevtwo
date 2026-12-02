<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
require_once __DIR__ . '/includes/order_workflow.php';
require_once __DIR__ . '/includes/turnaround.php';
$currentUser=current_user();
$error='';$success='';$successTicketRef=null;$order=null;$items=[];$history=[];$shipment=null;
$lookupRef=strtoupper(trim((string)($_POST['order_ref']??$_GET['ref']??'')));
$lookupEmail=strtolower(trim((string)($_POST['email']??$_GET['email']??'')));
$lookupPhone=trim((string)($_POST['phone']??''));
try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        require_csrf(); $action=(string)($_POST['action']??'lookup');
        if ($action==='cancel_order') {
            if(!filter_var($lookupEmail,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Enter the checkout email address.');
            if(!rate_limit('order-track-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),30,900)||!rate_limit('order-cancel',$lookupRef.'|'.$lookupEmail.'|'.($_SERVER['REMOTE_ADDR']??''),6,900))throw new RuntimeException('Too many attempts. Please wait and try again.');
            $pdo=db();$pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM orders WHERE order_ref=? AND LOWER(customer_email)=? LIMIT 1 FOR UPDATE');$q->execute([$lookupRef,$lookupEmail]);$found=$q->fetch();
            $isOwner=$currentUser&&$currentUser['role']==='customer'&&!empty($found['user_id'])&&(int)$found['user_id']===(int)$currentUser['id'];
            $savedPhone=preg_replace('/\D+/','',(string)($found['phone']??''))??'';$inputPhone=preg_replace('/\D+/','',$lookupPhone)??'';
            if(!$found||(!$isOwner&&($inputPhone===''||!hash_equals($savedPhone,$inputPhone))))throw new RuntimeException('The order could not be verified with those details.');
            $result=cancel_order_in_transaction($pdo,(int)$found['id'],$isOwner?(int)$currentUser['id']:null,'Customer requested cancellation before shipment.');$pdo->commit();
            $success='The order was cancelled. If it had an approved/collected payment, a separate refund review has been created; no money was transferred automatically.';
        } elseif ($action==='return_request') {
            if(!filter_var($lookupEmail,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Enter the checkout email address.');
            $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
            if(!rate_limit('return-request-ip',$ip,25,900)||!rate_limit('return-request',$lookupRef.'|'.$lookupEmail.'|'.$ip,5,3600))throw new RuntimeException('Too many return/refund requests for this order. Please wait before trying again.');
            $pdo=db();$pdo->beginTransaction();
            $q=$pdo->prepare('SELECT * FROM orders WHERE order_ref=? AND LOWER(customer_email)=? LIMIT 1 FOR UPDATE');$q->execute([$lookupRef,$lookupEmail]);$found=$q->fetch();
            if(!$found)throw new RuntimeException('The order could not be verified with those details.');
            $accountOwner=$currentUser&&($currentUser['role']??'')==='customer'&&!empty($found['user_id'])&&(int)$found['user_id']===(int)$currentUser['id'];
            if(!empty($found['user_id'])&&!$accountOwner)throw new RuntimeException('This order is associated with a customer account. Sign in to that account to submit the request. Guest orders cannot be linked to a different account.');
            if(!$accountOwner){
                $savedPhone=preg_replace('/\D+/','',(string)($found['phone']??''))??'';$inputPhone=preg_replace('/\D+/','',$lookupPhone)??'';
                if($savedPhone===''||$inputPhone===''||!hash_equals($savedPhone,$inputPhone))throw new RuntimeException('Verify the phone number used at checkout to submit a return/refund request.');
            }
            if(!in_array($found['fulfillment_status'],['Shipped','In Transit','Delivered'],true))throw new RuntimeException('Return / Refund Requests are available after an order is shipped. Cancel eligible unshipped orders instead.');
            $active=$pdo->prepare("SELECT id,refund_ref,ticket_id FROM refund_requests WHERE order_id=? AND review_status IN ('pending','information_requested') ORDER BY id DESC LIMIT 1 FOR UPDATE");$active->execute([(int)$found['id']]);$existing=$active->fetch();
            if($existing){if(!empty($existing['ticket_id'])){$tr=$pdo->prepare('SELECT ticket_ref FROM tickets WHERE id=?');$tr->execute([(int)$existing['ticket_id']]);$successTicketRef=$tr->fetchColumn()?:null;}$pdo->commit();$success='There is already an open refund review for this order (' . $existing['refund_ref'] . ').';}
            else {
                $customerUserId=$accountOwner?(int)$currentUser['id']:null;
                $authorName=$accountOwner?$currentUser['full_name']:$found['customer_name'];
                $authorEmail=$accountOwner?$currentUser['email']:$found['customer_email'];
                $route=$pdo->prepare('SELECT queue_label FROM category_routes WHERE category=?');$route->execute(['Refund Request']);$queue=(string)($route->fetchColumn()?:'Refund Support');$ticketRef=make_reference('BPT-TK',8);$refundRef=make_reference('BPT-RF',8);
                $pdo->prepare("INSERT INTO tickets (ticket_ref,order_id,customer_user_id,customer_name,customer_email,subject,category,status,customer_replied,assigned_to_user_id,queue_label,created_at,updated_at) VALUES (?,?,?,?,?,'Return / Refund Request','Refund Request','New',0,NULL,?,NOW(),NOW())")->execute([$ticketRef,(int)$found['id'],$customerUserId,$found['customer_name'],$found['customer_email'],$queue]);
                $ticketId=(int)$pdo->lastInsertId();$successTicketRef=$ticketRef;$initialMessage='A return or refund review was requested for order '.$found['order_ref'].'. No refund has been processed automatically.';
                $pdo->prepare("INSERT INTO ticket_messages (ticket_id,sender_type,sender_user_id,author_name,author_email,message_text,created_at) VALUES (?,'customer',?,?,?, ?,NOW())")->execute([$ticketId,$customerUserId,$authorName,$authorEmail,$initialMessage]);
                $pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,new_value,created_at) VALUES (?,'status_changed','New',NOW())")->execute([$ticketId]);
                $pdo->prepare("INSERT INTO refund_requests (refund_ref,order_id,ticket_id,customer_user_id,request_type,review_status,created_at,updated_at) VALUES (?,?,?,?,'return_and_refund','pending',NOW(),NOW())")->execute([$refundRef,(int)$found['id'],$ticketId,$customerUserId]);$refundId=(int)$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO refund_review_events (refund_request_id,old_status,new_status,decision_message,actor_user_id,created_at) VALUES (?,NULL,'pending','Customer requested a return/refund review.',NULL,NOW())")->execute([$refundId]);
                if($customerUserId)create_customer_notification($pdo,$customerUserId,'refund_request_created','Return / Refund Request Received','Your request '.$refundRef.' has been saved for staff review. No funds have been transferred.','refund',$refundId,$refundRef,'refund-created:'.$refundId);
                $pdo->commit();log_audit('refund.request_created',$customerUserId,['refund_ref'=>$refundRef,'order_ref'=>$found['order_ref'],'submission_type'=>$accountOwner?'account_order':'verified_guest_order']);$success='Your request '.$refundRef.' was saved for staff review. No funds have been transferred.';
            }
        }
    }
    if($lookupRef!==''&&$lookupEmail!==''&&filter_var($lookupEmail,FILTER_VALIDATE_EMAIL)){
        if(!rate_limit('order-track-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),30,900)||!rate_limit('order-track',$lookupRef.'|'.$lookupEmail.'|'.($_SERVER['REMOTE_ADDR']??''),8,900))throw new RuntimeException('Too many tracking attempts. Please wait and try again.');
        $pdo=db();$s=$pdo->prepare('SELECT * FROM orders WHERE order_ref=? AND LOWER(customer_email)=? LIMIT 1');$s->execute([$lookupRef,$lookupEmail]);$order=$s->fetch();
        if($order){advance_order_statuses((int)$order['id']);$s->execute([$lookupRef,$lookupEmail]);$order=$s->fetch();$it=$pdo->prepare('SELECT product_name,variant_label,variant_attributes_json,image_path,unit_price,quantity,line_total FROM order_items WHERE order_id=? ORDER BY id');$it->execute([(int)$order['id']]);$items=$it->fetchAll();$hs=$pdo->prepare('SELECT status,note,occurred_at FROM order_status_history WHERE order_id=? ORDER BY occurred_at,id');$hs->execute([(int)$order['id']]);$history=$hs->fetchAll();if(in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered'],true)){$ss=$pdo->prepare('SELECT shipment_ref,courier_name,courier_tracking_number,shipped_at FROM shipment_records WHERE order_id=? LIMIT 1');$ss->execute([(int)$order['id']]);$shipment=$ss->fetch()?:null;}}
        else $error='The order could not be verified with those details. Check the reference and checkout email.';
    }
} catch(Throwable $ex){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();if($ex instanceof RuntimeException)$error=$ex->getMessage();else $error='Tracking is temporarily unavailable. Check the local database setup.';}
$isOwner=$currentUser&&($currentUser['role']??'')==='customer'&&$order&&!empty($order['user_id'])&&(int)$order['user_id']===(int)$currentUser['id'];
$canCancel=$order&&!in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered','Cancelled'],true);
$canRequestReturn=$order&&in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered'],true)&&($isOwner||empty($order['user_id']));
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Track Order - <?=e(APP_NAME)?></title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"></head><body><header class="app-header"><a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a><nav><a href="shop.php">Shop</a><a href="contact.php">Contact Us</a><?php if($currentUser&&$currentUser['role']==='customer'):?><?php render_customer_notifications($currentUser); ?><a href="account.php">My Account</a><?php else:?><a href="login.php?next=account.php">Sign In</a><?php endif;?></nav></header><main class="app-page"><section class="app-panel narrow"><p class="eyebrow">Order status</p><h1>Track Your Order</h1><p>Enter your order reference and the email address used at checkout. Order history is retrieved from saved records. Some guest order actions also require the phone number saved at checkout. Courier tracking is shown only after shipment.</p><?php if($error):?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif;?><?php if($success):?><div class="form-success" role="status"><?=e($success)?><?php if($successTicketRef):?><p>Support ticket reference: <strong><?=e($successTicketRef)?></strong></p><a class="primary-button" href="ticket.php?ref=<?=rawurlencode($successTicketRef)?>">Open Support Ticket</a><?php endif;?></div><?php endif;?><form method="post" class="app-form"><?=csrf_field()?><input type="hidden" name="action" value="lookup"><label for="order_ref">Order Reference</label><input id="order_ref" name="order_ref" required maxlength="48" value="<?=e($lookupRef)?>" placeholder="BBPT-…"><label for="email">Checkout Email Address</label><input id="email" name="email" type="email" required maxlength="254" value="<?=e($lookupEmail)?>"><button class="primary-button" type="submit">Find Order</button></form>
<?php if($order):?><hr><div class="ticket-heading"><div><span class="muted-label">Order</span><strong><?=e($order['order_ref'])?></strong></div><span class="status-pill"><?=e($order['fulfillment_status'])?></span></div><p>Payment method: <strong><?=e(strtoupper($order['payment_method']))?></strong> · Payment state: <strong><?=e(str_replace('_',' ',$order['payment_status']))?></strong></p><p>Placed <?=e($order['created_at'])?></p><div class="order-line-list"><?php foreach($items as $item):?><div><span><?=e($item['product_name'])?><?=!empty($item['variant_label'])?' · '.e($item['variant_label']):''?> × <?= (int)$item['quantity']?></span><strong>₱<?=number_format((float)$item['line_total'],2)?></strong></div><?php endforeach;?></div><div class="order-total-lines"><div><span>Subtotal</span><span>₱<?=number_format((float)$order['subtotal'],2)?></span></div><div><span>Shipping</span><span>₱<?=number_format((float)$order['shipping_fee'],2)?></span></div><div><strong>Total</strong><strong>₱<?=number_format((float)$order['total'],2)?></strong></div></div><?php if($shipment&&in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered'],true)):?><section class="app-panel"><h2>Shipment</h2><p><strong>BPT shipment reference:</strong> <?=e($shipment['shipment_ref'])?></p><p><strong>Courier:</strong> <?=e($shipment['courier_name']??'—')?></p><p><strong>Courier tracking number:</strong> <?=e($shipment['courier_tracking_number']??'Not available')?></p><p><small>Courier tracking is separate from the internal BPT reference.</small></p></section><?php endif;?><p><a class="secondary-button" href="receipt.php?ref=<?=rawurlencode((string)$order['order_ref'])?>">View / Print Receipt</a></p><section class="app-panel" aria-label="Estimated turnaround time"><h2>Estimated Turnaround Time</h2><p><?=e(order_turnaround_text($order))?></p></section><h2>Status History</h2><ol class="tracking-history"><?php foreach($history as $step):?><li><strong><?=e($step['status'])?></strong><time><?=e($step['occurred_at'])?></time><?php if($step['note']):?><p><?=e($step['note'])?></p><?php endif;?></li><?php endforeach;?></ol>
<?php if($order['payment_method']==='gcash'&&$order['payment_status']==='pending'&&$order['fulfillment_status']!=='Cancelled'):?><section class="return-request"><h2>Submit GCash Receipt</h2><p>Your receipt will be reviewed by staff. Receipt submission is not payment verification; a reviewer must record the outcome.</p><form id="track-receipt-form" class="app-form" method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="order_ref" value="<?=e($order['order_ref'])?>"><input type="hidden" name="email" value="<?=e($order['customer_email'])?>"><?php if(!$isOwner):?><label for="receipt-phone">Phone number used at checkout</label><input id="receipt-phone" name="phone" type="tel" maxlength="30" autocomplete="tel" required><?php else:?><input type="hidden" name="phone" value=""><?php endif;?><label for="track-receipt-file">Receipt image or PDF (up to 5 MB)</label><input id="track-receipt-file" name="receipt" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required><button class="primary-button" type="submit">Submit Receipt for Review</button><p id="track-receipt-result" role="status"></p></form></section><?php endif;?>
<?php if($canCancel):?><section class="return-request"><h2>Cancel Order</h2><p>Orders can be cancelled before shipment. A cancellation does not automatically transfer a refund.<?php if(!$isOwner):?> Verify with the phone number saved at checkout.<?php endif;?></p><form method="post" class="app-form"><?=csrf_field()?><input type="hidden" name="action" value="cancel_order"><input type="hidden" name="order_ref" value="<?=e($order['order_ref'])?>"><input type="hidden" name="email" value="<?=e($order['customer_email'])?>"><?php if(!$isOwner):?><label for="phone">Phone number used at checkout</label><input id="phone" name="phone" type="tel" maxlength="30" required><?php endif;?><button type="submit" class="secondary-button">Cancel This Order</button></form></section><?php endif;?>
<?php if(in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered'],true)):?><section class="return-request"><h2>Return / Refund Requests</h2><p>Requests are reviewed by staff. No transfer of funds occurs automatically.</p><?php if($canRequestReturn):?><form method="post" class="app-form"><?=csrf_field()?><input type="hidden" name="action" value="return_request"><input type="hidden" name="order_ref" value="<?=e($order['order_ref'])?>"><input type="hidden" name="email" value="<?=e($order['customer_email'])?>"><?php if(!$isOwner):?><label for="return-phone">Phone number used at checkout</label><input id="return-phone" name="phone" type="tel" maxlength="30" autocomplete="tel" required><?php endif;?><button class="primary-button" type="submit">Create Return / Refund Request</button></form><?php elseif(!empty($order['user_id'])&&!$isOwner):?><p>This order is associated with a customer account. Sign in to that account to submit a return/refund request. Guest orders cannot be attached to another account.</p><?php endif;?></section><?php endif;?><?php endif;?></section></main><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
<script>
(() => {
  const form = document.getElementById('track-receipt-form');
  if (!form) return;
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const file = form.querySelector('[name="receipt"]')?.files?.[0];
    const result = document.getElementById('track-receipt-result');
    const button = form.querySelector('button[type="submit"]');
    if (!file || file.size < 1 || file.size > 5 * 1024 * 1024) { result.textContent = 'Choose a receipt file up to 5 MB.'; return; }
    button.disabled = true;
    try {
      const response = await fetch('payment-receipt.php', {method:'POST', credentials:'same-origin', headers:{Accept:'application/json'}, body:new FormData(form)});
      const data = await response.json().catch(() => ({ok:false,error:'Unexpected server response.'}));
      if (!response.ok || !data.ok) throw new Error(data.error || 'Receipt submission failed.');
      result.textContent = data.message;
      result.className = 'form-success';
      form.querySelector('input[type="file"]').disabled = true;
      button.disabled = true;
    } catch (error) {
      result.textContent = error.message;
      result.className = 'form-alert';
      button.disabled = false;
    }
  });
})();
</script>
</body></html>
