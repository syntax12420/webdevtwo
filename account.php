<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
require_once __DIR__ . '/includes/refunds.php';
require_once __DIR__ . '/includes/customer-orders.php';
$user=require_login();
if ($user['role']!=='customer') { header('Location: admin.php'); exit; }
$orders=[];$itemsByOrder=[];$reviewKeys=[];$refundRequests=[];$refundByOrder=[];$shipmentsByOrder=[];$error='';
$refundError='';$refundDraftOrderId=0;$refundDraftReason='';
$refundSuccess=(string)($_SESSION['account_refund_success']??'');
unset($_SESSION['account_refund_success']);
$reorderResult=$_SESSION['account_reorder_result']??null;
$reorderError=(string)($_SESSION['account_reorder_error']??'');
unset($_SESSION['account_reorder_result'],$_SESSION['account_reorder_error']);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf();
    try {
        if (($_POST['action']??null)!=='request_refund') throw new RuntimeException('Unknown account action.');
        $orderId=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT);
        if (!$orderId || $orderId<1) throw new RuntimeException('Choose a valid order.');
        $refundDraftOrderId=(int)$orderId;
        $reason=$_POST['reason']??'';
        if (!is_string($reason)) throw new RuntimeException('Enter a refund reason as text.');
        $refundDraftReason=substr($reason,0,8000);
        // Rate limits own their transaction and must run before the order lock.
        if (!rate_limit('account-refund',(string)$user['id'],30,900)
            || !rate_limit('account-refund-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),30,900)) {
            throw new RuntimeException('Too many refund attempts. Please wait before trying again.');
        }
        $pdo=db();$pdo->beginTransaction();
        $find=$pdo->prepare('SELECT * FROM orders WHERE id=? AND user_id=? FOR UPDATE');
        $find->execute([(int)$orderId,(int)$user['id']]);$ownedOrder=$find->fetch();
        if (!$ownedOrder) throw new RuntimeException('This order is not available for a refund request.');
        if ($ownedOrder['fulfillment_status']!=='Delivered') throw new RuntimeException('Refund requests from order history are available for delivered orders only.');
        $result=submit_customer_refund_in_transaction($pdo,$ownedOrder,$user,$reason,'refund');
        $pdo->commit();
        $_SESSION['account_refund_success']=$result['created']
            ? 'Your refund request '.$result['refund_ref'].' was submitted for staff review.'
            : 'A refund request already exists for this order ('.$result['refund_ref'].').';
        header('Location: account.php#refund-'.(int)$result['id'],true,303);exit;
    } catch (Throwable $ex) {
        if (isset($pdo)&&$pdo->inTransaction()) $pdo->rollBack();
        $refundError=$ex instanceof RuntimeException && !($ex instanceof PDOException)
            ? $ex->getMessage() : 'Your refund request could not be saved. Please try again.';
    }
}
try {  $pdo=db();$s=$pdo->prepare('SELECT * FROM orders WHERE user_id=? ORDER BY created_at DESC LIMIT 100');$s->execute([$user['id']]);$orders=$s->fetchAll();if($orders){$ids=array_map(fn($o)=>(int)$o['id'],$orders);$marks=implode(',',array_fill(0,count($ids),'?'));$i=$pdo->prepare("SELECT oi.*,p.slug FROM order_items oi LEFT JOIN products p ON p.id=oi.product_id WHERE oi.order_id IN ($marks) ORDER BY oi.id");$i->execute($ids);foreach($i->fetchAll() as $item){$itemsByOrder[$item['order_id']][]=$item;}$r=$pdo->prepare("SELECT order_id,product_id FROM product_reviews WHERE user_id=? AND order_id IN ($marks)");$r->execute(array_merge([$user['id']],$ids));foreach($r->fetchAll() as $row)$reviewKeys[$row['order_id'].'-'.$row['product_id']]=true;$sh=$pdo->prepare("SELECT * FROM shipment_records WHERE order_id IN ($marks)");$sh->execute($ids);foreach($sh->fetchAll() as $shipment)$shipmentsByOrder[(int)$shipment['order_id']]=$shipment;}$rr=$pdo->prepare("SELECT rr.*,o.order_ref,o.customer_email,o.fulfillment_status FROM refund_requests rr JOIN orders o ON o.id=rr.order_id WHERE rr.customer_user_id=? ORDER BY rr.created_at DESC LIMIT 100");$rr->execute([(int)$user['id']]);$refundRequests=$rr->fetchAll();
    if($orders) {
        $activeRefunds=$pdo->prepare("SELECT id,order_id,refund_ref,review_status FROM refund_requests WHERE customer_user_id=? AND order_id IN ($marks) AND review_status IN ('pending','information_requested','approved') ORDER BY id DESC");
        $activeRefunds->execute(array_merge([(int)$user['id']],$ids));
        foreach($activeRefunds->fetchAll() as $request) {
            $oid=(int)$request['order_id'];
            if(!isset($refundByOrder[$oid]))$refundByOrder[$oid]=$request;
        }
    }
}
catch(Throwable $ex){$error='Orders could not be loaded. Verify the local database setup.';}
$localTestPayments=local_card_test_order_ids(db(),array_column($orders,'id'));
foreach($refundRequests as $request) {
    $oid=(int)$request['order_id'];
    if (!isset($refundByOrder[$oid])) $refundByOrder[$oid]=$request;
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My Account - <?=e(APP_NAME)?></title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css?v=<?= (int)filemtime(__DIR__ . '/site-ui.css') ?>"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><header class="app-header"><a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a><nav><a href="shop.php">Shop</a><a href="track.php">Track Order</a><a href="contact.php">Contact Us</a><?php render_customer_notifications($user); ?><a href="change-password.php">Change Password</a><a href="logout.php">Sign Out</a></nav></header><main class="app-page"><section class="app-panel"><div class="page-heading"><div><p class="eyebrow">Customer Account</p><h1>Hello, <?=e($user['full_name'])?></h1><p>Your cart and order history are stored with your account.</p></div><a class="primary-link" href="shop.php">Continue Shopping</a></div><?php if(isset($_GET['welcome'])):?><div class="form-success">Your customer account has been created.</div><?php endif;?><?php if($error):?><div class="form-alert"><?=e($error)?></div><?php endif;?><?php if($refundSuccess):?><div class="form-success" role="status"><?=e($refundSuccess)?></div><?php endif;?>
<?php if($refundError):?><div class="form-alert" role="alert"><?=e($refundError)?></div><?php endif;?>
<?php if($reorderError):?><div class="form-alert order-reorder-feedback" role="alert"><?=e($reorderError)?></div><?php endif;?>
<?php if(is_array($reorderResult)):?>
<section class="<?=$reorderResult['added_units']?'form-success':'form-alert'?> order-reorder-feedback" role="status">
  <strong><?=!empty($reorderResult['duplicate'])?'This reorder was already processed.':((int)$reorderResult['added_units'].' unit'.((int)$reorderResult['added_units']===1?'':'s').' added to your cart.')?></strong>
  <p>Order <?=e($reorderResult['order_ref'])?>. Current catalog prices apply; review your cart before placing a new order.</p>
  <?php if(!empty($reorderResult['notes'])):?><ul><?php foreach($reorderResult['notes'] as $note):?><li><?=e($note)?></li><?php endforeach;?></ul><?php endif;?>
  <a class="secondary-button" href="checkout.php">Review Cart / Checkout</a> <a class="secondary-button" href="shop.php">Continue Shopping</a>
</section>
<?php endif;?>
<h2>My Orders</h2><?php if(!$orders):?><p>You have no saved orders yet. Guest orders are tracked with the order reference and email used at checkout.</p><?php endif;?><?php foreach($orders as $order):?><article class="order-card" id="order-<?= (int)$order['id'] ?>"><div class="order-card-heading"><div><span class="muted-label">Order reference</span><strong><?=e($order['order_ref'])?></strong><small><?=e($order['created_at'])?></small></div><span class="status-pill status-<?=e(strtolower(str_replace(' ','-',$order['fulfillment_status'])))?>"><?=e($order['fulfillment_status'])?></span></div><p>Payment: <?=e($order['payment_method']==='card'?'Credit/Debit Card':strtoupper($order['payment_method']))?> · <?=e(isset($localTestPayments[(int)$order['id']])?'Payment Approved':str_replace('_',' ',$order['payment_status']))?></p><?php if(isset($localTestPayments[(int)$order['id']])):?><p class="muted-note">Demo mode &mdash; no real charge</p><?php endif;?><div class="order-line-list"><?php foreach($itemsByOrder[$order['id']]??[] as $item):?><div class="account-order-item"><span><?=e($item['product_name'])?> × <?= (int)$item['quantity']?></span><strong>₱<?=number_format((float)$item['line_total'],2)?></strong></div><?php if($order['fulfillment_status']==='Delivered' && !empty($item['product_id']) && empty($reviewKeys[$order['id'].'-'.$item['product_id']])):?><form class="review-form" data-order-ref="<?=e($order['order_ref'])?>" data-slug="<?=e($item['slug']??$item['product_slug'])?>"><strong>Review <?=e($item['product_name'])?></strong><fieldset class="review-rating-fieldset"><legend>Rating</legend><div class="review-star-options" tabindex="-1" role="radiogroup" aria-label="Rating out of five stars"><?php for($n=1;$n<=5;$n++):?><label class="review-star-option" data-rating="<?=$n?>"><input type="radio" name="rating" value="<?=$n?>" required><span class="review-star-glyph" aria-hidden="true">★</span><span class="visually-hidden"><?=$n?> star<?=$n>1?'s':''?> out of 5</span></label><?php endfor;?></div></fieldset><label>Your review <textarea name="review_text" rows="2" maxlength="2000" required></textarea></label><button type="submit" class="primary-button review-submit-button">Save Review</button><span class="review-result" role="status"></span></form><?php elseif(!empty($reviewKeys[$order['id'].'-'.$item['product_id']])):?><p class="review-saved">Review submitted for this item.</p><?php endif;?><?php endforeach;?></div><div class="order-total-lines"><div><span>Subtotal</span><span>₱<?=number_format((float)$order['subtotal'],2)?></span></div><div><span>Shipping</span><span>₱<?=number_format((float)$order['shipping_fee'],2)?></span></div><div><strong>Total</strong><strong>₱<?=number_format((float)$order['total'],2)?></strong></div></div><?php if(isset($shipmentsByOrder[(int)$order['id']])&&in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered'],true)):?><div class="order-shipment-details"><strong>BPT shipment reference:</strong> <?=e($shipmentsByOrder[(int)$order['id']]['shipment_ref'])?><br><strong>Courier:</strong> <?=e($shipmentsByOrder[(int)$order['id']]['courier_name']??'—')?><br><strong>Courier tracking number:</strong> <?=e($shipmentsByOrder[(int)$order['id']]['courier_tracking_number']??'Not available')?></div><?php endif;?><div class="account-order-actions"><?php if($order['fulfillment_status']==='Delivered'):?><a class="secondary-button download-invoice-button" href="invoice.php?ref=<?=rawurlencode((string)$order['order_ref'])?>" download>Download PDF Invoice</a><?php endif;?><?php if(in_array($order['fulfillment_status'],['Delivered','Cancelled'],true)):?><form method="post" action="reorder.php" class="quick-reorder-form" data-quick-reorder><?=csrf_field()?><input type="hidden" name="order_id" value="<?=(int)$order['id']?>"><input type="hidden" name="reorder_token" value="<?=e(customer_reorder_token((int)$order['id']))?>"><button class="secondary-button" type="submit">Quick Reorder</button></form><?php endif;?><a class="secondary-button" href="receipt.php?ref=<?=rawurlencode((string)$order['order_ref'])?>">View / Print Receipt</a><a class="secondary-button account-track-button" href="track.php?ref=<?=rawurlencode($order['order_ref'])?>&amp;email=<?=rawurlencode($order['customer_email'])?>">View Tracking, Cancel Eligible Order, or Request Return / Refund</a></div>
<?php if($order['fulfillment_status']==='Delivered'):
    $existingRefund=$refundByOrder[(int)$order['id']]??null;
    $hasRefund=$existingRefund&&in_array($existingRefund['review_status'],['pending','information_requested','approved'],true);
?>
<?php if($hasRefund):?>
<p class="account-refund-status">Refund request <?=e($existingRefund['refund_ref'])?>: <strong><?=e(str_replace('_',' ',$existingRefund['review_status']))?></strong>. <a href="#refund-<?=(int)$existingRefund['id']?>">View request</a></p>
<?php else:?>
<details class="account-refund-request"<?=$refundDraftOrderId===(int)$order['id']&&$refundError!==''?' open':''?>>
<summary class="secondary-button">Request Refund</summary>
<form method="post" action="account.php#order-<?=(int)$order['id']?>" class="app-form">
<?=csrf_field()?>
<input type="hidden" name="action" value="request_refund">
<input type="hidden" name="order_id" value="<?=(int)$order['id']?>">
<label for="refund-reason-<?=(int)$order['id']?>">Reason for your refund request</label>
<textarea id="refund-reason-<?=(int)$order['id']?>" name="reason" rows="4" maxlength="2000" required aria-describedby="refund-help-<?=(int)$order['id']?>"><?=$refundDraftOrderId===(int)$order['id']?e($refundDraftReason):''?></textarea>
<p id="refund-help-<?=(int)$order['id']?>" class="muted-note">Explain the issue in up to 2,000 characters. Staff will review your request; submitting it does not automatically issue a payment.</p>
<button type="submit" class="primary-button">Submit Refund Request</button>
</form>
</details>
<?php endif;?>
<?php endif;?>
</article><?php endforeach;?><section class="app-panel"><h2>My Return / Refund Requests</h2><?php if(!$refundRequests):?><p>No return or refund requests have been created for your account orders.</p><?php else:?><div class="table-wrap"><table><thead><tr><th>Request</th><th>Order</th><th>Status</th><th>Review message</th></tr></thead><tbody><?php foreach($refundRequests as $rr):?><tr id="refund-<?=(int)$rr['id']?>"><td><?=e($rr['refund_ref'])?><small><?=e($rr['created_at'])?></small></td><td><a href="track.php?ref=<?=rawurlencode($rr['order_ref'])?>&email=<?=rawurlencode($rr['customer_email'])?>"><?=e($rr['order_ref'])?></a></td><td><?=e(str_replace('_',' ',$rr['review_status']))?></td><td><?=e($rr['decision_message']??'Awaiting staff review')?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section></section></main><script>
(()=>{
  const token=document.querySelector('meta[name="csrf-token"]')?.content||'';
  const updateStars=(container,rating,mode)=>{
    if(!container)return;
    container.querySelectorAll('.review-star-option').forEach(label=>{
      const active=Number(label.dataset.rating)<=Number(rating||0);
      label.classList.toggle(mode==='preview'?'is-preview':'is-active',active);
      if(mode==='selected')label.classList.remove('is-preview');
    });
  };
  document.querySelectorAll('.review-star-options').forEach(container=>{
    const form=container.closest('form');
    const selected=()=>container.querySelector('[name="rating"]:checked')?.value||'0';
    container.querySelectorAll('.review-star-option').forEach(label=>{
      label.addEventListener('pointerenter',()=>updateStars(container,label.dataset.rating,'preview'));
      label.addEventListener('focusin',()=>updateStars(container,label.dataset.rating,'preview'));
    });
    container.addEventListener('pointerleave',()=>updateStars(container,selected(),'selected'));
    container.addEventListener('focusout',event=>{
      if(!container.contains(event.relatedTarget))updateStars(container,selected(),'selected');
    });
    container.addEventListener('change',event=>{
      if(event.target.matches('[name="rating"]'))updateStars(container,selected(),'selected');
    });
    form?.addEventListener('reset',()=>window.requestAnimationFrame(()=>updateStars(container,'0','selected')));
  });
  document.querySelectorAll('.review-form').forEach(form=>form.addEventListener('submit',async event=>{
    event.preventDefault();
    const result=form.querySelector('.review-result');
    const button=form.querySelector('button[type="submit"]');
    const selectedRating=form.querySelector('[name="rating"]:checked');
    if(!selectedRating){result.textContent='Choose a star rating from one to five.';form.querySelector('.review-star-options')?.focus();return;}
    const originalLabel=button.textContent;
    button.disabled=true;button.setAttribute('aria-busy','true');button.textContent='Saving Review…';
    result.textContent='';result.classList.remove('is-error','is-success');
    try{
      const response=await fetch('api.php?action=review_create',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':token},body:JSON.stringify({order_ref:form.dataset.orderRef,slug:form.dataset.slug,rating:selectedRating.value,review_text:form.querySelector('[name="review_text"]').value})});
      const data=await response.json();
      if(!response.ok||!data.ok)throw new Error(data.error||'Review could not be saved.');
      result.textContent=data.message;result.classList.add('is-success');form.reset();
    }catch(error){result.textContent=error.message;result.classList.add('is-error');}
    finally{button.disabled=false;button.removeAttribute('aria-busy');button.textContent=originalLabel;}
  }));
})();
</script><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
<script src="customer-orders.js?v=<?= (int)filemtime(__DIR__ . '/customer-orders.js') ?>" defer></script></body></html>
