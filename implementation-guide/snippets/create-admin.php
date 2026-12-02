<?php
declare(strict_types=1);
// Copy to bin/create_admin.php after applying the role migration/code changes.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
$pdo = null;
$lockName = '';
try {
    $pdo = db();
    $lockName = 'wbdv-first-admin-' . substr(hash('sha256', (string)app_config()['db_name']), 0, 32);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Another setup process is running.');
    $exists = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
    if ($exists > 0) throw new RuntimeException('An active administrator already exists. Use authorized account management.');
    $name = trim((string)readline('Administrator full name: '));
    $email = strtolower(trim((string)readline('Administrator email: ')));
    $length = preg_match_all('/./us', $name);
    if ($length === false || $length < 2 || $length > 160
        || preg_match('/\A\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)*\z/u', $name) !== 1
        || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid name using letters/spaces and a valid email.');
    }
    fwrite(STDOUT, 'Password (may be visible in this terminal): ');
    $password = rtrim((string)fgets(STDIN), "\r\n");
    if (strlen($password) < 14 || strlen($password) > 200) {
        throw new RuntimeException('Use a password of 14 to 200 characters.');
    }
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role,is_active) VALUES (?,?,?,'admin',1)")
        ->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
    $id = (int)$pdo->lastInsertId();
    $grant = $pdo->prepare('INSERT INTO user_permissions (user_id,permission_key,granted_by_user_id) VALUES (?,?,?)');
    foreach (['admins.accounts','permissions.manage','audit.view','customers.recovery'] as $permission) {
        $grant->execute([$id,$permission,$id]);
    }
    $pdo->prepare("INSERT INTO audit_logs (actor_user_id,event_key,target_user_id,created_at) VALUES (?,'admin.provisioned',?,NOW())")
        ->execute([$id,$id]);
    $pdo->commit();
    fwrite(STDOUT, "Administrator created. Sign in at login.php.\n");
} catch (Throwable $error) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Administrator setup failed. Check the database, role migration, unique email and entered values.\n");
    exit(1);
} finally {
    if ($pdo instanceof PDO && $lockName !== '') {
        $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $unlock->execute([$lockName]);
    }
}
