<?php
declare(strict_types=1);

/** Shared presentation only; account/session behavior stays with each controller. */
function render_customer_assets(): void
{
    $file = dirname(__DIR__) . '/customer-experience.css';
    echo '<link rel="stylesheet" href="customer-experience.css?v=' . (int)filemtime($file) . '">';
}
