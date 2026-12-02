'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '..', 'checkout-app.js'), 'utf8');
const formatter = source.match(/\bconst\s+pesoFormat\s*=[\s\S]*?;\s*const\s+money\s*=[\s\S]*?;/)[0];
function actualFunction(name) {
  const start = source.indexOf('  function ' + name + '(');
  if (start < 0) throw new Error('Missing function ' + name);
  const end = source.indexOf('\n  }', start);
  return source.slice(start, end + '\n  }'.length);
}
function setup(method) {
  const nodes = new Proxy({}, {
    get(target, id) {
      if (!target[id]) target[id] = {style:{},value:'guest@example.test',hidden:true,innerHTML:'',textContent:'',children:[],
        appendChild(node){this.children.push(node);node.parentElement=this;return node;}};
      return target[id];
    }
  });
  const context = {
    $: id => nodes[id],
    activeOrder:{order_ref:'TEST-ORDER',payment_method:method,total:'2470.00',
      turnaround_text:'Estimated Turnaround/Delivery Time: 3–5 business days.'},
    esc:value=>String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;'),
    orderTrackUrl:()=> 'track.php?ref=TEST-ORDER',
    orderReceiptUrl:()=> 'receipt.php?ref=TEST-ORDER',
    window:{InlineCard:{clearSensitive(){nodes['card-number'].value='';nodes['card-cvv'].value='';},setSelected(selected){nodes['card-entry'].style.display=selected?'block':'none';}}}
  };
  vm.createContext(context);
  vm.runInContext(formatter + '\n' + actualFunction('showOrderConfirmation')
    + '\n' + actualFunction('showPaymentPanel') + '\n' + actualFunction('showCardResult'), context);
  return {nodes,context};
}
test('saved-order success renders separate complete links with a visible separator', () => {
  const {nodes,context}=setup('cod');
  vm.runInContext("showOrderConfirmation('Your order was received.');",context);
  const html=nodes['checkout-success'].innerHTML;
  assert.match(html, /Track your order<\/a><span[^>]+>\|<\/span><a[^>]+>View \/ Print Receipt<\/a>/);
  assert.match(html, /aria-label="Order actions"/);
  assert.match(html, /receipt\.php\?ref=TEST-ORDER/);
  assert.match(html, /\u20b12,470\.00/);
  assert.equal(nodes['checkout-success'].style.display,'block');
});
test('online order panel shows both actions and unhides their separator', () => {
  const {nodes,context}=setup('card');
  vm.runInContext('showPaymentPanel();',context);
  assert.equal(nodes['track-after-payment'].style.display,'inline-flex');
  assert.equal(nodes['receipt-after-payment'].style.display,'inline-flex');
  assert.equal(nodes['payment-links-separator'].hidden,false);
  assert.equal(nodes['receipt-after-payment'].href,'receipt.php?ref=TEST-ORDER');
  assert.equal(nodes['inline-card-payment-module'].children[0],nodes['card-entry']);
  assert.equal(nodes['card-entry'].style.display,'block','Saved-order retry keeps the card form visible');
  assert.equal(nodes['checkout-form'].style.display,'none');
});

test('approved checkout displays one success notice without auxiliary payment subtext', () => {
  const {nodes,context}=setup('card');
  context.window.WBDV_INLINE_CARD={localTest:true};
  vm.runInContext('showPaymentPanel();',context);
  nodes['card-number'].value='4242 4242 4242 4242';nodes['card-cvv'].value='123';
  vm.runInContext("showCardResult({status:'confirmed',local_test:true,retry:false,message:'Payment approved. Demo mode - no real charge.'})",context);
  assert.equal(nodes['card-checkout-result'].className,'form-success');
  assert.equal(nodes['card-checkout-result'].textContent,'Payment approved! Your order has been placed and is ready for processing.');
  assert.equal(nodes['payment-result-message'].hidden,true);
  assert.equal(nodes['payment-result-message'].textContent,'');
  assert.equal(nodes['payment-note'].textContent,'');
  assert.equal(nodes['payment-note'].hidden,true);
  assert.equal(nodes['card-entry'].style.display,'none');
  assert.equal(nodes['card-number'].value,'');assert.equal(nodes['card-cvv'].value,'');
  assert.equal(nodes['open-card-checkout'].hidden,true);assert.equal(nodes['check-card-status'].hidden,true);
  assert.equal(context.activeOrder.payment_status,'approved');
  assert.equal(nodes['receipt-after-payment'].style.display,'inline-flex');
  assert.equal(nodes['track-after-payment'].style.display,'inline-flex');
});

test('pending or failed card results keep retry controls without a success assertion', () => {
  const {nodes,context}=setup('card');
  vm.runInContext('showPaymentPanel();',context);
  vm.runInContext("showCardResult({status:'pending',retry:true,message:'Please check payment status.'})",context);
  assert.notEqual(nodes['card-checkout-result'].className,'form-success');
  assert.equal(nodes['card-checkout-result'].textContent,'Please check payment status.');
  assert.equal(nodes['payment-result-message'].hidden,false);
  assert.equal(nodes['open-card-checkout'].hidden,false);
  assert.equal(nodes['card-entry'].style.display,'block');
  assert.notEqual(context.activeOrder.payment_status,'approved');
});
