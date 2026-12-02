<?php
declare(strict_types=1);
// Read-only CLI check; never creates config, tables, accounts, or order records.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
echo 'PHP ', PHP_VERSION, PHP_EOL;
foreach (['pdo_mysql', 'curl', 'openssl', 'json'] as $extension) {
    echo $extension, ': ', extension_loaded($extension) ? 'enabled' : 'MISSING', PHP_EOL;
}
$config = ['db_host'=>'127.0.0.1','db_port'=>'3307','db_name'=>'wbdv_db','db_user'=>'root','db_pass'=>''];
$file = dirname(__DIR__) . '/config.local.php';
if (is_file($file)) {
    $local = require $file;
    if (is_array($local)) $config = array_replace($config, $local);
}
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_port'], $config['db_name']),
        (string)$config['db_user'], (string)$config['db_pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
    echo 'Database connection: OK', PHP_EOL;
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users','user_permissions','orders','order_items','audit_logs','payment_records','payment_review_events','refund_requests'] as $table) {
        echo $table, ': ', in_array($table, $tables, true) ? 'present' : 'MISSING', PHP_EOL;
    }
    echo 'DB session timezone: ', $pdo->query('SELECT @@session.time_zone')->fetchColumn(), PHP_EOL;
    foreach ([
        "DATE_FORMAT(DATE_SUB(DATE(o.created_at), INTERVAL WEEKDAY(o.created_at) DAY), '%Y-%m-%d')",
        "DATE_FORMAT(o.created_at, '%Y-%m-01')",
    ] as $groupSql) {
        $query = $pdo->prepare("SELECT $groupSql AS period_start, COUNT(*) AS recognized_orders,
            COALESCE(SUM(o.subtotal),0) AS merchandise_value,
            COALESCE(SUM(o.shipping_fee),0) AS shipping_value,
            COALESCE(SUM(o.total),0) AS recognized_order_value
            FROM orders o WHERE o.created_at>=? AND o.created_at<?
              AND o.payment_status IN ('approved','cod_collected')
              AND o.fulfillment_status<>'Cancelled'
            GROUP BY period_start ORDER BY period_start");
        $query->execute(['2026-11-01 00:00:00','2026-12-01 00:00:00']);
        $query->fetchAll(); // Do not print real order totals.
    }
    echo 'Read-only weekly/monthly report SQL: OK', PHP_EOL;
    foreach ([
        'SELECT product_name,variant_label,unit_price,quantity,line_total FROM order_items LIMIT 0',
        'SELECT user_id,permission_key,granted_by_user_id FROM user_permissions LIMIT 0',
        'SELECT a.created_at,a.event_key,a.details_json,u.full_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_user_id LIMIT 0',
    ] as $query) {
        $pdo->query($query)->fetchAll();
    }
    echo 'Receipt, role-grant and audit column checks: OK', PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Local database verification failed. Check the configured connection and required schema. No data was changed.\n");
    exit(1);
}
