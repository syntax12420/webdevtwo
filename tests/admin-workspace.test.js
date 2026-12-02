'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {
  normalize,toneFor,eventGroup,visibleRecordText,iconKind,
  createRecordFilter,decorateBadges,decorateActions
}=require('../admin-workspace.js');
class TextNode {
  constructor(text){this.nodeType=3;this.textContent=text;this.parentNode=null;}
}
class Element {
  constructor(tag='div',text='') {
    this.nodeType=1;this.tagName=tag.toUpperCase();this.dataset={};this.attributes={};
    this.childNodes=[];this.hidden=false;this.listeners={};this.className='';
    this.classList={contains:key=>this.className.split(/\s+/).includes(key),
      add:key=>{if(!this.classList.contains(key))this.className=(this.className+' '+key).trim();}};
    if(text)this.appendChild(new TextNode(text));
  }
  get children(){return this.childNodes.filter(n=>n.nodeType===1);}
  get firstChild(){return this.childNodes[0]||null;}
  get textContent(){return this.childNodes.map(n=>n.textContent).join('');}
  set textContent(value){this.childNodes=[];if(value)this.appendChild(new TextNode(value));}
  appendChild(node){
    if(node.parentNode)node.parentNode.childNodes=node.parentNode.childNodes.filter(n=>n!==node);
    this.childNodes.push(node);node.parentNode=this;node.parentElement=this;return node;
  }
  insertBefore(node,before){
    if(node.parentNode)node.parentNode.childNodes=node.parentNode.childNodes.filter(n=>n!==node);
    const i=this.childNodes.indexOf(before);
    this.childNodes.splice(i<0?this.childNodes.length:i,0,node);node.parentNode=this;node.parentElement=this;return node;
  }
  setAttribute(key,value){this.attributes[key]=String(value);}
  addEventListener(type,handler){(this.listeners[type]||=[]).push(handler);}
  emit(type,target=this){for(const handler of this.listeners[type]||[])handler({type,target});}
  click(){this.emit('click');}
  focus(){this.focused=true;}
  contains(node){return this===node||this.children.some(child=>child.contains(node));}
  closest(selector){
    if(selector==='.admin-badge'&&this.classList.contains('admin-badge'))return this;
    if(selector==='.admin-filter-panel'&&this.classList.contains('admin-filter-panel'))return this;
    return this.parentElement?.closest(selector)||null;
  }
  querySelectorAll(selector){
    const all=this.children.flatMap(child=>[child,...child.querySelectorAll('*')]);
    if(selector==='*')return all;
    if(selector==='small,strong,span')return all.filter(n=>['SMALL','STRONG','SPAN'].includes(n.tagName));
    return [];
  }
}
const doc={createElement:tag=>new Element(tag),createElementNS:(_,tag)=>new Element(tag)};
function recordsFixture(){
  const parent=new Element(),source=new Element('table');
  parent.appendChild(source);
  const records=[
    ['Delivered','BBPT-ONE Maria Pena 2470.00'],
    ['Processing','BBPT-TWO John Cruz 1970.00'],
    ['Cancelled','BBPT-THREE Maria Pena 125.00']
  ].map(([group,text])=>{const node=new Element('tr',text);source.appendChild(node);return{node,group,text};});
  const field=new Element('input');field.name='courier_name';field.value='Saved courier';field.required=true;
  records[0].node.appendChild(field);
  const handler=()=>{};field.addEventListener('input',handler);
  return {parent,source,records,field,handler,ui:createRecordFilter(doc,source,records,'Fulfillment status')};
}
test('status colors classify exact workflow states and never infer a status from a sentence',()=>{
  assert.equal(toneFor('Delivered'),'success');assert.equal(toneFor('cod_collected'),'success');
  assert.equal(toneFor('awaiting_verification'),'warning');assert.equal(toneFor('information_requested'),'warning');
  assert.equal(toneFor('Cancelled'),'danger');assert.equal(toneFor('Hidden'),'neutral');
  assert.equal(toneFor('Customer requested cancellation'),null);
  assert.equal(normalize('  PÉÑA_State  '),'pena state');
});
test('audit families and action symbols are derived without rewriting original labels',()=>{
  assert.equal(eventGroup('payment.provider_confirmed'),'payment');
  assert.equal(eventGroup('product.updated'),'product');
  assert.equal(iconKind('Save Permissions'),'save');assert.equal(iconKind('Preview Waybill'),'document');
  assert.equal(iconKind('Disable'),'cancel');assert.equal(iconKind('Something else'),null);
});
test('status/search filters hide only loaded records and preserve existing fields and listeners',()=>{
  const {ui,records,field,handler}=recordsFixture();
  assert.equal(ui.buttons.length,4);assert.equal(ui.buttons[0].textContent,'All');
  ui.buttons.find(n=>n.textContent==='Delivered').click();
  assert.deepEqual(records.map(r=>r.node.hidden),[false,true,true]);
  ui.input.value='maria 2470';ui.input.emit('input');
  assert.equal(records[0].node.hidden,false);
  ui.input.value='not present';ui.input.emit('input');
  assert.equal(ui.panel.children.at(-1).hidden,false);
  assert.equal(field.value,'Saved courier');assert.equal(field.name,'courier_name');assert.equal(field.required,true);
  assert.equal(field.listeners.input[0],handler);
  ui.reset.click();assert.deepEqual(records.map(r=>r.node.hidden),[false,false,false]);
  assert.equal(ui.input.focused,true);
  assert.equal(records[0].node.children[0],field);
});
test('view counts, selected states, and duplicate initialization are accessible and idempotent',()=>{
  const {ui,parent,source,records}=recordsFixture();
  assert.equal(parent.children[0],ui.panel);assert.equal(parent.children[1],source);
  const count=ui.panel.children[2];
  assert.equal(count.attributes['aria-live'],'polite');assert.match(count.textContent,/3 of 3 loaded/);
  ui.buttons[2].click();assert.equal(ui.buttons[2].attributes['aria-pressed'],'true');
  assert.match(count.textContent,/1 of 3 loaded/);
  assert.equal(createRecordFilter(doc,source,records,'Duplicate'),null);
  assert.equal(parent.children.length,2);
});
test('invalid inputs reset presentation filters without suppressing validation or altering values',()=>{
  const {ui,source,records,field}=recordsFixture();
  ui.buttons.find(n=>n.textContent==='Cancelled').click();
  assert.equal(records[0].node.hidden,true);
  source.emit('invalid',field);
  assert.deepEqual(records.map(r=>r.node.hidden),[false,false,false]);
  assert.equal(field.value,'Saved courier');
});
test('filters retain initially hidden records and empty catalogs retain their existing placeholder',()=>{
  const parent=new Element(),source=new Element('div'),node=new Element('article','Private record');
  parent.appendChild(source);source.appendChild(node);node.hidden=true;
  const ui=createRecordFilter(doc,source,[{node,group:'Hidden',text:'Private record'}],'Catalog');
  ui.resetView();assert.equal(node.hidden,true);
  const emptySource=new Element('table');parent.appendChild(emptySource);
  const placeholder=new Element('tr','No orders match this view.');emptySource.appendChild(placeholder);
  const empty=createRecordFilter(doc,emptySource,[],'Orders');
  assert.equal(empty.buttons.length,1);assert.equal(placeholder.hidden,false);
});
test('search excludes action options and hidden panels instead of matching every possible status',()=>{
  const row=new Element('tr');
  row.appendChild(new Element('td','Processing'));
  const action=new Element('form','Cancelled Delivered Shipped');row.appendChild(action);
  const hidden=new Element('div','Hidden delivery history');hidden.hidden=true;row.appendChild(hidden);
  assert.match(visibleRecordText(row),/Processing/);assert.doesNotMatch(visibleRecordText(row),/Cancelled|Hidden/);
});
test('status badges preserve text nodes and do not remove linked fields or nested controls',()=>{
  const table=new Element('table'),row=new Element('tr'),cell=new Element('td','Delivered');
  const reference=new Element('small','Internal reference: BPT-ONE');cell.appendChild(reference);row.appendChild(cell);
  const header=new Element('th','Fulfillment');
  table.querySelectorAll=selector=>selector==='thead th'?[header]:selector==='tbody > tr'?[row]:[];
  const main={querySelectorAll:selector=>selector==='table'?[table]:[]};
  const originalText=cell.firstChild;
  decorateBadges(main,doc);
  assert.equal(cell.children[0].dataset.tone,'success');
  assert.equal(cell.children[0].firstChild,originalText);assert.equal(cell.children[1],reference);
  assert.equal(cell.textContent,'DeliveredInternal reference: BPT-ONE');
  decorateBadges(main,doc);assert.equal(cell.children.length,2);
});
test('action SVGs are decorative, retain accessible button labels, and do not duplicate',()=>{
  const button=new Element('button','Save Status');button.type='submit';
  const main={querySelectorAll:()=>[button]};
  decorateActions(main,doc);
  assert.equal(button.textContent,'Save Status');assert.equal(button.type,'submit');
  assert.equal(button.firstChild.attributes['aria-hidden'],'true');
  assert.equal(button.firstChild.children[0].tagName,'SVG');
  decorateActions(main,doc);assert.equal(button.children.length,1);
});
test('filter labels and record content are inserted as text and no mutation transport is introduced',()=>{
  const parent=new Element(),source=new Element();parent.appendChild(source);
  const node=new Element(),ui=createRecordFilter(doc,source,[{node,group:'<img onerror=alert(1)>',text:'Original'}],'Audit');
  assert.equal(ui.buttons[1].textContent,'<img onerror=alert(1)>');
  assert.equal(ui.buttons[1].children.length,0);
  const sourceCode=fs.readFileSync('admin-workspace.js','utf8');
  assert.doesNotMatch(sourceCode,/\bfetch\s*\(|XMLHttpRequest|localStorage|sessionStorage|\.submit\s*\(|\.requestSubmit\s*\(/);
});
