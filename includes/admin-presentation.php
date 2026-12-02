<?php
declare(strict_types=1);

/** Decorative workspace icons. All paths are static presentation assets. */
function admin_presentation_icon(string $key): void
{
    $paths = [
        'dashboard'=>'<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'orders'=>'<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 7h6M9 11h6M9 15h3"/>',
        'products'=>'<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 5v9l9 5 9-5V8M12 13v9M7.5 5.5l9 5"/>',
        'categories'=>'<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><path d="M14 17.5h7M17.5 14v7"/>',
        'staff'=>'<circle cx="9" cy="8" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3M16 5a3 3 0 0 1 0 6M18 15a5 5 0 0 1 3 5"/>',
        'crm'=>'<path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l-2 2v-9.5A8.5 8.5 0 0 1 10.5 4h2a8.5 8.5 0 0 1 8.5 7.5Z"/><path d="M7 10h10M7 14h6"/>',
        'refunds'=>'<path d="M3 10a9 9 0 1 1 2 8M3 4v6h6"/><path d="M14.5 8h-3a2 2 0 0 0 0 4h1a2 2 0 0 1 0 4h-3M12 6v2M12 16v2"/>',
        'logistics'=>'<path d="M3 21V7l9-4 9 4v14M3 9h18M8 21V13h8v8M11 17h2"/>',
        'settings'=>'<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="8" cy="6" r="2" fill="currentColor"/><circle cx="16" cy="12" r="2" fill="currentColor"/><circle cx="10" cy="18" r="2" fill="currentColor"/>',
        'recovery'=>'<circle cx="8" cy="9" r="5"/><path d="m12 13 9 9m-4-4 3-3m-6 0 3-3"/>',
        'audit'=>'<path d="M6 3h9l4 4v14H6zM15 3v5h4M9 12h7M9 16h5"/>',
        'sales'=>'<path d="M4 3v17h17M8 15v-4M13 15V7M18 15V4"/>',
        'audit-report'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 11h18M8 15h2M14 15h2"/>',
    ];
    echo '<span class="admin-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" focusable="false">'
        . ($paths[$key] ?? $paths['dashboard']) . '</svg></span>';
}

/** Report-page navigation mirrors workspace destinations; authorization stays in each controller. */
function admin_presentation_report_sidebar(array $actor, string $active): void
{
    $entries = [
        ['dashboard','Dashboard',[]],
        ['orders','Orders',['orders.view','orders.manage','payments.review']],
        ['products','Products',['products.add','products.edit','products.inventory','products.availability','products.variants']],
        ['categories','Categories',['categories.manage']],
        ['staff','Staff',['admins.accounts','permissions.manage']],
        ['crm','Support',['tickets.view']],
        ['refunds','Refund Requests',['refunds.view','refunds.review']],
        ['logistics','Warehouse / Logistics',['logistics.view','logistics.ship']],
        ['settings','Settings',['settings.tracking']],
        ['recovery','Password Recovery',['customers.recovery']],
        ['audit','Audit Log',['audit.view']],
        ['sales','Sales reports',['orders.view']],
        ['audit-report','Audit date viewer',['audit.view']],
    ];
    echo '<aside class="admin-sidebar" aria-label="Admin workspace"><h2>Workspace</h2>';
    foreach ($entries as [$key,$label,$permissions]) {
        $visible = !$permissions;
        foreach ($permissions as $permission) {
            if (has_permission($permission,$actor)) { $visible = true; break; }
        }
        if (!$visible) continue;
        $href = $key === 'sales' ? 'sales-report.php'
            : ($key === 'audit-report' ? 'audit-report.php' : 'admin.php?tab=' . rawurlencode($key));
        echo '<a href="' . e($href) . '"' . ($key === $active ? ' class="active" aria-current="page"' : '') . '>';
        admin_presentation_icon($key);
        echo '<span class="admin-nav-label">' . e($label) . '</span></a>';
    }
    echo '</aside>';
}

function admin_presentation_report_header(array $actor): void
{
    ?>
<header class="app-header">
  <a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a>
  <nav aria-label="Account navigation">
    <span><?=e($actor['full_name'])?> · <?=e(ucfirst($actor['role']))?></span>
    <a href="index.php">Storefront</a>
    <a href="change-password.php">Change Password</a>
    <a href="logout.php">Sign Out</a>
  </nav>
</header>
    <?php
}
