<?php
declare(strict_types=1);
// CLI only. Every mutation is limited to a newly created wbdv_verify_* database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
$action = $argv[1] ?? '';
$database = $argv[2] ?? '';
if (!preg_match('/\Awbdv_verify_[0-9]{14}\z/', $database)) {
    fwrite(STDERR, "Use a new database name wbdv_verify_YYYYMMDDHHMMSS.\n");
    exit(1);
}
$cfg = app_config();
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['db_host'], $cfg['db_port']),
    (string)$cfg['db_user'], (string)$cfg['db_pass'],
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
);
function fixture_sql(string $file): string {
    $sql = file_get_contents($file);
    $sql = preg_replace('/^CREATE DATABASE[^\r\n]*[\r\n]+/m', '', $sql);
    $sql = preg_replace('/^USE [A-Za-z0-9_]+;[ \t]*[\r\n]+/m', '', $sql);
    if (preg_match('/(?:^|;)\s*(?:USE|CREATE DATABASE|DROP DATABASE)\b/i', $sql)) {
        throw new RuntimeException('Fixture SQL may not switch databases.');
    }
    return $sql;
}
if ($action === 'prepare') {
    // Omitting IF NOT EXISTS prevents accidental reuse of another database.
    $pdo->exec('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('USE ' . $database);
    $pdo->exec('CREATE TABLE __wbdv_test_fixture (id INT PRIMARY KEY)');
    $pdo->exec('INSERT INTO __wbdv_test_fixture VALUES (918273)');
    foreach (['schema.sql','seed.sql','local_default_admin.sql'] as $file) {
        $pdo->exec(fixture_sql(dirname(__DIR__) . '/database/' . $file));
    }
    echo "Fixture schema and default administrator ready.\n";
} elseif (in_array($action, ['users','collect','verify','age','fail-audit-on','fail-audit-off','drop'], true)) {
    $pdo->exec('USE ' . $database);
    if ((int)$pdo->query('SELECT id FROM __wbdv_test_fixture WHERE id=918273')->fetchColumn() !== 918273) {
        throw new RuntimeException('Not a fixture database.');
    }
    if ($action === 'age') {
        $reference = $argv[3] ?? '';
        if (!preg_match('/\ABBPT-[A-F0-9]{18}\z/',$reference)) throw new RuntimeException('Supply a fixture checkout reference.');
        $pdo->prepare('UPDATE orders SET status_changed_at=DATE_SUB(NOW(),INTERVAL 2 DAY) WHERE order_ref=?')
            ->execute([$reference]);
        echo "Fixture fulfillment timestamp aged.\n";
    } elseif ($action === 'fail-audit-on') {
        $pdo->exec("CREATE TRIGGER wbdv_fixture_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture audit write failure'");
        echo "Fixture audit failure enabled.\n";
    } elseif ($action === 'fail-audit-off') {
        $pdo->exec('DROP TRIGGER IF EXISTS wbdv_fixture_audit_failure');
        echo "Fixture audit failure disabled.\n";
    } elseif ($action === 'users') {
        $insert = $pdo->prepare('INSERT INTO users (full_name,email,password_hash,role,is_active) VALUES (?,?,?,?,1)');
        foreach ([
            ['Customer One','customer-one@example.test','customer'],
            ['Customer Two','customer-two@example.test','customer'],
            ['Limited Staff','staff@example.test','staff'],
        ] as [$name,$email,$role]) {
            $insert->execute([$name,$email,password_hash('fixture-password-123',PASSWORD_DEFAULT),$role]);
        }
        $pdo->prepare("INSERT INTO user_permissions (user_id,permission_key) SELECT id,'orders.view' FROM users WHERE email=?")
            ->execute(['staff@example.test']);
        echo "Fixture users ready.\n";
    } elseif ($action === 'collect') {
        $pdo->exec("UPDATE orders SET payment_status='cod_collected' WHERE payment_method='cod'");
        $pdo->exec("UPDATE payment_records SET status='cod_collected' WHERE payment_method='cod'");
        echo "Fixture COD collection recorded.\n";
    } elseif ($action === 'verify') {
        $hash = $pdo->query("SELECT password_hash FROM users WHERE email='admin@example.com'")->fetchColumn();
        if (!password_verify('admin123', $hash)) throw new RuntimeException('Default hash failed.');
        $replacement = password_hash('different-fixture-password', PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password_hash=? WHERE email='admin@example.com'")->execute([$replacement]);
        $pdo->exec(fixture_sql(dirname(__DIR__) . '/database/local_default_admin.sql'));
        $after = $pdo->query("SELECT password_hash FROM users WHERE email='admin@example.com'")->fetchColumn();
        if ($after !== $replacement) throw new RuntimeException('SQL replaced an existing password.');
        $pdo->prepare("UPDATE users SET password_hash=? WHERE email='admin@example.com'")->execute([$hash]);

        $pdo->exec("ALTER TABLE users MODIFY role ENUM('customer','staff','admin','superadmin') NOT NULL DEFAULT 'customer'");
        $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role,is_active) VALUES ('Legacy Owner','legacy-owner@example.test',?,'superadmin',1)")
            ->execute([password_hash('fixture-password-123', PASSWORD_DEFAULT)]);
        $legacyId = (int)$pdo->lastInsertId();
        $pdo->exec(fixture_sql(dirname(__DIR__) . '/database/migrations/002_admin_role.sql'));
        $legacy = $pdo->query('SELECT id,role FROM users WHERE id=' . $legacyId)->fetch();
        if ((int)$legacy['id'] !== $legacyId || $legacy['role'] !== 'admin') {
            throw new RuntimeException('Role conversion did not preserve the account.');
        }
        $column = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
        if (str_contains($column['Type'], 'superadmin')) throw new RuntimeException('Legacy ENUM remains.');

        $stock = (int)$pdo->query('SELECT stock_qty FROM products WHERE id=1')->fetchColumn();
        $auditCount = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
        $pdo->beginTransaction();
        try {
            $pdo->exec('UPDATE products SET stock_qty=stock_qty+1 WHERE id=1');
            insert_audit_in_transaction($pdo, 99999999, 'fixture.invalid_actor', null, []);
            throw new RuntimeException('Expected the audit foreign key to reject the mutation.');
        } catch (PDOException $expected) {
            $pdo->rollBack();
        }
        if ((int)$pdo->query('SELECT stock_qty FROM products WHERE id=1')->fetchColumn() !== $stock
            || (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn() !== $auditCount) {
            throw new RuntimeException('Failed audit did not roll back the business change.');
        }
        echo "Default password, non-overwrite SQL, role migration, preserved IDs/ENUM and audit rollback: OK.\n";
    } else {
        $pdo->exec('DROP DATABASE ' . $database);
        echo "Fixture database removed.\n";
    }
} else {
    throw new RuntimeException('Unknown fixture action.');
}
