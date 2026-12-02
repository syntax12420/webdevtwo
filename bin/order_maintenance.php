<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/order-maintenance.php';

try {
    $apply=false; $expire=false; $cards=false; $limit=25; $after=null; $lock=null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply=true;
        elseif ($arg === '--expire-gcash') $expire=true;
        elseif ($arg === '--reconcile-cards') $cards=true;
        elseif (preg_match('/\A--limit=([0-9]+)\z/', $arg, $match)) $limit=(int)$match[1];
        elseif (preg_match('/\A--after-id=([0-9]+)\z/', $arg, $match)) $after=(int)$match[1];
        elseif ($arg === '--help') {
            echo "Usage: php bin/order_maintenance.php [--expire-gcash] [--reconcile-cards] [--apply] [--limit=25] [--after-id=0]\n",
                "Defaults to read-only preview of both tasks. Recurring apply runs use a private locked cursor.\n";
            exit(0);
        } else throw new InvalidArgumentException('Unknown option. Use --help.');
    }
    if (!$expire && !$cards) $expire=$cards=true;
    if ($limit < 1 || $limit > 100) throw new InvalidArgumentException('Use --limit=1 through --limit=100.');
    $pdo=db(); $config=app_config(); $state=[];
    $fingerprint=hash('sha256', implode('|', [(string)$config['db_host'], (string)$config['db_port'],
        (string)$config['db_name'], (string)($config['paymongo_confirmation_mode'] ?? 'webhook'),
        hash('sha256', (string)($config['paymongo_secret_key'] ?? ''))]));
    if ($apply) {
        $file=dirname(__DIR__) . '/storage/private/order-maintenance-cursor-' . $fingerprint . '.json';
        $lock=fopen($file, 'c+');
        if (!$lock || !flock($lock, LOCK_EX|LOCK_NB)) throw new RuntimeException('Maintenance is already running or private storage is unavailable.');
        @chmod($file, 0600);
        $state=json_decode(stream_get_contents($lock) ?: '{}', true);
        if (!is_array($state)) $state=[];
    }
    $results=[];
    foreach (['expire_gcash'=>$expire, 'reconcile_cards'=>$cards] as $job=>$enabled) {
        if (!$enabled) continue;
        $saved=$state[$job] ?? 0;
        $cursor=$after ?? (is_int($saved) && $saved >= 0 ? $saved : 0);
        $result=$job === 'expire_gcash' ? expire_unpaid_gcash_orders($pdo, $limit, $apply, $cursor)
            : reconcile_pending_card_orders($pdo, $limit, $apply, $cursor);
        $results[]=$result;
        if ($apply && ($result['enabled'] ?? true)) $state[$job]=$result['more'] ? $result['next_after_id'] : 0;
    }
    if (is_resource($lock)) {
        rewind($lock); ftruncate($lock, 0);
        if (fwrite($lock, json_encode($state, JSON_THROW_ON_ERROR)) === false) throw new RuntimeException('Maintenance cursor could not be saved.');
        fflush($lock); flock($lock, LOCK_UN); fclose($lock); $lock=null;
    }
    echo json_encode(['mode'=>$apply ? 'apply' : 'preview', 'results'=>$results], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), PHP_EOL;
    foreach ($results as $result) if ($result['errors']) exit(2);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if (isset($lock) && is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
    log_server_exception('maintenance command failed', $error);
    fwrite(STDERR, $error instanceof InvalidArgumentException ? $error->getMessage() . PHP_EOL
        : "Maintenance could not complete. Check the server log and retry.\n");
    exit(1);
}
