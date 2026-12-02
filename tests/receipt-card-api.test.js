'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'..','receipt.php'),'utf8');
const start=source.indexOf('(() => {\n  const order=');
const end=source.indexOf('\n})();',start);
assert.ok(start>=0&&end>start);
const script=source.slice(start,end+7).replace(/const order=<\?=[\s\S]*?\?>;/,"const order={order_ref:'OWNED-SAVED-ORDER'};");
function setup({mode='api',enabled=true,outcome={status:'pending',retry:true,message:'Payment pending.'},failure=false}={}){
  const calls=[],redirects=[],nodes={};
  for(const id of ['receipt-inline-card-form','receipt-pay-card','receipt-check-card','receipt-card-result']){
    const listeners={};nodes[id]={disabled:false,dataset:{},textContent:'',
      addEventListener(type,fn){listeners[type]=fn;},appendChild(){},listeners};
  }
  const context={window:{WBDV_INLINE_CARD:{enabled,confirmationMode:mode},
    location:{href:'https://store.company.net/receipt.php?ref=OWNED-SAVED-ORDER',replace(url){redirects.push(url);}},
    InlineCard:{busy:false,setSelected(){},clearSensitive(){calls.push('clear');},validate(){return true;},
      async checkStatus(order){calls.push({status:order.order_ref});if(failure)throw new Error('Provider unavailable.');return outcome;},
      async start(order){calls.push({start:order.order_ref});return outcome;}}},
    document:{getElementById:id=>nodes[id],createElement:()=>({})}};
  vm.runInNewContext(script,context);
  return {calls,redirects,nodes};
}
const flush=()=>new Promise(resolve=>setImmediate(resolve));
test('3DS receipt return verifies the saved order before refreshing the approved receipt',async()=>{
  const ui=setup({outcome:{status:'confirmed',retry:false,message:'Card payment confirmed.'}});await flush();
  assert.deepEqual(ui.calls,[{status:'OWNED-SAVED-ORDER'},'clear']);
  assert.equal(ui.redirects.length,1);assert.match(ui.redirects[0],/ref=OWNED-SAVED-ORDER/);
  assert.equal(ui.nodes['receipt-inline-card-form'].dataset.confirmed,'1');
  assert.equal(ui.nodes['receipt-pay-card'].disabled,true);
  assert.equal(ui.nodes['receipt-check-card'].disabled,true);
});
test('pending API return stays on the receipt and permits explicit status checks without attaching a card',async()=>{
  const ui=setup();await flush();
  assert.deepEqual(ui.calls,[{status:'OWNED-SAVED-ORDER'}]);assert.equal(ui.redirects.length,0);
  assert.equal(ui.nodes['receipt-card-result'].textContent,'Payment pending.');
  assert.equal(ui.nodes['receipt-pay-card'].disabled,false);
  await ui.nodes['receipt-check-card'].listeners.click();await flush();
  assert.equal(ui.calls.length,2);assert.ok(ui.calls.every(call=>call.status==='OWNED-SAVED-ORDER'));
});
test('provider lookup failure cannot reload or claim an approved payment',async()=>{
  const ui=setup({failure:true});await flush();
  assert.equal(ui.redirects.length,0);assert.equal(ui.nodes['receipt-card-result'].textContent,'Provider unavailable.');
  assert.notEqual(ui.nodes['receipt-inline-card-form'].dataset.confirmed,'1');
});
test('webhook mode and disabled configuration do not perform automatic API reconciliation',async()=>{
  for(const options of [{mode:'webhook'},{enabled:false}]){
    const ui=setup(options);await flush();assert.deepEqual(ui.calls,[]);assert.deepEqual(ui.redirects,[]);
  }
});
