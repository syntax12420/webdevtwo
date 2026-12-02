(() => {
  'use strict';
  const namePattern = /^\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*$/u;
  const permittedCharacter = /^[\p{L}\p{M} \x27\u2019-]$/u;
  const attach = () => {
    document.querySelectorAll('input[data-person-name]').forEach(input => {
      if (input.dataset.personNameBound === '1') return;
      input.dataset.personNameBound = '1';
      const output = document.getElementById(`${input.id}-error`);
      const maximum = input.maxLength > 0 ? Math.min(160, input.maxLength) : 160;
      const minimum = input.minLength > 0 ? input.minLength : 1;
      let composing = false, touched = false, notice = '', timer = null;
      const validate = (display = false) => {
        const value = input.value.trim();
        const length = [...value].length;
        const message = !value ? 'Enter your name.'
          : !namePattern.test(value) ? 'Use letters, spaces, apostrophes and hyphens.'
          : length < minimum || length > maximum ? `Use ${minimum} to ${maximum} characters.` : '';
        input.setCustomValidity(message);
        if (display || touched) {
          input.setAttribute('aria-invalid', message ? 'true' : 'false');
          if (output) {
            output.textContent = [message, notice].filter(Boolean).join(' ');
            output.hidden = !output.textContent;
          }
        }
        return !message;
      };
      const notify = () => {
        notice = 'Unsupported or extra characters were blocked or removed. Use letters, spaces, apostrophes and hyphens.';
        if (timer !== null) clearTimeout(timer);
        timer = setTimeout(() => { notice = ''; timer = null; validate(true); }, 3000);
      };
      const filtered = (text, limit = maximum) => {
        let result = '', full = false;
        for (const character of text) {
          if (!permittedCharacter.test(character)) continue;
          if (full || result.length + character.length > limit) { full = true; continue; }
          result += character;
        }
        return result;
      };
      const edit = () => {
        touched = true;
        const original = input.value, clean = filtered(original);
        if (original !== clean) {
          const start = input.selectionStart, end = input.selectionEnd, direction = input.selectionDirection;
          input.value = clean;
          if (typeof start === 'number' && typeof end === 'number') {
            input.setSelectionRange(filtered(original.slice(0, start)).length, filtered(original.slice(0, end)).length, direction || 'none');
          }
          notify();
        }
        validate(true);
      };
      const insert = (event, text) => {
        if (composing || event.isComposing || !event.cancelable || typeof text !== 'string' || !text) return;
        const start = input.selectionStart, end = input.selectionEnd;
        if (typeof start !== 'number' || typeof end !== 'number') return;
        const clean = filtered(text, Math.max(0, maximum - (input.value.length - (end - start))));
        if (clean === text) return;
        event.preventDefault();
        notify();
        if (clean) {
          input.setRangeText(clean, start, end, 'end');
          input.dispatchEvent(new Event('input', {bubbles: true}));
        } else validate(true);
      };
      input.addEventListener('beforeinput', event => {
        if (/composition/i.test(event.inputType || '') || !(event.inputType || '').startsWith('insert')) return;
        insert(event, typeof event.data === 'string' ? event.data : event.dataTransfer?.getData('text/plain'));
      });
      input.addEventListener('paste', event => insert(event, event.clipboardData?.getData('text/plain')));
      input.addEventListener('compositionstart', () => { composing = true; });
      input.addEventListener('compositionend', () => { composing = false; edit(); });
      input.addEventListener('input', event => { if (!composing && !event.isComposing) edit(); });
      input.addEventListener('blur', () => {
        if (composing) return;
        edit();
        input.value = input.value.trim();
        validate(true);
      });
      input.addEventListener('invalid', () => { if (!composing) { touched = true; validate(true); } });
      input.form?.addEventListener('submit', event => {
        if (composing) { event.preventDefault(); return; }
        edit();
        input.value = input.value.trim();
        if (!validate(true)) { event.preventDefault(); input.reportValidity(); }
      }, true);
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', attach, {once: true});
  else attach();
})();
