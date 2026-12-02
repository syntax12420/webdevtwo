<?php require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/customer-notifications.php';
require_once __DIR__ . '/includes/home-merchandising.php';
require_once __DIR__ . '/includes/user-avatar.php';
$currentUser=current_user();
$homeProducts=[];$homeCatalogError=false;
try {$homeProducts=home_recommendations(db());}catch(Throwable $ex){$homeCatalogError=true;}
$homeSale=home_flash_sale(app_config());
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Babies Baby Products Trading</title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><link href="https://fonts.googleapis.com/css2?family=Bubblegum+Sans&display=swap" rel="stylesheet"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css?v=<?= (int)filemtime(__DIR__ . '/homestyle.css') ?>"><link rel="stylesheet" href="site-ui.css"><link rel="stylesheet" href="home-experience.css?v=<?= (int)filemtime(__DIR__ . '/home-experience.css') ?>"><?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head><body class="customer-experience home-page" data-authenticated="<?= $currentUser && $currentUser['role']==='customer' ? '1':'0' ?>" data-user-role="<?=e($currentUser['role'] ?? 'guest')?>">
<header><div class="top-bar"></div><nav class="navbar"><div class="logo-container"><div class="logo"><a href="index.php">Babies <span>Baby Products Trading</span></a></div></div><div class="nav-links-container"><ul class="nav-links"><li><a href="index.php" class="active">Home</a></li><li><a href="pages.php">About</a></li><li><a href="shop.php">Shop</a></li></ul></div><div class="nav-buttons-container home-auth-container"><div class="nav-buttons">
<?php if($currentUser && ($currentUser['role']??'')==='customer') { render_customer_notifications($currentUser); } ?><?php if(!$currentUser): ?><a id="home-login-btn" class="nav-auth-btn" href="login.php">🔑 Sign In</a><?php else: ?><div id="home-account-dropdown" class="account-dropdown"><button class="account-btn" type="button" onclick="toggleHomeAccountMenu()" aria-haspopup="true" aria-expanded="false" aria-controls="home-account-menu"><img class="navbar-user-avatar" src="<?=e(navbar_avatar_src($currentUser))?>" alt="" width="28" height="28" decoding="async"> Welcome, <?=e(explode(' ',$currentUser['full_name'])[0] ?? 'Customer')?></button><div class="account-menu" id="home-account-menu"><a class="account-menu-item" href="account.php">My Orders</a><a class="account-menu-item" href="change-password.php">Change Password</a><?php if($currentUser['role']!=='customer'):?><a class="account-menu-item" href="admin.php">Admin Workspace</a><?php endif;?><a class="account-menu-item" href="logout.php">Sign Out</a></div></div><?php endif; ?><button class="my-bag" type="button" onclick="openBag()">🛒 Cart <span id="home-cart-count" class="cart-count">0</span></button></div></div></nav></header>
<main class="home-main">
<section class="home-showcase" aria-label="Featured baby collections">
  <div class="home-carousel" data-home-carousel data-carousel-interval="4000" role="region" aria-roledescription="carousel" aria-label="Featured collections">
    <div class="home-slides" id="home-slides">
      <article class="home-slide is-active" data-home-slide role="group" aria-roledescription="slide" aria-label="1 of 3: Little everyday essentials">
        <div class="home-slide-copy">
          <p class="home-eyebrow">A little comfort. A lot of love.</p>
          <h1>Thoughtful essentials<br>for <span>little ones.</span></h1>
          <p>Make room for the everyday moments with our collection of baby and nursery essentials.</p>
          <a class="home-primary-action" href="shop.php">Explore the collection</a>
          <span class="home-slide-footnote">Baby essentials, thoughtfully brought together.</span>
        </div>
        <div class="home-slide-visual home-baby-visual"><span class="home-image-halo" aria-hidden="true"></span><img src="images/baby-image.png" width="2200" height="1470" alt="Sleeping baby wrapped in a knitted blanket" fetchpriority="high" decoding="async"></div>
      </article>
      <article class="home-slide home-slide-products" data-home-slide role="group" aria-roledescription="slide" aria-label="2 of 3: Nursery favourites" hidden>
        <div class="home-slide-copy">
          <p class="home-eyebrow">Find their little favourites</p>
          <h2>Nursery comfort,<br>in <span>your colours.</span></h2>
          <p>Discover pillows, mattresses, and everyday pieces in playful prints and gentle colours.</p>
          <a class="home-primary-action" href="shop.php">Browse baby products</a>
          <span class="home-slide-footnote">Explore available sizes and options in the shop.</span>
        </div>
        <div class="home-slide-visual home-product-visual"><span class="home-image-halo" aria-hidden="true"></span><img class="home-feature-product" src="images/boy-product1.png" width="500" height="500" alt="Printed baby pillow and bolster set" decoding="async"><img class="home-companion-product" src="images/girl-product1.png" width="500" height="500" alt="Baby essentials in a second colour option" decoding="async"></div>
      </article>
      <article class="home-slide home-slide-moments" data-home-slide role="group" aria-roledescription="slide" aria-label="3 of 3: Little moments" hidden>
        <div class="home-slide-copy">
          <p class="home-eyebrow">For the moments that matter</p>
          <h2>Little moments.<br><span>Lovely beginnings.</span></h2>
          <p>Bring your nursery together with pieces for your family's everyday routines.</p>
          <a class="home-primary-action" href="shop.php">Find your essentials</a>
          <span class="home-slide-footnote">From our collection to your growing family.</span>
        </div>
        <div class="home-slide-visual home-lifestyle-visual"><img src="images/momwithbaby.jpg" width="3840" height="2160" alt="Mother sharing a quiet moment with her baby" decoding="async"></div>
      </article>
    </div>
    <div class="home-carousel-controls" data-carousel-controls hidden>
      <div class="home-carousel-dots" aria-label="Choose a featured collection">
        <button type="button" data-carousel-dot="0" aria-label="Show collection 1" aria-current="true" aria-controls="home-slides"></button>
        <button type="button" data-carousel-dot="1" aria-label="Show collection 2" aria-current="false" aria-controls="home-slides"></button>
        <button type="button" data-carousel-dot="2" aria-label="Show collection 3" aria-current="false" aria-controls="home-slides"></button>
      </div>
      <div class="home-carousel-navigation">
        <button type="button" data-carousel-prev aria-label="Previous collection" aria-controls="home-slides"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg></button>
        <button type="button" data-carousel-pause aria-label="Pause automatic slides" aria-pressed="false">Pause</button>
        <button type="button" data-carousel-next aria-label="Next collection" aria-controls="home-slides"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></button>
      </div>
    </div>
    <p class="visually-hidden" data-carousel-status aria-live="polite" aria-atomic="true"></p>
  </div>
</section>
<section class="home-sale-strip" id="home-flash-sale" aria-labelledby="home-sale-title" data-countdown-start="<?=e($homeSale['starts_at'])?>" data-countdown-end="<?=e($homeSale['deadline'])?>" data-countdown-now="<?=e($homeSale['server_now'])?>" data-countdown-state="<?=e($homeSale['status'])?>">
  <div class="home-sale-copy"><span class="home-sale-kicker">A little something to look forward to</span><h2 id="home-sale-title">Flash Sale</h2><p><?=e($homeSale['label'])?></p><?php if($homeSale['start_label']!==''):?><p class="home-sale-deadline">Starts <time datetime="<?=e($homeSale['starts_at'])?>"><?=e($homeSale['start_label'])?></time></p><?php endif;?><?php if($homeSale['end_label']!==''):?><p class="home-sale-deadline"><span data-countdown-deadline-verb><?= $homeSale['status']==='ended'?'Ended':'Ends' ?></span> <time datetime="<?=e($homeSale['deadline'])?>"><?=e($homeSale['end_label'])?></time></p><?php endif;?></div>
  <div class="home-sale-clock"><p class="home-countdown-status" data-countdown-status role="status"><?= $homeSale['status']==='active'?'Time remaining':($homeSale['status']==='scheduled'?'Sale starts in':($homeSale['status']==='ended'?'This sale has ended':'Coming soon')) ?></p><div class="home-countdown-digits" aria-label="Hours, minutes, seconds remaining"><div><strong data-countdown-hours>00</strong><span>Hours</span></div><span class="home-clock-colon" aria-hidden="true">:</span><div><strong data-countdown-minutes>00</strong><span>Minutes</span></div><span class="home-clock-colon" aria-hidden="true">:</span><div><strong data-countdown-seconds>00</strong><span>Seconds</span></div></div><noscript><p class="home-sale-deadline">Enable JavaScript for the live countdown. The scheduled sale dates are shown above.</p></noscript></div>
</section>
<section class="home-recommendations" aria-labelledby="home-recommendations-title">
  <div class="home-section-heading"><div><p class="home-eyebrow">A little inspiration</p><h2 id="home-recommendations-title">Trending items</h2><p>Discover available products, ranked by recorded sales over the last 30 days, with recent additions to explore.</p></div><a class="home-all-products" href="shop.php">View all products</a></div>
  <?php if($homeProducts):?><div class="home-recommendation-grid">
  <?php foreach($homeProducts as $homeProduct):?><article class="home-product-card"><a class="home-product-link" href="shop.php#product-<?=rawurlencode((string)$homeProduct['slug'])?>"><div class="home-product-image"><img src="<?=e($homeProduct['image_path'])?>" alt="<?=e($homeProduct['name'])?>" width="400" height="400" loading="lazy" decoding="async"><span class="home-product-badge"><?= (int)$homeProduct['units_30d']>0?'Trending':'Discover' ?></span></div><div class="home-product-information"><p><?=e($homeProduct['category'])?></p><h3><?=e($homeProduct['name'])?></h3><div class="home-product-price"><strong><?= (int)$homeProduct['has_variants']>0?'From ':'' ?>&#8369;<?=number_format((float)$homeProduct['display_price'],2)?></strong><span>In stock</span></div><span class="home-product-shop">View in shop</span></div></a><button class="wishlist-toggle" type="button" data-wishlist-slug="<?=e($homeProduct['slug'])?>" data-wishlist-name="<?=e($homeProduct['name'])?>" aria-label="Save <?=e($homeProduct['name'])?> to wishlist" aria-pressed="false" title="Save to wishlist"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z"/></svg></button></article><?php endforeach;?>
  </div><p id="wishlist-status" class="wishlist-status" role="status" aria-live="polite"></p><?php else:?><div class="home-catalog-empty"><p><?= $homeCatalogError?'The latest products are temporarily unavailable. Please try the shop again shortly.':'New favourites are on their way. Explore the shop for the latest availability.' ?></p><a class="home-primary-action" href="shop.php">Visit the shop</a></div><?php endif;?>
</section>
</main>
<div id="bagSidebar" class="sidebar"><div class="sidebar-header"><h2>My Cart</h2><button class="close-btn" type="button" onclick="closeBag()">✖</button></div><div class="sidebar-content"><ul id="cart-items"></ul><p id="empty-cart">Your cart is empty.</p><p id="cart-error" class="form-alert" style="display:none"></p><p class="cart-subtotal">Subtotal: <strong id="cart-subtotal">₱0.00</strong></p></div><button id="empty-cart-btn" class="empty-cart-btn" type="button">Empty Cart</button><button id="checkout-button" class="checkout-btn" type="button">Checkout</button></div><script src="script.js?v=<?= (int)filemtime(__DIR__ . '/script.js') ?>"></script><?php require_once __DIR__ . '/includes/site-footer.php'; render_site_footer(); ?>
<script src="home-experience.js?v=<?= (int)filemtime(__DIR__ . '/home-experience.js') ?>" defer></script><script src="wishlist.js?v=<?= (int)filemtime(__DIR__ . '/wishlist.js') ?>"></script></body></html>
