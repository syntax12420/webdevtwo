> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

> Current runtime fixes are applied. Use [Applied fixes and complete replacements](APPLIED-FIXES.md). The examples below are the earlier proposal; current Admin permissions and fixed two-decimal formatting supersede them.

# Roles, audit trail, sales reporting, and number formatting

These are implementation examples for the existing PHP application. They do not change runtime files until copied or applied. Paths below are relative to `C:\xampp\htdocs\webdevtwo`.

## 3. Remove Superadmin; retain Admin

### Analysis

The application currently has `customer`, `staff`, `admin`, and `superadmin`. Superadmin bypasses all permission checks. Admin receives business-operation permissions automatically; account management, permission delegation, audit access, and customer recovery require explicit grants. Removing the role without migrating those grants can lock the former owner out of administrative functions.

The supplied migration preserves that existing distinction through `user_permissions`, while exposing only Customer, Staff, and Admin roles. It does not give every existing administrator unrestricted management access.

### Implementation order

1. Back up `wbdv_db`, including `users`, `user_permissions`, and `audit_logs`. Use the existing database on port `3307`; do not re-import seed data to migrate roles.
2. Prepare the PHP changes below in a separate working copy. Pause account/permission edits and put the app in maintenance during the coordinated schema/code update.
3. Apply `snippets/roles.sql` through phpMyAdmin's SQL tab or the MySQL client connected to `127.0.0.1:3307`, after inspecting its account query. Existing account IDs remain intact, preserving orders, assignments, and audit references. The final `ALTER TABLE` is separate DDL and cannot be rolled back like the preceding DML transaction.
4. Deploy the prepared PHP files together. Sign in as the converted administrator, check management permissions, then test a limited staff account against both visible controls and direct POST requests.
5. Update provisioning and documentation. Restrict access to deployment SQL and guide files on the public host.

### Backend changes: `includes/bootstrap.php`

Remove this bypass from `has_permission()`:

```php
if (($user['role'] ?? '') === 'superadmin') return true;
```

Keep the existing admin business list and explicit-grant lookup. Explicitly reject unknown/customer roles before querying management permissions:

```php
function has_permission(string $permission, ?array $user = null): bool {
    $user ??= current_user();
    if (!$user || !in_array($user['role'] ?? '', ['staff', 'admin'], true)) return false;
    if ($user['role'] === 'admin'
        && in_array($permission, admin_business_permissions(), true)) return true;
    try {
        $statement = db()->prepare(
            'SELECT 1 FROM user_permissions WHERE user_id = ? AND permission_key = ? LIMIT 1'
        );
        $statement->execute([(int)$user['id'], $permission]);
        return (bool)$statement->fetchColumn();
    } catch (Throwable $exception) {
        return false;
    }
}
```

### Every hardcoded role check in `admin.php`

Apply these changes to the existing actions, retaining their CSRF and action permission checks:

| Location/action | Required replacement |
| --- | --- |
| `allowed_to_grant()` | Require both `permissions.manage` and the specific permission being granted. Remove the Superadmin exception. |
| `staff_create` | Keep `require_admin_permission('admins.accounts', $actor)`. Permit target roles only `staff`/`admin`. If target role is `admin`, require actor role `admin`. Validate all requested grants against the server's known permission list and `allowed_to_grant()`. |
| `staff_permissions` | Replace the protected-Superadmin check with a missing-account check and reject editing one's own grants. Keep server-side validation of every requested grant. Protect the last active administrator's management grants as described below. |
| `staff_toggle` | Reject self-disable. A staff actor with `admins.accounts` can manage only staff; only an admin actor with that permission can manage other admins. Lock active admins and reject disabling the final active one. |
| Staff creation role dropdown | Show the `admin` option only when `$actor['role'] === 'admin'`; label it `Administrator`. The backend must enforce the same rule. |
| Staff permissions table | Remove `Protected SuperAdmin` branch; show the account's explicit grants normally. Admin business permissions still come from its role. |
| Staff action visibility | Remove `role !== 'superadmin'`. Hide self-management controls; show permission editing only with `permissions.manage`, and account enable/disable only with `admins.accounts` plus the target-role restrictions above. |

```php
function allowed_to_grant(string $permission, array $actor): bool {
    return has_permission('permissions.manage', $actor)
        && has_permission($permission, $actor);
}

// Within staff_create after existing admins.accounts authorization:
if ($targetRole === 'admin' && $actor['role'] !== 'admin') {
    throw new RuntimeException('Only an authorized administrator can create administrators.');
}
```

An admin's automatic business permissions do not need duplicate rows in `user_permissions`. A restricted departmental account should retain role `staff` and receive only explicit grants.

### Last-administrator protection

Use one transaction for permission/account changes. Acquire active administrators in ID order before changing an administrator's status or grants; every route that can change these fields must use the same locking convention. A role change or account deletion needs the same protection if introduced later.

```php
// In staff_toggle, after authorization/CSRF and before modifying the target:
$pdo->beginTransaction();
$activeAdmins = $pdo->query(
    "SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id FOR UPDATE"
)->fetchAll(PDO::FETCH_COLUMN);
$find = $pdo->prepare('SELECT id, role, is_active FROM users WHERE id = ? FOR UPDATE');
$find->execute([$target]);
$targetUser = $find->fetch();
if (!$targetUser || $target === (int)$actor['id']) {
    throw new RuntimeException('You cannot change your own account state here.');
}
if ($actor['role'] !== 'admin' && $targetUser['role'] !== 'staff') {
    throw new RuntimeException('Staff account managers can manage staff only.');
}
if (!$active && $targetUser['role'] === 'admin' && (int)$targetUser['is_active'] === 1
    && count($activeAdmins) <= 1) {
    throw new RuntimeException('Keep at least one active administrator.');
}
$pdo->prepare('UPDATE users SET is_active = ?, updated_at = NOW() WHERE id = ?')
    ->execute([$active ? 1 : 0, $target]);
// Insert the strict audit record here, then commit. The existing catch rolls back.
$pdo->commit();
```

Also preserve at least one active admin holding **both** `admins.accounts` and `permissions.manage`; a role-only admin has no management grants. While holding the same active-admin locks, load those two grants using a locking read, calculate the remaining managers after the requested edit, and reject a result of zero before deleting grants or disabling the account:

```php
$managerGrants = $pdo->query(
    "SELECT p.user_id, p.permission_key
     FROM user_permissions p JOIN users u ON u.id = p.user_id
     WHERE u.role = 'admin' AND u.is_active = 1
       AND p.permission_key IN ('admins.accounts', 'permissions.manage')
     ORDER BY p.user_id, p.permission_key FOR UPDATE"
)->fetchAll();
$managerPermissions = [];
foreach ($managerGrants as $grant) {
    $managerPermissions[(int)$grant['user_id']][] = $grant['permission_key'];
}
// staff_permissions: simulate replacement only if the target is an active admin.
if ($action === 'staff_permissions' && $targetUser['role'] === 'admin'
    && (int)$targetUser['is_active'] === 1) {
    $managerPermissions[$target] = $requested;
}
// staff_toggle: simulate disabling an active admin.
if ($action === 'staff_toggle' && !$active) unset($managerPermissions[$target]);
$remainingManagers = array_filter($managerPermissions, static fn(array $permissions): bool =>
    in_array('admins.accounts', $permissions, true)
    && in_array('permissions.manage', $permissions, true)
);
if (!$remainingManagers) throw new RuntimeException('Keep an active administrator with account and permission management.');
```

Place that manager check before the `UPDATE`/grant deletion and before the commit, not after either operation. For `staff_permissions`, select `is_active` along with the target's ID and role. Retain the existing exception handlers that roll back an open transaction.

### CLI, schema, and documentation

A complete CLI example is included in [snippets/create-admin.php](snippets/create-admin.php). Copy it to bin/create_admin.php after preparing the role changes, and retire bin/create_superadmin.php. It creates the first active Admin with the four management grants in one transaction and serializes concurrent provisioning attempts. Existing installations with an active Admin use account management rather than running this initial setup.

1. Change `database/schema.sql`'s role ENUM to `ENUM('customer','staff','admin')`. A schema re-import will not alter an existing table; use the supplied migration.
2. Rename `bin/create_superadmin.php` to `bin/create_admin.php`. Keep its CLI-only gate, input checks, and password hashing. Check for an existing active admin rather than an existing superadmin. Inside one transaction, insert role `admin` and grant the same four management permissions listed in `roles.sql`; abort on failures and roll back. Keep first-admin setup unavailable through HTTP.
3. Update `README-XAMPP.md` provisioning heading, command, role/permission explanation, test checklist, and troubleshooting references. Update `IMPLEMENTATION-SUMMARY.md`'s provisioning statement. Describe Admin plus delegated Staff permissions accurately.
4. Search all active PHP, SQL, JS, and UI files for `superadmin`/`SuperAdmin` to locate remaining runtime references; migration/history documents may legitimately retain the old term.

## 4. Audit trail and weekly/monthly sales reports

### Analysis

`audit_logs` and `log_audit()` already exist. The admin audit tab displays the latest 100 records. Add date filters and pagination for useful historical review. The existing dashboard shows daily trends over 14 days; it needs a separate weekly/monthly report.

The current `log_audit()` intentionally catches failures, and many actions call it after committing. For operations that require a guaranteed audit record, insert that record inside the business transaction and allow a failure to roll the transaction back.

### Install the standalone audit viewer

1. Copy [snippets/audit-report.php](snippets/audit-report.php) to `C:\xampp\htdocs\webdevtwo\audit-report.php`. Its bootstrap include expects that root destination. It reads existing audit records and needs no new table.
2. Sign in as an administrator/staff account granted `audit.view` and open `http://localhost/webdevtwo/audit-report.php`. After the role migration, former superadmins retain that grant. An ordinary admin does not automatically receive it.
3. Add the following navigation link in the admin workspace. The standalone endpoint independently checks the permission, validates calendar dates, defaults to the past 30 days including today, and displays 50 rows per page with previous/next controls.

   ```php
   <?php if (has_permission('audit.view', $actor)): ?>
       <a href="audit-report.php">Audit trail</a>
   <?php endif; ?>
   ```

4. Check an allowed account, a denied account, invalid/reversed dates, and a date range with more than 50 saved events. Stored actor/event/details text must render as text, including any HTML-shaped content.

Use this standalone viewer directly, or adapt the alternative existing-tab example below; installing both viewers is optional. The strict transaction helper remains a separate change to mutation handlers.

### Strict backend audit helper

Add a distinct helper to `includes/bootstrap.php`; do not redeclare `log_audit()`:

```php
function insert_audit_in_transaction(
    PDO $pdo, int $actorUserId, string $event,
    ?int $targetUserId = null, array $details = []
): void {
    if (!$pdo->inTransaction()) throw new LogicException('An open transaction is required.');
    $detailsJson = json_encode(
        $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
    );
    $ipHash = hash_hmac(
        'sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
        (string)app_config()['app_key']
    );
    $pdo->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, event_key, target_user_id, details_json, ip_hash, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())'
    )->execute([$actorUserId, $event, $targetUserId, $detailsJson, $ipHash]);
}

// Example inside an authorized admin mutation's existing transaction:
insert_audit_in_transaction($pdo, (int)$actor['id'], 'staff.active_changed', $target, [
    'active' => (bool)$active,
]);
$pdo->commit();
```

Get the actor from the authenticated session. `target_user_id` identifies the affected user; order/product IDs belong in `details_json`. Record identifiers, changed fields, and before/after values where useful. Exclude passwords, reset tokens, card numbers, CVV, secrets, and unnecessary personal data. Make audit records view-only in the UI; database access controls and backups provide additional integrity protection.

### Audit date filter: backend and frontend

In `admin.php`, replace the existing `$canAudit` data query. Copy the parser below once into your shared helpers as `audit_date()`. Its distinct name avoids redeclaring the sales page's `report_date()` or standalone audit page's `wbdv_audit_date()`. Invalid dates should produce a visible validation message rather than silently widening the query.

```php
function audit_date(string $value, DateTimeZone $timezone): ?DateTimeImmutable {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $warnings = DateTimeImmutable::getLastErrors();
    if (!$date || ($warnings !== false && ($warnings['warning_count'] || $warnings['error_count']))) return null;
    if ($date->format('Y-m-d') !== $value) return null;
    $year = (int)$date->format('Y');
    return $year >= 1000 && $year <= 9998 ? $date : null;
}

if ($canAudit) {
    $timezone = new DateTimeZone('Asia/Manila');
    $today = new DateTimeImmutable('today', $timezone);
    $auditStart = is_string($_GET['audit_start'] ?? null)
        ? $_GET['audit_start'] : $today->modify('-29 days')->format('Y-m-d');
    $auditEnd = is_string($_GET['audit_end'] ?? null)
        ? $_GET['audit_end'] : $today->format('Y-m-d');
    $startDate = audit_date($auditStart, $timezone);
    $endDate = audit_date($auditEnd, $timezone);
    if (!$startDate || !$endDate || $startDate > $endDate) {
        throw new RuntimeException('Choose a valid audit date range.');
    }
    $pageInput = filter_var($_GET['audit_page'] ?? 1, FILTER_VALIDATE_INT);
    $auditPage = $pageInput !== false ? max(1, min(100000, $pageInput)) : 1;
    $offset = ($auditPage - 1) * 50;
    // OFFSET is a server-calculated bounded integer, never raw request text.
    $statement = $pdo->prepare(
        'SELECT a.*, u.full_name AS actor_name FROM audit_logs a
         LEFT JOIN users u ON u.id = a.actor_user_id
         WHERE a.created_at >= ? AND a.created_at < ?
         ORDER BY a.created_at DESC, a.id DESC LIMIT 51 OFFSET ' . $offset
    );
    $statement->execute([
        $startDate->format('Y-m-d 00:00:00'),
        $endDate->modify('+1 day')->format('Y-m-d 00:00:00'),
    ]);
    $audit = $statement->fetchAll();
    $auditHasNext = count($audit) > 50;
    if ($auditHasNext) array_pop($audit);
}
```

Keep date-validation errors separate from the existing generic database error catch so a bad filter is reported clearly. Continue rendering all audit values through `e()`.

```php
<form method="get" action="admin.php">
    <input type="hidden" name="tab" value="audit">
    <label>From <input type="date" name="audit_start" value="<?= e($auditStart) ?>" required></label>
    <label>Through <input type="date" name="audit_end" value="<?= e($auditEnd) ?>" required></label>
    <button type="submit">Filter audit records</button>
</form>
<?php if ($auditPage > 1): ?>
    <a href="admin.php?<?= e(http_build_query([
        'tab' => 'audit', 'audit_start' => $auditStart, 'audit_end' => $auditEnd,
        'audit_page' => $auditPage - 1,
    ])) ?>">Previous page</a>
<?php endif; ?>
<?php if ($auditHasNext): ?>
    <a href="admin.php?<?= e(http_build_query([
        'tab' => 'audit', 'audit_start' => $auditStart, 'audit_end' => $auditEnd,
        'audit_page' => $auditPage + 1,
    ])) ?>">Next page</a>
<?php endif; ?>
```

For large audit tables, inspect existing indexes, then add `(created_at, id)` if absent. Date-only searches cannot fully use the existing event-first/actor-first indexes. A future CSV export must enforce `audit.view` on the export endpoint too and escape spreadsheet-formula prefixes in text cells.

### Weekly/monthly report installation

1. Confirm `config.local.php` uses `db_host=127.0.0.1`, `db_port=3307`, and `db_name=wbdv_db`; use your actual database credentials.
2. Copy `snippets/sales-report.php` to the project root as `sales-report.php`. Its `__DIR__` include assumes that destination. The page reads existing data and needs no report-specific table.
3. Add an authorized link in the admin navigation:

   ```php
   <?php if (has_permission('orders.view', $actor)): ?>
       <a href="sales-report.php">Sales reports</a>
   <?php endif; ?>
   ```

4. Sign in with an admin or a staff account explicitly granted `orders.view`, then open `http://localhost/webdevtwo/sales-report.php`.
5. Choose weekly or monthly grouping and a date range. Defaults are the first day of the current month through today in Asia/Manila. Weeks start Monday; partial first/last periods include only the requested dates. The exclusive end includes the final day's records without applying a function to the indexed `created_at` column.
6. Compare counts and values to known approved/COD-collected non-cancelled orders. Pending/rejected payments and cancelled orders must be absent. An approved refund request does not establish a completed transfer, so this report makes no refund deduction. It is gross order-cohort recognized value, not cashflow or net revenue.
7. Confirm the existing DATETIME timezone convention before changing settings. For consistently Manila-local future timestamps, set PHP to `Asia/Manila` and the MySQL session to `+08:00`; do not reinterpret historical UTC values without a planned data migration.

No payment date, settlement event, or actual refund-transfer ledger is currently used by this report. The supplied hosted-card example retains `approved` for compatibility with existing fulfillment and reports, and distinguishes provider-confirmed/live/test payments through saved payment metadata. Consequently this demonstration report includes manual approvals and provider-confirmed test approvals as well as COD collections; it cannot represent cashflow or real net sales. Keep test data separate from a live reporting database, and add an actual settlement/refund-transfer ledger plus explicit provider/live filters before implementing financial reporting.

## 5. Number formatting

### Analysis

Most PHP prices already use `number_format(..., 2)`, which adds thousands separators. `script.js` and `checkout-app.js` use `toFixed(2)`, which does not. Keep database `DECIMAL(10,2)` values and integer-cent calculations unchanged; apply currency symbols/grouping only for display.

### PHP display helper

Add one helper to `includes/bootstrap.php` and use it consistently in shop, account, tracking, receipt, checkout, and admin templates:

```php
function peso(string|int|float $amount): string {
    $formatted = number_format((float)$amount, 2, '.', ',');
    return '₱' . preg_replace('/\.00$/', '', $formatted);
}

// Examples: 1350 -> ₱1,350; 1350.50 -> ₱1,350.50
echo e(peso($order['total']));
```

Replace the entire old currency expression, including its literal `₱`, to avoid duplicate symbols. Count/quantity fields use `number_format($quantity, 0, '.', ',')` without a currency symbol. Store numeric values as `1350.00`, never `₱1,350.00`.

### Frontend replacements

Replace the local `money` functions near the beginning of both `script.js` and `checkout-app.js`:

```js
const pesoFormatter = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
  minimumFractionDigits: 2,
  maximumFractionDigits: 2
});
const money = value => pesoFormatter.format(Number(value ?? 0)).replace(/\.00$/, '');
```

The formatters remove only an exact trailing `.00`, producing `₱1,350` for whole values while retaining `₱1,350.50` for fractional amounts. Keep database DECIMAL amounts and integer-cent calculations unchanged; never round to whole pesos. Continue using raw decimal totals for server requests. Formatting is not validation; the server still recalculates product prices and totals from stored data. For optional fixed-two-decimal accounting displays, omit the `.00` removal in both PHP and JavaScript.
