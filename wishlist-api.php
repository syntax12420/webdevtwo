<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/wishlist.php';

header('Cache-Control: private, no-store, max-age=0');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method,['GET','POST'],true)) {
    header('Allow: GET, POST');
    json_response(['ok'=>false,'error'=>'Unsupported request method.'],405);
}
try {
    $user = current_user();
    if ($method === 'GET' && !$user) json_response(['ok'=>true,'mode'=>'guest','slugs'=>[]]);
    if (!$user) json_response(['ok'=>false,'error'=>'Sign in as a customer to save an account wishlist.'],401);
    if ($user['role'] !== 'customer') json_response(['ok'=>false,'error'=>'Wishlists are available to customer accounts only.'],403);
    if ($method === 'POST') {
        require_csrf();
        $data = request_json();
        $slug = is_string($data['slug'] ?? null) ? trim($data['slug']) : '';
        if (!preg_match('/\A[a-z0-9-]{3,100}\z/',$slug) || !is_bool($data['saved'] ?? null)) {
            json_response(['ok'=>false,'error'=>'Choose a valid product and wishlist action.'],422);
        }
        if (!rate_limit('customer-wishlist',(string)$user['id'],120,900)) {
            json_response(['ok'=>false,'error'=>'Too many wishlist changes. Please wait a moment.'],429);
        }
        customer_wishlist_save(db(),(int)$user['id'],$slug,$data['saved']);
    }
    json_response(['ok'=>true,'mode'=>'account','slugs'=>customer_wishlist_slugs(db(),(int)$user['id'])]);
} catch (Throwable $error) {
    if ($error instanceof RuntimeException && !($error instanceof PDOException)) {
        json_response(['ok'=>false,'error'=>$error->getMessage()],422);
    }
    error_log('WBDV wishlist request failed [' . get_class($error) . '].');
    json_response(['ok'=>false,'error'=>'Your wishlist is temporarily unavailable. Please try again.'],503);
}
