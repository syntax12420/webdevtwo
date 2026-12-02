<?php
require_once __DIR__ . '/bootstrap.php';
if (!function_exists('render_site_ui')) {
    function render_site_ui(): void {
        $siteUiUser = current_user();
        if (!$siteUiUser) { ?>
<dialog class="site-dialog" id="site-auth-dialog" aria-labelledby="site-auth-dialog-title">
  <div class="site-dialog-card">
    <button class="site-dialog-close" type="button" data-dialog-close aria-label="Close sign-in and registration dialog">×</button>
    <a class="site-dialog-brand" href="index.php">Babies <span>Baby Products Trading</span></a>
    <h2 class="site-dialog-title" id="site-auth-dialog-title">Welcome back</h2>
    <p class="site-dialog-intro" id="site-auth-dialog-intro">Sign in to access your account and saved cart.</p>
    <div class="site-auth-tabs" role="tablist" aria-label="Account access">
      <button type="button" id="site-auth-tab-login" role="tab" aria-controls="site-auth-panel-login" aria-selected="true" data-auth-view="login">Sign In</button>
      <button type="button" id="site-auth-tab-register" role="tab" aria-controls="site-auth-panel-register" aria-selected="false" data-auth-view="register" tabindex="-1">Register</button>
    </div>
    <section class="site-auth-panel" id="site-auth-panel-login" role="tabpanel" aria-labelledby="site-auth-tab-login" data-auth-panel="login">
      <p class="site-auth-feedback" role="alert" data-auth-feedback="login" hidden></p>
      <form class="site-auth-form" method="post" action="login.php" autocomplete="on" data-auth-form="login">
        <?= csrf_field() ?>
        <input type="hidden" name="next" value="index.php">
        <label for="site-login-email">Email address<input id="site-login-email" name="email" type="email" autocomplete="email" maxlength="254" required></label>
        <label for="site-login-password">Password</label><input id="site-login-password" name="password" type="password" autocomplete="current-password" data-password-toggle data-password-label="password" required>
        <a class="auth-forgot-password" href="forgot-password.php">Forgot your password?</a>
        <button class="auth-submit" type="submit">Sign In</button>
      </form>
      <p class="site-auth-switch">New here? <button type="button" data-auth-switch="register">Create a customer account</button></p>
    </section>
    <section class="site-auth-panel" id="site-auth-panel-register" role="tabpanel" aria-labelledby="site-auth-tab-register" data-auth-panel="register" hidden>
      <p class="site-auth-feedback" role="alert" data-auth-feedback="register" hidden></p>
      <form class="site-auth-form" method="post" action="signup.php" autocomplete="on" data-auth-form="register">
        <?= csrf_field() ?>
        <label for="site-register-name">Full name<input id="site-register-name" name="full_name" type="text" autocomplete="name" minlength="2" maxlength="160" pattern="\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*" data-person-name title="Use letters, spaces, apostrophes and hyphens." aria-describedby="site-register-name-error" required></label><small id="site-register-name-error" class="field-validation" aria-live="polite" hidden></small>
        <label for="site-register-email">Email address<input id="site-register-email" name="email" type="email" autocomplete="email" maxlength="254" required></label>
        <label for="site-register-password">Password</label><input id="site-register-password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" data-password-toggle data-password-policy required><small>Use at least 12 characters.</small>
        <label for="site-register-confirm">Confirm password</label><input id="site-register-confirm" name="confirm_password" data-password-match="site-register-password" data-password-label="confirm password" type="password" autocomplete="new-password" minlength="12" maxlength="72" data-password-toggle data-password-policy required>
        <button class="auth-submit" type="submit">Create Account</button>
      </form>
      <p class="site-auth-switch">Already have an account? <button type="button" data-auth-switch="login">Sign in</button></p>
    </section>
  </div>
</dialog>
<?php } else { ?>
<dialog class="site-dialog" id="site-signout-dialog" aria-labelledby="site-signout-title">
  <div class="site-dialog-card">
    <button class="site-dialog-close" type="button" data-dialog-close aria-label="Close sign-out confirmation">×</button>
    <span class="site-dialog-brand">Babies <span>Baby Products Trading</span></span>
    <h2 class="site-dialog-title" id="site-signout-title">Sign out?</h2>
    <p class="site-dialog-intro">Your current session will end. Your account cart remains saved to your account.</p>
    <form method="post" action="logout.php">
      <?= csrf_field() ?>
      <div class="site-dialog-actions">
        <button class="secondary-button" type="button" data-dialog-close>Cancel</button>
        <button class="primary-button" type="submit">Sign Out</button>
      </div>
    </form>
  </div>
</dialog>
<?php }
        echo '<link rel="stylesheet" href="password-ui.css?v=' . rawurlencode((string)filemtime(dirname(__DIR__) . '/password-ui.css')) . '">';
        echo '<script src="person-name-validation.js?v=' . rawurlencode((string)filemtime(dirname(__DIR__) . '/person-name-validation.js')) . '" defer></script>';
        echo '<script src="password-ui.js?v=' . rawurlencode((string)filemtime(dirname(__DIR__) . '/password-ui.js')) . '" defer></script>';
        echo '<script src="site-ui.js?v=' . rawurlencode((string)filemtime(dirname(__DIR__) . '/site-ui.js')) . '" defer></script>';
    }
}
