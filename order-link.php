<?php
// Guest-order linking has been retired. This endpoint intentionally performs no
// database reads or writes, including for legacy POST submissions.
http_response_code(410);
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Guest Order Linking Unavailable - Babies Baby Products Trading</title>
  <link rel="stylesheet" href="common.css">
  <link rel="stylesheet" href="app.css">
  <link rel="stylesheet" href="homestyle.css">
  <link rel="stylesheet" href="site-ui.css">
<?php require_once __DIR__ . '/includes/customer-assets.php'; render_customer_assets(); ?></head>
<body class="customer-experience">
  <main class="app-page">
    <section class="app-panel narrow guest-link-retired">
      <p class="eyebrow">Guest order access</p>
      <h1>Guest orders stay separate</h1>
      <p>Guest orders cannot be attached to a customer account. To view or manage an existing guest order, use the order reference and checkout email on the tracking page. Eligible actions may also require the phone number used at checkout.</p>
      <div class="quick-links">
        <a class="primary-button" href="track.php">Track or Manage an Order</a>
        <a class="secondary-button" href="shop.php">Continue Shopping</a>
      </div>
    </section>
  </main>
</body>
</html>
