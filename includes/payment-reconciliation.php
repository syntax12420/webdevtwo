<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** Inspect the one legacy target without returning customer or payment credentials. */
function legacy_gcash_order8_snapshot(PDO $pdo, bool $lock = false): array
{
    if ($lock && !$pdo->inTransaction()) throw new LogicException('Reconciliation needs a transaction.');
    $order = $pdo->query('SELECT id,user_id,payment_method,payment_status,fulfillment_status,total FROM orders WHERE id=8' . ($lock ? ' FOR UPDATE' : ''))->fetch();
    if (!$order) throw new RuntimeException('Order 8 does not exist.');
    $payment = $pdo->query('SELECT id,payment_method,status,amount,safe_details_json FROM payment_records WHERE order_id=8 ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''))->fetch();
    if (!$payment) throw new RuntimeException('Order 8 has no payment record.');
    $raw = (string)$payment['safe_details_json'];
    $details = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($details) || !str_starts_with(ltrim($raw), '{')) throw new RuntimeException('Payment metadata requires manual inspection.');
    $reviews = (int)$pdo->query('SELECT COUNT(*) FROM payment_review_events WHERE order_id=8')->fetchColumn();
    $query = $pdo->prepare("SELECT COUNT(*) FROM payment_review_events WHERE order_id=8 AND payment_record_id=? AND action_key='legacy_gcash_reconciled'");
    $query->execute([(int)$payment['id']]);
    $corrections = (int)$query->fetchColumn();
    $query = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.legacy_gcash_reconciled'
        AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.order_id'))='8'
        AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.payment_record_id'))=?");
    $query->execute([(string)$payment['id']]);
    $audits = (int)$query->fetchColumn();
    $identity = $order['payment_method'] === 'gcash' && $payment['payment_method'] === 'gcash'
        && $order['fulfillment_status'] === 'Delivered'
        && money_to_cents((string)$order['total']) === 109000 && money_to_cents((string)$payment['amount']) === 109000;
    $done = $identity && $order['payment_status'] === 'approved' && $payment['status'] === 'approved'
        && ($details['legacy_order_id'] ?? null) === 8 && ($details['legacy_reconciliation'] ?? false) === true
        && ($details['provider_confirmation'] ?? null) === false && $reviews === 1 && $corrections === 1 && $audits === 1;
    $eligible = $identity && $order['payment_status'] === 'succeeded' && $payment['status'] === 'pending' && $reviews === 0 && $audits === 0;
    return ['order'=>$order, 'payment'=>$payment, 'details'=>$details, 'eligible'=>$eligible, 'already_reconciled'=>$done];
}

/** Explicit verified collection is required; stock, fulfillment and totals are untouched. */
function reconcile_legacy_gcash_order8(PDO $pdo, bool $paymentVerified, string $evidence, ?int $actorId = null): array
{
    $evidence = trim($evidence);
    if (!$paymentVerified || strlen($evidence) < 8 || strlen($evidence) > 1000 || preg_match('//u', $evidence) !== 1) {
        throw new RuntimeException('Verify actual collection and supply an evidence note (8-1000 UTF-8 bytes).');
    }
    if ($pdo->inTransaction()) throw new LogicException('Reconciliation owns its transaction.');
    $pdo->beginTransaction();
    try {
        if ($actorId !== null) {
            $query = $pdo->prepare('SELECT role,is_active FROM users WHERE id=? FOR UPDATE');
            $query->execute([$actorId]);
            $actor = $query->fetch();
            if (!$actor || !(int)$actor['is_active'] || !in_array($actor['role'], ['admin','staff'], true)) throw new RuntimeException('Choose an active payment reviewer.');
            if ($actor['role'] !== 'admin') {
                $query = $pdo->prepare("SELECT 1 FROM user_permissions WHERE user_id=? AND permission_key='payments.review'");
                $query->execute([$actorId]);
                if (!$query->fetchColumn()) throw new RuntimeException('The reviewer lacks payment-review permission.');
            }
        }
        $snapshot = legacy_gcash_order8_snapshot($pdo, true);
        if ($snapshot['already_reconciled']) {
            $pdo->commit();
            return ['changed'=>false, 'order_id'=>8, 'payment_status'=>'approved', 'amount'=>'1090.00'];
        }
        if (!$snapshot['eligible']) throw new RuntimeException('Order 8 no longer matches the exact legacy state. No correction was made.');
        $order = $snapshot['order']; $payment = $snapshot['payment'];
        $details = array_merge($snapshot['details'], ['provider'=>'manual_gcash_review', 'provider_confirmation'=>false,
            'requires_staff_review'=>false, 'legacy_reconciliation'=>true, 'legacy_order_id'=>8,
            'collection_verified_by_operator'=>true, 'evidence_note'=>$evidence]);
        $pdo->exec("UPDATE orders SET payment_status='approved',updated_at=NOW() WHERE id=8");
        $pdo->prepare("UPDATE payment_records SET status='approved',safe_details_json=?,updated_at=NOW() WHERE id=?")
            ->execute([json_encode($details, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE), (int)$payment['id']]);
        $pdo->prepare("INSERT INTO payment_review_events(order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (8,?,'pending','approved','legacy_gcash_reconciled',?,NOW())")
            ->execute([(int)$payment['id'], $actorId]);
        insert_audit_in_transaction($pdo, $actorId, 'payment.legacy_gcash_reconciled', !empty($order['user_id']) ? (int)$order['user_id'] : null,
            ['order_id'=>8, 'payment_record_id'=>(int)$payment['id'], 'before'=>'succeeded', 'payment_record_before'=>'pending',
             'after'=>'approved', 'amount'=>'1090.00', 'provider_confirmation'=>false, 'collection_verified_by_operator'=>true, 'evidence_note'=>$evidence]);
        $pdo->commit();
        return ['changed'=>true, 'order_id'=>8, 'payment_status'=>'approved', 'amount'=>'1090.00'];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
