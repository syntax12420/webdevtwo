<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/password-policy.php';

/** Password, reset-token consumption and mandatory audit commit together. */
function reset_customer_password(PDO $pdo, string $token, string $password): int
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        throw new RuntimeException('This reset token is invalid or expired.');
    }
    if (($error = password_policy_error($password)) !== null) throw new RuntimeException($error);
    if ($pdo->inTransaction()) throw new LogicException('Password reset owns its transaction.');
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash=?');
        $query->execute([hash('sha256', $token)]);
        $userId = $query->fetchColumn();
        if (!$userId) throw new RuntimeException('This reset token is invalid or expired.');
        // Every reset/change locks the user before tokens to serialize concurrent links.
        $query = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='customer' AND is_active=1 FOR UPDATE");
        $query->execute([(int)$userId]);
        if (!$query->fetchColumn()) throw new RuntimeException('This reset token is invalid or expired.');
        $query = $pdo->prepare('SELECT id FROM password_reset_tokens WHERE user_id=? AND token_hash=? AND used_at IS NULL AND expires_at>NOW() FOR UPDATE');
        $query->execute([(int)$userId, hash('sha256', $token)]);
        if (!$query->fetchColumn()) throw new RuntimeException('This reset token is invalid or expired.');
        $pdo->prepare('UPDATE users SET password_hash=?,updated_at=NOW() WHERE id=?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$userId]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')
            ->execute([(int)$userId]);
        insert_audit_in_transaction($pdo, null, 'auth.password_reset', (int)$userId,
            ['all_previous_sessions_revoked' => true]);
        $pdo->commit();
        return (int)$userId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Returns the new hash so only the initiating session can be refreshed after commit. */
function change_account_password(PDO $pdo, int $userId, string $current, string $password): string
{
    if (($error = password_policy_error($password)) !== null) throw new RuntimeException($error);
    if ($pdo->inTransaction()) throw new LogicException('Password change owns its transaction.');
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND is_active=1 FOR UPDATE');
        $query->execute([$userId]);
        $stored = $query->fetchColumn();
        if (!is_string($stored) || !password_verify($current, $stored)) {
            throw new RuntimeException('The current password is incorrect.');
        }
        if (password_verify($password, $stored)) {
            throw new RuntimeException('Choose a new password different from your current password.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash=?,updated_at=NOW() WHERE id=?')->execute([$hash, $userId]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([$userId]);
        insert_audit_in_transaction($pdo, $userId, 'auth.password_changed', $userId, ['other_sessions_revoked' => true]);
        $pdo->commit();
        return $hash;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
