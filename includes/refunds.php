<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/**
 * Save one customer refund review with its reason and supporting ticket.
 *
 * The caller must verify access (including a guest's checkout phone), lock the
 * order with FOR UPDATE, and own the transaction/commit. The order lock makes
 * concurrent submissions from account and tracking reuse the same review.
 */
function submit_customer_refund_in_transaction(
    PDO $pdo,
    array $order,
    ?array $customer,
    string $reason,
    string $requestType = 'refund'
): array {
    if (!$pdo->inTransaction()) throw new LogicException('Refund submission requires an open transaction.');
    if (empty($order['id']) || !in_array($order['fulfillment_status'] ?? '', ['Shipped', 'In Transit', 'Delivered'], true)) {
        throw new RuntimeException('Return / Refund Requests are available after an order is shipped.');
    }
    $customerUserId = !empty($order['user_id']) ? (int)$order['user_id'] : null;
    if ($customerUserId !== null) {
        if (!$customer || ($customer['role'] ?? '') !== 'customer' || (int)($customer['id'] ?? 0) !== $customerUserId) {
            throw new RuntimeException('Sign in as the owner of this order to request a refund.');
        }
    } elseif ($customer !== null) {
        throw new RuntimeException('A guest order cannot be attached to a different customer account.');
    }
    $reason = trim($reason);
    if ($reason === '' || strlen($reason) > 8000 || preg_match('//u', $reason) !== 1
        || preg_match_all('/./us', $reason) > 2000) {
        throw new RuntimeException('Enter a refund reason containing 1 to 2,000 characters.');
    }
    if (!in_array($requestType, ['return', 'refund', 'return_and_refund'], true)) {
        throw new RuntimeException('Choose a valid refund request type.');
    }

    $find = $pdo->prepare("SELECT rr.id,rr.refund_ref,rr.ticket_id,t.ticket_ref
        FROM refund_requests rr LEFT JOIN tickets t ON t.id=rr.ticket_id
        WHERE rr.order_id=? AND rr.review_status IN ('pending','information_requested','approved')
        ORDER BY rr.id DESC LIMIT 1 FOR UPDATE");
    $find->execute([(int)$order['id']]);
    $existing = $find->fetch();
    if ($existing) {
        return [
            'id' => (int)$existing['id'],
            'refund_ref' => $existing['refund_ref'],
            'ticket_id' => $existing['ticket_id'] !== null ? (int)$existing['ticket_id'] : null,
            'ticket_ref' => $existing['ticket_ref'],
            'created' => false,
        ];
    }

    $route = $pdo->prepare('SELECT queue_label FROM category_routes WHERE category=?');
    $route->execute(['Refund Request']);
    $queue = (string)($route->fetchColumn() ?: 'Refund Support');
    $ticketRef = make_reference('BPT-TK', 8);
    $refundRef = make_reference('BPT-RF', 8);
    $subject = $requestType === 'refund' ? 'Refund Request' : 'Return / Refund Request';
    $pdo->prepare("INSERT INTO tickets
        (ticket_ref,order_id,customer_user_id,customer_name,customer_email,subject,category,status,
         customer_replied,assigned_to_user_id,queue_label,created_at,updated_at)
        VALUES (?,?,?,?,?,?,'Refund Request','New',0,NULL,?,NOW(),NOW())")
        ->execute([$ticketRef, (int)$order['id'], $customerUserId, $order['customer_name'],
            $order['customer_email'], $subject, $queue]);
    $ticketId = (int)$pdo->lastInsertId();
    $initialMessage = 'A return or refund review was requested for order ' . $order['order_ref']
        . ". No funds have been transferred.\n\nReason: " . $reason;
    $pdo->prepare("INSERT INTO ticket_messages
        (ticket_id,sender_type,sender_user_id,author_name,author_email,message_text,created_at)
        VALUES (?,'customer',?,?,?,?,NOW())")
        ->execute([$ticketId, $customerUserId, $customer['full_name'] ?? $order['customer_name'],
            $customer['email'] ?? $order['customer_email'], $initialMessage]);
    $pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,new_value,actor_user_id,created_at)
        VALUES (?,'status_changed','New',?,NOW())")
        ->execute([$ticketId, $customerUserId]);
    $pdo->prepare("INSERT INTO refund_requests
        (refund_ref,order_id,ticket_id,customer_user_id,request_type,review_status,created_at,updated_at)
        VALUES (?,?,?,?,?,'pending',NOW(),NOW())")
        ->execute([$refundRef, (int)$order['id'], $ticketId, $customerUserId, $requestType]);
    $refundId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO refund_review_events
        (refund_request_id,old_status,new_status,decision_message,actor_user_id,created_at)
        VALUES (?,NULL,'pending','Customer requested a return/refund review.',?,NOW())")
        ->execute([$refundId, $customerUserId]);
    if ($customerUserId !== null) {
        create_customer_notification($pdo, $customerUserId, 'refund_request_created',
            $requestType === 'refund' ? 'Refund Request Received' : 'Return / Refund Request Received',
            'Your request ' . $refundRef . ' has been saved for staff review. No funds have been transferred.',
            'refund', $refundId, $refundRef, 'refund-created:' . $refundId);
    }
    insert_audit_in_transaction($pdo, $customerUserId, 'refund.request_created', $customerUserId, [
        'refund_ref' => $refundRef,
        'order_ref' => $order['order_ref'],
        'request_type' => $requestType,
        'submission_type' => $customerUserId !== null ? 'account_order' : 'verified_guest_order',
    ]);
    return [
        'id' => $refundId,
        'refund_ref' => $refundRef,
        'ticket_id' => $ticketId,
        'ticket_ref' => $ticketRef,
        'created' => true,
    ];
}
