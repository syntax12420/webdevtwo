<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
$user=require_login();
if ($user['role']!=='customer') { header('Location: admin.php'); exit; }
$orders=[];$itemsByOrder=[];$reviewKeys=[];$refundRequests=[];$shipmentsByOrder=[];$error='';
try { advance_order_statuses(); $pdo=db();$s=$pdo->prepare('SELECT * FROM orders WHERE user_id=? ORDER BY created_at DESC LIMIT 100');$s->execute([$user['id']]);$orders=$s->fetchAll();if($orders){$ids=array_map(fn($o)=>(int)$o['id'],$orders);$marks=implode(',',array_fill(0,count($ids),'?'));$i=$pdo->prepare("SELECT oi.*,p.slug FROM order_items oi LEFT JOIN products p ON p.id=oi.product_id WHERE oi.order_id IN ($marks) ORDER BY oi.id");$i->execute($ids);foreach($i->fetchAll() as $item){$itemsByOrder[$item['order_id']][]=$item;}$r=$pdo->prepare("SELECT order_id,product_id FROM product_reviews WHERE user_id=? AND order_id IN ($marks)");$r->execute(array_merge([$user['id']],$ids));foreach($r->fetchAll() as $row)$reviewKeys[$row['order_id'].'-'.$row['product_id']]=true;$sh=$pdo->prepare("SELECT * FROM shipment_records WHERE order_id IN ($marks)");$sh->execute($ids);foreach($sh->fetchAll() as $shipment)$shipmentsByOrder[(int)$shipment['order_id']]=$shipment;}$rr=$pdo->prepare("SELECT rr.*,o.order_ref,o.customer_email,o.fulfillment_status FROM refund_requests rr JOIN orders o ON o.id=rr.order_id WHERE rr.customer_user_id=? ORDER BY rr.created_at DESC LIMIT 100");$rr->execute([(int)$user['id']]);$refundRequests=$rr->fetchAll();}
catch(Throwable $ex){$error='Orders could not be loaded. Verify the local database setup.';}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My Account - <?=e(APP_NAME)?></title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"></head><body><header class="app-header"><a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a><nav><a href="shop.php">Shop</a><a href="track.php">Track Order</a><a href="contact.php">Contact Us</a><?php render_customer_notifications($user); ?><a href="change-password.php">Change Password</a><a href="logout.php">Sign Out</a></nav></header><main class="app-page"><section class="app-panel"><div class="page-heading"><div><p class="eyebrow">Customer Account</p><h1>Hello, <?=e($user['full_name'])?></h1><p>Your cart and order history are stored with your account.</p></div><a class="primary-link" href="shop.php">Continue Shopping</a></div><?php if(isset($_GET['welcome'])):?><div class="form-success">Your customer account has been created.</div><?php endif;?><?php if($error):?><div class="form-alert"><?=e($error)?></div><?php endif;?><h2>My Orders</h2><?php if(!$orders):?><p>You have no saved orders yet. Guest orders are tracked with the order reference and email used at checkout.</p><?php endif;?><?php foreach($orders as $order):?><article class="order-card" id="order-<?= (int)$order['id'] ?>"><div class="order-card-heading"><div><span class="muted-label">Order reference</span><strong><?=e($order['order_ref'])?></strong><small><?=e($order['created_at'])?></small></div><span class="status-pill status-<?=e(strtolower(str_replace(' ','-',$order['fulfillment_status'])))?>"><?=e($order['fulfillment_status'])?></span></div><p>Payment: <?=e(strtoupper($order['payment_method']))?> · <?=e(str_replace('_',' ',$order['payment_status']))?></p><div class="order-line-list"><?php foreach($itemsByOrder[$order['id']]??[] as $item):?><div class="account-order-item"><span><?=e($item['product_name'])?> × <?= (int)$item['quantity']?></span><strong>₱<?=number_format((float)$item['line_total'],2)?></strong></div><?php if($order['fulfillment_status']==='Delivered' && !empty($item['product_id']) && empty($reviewKeys[$order['id'].'-'.$item['product_id']])):?><form class="review-form" data-order-ref="<?=e($order['order_ref'])?>" data-slug="<?=e($item['slug']??$item['product_slug'])?>"><strong>Review <?=e($item['product_name'])?></strong><fieldset class="review-rating-fieldset"><legend>Rating</legend><div class="review-star-options" tabindex="-1" role="radiogroup" aria-label="Rating out of five stars"><?php for($n=1;$n<=5;$n++):?><label class="review-star-option" data-rating="<?=$n?>"><input type="radio" name="rating" value="<?=$n?>" required><span class="review-star-glyph" aria-hidden="true">★</span><span class="visually-hidden"><?=$n?> star<?=$n>1?'s':''?> out of 5</span></label><?php endfor;?></div></fieldset><label>Your review <textarea name="review_text" rows="2" maxlength="2000" required></textarea></label><button type="submit" class="primary-button review-submit-button">Save Review</button><span class="review-result" role="status"></span></form><?php elseif(!empty($reviewKeys[$order['id'].'-'.$item['product_id']])):?><p class="review-saved">Review submitted for this item.</p><?php endif;?><?php endforeach;?></div><div class="order-total-lines"><div><span>Subtotal</span><span>₱<?=number_format((float)$order['subtotal'],2)?></span></div><div><span>Shipping</span><span>₱<?=number_format((float)$order['shipping_fee'],2)?></span></div><div><strong>Total</strong><strong>₱<?=number_format((float)$order['total'],2)?></strong></div></div><?php if(isset($shipmentsByOrder[(int)$order['id']])&&in_array($order['fulfillment_status'],['Shipped','In Transit','Delivered'],true)):?><div class="order-shipment-details"><strong>BPT shipment reference:</strong> <?=e($shipmentsByOrder[(int)$order['id']]['shipment_ref'])?><br><strong>Courier:</strong> <?=e($shipmentsByOrder[(int)$order['id']]['courier_name']??'—')?><br><strong>Courier tracking number:</strong> <?=e($shipmentsByOrder[(int)$order['id']]['courier_tracking_number']??'Not available')?></div><?php endif;?><div class="account-order-actions"><a class="secondary-button" href="receipt.php?ref=<?=rawurlencode((string)$order['order_ref'])?>">View / Print Receipt</a><a class="secondary-button account-track-button" href="track.php?ref=<?=rawurlencode($order['order_ref'])?>&amp;email=<?=rawurlencode($order['customer_email'])?>">View Tracking, Cancel Eligible Order, or Request Return / Refund</a></div></article><?php endforeach;?><section class="app-panel"><h2>My Return / Refund Requests</h2><?php if(!$refundRequests):?><p>No return or refund requests have been created for your account orders.</p><?php else:?><div class="table-wrap"><table><thead><tr><th>Request</th><th>Order</th><th>Status</th><th>Review message</th></tr></thead><tbody><?php foreach($refundRequests as $rr):?><tr id="refund-<?=(int)$rr['id']?>"><td><?=e($rr['refund_ref'])?><small><?=e($rr['created_at'])?></small></td><td><a href="track.php?ref=<?=rawurlencode($rr['order_ref'])?>&email=<?=rawurlencode($rr['customer_email'])?>"><?=e($rr['order_ref'])?></a></td><td><?=e(str_replace('_',' ',$rr['review_status']))?></td><td><?=e($rr['decision_message']??'Awaiting staff review')?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section></section></main><script>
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
</body></html>
