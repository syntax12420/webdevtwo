> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

> Earlier snapshot: [Final authentication, shop and checkout replacements](FINAL-POLISH.md). This includes the 12-character password rule, password visibility, shop search/categories, mobile filtering and success-link spacing.

# Phase 2 formatting and input filtering fixes

Open C:\xampp\htdocs\webdevtwo in VS Code. These changes are applied to the project. The following are the exact snippets to review or copy into another copy of the application.

## 1 Cart sidebar and checkout order summary

Open script.js and checkout-app.js. Near the top of each file, inside its existing function, replace the existing pesoFormat and money declarations with this complete block. Do not add a second money declaration.

~~~js
  const pesoFormat = new Intl.NumberFormat('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
    useGrouping: true
  });
  const money = value => '\u20B1' + pesoFormat.format(Number(value ?? 0));
~~~

Cart rows and cart-subtotal in script.js already call money(). The item rows, summary-subtotal, summary-shipping, summary-total, payment-total and success total in checkout-app.js also call it. Keep those calls. Do not format an amount twice or feed an already formatted currency string into Number().

The explicit Unicode escape always produces the peso sign, while Intl formats only the numeric amount. Expected results include ₱0.00, ₱70.00, ₱2,400.00, ₱2,470.00 and ₱2,470.50. This changes display only; API and database values remain numeric.

## 2 Printable receipt summary

Open receipt.php. Replace the complete receipt_money() function near the top with:

~~~php
function receipt_money(string|int|float $value): string {
    // Display only. Saved totals remain DECIMAL; no calculations use this text.
    return "\u{20B1}" . number_format((float)$value, 2, '.', ',');
}
~~~

In the totals section near the bottom, use this complete summary block:

~~~php
    <div class="totals">
      <div><span>Subtotal</span><span><?= e(receipt_money($order['subtotal'])) ?></span></div>
      <div><span>Shipping</span><span><?= e(receipt_money($order['shipping_fee'])) ?></span></div>
      <div class="total"><span>Order total</span><span><?= e(receipt_money($order['total'])) ?></span></div>
    </div>
~~~

This uses the order's saved amounts, preserving the existing ownership and guest-verification checks. The same helper formats receipt unit prices and line totals.

## 3 Admin orders Total column

Open admin.php. Find the table with class order-management-table, then the order loop directly beneath its Order / Customer, Total, Payment review and Fulfillment headings.

Replace only that row's main Total cell with:

~~~php
<td><?= "\u{20B1}" . number_format((float)$o['total'], 2, '.', ',') ?></td>
~~~

Do not replace the entire order row or its permission checks. This cell displays ₱2,470.00 for a stored total of 2470.00.

## 4 Real time typing and paste filtering

Open checkout-validation.js and replace its entire contents with the following. The file retains window.CheckoutValidation.validateAll() and showServerErrors(), which checkout-app.js calls.

~~~js
(() => {
  'use strict';
  const form = document.getElementById('checkout-form');
  if (!form) return;
  const names = /^\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)*$/u;
  const address = /^[\p{L}\p{M}\p{N} ,.\-\/]+$/u;
  const rules = {
    'first-name': {key: 'first_name', allowed: /^[\p{L}\p{M} ]$/u, maximum: 80, valid: value => names.test(value) && [...value].length <= 80, message: 'Use letters and spaces only (maximum 80 characters).'},
    'last-name': {key: 'last_name', allowed: /^[\p{L}\p{M} ]$/u, maximum: 80, valid: value => names.test(value) && [...value].length <= 80, message: 'Use letters and spaces only (maximum 80 characters).'},
    address: {key: 'address', allowed: /^[\p{L}\p{M}\p{N} ,.\-\/]$/u, maximum: 1000, valid: value => address.test(value) && /[\p{L}\p{N}]/u.test(value) && [...value].length <= 1000, message: 'Use letters, numbers, spaces, commas, periods, hyphens and slashes only.'},
    zip: {key: 'zip', allowed: /^[0-9]$/, maximum: 4, valid: value => /^[0-9]{4}$/.test(value), message: 'Enter exactly four digits (0-9).'}
  };
  const fields = Object.entries(rules).map(([id, rule]) => ({input: document.getElementById(id), rule, composing: false, serverError: '', notice: '', noticeTimer: null})).filter(field => field.input);
  const show = (input, message, invalid = !!message) => {
    const output = document.getElementById(`${input.id}-error`);
    if (output) {
      output.textContent = message;
      output.hidden = !message;
    }
    input.setAttribute('aria-invalid', invalid ? 'true' : 'false');
  };
  const validate = (field, display = false) => {
    const {input, rule} = field;
    const value = input.value.trim();
    let message = !value ? 'This field is required.' : rule.valid(value) ? '' : rule.message;
    if (input.id === 'last-name' && !message) {
      const first = document.getElementById('first-name').value.trim();
      if ([...`${first} ${value}`].length > 160) message = 'Your combined first and last name must be 160 characters or fewer.';
    }
    message = field.serverError || message;
    input.setCustomValidity(message);
    if (display || input.dataset.validationTouched === '1') {
      show(input, [message, field.notice].filter(Boolean).join(' '), !!message);
    }
    return !message;
  };

  // maxlength and selection offsets use UTF-16 units. Iterate whole Unicode
  // characters so trimming never leaves half of a supplementary-plane letter.
  const limitFor = ({input, rule}) => input.maxLength > 0 ? Math.min(input.maxLength, rule.maximum) : rule.maximum;
  const filterText = (text, rule, maximum) => {
    let value = '', unsupported = false, overflow = false;
    for (const character of text) {
      if (!rule.allowed.test(character)) unsupported = true;
      else if (value.length + character.length > maximum) overflow = true;
      else if (!overflow) value += character;
    }
    return {value, unsupported, overflow};
  };
  const removalMessage = (field, filtered) => {
    const messages = [];
    if (filtered.unsupported) messages.push('Unsupported characters were blocked or removed.');
    if (filtered.overflow) messages.push(`Extra characters were removed; the maximum is ${limitFor(field)}${field.input.id === 'zip' ? ' digits' : ' characters'}.`);
    return messages.join(' ');
  };
  const notify = (field, message) => {
    if (!message) return;
    if (field.noticeTimer !== null) clearTimeout(field.noticeTimer);
    field.notice = message;
    field.noticeTimer = setTimeout(() => {
      field.notice = '';
      field.noticeTimer = null;
      validate(field, true);
    }, 3000);
  };
  const sanitize = field => {
    const {input, rule} = field;
    const raw = input.value;
    const maximum = limitFor(field);
    const filtered = filterText(raw, rule, maximum);
    if (filtered.value !== raw) {
      const start = input.selectionStart, end = input.selectionEnd, direction = input.selectionDirection;
      input.value = filtered.value;
      if (typeof start === 'number' && typeof end === 'number') {
        input.setSelectionRange(
          filterText(raw.slice(0, start), rule, maximum).value.length,
          filterText(raw.slice(0, end), rule, maximum).value.length,
          direction || 'none'
        );
      }
      notify(field, removalMessage(field, filtered));
    }
    return filtered;
  };
  const edited = field => {
    field.serverError = '';
    field.input.dataset.validationTouched = '1';
    sanitize(field);
    validate(field, true);
    if (field.input.id === 'first-name') {
      const last = fields.find(item => item.input.id === 'last-name');
      if (last) validate(last);
    }
  };
  // Filter before native maxlength truncates a paste (e.g. ZIP "1a2b3c4").
  // Legal edits proceed normally, preserving the browser's editing behavior.
  const filterInsertion = (field, event, text) => {
    if (!event.cancelable || typeof text !== 'string' || !text) return;
    const {input, rule} = field;
    const start = input.selectionStart, end = input.selectionEnd;
    if (typeof start !== 'number' || typeof end !== 'number') return;
    const maximum = Math.max(0, limitFor(field) - (input.value.length - (end - start)));
    const filtered = filterText(text, rule, maximum);
    if (!filtered.unsupported && !filtered.overflow) return;
    event.preventDefault();
    const original = input.value;
    if (filtered.value) {
      input.setRangeText(filtered.value, start, end, 'end');
    }
    notify(field, removalMessage(field, filtered));
    if (input.value !== original) {
      input.dispatchEvent(new Event('input', {bubbles: true}));
    } else {
      validate(field, true);
    }
  };

  for (const field of fields) {
    field.input.addEventListener('beforeinput', event => {
      if (field.composing || event.isComposing || /composition/i.test(event.inputType || '')) return;
      if (!(event.inputType || '').startsWith('insert')) return;
      const text = typeof event.data === 'string' ? event.data : event.dataTransfer?.getData('text/plain');
      filterInsertion(field, event, text);
    });
    field.input.addEventListener('paste', event => {
      if (!field.composing) filterInsertion(field, event, event.clipboardData?.getData('text/plain'));
    });
    field.input.addEventListener('compositionstart', () => { field.composing = true; });
    field.input.addEventListener('compositionend', () => { field.composing = false; edited(field); });
    field.input.addEventListener('blur', () => {
      if (field.composing) return;
      sanitize(field);
      field.input.value = field.input.value.trim();
      field.input.dataset.validationTouched = '1';
      validate(field, true);
    });
    field.input.addEventListener('input', event => {
      if (!field.composing && !event.isComposing) edited(field);
    });
    field.input.addEventListener('invalid', () => { if (!field.composing) validate(field, true); });
  }
  window.CheckoutValidation = {
    validateAll() {
      let valid = true;
      for (const field of fields) {
        if (field.composing) { valid = false; continue; }
        sanitize(field);
        field.input.value = field.input.value.trim();
        if (!validate(field, true)) valid = false;
      }
      return valid;
    },
    showServerErrors(errors) {
      if (!errors || typeof errors !== 'object') return;
      let first = null;
      for (const field of fields) {
        const message = errors[field.rule.key];
        if (typeof message !== 'string') continue;
        field.input.dataset.validationTouched = '1';
        field.serverError = message;
        validate(field, true);
        first ||= field.input;
      }
      first?.focus();
    }
  };
})();
~~~

The filter applies only to first-name, last-name, address and zip. Names retain Unicode letters, accents and spaces. Complete Address retains its existing allowed letters, numbers, spaces, comma, period, hyphen and slash. ZIP retains at most four ASCII digits. Other symbols are removed or prevented immediately.

Typing, pasted clipboard content, drag/drop and autofill are covered by the event handlers and fallback input cleanup. Email, phone and password inputs are unaffected. Validation still rejects incomplete values, and the existing PHP allowlists in includes/checkout-validation.php still protect direct API requests.

## 5 Load the saved JavaScript files

Open index.php and shop.php. Replace their script.js script tag with:

~~~php
<script src="script.js?v=<?= (int)filemtime(__DIR__ . '/script.js') ?>"></script>
~~~

Open checkout.php. Preserve the other script tags, and replace the two relevant tags with these, in this order:

~~~php
<script src="checkout-validation.js?v=<?= (int)filemtime(__DIR__ . '/checkout-validation.js') ?>"></script>
<script src="checkout-app.js?v=<?= (int)filemtime(__DIR__ . '/checkout-app.js') ?>"></script>
~~~

The version changes whenever its file is saved, so the browser requests the current source. Save all files as UTF-8 and reload http://localhost/webdevtwo/ with Ctrl+F5 once.

The previously inspected source already grouped several amounts correctly. Versioned script URLs address possible stale JavaScript; explicit separators make the replacement behavior unambiguous. Receipt and admin formatting are server-rendered, so verify that the browser URL and VS Code folder both refer to webdevtwo.

## Verification

1. Add products totaling 2400.00 to the slide-out cart. Expect ₱2,400.00.
2. Choose a destination charging 70.00 shipping. Expect subtotal ₱2,400.00, shipping ₱70.00 and order total ₱2,470.00.
3. Place an order, open View / Print Receipt, and compare all three saved amounts.
4. Open Admin > Orders and compare the same order's main Total column.
5. Type and paste &, %, $, #, @, !, ^ and * into each restricted field. They must not remain in the value. Paste mixed text and confirm the permitted characters remain. ZIP paste 10@00 must become 1000.
6. Confirm Unicode names still work, normal cursor editing works, and invalid or incomplete values still block checkout.

No database changes are required for these four fixes.

Automated checks passed: 19 DOM/event filtering cases, 12 JavaScript amount assertions, 12 PHP receipt/admin amount assertions, script URL versions, and PHP/JavaScript syntax. These checks required no database writes.
