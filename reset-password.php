<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/password-policy.php';
$tokenInput = $_GET['token'] ?? $_POST['token'] ?? '';
$error=''; $success=''; $token=is_string($tokenInput) ? trim($tokenInput) : '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf();
    $passwordInput=$_POST['password']??null; $confirmInput=$_POST['confirm_password']??null;
    $password=is_string($passwordInput)?$passwordInput:''; $confirm=is_string($confirmInput)?$confirmInput:'';
    $passwordError=password_policy_error($passwordInput);
    if (!preg_match('/^[a-f0-9]{64}$/',$token)) $error='This reset token is invalid or expired.';
    elseif ($passwordError!==null) $error=$passwordError;
    elseif (!is_string($confirmInput) || $password!==$confirm) $error='The passwords do not match.';
    else {
        $pdo=db(); $pdo->beginTransaction();
        try {
            $s=$pdo->prepare('SELECT id,user_id FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW() FOR UPDATE');
            $s->execute([hash('sha256',$token)]); $r=$s->fetch();
            if (!$r) throw new RuntimeException('This reset token is invalid or expired.');
            $pdo->prepare('UPDATE users SET password_hash=?,updated_at=NOW() WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$r['user_id']]);
            $pdo->prepare('UPDATE password_reset_tokens SET used_at=NOW() WHERE id=?')->execute([$r['id']]);
            $pdo->commit(); log_audit('auth.password_reset',(int)$r['user_id']); $success='Password reset completed. You may now sign in.';
        } catch(Throwable $ex) { if($pdo->inTransaction())$pdo->rollBack(); $error=$ex instanceof RuntimeException?$ex->getMessage():'The reset could not be completed.'; }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Reset Password</title><link rel="stylesheet" href="loginstyle.css"><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><main class="auth-container"><section class="auth-card"><h1>Reset password</h1><p>Reset tokens are single-use and expire after 30 minutes.</p><?php if($error):?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif;?><?php if($success):?><p><?=e($success)?></p><p><a href="login.php">Sign in</a></p><?php else:?><form method="post"><?=csrf_field()?><input type="hidden" name="token" value="<?=e($token)?>"><label for="password">New password</label><input id="password" type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" data-password-toggle data-password-policy required><small>Use at least 12 characters.</small><label for="confirm_password">Confirm new password</label><input id="confirm_password" type="password" name="confirm_password" data-password-match="password" data-password-label="confirm new password" minlength="12" maxlength="72" autocomplete="new-password" data-password-toggle data-password-policy required><button class="auth-submit" type="submit">Update Password</button></form><?php endif;?></section></main><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
</body></html>
