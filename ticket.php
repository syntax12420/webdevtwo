<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
$portalUser=current_user();
$error=''; $ticket=null; $messages=[]; $lookupRef=trim((string)($_POST['ticket_ref']??$_GET['ref']??'')); $lookupEmail=strtolower(trim((string)($_POST['email']??$_GET['email']??'')));
if ($_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['new'])) { unset($_SESSION['ticket_access']); $lookupRef=''; $lookupEmail=''; }
$sessionTicket=$_SESSION['ticket_access']??null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf();
    $mode=(string)($_POST['mode']??'lookup');
    if ($mode==='lookup') {
        try {
            $identity=$lookupRef.'|'.$lookupEmail.'|'.($_SERVER['REMOTE_ADDR']??'');
            if (!rate_limit('ticket-lookup-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),30,900) || !rate_limit('ticket-lookup',$identity,8,900)) throw new RuntimeException('Too many lookup attempts. Please wait and try again.');
            $stmt=db()->prepare('SELECT id,ticket_ref,customer_name,customer_email,subject,category,status,customer_replied,queue_label,created_at,updated_at FROM tickets WHERE ticket_ref=? AND LOWER(customer_email)=? LIMIT 1');$stmt->execute([$lookupRef,$lookupEmail]);$found=$stmt->fetch();
            if (!$found) throw new RuntimeException('No matching support ticket was found. Check the reference and email, then try again.');
            $_SESSION['ticket_access']=['ticket_id'=>(int)$found['id'],'ticket_ref'=>$found['ticket_ref'],'email_hash'=>hash('sha256',$lookupEmail),'expires'=>time()+1800];
            header('Location: ticket.php?ref='.rawurlencode($found['ticket_ref']));exit;
        } catch(Throwable $ex) {$error=$ex instanceof RuntimeException?$ex->getMessage():'The support ticket could not be retrieved. Check the database setup.';}
    } elseif ($mode==='reply') {
        $sessionTicket=$_SESSION['ticket_access']??null;
        $message=trim((string)($_POST['message']??''));
        try {
            if (!$sessionTicket || (int)($sessionTicket['expires']??0)<time()) throw new RuntimeException('Your support-ticket access has expired. Look up the ticket again.');
            if (!rate_limit('ticket-reply-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),20,900) || !rate_limit('ticket-reply',(string)$sessionTicket['ticket_ref'].'|'.(string)($_SERVER['REMOTE_ADDR']??''),10,900)) throw new RuntimeException('Too many replies in a short period. Please wait and try again.');
            if (strlen($message)<1||strlen($message)>10000) throw new RuntimeException('Reply must contain 1 to 10,000 characters.');
            $pdo=db();$pdo->beginTransaction();$s=$pdo->prepare('SELECT * FROM tickets WHERE id=? AND ticket_ref=? FOR UPDATE');$s->execute([$sessionTicket['ticket_id'],$sessionTicket['ticket_ref']]);$t=$s->fetch();
            if(!$t||hash('sha256',strtolower($t['customer_email']))!==$sessionTicket['email_hash'])throw new RuntimeException('Your support-ticket access is no longer valid.');
            if($t['status']==='Closed')throw new RuntimeException('This support ticket is closed. Contact Support to open a new ticket.');
            $pdo->prepare("INSERT INTO ticket_messages (ticket_id,sender_type,sender_user_id,author_name,author_email,message_text,created_at) VALUES (?,'customer',NULL,?,?,?,NOW())")->execute([$t['id'],$t['customer_name'],$t['customer_email'],$message]);
            $pdo->prepare('UPDATE tickets SET customer_replied=1,updated_at=NOW() WHERE id=?')->execute([$t['id']]);
            $pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,new_value,created_at) VALUES (?,'customer_replied','Customer Replied',NOW())")->execute([$t['id']]);insert_audit_in_transaction($pdo,$portalUser['id'] ?? null,'ticket.customer_replied',null,['ticket_ref'=>$t['ticket_ref']]);$pdo->commit(); header('Location: ticket.php?ref='.rawurlencode($t['ticket_ref']).'&replied=1');exit;
        } catch(Throwable $ex){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();$error=$ex instanceof RuntimeException?$ex->getMessage():'Your reply could not be saved.';}
    }
}
$sessionTicket=$_SESSION['ticket_access']??null;
if($sessionTicket && (int)($sessionTicket['expires']??0)>=time() && (!$lookupRef || $lookupRef===$sessionTicket['ticket_ref'])){
 try{$pdo=db();$s=$pdo->prepare('SELECT id,ticket_ref,customer_name,customer_email,subject,category,status,customer_replied,queue_label,created_at,updated_at FROM tickets WHERE id=? AND ticket_ref=? AND SHA2(LOWER(customer_email),256)=?');$s->execute([$sessionTicket['ticket_id'],$sessionTicket['ticket_ref'],$sessionTicket['email_hash']]);$ticket=$s->fetch();if($ticket){$m=$pdo->prepare('SELECT sender_type,author_name,message_text,created_at FROM ticket_messages WHERE ticket_id=? ORDER BY created_at,id');$m->execute([$ticket['id']]);$messages=$m->fetchAll();}}catch(Throwable $ex){$error='Could not load this support ticket from the database.';}
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Support Ticket Portal - <?=e(APP_NAME)?></title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><header class="app-header"><a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a><nav><a href="shop.php">Shop</a><a href="contact.php">Contact Us</a><?php if($portalUser&&($portalUser['role']??'')==='customer'){render_customer_notifications($portalUser);}?><a href="index.php">Home</a></nav></header><main class="app-page"><section class="app-panel narrow"><h1>Support Ticket Portal</h1><p>Use the ticket reference and the same email address submitted with your support request. Replies stay on this website.</p><?php if($error):?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif;?><?php if(isset($_GET['replied'])):?><div class="form-success">Your reply has been saved.</div><?php endif;?><?php if(!$ticket):?><form method="post" class="app-form"><?=csrf_field()?><input type="hidden" name="mode" value="lookup"><label for="ticket_ref">Ticket reference</label><input id="ticket_ref" name="ticket_ref" required maxlength="48" value="<?=e($lookupRef)?>" placeholder="BPT-TK-…"><label for="email">Email address</label><input id="email" name="email" type="email" maxlength="254" required value="<?=e($lookupEmail)?>"><button class="primary-button" type="submit">Find Ticket</button></form><?php else:?><div class="ticket-heading"><div><span class="muted-label">Ticket reference</span><strong><?=e($ticket['ticket_ref'])?></strong></div><span class="status-pill status-<?=e(strtolower(str_replace(' ','-',$ticket['status'])))?>"><?=e($ticket['status'])?></span></div><h2><?=e($ticket['subject'])?></h2><p>Category: <?=e($ticket['category'])?> · Created <?=e($ticket['created_at'])?></p><?php if((int)$ticket['customer_replied']):?><p class="reply-indicator">Customer Replied</p><?php endif;?><div class="conversation-list"><?php foreach($messages as $message):?><article class="conversation-message <?=e($message['sender_type'])?>"><div class="message-meta"><strong><?=e($message['author_name'])?></strong><span><?=e($message['created_at'])?></span></div><p><?=nl2br(e($message['message_text']))?></p></article><?php endforeach;?></div><?php if($ticket['status']!=='Closed'):?><form method="post" class="app-form reply-form"><?=csrf_field()?><input type="hidden" name="mode" value="reply"><label for="message">Your reply</label><textarea id="message" name="message" maxlength="10000" required rows="5" placeholder="Add information or reply to support…"></textarea><button class="primary-button" type="submit">Send Reply</button></form><?php else:?><p>This ticket is closed. Contact Support to open a new ticket.</p><?php endif;?><p><a href="ticket.php?new=1">Look up another ticket</a></p><?php endif;?></section></main><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
</body></html>
