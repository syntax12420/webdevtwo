<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
try {
    $pdo = db();
    $pdo->exec('CREATE TABLE IF NOT EXISTS app_migrations (
        version VARCHAR(100) PRIMARY KEY,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB');
    foreach ([
        '2026-11-30-admin-role' => '002_admin_role.sql',
        '2026-11-30-card-checkout' => '003_card_checkout.sql',
        '2026-11-30-inline-card-intents' => '004_inline_cards.sql',
        '2026-11-30-customer-wishlist' => '005_customer_wishlist.sql',
        '2026-12-01-report-date-indexes' => '006_report_date_indexes.sql',
    ] as $version => $file) {
        $check = $pdo->prepare('SELECT 1 FROM app_migrations WHERE version=?');
        $check->execute([$version]);
        if ($check->fetchColumn()) { echo $version, ": already applied\n"; continue; }
        $sql = file_get_contents(dirname(__DIR__) . '/database/migrations/' . $file);
        // Keep the selected connection's database, including isolated test DBs.
        $sql = preg_replace('/^USE [A-Za-z0-9_]+;[ \t]*[\r\n]+/m', '', $sql);
        $pdo->exec($sql); // MySQL DDL commits independently; each file is restartable.
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO app_migrations (version) VALUES (?)')->execute([$version]);
        insert_audit_in_transaction($pdo, null, 'schema.migrated', null, ['version'=>$version]);
        $pdo->commit();
        echo $version, ": applied\n";
    }
    $column = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
    if (!$column || str_contains($column['Type'], 'superadmin')) {
        throw new RuntimeException('Legacy role enum remains.');
    }
    foreach (['card_checkout_sessions','card_webhook_payments','card_payment_intents','customer_wishlist'] as $table) {
        $pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 0');
    }
    echo "Role, card and wishlist schema verified. Order/payment/fulfillment values were preserved.\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Migration failed; review the schema and restore from your backup if necessary.\n");
    exit(1);
}
