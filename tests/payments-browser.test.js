'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname,'..','hosted-card.js'),'utf8');
function setup(response) {
  const requests = [], destinations = [];
  const window = {location:{assign:url=>destinations.push(url)}};
  const fetch = async (url, request) => { requests.push({url,request}); return response; };
  vm.runInNewContext(source,{window,document:{querySelector:()=>({content:'fixture-csrf'})},fetch,URL});
  return {start:window.wbdvStartCardPayment,requests,destinations};
}
test('hosted checkout posts only saved-order selection with CSRF and redirects',async()=>{
  const ui=setup({ok:true,json:async()=>({ok:true,checkout_url:'https://checkout.paymongo.com/cs_fixture'})});
  await ui.start({order_ref:'CARD-FIXTURE',total:'1.00'},{email:'guest@example.test',phone:'09123456789',cvv:'never-send'});
  assert.equal(ui.requests[0].url,'paymongo-start.php');
  assert.equal(ui.requests[0].request.headers['X-CSRF-Token'],'fixture-csrf');
  assert.equal(ui.requests[0].request.credentials,'same-origin');
  assert.deepEqual(JSON.parse(ui.requests[0].request.body),{order_ref:'CARD-FIXTURE',email:'guest@example.test',phone:'09123456789'});
  assert.equal(ui.destinations[0],'https://checkout.paymongo.com/cs_fixture');
});
test('receipt can resume through its authorized session without embedding contact details',async()=>{
  const ui=setup({ok:true,json:async()=>({ok:true,checkout_url:'https://checkout.paymongo.com/cs_fixture'})});
  await ui.start({order_ref:'CARD-FIXTURE'});
  assert.deepEqual(JSON.parse(ui.requests[0].request.body),{order_ref:'CARD-FIXTURE'});
});
test('unavailable checkout surfaces the server message and never redirects',async()=>{
  const ui=setup({ok:false,json:async()=>({ok:false,error:'Card checkout is currently unavailable.'})});
  await assert.rejects(ui.start({order_ref:'CARD-FIXTURE'}),/unavailable/);
  assert.equal(ui.destinations.length,0);
});
test('untrusted checkout hosts, schemes and credentials never receive redirects',async()=>{
  for(const checkout_url of ['http://checkout.paymongo.com/x','https://checkout.paymongo.com.evil.net/x','https://user:secret@checkout.paymongo.com/x','javascript:alert(1)']){
    const ui=setup({ok:true,json:async()=>({ok:true,checkout_url})});
    await assert.rejects(ui.start({order_ref:'CARD-FIXTURE'}),/Unexpected payment destination/);
    assert.equal(ui.destinations.length,0);
  }
});
