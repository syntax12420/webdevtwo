'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {luhn,parseExpiry,detailErrors,safeRedirect,createInlineCard}=require('../inline-card.js');
const today=new Date(2026,10,30);
const valid={name:"Maria O'Connor",number:'4343 4343 4343 4345',expiry:'12/30',cvv:'123'};
class Field extends EventTarget {
  constructor(value=''){super();this.value=value;this.attributes={};this.selectionStart=value.length;}
  setAttribute(k,v){this.attributes[k]=v;}
  setCustomValidity(value){this.validationMessage=value;}
  focus(){this.focused=true;}
  setSelectionRange(a,b){this.selectionStart=a;this.selectionEnd=b;}
}
const saved=(status='awaiting_payment_method',extra={})=>({
  intent_id:'pi_fixture',client_key:'pi_fixture_client_fixturetoken',public_key:'pk_test_fixtureonly12345678',
  return_url:'https://payments-fixture.company.net/receipt.php?ref=INLINE-FIXTURE',
  status,payment_confirmed:false,...extra
});
function setup(options={}){
  const nodes={};
  for(const [key,id] of Object.entries({name:'cardholder',number:'card-number',expiry:'card-expiry',cvv:'card-cvv'})){
    nodes[id]=new Field(valid[key]);nodes[id+'-error']={hidden:true,textContent:''};
  }
  nodes['card-entry']={style:{}};
  nodes['inline-card-security-warning']={hidden:true};
  const calls=[],redirects=[];
  const win=new EventTarget();
  Object.assign(win,{WBDV_INLINE_CARD:{enabled:true,publicKey:'pk_test_fixtureonly12345678',livemode:false,...options.config},
    location:{protocol:options.protocol||'https:',hostname:options.hostname||'payments-fixture.company.net',assign:url=>redirects.push(url)},btoa:value=>Buffer.from(value).toString('base64')});
  const doc={getElementById:id=>nodes[id],querySelector:()=>({content:'fixture-csrf'})};
  const response=data=>({ok:true,json:async()=>data});
  let statusCalls=0;
  const request=async(url,init)=>{
    const body=JSON.parse(init.body);calls.push({url,init,body});
    if(url==='paymongo-intent.php'){
      if(body.action==='local_test_pay')return response({ok:true,intent:options.localPayment});
      if(body.action==='status'){
        ++statusCalls;return response({ok:true,intent:options.status?options.status(statusCalls):saved('succeeded')});
      }
      if(options.prepare)return response({ok:true,intent:await options.prepare()});
      return response({ok:true,intent:options.initial||saved()});
    }
    if(url.endsWith('/payment_methods')){
      if(options.methodFailure)throw new TypeError('Synthetic network interruption');
      return options.providerError?{ok:false,json:async()=>({errors:[{detail:'Do not echo sensitive input'}]})}
        :response({data:{id:'pm_fixture',attributes:{}}});
    }
    if(url.endsWith('/payment_intents/pi_fixture/attach')){
      if(options.attachFailure)throw new TypeError('Synthetic uncertain attachment');
      return response({data:{id:'pi_fixture',attributes:options.attached||{status:'succeeded'}}});
    }
    throw new Error('Unexpected test request: '+url);
  };
  const api=createInlineCard({window:win,document:doc,fetch:request,wait:async()=>{},now:()=>today});
  api.setSelected(true);
  return {api,nodes,calls,redirects,win};
}
test('card number validation uses regex and checksum, rejecting malformed or repeated digits',()=>{
  assert.equal(luhn('4343434343434345'),true);
  for(const number of ['4343434343434346','0000000000000000','123','٤٣٤٣٤٣٤٣٤٣٤٣٤٣٤٥'])assert.equal(luhn(number),false);
  assert.deepEqual(detailErrors(valid,today),{});
  assert.ok(detailErrors({...valid,number:'4343434343434345<script>'},today).number);
});
test('expiry accepts the current month, two/four digit years, and rejects expired/impossible dates',()=>{
  assert.deepEqual(parseExpiry('11/26',today),{month:11,year:2026});
  assert.deepEqual(parseExpiry('12/2030',today),{month:12,year:2030});
  for(const value of ['10/26','00/30','13/30','2030/12','12/20'])assert.equal(parseExpiry(value,today),null);
});
test('cardholder supports names and accents; security codes require exactly three or four ASCII digits',()=>{
  assert.equal(detailErrors({...valid,name:'María Anne-Marie'},today).name,undefined);
  for(const name of ['A','<script>','123 Name'])assert.ok(detailErrors({...valid,name},today).name);
  for(const cvv of ['1','12','12x','12345'])assert.ok(detailErrors({...valid,cvv},today).cvv);
  assert.equal(detailErrors({...valid,cvv:'1234'},today).cvv,undefined);
});
test('inactive card fields are disabled and do not interfere with GCash/COD native validity',()=>{
  const ui=setup();ui.api.setSelected(false);
  for(const id of ['cardholder','card-number','card-expiry','card-cvv']){
    assert.equal(ui.nodes[id].disabled,true);assert.equal(ui.nodes[id].required,false);
  }
  ui.api.setSelected(true);assert.equal(ui.nodes['card-cvv'].required,true);
});
test('numeric input formatting cleans pasted symbols and validation exposes accessible errors',()=>{
  const ui=setup();
  ui.nodes['card-number'].value='4343@4343 4343$4345';
  ui.nodes['card-number'].dispatchEvent(new Event('input'));
  assert.equal(ui.nodes['card-number'].value,'4343 4343 4343 4345');
  ui.nodes['card-expiry'].value='12%2030';ui.nodes['card-expiry'].dispatchEvent(new Event('input'));
  assert.equal(ui.nodes['card-expiry'].value,'12/2030');
  ui.nodes['card-cvv'].value='1a2!345';ui.nodes['card-cvv'].dispatchEvent(new Event('input'));
  assert.equal(ui.nodes['card-cvv'].value,'1234');
  ui.nodes.cardholder.value='';assert.equal(ui.api.validate(),false);
  assert.equal(ui.nodes.cardholder.attributes['aria-invalid'],'true');assert.equal(ui.nodes.cardholder.focused,true);
});
test('application requests contain only the saved reference; raw details go directly to PayMongo',async()=>{
  const ui=setup();const outcome=await ui.api.start({order_ref:'INLINE-FIXTURE'},{email:'fixture@example.test',phone:'09123456789'});
  const own=ui.calls.filter(c=>!c.url.startsWith('https://'));
  for(const call of own){
    assert.equal(call.url,'paymongo-intent.php');assert.equal(call.init.headers['X-CSRF-Token'],'fixture-csrf');
    assert.deepEqual(Object.keys(call.body).sort(),call.body.action?['action','order_ref']:['order_ref']);
    assert.doesNotMatch(JSON.stringify(call.body),/434343|123|card_number|cvc/);
  }
  const method=ui.calls.find(c=>c.url.endsWith('/payment_methods'));
  assert.equal(method.url,'https://api.paymongo.com/v1/payment_methods');
  assert.equal(method.body.data.attributes.details.card_number,'4343434343434345');
  assert.equal(method.body.data.attributes.details.cvc,'123');
  assert.equal(method.init.credentials,'omit');
  const attach=ui.calls.find(c=>c.url.endsWith('/attach'));
  assert.equal(attach.body.data.attributes.payment_method,'pm_fixture');
  assert.equal(outcome.status,'pending','Provider success alone never means saved approval');
  for(const id of ['cardholder','card-number','card-expiry','card-cvv'])assert.equal(ui.nodes[id].value,'');
});
test('standalone receipt payment omits unavailable optional billing contact fields',async()=>{
  const ui=setup();await ui.api.start({order_ref:'INLINE-FIXTURE'});
  const billing=ui.calls.find(c=>c.url.endsWith('/payment_methods')).body.data.attributes.billing;
  assert.deepEqual(billing,{name:valid.name});
});
test('only canonical backend confirmation yields a confirmed result',async()=>{
  const ui=setup({status:()=>saved('succeeded',{payment_confirmed:true})});
  assert.equal((await ui.api.start({order_ref:'INLINE-FIXTURE'})).status,'confirmed');
});

test('verified backend processing state produces the live success copy',async()=>{
  const ui=setup({status:()=>saved('succeeded',{payment_confirmed:true,order_status:'Processing'})});
  const result=await ui.api.start({order_ref:'INLINE-FIXTURE'});
  assert.equal(result.status,'confirmed');
  assert.equal(result.message,'Payment successful! Your order has been placed and is now being processed.');
  assert.equal(result.local_test,undefined);
});

test('explicit localhost simulation uses no processor requests and clears dummy card details',async()=>{
  const ui=setup({protocol:'http:',hostname:'localhost',config:{localTest:true},
    initial:saved('awaiting_payment_method',{local_test:true}),
    localPayment:saved('succeeded',{local_test:true,payment_confirmed:true})});
  ui.nodes['card-number'].value='4242 4242 4242 4242';
  const result=await ui.api.start({order_ref:'INLINE-FIXTURE'});
  assert.equal(result.status,'confirmed');assert.equal(result.local_test,true);
  assert.match(result.message,/Payment approved/);
  assert.match(result.message,/Demo mode - no real charge/);
  assert.equal(ui.calls.length,2);
  assert.ok(ui.calls.every(call=>call.url==='paymongo-intent.php'));
  assert.deepEqual(ui.calls[1].body,{order_ref:'INLINE-FIXTURE',action:'local_test_pay'});
  assert.equal(ui.nodes['card-number'].value,'');assert.equal(ui.nodes['card-cvv'].value,'');
});

test('local simulator rejects non-dummy cards and public or mismatched mode before paying',async()=>{
  const mode={protocol:'http:',hostname:'localhost',config:{localTest:true},initial:saved('awaiting_payment_method',{local_test:true})};
  const ui=setup(mode);ui.nodes['card-number'].value='5555 5555 5555 4444';
  await assert.rejects(ui.api.start({order_ref:'INLINE-FIXTURE'}),/local simulator/);
  assert.equal(ui.calls.length,1);assert.equal(ui.nodes['card-number'].value,'');
  for(const options of [{...mode,hostname:'public.company.net'},{...mode,config:{localTest:false}}]){
    const blocked=setup(options);
    await assert.rejects(blocked.api.start({order_ref:'INLINE-FIXTURE'}),/restricted/);
    assert.equal(blocked.calls.length,1);
  }
});
test('3DS uses the provider HTTPS next action and never claims payment completion',async()=>{
  const url='https://test-sources.paymongo.com/authorizations/fixture';
  const ui=setup({attached:{status:'awaiting_next_action',next_action:{type:'redirect',redirect:{url}}}});
  const outcome=await ui.api.start({order_ref:'INLINE-FIXTURE'});
  assert.equal(outcome.status,'verification');assert.deepEqual(ui.redirects,[url]);
});
test('processing or already succeeded saved attempts do not tokenize another card',async()=>{
  for(const status of ['processing','succeeded']){
    const ui=setup({initial:saved(status),status:()=>saved(status)});
    assert.equal((await ui.api.start({order_ref:'INLINE-FIXTURE'})).retry,false);
    assert.equal(ui.calls.some(c=>c.url.startsWith('https://')),false);
  }
});
test('ambiguous attachment stops without retrying or approving, then explicit status permits safe retry',async()=>{
  const ui=setup({attachFailure:true,status:()=>saved('awaiting_payment_method')});
  const outcome=await ui.api.start({order_ref:'INLINE-FIXTURE'});
  assert.equal(outcome.status,'pending');assert.equal(outcome.retry,false);
  assert.equal(ui.calls.filter(c=>c.url.endsWith('/attach')).length,1);
  assert.equal((await ui.api.checkStatus({order_ref:'INLINE-FIXTURE'})).retry,true);
});
test('declines and tokenization failures clear sensitive fields and do not echo provider payloads',async()=>{
  for(const options of [{providerError:true},{methodFailure:true},{attached:{status:'awaiting_payment_method'}}]){
    const ui=setup(options);
    await assert.rejects(ui.api.start({order_ref:'INLINE-FIXTURE'}),error=>!error.message.includes('Do not echo'));
    assert.equal(ui.nodes['card-number'].value,'');assert.equal(ui.nodes['card-cvv'].value,'');
  }
});
test('configuration and HTTP live-mode guards prevent any processor requests',async()=>{
  for(const options of [{config:{enabled:false}},{config:{livemode:true},protocol:'http:'}]){
    const ui=setup(options);
    await assert.rejects(ui.api.start({order_ref:'INLINE-FIXTURE'}));
    assert.equal(ui.calls.length,0);
  }
  const live=setup({config:{livemode:true},protocol:'http:'});
  assert.equal(live.nodes['card-number'].disabled,true);assert.equal(live.nodes['inline-card-security-warning'].hidden,false);
});
test('concurrent clicks cannot send a second payment request',async()=>{
  let release;
  const ui=setup({prepare:()=>new Promise(resolve=>{release=resolve;})});
  const first=ui.api.start({order_ref:'INLINE-FIXTURE'});
  await assert.rejects(ui.api.start({order_ref:'INLINE-FIXTURE'}),/already in progress/);
  release(saved());await first;
  assert.equal(ui.calls.filter(c=>c.url.endsWith('/payment_methods')).length,1);
});
test('unsafe redirects are rejected and page departure clears card details',()=>{
  for(const url of ['http://bank.company.net/x','javascript:alert(1)','https://user:pass@bank.company.net/x','https://127.0.0.1/x','https://bank.example.test/x'])assert.throws(()=>safeRedirect(url));
  const ui=setup();ui.win.dispatchEvent(new Event('pagehide'));assert.equal(ui.nodes['card-cvv'].value,'');
});
test('shared PHP module has no native submit names or password-toggle metadata on security code',()=>{
  const source=fs.readFileSync('includes/card-entry.php','utf8');
  for(const id of ['cardholder','card-number','card-expiry','card-cvv']){
    const tag=source.match(new RegExp('<input[^>]+id="'+id+'"[^>]*>'))[0];
    assert.doesNotMatch(tag,/\bname=/);
  }
  const cvv=source.match(/<input[^>]+id="card-cvv"[^>]*>/)[0];
  assert.match(cvv,/type="password"/);assert.doesNotMatch(cvv,/data-password-toggle/);
});
