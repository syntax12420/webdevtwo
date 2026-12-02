/* Native POST/redirect remains usable without JavaScript; PHP prevents replay. */
(() => {
  'use strict';
  document.querySelectorAll('form[data-quick-reorder]').forEach(form => {
    const button=form.querySelector('button[type="submit"]');
    if(!button)return;
    const label=button.textContent;
    form.addEventListener('submit',()=>{
      button.disabled=true;button.setAttribute('aria-busy','true');button.textContent='Adding to cart…';
    });
    window.addEventListener('pageshow',()=>{
      button.disabled=false;button.removeAttribute('aria-busy');button.textContent=label;
    });
  });
})();
