<?php
require_once __DIR__ . '/includes/bootstrap.php';
$error = '';
$next = (string)($_GET['next'] ?? $_POST['next'] ?? 'index.php');
$nextPath = explode('?', $next, 2)[0];
// Validate the local path separately so query values may contain normal URL characters.
if (!preg_match('~^[a-zA-Z0-9_./-]+$~', $nextPath) || str_contains($nextPath, '..') || str_starts_with($nextPath, '/') || preg_match('~[\x00-\x20\x7f\\\\]~', $next)) $next = 'index.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $identity = $email . '|' . (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    try {
        if (!rate_limit('login-ip',(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'),30,900) || !rate_limit('login',$identity,8,900)) {
            $error = 'Too many sign-in attempts. Please wait 15 minutes and try again.';
        } else {
            $stmt = db()->prepare('SELECT id,full_name,email,password_hash,role,is_active FROM users WHERE email=? LIMIT 1');
            $stmt->execute([$email]); $row = $stmt->fetch();
            if ($row && (int)$row['is_active'] === 1 && password_verify($password, $row['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int)$row['id'];
                $_SESSION['_csrf'] = bin2hex(random_bytes(32));
                db()->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$row['id']]);
                log_audit('auth.login', (int)$row['id']);
                if ($row['role'] !== 'customer') { header('Location: admin.php'); exit; }
                if (str_starts_with($next, 'admin.php')) $next = 'account.php';
                header('Location: ' . $next); exit;
            }
            $error = 'Email or password is incorrect.';
        }
    } catch (Throwable $ex) { $error = 'Sign-in is temporarily unavailable. Check the local database setup.'; }
}
if ($existingUser = current_user()) { header('Location: ' . ($existingUser['role'] === 'customer' ? 'account.php' : 'admin.php')); exit; }
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Login - <?=e(APP_NAME)?></title><link rel="stylesheet" href="loginstyle.css"><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><main class="auth-container"><section class="auth-card"><a href="index.php" class="brand-link">Babies <span>Baby Products Trading</span></a><h1>Welcome back</h1><p>Sign in to access your account and saved cart.</p><?php if ($error): ?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif; ?><form method="post" autocomplete="on"><?=csrf_field()?><input type="hidden" name="next" value="<?=e($next)?>"><label for="email">Email address</label><input id="email" name="email" type="email" autocomplete="email" maxlength="254" required value="<?=e(is_string($_POST['email'] ?? null) ? $_POST['email'] : '')?>"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" data-password-toggle data-password-label="password" required><a class="auth-forgot-password" href="forgot-password.php">Forgot your password?</a><button type="submit" class="auth-submit">Sign In</button></form><p>New here? <a href="signup.php">Create a customer account</a>.</p><p><a href="index.php">Return to home</a></p></section></main><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
</body></html>
