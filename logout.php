<?php
require_once __DIR__ . '/includes/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid) log_audit('auth.logout',$uid);
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', ['expires'=>time()-42000,'path'=>$params['path'],'domain'=>$params['domain'],'secure'=>$params['secure'],'httponly'=>$params['httponly'],'samesite'=>'Lax']);
    }
    session_destroy();
    header('Location: index.php'); exit;
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sign out</title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="loginstyle.css"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience"><main class="auth-container"><section class="auth-card"><h1>Sign out?</h1><p>Your server-side session will be ended. Your account cart stays saved.</p><form method="post"><?=csrf_field()?><button type="submit" class="auth-submit">Sign Out</button></form><p><a href="index.php">Cancel</a></p></section></main></body></html>
