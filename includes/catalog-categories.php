<?php
declare(strict_types=1);

/** Categories of visible catalog products, not empty category-management records. */
function catalog_categories(PDO $pdo): array
{
    $rows = $pdo->query("SELECT DISTINCT COALESCE(NULLIF(TRIM(category),''),'Uncategorized') AS category
        FROM products WHERE available=1 ORDER BY category")->fetchAll();
    return array_column($rows, 'category');
}
