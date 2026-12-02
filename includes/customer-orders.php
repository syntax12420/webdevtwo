<?php
declare(strict_types=1);

/** Four summary milestones; the detailed history remains authoritative. */
function render_customer_order_progress(array $order): void
{
    $status = (string)($order['fulfillment_status'] ?? 'Order Received');
    $stages = ['Order Received'=>0, 'Processing'=>1, 'Preparing for Shipment'=>1,
        'Waiting for Courier Pickup'=>1, 'Shipped'=>2, 'In Transit'=>2, 'Delivered'=>3];
    $cancelled = $status === 'Cancelled';
    $current = $cancelled ? -1 : ($stages[$status] ?? 0);
    $labels = ['Order Placed', 'Processing', 'Shipped', 'Delivered'];
    ?>
<section class="order-progress-section" aria-label="Delivery progress">
  <ol class="order-progress<?=$cancelled?' is-cancelled':''?>" data-current-step="<?=$current?>">
    <?php foreach ($labels as $index=>$label):
        $state = $index < $current ? 'is-complete' : ($index === $current ? 'is-current' : 'is-pending');
        if ($cancelled) $state = $index === 0 ? 'is-complete' : 'is-pending';
    ?>
    <li class="order-progress-step <?=$state?>"<?=$index===$current?' aria-current="step"':''?>>
      <span class="order-progress-marker" aria-hidden="true"><?=$index<$current||($cancelled&&$index===0)?'&#10003;':($index+1)?></span>
      <span class="order-progress-label"><?=e($label)?></span>
      <span class="visually-hidden"><?=$state==='is-complete'?'Completed':($state==='is-current'?'Current milestone':'Not yet reached')?></span>
    </li>
    <?php endforeach; ?>
  </ol>
  <p class="order-progress-status<?=$cancelled?' order-progress-cancelled':''?>" role="status"><?=$cancelled?'This order was cancelled. Delivery will not continue.':'Current status: '.e($status)?></p>
</section>
    <?php
}

/** Session tokens make a repeated POST/reload reuse its result rather than add twice. */
function customer_reorder_token(int $orderId): string
{
    $now = time();
    if (!is_array($_SESSION['quick_reorder_tokens'] ?? null)) $_SESSION['quick_reorder_tokens'] = [];
    foreach ($_SESSION['quick_reorder_tokens'] as $id=>$entry) {
        if (!is_array($entry) || (int)($entry['expires'] ?? 0) <= $now) unset($_SESSION['quick_reorder_tokens'][$id]);
    }
    $userId=(int)($_SESSION['user_id']??0);
    if (!isset($_SESSION['quick_reorder_tokens'][$orderId])
        || (int)($_SESSION['quick_reorder_tokens'][$orderId]['user_id']??0)!==$userId) {
        $_SESSION['quick_reorder_tokens'][$orderId] = ['token'=>bin2hex(random_bytes(24)), 'expires'=>$now+1800,'user_id'=>$userId];
    }
    return (string)$_SESSION['quick_reorder_tokens'][$orderId]['token'];
}

/**
 * Copy historical quantities into the current account cart, never old prices.
 * Caller owns a transaction. Stock/visibility is checked under row locks, and
 * a deleted/hidden variant is never silently replaced with a different option.
 */
function customer_reorder_in_transaction(PDO $pdo, int $userId, int $orderId): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Reorder needs a transaction.');
    $find = $pdo->prepare('SELECT id,order_ref,fulfillment_status FROM orders WHERE id=? AND user_id=? FOR UPDATE');
    $find->execute([$orderId,$userId]);
    $order = $find->fetch();
    if (!$order || !in_array($order['fulfillment_status'], ['Delivered','Cancelled'], true)) {
        throw new RuntimeException('Quick Reorder is available for your delivered or cancelled orders only.');
    }
    $items = $pdo->prepare('SELECT product_id,product_name,variant_id,variant_label,variant_attributes_json,quantity FROM order_items WHERE order_id=? ORDER BY product_id,variant_id,id');
    $items->execute([$orderId]);
    $savedItems = $items->fetchAll();
    if (!$savedItems) throw new RuntimeException('This order has no saved items to reorder.');
    $productIds = array_values(array_unique(array_filter(array_map(fn($item)=>(int)($item['product_id']??0),$savedItems))));
    sort($productIds,SORT_NUMERIC);
    $products = []; $variants = []; $hasVariants = [];
    if ($productIds) {
        $marks = implode(',',array_fill(0,count($productIds),'?'));
        $p = $pdo->prepare("SELECT id,name,available,stock_qty FROM products WHERE id IN ($marks) ORDER BY id FOR UPDATE");
        $p->execute($productIds);
        foreach ($p->fetchAll() as $row) $products[(int)$row['id']] = $row;
        $v = $pdo->prepare("SELECT id,product_id,label,stock_qty,is_available FROM product_variants WHERE product_id IN ($marks) ORDER BY product_id,id FOR UPDATE");
        $v->execute($productIds);
        foreach ($v->fetchAll() as $row) {
            $variants[(int)$row['id']] = $row;
            $hasVariants[(int)$row['product_id']] = true;
        }
    }
    $pdo->prepare('INSERT INTO carts(user_id) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute([$userId]);
    $cartId = (int)$pdo->lastInsertId();
    $cart = $pdo->prepare('SELECT product_id,variant_key,quantity FROM cart_items WHERE cart_id=? ORDER BY product_id,variant_key FOR UPDATE');
    $cart->execute([$cartId]);
    $quantities = [];
    foreach ($cart->fetchAll() as $line) $quantities[(int)$line['product_id'].'|'.$line['variant_key']] = (int)$line['quantity'];
    $upsert = $pdo->prepare('INSERT INTO cart_items(cart_id,product_id,variant_id,variant_key,quantity) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),updated_at=NOW()');
    $added = 0; $addedLines = 0; $notes = []; $changed = [];
    foreach ($savedItems as $item) {
        $productId = (int)($item['product_id'] ?? 0);
        $variantId = (int)($item['variant_id'] ?? 0);
        $name = (string)$item['product_name'];
        $product = $products[$productId] ?? null;
        $variant = $variantId ? ($variants[$variantId] ?? null) : null;
        $oldOption = trim((string)($item['variant_label']??'')) !== ''
            || !in_array(trim((string)($item['variant_attributes_json']??'')),['','null','{}','[]'],true);
        if (!$product || !(int)$product['available']) {
            $notes[] = $name.': no longer available.'; continue;
        }
        if (($variantId && (!$variant || (int)$variant['product_id'] !== $productId || !(int)$variant['is_available']))
            || (!$variantId && ($oldOption || isset($hasVariants[$productId])))) {
            $notes[] = $name.': the original option is unavailable; choose a current option in the shop.'; continue;
        }
        $stock = $variant ? (int)$variant['stock_qty'] : (int)$product['stock_qty'];
        $key = $productId.'|'.($variantId?(string)$variantId:'');
        $existing = $quantities[$key] ?? 0;
        $requested = max(0,(int)$item['quantity']);
        $quantity = min($requested,max(0,min(99,$stock)-$existing));
        if ($quantity < 1) {
            $notes[] = $name.': no additional units can be added with the current stock/cart quantity.'; continue;
        }
        $quantities[$key] = $existing+$quantity;
        $upsert->execute([$cartId,$productId,$variantId?:null,$variantId?(string)$variantId:'',$quantities[$key]]);
        $added += $quantity;
        if (!isset($changed[$key])) { $changed[$key]=true; ++$addedLines; }
        if ($quantity < $requested) $notes[] = $name.': added '.$quantity.' of '.$requested.' requested units because of current stock/cart limits.';
    }
    if ($added) insert_audit_in_transaction($pdo,$userId,'cart.reordered',$userId,
        ['order_id'=>$orderId,'added_units'=>$added,'added_lines'=>$addedLines,'adjustment_count'=>count($notes)]);
    return ['order_id'=>$orderId,'order_ref'=>(string)$order['order_ref'],'added_units'=>$added,
        'added_lines'=>$addedLines,'notes'=>$notes];
}
