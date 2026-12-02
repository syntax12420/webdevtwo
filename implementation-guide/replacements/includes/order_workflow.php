<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/turnaround.php';

/** Create or reuse a persistent refund review. This records a decision workflow, never a money transfer. */
function ensure_refund_review(PDO $pdo, array $order, ?int $actorUserId, string $note = 'Paid order cancelled before shipment.'): int {
    $find = $pdo->prepare("SELECT id FROM refund_requests WHERE order_id=? AND review_status IN ('pending','approved','information_requested') ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $find->execute([(int)$order['id']]);
    $existing = $find->fetchColumn();
    if ($existing) return (int)$existing;
    $ref = make_reference('BPT-RF', 8);
    $pdo->prepare("INSERT INTO refund_requests (refund_ref,order_id,ticket_id,customer_user_id,request_type,review_status,decision_message,created_at,updated_at) VALUES (?,?,NULL,?,'refund','pending',?,NOW(),NOW())")
        ->execute([$ref, (int)$order['id'], !empty($order['user_id']) ? (int)$order['user_id'] : null, $note]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO refund_review_events (refund_request_id,old_status,new_status,decision_message,actor_user_id,created_at) VALUES (?,NULL,\'pending\',?,?,NOW())')
        ->execute([$id, $note, $actorUserId]);
    if (!empty($order['user_id'])) {
        create_customer_notification($pdo, (int)$order['user_id'], 'refund_review_created', 'Refund review created', 'Order ' . (string)$order['order_ref'] . ' was cancelled. A refund review has been created; no funds have been transferred.', 'refund', $id, $ref, 'refund-review-created:' . $id);
    }
    return $id;
}

/** Cancel an unshipped order and release reserved inventory. Caller must already hold a transaction. */
function cancel_order_in_transaction(PDO $pdo, int $orderId, ?int $actorUserId, string $note = 'Order cancelled before shipment.'): array {
    $s = $pdo->prepare('SELECT id,order_ref,user_id,payment_method,payment_status,fulfillment_status FROM orders WHERE id=? FOR UPDATE');
    $s->execute([$orderId]);
    $order = $s->fetch();
    if (!$order) throw new RuntimeException('Order not found.');
    if ($order['fulfillment_status'] === 'Cancelled') throw new RuntimeException('This order is already cancelled.');
    if (in_array($order['fulfillment_status'], ['Shipped','In Transit','Delivered'], true)) throw new RuntimeException('Orders can only be cancelled before shipment. Use Return / Refund Requests after shipment.');

    $items = $pdo->prepare('SELECT product_id,variant_id,variant_label,quantity FROM order_items WHERE order_id=? ORDER BY id FOR UPDATE');
    $items->execute([$orderId]);
    foreach ($items->fetchAll() as $item) {
        $qty = (int)$item['quantity'];
        if (!empty($item['variant_id'])) {
            $pdo->prepare('UPDATE product_variants SET stock_qty=stock_qty+?,updated_at=NOW() WHERE id=?')->execute([$qty, (int)$item['variant_id']]);
            $pdo->prepare('UPDATE products SET stock_qty=(SELECT COALESCE(SUM(stock_qty),0) FROM product_variants WHERE product_id=?) WHERE id=?')->execute([(int)$item['product_id'], (int)$item['product_id']]);
        } elseif (empty($item['variant_label'])) {
            $pdo->prepare('UPDATE products SET stock_qty=stock_qty+?,updated_at=NOW() WHERE id=?')->execute([$qty, (int)$item['product_id']]);
        }
    }
    $pdo->prepare("UPDATE orders SET fulfillment_status='Cancelled',status_changed_at=NOW(),updated_at=NOW() WHERE id=? AND fulfillment_status<>'Cancelled'")->execute([$orderId]);
    $pdo->prepare("INSERT IGNORE INTO order_status_history (order_id,status,note,changed_by_user_id,occurred_at) VALUES (?,'Cancelled',?,?,NOW())")->execute([$orderId, substr($note, 0, 500), $actorUserId]);
    $order['fulfillment_status'] = 'Cancelled';
    notify_order_status($pdo, $order, 'Cancelled');

    if (in_array($order['payment_status'], ['approved','cod_collected'], true)) {
        ensure_refund_review($pdo, $order, $actorUserId, 'Cancellation of paid order before shipment. Refund review required; no automatic transfer was made.');
    }
    return $order;
}

function transition_order_in_transaction(PDO $pdo, int $orderId, string $nextStatus, ?int $actorUserId, array $shipment = []): array {
    if (!in_array($nextStatus, order_statuses(), true)) throw new RuntimeException('Invalid order status.');
    $s = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
    $s->execute([$orderId]);
    $order = $s->fetch();
    if (!$order) throw new RuntimeException('Order not found.');
    $current = (string)$order['fulfillment_status'];
    if ($nextStatus === $current) return $order;
    if ($nextStatus === 'Cancelled') return cancel_order_in_transaction($pdo, $orderId, $actorUserId);

    $allowed = [
        'Order Received' => ['Processing'],
        'Processing' => ['Preparing for Shipment'],
        'Preparing for Shipment' => ['Waiting for Courier Pickup'],
        'Waiting for Courier Pickup' => ['Shipped'],
        'Shipped' => [], 'In Transit' => [], 'Delivered' => [], 'Cancelled' => []
    ];
    if (!in_array($nextStatus, $allowed[$current] ?? [], true)) throw new RuntimeException('Choose the next permitted fulfillment stage. Automatic transit and delivery transitions are handled by the tracking workflow.');
    if (in_array($nextStatus, ['Preparing for Shipment','Waiting for Courier Pickup','Shipped'], true)
        && in_array($order['payment_method'], ['gcash','card'], true)
        && $order['payment_status'] !== 'approved') {
        throw new RuntimeException('Online payment must be approved by an authorized reviewer before shipment preparation.');
    }

    if ($nextStatus === 'Shipped') {
        $courier = trim((string)($shipment['courier_name'] ?? ''));
        $tracking = trim((string)($shipment['courier_tracking_number'] ?? ''));
        if ($courier === '' || strlen($courier) > 120 || $tracking === '' || strlen($tracking) > 160 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._\/-]{2,159}$/', $tracking)) {
            throw new RuntimeException('Enter the actual courier name and courier-issued tracking number before marking an order Shipped.');
        }
        $existing = $pdo->prepare('SELECT id,shipment_ref FROM shipment_records WHERE order_id=? FOR UPDATE');
        $existing->execute([$orderId]);
        $shipRow = $existing->fetch();
        if (!$shipRow) {
            $shipRef = make_reference('BPT', 9);
            $pdo->prepare('INSERT INTO shipment_records (order_id,shipment_ref,courier_name,courier_tracking_number,created_by_user_id,shipped_by_user_id,shipped_at,created_at,updated_at) VALUES (?,?,?,?,?,?,NOW(),NOW(),NOW())')
                ->execute([$orderId, $shipRef, $courier, $tracking, $actorUserId, $actorUserId]);
        } else {
            $pdo->prepare('UPDATE shipment_records SET courier_name=?,courier_tracking_number=?,shipped_by_user_id=?,shipped_at=NOW(),updated_at=NOW() WHERE order_id=?')
                ->execute([$courier, $tracking, $actorUserId, $orderId]);
        }
    }
    $pdo->prepare('UPDATE orders SET fulfillment_status=?,status_changed_at=NOW(),updated_at=NOW() WHERE id=?')->execute([$nextStatus,$orderId]);
    $order['fulfillment_status'] = $nextStatus;
    $historyNote = substr('Fulfillment stage updated by authorized staff. ' . order_turnaround_text($order), 0, 500);
    $pdo->prepare('INSERT IGNORE INTO order_status_history (order_id,status,note,changed_by_user_id,occurred_at) VALUES (?,?,?,?,NOW())')->execute([$orderId,$nextStatus,$historyNote,$actorUserId]);
    notify_order_status($pdo, $order, $nextStatus);
    return $order;
}
