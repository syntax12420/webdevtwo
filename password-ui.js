/* Password controls apply only to explicitly marked account fields. */
(() => {
  'use strict';
  const fields = [...document.querySelectorAll('input[data-password-toggle]')];
  const controls = [];
  const forms = new Set();
  const dialogs = new Set();
  const eye = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';
  const errorFor = value => {
    if (value.includes('\0') || /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/u.test(value)) return 'Enter a valid password.';
    if ([...value].length < 12) return 'Use at least 12 characters for your password.';
    if (new TextEncoder().encode(value).length > 72) return 'Password is too long. Try a shorter password.';
    return '';
  };
  function updatePolicy(input) {
    if (!input.hasAttribute('data-password-policy')) return true;
    let message = errorFor(input.value);
    const matchId = input.dataset.passwordMatch;
    const original = matchId ? document.getElementById(matchId) : null;
    if (!message && original && input.value !== original.value) message = 'The passwords do not match.';
    input.setCustomValidity(message);
    return message === '';
  }
  function setVisible(control, visible) {
    const {input, button} = control;
    const focused = document.activeElement === input;
    const start = input.selectionStart, end = input.selectionEnd, direction = input.selectionDirection;
    input.type = visible ? 'text' : 'password';
    const label = `${visible ? 'Hide' : 'Show'} ${input.dataset.passwordLabel || 'password'}`;
    button.setAttribute('aria-label', label);
    button.setAttribute('aria-pressed', String(visible));
    button.title = label;
    button.innerHTML = eye + (visible ? '<path d="m3 3 18 18"/>' : '') + '</svg>';
    if (focused) input.focus({preventScroll: true});
    if (start !== null && end !== null) {
      try { input.setSelectionRange(start, end, direction); } catch (_) { /* Browser controls remain usable. */ }
    }
  }
  function hideWithin(container) {
    for (const control of controls) {
      if (container.contains(control.input)) setVisible(control, false);
    }
  }
  for (const input of fields) {
    if (!input.id || input.dataset.passwordEnhanced === '1') continue;
    input.dataset.passwordEnhanced = '1';
    const wrapper = document.createElement('span');
    wrapper.className = 'password-field';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'password-toggle';
    button.setAttribute('aria-controls', input.id);
    input.replaceWith(wrapper);
    wrapper.append(input, button);
    const control = {input, button};
    controls.push(control);
    setVisible(control, false);
    button.addEventListener('pointerdown', event => {
      // A mouse/touch click preserves the input's caret. Keyboard focus stays
      // on the button when it was reached using Tab.
      if (document.activeElement === input) event.preventDefault();
    });
    button.addEventListener('click', () => setVisible(control, input.type === 'password'));
    input.addEventListener('input', () => {
      updatePolicy(input);
      for (const other of fields) {
        if (other.dataset.passwordMatch === input.id) updatePolicy(other);
      }
    });
    updatePolicy(input);
    if (input.form) forms.add(input.form);
    const dialog = input.closest('dialog');
    if (dialog) dialogs.add(dialog);
  }
  for (const form of forms) {
    form.addEventListener('reset', () => {
      hideWithin(form);
      queueMicrotask(() => fields.filter(input => input.form === form).forEach(updatePolicy));
    });
    form.addEventListener('submit', event => {
      let firstInvalid = null;
      for (const input of fields.filter(field => field.form === form)) {
        if (!updatePolicy(input) && !firstInvalid) firstInvalid = input;
      }
      if (firstInvalid) {
        event.preventDefault();
        event.stopImmediatePropagation();
        firstInvalid.reportValidity();
        firstInvalid.focus();
      }
    }, true);
  }
  for (const dialog of dialogs) dialog.addEventListener('close', () => hideWithin(dialog));
  window.addEventListener('pagehide', () => hideWithin(document));
  window.PasswordUI = {hideWithin};
})();
