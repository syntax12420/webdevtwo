<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shipping.php';
require_once __DIR__ . '/includes/barangay.php';
require_once __DIR__ . '/includes/checkout-validation.php';
require_once __DIR__ . '/includes/turnaround.php';
require_once __DIR__ . '/includes/paymongo.php';
require_once __DIR__ . '/includes/paymongo-inline.php';
require_once __DIR__ . '/includes/catalog-categories.php';

$action = (string)($_GET['action'] ?? '');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

function get_or_create_cart_id(PDO $pdo, int $userId): int {
    $pdo->prepare('INSERT INTO carts (user_id) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute([$userId]);
    return (int)$pdo->lastInsertId();
}

function decimal_to_cents(string|int|float $decimal): int {
    $value = trim((string)$decimal);
    if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) throw new RuntimeException('Invalid monetary value in the product catalog.');
    return ((int)$m[1] * 100) + (int)str_pad($m[2] ?? '0', 2, '0');
}

function cart_items_for_user(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("SELECT p.id,p.slug,p.name,p.description,COALESCE(v.price,p.price) AS price,p.image_path,p.available,
        COALESCE(v.stock_qty,p.stock_qty) AS stock_qty,ci.quantity,ci.variant_id,ci.variant_key,v.label AS variant_label
        FROM carts c JOIN cart_items ci ON ci.cart_id=c.id JOIN products p ON p.id=ci.product_id
        LEFT JOIN product_variants v ON v.id=ci.variant_id WHERE c.user_id=? ORDER BY p.id,ci.variant_id");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function validate_order_fields(array $data): array {
    [$fields, $errors] = checkout_customer_fields($data);
    $allowManualBarangay = ($data['barangay_custom'] ?? false) === true;
    global $metroManilaShippingRates;
    if (!array_key_exists($fields['city'], $metroManilaShippingRates)) $errors['city'] = 'Select a supported Metro Manila city.';
    elseif (!is_supported_barangay($fields['city'], $fields['barangay'], $allowManualBarangay)) $errors['barangay'] = 'Select a listed Barangay or enter a valid Barangay name using the manual option.';
    if (!in_array($fields['payment_method'], ['gcash','card','cod'], true)) $errors['payment_method'] = 'Select a supported payment method.';
    elseif ($fields['payment_method'] === 'card' && !inline_card_payments_enabled()) $errors['payment_method'] = 'Card processing needs the matching PayMongo public and secret keys, webhook secret, and public HTTPS URL. Choose GCash or Cash on Delivery while the store completes setup.';
    return [$fields, $errors];
}

try {
    $pdo = db();
    if ($method === 'GET' && $action === 'catalog') {
        require_once __DIR__ . '/includes/catalog.php';
        json_response(['ok'=>true]+catalog_payload($pdo));
    }

    if ($method === 'GET' && $action === 'cart') {
        $user = current_user();
        if (!$user) json_response(['ok'=>true,'mode'=>'guest','items'=>[]]);
        if ($user['role'] !== 'customer') json_response(['ok'=>false,'error'=>'Only customer accounts have a saved account cart.'],403);
        $rows = cart_items_for_user($pdo, (int)$user['id']);
        json_response(['ok'=>true,'mode'=>'account','items'=>$rows]);
    }

    if ($method === 'GET' && $action === 'reviews') {
        $slug = trim((string)($_GET['slug'] ?? ''));
        $stmt = $pdo->prepare('SELECT r.rating,r.review_text,r.created_at,u.full_name FROM product_reviews r JOIN products p ON p.id=r.product_id JOIN users u ON u.id=r.user_id WHERE p.slug=? ORDER BY r.created_at DESC LIMIT 20');
        $stmt->execute([$slug]);
        json_response(['ok'=>true,'reviews'=>$stmt->fetchAll()]);
    }

    if ($method !== 'POST') json_response(['ok'=>false,'error'=>'Unsupported request method.'], 405);
    require_csrf();
    $data = request_json();
    $user = current_user();

    if (in_array($action, ['cart_add','cart_update','cart_remove','cart_clear'], true)) {
        if (!$user || $user['role'] !== 'customer') {
            // Guest carts intentionally remain in the browser and are never merged into an account cart.
            json_response(['ok'=>false,'error'=>'Account-cart changes require a signed-in customer account. Guest cart changes are stored in this browser.'], 401);
        }
        $cartId = get_or_create_cart_id($pdo, (int)$user['id']);
        if ($action === 'cart_clear') {
            $pdo->prepare('DELETE FROM cart_items WHERE cart_id=?')->execute([$cartId]);
            json_response(['ok'=>true,'items'=>cart_items_for_user($pdo,(int)$user['id'])]);
        }
        $slug = trim((string)($data['slug'] ?? ''));
        $qty = filter_var($data['quantity'] ?? 1, FILTER_VALIDATE_INT);
        $variantId = filter_var($data['variant_id'] ?? 0, FILTER_VALIDATE_INT);
        if ($variantId === false || $variantId < 0) $variantId = 0;
        if ($slug === '' || $qty === false || $qty < 1 || $qty > 99) json_response(['ok'=>false,'error'=>'Invalid product or quantity.'], 422);
        $variantKey = $variantId ? (string)$variantId : '';
        if ($action === 'cart_remove') {
            // Removing a saved line must remain possible after its inventory changes.
            $pdo->prepare('DELETE ci FROM cart_items ci JOIN products p ON p.id=ci.product_id WHERE ci.cart_id=? AND p.slug=? AND ci.variant_key=?')->execute([$cartId,$slug,$variantKey]);
            json_response(['ok'=>true,'items'=>cart_items_for_user($pdo,(int)$user['id'])]);
        }
        $find = $pdo->prepare('SELECT id,stock_qty,available FROM products WHERE slug=?');
        $find->execute([$slug]); $product = $find->fetch();
        if (!$product || !(int)$product['available']) json_response(['ok'=>false,'error'=>'This product is not available.'], 404);
        $variant = null;
        if ($variantId > 0) {
            $vs = $pdo->prepare('SELECT id,stock_qty,is_available,label FROM product_variants WHERE id=? AND product_id=?');
            $vs->execute([$variantId,$product['id']]); $variant = $vs->fetch();
            if (!$variant || !(int)$variant['is_available']) json_response(['ok'=>false,'error'=>'That product option is unavailable.'],422);
        } else {
            $vCount = $pdo->prepare('SELECT COUNT(*) FROM product_variants WHERE product_id=?');
            $vCount->execute([$product['id']]);
            if ((int)$vCount->fetchColumn() > 0) json_response(['ok'=>false,'error'=>'Choose an available product option first.'],422);
        }
        $stock = $variant ? (int)$variant['stock_qty'] : (int)$product['stock_qty'];
        if ($qty > $stock) json_response(['ok'=>false,'error'=>'The requested quantity exceeds available inventory.'], 422);
        if ($action === 'cart_add') {
            $existingStmt = $pdo->prepare('SELECT quantity FROM cart_items WHERE cart_id=? AND product_id=? AND variant_key=?');
            $existingStmt->execute([$cartId,$product['id'],$variantKey]); $existingQty = (int)($existingStmt->fetchColumn() ?: 0);
            if ($existingQty + $qty > $stock || $existingQty + $qty > 99) json_response(['ok'=>false,'error'=>'The requested quantity exceeds available inventory.'], 422);
            $upsert = $pdo->prepare('INSERT INTO cart_items (cart_id,product_id,variant_id,variant_key,quantity) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),updated_at=NOW()');
            $upsert->execute([$cartId,$product['id'],$variantId ?: null,$variantKey,$existingQty + $qty]);
        } elseif ($action === 'cart_update') {
            if ($qty > $stock) json_response(['ok'=>false,'error'=>'The requested quantity exceeds available inventory.'], 422);
            $pdo->prepare('INSERT INTO cart_items (cart_id,product_id,variant_id,variant_key,quantity) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity),updated_at=NOW()')->execute([$cartId,$product['id'],$variantId ?: null,$variantKey,$qty]);
        }
        json_response(['ok'=>true,'items'=>cart_items_for_user($pdo,(int)$user['id'])]);
    }

    if ($action === 'checkout_create') {
        if (!rate_limit('checkout-create-ip',(string)($_SERVER['REMOTE_ADDR']??'unknown'),20,3600)) json_response(['ok'=>false,'error'=>'Too many checkout attempts. Please wait and try again.'],429);
        [$fields,$errors] = validate_order_fields($data);
        if ($errors) json_response(['ok'=>false,'error'=>implode(' ',$errors),'field_errors'=>$errors],422);
        $submissionKey = is_string($data['submission_key'] ?? null) ? trim($data['submission_key']) : '';
        if (!preg_match('/^[a-f0-9]{32,64}$/', $submissionKey)) json_response(['ok'=>false,'error'=>'Refresh checkout and try placing the order again.'],422);
        $sessionKey = hash('sha256', session_id() . '|' . $submissionKey);
        $existing = $pdo->prepare('SELECT id,order_ref,payment_method,payment_status,total,fulfillment_status,customer_email AS email,phone,created_at FROM orders WHERE submission_key=?');
        $existing->execute([$sessionKey]);
        if ($already = $existing->fetch()) {
            $already['turnaround_text'] = order_turnaround_text($already);
            $already['receipt_url'] = 'receipt.php?ref=' . rawurlencode((string)$already['order_ref']);
            json_response(['ok'=>true,'order'=>$already,'duplicate'=>true]);
        }

        if ($user && $user['role'] === 'customer') {
            $cartRows = cart_items_for_user($pdo,(int)$user['id']);
        } else {
            $rawItems = $data['items'] ?? [];
            if (!is_array($rawItems) || count($rawItems) < 1 || count($rawItems) > 50) json_response(['ok'=>false,'error'=>'Your cart is empty or invalid.'],422);
            $cartRows = [];
            $find = $pdo->prepare("SELECT p.id,p.slug,p.name,p.description,CAST(p.price AS CHAR) AS price,p.image_path,p.available,p.stock_qty,
                    v.id AS variant_id,v.label AS variant_label,CAST(v.price AS CHAR) AS variant_price,v.stock_qty AS variant_stock,v.is_available AS variant_available
                FROM products p LEFT JOIN product_variants v ON v.product_id=p.id AND v.id=? WHERE p.slug=? AND p.available=1");
            foreach ($rawItems as $rawItem) {
                if (!is_array($rawItem)) continue;
                $slug = trim((string)($rawItem['slug'] ?? ''));
                $quantity = filter_var($rawItem['quantity'] ?? 0, FILTER_VALIDATE_INT);
                $variantId = filter_var($rawItem['variant_id'] ?? 0, FILTER_VALIDATE_INT);
                if ($variantId === false || $variantId < 0) $variantId = 0;
                if ($slug === '' || $quantity === false || $quantity < 1 || $quantity > 99) json_response(['ok'=>false,'error'=>'Your cart contains an invalid item quantity.'],422);
                $find->execute([$variantId ?: null,$slug]); $product = $find->fetch();
                if (!$product) json_response(['ok'=>false,'error'=>'A product in your cart is no longer available.'],422);
                $count = $pdo->prepare('SELECT COUNT(*) FROM product_variants WHERE product_id=?');
                $count->execute([$product['id']]);
                $variantCount = (int)$count->fetchColumn();
                if ($variantCount > 0 && !$variantId) json_response(['ok'=>false,'error'=>'Choose a product option for each item before checkout.'],422);
                if ($variantId && (int)($product['variant_id'] ?? 0) !== $variantId) json_response(['ok'=>false,'error'=>'A selected product option is not valid for this product.'],422);
                $product['quantity'] = $quantity;
                $product['variant_id'] = $variantId ?: null;
                $product['variant_key'] = $variantId ? (string)$variantId : '';
                $product['price'] = $variantId ? (string)$product['variant_price'] : (string)$product['price'];
                $product['stock_qty'] = $variantId ? (int)$product['variant_stock'] : (int)$product['stock_qty'];
                $product['variant_label'] = $variantId ? (string)$product['variant_label'] : '';
                $cartRows[] = $product;
            }
        }
        if (!$cartRows) json_response(['ok'=>false,'error'=>'Your cart is empty. Add an item before checkout.'],422);
        $unique = [];
        foreach ($cartRows as $item) {
            $variantId = (int)($item['variant_id'] ?? 0);
            $key = (int)$item['id'] . ':' . $variantId;
            if (isset($unique[$key])) $unique[$key]['quantity'] += (int)$item['quantity'];
            else $unique[$key] = [
                'id'=>(int)$item['id'],'slug'=>(string)$item['slug'],'name'=>(string)$item['name'],
                'image_path'=>(string)$item['image_path'],'price'=>(string)$item['price'],
                'quantity'=>(int)$item['quantity'],'variant_id'=>$variantId ?: null,
                'variant_key'=>$variantId ? (string)$variantId : '',
                'variant_label'=>(string)($item['variant_label'] ?? '')
            ];
        }
        $cartRows = array_values($unique);
        $pdo->beginTransaction();
        try {
            $subtotalCents = 0;
            foreach ($cartRows as &$item) {
                $lock = $pdo->prepare('SELECT id,slug,name,price,image_path,available,stock_qty FROM products WHERE id=? FOR UPDATE');
                $lock->execute([$item['id']]); $current = $lock->fetch();
                if (!$current || !(int)$current['available']) throw new RuntimeException('A product became unavailable before checkout.');
                if (!empty($item['variant_id'])) {
                    $variantLock = $pdo->prepare('SELECT id,label,price,stock_qty,is_available FROM product_variants WHERE id=? AND product_id=? FOR UPDATE');
                    $variantLock->execute([$item['variant_id'],$current['id']]); $variant = $variantLock->fetch();
                    if (!$variant || !(int)$variant['is_available']) throw new RuntimeException('A selected product option is no longer available.');
                    if ((int)$item['quantity'] > (int)$variant['stock_qty']) throw new RuntimeException('The quantity requested for ' . $current['name'] . ' exceeds option inventory.');
                    $item['price'] = (string)$variant['price'];
                    $item['variant_label'] = (string)$variant['label'];
                } else {
                    $hasVariants = $pdo->prepare('SELECT COUNT(*) FROM product_variants WHERE product_id=?');
                    $hasVariants->execute([$current['id']]);
                    if ((int)$hasVariants->fetchColumn() > 0) throw new RuntimeException('Choose a valid product option before checking out.');
                    if ((int)$item['quantity'] > (int)$current['stock_qty']) throw new RuntimeException('The quantity requested for ' . $current['name'] . ' exceeds current stock.');
                    $item['price'] = (string)$current['price'];
                }
                $item['name'] = (string)$current['name']; $item['slug'] = (string)$current['slug']; $item['image_path'] = (string)$current['image_path'];
                $unitCents = decimal_to_cents((string)$item['price']);
                $subtotalCents += $unitCents * (int)$item['quantity'];
            }
            unset($item);
            $shipping = decimal_to_cents(number_format(getShippingRate($fields['city']), 2, '.', ''));
            $totalCents = $subtotalCents + $shipping;
            $orderRef = make_reference('BBPT', 9);
            $fulfillment = 'Order Received';
            $payStatus = $fields['payment_method'] === 'cod' ? 'cod_pending' : 'pending';
            $insert = $pdo->prepare('INSERT INTO orders (order_ref,submission_key,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status,status_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())');
            $customerUserId = ($user && $user['role']==='customer') ? (int)$user['id'] : null;
            $insert->execute([$orderRef,$sessionKey,$customerUserId,$fields['first_name'].' '.$fields['last_name'],$fields['email'],$fields['phone'],$fields['address'],$fields['barangay'],$fields['city'],$fields['zip'],number_format($subtotalCents/100,2,'.',''),number_format($shipping/100,2,'.',''),number_format($totalCents/100,2,'.',''),$fields['payment_method'],$payStatus,$fulfillment]);
            $orderId = (int)$pdo->lastInsertId();
            foreach ($cartRows as $item) {
                $unitCents = decimal_to_cents((string)$item['price']);
                $attributes = null;
                if (!empty($item['variant_id'])) {
                    $attributeStmt = $pdo->prepare('SELECT a.name,av.value FROM product_variant_attribute_values m JOIN product_attributes a ON a.id=m.attribute_id JOIN product_attribute_values av ON av.id=m.attribute_value_id WHERE m.variant_id=? ORDER BY a.sort_order,a.name');
                    $attributeStmt->execute([$item['variant_id']]); $pairs=[];
                    foreach ($attributeStmt->fetchAll() as $pair) $pairs[$pair['name']]=$pair['value'];
                    $attributes = $pairs ? json_encode($pairs,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) : null;
                }
                $pdo->prepare('INSERT INTO order_items (order_id,product_id,product_slug,product_name,variant_id,variant_attributes_json,variant_label,image_path,unit_price,quantity,line_total) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$orderId,$item['id'],$item['slug'],$item['name'],$item['variant_id'],$attributes,$item['variant_label'] ?: null,$item['image_path'],number_format($unitCents/100,2,'.',''),$item['quantity'],number_format(($unitCents*(int)$item['quantity'])/100,2,'.','')]);
                // Reserve stock transactionally at order placement for all payment methods.
                if (!empty($item['variant_id'])) {
                    $dec = $pdo->prepare('UPDATE product_variants SET stock_qty=stock_qty-? WHERE id=? AND stock_qty>=?');
                    $dec->execute([$item['quantity'],$item['variant_id'],$item['quantity']]);
                    if ($dec->rowCount() !== 1) throw new RuntimeException('Stock changed during checkout. Please review your cart and try again.');
                    $pdo->prepare('UPDATE products SET stock_qty=(SELECT COALESCE(SUM(stock_qty),0) FROM product_variants WHERE product_id=?) WHERE id=?')->execute([$item['id'],$item['id']]);
                } else {
                    $dec = $pdo->prepare('UPDATE products SET stock_qty=stock_qty-? WHERE id=? AND stock_qty>=?');
                    $dec->execute([$item['quantity'],$item['id'],$item['quantity']]);
                    if ($dec->rowCount() !== 1) throw new RuntimeException('Stock changed during checkout. Please review your cart and try again.');
                }
            }
            $turnaroundText = order_turnaround_text(['id'=>$orderId,'payment_method'=>$fields['payment_method'],'payment_status'=>$payStatus,'fulfillment_status'=>$fulfillment]);
            $pdo->prepare('INSERT INTO order_status_history (order_id,status,note,occurred_at) VALUES (?,?,?,NOW())')->execute([$orderId,$fulfillment,'Order created and inventory reserved. ' . $turnaroundText]);
            $paymentRef = make_reference('PAY',8);
            $safeDetails = json_encode([
                'requires_staff_review'=>$fields['payment_method']==='gcash',
                'provider_confirmation'=>false,
                'payment_method'=>$fields['payment_method'],
                'provider'=>$fields['payment_method']==='card' ? 'paymongo' : null,
            ],JSON_UNESCAPED_SLASHES);
            $pdo->prepare('INSERT INTO payment_records (order_id,transaction_ref,payment_method,status,amount,safe_details_json,created_at,updated_at) VALUES (?,?,?,?,?,?,NOW(),NOW())')->execute([$orderId,$paymentRef,$fields['payment_method'],$payStatus,number_format($totalCents/100,2,'.',''),$safeDetails]);
            if ($customerUserId !== null) {
                $pdo->prepare('DELETE ci FROM cart_items ci JOIN carts c ON c.id=ci.cart_id WHERE c.user_id=?')->execute([$customerUserId]);
                notify_order_status($pdo, ['user_id'=>$customerUserId,'id'=>$orderId,'order_ref'=>$orderRef], $fulfillment);
                if ($fields['payment_method'] !== 'cod') {
                    $card = $fields['payment_method'] === 'card';
                    create_customer_notification($pdo,$customerUserId,'payment_review',
                        $card ? 'Card payment pending' : 'Payment review pending',
                        $card ? 'Complete secure card checkout for order ' . $orderRef . '. Payment is recorded after processor confirmation.'
                            : 'Your GCash payment evidence is awaiting staff review.',
                        'order',$orderId,$orderRef,'payment-review:'.$orderId.':pending');
                }
            }
            insert_audit_in_transaction($pdo, $user['id'] ?? null, 'order.created', $customerUserId, [
                'order_ref'=>$orderRef,'payment_method'=>$fields['payment_method'],
            ]);
            $pdo->commit();
            if ($customerUserId === null) {
                $_SESSION['receipt_order_grants'][$orderId] = time() + 1800;
            }
            json_response(['ok'=>true,'order'=>['id'=>$orderId,'order_ref'=>$orderRef,'payment_method'=>$fields['payment_method'],'payment_status'=>$payStatus,'fulfillment_status'=>$fulfillment,'total'=>number_format($totalCents/100,2,'.',''),'email'=>$fields['email'],'phone'=>$fields['phone'],'turnaround_text'=>$turnaroundText,'receipt_url'=>'receipt.php?ref=' . rawurlencode($orderRef)] ]);
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($ex instanceof PDOException && (string)$ex->getCode() === '42S22') {
                error_log('WBDV checkout schema failure [SQLSTATE ' . $ex->getCode() . ']: ' . $ex->getMessage());
                json_response(['ok'=>false,'error'=>'The database schema is missing a column required by this version. Back up wbdv_db and follow the database upgrade/repair steps in README-XAMPP.md. Re-importing schema.sql or seed.sql does not add columns to existing tables.'],500);
            }
            if ($ex instanceof PDOException) error_log('WBDV checkout database failure [SQLSTATE ' . $ex->getCode() . ']: ' . $ex->getMessage());
            $message = $ex instanceof RuntimeException ? $ex->getMessage() : 'The order could not be saved. Please try again.';
            json_response(['ok'=>false,'error'=>$message],422);
        }
    }

    if ($action === 'payment_complete') {
        // A customer cannot self-assert that an external payment provider approved a payment.
        json_response(['ok'=>false,'error'=>'Payment confirmation comes from the payment processor or an authorized payment review. This endpoint cannot confirm payment.'],410);
    }

    if ($action === 'review_create') {
        if (!$user || $user['role'] !== 'customer') json_response(['ok'=>false,'error'=>'Sign in with a customer account to submit a review.'],401);
        $orderRef = trim((string)($data['order_ref'] ?? '')); $slug = trim((string)($data['slug'] ?? ''));
        $rating = filter_var($data['rating'] ?? 0,FILTER_VALIDATE_INT); $body = trim((string)($data['review_text'] ?? ''));
        if (!$rating || $rating < 1 || $rating > 5 || $body === '' || strlen($body)>2000) json_response(['ok'=>false,'error'=>'Enter a rating from 1 to 5 and a review up to 2,000 characters.'],422);
        $stmt=$pdo->prepare("SELECT o.id,oi.product_id FROM orders o JOIN order_items oi ON oi.order_id=o.id JOIN products p ON p.id=oi.product_id WHERE o.order_ref=? AND o.user_id=? AND o.fulfillment_status='Delivered' AND p.slug=?");
        $stmt->execute([$orderRef,$user['id'],$slug]); $eligible=$stmt->fetch();
        if (!$eligible) json_response(['ok'=>false,'error'=>'Reviews are available only for products in your delivered orders.'],422);
        try {
            $pdo->prepare('INSERT INTO product_reviews (product_id,user_id,order_id,rating,review_text) VALUES (?,?,?,?,?)')->execute([$eligible['product_id'],$user['id'],$eligible['id'],$rating,$body]);
        } catch (PDOException $ex) {
            if ((string)$ex->getCode()==='23000') json_response(['ok'=>false,'error'=>'You already reviewed this product for that order.'],409);
            throw $ex;
        }
        json_response(['ok'=>true,'message'=>'Review saved. Thank you for your feedback.']);
    }

    json_response(['ok'=>false,'error'=>'Unknown API action.'],404);
} catch (PDOException $ex) {
    error_log('WBDV API database failure [SQLSTATE ' . $ex->getCode() . ']: ' . $ex->getMessage());
    if ((string)$ex->getCode() === '42S22') {
        json_response(['ok'=>false,'error'=>'The database schema is missing a column required by this version. Back up wbdv_db and follow the database upgrade/repair steps in README-XAMPP.md. Re-importing schema.sql or seed.sql does not add columns to existing tables.'],500);
    }
    json_response(['ok'=>false,'error'=>'The database could not complete this request. Check the local XAMPP configuration and database setup.'],500);
} catch (Throwable $ex) {
    error_log('WBDV API request failed [' . get_class($ex) . ']: ' . $ex->getMessage());
    json_response(['ok'=>false,'error'=>'The database could not complete this request. Check the local XAMPP configuration and database setup.'],500);
}
