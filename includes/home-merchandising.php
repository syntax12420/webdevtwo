<?php
declare(strict_types=1);
require_once __DIR__ . '/sales.php';

/** Available products ranked by recorded sales, then by newest catalog entry. */
function home_recommendations(PDO $pdo, int $limit = 4): array
{
    $limit = max(1, min(8, $limit));
    $paid = recognized_payment_sql('o');
    $query = $pdo->prepare("SELECT p.id,p.slug,p.name,p.image_path,
        COALESCE(c.name,p.category,'Baby essentials') AS category,
        CASE WHEN COALESCE(v.variant_count,0)>0 THEN v.lowest_price ELSE p.price END AS display_price,
        CASE WHEN COALESCE(v.variant_count,0)>0 THEN v.sellable_stock ELSE p.stock_qty END AS sellable_stock,
        CASE WHEN COALESCE(v.variant_count,0)>0 THEN 1 ELSE 0 END AS has_variants,
        COALESCE(sold.units_30d,0) AS units_30d
        FROM products p
        LEFT JOIN categories c ON c.id=p.category_id
        LEFT JOIN (
            SELECT product_id,COUNT(*) AS variant_count,
                SUM(CASE WHEN is_available=1 THEN stock_qty ELSE 0 END) AS sellable_stock,
                MIN(CASE WHEN is_available=1 AND stock_qty>0 THEN price ELSE NULL END) AS lowest_price
            FROM product_variants GROUP BY product_id
        ) v ON v.product_id=p.id
        LEFT JOIN (
            SELECT oi.product_id,SUM(oi.quantity) AS units_30d
            FROM order_items oi JOIN orders o ON o.id=oi.order_id
            WHERE $paid AND o.created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) AND o.created_at<=NOW()
            GROUP BY oi.product_id
        ) sold ON sold.product_id=p.id
        WHERE p.available=1
          AND CASE WHEN COALESCE(v.variant_count,0)>0 THEN v.sellable_stock ELSE p.stock_qty END > 0
        ORDER BY COALESCE(sold.units_30d,0) DESC,p.created_at DESC,p.id DESC
        LIMIT ?");
    $query->bindValue(1, $limit, PDO::PARAM_INT);
    $query->execute();
    return $query->fetchAll();
}

/** Parse explicit campaign timestamps without accepting relative or invalid dates. */
function home_sale_timestamp(mixed $raw): ?DateTimeImmutable
{
    if (!is_string($raw) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\z/', $raw)) return null;
    try {
        $value = new DateTimeImmutable($raw);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) return null;
        $normalized = str_ends_with($raw, 'Z') ? substr($raw, 0, -1) . '+00:00' : $raw;
        return $value->format(DateTimeInterface::ATOM) === $normalized ? $value : null;
    } catch (Throwable $error) { return null; }
}

/** Fixed campaign schedule; page visits never move its start or end. */
function home_flash_sale(array $config, ?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $label = $config['flash_sale_label'] ?? '';
    $label = is_string($label) ? trim($label) : '';
    $result = [
        'status' => 'coming-soon', 'starts_at' => '', 'start_label' => '',
        'deadline' => '', 'end_label' => '',
        'label' => $label !== '' ? $label : 'Watch this space for our next flash sale.',
        'server_now' => $now->format(DateTimeInterface::ATOM),
    ];
    $deadline = home_sale_timestamp($config['flash_sale_ends_at'] ?? '');
    if (!$deadline) return $result;
    $startRaw = $config['flash_sale_starts_at'] ?? '';
    $start = $startRaw === '' ? null : home_sale_timestamp($startRaw);
    if ($startRaw !== '' && (!$start || $start >= $deadline)) return $result;
    $result['status'] = $deadline <= $now ? 'ended' : ($start && $now < $start ? 'scheduled' : 'active');
    if ($start) {
        $result['starts_at'] = $start->format(DateTimeInterface::ATOM);
        $result['start_label'] = $start->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y · g:i A') . ' PHT';
    }
    $result['deadline'] = $deadline->format(DateTimeInterface::ATOM);
    $result['end_label'] = $deadline->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y · g:i A') . ' PHT';
    return $result;
}
