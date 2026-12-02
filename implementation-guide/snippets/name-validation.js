/* Copy to name-validation.js at the project root and load using a defer script. */
(() => {
  'use strict';
  const pattern = String.raw`\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)*`;
  const personName = new RegExp(`^(?:${pattern})$`, 'u');

  const attach = () => {
    for (const id of ['first-name', 'last-name', 'full_name']) {
      const input = document.getElementById(id);
      if (!(input instanceof HTMLInputElement) || input.dataset.nameValidation === 'on') continue;
      input.dataset.nameValidation = 'on';
      input.pattern = pattern;
      input.title = 'Use letters and spaces only.';
      const validate = () => {
        const value = input.value.trim();
        input.setCustomValidity(value && !personName.test(value)
          ? 'Use letters and spaces only. Numbers and symbols are not allowed.'
          : '');
      };
      input.addEventListener('input', validate);
      input.addEventListener('change', validate);
      validate();
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', attach, {once: true});
  } else {
    attach();
  }
})();
