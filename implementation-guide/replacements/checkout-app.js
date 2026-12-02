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
  function togglePayment(){const method=document.querySelector('input[name="payment"]:checked')?.value||'gcash';$('card-entry').style.display=method==='card'?'block':'none';$('gcash-info').style.display=method==='gcash'?'block':'none';}
  function validateCardLocally(){const method=document.querySelector('input[name="payment"]:checked')?.value;if(method!=='card')return true;const name=$('cardholder').value.trim(),number=$('card-number').value.replace(/\s+/g,''),expiry=$('card-expiry').value.trim(),cvv=$('card-cvv').value.trim();let sum=0,doubleDigit=false;for(let i=number.length-1;i>=0;i--){let digit=Number(number[i]);if(doubleDigit){digit*=2;if(digit>9)digit-=9;}sum+=digit;doubleDigit=!doubleDigit;}const validNumber=/^\d{13,19}$/.test(number)&&sum%10===0;const match=expiry.match(/^(0[1-9]|1[0-2])\/(\d{2})$/);let validExpiry=false;if(match){const month=Number(match[1]),year=2000+Number(match[2]),now=new Date();validExpiry=year>now.getFullYear()||(year===now.getFullYear()&&month>=now.getMonth()+1);}if(name.length<2||!validNumber||!validExpiry||!/^[0-9]{3,4}$/.test(cvv)){error('Enter complete card details to validate the form. Do not use a real payment card: this checkout is not connected to a card processor. The details stay in this browser and are not sent or saved.');return false;}return true;}
  function collectFields(){const manual=$('barangay').value==='__other__';return {first_name:$('first-name').value.trim(),last_name:$('last-name').value.trim(),email:$('email').value.trim(),phone:$('phone').value.trim(),address:$('address').value.trim(),barangay:manual?$('barangay-custom').value.trim():$('barangay').value.trim(),barangay_custom:manual,city:$('city').value,zip:$('zip').value.trim(),payment_method:document.querySelector('input[name="payment"]:checked')?.value||'',submission_key:submissionKey,items:items.map(x=>({slug:x.slug,variant_id:x.variant_id||null,quantity:Number(x.quantity)}))};}
  function validForm(){if(hasCartIssues()){error('Update or remove the unavailable items in your cart before placing an order.');return false;}const customValid=window.CheckoutValidation?.validateAll()??true;const nativeValid=$('checkout-form').reportValidity();if(!customValid||!nativeValid)return false;if(!/^09[0-9]{9}$/.test($('phone').value.trim())){error('Enter an 11-digit Philippine mobile number starting with 09.');return false;}if(!/^[0-9]{4}$/.test($('zip').value.trim())){error('Enter a four-digit ZIP code.');return false;}if(!items.length){error('Your cart is empty. Add products before checkout.');return false;}if(!$('terms-checkbox').checked){error('Accept the Terms and Conditions before placing the order.');return false;}const bgData=window.BPT_BARANGAY_DATA;const manual=$('barangay').value==='__other__';const typed=$('barangay-custom').value.trim();const list=Array.isArray(bgData?.cities?.[$('city').value])?bgData.cities[$('city').value]:[];if(!window.BPT_BARANGAY_READY||!bgData?.metadata?.static_data||!list.length||(!manual&&!list.includes($('barangay').value))||(manual&&(typed.length<2||typed.length>120||!/[A-Za-z0-9\u00C0-\u024F]/.test(typed)))){error('Choose a Barangay from the list or enter a valid Barangay name using Other / Enter manually.');return false;}return validateCardLocally();}
  async function submitOrder(event){event.preventDefault();clearError();if(activeOrder){error('An order has already been created for this checkout. Complete the payment review steps or track that order before starting another checkout.');return;}if(!validForm())return;const button=$('place-order-btn');button.disabled=true;button.textContent='Saving Order…';try{const data=await postApi('checkout_create',collectFields());activeOrder=data.order;if(!isAccountCart)localStorage.removeItem(GUEST_KEY);if(activeOrder.payment_method==='cod'){showOrderConfirmation('Your order was received. Payment is set to Cash on Delivery.');}else{showPaymentPanel();}sessionStorage.removeItem('wbdv_checkout_submission_key');}catch(err){error(err.message);window.CheckoutValidation?.showServerErrors(err.fieldErrors);}finally{button.disabled=false;button.textContent='Place Order';}}
  function orderReceiptUrl(){return activeOrder.receipt_url||`receipt.php?ref=${encodeURIComponent(activeOrder.order_ref)}`;}
  function orderTrackUrl(){return `track.php?ref=${encodeURIComponent(activeOrder.order_ref)}&email=${encodeURIComponent(activeOrder.email||$('email').value.trim())}`;}
  function showOrderConfirmation(message){
    $('checkout-success').innerHTML=`<p>${esc(message)} Order <strong>${esc(activeOrder.order_ref)}</strong>.</p><p>Order total: <strong>${esc(money(activeOrder.total))}</strong></p><p class="checkout-turnaround-policy">${esc(activeOrder.turnaround_text||'')}</p><nav class="checkout-confirmation-links" aria-label="Order actions"><a href="${esc(orderTrackUrl())}">Track your order</a><span class="checkout-link-separator" aria-hidden="true">|</span><a href="${esc(orderReceiptUrl())}" target="_blank" rel="noopener">View / Print Receipt</a></nav>`;
    $('checkout-success').style.display='block';$('checkout-form').style.display='none';$('online-payment-panel').style.display='none';$('place-order-btn').style.display='none';
  }
  function showPaymentPanel(){
    $('checkout-form').style.display='none';$('place-order-btn').style.display='none';$('online-payment-panel').style.display='block';
    $('payment-title').textContent=activeOrder.payment_method==='gcash'?'Submit GCash receipt for review':'Card payment review';
    $('payment-order-reference').textContent=`Order reference: ${activeOrder.order_ref}`;
    $('payment-total').textContent=money(activeOrder.total);
    $('payment-turnaround').textContent=activeOrder.turnaround_text||'';
    const qr=$('checkout-gcash-qr');const receipt=$('receipt-form');
    if(activeOrder.payment_method==='gcash'){
      qr.style.display='flex';
      if(window.QRCode){qr.innerHTML='';new QRCode(qr,{text:`ORDER REFERENCE ${activeOrder.order_ref} | TOTAL PHP ${Number(activeOrder.total).toFixed(2)}`,width:180,height:180});}
      receipt.style.display='block';$('payment-note').textContent='This code identifies your order only. It is not a merchant payment QR. Use your independently verified payment method and upload your receipt for staff review.';
    }else{
      qr.style.display='none';receipt.style.display='none';$('payment-note').textContent='This website is not connected to a card processor. No charge was made; the order is saved pending an authorized staff decision. Do not enter real card details.';$('receipt-upload-result').textContent='';
    }
    $('payment-result-message').textContent=activeOrder.payment_method==='gcash'?'The order is saved. Payment remains pending until staff review your receipt.':'The order is saved. Payment remains pending staff review; no external provider has verified or processed payment.';
    $('payment-result-message').className='form-success';
    $('track-after-payment').style.display='inline-flex';$('track-after-payment').href=orderTrackUrl();
    $('receipt-after-payment').style.display='inline-flex';$('receipt-after-payment').href=orderReceiptUrl();
    $('payment-links-separator').hidden=false;
  }
  async function submitReceipt(event){event.preventDefault();const file=$('receipt-file').files?.[0];if(!file){$('receipt-upload-result').textContent='Choose a receipt file first.';return;}if(file.size>5*1024*1024){$('receipt-upload-result').textContent='The receipt must be 5 MB or smaller.';return;}const form=new FormData();form.append('_csrf',csrf);form.append('order_ref',activeOrder.order_ref);form.append('email',$('email').value.trim());form.append('phone',$('phone').value.trim());form.append('receipt',file);const button=$('upload-receipt-btn');button.disabled=true;try{const response=await fetch('payment-receipt.php',{method:'POST',credentials:'same-origin',body:form,headers:{Accept:'application/json'}});const data=await response.json().catch(()=>({ok:false,error:'Unexpected server response.'}));if(!response.ok||!data.ok)throw new Error(data.error||'Receipt upload failed.');$('receipt-upload-result').textContent='';$('receipt-upload-result').className='';button.style.display='none';$('receipt-file').disabled=true;$('payment-result-message').textContent=data.message;}catch(err){$('receipt-upload-result').textContent=err.message;$('receipt-upload-result').className='form-alert';}finally{button.disabled=false;}}
  document.querySelectorAll('input[name="payment"]').forEach(r=>r.addEventListener('change',togglePayment));$('city').addEventListener('change',renderSummary);$('checkout-form').addEventListener('submit',submitOrder);$('receipt-form').addEventListener('submit',submitReceipt);
  $('card-number').addEventListener('input',()=>{$('card-number').value=$('card-number').value.replace(/\D/g,'').slice(0,19).replace(/(.{4})/g,'$1 ').trim();});$('card-expiry').addEventListener('input',()=>{let x=$('card-expiry').value.replace(/\D/g,'').slice(0,4);if(x.length>2)x=x.slice(0,2)+'/'+x.slice(2);$('card-expiry').value=x;});$('card-cvv').addEventListener('input',()=>{$('card-cvv').value=$('card-cvv').value.replace(/\D/g,'').slice(0,4);});
  loadCart().catch(err=>{error(err.message);$('summary-items').innerHTML='<p>Cart loading failed.</p>';});togglePayment();
})();
