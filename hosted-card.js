/* Order creation stays in checkout-app.js; this helper only opens saved payment. */
(() => {
  'use strict';
  window.wbdvStartCardPayment = async (order, details = {}) => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const response = await fetch('paymongo-start.php', {
      method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-Token':csrf},
      body: JSON.stringify({order_ref:order.order_ref, email:details.email, phone:details.phone})
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || !data.ok) throw new Error(data.error || 'Could not open payment. Your order is saved.');
    let destination;
    try { destination = new URL(data.checkout_url); } catch (_) { throw new Error('Unexpected payment destination.'); }
    if (destination.protocol !== 'https:' || destination.hostname !== 'checkout.paymongo.com'
        || destination.username || destination.password || (destination.port && destination.port !== '443')) {
      throw new Error('Unexpected payment destination.');
    }
    window.location.assign(destination.href);
  };
})();
