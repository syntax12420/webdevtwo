<?php
require_once __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (($user['role'] ?? '') !== 'customer') { header('Location: admin.php'); exit; }
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1) { header('Location: account.php'); exit; }
try {
    $pdo = db();
    $s = $pdo->prepare('SELECT * FROM customer_notifications WHERE id=? AND user_id=? LIMIT 1');
    $s->execute([(int)$id, (int)$user['id']]); $n = $s->fetch();
    if (!$n) { header('Location: account.php'); exit; }
    $target = 'account.php';
    if ($n['target_type'] === 'order' && !empty($n['target_id'])) {
        $o = $pdo->prepare('SELECT id FROM orders WHERE id=? AND user_id=?'); $o->execute([(int)$n['target_id'], (int)$user['id']]);
        if ($o->fetchColumn()) $target = 'account.php#order-' . (int)$n['target_id'];
    } elseif ($n['target_type'] === 'refund' && !empty($n['target_id'])) {
        $r = $pdo->prepare('SELECT id FROM refund_requests WHERE id=? AND customer_user_id=?'); $r->execute([(int)$n['target_id'], (int)$user['id']]);
        if ($r->fetchColumn()) $target = 'account.php#refund-' . (int)$n['target_id'];
    } elseif ($n['target_type'] === 'ticket' && !empty($n['target_id'])) {
        $t = $pdo->prepare('SELECT id,ticket_ref,customer_email FROM tickets WHERE id=? AND customer_user_id=?'); $t->execute([(int)$n['target_id'], (int)$user['id']]); $ticket = $t->fetch();
        if ($ticket) {
            $_SESSION['ticket_access'] = ['ticket_id'=>(int)$ticket['id'],'ticket_ref'=>$ticket['ticket_ref'],'email_hash'=>hash('sha256',strtolower($ticket['customer_email'])),'expires'=>time()+1800];
            $target = 'ticket.php?ref=' . rawurlencode($ticket['ticket_ref']);
        }
    }
    $pdo->prepare('UPDATE customer_notifications SET is_read=1,read_at=COALESCE(read_at,NOW()) WHERE id=? AND user_id=?')->execute([(int)$id,(int)$user['id']]);
    header('Location: ' . $target); exit;
} catch (Throwable $ex) { header('Location: account.php'); exit; }
