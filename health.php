<?php
declare(strict_types=1);
// Minimal public readiness probe: never returns credentials, table rows or SQL errors.
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    json_response(['ok'=>false],405);
}
try {
    db()->query('SELECT 1')->fetchColumn();
    json_response(['ok'=>true,'runtime'=>'php','database'=>true]);
} catch (Throwable $error) {
    json_response(['ok'=>false,'runtime'=>'php','database'=>false],503);
}
