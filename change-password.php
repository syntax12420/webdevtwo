<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/password-policy.php';
$user = require_login();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $currentInput = $_POST['current_password'] ?? null;
    $newInput = $_POST['new_password'] ?? null;
    $confirmInput = $_POST['confirm_password'] ?? null;
    $currentPassword = is_string($currentInput) ? $currentInput : '';
    $newPassword = is_string($newInput) ? $newInput : '';
    $confirmPassword = is_string($confirmInput) ? $confirmInput : '';

    try {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (!rate_limit('password-change-ip', $ip, 20, 900)
            || !rate_limit('password-change-user', (string)$user['id'] . '|' . $ip, 10, 900)) {
            throw new RuntimeException('Too many password-change attempts. Please wait and try again.');
        }
        $passwordError = password_policy_error($newInput);
        if ($passwordError !== null) throw new RuntimeException($passwordError);
        if (!is_string($confirmInput) || $newPassword !== $confirmPassword) {
            throw new RuntimeException('The new passwords do not match.');
        }

        $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $storedHash = $stmt->fetchColumn();
        if (!is_string($currentInput) || !is_string($storedHash) || !password_verify($currentPassword, $storedHash)) {
            throw new RuntimeException('The current password is incorrect.');
        }
        if (password_verify($newPassword, $storedHash)) {
            throw new RuntimeException('Choose a new password different from your current password.');
        }

        db()->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?')
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$user['id']]);
        session_regenerate_id(true);
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        log_audit('auth.password_changed', (int)$user['id']);
        $success = 'Your password has been updated.';
    } catch (Throwable $ex) {
        $error = $ex instanceof RuntimeException
            ? $ex->getMessage()
            : 'The password could not be changed. Check the local database setup and try again.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Change Password - <?=e(APP_NAME)?></title>
  <link rel="stylesheet" href="common.css">
  <link rel="stylesheet" href="app.css">
  <meta name="csrf-token" content="<?=e(csrf_token())?>">
<link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head>
<body class="customer-experience">
<header class="app-header">
  <a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a>
  <nav><a href="index.php">Home</a><a href="shop.php">Shop</a><a href="logout.php">Sign Out</a></nav>
</header>
<main class="app-page">
  <section class="app-panel narrow">
    <p class="eyebrow">Account Security</p>
    <h1>Change Password</h1>
    <p>Use your current password to set a new password for this account.</p>
    <?php if ($error): ?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif; ?>
    <?php if ($success): ?><div class="form-success" role="status"><?=e($success)?></div><?php endif; ?>
    <form method="post" class="app-form" autocomplete="on">
      <?=csrf_field()?>
      <label for="current_password">Current password</label>
      <input id="current_password" name="current_password" type="password" autocomplete="current-password" data-password-toggle data-password-label="current password" required maxlength="200">
      <label for="new_password">New password</label>
      <input id="new_password" name="new_password" data-password-label="new password" type="password" autocomplete="new-password" minlength="12" maxlength="72" data-password-toggle data-password-policy required>
      <small>Use at least 12 characters.</small>
      <label for="confirm_password">Confirm new password</label>
      <input id="confirm_password" name="confirm_password" data-password-match="new_password" data-password-label="confirm new password" type="password" autocomplete="new-password" minlength="12" maxlength="72" data-password-toggle data-password-policy required>
      <button class="primary-button" type="submit">Update Password</button>
    </form>
    <p><a href="<?=($user['role'] === 'customer' ? 'account.php' : 'admin.php')?>">Return to your workspace</a></p>
  </section>
</main>
<?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
</body>
</html>
