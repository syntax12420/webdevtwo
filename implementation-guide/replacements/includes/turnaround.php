<?php
declare(strict_types=1);

/**
 * Display an estimated service window; an estimate never changes order status.
 * The policy can be changed here without duplicating messages across pages.
 */
function order_turnaround_text(array $order = []): string
{
    $anchor = ($order['payment_method'] ?? 'cod') === 'cod'
        ? 'order placement'
        : 'payment approval';
    return 'Estimated Turnaround/Delivery Time: 3–5 business days after ' . $anchor
        . '. Weekends are excluded; holidays and courier delays may affect delivery.';
}
