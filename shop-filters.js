(() => {
  'use strict';
  const controls = document.getElementById('shop-filters');
  const grid = document.getElementById('product-grid');
  const search = document.getElementById('shop-search');
  const categoryControls = document.getElementById('shop-category-filters');
  if (!controls || !grid || !search || !categoryControls) return;
  let buttons = [...categoryControls.querySelectorAll('[data-shop-category]')];
  const count = document.getElementById('shop-result-count');
  const noResults = document.getElementById('shop-no-results');
  const status = document.getElementById('shop-catalog-status');
  const reset = document.getElementById('shop-reset-filters');
  const sort = document.getElementById('shop-sort');
  const wishlistButton = document.getElementById('shop-wishlist-only');
  let category = 'all';
  let wishlistOnly = false;
  try { wishlistOnly = new URL(window.location.href).searchParams.get('wishlist') === '1'; } catch (_) { /* Optional location in embedded views. */ }
  let state = controls.dataset.catalogState || 'loading';

  const normalize = value => String(value ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/\s+/g, ' ').trim();
  const categoryName = card => normalize(card.dataset.category) || 'uncategorized';
  const buttonKey = button => normalize(button.dataset.shopCategory);

  function sortCards() {
    const mode = ['price-asc','price-desc','newest'].includes(sort?.value) ? sort.value : 'newest';
    const cards = [...grid.querySelectorAll('.product[data-product-id]')];
    const originalOrder = new Map(cards.map((card,index) => [card,index]));
    const price = card => {
      const raw = card.dataset.sortPrice ?? card.dataset.price;
      return raw !== undefined && raw !== '' && Number.isFinite(Number(raw)) ? Number(raw) : null;
    };
    cards.sort((left,right) => {
      let difference = 0;
      if (mode === 'newest') {
        difference = String(right.dataset.createdAt || '').localeCompare(String(left.dataset.createdAt || ''))
          || Number(right.dataset.catalogId || 0) - Number(left.dataset.catalogId || 0);
      } else {
        const a = price(left), b = price(right);
        // Products without an available option price stay last in either direction.
        difference = a === null ? (b === null ? 0 : 1) : b === null ? -1
          : mode === 'price-desc' ? b-a : a-b;
      }
      return difference || originalOrder.get(left)-originalOrder.get(right);
    });
    // Leave an unchanged order alone: reconnecting even the same nodes can blur
    // a focused heart. Reordering retains the nodes and restores focus only if
    // the browser dropped that same card's focus to the document body.
    const current = [...grid.querySelectorAll('.product[data-product-id]')];
    const focused = document.activeElement;
    const preserveFocus = focused && grid.contains(focused);
    cards.forEach((card,index) => {
      if (current[index] === card) return;
      grid.insertBefore(card,current[index] || null);
      current.splice(current.indexOf(card),1);
      current.splice(index,0,card);
    });
    if (preserveFocus && focused.isConnected !== false && document.activeElement !== focused
        && (!document.activeElement || document.activeElement === document.body)) {
      focused.focus({preventScroll:true});
    }
  }

  function setCategories(labels) {
    if (!Array.isArray(labels)) return;
    const unique = new Map([['all', 'All']]);
    labels.forEach(label => {
      if (typeof label !== 'string') return;
      const text = label.replace(/\s+/g, ' ').trim() || 'Uncategorized';
      const key = 'category:' + normalize(text);
      if (!unique.has(key)) unique.set(key, text);
    });
    // Keep keyboard focus and selection when the fresh catalog has the same category.
    const focused = document.activeElement && categoryControls.contains(document.activeElement)
      ? buttonKey(document.activeElement.closest('[data-shop-category]') || document.activeElement) : null;
    if (!unique.has(category)) category = 'all';
    const entries = [...unique];
    const unchanged = entries.length === buttons.length && entries.every(([key, text], i) =>
      buttonKey(buttons[i]) === key && buttons[i].textContent === text);
    if (!unchanged) {
      buttons = entries.map(([key, text]) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'shop-category-filter';
        button.dataset.shopCategory = key;
        button.textContent = text;
        button.setAttribute('aria-controls', 'product-grid');
        return button;
      });
      categoryControls.replaceChildren(...buttons);
      if (focused) (buttons.find(button => buttonKey(button) === focused) || buttons[0]).focus();
    }
    refresh();
  }

  function refresh() {
    sortCards();
    const terms = normalize(search.value).split(' ').filter(Boolean);
    let available = 0;
    let visible = 0;
    grid.querySelectorAll('.product[data-product-id]').forEach(card => {
      const savedCategory = categoryName(card);
      const group = 'category:' + savedCategory;
      card.dataset.filterCategory = group;
      const searchable = normalize([
        card.dataset.search, card.dataset.name, card.dataset.description,
        card.dataset.category, card.dataset.productId, savedCategory
      ].join(' '));
      const isAvailable = card.dataset.catalogAvailable !== '0';
      if (isAvailable) ++available;
      const matches = isAvailable && (!wishlistOnly || window.CustomerWishlist?.has(card.dataset.productId))
        && (category === 'all' || category === group)
        && terms.every(term => searchable.includes(term));
      card.hidden = !matches;
      if (matches) ++visible;
    });
    buttons.forEach(button => button.setAttribute('aria-pressed', String(buttonKey(button) === category)));
    count.textContent = `Showing ${visible.toLocaleString('en-US')} of ${available.toLocaleString('en-US')} ${available === 1 ? 'product' : 'products'}`;
    if (wishlistButton) wishlistButton.setAttribute('aria-pressed',String(wishlistOnly));
    reset.hidden = category === 'all' && !search.value && !wishlistOnly && (!sort || sort.value === 'newest');
    noResults.hidden = visible > 0 || state === 'loading' || (state === 'error' && available === 0);
    noResults.textContent = available === 0 && !terms.length && category === 'all'
      ? 'No products are available right now. Please check back soon.'
      : wishlistOnly ? 'No saved products match this view. Use the hearts to save products to your wishlist.'
      : 'No products match these filters. Try another search or category.';
    grid.setAttribute('aria-busy', String(state === 'loading'));
  }

  function setState(nextState, message = '') {
    if (!['loading', 'ready', 'error'].includes(nextState)) return;
    state = nextState;
    controls.dataset.catalogState = state;
    status.hidden = state === 'ready';
    status.textContent = state === 'loading' ? 'Checking the latest prices and availability…'
      : state === 'error' ? (message || 'The catalog could not be refreshed. Please reload to try again.')
      : '';
    refresh();
  }

  search.addEventListener('input', refresh);
  sort?.addEventListener('change',refresh);
  wishlistButton?.addEventListener('click',() => { wishlistOnly = !wishlistOnly; refresh(); });
  categoryControls.addEventListener('click', event => {
    const button = event.target.closest('button[data-shop-category]');
    if (!button || !categoryControls.contains(button)) return;
    category = buttonKey(button);
    refresh();
  });
  reset.addEventListener('click', () => {
    search.value = '';
    category = 'all';
    wishlistOnly = false;
    if (sort) sort.value = 'newest';
    refresh();
    search.focus();
  });
  // Catalog hydration updates the existing cards, then refreshes this view.
  window.ShopFilters = {refresh, setState, setCategories};
  setState(state, state === 'error' ? status.textContent : '');
})();
