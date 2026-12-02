<?php
declare(strict_types=1);

// Authorized read-only audit viewer with date filters and pagination.
require_once __DIR__ . '/includes/bootstrap.php';
$actor = require_permission('audit.view');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');

function wbdv_audit_date(string $value, DateTimeZone $timezone): ?DateTimeImmutable {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $warnings = DateTimeImmutable::getLastErrors();
    if (!$date || ($warnings !== false && ($warnings['warning_count'] || $warnings['error_count']))) return null;
    if ($date->format('Y-m-d') !== $value) return null;
    $year = (int)$date->format('Y');
    return $year >= 1000 && $year <= 9998 ? $date : null;
}

$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$startInput = is_string($_GET['start'] ?? null)
    ? $_GET['start'] : $today->modify('-29 days')->format('Y-m-d');
$endInput = is_string($_GET['end'] ?? null) ? $_GET['end'] : $today->format('Y-m-d');
$pageInput = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $pageInput !== false ? max(1, min(100000, $pageInput)) : 1;
$rows = [];
$hasNext = false;
$errors = [];
$queryFailed = false;
$start = wbdv_audit_date($startInput, $timezone);
$end = wbdv_audit_date($endInput, $timezone);
if (!$start || !$end) $errors[] = 'Use real calendar dates in YYYY-MM-DD format, in years 1000 through 9998.';
if ($start && $end && $start > $end) $errors[] = 'The start date must be on or before the end date.';

if ($errors) {
    http_response_code(422);
} else {
    try {
        // A bounded server-calculated integer is the only interpolated SQL value.
        $offset = ($page - 1) * 50;
        $statement = db()->prepare(
            'SELECT a.id,a.created_at,a.event_key,a.details_json,u.full_name AS actor_name
             FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_user_id
             WHERE a.created_at >= ? AND a.created_at < ?
             ORDER BY a.created_at DESC,a.id DESC LIMIT 51 OFFSET ' . $offset
        );
        $statement->execute([
            $start->format('Y-m-d 00:00:00'),
            $end->modify('+1 day')->format('Y-m-d 00:00:00'),
        ]);
        $rows = $statement->fetchAll();
        $hasNext = count($rows) > 50;
        if ($hasNext) array_pop($rows);
    } catch (Throwable $exception) {
        error_log('WBDV audit report failed: ' . get_class($exception));
        http_response_code(503);
        $queryFailed = true;
    }
}

function wbdv_audit_page_url(int $page, string $start, string $end): string {
    return 'audit-report.php?' . http_build_query(['start' => $start, 'end' => $end, 'page' => $page]);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Audit trail</title>
    <link rel="stylesheet" href="common.css">
    <link rel="stylesheet" href="homestyle.css">
    <link rel="stylesheet" href="site-ui.css?v=<?= (int)filemtime(__DIR__ . '/site-ui.css') ?>">
    <style>
        :root { color-scheme: light; font: 16px/1.5 system-ui, sans-serif; color: #17253c; background: #f4f7fb; }
        body { margin: 0; padding: 1.5rem; }
        main { max-width: 80rem; margin: auto; }
        form, .report { background: white; border: 1px solid #d6dfeb; border-radius: .75rem; padding: 1rem; }
        form { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; margin: 1.5rem 0; }
        label { display: grid; gap: .4rem; font-size: .9rem; }
        input, button { font: inherit; padding: .65rem; border: 1px solid #73849b; border-radius: .35rem; }
        button { color: white; background: #2057a0; cursor: pointer; }
        a { color: #164e99; }
        .table-wrap { overflow: auto; }
        table { border-collapse: collapse; width: 100%; }
        th, td { padding: .8rem; border-bottom: 1px solid #d6dfeb; text-align: left; vertical-align: top; }
        td:first-child { white-space: nowrap; }
        code { white-space: pre-wrap; overflow-wrap: anywhere; }
        .pagination { display: flex; flex-wrap: wrap; align-items: center; gap: 1.5rem; padding-top: 1rem; }
        .error { color: #9a1919; }
    </style>
    <link rel="stylesheet" href="admin-workspace.css?v=<?= (int)filemtime(__DIR__ . '/admin-workspace.css') ?>">
</head>
<body class="admin-report admin-workspace" data-admin-page="audit-report">
<?php require_once __DIR__ . '/includes/admin-presentation.php'; admin_presentation_report_header($actor); ?>
<div class="admin-layout">
<?php admin_presentation_report_sidebar($actor,'audit-report'); ?>
<main class="admin-main">
    <a href="admin.php">Admin workspace</a>
    <h1>Audit trail</h1>
    <p>Saved administrative activity, newest first. Each page shows up to 50 records.</p>
    <form method="get" action="audit-report.php">
        <label>Start date <input type="date" name="start" value="<?= e($startInput) ?>" required></label>
        <label>End date <input type="date" name="end" value="<?= e($endInput) ?>" required></label>
        <button type="submit">Filter audit records</button>
    </form>
    <?php if ($errors): ?>
        <div class="error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
    <?php elseif ($queryFailed): ?>
        <p class="error" role="alert">The audit trail could not load. Check the database connection and schema, then try again.</p>
    <?php else: ?>
        <section class="report" aria-label="Audit records">
            <h2><?= e($startInput) ?> through <?= e($endInput) ?></h2>
            <p>Filter dates use the existing database DATETIME convention. Keep that convention aligned with Asia/Manila.</p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th scope="col">When</th><th scope="col">Actor</th><th scope="col">Event</th><th scope="col">Details</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><?= e($row['created_at']) ?></td>
                            <td><?= e($row['actor_name'] ?? 'System / unavailable') ?></td>
                            <td><?= e($row['event_key']) ?></td>
                            <td><code><?= e($row['details_json'] ?? '') ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?><tr><td colspan="4">No audit records on this page for the selected dates.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <nav class="pagination" aria-label="Audit pages">
                <?php if ($page > 1): ?><a href="<?= e(wbdv_audit_page_url($page - 1, $startInput, $endInput)) ?>">Previous page</a><?php endif; ?>
                <span>Page <?= number_format($page) ?></span>
                <?php if ($hasNext && $page < 100000): ?><a href="<?= e(wbdv_audit_page_url($page + 1, $startInput, $endInput)) ?>">Next page</a><?php endif; ?>
            </nav>
        </section>
    <?php endif; ?>
</main>
</div>
<script src="admin-workspace.js?v=<?= (int)filemtime(__DIR__ . '/admin-workspace.js') ?>" defer></script>
</body>
</html>
