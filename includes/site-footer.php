<?php
require_once __DIR__ . '/site-ui.php';
if (!function_exists('render_site_footer')) {
    function render_site_footer(): void { ?>
<footer class="site-footer shared-site-footer">
  <div class="shared-footer-brand">
    <strong>Babies Baby Products Trading</strong>
    <p>Thoughtful essentials for little ones and the families who care for them.</p>
  </div>
  <nav aria-label="Quick Links" class="shared-footer-links">
    <a href="index.php">Home</a>
    <a href="shop.php">Shop</a>
    <a href="shop.php?wishlist=1">Wishlist</a>
    <a href="track.php">Track Order</a>
    <a href="contact.php">Contact Us / Support</a>
    <a href="terms.php">Terms and Conditions</a>
  </nav>
</footer>
<?php render_site_ui(); }
}
