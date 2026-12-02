<?php
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Forgot Password - <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="common.css">
  <link rel="stylesheet" href="app.css">
  <link rel="stylesheet" href="loginstyle.css">
  <link rel="stylesheet" href="homestyle.css">
  <link rel="stylesheet" href="site-ui.css">
<?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head>
<body class="customer-experience">
<main class="auth-container">
  <section class="auth-card">
    <a href="index.php" class="brand-link">Babies <span>Baby Products Trading</span></a>
    <h1>Forgot your password?</h1>
    <p>Ask the store team for help recovering your account. Have the email address registered to your account ready so staff can verify your identity.</p>
    <p><strong>Visit us</strong><br>Babies Baby Products Trading<br>834 Paliwas Rd, Obando, Bulacan</p>
    <p>After verifying your identity, authorized staff can provide a password reset link. The link can be used once and expires after 30 minutes.</p>
    <p>This website does not send password reset emails automatically. If you already received a reset link from staff, open that link to choose a new password.</p>
    <p><a href="login.php">Return to sign in</a></p>
    <p><a href="pages.php">Store details and location</a></p>
  </section>
</main>
<?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
</body>
</html>
