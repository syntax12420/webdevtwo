(() => {
  'use strict';
  const form = document.getElementById('checkout-form');
  if (!form) return;
  const names = /^\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*$/u;
  const address = /^[\p{L}\p{M}\p{N} ,.\-\/]+$/u;
  const rules = {
    'first-name': {key: 'first_name', allowed: /^[\p{L}\p{M} \x27\u2019-]$/u, maximum: 80, valid: value => names.test(value) && [...value].length <= 80, message: 'Use letters, spaces, apostrophes and hyphens (maximum 80 characters).'},
    'last-name': {key: 'last_name', allowed: /^[\p{L}\p{M} \x27\u2019-]$/u, maximum: 80, valid: value => names.test(value) && [...value].length <= 80, message: 'Use letters, spaces, apostrophes and hyphens (maximum 80 characters).'},
    phone: {key: 'phone', allowed: /^[0-9]$/, maximum: 11, valid: value => /^09[0-9]{9}$/.test(value), message: 'Enter exactly 11 digits starting with 09.'},
    address: {key: 'address', allowed: /^[\p{L}\p{M}\p{N} ,.\-\/]$/u, maximum: 1000, valid: value => address.test(value) && /[\p{L}\p{N}]/u.test(value) && [...value].length <= 1000, message: 'Use letters, numbers, spaces, commas, periods, hyphens and slashes only.'},
    'barangay-custom': {key: 'barangay', allowed: /^[\p{L}\p{M}\p{N} ,.\-\/]$/u, maximum: 120, valid: value => address.test(value) && /[\p{L}\p{N}]/u.test(value) && [...value].length <= 120, message: 'Use letters, numbers, spaces, commas, periods, hyphens and slashes only (maximum 120 characters).'},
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
    if (input.disabled) {
      input.setCustomValidity('');
      show(input, '', false);
      return true;
    }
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
    if (filtered.overflow) messages.push(`Extra characters were removed; the maximum is ${limitFor(field)}${['zip', 'phone'].includes(field.input.id) ? ' digits' : ' characters'}.`);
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
    if (input.disabled) return {value: input.value, unsupported: false, overflow: false};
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
        if (field.input.disabled) { validate(field, true); continue; }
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
        if (typeof message !== 'string' || field.input.disabled) continue;
        field.input.dataset.validationTouched = '1';
        field.serverError = message;
        validate(field, true);
        first ||= field.input;
      }
      first?.focus();
    }
  };
})();
