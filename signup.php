<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/password-policy.php';
require_once __DIR__ . '/includes/checkout-validation.php';
$error = ''; $success = '';
$name = ''; $email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
    $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
    $passwordInput = $_POST['password'] ?? null;
    $confirmInput = $_POST['confirm_password'] ?? null;
    $password = is_string($passwordInput) ? $passwordInput : '';
    $confirm = is_string($confirmInput) ? $confirmInput : '';
    $passwordError = password_policy_error($passwordInput);
    if (checkout_text_length($name) < 2 || !person_name_is_valid($name)) $error = 'Enter your full name using letters, spaces, apostrophes and hyphens (2 to 160 characters).';
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $error = 'Enter a valid email address.';
    elseif ($passwordError !== null) $error = $passwordError;
    elseif (!is_string($confirmInput) || $password !== $confirm) $error = 'The passwords do not match.';
    else {
        $pdo = null;
        try {
            if (!rate_limit('signup-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),10,3600)) throw new RuntimeException('Too many registration attempts. Please try again later.');
            $pdo = db();
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role,is_active,created_at,updated_at) VALUES (?,?,?,'customer',1,NOW(),NOW())");
            $stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
            $id = (int)$pdo->lastInsertId();
            insert_audit_in_transaction($pdo, $id, 'auth.register', $id);
            $pdo->commit();
            session_regenerate_id(true); $_SESSION['user_id'] = $id; $_SESSION['_csrf'] = bin2hex(random_bytes(32));
            header('Location: account.php?welcome=1'); exit;
        } catch (PDOException $ex) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
            $error = (string)$ex->getCode() === '23000' ? 'An account already exists for that email address.' : 'Registration could not be completed. Check the local database setup.';
        } catch (Throwable $ex) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
            $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Registration could not be completed. Check the local database setup.';
        }
    }
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Create Account - <?=e(APP_NAME)?></title><link rel="stylesheet" href="loginstyle.css"><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><main class="auth-container"><section class="auth-card"><a href="index.php" class="brand-link">Babies <span>Baby Products Trading</span></a><h1>Create your account</h1><p>Your account helps keep your shopping cart and order history available across sessions.</p><?php if ($error): ?><div class="form-alert" role="alert"><?=e($error)?></div><?php endif; ?><form method="post" autocomplete="on"><?=csrf_field()?><label for="full_name">Full name</label><input id="full_name" name="full_name" type="text" autocomplete="name" minlength="2" maxlength="160" pattern="\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*" data-person-name title="Use letters, spaces, apostrophes and hyphens." aria-describedby="full_name-error" required value="<?=e($name)?>"><small id="full_name-error" class="field-validation" aria-live="polite" hidden></small><label for="email">Email address</label><input id="email" name="email" type="email" autocomplete="email" maxlength="254" required value="<?=e($email)?>"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" data-password-toggle data-password-policy required><small>Use at least 12 characters.</small><label for="confirm_password">Confirm password</label><input id="confirm_password" name="confirm_password" data-password-match="password" data-password-label="confirm password" type="password" autocomplete="new-password" minlength="12" maxlength="72" data-password-toggle data-password-policy required><button type="submit" class="auth-submit">Create Account</button></form><p>Already have an account? <a href="login.php">Sign in</a>.</p><p><a href="index.php">Return to home</a></p></section></main><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
</body></html>
