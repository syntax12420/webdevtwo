<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
require_once __DIR__ . '/includes/catalog-categories.php';
$currentUser = current_user();
$products = []; $categories = []; $dbError = '';
$productSizes = [
 'baby-pillow-blue'=>'9 x 13 inches','baby-pillow-pink'=>'9 x 13 inches',
 'printed-mattress-blue'=>'24 x 36 inches','printed-mattress-pink'=>'24 x 36 inches',
 'blue-baby-mattress'=>'28 x 52 inches (Crib Size)','pink-baby-mattress'=>'22 x 34 inches'
];
try {
    $pdo = db();
    $products = $pdo->query('SELECT id,slug,name,description,CAST(price AS CHAR) price,category,image_path,available,stock_qty,created_at FROM products WHERE available=1 ORDER BY id')->fetchAll();
    $categories = catalog_categories($pdo);
}
catch (Throwable $ex) { $dbError = 'The product catalog could not be loaded. Please check that MySQL is running and database/seed.sql has been imported.'; }
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Shop - Babies Baby Products Trading</title><link rel="stylesheet" href="shopstyle.css?v=<?= (int)filemtime(__DIR__ . '/shopstyle.css') ?>"><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><link href="https://fonts.googleapis.com/css2?family=Bubblegum+Sans&display=swap" rel="stylesheet"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head>
<body class="customer-experience" data-authenticated="<?= $currentUser && $currentUser['role']==='customer' ? '1':'0' ?>" data-user-role="<?=e($currentUser['role'] ?? 'guest')?>">
<header><div class="top-bar"></div><nav class="navbar"><div class="logo-container"><div class="logo"><a href="index.php">Babies <span>Baby Products Trading</span></a></div></div><div class="nav-links-container"><ul class="nav-links"><li><a href="index.php">Home</a></li><li><a href="pages.php">About</a></li><li><a href="shop.php" class="active">Shop</a></li></ul></div><div class="nav-buttons-container"><div class="nav-buttons">
<?php if($currentUser && ($currentUser['role']??'')==='customer') { render_customer_notifications($currentUser); } ?><?php if (!$currentUser): ?><a id="login-btn-nav" class="nav-auth-btn" href="login.php"><span>🔑</span> Login / Sign Up</a><?php else: ?><div id="account-dropdown" class="account-dropdown"><button class="account-btn" type="button" onclick="toggleAccountMenu()"><span>👤</span> My Account</button><div class="account-menu" id="account-menu"><a class="account-menu-item" href="account.php">My Orders</a><a class="account-menu-item" href="change-password.php">Change Password</a><?php if (($currentUser['role']??'')!=='customer'): ?><a class="account-menu-item" href="admin.php">Admin Workspace</a><?php endif; ?><a class="account-menu-item" href="logout.php">Sign Out</a></div></div><?php endif; ?>
<button class="my-bag" type="button" onclick="openBag()"><span>🛒</span> Cart <span id="cart-count" class="cart-count">0</span></button></div></div></nav></header>
<main class="shop-catalog" aria-labelledby="shop-title">
<div class="shop-banner"><h1 id="shop-title">Our Collection</h1></div>
<?php if($dbError): ?><div class="shop-error" role="alert"><?=e($dbError)?></div><?php endif; ?>
<section class="shop-filters" id="shop-filters" aria-label="Find products" data-catalog-state="<?= $dbError ? 'error' : 'loading' ?>">
  <div class="shop-search-row" role="search" aria-label="Search the collection">
    <label for="shop-search">Search products</label>
    <input id="shop-search" type="search" placeholder="Search by name, description, or category" autocomplete="off" aria-controls="product-grid">
  </div>
  <div class="shop-filter-row">
    <div class="shop-category-filters" id="shop-category-filters" role="group" aria-label="Product category">
      <button type="button" class="shop-category-filter" data-shop-category="all" aria-controls="product-grid" aria-pressed="true">All</button>
      <?php foreach ($categories as $category): ?>
      <button type="button" class="shop-category-filter" data-shop-category="category:<?=e($category)?>" aria-controls="product-grid" aria-pressed="false"><?=e($category)?></button>
      <?php endforeach; ?>
    </div>
    <label class="shop-sort-control" for="shop-sort">Sort by<select id="shop-sort" aria-controls="product-grid"><option value="newest">Newest</option><option value="price-asc">Price: Low to High</option><option value="price-desc">Price: High to Low</option></select></label>
    <button id="shop-wishlist-only" class="shop-wishlist-filter" type="button" aria-pressed="false" aria-controls="product-grid">Wishlist <span data-wishlist-count>0</span></button>
    <button id="shop-reset-filters" class="shop-reset-filters" type="button" hidden>Reset filters</button>
  </div>
  <p id="wishlist-status" class="wishlist-status" role="status" aria-live="polite"></p>
  <p id="shop-result-count" class="shop-result-count" role="status" aria-live="polite" aria-atomic="true"><?=number_format(count($products))?> <?=count($products)===1?'product':'products'?></p>
  <p id="shop-catalog-status" class="shop-catalog-status" role="status"><?= $dbError ? 'The catalog is unavailable. Please reload to try again.' : 'Checking the latest prices and availability…' ?></p>
  <p id="shop-no-results" class="shop-no-results" hidden>No products match these filters. Try another search or category.</p>
</section>
<div class="product-grid" id="product-grid">
<?php foreach ($products as $product): ?><div class="product" id="product-<?=e($product['slug'])?>" data-catalog-id="<?=(int)$product['id']?>" data-created-at="<?=e($product['created_at'])?>" data-product-id="<?=e($product['slug'])?>" data-name="<?=e($product['name'])?>" data-description="<?=e($product['description'])?>" data-category="<?=e($product['category'])?>" data-search="<?=e($product['name'].' '.$product['description'].' '.$product['category'].' '.$product['slug'])?>" data-catalog-available="1" data-price="<?=e($product['price'])?>" data-image="<?=e($product['image_path'])?>" data-sizes="<?=e($productSizes[$product['slug']] ?? 'Standard size')?>" data-stock="<?=e($product['stock_qty'])?>"><button class="wishlist-toggle" type="button" data-wishlist-slug="<?=e($product['slug'])?>" data-wishlist-name="<?=e($product['name'])?>" aria-label="Save <?=e($product['name'])?> to wishlist" aria-pressed="false" title="Save to wishlist"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z"/></svg></button><button class="product-open" type="button" aria-label="View <?=e($product['name'])?>"><img src="<?=e($product['image_path'])?>" alt="<?=e($product['name'])?>"><p><?=e($product['name'])?></p><p class="product-price">₱<?=number_format((float)$product['price'],2)?></p><small class="stock-label"><?= (int)$product['stock_qty'] > 0 ? 'Available':'Currently out of stock' ?></small></button></div><?php endforeach; ?>
</div>
</main>
<div id="bagSidebar" class="sidebar"><div class="sidebar-header"><h2>My Cart</h2><button class="close-btn" type="button" onclick="closeBag()" aria-label="Close cart">✖</button></div><div class="sidebar-content"><ul id="cart-items"></ul><p id="empty-cart">Your cart is empty.</p><p id="cart-error" class="form-alert" style="display:none"></p><p class="cart-subtotal">Subtotal: <strong id="cart-subtotal">₱0.00</strong></p></div><button id="empty-cart-btn" class="empty-cart-btn" type="button">Empty Cart</button><button id="checkout-button" class="checkout-btn" type="button">Checkout</button></div>
<div id="productModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="modal-product-title">
  <div class="modal-content product-modal-content">
    <button class="close-modal close-product-modal" type="button" aria-label="Close product details">&times;</button>
    <div class="product-details-container">
      <div class="product-image-panel"><img id="modal-product-image" src="" alt="Product Image"></div>
      <div class="product-info">
        <h2 id="modal-product-title">Product Name</h2>
        <div class="product-price-row"><p id="modal-product-price" class="product-price">₱0.00</p><span id="modal-product-availability" class="product-availability" role="status"></span></div>
        <div class="product-description" id="modal-product-description"></div>
        <div class="product-variant-picker" id="modal-variant-picker" hidden><label for="modal-variant-select">Choose an option</label><select id="modal-variant-select"></select></div>
        <p class="product-sizes" id="modal-size-detail"><strong>Size:</strong> <span id="modal-product-sizes">Standard</span></p>
        <div class="product-purchase-row">
          <div class="modal-quantity" role="group" aria-label="Quantity"><button type="button" id="modal-quantity-decrease" class="modal-quantity-btn" aria-label="Decrease quantity">−</button><span id="modal-quantity-value" class="modal-quantity-value" aria-live="polite">1</span><button type="button" id="modal-quantity-increase" class="modal-quantity-btn" aria-label="Increase quantity">+</button></div>
          <button id="modal-add-to-cart" class="add-to-cart-modal" type="button">Add to Cart</button>
        </div>
        <p id="modal-product-error" class="form-alert product-modal-error" role="alert" hidden></p>
        <details class="product-reviews" id="modal-product-reviews"><summary>Customer reviews</summary><div id="modal-review-list" class="modal-review-list">Loading reviews…</div></details>
      </div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?><script src="shop-filters.js?v=<?= (int)filemtime(__DIR__ . '/shop-filters.js') ?>"></script><script src="script.js?v=<?= (int)filemtime(__DIR__ . '/script.js') ?>"></script><script src="wishlist.js?v=<?= (int)filemtime(__DIR__ . '/wishlist.js') ?>"></script></body></html>
