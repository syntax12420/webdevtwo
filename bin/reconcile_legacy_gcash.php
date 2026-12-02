<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/payment-reconciliation.php';
$options = getopt('', ['apply','payment-verified','evidence:','actor-id:']);
try {
    if (isset($options['apply'])) {
        $actor = $options['actor-id'] ?? null;
        if ($actor !== null && (!is_string($actor) || !preg_match('/\A[1-9][0-9]*\z/', $actor))) throw new InvalidArgumentException('Use a valid --actor-id.');
        $result = reconcile_legacy_gcash_order8(db(), isset($options['payment-verified']),
            is_string($options['evidence'] ?? null) ? $options['evidence'] : '', $actor !== null ? (int)$actor : null);
        echo json_encode($result, JSON_PRETTY_PRINT), PHP_EOL;
    } else {
        $snapshot = legacy_gcash_order8_snapshot(db());
        echo json_encode(['dry_run'=>true, 'order_id'=>8, 'eligible'=>$snapshot['eligible'], 'already_reconciled'=>$snapshot['already_reconciled'],
            'order_payment_status'=>$snapshot['order']['payment_status'], 'latest_payment_status'=>$snapshot['payment']['status']], JSON_PRETTY_PRINT), PHP_EOL;
        echo "No data changed. Apply only after verified collection with --apply --payment-verified --evidence=\"Actual verified receipt/reference and review note\".\n";
    }
} catch (PDOException $error) {
    log_server_exception('legacy GCash reconciliation failed', $error);
    fwrite(STDERR, "Reconciliation failed; inspect the server log. No partial change was committed.\n");
    exit(1);
} catch (Throwable $error) {
    log_server_exception('legacy GCash reconciliation failed', $error);
    fwrite(STDERR, $error instanceof RuntimeException ? $error->getMessage() . PHP_EOL : "Reconciliation could not complete.\n");
    exit(1);
}
