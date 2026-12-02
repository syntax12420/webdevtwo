<?php
declare(strict_types=1);

// Shared security, session, configuration, and database helpers for WBDV.
date_default_timezone_set('Asia/Manila');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: SAMEORIGIN');

if (!defined('APP_NAME')) define('APP_NAME', 'Babies Baby Products Trading');
if (!defined('APP_VERSION')) define('APP_VERSION', '1.5.0');

function app_config(): array {
    static $config = null;
    if ($config !== null) return $config;
    $defaults = [
        'db_host' => getenv('WBDV_DB_HOST') ?: '127.0.0.1',
        'db_port' => getenv('WBDV_DB_PORT') ?: '3307',
        'db_name' => getenv('WBDV_DB_NAME') ?: 'wbdv_db',
        'db_user' => getenv('WBDV_DB_USER') !== false ? getenv('WBDV_DB_USER') : 'root',
        'db_pass' => getenv('WBDV_DB_PASS') !== false ? getenv('WBDV_DB_PASS') : '',
        'app_key' => getenv('WBDV_APP_KEY') ?: 'CHANGE-THIS-LOCAL-DEMO-KEY-BEFORE-DEPLOYMENT',
        'app_base_url' => getenv('WBDV_APP_BASE_URL') ?: 'http://localhost/webdevtwo',
        'paymongo_secret_key' => getenv('WBDV_PAYMONGO_SECRET_KEY') ?: '',
        'paymongo_public_key' => getenv('WBDV_PAYMONGO_PUBLIC_KEY') ?: '',
        'paymongo_webhook_secret' => getenv('WBDV_PAYMONGO_WEBHOOK_SECRET') ?: '',
        'paymongo_live' => filter_var(getenv('WBDV_PAYMONGO_LIVE') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'local_card_test_mode' => false,
        'paymongo_confirmation_mode' => 'webhook',
        'paymongo_auto_processing' => false,
        'flash_sale_starts_at' => getenv('WBDV_FLASH_SALE_STARTS_AT') ?: '',
        'flash_sale_ends_at' => getenv('WBDV_FLASH_SALE_ENDS_AT') ?: '',
        'flash_sale_label' => getenv('WBDV_FLASH_SALE_LABEL') ?: 'Flash Sale',
    ];
    $localFile = dirname(__DIR__) . '/config.local.php';
    if (is_file($localFile)) {
        $local = require $localFile;
        if (is_array($local)) $defaults = array_merge($defaults, $local);
    }
    // Explicit process settings take precedence, including isolated test DBs and
    // secrets supplied by the hosting environment rather than a local file.
    foreach ([
        'WBDV_DB_HOST'=>'db_host','WBDV_DB_PORT'=>'db_port','WBDV_DB_NAME'=>'db_name',
        'WBDV_DB_USER'=>'db_user','WBDV_DB_PASS'=>'db_pass','WBDV_APP_KEY'=>'app_key',
        'WBDV_APP_BASE_URL'=>'app_base_url','WBDV_PAYMONGO_SECRET_KEY'=>'paymongo_secret_key',
        'WBDV_PAYMONGO_PUBLIC_KEY'=>'paymongo_public_key',
        'WBDV_PAYMONGO_WEBHOOK_SECRET'=>'paymongo_webhook_secret',
        'WBDV_PAYMONGO_CONFIRMATION_MODE'=>'paymongo_confirmation_mode',
        'WBDV_FLASH_SALE_STARTS_AT'=>'flash_sale_starts_at',
        'WBDV_FLASH_SALE_ENDS_AT'=>'flash_sale_ends_at','WBDV_FLASH_SALE_LABEL'=>'flash_sale_label',
    ] as $environment => $key) {
        $value = getenv($environment);
        if ($value !== false) $defaults[$key] = $value;
    }
    if (getenv('WBDV_PAYMONGO_LIVE') !== false) {
        $defaults['paymongo_live'] = filter_var(getenv('WBDV_PAYMONGO_LIVE'), FILTER_VALIDATE_BOOLEAN);
    }
    if (getenv('WBDV_LOCAL_CARD_TEST_MODE') !== false) {
        $defaults['local_card_test_mode'] = filter_var(getenv('WBDV_LOCAL_CARD_TEST_MODE'), FILTER_VALIDATE_BOOLEAN);
    }
    if (getenv('WBDV_PAYMONGO_AUTO_PROCESSING') !== false) {
        $defaults['paymongo_auto_processing'] = filter_var(getenv('WBDV_PAYMONGO_AUTO_PROCESSING'), FILTER_VALIDATE_BOOLEAN);
    }
    $config = $defaults;
    return $config;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $c = app_config();
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $c['db_host'], $c['db_port'], $c['db_name']);
    $pdo = new PDO($dsn, (string)$c['db_user'], (string)$c['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+08:00'");
    return $pdo;
}

function e(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string {
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['_csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool {
    $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
    return is_string($submitted) && isset($_SESSION['_csrf']) && hash_equals((string)$_SESSION['_csrf'], $submitted);
}

function require_csrf(): void {
    if (!csrf_valid()) {
        if (str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || str_contains(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) json_response(['ok' => false, 'error' => 'Your session token has expired. Refresh the page and try again.'], 403);
        http_response_code(403);
        exit('Your session token has expired. Go back, refresh the page, and try again.');
    }
}

function current_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    try {
        $stmt = db()->prepare('SELECT id, full_name, email, role, is_active, password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$_SESSION['user_id']]);
        $user = $stmt->fetch();
        $fingerprint = $_SESSION['_auth_fingerprint'] ?? null;
        if (!$user || !(int)$user['is_active'] || !is_string($fingerprint)
            || !hash_equals(auth_session_fingerprint((string)$user['password_hash']), $fingerprint)) {
            unset($_SESSION['user_id'], $_SESSION['_auth_fingerprint'], $_SESSION['receipt_order_grants'],
                $_SESSION['reorder_tokens'], $_SESSION['admin_reset_link'], $_SESSION['admin_catalog_draft']);
            return null;
        }
        unset($user['password_hash']);
        return $user;
    } catch (Throwable $ex) {
        return null;
    }
}

/** A password-hash change revokes every previously authenticated session. */
function auth_session_fingerprint(string $passwordHash): string {
    return hash_hmac('sha256', $passwordHash, (string)app_config()['app_key']);
}

function establish_authenticated_session(int $userId, string $passwordHash): void {
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['_auth_fingerprint'] = auth_session_fingerprint($passwordHash);
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
}

/** Detailed diagnostics belong in the server log, never a browser response. */
function log_server_exception(string $context, Throwable $error): void {
    error_log('WBDV ' . $context . ' [' . get_class($error) . ']: ' . $error->getMessage());
}

/** All administrator permissions; departmental staff retain explicit grants. */
function admin_business_permissions(): array {
    return [
        'products.add', 'products.edit', 'products.inventory', 'products.availability', 'products.variants',
        'categories.manage', 'orders.view', 'orders.manage', 'payments.review',
        'refunds.view', 'refunds.review', 'logistics.view', 'logistics.ship', 'settings.tracking',
        'tickets.view', 'tickets.claim', 'tickets.assign', 'tickets.reply', 'tickets.status', 'tickets.reopen',
        'crm.routing', 'customers.view', 'customers.recovery',
        'admins.accounts', 'permissions.manage', 'audit.view',
    ];
}

function has_permission(string $permission, ?array $user = null): bool {
    $user ??= current_user();
    if (!$user || !in_array($user['role'] ?? '', ['admin', 'staff'], true)) return false;
    if (isset($user['is_active']) && !(int)$user['is_active']) return false;
    if (($user['role'] ?? '') === 'admin' && in_array($permission, admin_business_permissions(), true)) return true;
    try {
        $stmt = db()->prepare('SELECT 1 FROM user_permissions WHERE user_id = ? AND permission_key = ? LIMIT 1');
        $stmt->execute([(int)$user['id'], $permission]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $ex) {
        return false;
    }
}

function require_login(): array {
    $user = current_user();
    if (!$user) {
        $next = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        if ($query !== '') $next .= '?' . $query;
        header('Location: login.php?next=' . rawurlencode($next));
        exit;
    }
    return $user;
}

function require_permission(string $permission): array {
    $user = require_login();
    if (!has_permission($permission, $user)) {
        http_response_code(403);
        exit('You are not authorized to perform this action.');
    }
    return $user;
}

function json_response(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_json(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function make_reference(string $prefix, int $bytes = 9): string {
    return $prefix . '-' . strtoupper(bin2hex(random_bytes($bytes)));
}

function money_to_cents(string|int|float $decimal): int {
    $value = trim((string)$decimal);
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) throw new RuntimeException('Invalid monetary value.');
    return ((int)$m[1] * 100) + (int)str_pad($m[2] ?? '0', 2, '0');
}

/**
 * Strict audit writer for critical changes. Failure rolls back with the caller's
 * business transaction rather than committing an unrecorded administrative edit.
 */
function insert_audit_in_transaction(
    PDO $pdo,
    ?int $actorUserId,
    string $event,
    ?int $targetUserId = null,
    array $details = []
): void {
    if (!$pdo->inTransaction()) throw new LogicException('Audit requires an open transaction.');
    $ipHash = hash_hmac(
        'sha256',
        (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
        (string)app_config()['app_key']
    );
    $pdo->prepare('INSERT INTO audit_logs (actor_user_id,event_key,target_user_id,details_json,ip_hash,created_at) VALUES (?,?,?,?,?,NOW())')
        ->execute([
            $actorUserId, $event, $targetUserId,
            json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $ipHash,
        ]);
}

function log_audit(string $event, ?int $targetUserId = null, array $details = []): void {
    try {
        $actor = current_user();
        $stmt = db()->prepare('INSERT INTO audit_logs (actor_user_id, event_key, target_user_id, details_json, ip_hash, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $cfg = app_config();
        $ipHash = hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), (string)$cfg['app_key']);
        $stmt->execute([$actor['id'] ?? null, $event, $targetUserId, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $ipHash]);
    } catch (Throwable $ex) {
        // Audit failures must not expose internal database information to visitors.
        error_log('WBDV audit write failed.');
    }
}

function rate_limit(string $scope, string $identity, int $maxAttempts, int $windowSeconds): bool {
    $pdo = db();
    $cfg = app_config();
    $keyHash = hash_hmac('sha256', $identity, (string)$cfg['app_key']);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, window_started_at, attempts FROM rate_limits WHERE scope_key = ? AND identity_hash = ? FOR UPDATE');
        $stmt->execute([$scope, $keyHash]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->prepare('INSERT INTO rate_limits (scope_key, identity_hash, window_started_at, attempts) VALUES (?, ?, NOW(), 1)')->execute([$scope, $keyHash]);
            $pdo->commit();
            return true;
        }
        $elapsedStmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, ?, NOW())');
        $elapsedStmt->execute([$row['window_started_at']]);
        $elapsed = (int)$elapsedStmt->fetchColumn();
        if ($elapsed >= $windowSeconds) {
            $pdo->prepare('UPDATE rate_limits SET window_started_at = NOW(), attempts = 1 WHERE id = ?')->execute([$row['id']]);
            $pdo->commit();
            return true;
        }
        if ((int)$row['attempts'] >= $maxAttempts) {
            $pdo->commit();
            return false;
        }
        $pdo->prepare('UPDATE rate_limits SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return false;
    }
}

function order_statuses(): array {
    return ['Order Received', 'Processing', 'Preparing for Shipment', 'Waiting for Courier Pickup', 'Shipped', 'In Transit', 'Delivered', 'Cancelled'];
}

/** Persist an in-site customer notification. The dedupe key makes retries idempotent. */
function create_customer_notification(PDO $pdo, ?int $userId, string $type, string $title, string $message, string $targetType = 'account', ?int $targetId = null, ?string $targetRef = null, ?string $dedupeKey = null): void {
    if (!$userId || $userId < 1) return;
    if (!in_array($targetType, ['order', 'ticket', 'refund', 'account'], true)) $targetType = 'account';
    $dedupeKey ??= $type . ':' . ($targetId ?? 'none') . ':' . hash('sha256', $title . '|' . $message);
    $stmt = $pdo->prepare('INSERT IGNORE INTO customer_notifications (user_id,type,title,message,target_type,target_id,target_ref,dedupe_key,is_read,created_at) VALUES (?,?,?,?,?,?,?,?,0,NOW())');
    $stmt->execute([$userId, substr($type, 0, 60), substr($title, 0, 180), substr($message, 0, 1000), $targetType, $targetId, $targetRef, substr($dedupeKey, 0, 190)]);
}

function notify_order_status(PDO $pdo, array $order, string $status): void {
    if (empty($order['user_id'])) return;
    create_customer_notification(
        $pdo,
        (int)$order['user_id'],
        'order_status',
        'Order status updated',
        'Order ' . (string)$order['order_ref'] . ' is now ' . $status . '.',
        'order',
        (int)$order['id'],
        (string)$order['order_ref'],
        'order-status:' . (int)$order['id'] . ':' . $status
    );
}

/** Compatibility shim: page visits never confirm courier movement or delivery. */
function advance_order_statuses(?int $orderId = null): void {
    // Existing integrations may still call this function. Authorized commands
    // in order_workflow.php are the sole fulfillment transition path.
}

require_once __DIR__ . '/local-card-testing.php';
