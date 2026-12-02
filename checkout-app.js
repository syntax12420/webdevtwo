(() => {
  'use strict';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const isAccountCart = document.body.dataset.authenticated === '1' && document.body.dataset.userRole === 'customer';
  const $ = (id) => document.getElementById(id);
  const GUEST_KEY = 'wbdv_guest_cart_v1';
  const pesoFormat = new Intl.NumberFormat('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
    useGrouping: true
  });
  const money = value => '\u20B1' + pesoFormat.format(Number(value ?? 0));
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const variantText = (variant) => String(variant.attributes || variant.label || '').replace(/=/g, ': ').replace(/;\s*/g, ' · ');
  let items = [], catalog = new Map(), activeOrder = null;
  let submissionKey = sessionStorage.getItem('wbdv_checkout_submission_key');
  if (!submissionKey) { submissionKey = Array.from(crypto.getRandomValues(new Uint8Array(24))).map(x => x.toString(16).padStart(2,'0')).join(''); sessionStorage.setItem('wbdv_checkout_submission_key', submissionKey); }
  function error(message) { $('checkout-error').textContent = message; $('checkout-error').style.display = 'block'; $('checkout-success').style.display = 'none'; }
  function clearError() { $('checkout-error').style.display = 'none'; }
  async function getApi(action) { const r=await fetch(`api.php?action=${encodeURIComponent(action)}`,{credentials:'same-origin',headers:{Accept:'application/json'}}); const d=await r.json().catch(()=>({ok:false,error:'Unexpected server response.'})); if(!r.ok||!d.ok)throw new Error(d.error||'Could not load your cart.'); return d; }
  async function postApi(action,payload) {
    const r=await fetch(`api.php?action=${encodeURIComponent(action)}`,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-Token':csrf},body:JSON.stringify(payload)});
    const d=await r.json().catch(()=>({ok:false,error:'Unexpected server response.'}));
    if(!r.ok||!d.ok){const failure=new Error(d.error||'Request failed.');failure.fieldErrors=d.field_errors;throw failure;}
    return d;
  }
  function guestCart() { try { const parsed=JSON.parse(localStorage.getItem(GUEST_KEY)||'[]'); return Array.isArray(parsed)?parsed.filter(x=>x&&typeof x.slug==='string'&&Number.isInteger(Number(x.quantity))&&Number(x.quantity)>0&&Number(x.quantity)<=99):[]; } catch { return []; } }
  function resolveCheckoutItem(item) {
    const product=catalog.get(item.slug);
    let variantId=Number(item.variant_id??0);
    const invalidVariantId=!Number.isSafeInteger(variantId)||variantId<0;
    if(isAccountCart&&!variantId&&/^[1-9][0-9]*$/.test(String(item.variant_key||''))&&Number.isSafeInteger(Number(item.variant_key)))variantId=Number(item.variant_key);
    const quantity=Number(item.quantity);
    const line={...item,slug:item.slug,quantity,variant_id:variantId||null,name:product?.name||item.name||item.slug.replace(/-/g,' '),variant_label:item.variant_label||'',price:null,stock_qty:0,unavailable:true};
    if(!product||Number(product.available)!==1||(isAccountCart&&Number(item.available)===0))return {...line,unavailable_reason:'This product is no longer available.'};
    if(invalidVariantId)return {...line,unavailable_reason:'Your selected option is no longer available. Choose another option.'};
    const options=product.variants||[];
    const hasVariants=Number(product.has_variants)===1||options.length>0;
    const variant=options.find(v=>Number(v.id)===variantId&&Number(v.is_available)===1);
    if((hasVariants&&!variant)||(!hasVariants&&variantId))return {...line,unavailable_reason:'Your selected option is no longer available. Choose another option.'};
    const stock=Number(isAccountCart&&item.stock_qty!=null?item.stock_qty:variant?variant.stock_qty:product.stock_qty);
    const price=Number(isAccountCart&&item.price!=null?item.price:variant?variant.price:product.price);
    return {...line,price,stock_qty:stock,variant_label:variant?(isAccountCart&&item.variant_label?item.variant_label:variantText(variant)):'',unavailable:stock<1,unavailable_reason:stock<1?'This item is out of stock.':quantity>stock?`Only ${stock} available. Reduce the quantity.`:''};
  }
  function hasCartIssues(){return items.some(item=>item.unavailable||item.quantity>item.stock_qty);}
  async function loadCart() {
    const api=await getApi('catalog'); api.products.forEach(p=>catalog.set(p.slug,{...p,price:Number(p.price),stock_qty:Number(p.stock_qty),variants:p.variants||[]}));
    if(isAccountCart){const c=await getApi('cart');items=c.items.map(resolveCheckoutItem);}
    else items=guestCart().map(resolveCheckoutItem);
    renderSummary();
    if(hasCartIssues())error('Update or remove the unavailable items in your cart before placing an order.');
  }
  function subtotal(){return items.reduce((s,x)=>s+Number(x.price)*Number(x.quantity),0);}
  function getShipping(){return Number(window.METRO_MANILA_SHIPPING_RATES[$('city').value]||0);}
  function renderSummary(){
    const box=$('summary-items');
    box.innerHTML=items.map(x=>`<div class="summary-item${x.unavailable_reason?' summary-item-unavailable':''}"><div class="summary-item-details"><span class="summary-item-name">${esc(x.name)}</span>${x.variant_label?`<small class="summary-item-variant">${esc(x.variant_label)}</small>`:''}<small class="summary-item-quantity">Qty: ${x.quantity}</small>${x.unavailable_reason?`<small class="summary-item-status">${esc(x.unavailable_reason)} <a href="shop.php">Update cart</a></small>`:''}</div><strong class="summary-item-price">${x.price===null?'Unavailable':money(x.price*x.quantity)}</strong></div>`).join('');
    if(!items.length)box.innerHTML='<p>Your cart is empty. <a href="shop.php">Return to the shop</a>.</p>';
    const city=$('city').value;
    $('summary-city').textContent=city||'Not selected';
    const unknownPrices=items.some(x=>x.price===null);
    $('summary-subtotal').textContent=unknownPrices?'—':money(subtotal());
    $('summary-shipping').textContent=money(city?getShipping():0);
    $('summary-total').textContent=unknownPrices?'—':money(subtotal()+(city?getShipping():0));
    $('shipping-note').textContent=city?'':'Select your Metro Manila city to calculate shipping.';
    $('shipping-note').hidden=!!city;
    $('cart-status-note').textContent='';
    $('cart-status-note').hidden=true;
  }
  function togglePayment(){
    const method=document.querySelector('input[name="payment"]:checked')?.value||'gcash';
    $('card-entry').style.display=method==='card'?'block':'none';
    window.InlineCard?.setSelected(method==='card');
    $('gcash-info').style.display=method==='gcash'?'block':'none';
    const policy=$('checkout-turnaround');
    if(policy)policy.textContent=method==='cod'?policy.dataset.cod:policy.dataset.online;
  }

  function collectFields(){const manual=$('barangay').value==='__other__';return {first_name:$('first-name').value.trim(),last_name:$('last-name').value.trim(),email:$('email').value.trim(),phone:$('phone').value.trim(),address:$('address').value.trim(),barangay:manual?$('barangay-custom').value.trim():$('barangay').value.trim(),barangay_custom:manual,city:$('city').value,zip:$('zip').value.trim(),payment_method:document.querySelector('input[name="payment"]:checked')?.value||'',submission_key:submissionKey,items:items.map(x=>({slug:x.slug,variant_id:x.variant_id||null,quantity:Number(x.quantity)}))};}
  function validForm(){
    const isCard=document.querySelector('input[name="payment"]:checked')?.value==='card';
    if(isCard&&window.WBDV_CARD_PAYMENTS_ENABLED!==true){error('Card processing needs the store payment configuration. Choose GCash or Cash on Delivery, or contact the store.');return false;}
    const cardValid=!isCard||(window.InlineCard?.validate()??false);
    if(!cardValid)return false;
    if(hasCartIssues()){error('Update or remove the unavailable items in your cart before placing an order.');return false;}
    const customValid=window.CheckoutValidation?.validateAll()??true;
    const nativeValid=$('checkout-form').reportValidity();
    if(!customValid||!nativeValid)return false;
    if(!/^09[0-9]{9}$/.test($('phone').value.trim())){error('Enter an 11-digit Philippine mobile number starting with 09.');return false;}
    if(!/^[0-9]{4}$/.test($('zip').value.trim())){error('Enter a four-digit ZIP code.');return false;}
    if(!items.length){error('Your cart is empty. Add products before checkout.');return false;}
    if(!$('terms-checkbox').checked){error('Accept the Terms and Conditions before placing the order.');return false;}
    const bgData=window.BPT_BARANGAY_DATA;
    const manual=$('barangay').value==='__other__';
    const typed=$('barangay-custom').value.trim();
    const list=Array.isArray(bgData?.cities?.[$('city').value])?bgData.cities[$('city').value]:[];
    const manualValid=[...typed].length<=120&&/^[\p{L}\p{M}\p{N} ,.\-\/]+$/u.test(typed)&&/[\p{L}\p{N}]/u.test(typed);
    if(!window.BPT_BARANGAY_READY||!bgData?.metadata?.static_data||!list.length||(!manual&&!list.includes($('barangay').value))||(manual&&!manualValid)){
      error('Choose a listed Barangay or enter a name using letters, numbers, spaces, commas, periods, hyphens and slashes.');return false;
    }
    return true;
  }
  async function submitOrder(event){
    event.preventDefault();clearError();
    if(activeOrder){error('An order has already been created for this checkout. Complete payment or track that order before starting another checkout.');return;}
    if(!validForm())return;
    const button=$('place-order-btn');button.disabled=true;button.textContent='Saving Order...';
    try{
      const data=await postApi('checkout_create',collectFields());activeOrder=data.order;
      if(!isAccountCart)localStorage.removeItem(GUEST_KEY);
      sessionStorage.removeItem('wbdv_checkout_submission_key');
      if(activeOrder.payment_method==='cod')showOrderConfirmation('Your order was received. Payment is set to Cash on Delivery.');
      else{showPaymentPanel();if(activeOrder.payment_method==='card')await openCardCheckout();}
    }catch(err){error(err.message);window.CheckoutValidation?.showServerErrors(err.fieldErrors);}
    finally{button.disabled=false;button.textContent='Place Order';}
  }
  function orderReceiptUrl(){return activeOrder.receipt_url||`receipt.php?ref=${encodeURIComponent(activeOrder.order_ref)}`;}
  function orderTrackUrl(){return `track.php?ref=${encodeURIComponent(activeOrder.order_ref)}&email=${encodeURIComponent(activeOrder.email||$('email').value.trim())}`;}
  function showOrderConfirmation(message){
    $('checkout-success').innerHTML=`<p>${esc(message)} Order <strong>${esc(activeOrder.order_ref)}</strong>.</p><p>Order total: <strong>${esc(money(activeOrder.total))}</strong></p><p class="checkout-turnaround-policy">${esc(activeOrder.turnaround_text||'')}</p><nav class="checkout-confirmation-links" aria-label="Order actions"><a href="${esc(orderTrackUrl())}">Track your order</a><span class="checkout-link-separator" aria-hidden="true">|</span><a href="${esc(orderReceiptUrl())}" target="_blank" rel="noopener">View / Print Receipt</a></nav>`;
    $('checkout-success').style.display='block';$('checkout-form').style.display='none';$('online-payment-panel').style.display='none';$('place-order-btn').style.display='none';
  }
  function showPaymentPanel(){
    $('checkout-form').style.display='none';$('place-order-btn').style.display='none';$('online-payment-panel').style.display='block';
    const isCard=activeOrder.payment_method==='card';
    if(isCard){$('inline-card-payment-module').appendChild($('card-entry'));window.InlineCard?.setSelected(true);}
    $('payment-title').textContent=isCard?'Card Payment':'Submit GCash receipt for review';
    $('payment-order-reference').textContent=`Order reference: ${activeOrder.order_ref}`;
    $('payment-total').textContent=money(activeOrder.total);
    $('payment-turnaround').textContent=activeOrder.turnaround_text||'';
    const qr=$('checkout-gcash-qr');const receipt=$('receipt-form');
    const cardButton=$('open-card-checkout');
    cardButton.textContent='Complete payment';
    cardButton.hidden=!isCard;
    $('check-card-status').hidden=!isCard;
    cardButton.disabled=window.WBDV_CARD_PAYMENTS_ENABLED!==true||!['pending','awaiting_verification'].includes(activeOrder.payment_status||'pending');
    $('card-checkout-result').textContent='';
    if(!isCard){
      qr.style.display='flex';
      if(window.QRCode){qr.innerHTML='';new QRCode(qr,{text:`ORDER REFERENCE ${activeOrder.order_ref} | TOTAL PHP ${Number(activeOrder.total).toFixed(2)}`,width:180,height:180});}
      receipt.style.display='block';$('payment-note').textContent='This code identifies your order only. It is not a merchant payment QR. Use your independently verified payment method and upload your receipt for staff review.';
    }else{
      qr.style.display='none';receipt.style.display='none';$('receipt-upload-result').textContent='';
      $('payment-note').textContent=window.WBDV_INLINE_CARD?.localTest===true
        ? ''
        : window.WBDV_CARD_PAYMENTS_ENABLED===true
        ? 'Your order is saved. Submit your card payment below; your bank may ask you to complete a verification step.'
        : 'Card checkout is currently unavailable. Your saved order remains available through tracking and its receipt.';
    }
    $('payment-note').hidden=$('payment-note').textContent==='';
    $('payment-result-message').textContent=isCard
      ? `Order saved. Payment status: ${String(activeOrder.payment_status||'pending').replaceAll('_',' ')}.`
      : 'The order is saved. Payment remains pending until staff review your receipt.';
    $('payment-result-message').hidden=false;
    $('payment-result-message').className='form-success';
    $('track-after-payment').style.display='inline-flex';$('track-after-payment').href=orderTrackUrl();
    $('receipt-after-payment').style.display='inline-flex';$('receipt-after-payment').href=orderReceiptUrl();
    $('payment-links-separator').hidden=false;
  }
  function showCardResult(outcome){
    const result=$('card-checkout-result');
    result.textContent=outcome.message;
    result.className=outcome.status==='confirmed'?'form-success':'';
    $('open-card-checkout').disabled=!outcome.retry;
    if(outcome.status==='confirmed'){
      activeOrder.payment_status='approved';
      if(outcome.local_test===true){
        result.textContent='Payment approved! Your order has been placed and is ready for processing.';
      }
      $('payment-note').textContent='';
      $('payment-note').hidden=true;
      $('payment-result-message').textContent='';
      $('payment-result-message').hidden=true;
      window.InlineCard?.clearSensitive();
      window.InlineCard?.setSelected(false);
      $('open-card-checkout').hidden=true;
      $('check-card-status').hidden=true;
      $('check-card-status').disabled=true;
    }
  }
  async function openCardCheckout(){
    if(!activeOrder||activeOrder.payment_method!=='card')return;
    const button=$('open-card-checkout'),result=$('card-checkout-result'),statusButton=$('check-card-status');
    if(window.WBDV_CARD_PAYMENTS_ENABLED!==true){result.textContent='Card processing needs the store payment configuration. Contact support about this saved order.';button.disabled=true;return;}
    if(!['pending','awaiting_verification'].includes(activeOrder.payment_status||'pending')){result.textContent='This order is not awaiting card payment. View its receipt for the saved payment status.';button.disabled=true;return;}
    button.disabled=true;statusButton.disabled=true;button.textContent='Processing card...';result.textContent='';result.className='';
    let retry=true;
    try{
      if(typeof window.InlineCard?.start!=='function')throw new Error('The card form could not load. Refresh the page or try again.');
      const outcome=await window.InlineCard.start(activeOrder,{email:activeOrder.email||$('email').value.trim(),phone:activeOrder.phone||$('phone').value.trim()});
      retry=outcome.retry===true;
      showCardResult(outcome);
    }catch(err){result.textContent=err.message||'Could not process this card. Your order is saved; check payment status before retrying.';result.className='form-alert';}
    finally{button.disabled=!retry;statusButton.disabled=activeOrder.payment_status==='approved';button.textContent='Complete payment';}
  }
  async function checkCardStatus(){
    if(!activeOrder||activeOrder.payment_method!=='card')return;
    const button=$('check-card-status'),payButton=$('open-card-checkout'),result=$('card-checkout-result');
    button.disabled=true;payButton.disabled=true;button.textContent='Checking payment...';
    try{
      if(typeof window.InlineCard?.checkStatus!=='function')throw new Error('The card form could not load. Refresh the page.');
      const outcome=await window.InlineCard.checkStatus(activeOrder);
      showCardResult(outcome);
    }catch(err){result.textContent=err.message||'Payment status is temporarily unavailable. Check the saved receipt before retrying.';result.className='form-alert';}
    finally{button.disabled=activeOrder.payment_status==='approved';button.textContent='Check payment status';}
  }
  async function submitReceipt(event){event.preventDefault();const file=$('receipt-file').files?.[0];if(!file){$('receipt-upload-result').textContent='Choose a receipt file first.';return;}if(file.size>5*1024*1024){$('receipt-upload-result').textContent='The receipt must be 5 MB or smaller.';return;}const form=new FormData();form.append('_csrf',csrf);form.append('order_ref',activeOrder.order_ref);form.append('email',$('email').value.trim());form.append('phone',$('phone').value.trim());form.append('receipt',file);const button=$('upload-receipt-btn');button.disabled=true;try{const response=await fetch('payment-receipt.php',{method:'POST',credentials:'same-origin',body:form,headers:{Accept:'application/json'}});const data=await response.json().catch(()=>({ok:false,error:'Unexpected server response.'}));if(!response.ok||!data.ok)throw new Error(data.error||'Receipt upload failed.');$('receipt-upload-result').textContent='';$('receipt-upload-result').className='';button.style.display='none';$('receipt-file').disabled=true;$('payment-result-message').textContent=data.message;}catch(err){$('receipt-upload-result').textContent=err.message;$('receipt-upload-result').className='form-alert';}finally{button.disabled=false;}}
  document.querySelectorAll('input[name="payment"]').forEach(r=>r.addEventListener('change',togglePayment));$('city').addEventListener('change',renderSummary);$('checkout-form').addEventListener('submit',submitOrder);$('receipt-form').addEventListener('submit',submitReceipt);
  $('open-card-checkout')?.addEventListener('click',openCardCheckout);
  $('check-card-status')?.addEventListener('click',checkCardStatus);
  loadCart().catch(err=>{error(err.message);$('summary-items').innerHTML='<p>Cart loading failed.</p>';});togglePayment();
})();
