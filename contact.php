<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
require_once __DIR__ . '/includes/checkout-validation.php';
require_once __DIR__ . '/includes/turnaround.php';
$currentUser = current_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!$currentUser || ($currentUser['role'] ?? '') !== 'customer')) {
    header('Location: login.php?next=' . rawurlencode('contact.php')); exit;
}
$error=''; $ticketResult=null; $refundResult=null; $ordersForRefund=[];
if ($currentUser && ($currentUser['role'] ?? '') === 'customer') {
    try { $q=db()->prepare("SELECT id,order_ref,fulfillment_status,created_at FROM orders WHERE user_id=? AND fulfillment_status IN ('Shipped','In Transit','Delivered') ORDER BY created_at DESC LIMIT 100");$q->execute([(int)$currentUser['id']]);$ordersForRefund=$q->fetchAll(); }
    catch(Throwable $ex) { $ordersForRefund=[]; }
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf();
    $nameInput=$_POST['name']??$currentUser['full_name'];
    $emailInput=$_POST['email']??$currentUser['email'];
    $name=is_string($nameInput)?trim($nameInput):'';
    $email=is_string($emailInput)?strtolower(trim($emailInput)):'';
    $subject=trim((string)($_POST['subject']??'')); $message=trim((string)($_POST['message']??''));
    $category=(string)($_POST['category']??'General Support');$requestOrderId=(int)($_POST['order_id']??0);
    if(checkout_text_length($name)<2||!person_name_is_valid($name)) $error='Enter your name using letters, spaces, apostrophes and hyphens (2 to 160 characters).';
    elseif(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||$email!==strtolower((string)$currentUser['email'])) $error='The email must match your signed-in customer account.';
    elseif(strlen($subject)<3||strlen($subject)>200) $error='Subject must contain 3 to 200 characters.';
    elseif(strlen($message)<5||strlen($message)>10000) $error='Message must contain 5 to 10,000 characters.';
    elseif(!in_array($category,['General Support','Refund Request','Other'],true)) $error='Choose a valid support category.';
    else try {
        if(!rate_limit('contact-submit-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),12,3600)||!rate_limit('contact-submit',(string)$currentUser['id'].'|'.($_SERVER['REMOTE_ADDR']??''),6,3600)) throw new RuntimeException('Too many support requests. Please try again later.');
        $pdo=db();$pdo->beginTransaction();$linkedOrder=null;
        if($category==='Refund Request'){
            if($requestOrderId<1)throw new RuntimeException('Select an eligible shipped order associated with your customer account. For guest orders, use Track Order with your checkout details to submit a return/refund request.');
            $oq=$pdo->prepare('SELECT id,order_ref,customer_name,customer_email,fulfillment_status FROM orders WHERE id=? AND user_id=? FOR UPDATE');$oq->execute([$requestOrderId,(int)$currentUser['id']]);$linkedOrder=$oq->fetch();
            if(!$linkedOrder)throw new RuntimeException('Choose an order linked to your signed-in account.');
            if(!in_array($linkedOrder['fulfillment_status'],['Shipped','In Transit','Delivered'],true))throw new RuntimeException('Return / Refund Requests are available after shipment. For an eligible unshipped order, use Track Order to cancel it; paid cancellations create a separate refund review.');
            $active=$pdo->prepare("SELECT refund_ref FROM refund_requests WHERE order_id=? AND review_status IN ('pending','information_requested') LIMIT 1 FOR UPDATE");$active->execute([$requestOrderId]);if($active->fetchColumn())throw new RuntimeException('This order already has an open refund review. Check My Account for the current request.');
        }
        $route=$pdo->prepare('SELECT queue_label FROM category_routes WHERE category=?');$route->execute([$category]);$queue=(string)($route->fetchColumn()?:$category);
        $ticketRef=make_reference('BPT-TK',8);
        $insert=$pdo->prepare("INSERT INTO tickets (ticket_ref,order_id,customer_user_id,customer_name,customer_email,subject,category,status,customer_replied,assigned_to_user_id,queue_label,created_at,updated_at) VALUES (?,?,?,?,?,?,?,'New',0,NULL,?,NOW(),NOW())");
        $insert->execute([$ticketRef,$linkedOrder?(int)$linkedOrder['id']:null,(int)$currentUser['id'],$name,$email,$subject,$category,$queue]);$ticketId=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO ticket_messages (ticket_id,sender_type,sender_user_id,author_name,author_email,message_text,created_at) VALUES (?,'customer',?,?,?,?,NOW())")->execute([$ticketId,(int)$currentUser['id'],$name,$email,$message]);
        $pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,new_value,created_at) VALUES (?,'status_changed','New',NOW())")->execute([$ticketId]);
        create_customer_notification($pdo,(int)$currentUser['id'],'support_ticket','Support request received','Your support request has been saved with reference '.$ticketRef.'.','ticket',$ticketId,$ticketRef,'ticket-created:'.$ticketId);
        if($category==='Refund Request' && $linkedOrder){
            $refundRef=make_reference('BPT-RF',8);
            $pdo->prepare("INSERT INTO refund_requests (refund_ref,order_id,ticket_id,customer_user_id,request_type,review_status,created_at,updated_at) VALUES (?,?,?,?,'return_and_refund','pending',NOW(),NOW())")->execute([$refundRef,(int)$linkedOrder['id'],$ticketId,(int)$currentUser['id']]);$refundId=(int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO refund_review_events (refund_request_id,old_status,new_status,decision_message,actor_user_id,created_at) VALUES (?,NULL,'pending','Customer submitted a refund review request through Contact Us.',NULL,NOW())")->execute([$refundId]);
            create_customer_notification($pdo,(int)$currentUser['id'],'refund_request_created','Refund Review Received','Request '.$refundRef.' for order '.$linkedOrder['order_ref'].' is waiting for staff review. No money has been transferred.','refund',$refundId,$refundRef,'refund-created:'.$refundId);
            $refundResult=$refundRef;
        }
        insert_audit_in_transaction($pdo,(int)$currentUser['id'],'ticket.created',(int)$currentUser['id'],['ticket_ref'=>$ticketRef,'category'=>$category,'refund_ref'=>$refundResult]);
        $pdo->commit();
        $_SESSION['new_ticket_reference']=$ticketRef;$_SESSION['new_refund_reference']=$refundResult;
        $_SESSION['ticket_access']=['ticket_id'=>$ticketId,'ticket_ref'=>$ticketRef,'email_hash'=>hash('sha256',$email),'expires'=>time()+1800];
        header('Location: contact.php?submitted=1');exit;
    } catch(Throwable $ex) {if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();$error=$ex instanceof RuntimeException?$ex->getMessage():'Your support request could not be saved. Verify the local database setup.';}
}
if(isset($_GET['submitted'])&&!empty($_SESSION['new_ticket_reference'])){$ticketResult=$_SESSION['new_ticket_reference'];$refundResult=$_SESSION['new_refund_reference']??null;unset($_SESSION['new_ticket_reference'],$_SESSION['new_refund_reference']);}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Contact Us - <?=e(APP_NAME)?></title><link rel="stylesheet" href="pagesstyle.css"><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><header class="app-header"><a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a><nav><a href="index.php">Home</a><a href="shop.php">Shop</a><a href="track.php">Track Order</a><?php if($currentUser&&($currentUser['role']??'')==='customer'):?><?php render_customer_notifications($currentUser);?><a href="account.php">My Account</a><?php else:?><a href="login.php?next=contact.php">Sign In</a><?php endif;?></nav></header><main class="app-page"><section class="app-panel narrow"><h1>Contact Us</h1><p>Send a message to the customer support team. Your reference and conversation will be stored on this website; no email is sent.</p><?php if($error):?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif;?><?php if($ticketResult):?><div class="ticket-confirmation" role="status"><h2>Support request saved</h2><p>Your ticket reference is:</p><strong class="ticket-reference"><?=e($ticketResult)?></strong><?php if($refundResult):?><p>Related refund review: <strong><?=e($refundResult)?></strong>. This is an administrative review only; no transfer of funds has occurred.</p><?php endif;?><p>Keep this reference to return to the conversation in the Support Ticket Portal.</p><a class="primary-button" href="ticket.php?ref=<?=rawurlencode($ticketResult)?>">Open Support Ticket</a></div><?php elseif(!$currentUser||$currentUser['role']!=='customer'):?><div class="form-alert">Sign in or register with a customer account before submitting a support request. Guests can still browse and check out.</div><p><a class="primary-button" href="login.php?next=contact.php">Sign In</a> <a class="secondary-button" href="signup.php">Create Customer Account</a></p><?php else:?><form method="post" class="app-form"><?=csrf_field()?><label for="name">Name</label><input id="name" name="name" type="text" autocomplete="name" value="<?=e(isset($name)?$name:$currentUser['full_name'])?>" minlength="2" maxlength="160" pattern="\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*" data-person-name title="Use letters, spaces, apostrophes and hyphens." aria-describedby="name-error" required><small id="name-error" class="field-validation" aria-live="polite" hidden></small><label for="email">Email</label><input id="email" name="email" type="email" value="<?=e($_POST['email']??$currentUser['email'])?>" maxlength="254" required><label for="subject">Subject</label><input id="subject" name="subject" maxlength="200" value="<?=e($_POST['subject']??'')?>" required><label for="category">Category</label><select id="category" name="category" required><option value="General Support" <?=($_POST['category']??'')==='General Support'?'selected':''?>>General Support</option><option value="Refund Request" <?=($_POST['category']??'')==='Refund Request'?'selected':''?>>Refund Request</option><option value="Other" <?=($_POST['category']??'')==='Other'?'selected':''?>>Other</option></select><div id="refund-order-field"><label for="order_id">Order for refund review</label><select id="order_id" name="order_id"><option value="">Choose an order...</option><?php foreach($ordersForRefund as $ro):?><option value="<?=(int)$ro['id']?>" <?=((int)($_POST['order_id']??0)===(int)$ro['id'])?'selected':''?>><?=e($ro['order_ref'])?> · <?=e($ro['fulfillment_status'])?></option><?php endforeach;?></select><small>Only shipped orders associated with your account are listed here. For guest orders, use Track Order with your checkout details. Cancel an eligible unshipped order via Track Order.</small></div><label for="message">Message</label><textarea id="message" name="message" rows="6" maxlength="10000" required><?=e($_POST['message']??'')?></textarea><button class="primary-button" type="submit">Submit Support Request</button></form><script>(()=>{const category=document.getElementById('category'),wrap=document.getElementById('refund-order-field'),order=document.getElementById('order_id');function update(){const yes=category.value==='Refund Request';wrap.hidden=!yes;order.required=yes;}category.addEventListener('change',update);update();})();</script><?php endif;?></section>
<section id="customer-faq" class="customer-faq" aria-labelledby="customer-faq-title">
  <h2 id="customer-faq-title">A little help, before you ask</h2>
  <p>Answers to common questions about shopping, delivery, and support.</p>
  <details class="faq-item" name="buyer-faq"><summary>How long will delivery take?</summary><p><?=e(order_turnaround_text())?></p></details>
  <details class="faq-item" name="buyer-faq"><summary>Where do you deliver, and how much is shipping?</summary><p>Delivery is available to the Metro Manila cities listed at checkout. Select your city to see the shipping fee and final order total before placing your order.</p></details>
  <details class="faq-item" name="buyer-faq"><summary>How can I track my order?</summary><p>Open <a href="track.php">Track Order</a> using your order reference and checkout details, or open an order from <a href="account.php">My Orders</a>. The progress display reflects recorded fulfillment updates; it does not guarantee a delivery date.</p></details>
  <details class="faq-item" name="buyer-faq"><summary>How do I request a return or refund?</summary><p>For a delivered account order, open <a href="account.php">My Orders</a>, choose Request Refund, and explain the issue. You can also contact support about an eligible shipped order. Guest customers can use the verified Track Order view. Staff review each request; submission or approval does not automatically transfer a refund.</p></details>
  <details class="faq-item" name="buyer-faq"><summary>Which payment options can I use?</summary><p>Checkout offers Cash on Delivery and GCash receipt submission for staff review. Credit and debit card payment is available when enabled at checkout. Check your saved order or receipt for the current payment status.</p></details>
</section>
</main><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?></body></html>
