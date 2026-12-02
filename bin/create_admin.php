<?php
declare(strict_types=1);
// First-administrator setup only: php bin/create_admin.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
try {
    $pdo = db();
    $count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
    if ($count > 0) {
        fwrite(STDERR, "An active administrator already exists. Create additional accounts in the Admin Workspace.\n");
        exit(1);
    }
    $name = trim((string)readline('Administrator full name: '));
    $email = strtolower(trim((string)readline('Administrator email: ')));
    if (strlen($name) < 2 || strlen($name) > 160 || strlen($email) > 254
        || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid full name and email address.');
    }
    fwrite(STDOUT, 'Password (input may be visible in this terminal): ');
    $password = rtrim((string)fgets(STDIN), "\r\n");
    if (strlen($password) < 12 || strlen($password) > 72) {
        throw new RuntimeException('Use a password containing 12 to 72 bytes.');
    }
    $passwordHash = password_hash($password, PASSWORD_BCRYPT);
    $pdo->beginTransaction();
    // Recheck after collecting input so a concurrent setup cannot silently add another first admin.
    $activeAdmins = $pdo->query(
        "SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id FOR UPDATE"
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($activeAdmins) throw new RuntimeException('An active administrator was created while setup was open.');
    $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role,is_active) VALUES (?,?,?,'admin',1)")
        ->execute([$name, $email, $passwordHash]);
    $id = (int)$pdo->lastInsertId();
    insert_audit_in_transaction($pdo, $id, 'admin.provisioned', $id, ['source' => 'cli']);
    $pdo->commit();
    fwrite(STDOUT, "Administrator created. Sign in at login.php.\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $message = $exception instanceof RuntimeException && !($exception instanceof PDOException)
        ? $exception->getMessage() : 'Cannot provision administrator. Check local database configuration, schema, and email uniqueness.';
    fwrite(STDERR, $message . "\n");
    exit(1);
}
