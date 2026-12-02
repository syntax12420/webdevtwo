/* PayMongo receives processor card details directly. Local demo details stay in the browser. */
(() => {
  'use strict';
  const digits = value => String(value ?? '').replace(/[^0-9]/g, '');
  function luhn(number) {
    if (!/^[0-9]{13,19}$/.test(number) || /^([0-9])\1+$/.test(number)) return false;
    let sum = 0, double = false;
    for (let i = number.length - 1; i >= 0; --i) {
      let n = Number(number[i]);
      if (double) { n *= 2; if (n > 9) n -= 9; }
      sum += n; double = !double;
    }
    return sum % 10 === 0;
  }
  function parseExpiry(value, now = new Date()) {
    const match = String(value ?? '').trim().match(/^(0[1-9]|1[0-2])\s*\/\s*([0-9]{2}|[0-9]{4})$/);
    if (!match) return null;
    const month = Number(match[1]);
    const year = Number(match[2]) + (match[2].length === 2 ? 2000 : 0);
    if (year < now.getFullYear() || (year === now.getFullYear() && month < now.getMonth() + 1)) return null;
    return {month, year};
  }
  function detailErrors(details, now = new Date()) {
    const name = String(details.name ?? '').trim();
    const number = digits(details.number);
    const errors = {};
    if ([...name].length < 2 || [...name].length > 160
        || !/^[\p{L}\p{M}][\p{L}\p{M} .'\u2019-]*$/u.test(name)
        || !/\p{L}/u.test(name)) errors.name = 'Enter the cardholder name printed on the card.';
    if (!/^[0-9 ]{13,23}$/.test(String(details.number ?? '').trim()) || !luhn(number)) {
      errors.number = 'Enter a valid card number containing 13 to 19 digits.';
    }
    if (!parseExpiry(details.expiry, now)) errors.expiry = 'Enter a valid, unexpired date in MM/YY format.';
    if (!/^[0-9]{3,4}$/.test(String(details.cvv ?? ''))) errors.cvv = 'Enter the 3 or 4 digit security code.';
    return errors;
  }
  function safeRedirect(value) {
    let url;
    try { url = new URL(value); } catch (_) { throw new Error('The bank verification link could not be verified. Check your payment status.'); }
    const host = url.hostname.toLowerCase();
    if (url.protocol !== 'https:' || url.username || url.password || (url.port && url.port !== '443')
        || !host.includes('.') || /^[0-9.]+$/.test(host) || host.includes(':')
        || /(?:^|\.)(?:localhost|local|test|invalid|example)$/.test(host)) {
      throw new Error('The bank verification link could not be verified. Check your payment status.');
    }
    return url.href;
  }
  function createInlineCard({window: win, document: doc, fetch: request, wait = ms => new Promise(resolve => setTimeout(resolve, ms)), now = () => new Date()}) {
    const ids = {name: 'cardholder', number: 'card-number', expiry: 'card-expiry', cvv: 'card-cvv'};
    const fields = Object.fromEntries(Object.entries(ids).map(([key, id]) => [key, doc.getElementById(id)]));
    const config = win.WBDV_INLINE_CARD || {};
    const root = doc.getElementById('card-entry');
    const secureLivePage = () => config.livemode !== true || win.location?.protocol === 'https:';
    let busy = false;
    const values = () => Object.fromEntries(Object.entries(fields).map(([key, field]) => [key, field?.value || '']));
    const showError = (key, message = '') => {
      const field = fields[key], output = doc.getElementById(ids[key] + '-error');
      field?.setAttribute('aria-invalid', String(Boolean(message)));
      field?.setCustomValidity(message);
      if (output) { output.textContent = message; output.hidden = !message; }
    };
    const validate = () => {
      if (!secureLivePage()) return false;
      const errors = detailErrors(values(), now());
      Object.keys(fields).forEach(key => showError(key, errors[key] || ''));
      const first = Object.keys(errors)[0];
      if (first) fields[first]?.focus();
      return !first;
    };
    const clearSensitive = () => {
      Object.entries(fields).forEach(([key, field]) => { if (field) field.value = ''; showError(key); });
    };
    const setSelected = selected => {
      const enabled = selected && secureLivePage();
      Object.entries(fields).forEach(([key, field]) => {
        if (!field) return;
        field.disabled = !enabled;
        field.required = enabled;
        if (!selected) showError(key);
      });
      if (root) root.style.display = selected ? 'block' : 'none';
      const warning = doc.getElementById('inline-card-security-warning');
      if (warning) warning.hidden = secureLivePage();
    };
    const formatInput = (field, formatter) => {
      field?.addEventListener('input', () => {
        if (field.isComposing) return;
        const old = field.value, caret = field.selectionStart ?? old.length;
        const before = formatter(old.slice(0, caret));
        field.value = formatter(old);
        if (old !== field.value) field.setSelectionRange?.(Math.min(before.length, field.value.length), Math.min(before.length, field.value.length));
      });
    };
    formatInput(fields.number, text => digits(text).slice(0, 19).replace(/(.{4})/g, '$1 ').trim());
    formatInput(fields.expiry, text => {
      const n = digits(text).slice(0, 6);
      return n.length > 2 ? n.slice(0, 2) + '/' + n.slice(2) : n;
    });
    formatInput(fields.cvv, text => digits(text).slice(0, 4));
    Object.entries(fields).forEach(([key, field]) => {
      field?.addEventListener('input', () => showError(key));
      field?.addEventListener('blur', () => {
        if (!field.disabled && field.value) showError(key, detailErrors(values(), now())[key] || '');
      });
    });
    win.addEventListener?.('pagehide', clearSensitive);
    const csrf = () => doc.querySelector('meta[name="csrf-token"]')?.content || '';
    async function intent(order, statusOnly = false, localTestPay = false) {
      const response = await request('paymongo-intent.php', {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf()},
        body: JSON.stringify({order_ref: order.order_ref, ...(localTestPay ? {action: 'local_test_pay'} : statusOnly ? {action: 'status'} : {})})
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.ok || !data.intent) throw new Error(data.error || 'Could not prepare card payment. Your saved order is available in its receipt.');
      return data.intent;
    }
    async function provider(path, key, body) {
      const response = await request('https://api.paymongo.com/v1/' + path, {
        method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        headers: {'Content-Type': 'application/json', Accept: 'application/json', Authorization: 'Basic ' + win.btoa(key + ':')},
        body: JSON.stringify({data: {attributes: body}})
      });
      const data = await response.json().catch(() => ({}));
      // Provider error payloads may echo invalid input. Never display or log them.
      if (!response.ok || !data.data || !data.data.attributes) throw new Error('Your card could not be verified. Check the details or use another card.');
      return data.data;
    }
    function outcome(saved) {
      if (saved.payment_confirmed === true && saved.local_test === true) return {
        status: 'confirmed', local_test: true, retry: false,
        message: 'Payment approved. Demo mode - no real charge.'
      };
      if (saved.payment_confirmed === true) return {status: 'confirmed', retry: false,
        message: saved.order_status==='Processing'
          ? 'Payment successful! Your order has been placed and is now being processed.'
          : 'Card payment confirmed. View your receipt for the saved payment details.'};
      if (saved.status === 'cancelled') return {status: 'pending', retry: false, message: 'This payment attempt is closed. Contact the store before attempting another payment.'};
      if (saved.status === 'awaiting_next_action') {
        const url = safeRedirect(saved.next_action?.redirect?.url);
        win.location.assign(url);
        return {status: 'verification', retry: false, message: 'Continue the bank verification step to complete your payment.'};
      }
      return {status: 'pending', retry: false, message: 'Your payment is being confirmed. Check payment status or view your receipt before trying another payment.'};
    }
    async function poll(order, first) {
      let saved = first;
      for (let i = 0; i < 4 && !saved.payment_confirmed && ['processing', 'succeeded'].includes(saved.status); ++i) {
        await wait(1200);
        saved = await intent(order, true);
      }
      return outcome(saved);
    }
    async function start(order, details = {}) {
      if (busy) throw new Error('A card payment request is already in progress.');
      if (config.enabled !== true) throw new Error('Card processing needs the store payment configuration. Your card details have not been sent.');
      if (!secureLivePage()) throw new Error('Open the HTTPS version of this store before entering live card details.');
      busy = true;
      try {
        let saved = await intent(order);
        if (config.localTest === true || saved.local_test === true) {
          const host=String(win.location?.hostname || '').toLowerCase();
          if(config.localTest!==true || saved.local_test!==true || config.livemode!==false
              || !['localhost','127.0.0.1','[::1]','::1'].includes(host)) {
            clearSensitive();throw new Error('Local simulation is restricted to the local test installation.');
          }
          if(saved.payment_confirmed)return outcome(saved);
          if(!validate())throw new Error('Check the highlighted local test card details.');
          try {
            if(!['4242424242424242','4343434343434345'].includes(digits(values().number))) {
              throw new Error('Use 4242 4242 4242 4242 for the local simulator. Never enter a real card here.');
            }
            saved=await intent(order,false,true);
            return outcome(saved);
          } finally { clearSensitive(); }
        }
        if (saved.payment_confirmed || saved.status !== 'awaiting_payment_method') return await poll(order, saved);
        const key = saved.public_key || config.publicKey || '';
        if (!/^pk_(?:test|live)_[A-Za-z0-9_-]{8,}$/.test(key)
            || !/^pi_[A-Za-z0-9]+$/.test(saved.intent_id || '') || typeof saved.client_key !== 'string' || !saved.client_key) {
          throw new Error('Card processing is not configured correctly. Contact the store.');
        }
        if (key.startsWith('pk_live_') && win.location?.protocol !== 'https:') throw new Error('Open the HTTPS version of this store before entering live card details.');
        if (!validate()) throw new Error('Check the highlighted card details.');
        const card = values(), expiry = parseExpiry(card.expiry, now());
        const billing = {name: card.name.trim()};
        const email = String(details.email || order.email || '').trim();
        const phone = String(details.phone || order.phone || '').trim();
        if (email) billing.email = email;
        if (phone) billing.phone = phone;
        let method;
        try {
          method = await provider('payment_methods', key, {
            type: 'card',
            details: {card_number: digits(card.number), exp_month: expiry.month, exp_year: expiry.year, cvc: card.cvv},
            billing
          });
        } finally { clearSensitive(); }
        if (!/^pm_[A-Za-z0-9]+$/.test(method.id || '')) throw new Error('Card verification could not be completed. Check your saved order before retrying.');
        // The return URL is issued by the authenticated application endpoint.
        const returnUrl = safeRedirect(saved.return_url);
        let attached;
        try {
          attached = await provider('payment_intents/' + saved.intent_id + '/attach', key, {
            payment_method: method.id, client_key: saved.client_key, return_url: returnUrl
          });
        } catch (_) {
          // Never automatically repeat an attachment after a timeout/ambiguous result.
          return {status: 'pending', retry: false, message: 'The payment result is not yet available. Use Check payment status before trying another payment.'};
        }
        const next = attached.attributes;
        if (next.status === 'awaiting_payment_method') throw new Error('The card was declined or could not be verified. Re-enter the details or use another card.');
        if (next.status === 'awaiting_next_action') return outcome(next);
        if (!['processing', 'succeeded'].includes(next.status)) return outcome(next);
        saved = await intent(order, true);
        return await poll(order, saved);
      } finally { busy = false; }
    }
    async function checkStatus(order) {
      if (busy) throw new Error('A card payment request is already in progress.');
      busy = true;
      try {
        const saved = await intent(order, true);
        if (!saved.payment_confirmed && saved.status === 'awaiting_payment_method') {
          return {status: 'retry', retry: true, message: 'This order is still awaiting card payment. Enter the card details and select Pay securely to retry this saved order.'};
        }
        return await poll(order, saved);
      } finally { busy = false; }
    }
    return {validate, setSelected, start, checkStatus, clearSensitive, get busy() { return busy; }};
  }
  if (typeof module !== 'undefined' && module.exports) module.exports = {luhn, parseExpiry, detailErrors, safeRedirect, createInlineCard};
  if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    window.InlineCard = createInlineCard({window, document, fetch: (...args) => window.fetch(...args)});
    window.InlineCard.setSelected(document.querySelector('input[name="payment"]:checked')?.value === 'card');
  }
})();
