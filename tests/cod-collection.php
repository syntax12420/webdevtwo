<?php
declare(strict_types=1);
// CLI only. Run against a marked disposable database from fixture-database.php.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/cod.php';
$database = $argv[1] ?? '';
if (!preg_match('/\Awbdv_verify_[0-9]{14}\z/', $database)) throw new RuntimeException('Supply a disposable fixture database.');
$config = app_config();
class CodAuditFailurePDO extends PDO {
    public bool $failAudit = false;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if ($this->failAudit && preg_match('/\bINSERT\s+INTO\s+audit_logs\b/i', $query)) {
            throw new RuntimeException('Injected central audit write failure.');
        }
        return parent::prepare($query, $options);
    }
}
$pdo = new CodAuditFailurePDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_port'], $database),
    (string)$config['db_user'], (string)$config['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
if ((int)$pdo->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn() !== 918273) throw new RuntimeException('Not a marked fixture.');
$admin = $pdo->query("SELECT id,role,is_active FROM users WHERE role='admin' AND is_active=1 LIMIT 1")->fetch();
if (!$admin) throw new RuntimeException('Fixture needs an active administrator.');
$checks = 0;
function cod_check(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
function cod_order(PDO $pdo, string $status = 'Delivered', string $method = 'cod', string $amount = '2470.50'): int {
    $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role,is_active) VALUES ('Fixture Customer',?,?,'customer',1)")
        ->execute([bin2hex(random_bytes(8)) . '@example.test', password_hash('fixture-password', PASSWORD_BCRYPT)]);
    $customer = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO orders (order_ref,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute(['COD-' . strtoupper(bin2hex(random_bytes(8))), $customer, 'Fixture Customer', 'fixture@example.test', '09123456789', '12 Test Street', 'Test Barangay', 'Manila', '1000', '2400.00', '70.50', '2470.50', $method, $method === 'cod' ? 'cod_pending' : 'pending', $status]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO payment_records (order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,?,?,?,?,?)')
        ->execute([$id, 'PAY-' . bin2hex(random_bytes(8)), $method, $method === 'cod' ? 'cod_pending' : 'pending', $amount, '{}']);
    return $id;
}
function cod_count(PDO $pdo, string $table, int $orderId): int {
    if (!in_array($table, ['payment_review_events', 'payment_records'], true)) throw new LogicException('Unexpected table.');
    $query = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE order_id=?');
    $query->execute([$orderId]);
    return (int)$query->fetchColumn();
}
function cod_expect_denied(PDO $pdo, int $id, array $actor, string $label): void {
    $denied = false;
    try { collect_cod_in_transaction($pdo, $id, $actor); }
    catch (RuntimeException $exception) { $denied = true; }
    cod_check($denied, $label);
    $query = $pdo->prepare('SELECT payment_status FROM orders WHERE id=?');
    $query->execute([$id]);
    cod_check($query->fetchColumn() !== 'cod_collected', $label . ' leaves payment unchanged');
    cod_check(cod_count($pdo, 'payment_review_events', $id) === 0, $label . ' creates no review event');
}

try {
    $pdo->beginTransaction();
    $id = cod_order($pdo);
    $auditBefore = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.cod_collected'")->fetchColumn();
    $result = collect_cod_in_transaction($pdo, $id, $admin);
    cod_check($result['payment_status'] === 'cod_collected', 'delivered COD becomes collected');
    $query = $pdo->prepare('SELECT status,amount,safe_details_json FROM payment_records WHERE order_id=?');$query->execute([$id]);$payment = $query->fetch();
    cod_check($payment['status'] === 'cod_collected', 'payment record updated with order');
    cod_check($payment['amount'] === '2470.50', 'centavos are preserved');
    $metadata = json_decode($payment['safe_details_json'], true);
    cod_check($metadata['cash_collection_recorded'] === true && $metadata['provider_confirmation'] === false, 'cash metadata does not claim processor confirmation');
    cod_check(cod_count($pdo, 'payment_review_events', $id) === 1, 'one collection review event');
    cod_check((int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.cod_collected'")->fetchColumn() === $auditBefore + 1, 'strict audit inserted');
    $notifications = $pdo->prepare("SELECT COUNT(*) FROM customer_notifications WHERE dedupe_key=?");$notifications->execute(['cod-collected:' . $id]);
    cod_check((int)$notifications->fetchColumn() === 1, 'collection notification inserted');
    collect_cod_in_transaction($pdo, $id, $admin);
    cod_check(cod_count($pdo, 'payment_review_events', $id) === 1, 'repeat is idempotent');
    cod_check((int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.cod_collected'")->fetchColumn() === $auditBefore + 1, 'repeat does not duplicate audit');
    $notifications->execute(['cod-collected:' . $id]);cod_check((int)$notifications->fetchColumn() === 1, 'repeat does not duplicate notification');
    $pdo->rollBack();

    foreach ([['In Transit', 'cod', '2470.50', 'undelivered order'], ['Cancelled', 'cod', '2470.50', 'cancelled order'], ['Delivered', 'card', '2470.50', 'card order'], ['Delivered', 'cod', '2400.00', 'mismatched amount']] as [$status, $method, $amount, $label]) {
        $pdo->beginTransaction();
        $id = cod_order($pdo, $status, $method, $amount);
        cod_expect_denied($pdo, $id, $admin, $label);
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    $id = cod_order($pdo);
    cod_expect_denied($pdo, $id, ['id' => 0, 'role' => 'customer', 'is_active' => 1], 'account without payment-review permission');
    $pdo->prepare('DELETE FROM payment_records WHERE order_id=?')->execute([$id]);
    cod_expect_denied($pdo, $id, $admin, 'missing payment record');
    $pdo->rollBack();

    $pdo->beginTransaction();
    $id = cod_order($pdo);
    $pdo->exec('SAVEPOINT before_collection');
    $failed = false;
    $pdo->failAudit = true;
    try { collect_cod_in_transaction($pdo, $id, $admin); }
    catch (RuntimeException $exception) { $failed = $exception->getMessage() === 'Injected central audit write failure.'; }
    $pdo->failAudit = false;
    cod_check($failed, 'central audit write failure reaches caller');
    $pdo->exec('ROLLBACK TO SAVEPOINT before_collection');
    $query = $pdo->prepare('SELECT payment_status FROM orders WHERE id=?');$query->execute([$id]);
    cod_check($query->fetchColumn() === 'cod_pending', 'failed audit collection rolls back order status');
    $query = $pdo->prepare('SELECT status FROM payment_records WHERE order_id=?');$query->execute([$id]);
    cod_check($query->fetchColumn() === 'cod_pending', 'failed audit collection rolls back payment record');
    cod_check(cod_count($pdo, 'payment_review_events', $id) === 0, 'failed collection creates no review event after rollback');
    $pdo->rollBack();
    echo $checks, " COD collection checks passed in the disposable fixture; test rows rolled back.\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    session_destroy();
}
