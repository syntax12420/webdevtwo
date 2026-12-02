<?php
declare(strict_types=1);

// Authorized weekly/monthly view of saved order values.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/sales.php';
$actor = require_permission('orders.view');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');

$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$defaultStart = $today->modify('first day of this month')->format('Y-m-d');
$defaultEnd = $today->format('Y-m-d');
$period = is_string($_GET['period'] ?? null) ? $_GET['period'] : 'monthly';
$startInput = is_string($_GET['start'] ?? null) ? $_GET['start'] : $defaultStart;
$endInput = is_string($_GET['end'] ?? null) ? $_GET['end'] : $defaultEnd;
$errors = [];
$rows = [];
$queryFailed = false;

function report_date(string $value, DateTimeZone $timezone): ?DateTimeImmutable {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $warnings = DateTimeImmutable::getLastErrors();
    if (!$date || ($warnings !== false && ($warnings['warning_count'] || $warnings['error_count']))) return null;
    return $date->format('Y-m-d') === $value ? $date : null;
}

function report_peso(string|int|float $amount): string {
    return '₱' . number_format((float)$amount, 2, '.', ',');
}

if (!in_array($period, ['weekly', 'monthly'], true)) $errors[] = 'Choose weekly or monthly grouping.';
$start = report_date($startInput, $timezone);
$end = report_date($endInput, $timezone);
if (!$start || !$end) $errors[] = 'Enter valid calendar dates in YYYY-MM-DD format.';
if ($start && $end && $start > $end) $errors[] = 'The start date must be on or before the end date.';
if ($start && $end && ($start->format('Y') < '1000' || $end->format('Y') > '9998')) {
    $errors[] = 'Use dates within MySQL DATETIME range, through year 9998.';
}

if ($errors) {
    http_response_code(422);
} else {
    // Only these constant SQL expressions are interpolated; request dates are bound.
    $groupSql = $period === 'weekly'
        ? "DATE_FORMAT(DATE_SUB(DATE(o.created_at), INTERVAL WEEKDAY(o.created_at) DAY), '%Y-%m-%d')"
        : "DATE_FORMAT(o.created_at, '%Y-%m-01')";
    try {
        $paidSql = recognized_payment_sql('o');
        $statement = db()->prepare("
            SELECT $groupSql AS period_start,
                   COUNT(*) AS recognized_orders,
                   COALESCE(SUM(o.subtotal), 0) AS merchandise_value,
                   COALESCE(SUM(o.shipping_fee), 0) AS shipping_value,
                   COALESCE(SUM(o.total), 0) AS recognized_order_value
            FROM orders o
            WHERE o.created_at >= ? AND o.created_at < ?
              AND $paidSql
            GROUP BY period_start
            ORDER BY period_start
        ");
        $statement->execute([
            $start->format('Y-m-d 00:00:00'),
            $end->modify('+1 day')->format('Y-m-d 00:00:00'),
        ]);
        $rows = $statement->fetchAll();
    } catch (Throwable $exception) {
        error_log('WBDV sales report failed: ' . get_class($exception));
        http_response_code(503);
        $queryFailed = true;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Weekly and monthly sales report</title>
    <link rel="stylesheet" href="common.css">
    <link rel="stylesheet" href="homestyle.css">
    <link rel="stylesheet" href="site-ui.css?v=<?= (int)filemtime(__DIR__ . '/site-ui.css') ?>">
    <style>
        :root { color-scheme: light; font: 16px/1.5 system-ui, sans-serif; color: #17253c; background: #f4f7fb; }
        body { margin: 0; padding: 1.5rem; }
        main { max-width: 76rem; margin: auto; }
        form, .report { background: white; border: 1px solid #d6dfeb; border-radius: .75rem; padding: 1rem; }
        form { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; margin: 1.5rem 0; }
        label { display: grid; gap: .4rem; font-size: .9rem; }
        input, select, button { font: inherit; padding: .65rem; border: 1px solid #73849b; border-radius: .35rem; }
        button { color: white; background: #2057a0; cursor: pointer; }
        a { color: #164e99; }
        .table-wrap { overflow: auto; }
        table { border-collapse: collapse; width: 100%; }
        th, td { padding: .8rem; border-bottom: 1px solid #d6dfeb; text-align: left; white-space: nowrap; }
        .amount { text-align: right; font-variant-numeric: tabular-nums; }
        .error { color: #9a1919; }
        .note { color: #40516a; }
    </style>
    <link rel="stylesheet" href="admin-workspace.css?v=<?= (int)filemtime(__DIR__ . '/admin-workspace.css') ?>">
</head>
<body class="admin-report admin-workspace" data-admin-page="sales">
<?php require_once __DIR__ . '/includes/admin-presentation.php'; admin_presentation_report_header($actor); ?>
<div class="admin-layout">
<?php admin_presentation_report_sidebar($actor,'sales'); ?>
<main class="admin-main">
    <a href="admin.php">Admin workspace</a>
    <h1>Weekly and monthly sales report</h1>
    <p>Order-cohort recognized value: approved or COD-collected orders that are currently not cancelled, grouped by order creation date.</p>
    <p class="note">This report includes staff-approved GCash payments, recorded COD collections, and verified live card payments. Sandbox and unverified card payments are excluded. It shows order values, not settlement cashflow or net revenue. Refund reviews are not deducted because they do not establish completed refund transfers. Historical totals can change when orders are reviewed or cancelled.</p>
    <form method="get" action="sales-report.php">
        <label>Grouping
            <select name="period">
                <option value="weekly" <?= $period === 'weekly' ? 'selected' : '' ?>>Weekly (Monday start)</option>
                <option value="monthly" <?= $period === 'monthly' ? 'selected' : '' ?>>Monthly</option>
            </select>
        </label>
        <label>Start date <input type="date" name="start" value="<?= e($startInput) ?>" required></label>
        <label>End date <input type="date" name="end" value="<?= e($endInput) ?>" required></label>
        <button type="submit">View report</button>
    </form>
    <?php if ($errors): ?>
        <div class="error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
    <?php elseif ($queryFailed): ?>
        <p class="error" role="alert">The report could not load. Check the database connection and schema, then try again.</p>
    <?php else: ?>
        <section class="report" aria-label="Sales report results">
            <h2><?= e($startInput) ?> through <?= e($endInput) ?></h2>
            <p class="note">Dates follow the existing database DATETIME convention; keep MySQL and PHP aligned to Asia/Manila. Only selected dates are counted, so the first or last period may be partial. Periods with no qualifying orders are omitted.</p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th scope="col">Period starts</th><th scope="col" class="amount">Orders</th><th scope="col" class="amount">Merchandise</th><th scope="col" class="amount">Shipping</th><th scope="col" class="amount">Recognized order value</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <th scope="row"><?= e($row['period_start']) ?></th>
                            <td class="amount"><?= number_format((int)$row['recognized_orders'], 0, '.', ',') ?></td>
                            <td class="amount"><?= e(report_peso($row['merchandise_value'])) ?></td>
                            <td class="amount"><?= e(report_peso($row['shipping_value'])) ?></td>
                            <td class="amount"><?= e(report_peso($row['recognized_order_value'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?><tr><td colspan="5">No qualifying orders in this date range.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>
</div>
<script src="admin-workspace.js?v=<?= (int)filemtime(__DIR__ . '/admin-workspace.js') ?>" defer></script>
</body>
</html>
