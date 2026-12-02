(() => {
  'use strict';
  const controls = document.getElementById('shop-filters');
  const grid = document.getElementById('product-grid');
  const search = document.getElementById('shop-search');
  if (!controls || !grid || !search) return;
  const buttons = [...controls.querySelectorAll('[data-shop-category]')];
  const count = document.getElementById('shop-result-count');
  const noResults = document.getElementById('shop-no-results');
  const status = document.getElementById('shop-catalog-status');
  const reset = document.getElementById('shop-reset-filters');
  let category = 'all';
  let state = controls.dataset.catalogState || 'loading';

  const normalize = value => String(value ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/\s+/g, ' ').trim();
  const classify = card => {
    // Use a meaningful saved category first; legacy Uncategorized rows fall back
    // to their existing name/slug without rewriting product records.
    const savedCategory = normalize(card.dataset.category);
    if (savedCategory.includes('mattress')) return 'mattresses';
    if (savedCategory.includes('pillow')) return 'pillows';
    const identity = normalize(`${card.dataset.name || ''} ${card.dataset.productId || ''}`);
    if (identity.includes('mattress')) return 'mattresses';
    if (identity.includes('pillow')) return 'pillows';
    return 'other';
  };

  function refresh() {
    const terms = normalize(search.value).split(' ').filter(Boolean);
    let available = 0;
    let visible = 0;
    grid.querySelectorAll('.product[data-product-id]').forEach(card => {
      const group = classify(card);
      card.dataset.filterCategory = group;
      const searchable = normalize([
        card.dataset.search, card.dataset.name, card.dataset.description,
        card.dataset.category, card.dataset.productId, group
      ].join(' '));
      const isAvailable = card.dataset.catalogAvailable !== '0';
      if (isAvailable) ++available;
      const matches = isAvailable && (category === 'all' || category === group)
        && terms.every(term => searchable.includes(term));
      card.hidden = !matches;
      if (matches) ++visible;
    });
    buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.shopCategory === category)));
    count.textContent = `Showing ${visible.toLocaleString('en-US')} of ${available.toLocaleString('en-US')} ${available === 1 ? 'product' : 'products'}`;
    reset.hidden = category === 'all' && !search.value;
    noResults.hidden = visible > 0 || state === 'loading' || (state === 'error' && available === 0);
    noResults.textContent = available === 0 && !terms.length && category === 'all'
      ? 'No products are available right now. Please check back soon.'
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
  buttons.forEach(button => button.addEventListener('click', () => {
    category = button.dataset.shopCategory;
    refresh();
  }));
  reset.addEventListener('click', () => {
    search.value = '';
    category = 'all';
    refresh();
    search.focus();
  });
  // Catalog hydration updates the existing cards, then refreshes this view.
  window.ShopFilters = {refresh, setState};
  setState(state, state === 'error' ? status.textContent : '');
})();
