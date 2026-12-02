/* Copy to hosted-card.js at the project root. Load before checkout-app.js. */
(() => {
  'use strict';
  window.wbdvStartCardPayment = async (order, details) => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const response = await fetch('paymongo-start.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-Token': csrf
      },
      body: JSON.stringify({
        order_ref: order.order_ref,
        email: details.email,
        phone: details.phone
      })
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || !data.ok) {
      throw new Error(data.error || 'Could not open payment. Your order is saved.');
    }
    const destination = new URL(data.checkout_url);
    if (destination.protocol !== 'https:' || destination.hostname !== 'checkout.paymongo.com') {
      throw new Error('Unexpected payment destination.');
    }
    window.location.assign(destination.href);
  };
})();
