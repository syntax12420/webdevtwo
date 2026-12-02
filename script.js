(() => {
  'use strict';
  const GUEST_CART_KEY = 'wbdv_guest_cart_v1';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const body = document.body;
  const authenticated = body?.dataset.authenticated === '1';
  const role = body?.dataset.userRole || 'guest';
  const isCustomerAccount = authenticated && role === 'customer';
  const $ = (id) => document.getElementById(id);
  const pesoFormat = new Intl.NumberFormat('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
    useGrouping: true
  });
  const money = value => '\u20B1' + pesoFormat.format(Number(value ?? 0));
  const optionText = (variant) => String(variant.attributes || variant.label || 'Option').replace(/=/g, ': ').replace(/;\s*/g, ' · ');
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let catalog = new Map();
  let activeItems = [];
  let selectedProduct = null;
  let modalQuantity = 1;
  let productOpener = null;
  let catalogLoaded = false;
  let catalogError = '';
  let cartMutationQueue = Promise.resolve();
  let cartRefreshId = 0;
  let reviewRequestId = 0;

  function getGuestCart() {
    try {
      const parsed = JSON.parse(localStorage.getItem(GUEST_CART_KEY) || '[]');
      return Array.isArray(parsed) ? parsed.filter((x) => x && typeof x.slug === 'string' && Number.isInteger(Number(x.quantity)) && Number(x.quantity) > 0 && Number(x.quantity) <= 99).map((x) => ({slug:x.slug,quantity:Number(x.quantity),variant_id:Number(x.variant_id || 0)})) : [];
    } catch { return []; }
  }
  function saveGuestCart(items) { localStorage.setItem(GUEST_CART_KEY, JSON.stringify(items)); }
  async function apiGet(action, params = {}) {
    const url = new URL('api.php', window.location.href); url.searchParams.set('action', action);
    Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, value));
    const response = await fetch(url, {credentials:'same-origin',headers:{'Accept':'application/json'}});
    const payload = await response.json().catch(() => ({ok:false,error:'Unexpected server response.'}));
    if (!response.ok || !payload.ok) throw new Error(payload.error || 'The request failed.');
    return payload;
  }
  async function apiPost(action, data = {}) {
    const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(data)});
    const payload = await response.json().catch(() => ({ok:false,error:'Unexpected server response.'}));
    if (!response.ok || !payload.ok) throw new Error(payload.error || 'The request failed.');
    return payload;
  }
  function cardsToCatalog() {
    document.querySelectorAll('.product[data-product-id]').forEach((el) => {
      const product = {slug:el.dataset.productId,name:el.dataset.name,description:el.dataset.description,category:el.dataset.category||'Uncategorized',price:Number(el.dataset.price || String(el.querySelector('.product-price')?.textContent || '').replace(/[^0-9.]/g,'')),image_path:el.dataset.image || el.querySelector('img')?.getAttribute('src') || '',stock_qty:Number(el.dataset.stock || 0),available:true,sizes:el.dataset.sizes || 'Standard size'};
      catalog.set(product.slug,product);
    });
  }
  async function loadCatalog() {
    cardsToCatalog();
    window.ShopFilters?.setState('loading');
    try {
      const data = await apiGet('catalog');
      const cardMetadata = new Map(catalog);
      catalog.clear();
      data.products.forEach((p) => { const existing=cardMetadata.get(p.slug)||{}; catalog.set(p.slug,{...existing,...p,price:Number(p.price),stock_qty:Number(p.stock_qty),sizes:existing.sizes||'Standard size'}); });
      catalogLoaded = true;
      catalogError = '';
      clearCartError();
      updateProductCards();
      window.ShopFilters?.setCategories?.(data.categories);
      window.ShopFilters?.setState('ready');
      if ($('productModal')?.classList.contains('show') && productOpener) openProductModal(productOpener);
    } catch (err) {
      catalogError = err.message;
      window.ShopFilters?.setState('error', 'Prices and availability could not be refreshed. Please reload to try again.');
      setError(err.message);
      if ($('productModal')?.classList.contains('show')) updateModalVariant();
    }
    if (isCustomerAccount) await refreshAccountCart(); else renderGuestCart();
    renderCartCount();
  }
  function updateProductCards() {
    document.querySelectorAll('.product[data-product-id]').forEach(card => {
      const product = catalog.get(card.dataset.productId);
      card.dataset.catalogAvailable = product && Number(product.available) === 1 ? '1' : '0';
      if (card.dataset.catalogAvailable === '0') { card.hidden = true; return; }
      card.dataset.name = product.name || '';
      card.dataset.description = product.description || '';
      card.dataset.category = product.category || 'Uncategorized';
      card.dataset.search = [product.name, product.description, product.category, product.slug].join(' ');
      card.dataset.createdAt = product.created_at || card.dataset.createdAt || '';
      card.dataset.catalogId = String(product.id || card.dataset.catalogId || '0');
      const hasVariants = Number(product.has_variants) === 1 || (product.variants || []).length > 0;
      const options = (product.variants || []).filter(v => Number(v.is_available) === 1);
      const prices = options.map(v => Number(v.price));
      card.dataset.sortPrice = hasVariants ? (prices.length ? String(Math.min(...prices)) : '') : String(product.price);
      const price = card.querySelector('.product-price');
      const status = card.querySelector('.stock-label');
      if (price) {
        price.hidden = hasVariants && !prices.length;
        price.textContent = prices.length ? (Math.min(...prices) === Math.max(...prices) ? money(prices[0]) : `${money(Math.min(...prices))} – ${money(Math.max(...prices))}`) : money(product.price);
      }
      if (status) {
        const inStock = hasVariants ? options.some(v => Number(v.stock_qty) > 0) : Number(product.stock_qty) > 0;
        status.textContent = !inStock ? 'Out of stock' : hasVariants ? `${options.length} ${options.length === 1 ? 'option' : 'options'}` : '';
        status.hidden = !status.textContent;
      }
    });
    window.ShopFilters?.refresh();
  }
  async function refreshAccountCart() {
    const requestId = ++cartRefreshId;
    const result = await apiGet('cart');
    if (requestId !== cartRefreshId) return;
    activeItems = result.items.map((item) => resolveCartItem(item));
    renderCart(); renderCartCount();
  }
  function resolveCartItem(item) {
    const product = catalog.get(item.slug);
    let variantId = Number(item.variant_id ?? 0);
    const invalidVariantId = !Number.isSafeInteger(variantId) || variantId < 0;
    if (isCustomerAccount && !variantId && /^[1-9][0-9]*$/.test(String(item.variant_key || '')) && Number.isSafeInteger(Number(item.variant_key))) variantId = Number(item.variant_key);
    const quantity = Number(item.quantity);
    const line = {slug:item.slug,quantity,variant_id:variantId,name:product?.name || item.name || item.slug.replace(/-/g,' '),image_path:product?.image_path || item.image_path || '',variant_label:item.variant_label || '',price:null,stock_qty:0,unavailable:true};
    if (!catalogLoaded) return {...line,unavailable_reason:catalogError || 'Checking product availability…'};
    if (!product || Number(product.available) !== 1 || (isCustomerAccount && Number(item.available) === 0)) return {...line,unavailable_reason:'This product is no longer available. Remove it from your cart.'};
    if (invalidVariantId) return {...line,unavailable_reason:'This option is no longer available. Remove it and choose another option.'};
    const options = product.variants || [];
    const hasVariants = Number(product.has_variants) === 1 || options.length > 0;
    const variant = options.find(v => Number(v.id) === variantId && Number(v.is_available) === 1);
    if ((hasVariants && !variant) || (!hasVariants && variantId)) return {...line,unavailable_reason:'This option is no longer available. Remove it and choose another option.'};
    const stock = Number(isCustomerAccount && item.stock_qty != null ? item.stock_qty : variant ? variant.stock_qty : product.stock_qty);
    const price = Number(isCustomerAccount && item.price != null ? item.price : variant ? variant.price : product.price);
    return {...line,price,stock_qty:stock,variant_label:variant ? (isCustomerAccount && item.variant_label ? item.variant_label : optionText(variant)) : '',unavailable:stock < 1,unavailable_reason:stock < 1 ? 'This item is out of stock. Remove it before checkout.' : quantity > stock ? `Only ${stock} available. Reduce the quantity before checkout.` : ''};
  }
  function hasCartIssues() { return activeItems.some(item => item.unavailable || item.quantity > item.stock_qty); }
  function queueCartMutation(task) {
    const operation = cartMutationQueue.then(task,task);
    cartMutationQueue = operation.catch(() => {});
    return operation;
  }
  function renderGuestCart() {
    activeItems = getGuestCart().map(item => resolveCartItem(item));
    renderCart(); renderCartCount();
  }
  function renderCart() {
    const list = $('cart-items'); const empty = $('empty-cart');
    if (list) {
      list.innerHTML = activeItems.map((item) => `<li class="cart-item${item.unavailable_reason?' cart-item-unavailable':''}"><div class="cart-item-main">${item.image_path?`<img src="${esc(item.image_path)}" alt="">`:''}<div class="cart-item-details"><strong>${esc(item.name)}</strong>${item.variant_label?`<p class="cart-variant-label">${esc(item.variant_label)}</p>`:''}${item.unavailable_reason?`<p class="cart-item-status">${esc(item.unavailable_reason)}</p>`:''}<div class="cart-item-controls"><button type="button" data-cart-action="decrease" data-slug="${esc(item.slug)}" data-variant-id="${Number(item.variant_id||0)}" aria-label="Decrease ${esc(item.name)} quantity" ${item.unavailable&&item.quantity>1?'disabled':''}>−</button><span aria-label="Quantity">${item.quantity}</span><button type="button" data-cart-action="increase" data-slug="${esc(item.slug)}" data-variant-id="${Number(item.variant_id||0)}" aria-label="Increase ${esc(item.name)} quantity" ${item.unavailable||item.quantity>=Math.min(99,item.stock_qty)?'disabled':''}>+</button><button type="button" data-cart-action="remove" data-slug="${esc(item.slug)}" data-variant-id="${Number(item.variant_id||0)}">Remove</button></div></div></div><strong class="cart-line-total">${item.price===null?'Unavailable':money(item.price*item.quantity)}</strong></li>`).join('');
    }
    if (empty) empty.style.display = activeItems.length ? 'none' : 'block';
    const subtotal = activeItems.reduce((sum,item)=>sum + Number(item.price||0)*item.quantity,0);
    if ($('cart-subtotal')) $('cart-subtotal').textContent = activeItems.some(item => item.price === null) ? '—' : money(subtotal);
  }
  function renderCartCount() {
    const count = isCustomerAccount ? activeItems.reduce((s,x)=>s+x.quantity,0) : getGuestCart().reduce((s,x)=>s+x.quantity,0);
    ['cart-count','home-cart-count'].forEach((id)=>{ if ($(id)) $(id).textContent=String(count); });
  }
  function clearCartError() { if ($('cart-error')) $('cart-error').style.display='none'; }
  function clearProductError() { const element=$('modal-product-error'); if(element){element.textContent='';element.hidden=true;} }
  function setError(message) {
    const modalError = $('productModal')?.classList.contains('show') ? $('modal-product-error') : null;
    if (modalError) { modalError.textContent=message;modalError.hidden=false;modalError.scrollIntoView({block:'nearest'});return; }
    const element=$('cart-error'); if (element) { element.textContent=message; element.style.display='block'; } else alert(message);
  }
  async function addToCart(slug, quantity = 1, variantId = 0) {
    if (!catalogLoaded) return setError(catalogError || 'Product options are still loading. Please wait a moment.');
    const product = catalog.get(slug); if (!product) return setError('This product could not be found.');
    const options=(product.variants||[]).filter(v=>Number(v.is_available)===1 && Number(v.stock_qty)>=0);
    const variant=options.find(v=>Number(v.id)===Number(variantId||0));
    if((Number(product.has_variants)===1 || (product.variants||[]).length>0) && !variant) return setError(options.length ? 'Choose an available product option first.' : 'This product currently has no available options.');
    const effectiveStock=variant?Number(variant.stock_qty):Number(product.stock_qty);
    if (effectiveStock < 1) return setError('This product option is currently out of stock.');
    try {
      if (isCustomerAccount) {
        await queueCartMutation(async()=>{await apiPost('cart_add',{slug,quantity,variant_id:variant?Number(variant.id):null});await refreshAccountCart();});
      } else {
        const items=getGuestCart(); const line=items.find(x=>x.slug===slug&&Number(x.variant_id||0)===Number(variant?.id||0)); const total=(line?line.quantity:0)+quantity;
        if(total>effectiveStock||total>99) return setError('The requested quantity exceeds available inventory.');
        if(line)line.quantity=total;else items.push({slug,quantity,variant_id:variant?Number(variant.id):0});
        saveGuestCart(items); renderGuestCart();
      }
      clearCartError(); closeProductModal(); openBag();
    } catch(err) { setError(err.message); }
  }
  function changeCart(slug, action, variantId = 0) { return queueCartMutation(async () => {
    const current=activeItems.find((x)=>x.slug===slug&&Number(x.variant_id||0)===Number(variantId||0)); if(!current)return;
    const next=action==='increase'?current.quantity+1:Math.min(current.quantity-1,current.stock_qty || current.quantity-1);
    try {
      if (action==='remove'||next<1) {
        if(isCustomerAccount) await apiPost('cart_remove',{slug,variant_id:Number(variantId||0)}); else saveGuestCart(getGuestCart().filter((x)=>!(x.slug===slug&&Number(x.variant_id||0)===Number(variantId||0))));
      } else if (isCustomerAccount) {
        if (current.unavailable) throw new Error(current.unavailable_reason);
        await apiPost('cart_update',{slug,quantity:next,variant_id:Number(variantId||0)});
      } else {
        if (current.unavailable) throw new Error(current.unavailable_reason);
        if(next>Math.min(99,current.stock_qty)) throw new Error('The requested quantity exceeds available inventory.');
        saveGuestCart(getGuestCart().map((x)=>x.slug===slug&&Number(x.variant_id||0)===Number(variantId||0)?{...x,quantity:next}:x));
      }
      if(isCustomerAccount) await refreshAccountCart(); else renderGuestCart();
      clearCartError();
    } catch(err) { setError(err.message); }
  }); }
  function openBag() { const el=$('bagSidebar'); if(el) { el.classList.add('active'); if(isCustomerAccount) refreshAccountCart().catch((err)=>setError(err.message)); else renderGuestCart(); } }
  function closeBag() { $('bagSidebar')?.classList.remove('active'); }
  let selectedVariantId = 0;
  function updateModalVariant() {
    if(!selectedProduct)return;
    if (!catalogLoaded) {
      $('modal-product-price').hidden=true;
      $('modal-product-availability').textContent=catalogError?'Options unavailable':'Loading options…';
      $('modal-product-availability').classList.add('unavailable');
      ['modal-add-to-cart','modal-quantity-increase','modal-quantity-decrease'].forEach(id=>$(id).disabled=true);
      if(catalogError)setError(catalogError);
      return;
    }
    const variant=(selectedProduct.variants||[]).find(v=>Number(v.id)===Number(selectedVariantId));
    const base=variant?Number(variant.price):Number(selectedProduct.price);
    const stock=variant?Number(variant.stock_qty):Number(selectedProduct.stock_qty);
    const hasVariants=Number(selectedProduct.has_variants)===1 || (selectedProduct.variants||[]).length>0;
    const canBuy=!selectedProduct.unavailable && stock>0 && (!hasVariants || !!variant);
    $('modal-product-price').textContent=money(base);
    $('modal-product-price').hidden=selectedProduct.unavailable || (hasVariants && !variant);
    $('modal-product-sizes').textContent=selectedProduct.sizes||'Standard size';
    $('modal-variant-select').title=variant?optionText(variant):'';
    $('modal-size-detail').hidden=hasVariants;
    $('modal-product-availability').textContent=selectedProduct.unavailable?'Unavailable':hasVariants && !variant?'No options available':canBuy?'In stock':'Out of stock';
    $('modal-product-availability').classList.toggle('unavailable',!canBuy);
    $('modal-add-to-cart').disabled=!canBuy;
    $('modal-quantity-increase').disabled=!canBuy || modalQuantity>=Math.min(99,stock);
    $('modal-quantity-decrease').disabled=!canBuy || modalQuantity<=1;
    if(stock<1)$('modal-quantity-value').textContent=String(modalQuantity);
  }
  function openProductModal(productElement) {
    productOpener=productElement;
    clearProductError();
    const slug=productElement.dataset.productId; selectedProduct=catalog.get(slug)||{slug,name:productElement.dataset.name,description:productElement.dataset.description,price:Number(productElement.dataset.price),image_path:productElement.dataset.image,sizes:productElement.dataset.sizes,stock_qty:Number(productElement.dataset.stock||0),variants:[],unavailable:catalogLoaded};
    $('modal-product-image').src=selectedProduct.image_path; $('modal-product-image').alt=selectedProduct.name;
    $('modal-product-title').textContent=selectedProduct.name; $('modal-product-description').textContent=selectedProduct.description;
    const options=(selectedProduct.variants||[]).filter(v=>Number(v.is_available)===1);
    const hasVariants=Number(selectedProduct.has_variants)===1 || (selectedProduct.variants||[]).length>0;
    const picker=$('modal-variant-picker'); const select=$('modal-variant-select');
    if(picker&&select){
      if(hasVariants){picker.hidden=false;select.innerHTML=options.length?options.map(v=>`<option value="${Number(v.id)}" ${Number(v.stock_qty)<1?'disabled':''}>${esc(optionText(v))}${Number(v.stock_qty)<1?' (Out of stock)':''}</option>`).join(''):'<option value="">No options are currently available</option>';selectedVariantId=Number(options.find(v=>Number(v.stock_qty)>0)?.id||options[0]?.id||0);select.value=selectedVariantId?String(selectedVariantId):'';select.disabled=!options.length||options.every(v=>Number(v.stock_qty)<1);}
      else{picker.hidden=true;select.innerHTML='';selectedVariantId=0;}
    }
    modalQuantity=1; $('modal-quantity-value').textContent='1';
    $('modal-product-reviews').open=false;
    $('productModal')?.classList.add('show');document.body.classList.add('product-modal-open');
    document.querySelector('.product-modal-content').scrollTop=0;
    updateModalVariant(); loadReviews(slug);
    document.querySelector('.close-product-modal').focus({preventScroll:true});
  }
  function closeProductModal(){ if(!$('productModal')?.classList.contains('show'))return;$('productModal').classList.remove('show');document.body.classList.remove('product-modal-open');reviewRequestId++;(productOpener?.querySelector('.product-open')||productOpener)?.focus({preventScroll:true}); }
  async function loadReviews(slug) {
    const requestId=++reviewRequestId;
    const target=$('modal-review-list'); if(!target)return; target.textContent='Loading reviews…';
    try { const r=await apiGet('reviews',{slug});if(requestId!==reviewRequestId)return;target.innerHTML=r.reviews.length?r.reviews.map((x)=>`<div class="review-item"><strong>${esc(x.full_name)}</strong> <span>${'★'.repeat(Number(x.rating))}${'☆'.repeat(5-Number(x.rating))}</span><p>${esc(x.review_text)}</p><small>${esc(x.created_at)}</small></div>`).join(''):'<p>No reviews yet.</p>'; }
    catch { if(requestId===reviewRequestId)target.textContent='Reviews are temporarily unavailable.'; }
  }
  window.openBag=openBag; window.closeBag=closeBag;
  window.toggleAccountMenu=()=> $('account-menu')?.classList.toggle('show');
  window.toggleHomeAccountMenu=()=> { const menu=$('home-account-menu'); if(!menu)return; const opened=menu.classList.toggle('show'); document.querySelector('[aria-controls="home-account-menu"]')?.setAttribute('aria-expanded',String(opened)); };
  document.addEventListener('click',(event)=>{
    if(event.target.closest('[data-wishlist-slug]'))return;
    const accountDropdown=document.getElementById('home-account-dropdown');
    if(accountDropdown && !accountDropdown.contains(event.target)){
      $('home-account-menu')?.classList.remove('show');
      document.querySelector('[aria-controls="home-account-menu"]')?.setAttribute('aria-expanded','false');
    }
    const action=event.target.closest('[data-cart-action]');
    if(action){event.preventDefault();changeCart(action.dataset.slug,action.dataset.cartAction,Number(action.dataset.variantId||0));return;}
    const product=event.target.closest('.product[data-product-id]'); if(product){openProductModal(product);return;}
    if(event.target.classList.contains('close-product-modal') || event.target.id==='productModal') closeProductModal();
  });
  document.addEventListener('keydown',(event)=>{ if(event.key==='Escape'){closeProductModal();closeBag();} if((event.key==='Enter'||event.key===' ')&&event.target.matches('.product[data-product-id]')){event.preventDefault();openProductModal(event.target);} });
  document.addEventListener('keydown', event => {
    if (event.key !== 'Tab' || !$('productModal')?.classList.contains('show')) return;
    const controls = [...$('productModal').querySelectorAll('button:not(:disabled), select:not(:disabled), summary, [tabindex="0"]')].filter(el => el.getClientRects().length);
    const first = controls[0], last = controls[controls.length - 1];
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
  });
  $('modal-quantity-decrease')?.addEventListener('click',()=>{clearProductError();modalQuantity=Math.max(1,modalQuantity-1);$('modal-quantity-value').textContent=String(modalQuantity);updateModalVariant();});
  $('modal-quantity-increase')?.addEventListener('click',()=>{const variant=(selectedProduct?.variants||[]).find(v=>Number(v.id)===Number(selectedVariantId));const max=variant?Number(variant.stock_qty):Number(selectedProduct?.stock_qty||0);if(modalQuantity<Math.min(99,max)){modalQuantity++;$('modal-quantity-value').textContent=String(modalQuantity);updateModalVariant();}else setError('The requested quantity exceeds available inventory.');});
  $('modal-add-to-cart')?.addEventListener('click',()=>{if(selectedProduct)addToCart(selectedProduct.slug,modalQuantity,selectedVariantId);});
  $('modal-variant-select')?.addEventListener('change',()=>{clearProductError();selectedVariantId=Number($('modal-variant-select').value||0);modalQuantity=1;$('modal-quantity-value').textContent='1';updateModalVariant();});
  $('empty-cart-btn')?.addEventListener('click',async()=>{try{await queueCartMutation(async()=>{if(isCustomerAccount){await apiPost('cart_clear',{});await refreshAccountCart();}else{saveGuestCart([]);renderGuestCart();}clearCartError();});}catch(err){setError(err.message);}});
  $('checkout-button')?.addEventListener('click',()=>{if(hasCartIssues()){setError('Update or remove the unavailable items in your cart before checkout.');return;}window.location.href='checkout.php';});
  loadCatalog().catch((err)=>setError(err.message));
})();
