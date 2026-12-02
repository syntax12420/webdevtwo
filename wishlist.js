/* Account wishlists use the server; guest lists remain in this browser only. */
(() => {
  'use strict';
  const buttons = [...document.querySelectorAll('[data-wishlist-slug]')];
  if (!buttons.length && !document.getElementById('shop-wishlist-only')) return;
  const GUEST_KEY = 'wbdv_guest_wishlist_v1';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const customer = document.body.dataset.authenticated === '1' && document.body.dataset.userRole === 'customer';
  const guest = !customer && (!document.body.dataset.userRole || document.body.dataset.userRole === 'guest');
  const status = document.getElementById('wishlist-status');
  const pending = new Set();
  let saved = new Set();
  let ready = false;
  let mutationQueue = Promise.resolve();
  const validSlug = value => typeof value === 'string' && /^[a-z0-9-]{3,100}$/.test(value);
  function readGuest() {
    try {
      const value = JSON.parse(localStorage.getItem(GUEST_KEY) || '[]');
      return new Set(Array.isArray(value) ? value.filter(validSlug) : []);
    } catch (_) { return new Set(); }
  }
  function announce(message) { if (status) status.textContent = message; }
  function render() {
    buttons.forEach(button => {
      const selected = saved.has(button.dataset.wishlistSlug);
      const name = button.dataset.wishlistName || 'product';
      button.setAttribute('aria-pressed',String(selected));
      button.setAttribute('aria-label',(selected ? 'Remove ' : 'Save ') + name + (selected ? ' from wishlist' : ' to wishlist'));
      button.title = pending.has(button.dataset.wishlistSlug) ? 'Updating wishlist…'
        : !guest && !customer ? 'Sign in as a customer to use a wishlist'
        : !ready ? 'Loading wishlist' : selected ? 'Remove from wishlist' : 'Save to wishlist';
      // Keep a keyboard-focused heart in place while the guarded request runs.
      button.disabled = !ready || (!guest && !customer);
      button.setAttribute('aria-disabled',String(button.disabled || pending.has(button.dataset.wishlistSlug)));
      button.setAttribute('aria-busy',String(pending.has(button.dataset.wishlistSlug)));
    });
    document.querySelectorAll('[data-wishlist-count]').forEach(node => { node.textContent = saved.size.toLocaleString('en-US'); });
    window.ShopFilters?.refresh();
  }
  async function request(method='GET',data=null) {
    const response = await fetch('wishlist-api.php',{
      method,credentials:'same-origin',headers:{'Accept':'application/json',...(method==='POST'?{'Content-Type':'application/json','X-CSRF-Token':csrf}:{})},
      ...(method==='POST'?{body:JSON.stringify(data)}:{})
    });
    const payload = await response.json().catch(() => ({ok:false,error:'Unexpected wishlist response.'}));
    if (!response.ok || !payload.ok || payload.mode !== 'account' || !Array.isArray(payload.slugs)) {
      throw new Error(payload.error || 'Your wishlist could not be updated. Please reload and try again.');
    }
    return new Set(payload.slugs.filter(validSlug));
  }
  async function change(button) {
    const slug = button.dataset.wishlistSlug;
    if (!ready || pending.has(slug) || !validSlug(slug) || (!guest && !customer)) return;
    const desired = !saved.has(slug);
    pending.add(slug);render();
    const operation = mutationQueue.then(async () => {
      if (customer) {
        saved = await request('POST',{slug,saved:desired});
      } else {
        const next = readGuest();
        if (desired) next.add(slug); else next.delete(slug);
        // A blocked/full storage write is shown as an error, never as a saved success.
        localStorage.setItem(GUEST_KEY,JSON.stringify([...next]));
        saved = next;
      }
      announce((desired ? 'Saved to your wishlist.' : 'Removed from your wishlist.') + (guest ? ' Your guest wishlist stays in this browser.' : ''));
    });
    mutationQueue = operation.catch(() => {});
    try { await operation; }
    catch (error) { announce(error.message || 'Your wishlist could not be saved. Please try again.'); }
    finally { pending.delete(slug);render(); }
  }
  // Capture prevents a heart click/keyboard activation from opening a product card/link.
  document.addEventListener('click',event => {
    const button = event.target.closest?.('[data-wishlist-slug]');
    if (!button) return;
    event.preventDefault();event.stopPropagation();
    change(button);
  },true);
  window.addEventListener('storage',event => {
    if (guest && (event.key === GUEST_KEY || event.key === null)) { saved=readGuest();render(); }
  });
  window.CustomerWishlist = {has:slug => saved.has(slug),isReady:() => ready};
  render();
  if (guest) { saved=readGuest();ready=true;render(); }
  else if (customer) {
    announce('Loading your wishlist…');
    request().then(slugs => { saved=slugs;ready=true;announce('');render(); })
      .catch(error => { announce(error.message);render(); });
  }
})();
