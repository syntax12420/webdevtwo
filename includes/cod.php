<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** Record an authorized cash collection; caller owns commit/rollback. */
function collect_cod_in_transaction(PDO $pdo, int $orderId, array $actor): array {
    if (!$pdo->inTransaction()) throw new LogicException('COD collection requires an open transaction.');
    if (!has_permission('payments.review', $actor)) throw new RuntimeException('Payment-review permission is required.');
    $query = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
    $query->execute([$orderId]);
    $order = $query->fetch();
    if (!$order || $order['payment_method'] !== 'cod') throw new RuntimeException('Choose a Cash on Delivery order.');
    if ($order['fulfillment_status'] !== 'Delivered') throw new RuntimeException('Record actual delivery before recording COD collection.');
    // Repeated submissions never duplicate payment/audit/notification records.
    if ($order['payment_status'] === 'cod_collected') return $order;
    if ($order['payment_status'] !== 'cod_pending') throw new RuntimeException('This order is not awaiting COD collection.');
    $query = $pdo->prepare("SELECT * FROM payment_records WHERE order_id=? AND payment_method='cod' ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $query->execute([$orderId]);
    $payment = $query->fetch();
    if (!$payment || $payment['status'] !== 'cod_pending'
        || money_to_cents((string)$payment['amount']) !== money_to_cents((string)$order['total'])) {
        throw new RuntimeException('The COD payment record needs reconciliation before collection.');
    }
    $details = json_decode((string)($payment['safe_details_json'] ?? '{}'), true);
    if (!is_array($details)) $details = [];
    $details = array_replace($details, [
        'cash_collection_recorded' => true,
        'collected_by_user_id' => (int)$actor['id'],
        'provider_confirmation' => false,
    ]);
    $pdo->prepare("UPDATE orders SET payment_status='cod_collected',updated_at=NOW() WHERE id=?")
        ->execute([$orderId]);
    $pdo->prepare("UPDATE payment_records SET status='cod_collected',safe_details_json=?,updated_at=NOW() WHERE id=?")
        ->execute([json_encode($details, JSON_THROW_ON_ERROR), (int)$payment['id']]);
    $pdo->prepare("INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (?,?,'cod_pending','cod_collected','cod_collected',?,NOW())")
        ->execute([$orderId, (int)$payment['id'], (int)$actor['id']]);
    insert_audit_in_transaction($pdo, (int)$actor['id'], 'payment.cod_collected', null, [
        'order_id' => $orderId, 'order_ref' => $order['order_ref'],
        'before' => 'cod_pending', 'after' => 'cod_collected', 'amount' => $order['total'],
    ]);
    if (!empty($order['user_id'])) {
        create_customer_notification($pdo, (int)$order['user_id'], 'payment_review',
            'COD payment recorded', 'Cash collection was recorded for delivered order ' . $order['order_ref'] . '.',
            'order', $orderId, $order['order_ref'], 'cod-collected:' . $orderId);
    }
    $order['payment_status'] = 'cod_collected';
    return $order;
}
