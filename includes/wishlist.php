<?php
declare(strict_types=1);

/** Saved products are private to the current account; no guest-to-account merge. */
function customer_wishlist_slugs(PDO $pdo, int $userId): array
{
    $query = $pdo->prepare('SELECT p.slug FROM customer_wishlist w JOIN products p ON p.id=w.product_id WHERE w.user_id=? ORDER BY w.created_at DESC,p.id DESC');
    $query->execute([$userId]);
    return $query->fetchAll(PDO::FETCH_COLUMN);
}

function customer_wishlist_save(PDO $pdo, int $userId, string $slug, bool $saved): void
{
    $query = $pdo->prepare('SELECT id,available FROM products WHERE slug=? LIMIT 1');
    $query->execute([$slug]);
    $product = $query->fetch();
    if (!$product || ($saved && !(int)$product['available'])) {
        throw new RuntimeException('This product is no longer available.');
    }
    if ($saved) {
        // A fixed desired state makes repeated clicks/retries idempotent.
        $pdo->prepare('INSERT IGNORE INTO customer_wishlist(user_id,product_id) VALUES (?,?)')
            ->execute([$userId,(int)$product['id']]);
    } else {
        $pdo->prepare('DELETE FROM customer_wishlist WHERE user_id=? AND product_id=?')
            ->execute([$userId,(int)$product['id']]);
    }
}
