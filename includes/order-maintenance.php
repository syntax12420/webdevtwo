<?php
declare(strict_types=1);
require_once __DIR__ . '/order_workflow.php';
require_once __DIR__ . '/paymongo-inline.php';

/** Bounded keyset pagination avoids starving later rows behind held/failed orders. */
function order_maintenance_page(PDO $pdo, string $kind, int $limit, int $afterId): array
{
    if ($limit < 1 || $limit > 100 || $afterId < 0) {
        throw new InvalidArgumentException('Use a batch size of 1 to 100 and a nonnegative cursor.');
    }
    if ($pdo->inTransaction()) throw new LogicException('Maintenance owns its per-order transactions.');
    $sql = match ($kind) {
        'gcash' => "SELECT id FROM orders WHERE id>? AND payment_method='gcash'
            AND payment_status IN ('pending','rejected')
            AND fulfillment_status IN ('Order Received','Processing','Preparing for Shipment','Waiting for Courier Pickup')
            AND created_at<DATE_SUB(NOW(),INTERVAL 24 HOUR) ORDER BY id LIMIT ?",
        'cards' => "SELECT o.id FROM orders o JOIN card_payment_intents i ON i.order_id=o.id
            WHERE o.id>? AND o.payment_method='card' AND o.payment_status IN ('pending','awaiting_verification')
            AND i.intent_id IS NOT NULL AND i.confirmed_payment_id IS NULL ORDER BY o.id LIMIT ?",
        default => throw new InvalidArgumentException('Unknown maintenance operation.'),
    };
    $query = $pdo->prepare($sql);
    $query->bindValue(1, $afterId, PDO::PARAM_INT);
    $query->bindValue(2, $limit + 1, PDO::PARAM_INT);
    $query->execute();
    $ids = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    $more = count($ids) > $limit;
    $ids = array_slice($ids, 0, $limit);
    return ['ids' => $ids, 'more' => $more, 'next_after_id' => $ids ? $ids[count($ids)-1] : $afterId];
}

/** Uncertain payment metadata must be held for review, including JSON arrays. */
function maintenance_payment_metadata(mixed $raw): ?array
{
    if (!is_string($raw) || !str_starts_with(ltrim($raw), '{')) return null;
    $value = json_decode($raw, true);
    return json_last_error() === JSON_ERROR_NONE && is_array($value) ? $value : null;
}

/** Recheck every condition while holding the same order lock used by payment writers. */
function gcash_reservation_expiry_reason(PDO $pdo, int $orderId): ?string
{
    if (!$pdo->inTransaction()) throw new LogicException('Expiry checks require an order transaction.');
    $query = $pdo->prepare('SELECT *,created_at<DATE_SUB(NOW(),INTERVAL 24 HOUR) AS expired_age FROM orders WHERE id=? FOR UPDATE');
    $query->execute([$orderId]);
    $order = $query->fetch();
    if (!$order || $order['payment_method'] !== 'gcash'
        || !in_array($order['payment_status'], ['pending','rejected'], true)
        || !in_array($order['fulfillment_status'], ['Order Received','Processing','Preparing for Shipment','Waiting for Courier Pickup'], true)
        || !(int)$order['expired_age']) return 'not_expirable';
    $query = $pdo->prepare("SELECT id FROM payment_receipts WHERE order_id=? AND status IN ('pending','approved') LIMIT 1 FOR UPDATE");
    $query->execute([$orderId]);
    if ($query->fetchColumn()) return 'payment_evidence_needs_review';
    foreach (['card_payment_intents','card_checkout_sessions'] as $table) {
        $query = $pdo->prepare('SELECT order_id FROM ' . $table . ' WHERE order_id=? LIMIT 1 FOR UPDATE');
        $query->execute([$orderId]);
        if ($query->fetchColumn()) return 'provider_attempt_needs_review';
    }
    $query = $pdo->prepare('SELECT id,payment_method,status,amount,safe_details_json FROM payment_records WHERE order_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $query->execute([$orderId]);
    $payment = $query->fetch();
    if (!$payment || $payment['payment_method'] !== 'gcash'
        || !in_array($payment['status'], ['pending','rejected'], true)
        || money_to_cents((string)$payment['amount']) !== money_to_cents((string)$order['total'])) return 'payment_record_needs_review';
    $details = maintenance_payment_metadata($payment['safe_details_json']);
    if ($details === null) return 'payment_record_needs_review';
    if (($details['provider_confirmation'] ?? false) === true) return 'payment_evidence_needs_review';
    $query = $pdo->prepare('SELECT status,safe_details_json FROM payment_records WHERE order_id=? AND id<>? FOR UPDATE');
    $query->execute([$orderId, (int)$payment['id']]);
    foreach ($query as $previous) {
        $details = maintenance_payment_metadata($previous['safe_details_json']);
        if (in_array($previous['status'], ['approved','succeeded','cod_collected'], true)
            || $details === null || ($details['provider_confirmation'] ?? false) === true) return 'payment_history_needs_review';
    }
    $query = $pdo->prepare("SELECT id FROM payment_review_events WHERE order_id=? AND to_status IN ('approved','succeeded','cod_collected') LIMIT 1 FOR UPDATE");
    $query->execute([$orderId]);
    if ($query->fetchColumn()) return 'payment_history_needs_review';
    // Legacy orders may predate stock reservations. Never manufacture inventory.
    $query = $pdo->prepare("SELECT id FROM order_status_history WHERE order_id=? AND status='Order Received' AND note LIKE '%inventory reserved%' LIMIT 1");
    $query->execute([$orderId]);
    if (!$query->fetchColumn()) return 'reservation_history_needs_review';
    return null;
}

/** Preview unless apply=true. Cancellation, stock, history and audit are atomic. */
function expire_unpaid_gcash_orders(PDO $pdo, int $limit = 25, bool $apply = false, int $afterId = 0): array
{
    $page = order_maintenance_page($pdo, 'gcash', $limit, $afterId);
    $result = ['operation'=>'expire_gcash', 'apply'=>$apply, 'examined'=>count($page['ids']),
        'eligible'=>[], 'expired'=>[], 'held'=>[], 'errors'=>[], 'more'=>$page['more'], 'next_after_id'=>$page['next_after_id']];
    foreach ($page['ids'] as $id) {
        try {
            $pdo->beginTransaction();
            $reason = gcash_reservation_expiry_reason($pdo, $id);
            if ($reason !== null) {
                $result['held'][] = ['order_id'=>$id, 'reason'=>$reason];
                $pdo->rollBack();
                continue;
            }
            $result['eligible'][] = $id;
            if (!$apply) { $pdo->rollBack(); continue; }
            cancel_order_in_transaction($pdo, $id, null, 'Unpaid GCash reservation expired after 24 hours without accepted payment evidence.');
            insert_audit_in_transaction($pdo, null, 'order.gcash_reservation_expired', null, ['order_id'=>$id, 'expiry_hours'=>24]);
            $pdo->commit();
            $result['expired'][] = $id;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            log_server_exception('GCash reservation expiry failed for order ' . $id, $error);
            $result['errors'][] = ['order_id'=>$id, 'reason'=>'expiry_failed'];
        }
    }
    return $result;
}

/** Server-side reconciliation uses stored intents and existing configuration only. */
function reconcile_pending_card_orders(PDO $pdo, int $limit = 25, bool $apply = false, int $afterId = 0,
    ?array $config = null, ?callable $transport = null): array
{
    $config ??= app_config();
    $result = ['operation'=>'reconcile_cards', 'apply'=>$apply, 'enabled'=>false, 'reason'=>'',
        'examined'=>0, 'eligible'=>[], 'confirmed'=>[], 'pending'=>[], 'held'=>[], 'errors'=>[], 'more'=>false, 'next_after_id'=>$afterId];
    if (($config['local_card_test_mode'] ?? false) === true) { $result['reason']='local_simulation_enabled'; return $result; }
    if (($config['paymongo_confirmation_mode'] ?? 'webhook') !== 'api') { $result['reason']='api_confirmation_mode_required'; return $result; }
    if (!inline_card_config_valid($config) || ($transport === null && !extension_loaded('curl'))) {
        $result['reason']='processor_configuration_unavailable'; return $result;
    }
    $result['enabled'] = true;
    $page = order_maintenance_page($pdo, 'cards', $limit, $afterId);
    $result['examined'] = count($page['ids']);
    $result['more'] = $page['more'];
    $result['next_after_id'] = $page['next_after_id'];
    foreach ($page['ids'] as $id) {
        $result['eligible'][] = $id;
        if (!$apply) continue; // Preview makes no provider requests.
        try {
            $state = wbdv_open_card_intent($pdo, $id, $config, $transport, false);
            if ($state['payment_confirmed'] === true) $result['confirmed'][] = $id;
            else $result['pending'][] = $id;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            log_server_exception('background card reconciliation failed for order ' . $id, $error);
            $result['errors'][] = ['order_id'=>$id, 'reason'=>'provider_reconciliation_required'];
        }
    }
    return $result;
}
