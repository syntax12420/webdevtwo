"use strict";
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const filterSource=fs.readFileSync(path.join(__dirname,'..','shop-filters.js'),'utf8');
const shopSource=fs.readFileSync(path.join(__dirname,'..','script.js'),'utf8');
const normalize=value=>String(value??'').normalize('NFD').replace(/\p{M}/gu,'').toLowerCase().replace(/\s+/g,' ').trim();
const key=label=>'category:'+normalize(label||'Uncategorized');
class Element {
  constructor(dataset={},tag='div'){
    Object.assign(this,{dataset:{...dataset},tagName:tag.toUpperCase(),attributes:{},hidden:false,textContent:'',value:'',children:[],parentElement:null,listeners:new Map()});
    this.classList={add(){},remove(){},toggle(){}};
  }
  setAttribute(name,value){this.attributes[name]=String(value);}
  getAttribute(name){return this.attributes[name]??null;}
  addEventListener(name,fn){const handlers=this.listeners.get(name)||[];handlers.push(fn);this.listeners.set(name,handlers);}
  dispatchEvent(event){if(!event.target)Object.defineProperty(event,'target',{value:this,configurable:true});for(const fn of this.listeners.get(event.type)||[])fn(event);if(event.bubbles&&this.parentElement)this.parentElement.dispatchEvent(event);return true;}
  focus(){this.focused=true;}
  click(){this.dispatchEvent(new Event('click',{bubbles:true}));}
  appendChild(child){if(child.tagName==='FRAGMENT'){for(const entry of [...child.children])this.appendChild(entry);return child;}this.children.push(child);child.parentElement=this;return child;}
  append(...children){for(const child of children)this.appendChild(child);}
  replaceChildren(...children){this.children=[];this.append(...children);}
  remove(){if(this.parentElement)this.parentElement.children=this.parentElement.children.filter(x=>x!==this);}
  contains(node){return this===node||this.children.some(child=>child.contains(node));}
  closest(selector){if(['[data-shop-category]','button[data-shop-category]'].includes(selector)&&this.dataset.shopCategory!==undefined)return this;return this.parentElement?.closest(selector)||null;}
  querySelectorAll(selector){const all=this.children.flatMap(child=>[child,...child.querySelectorAll('*')]);if(selector==='*')return all;if(selector.includes('[data-shop-category]'))return all.filter(child=>child.dataset.shopCategory!==undefined);return [];}
  set innerHTML(_){throw new Error('Category updates must use safe text nodes and retain existing products/listeners');}
}
class Card extends Element{
  constructor(product){super({productId:product.slug,name:product.name,description:product.description,category:product.category,catalogAvailable:'1',price:product.price??'',catalogId:String(product.id??0),createdAt:product.created_at||'',search:[product.name,product.description,product.category,product.slug].join(' ')});this.price=new Element();this.stock=new Element();}
  querySelector(selector){return selector==='.product-price'?this.price:selector==='.stock-label'?this.stock:null;}
}
const products=[
 {slug:'baby-pillow-blue',name:'Blue Baby Pillow',description:'Soft cotton comfort',category:'Pillows'},
 {slug:'baby-pillow-pink',name:'Pe\u00f1a Pink Pillow',description:'Gentle support',category:'Pillows'},
 {slug:'printed-mattress-blue',name:'Blue Printed Mattress',description:'Firm sleeping surface',category:'Mattresses'},
 {slug:'pink-baby-mattress',name:'Pink Crib Mattress',description:'Breathable cover',category:'Mattresses'}
];
function setup(initialProducts=products,options={}){
 const cards=initialProducts.map(product=>new Card(product));
 const elements=Object.fromEntries(['shop-filters','shop-category-filters','product-grid','shop-search','shop-result-count','shop-no-results','shop-catalog-status','shop-reset-filters','shop-sort','shop-wishlist-only'].map(id=>[id,new Element()]));
 elements['shop-sort'].value='newest';
 elements['shop-filters'].dataset.catalogState='loading';
 elements['shop-filters'].appendChild(elements['shop-category-filters']);
 elements['product-grid'].querySelectorAll=()=>cards;
 elements['product-grid'].appendChild=card=>{const index=cards.indexOf(card);if(index>=0)cards.splice(index,1);cards.push(card);card.parentElement=elements['product-grid'];return card;};
 elements['product-grid'].insertBefore=(card,anchor)=>{const index=cards.indexOf(card);if(index>=0)cards.splice(index,1);const at=cards.indexOf(anchor);cards.splice(at<0?cards.length:at,0,card);card.parentElement=elements['product-grid'];return card;};
 elements['product-grid'].contains=node=>cards.some(card=>card.contains(node));
 const makeButton=(label,value)=>{const b=new Element({shopCategory:value},'button');b.textContent=label;b.setAttribute('aria-pressed',String(value==='all'));elements['shop-category-filters'].appendChild(b);return b;};
 makeButton('All','all');
 for(const label of [...new Set(initialProducts.map(p=>p.category?.trim()||'Uncategorized'))])makeButton(label,'category:'+label);
 let requests=0;
 const context=vm.createContext({URL,window:{location:{href:options.url||'http://localhost/shop.php'}},document:{getElementById:id=>elements[id]||null,querySelectorAll:()=>cards,createElement:tag=>new Element({},tag),createDocumentFragment:()=>new Element({},'fragment')},fetch(){++requests;throw new Error('Filters must not initiate additional catalog fetches');}});
 if(options.saved)context.window.CustomerWishlist={has:slug=>options.saved.includes(slug)};
 vm.runInContext(filterSource,context,{filename:'shop-filters.js'});
 const api=context.window.ShopFilters;
 const buttons=()=>elements['shop-category-filters'].querySelectorAll('[data-shop-category]');
 return {cards,elements,context,api,buttons,requests:()=>requests,visible:()=>cards.filter(c=>!c.hidden).map(c=>c.dataset.productId),
  search(value){elements['shop-search'].value=value;elements['shop-search'].dispatchEvent(new Event('input'));},
  category(label){const value=label===null?'all':key(label);const button=buttons().find(b=>normalize(b.dataset.shopCategory)===value);assert.ok(button,'Dynamic category exists: '+label);button.click();},
  reset(){elements['shop-reset-filters'].click();},
  sort(value){elements['shop-sort'].value=value;elements['shop-sort'].dispatchEvent(new Event('change'));},
  wishlist(){elements['shop-wishlist-only'].click();},
  saved(slugs){context.window.CustomerWishlist={has:slug=>slugs.includes(slug)};api.refresh();},
  hydrate(nextProducts){
    const formatter=shopSource.match(/\bconst\s+pesoFormat\s*=[\s\S]*?;\s*const\s+money\s*=[\s\S]*?;/);
    const hydration=shopSource.match(/  function updateProductCards\(\) \{[\s\S]*?\n  \}\n(?=  async function refreshAccountCart)/);
    assert.ok(formatter&&hydration,'Actual hydration can be loaded');
    context.catalog=new Map(nextProducts.map(p=>[p.slug,{available:1,price:'70.00',stock_qty:3,...p}]));
    vm.runInContext('(()=>{'+formatter[0]+'\n'+hydration[0]+'\nupdateProductCards();})();',context);
    api.setCategories(nextProducts.filter(p=>p.available!==0).map(p=>p.category?.trim()||'Uncategorized'));
  }
 };
}
test('search matches product fields, accents, case and category without extra network requests',()=>{
 const ui=setup();ui.api.setState('ready');
 for(const [query,expected] of [['COTTON',['baby-pillow-blue']],['PENA',['baby-pillow-pink']],['Pen\u0303a',['baby-pillow-pink']],['  BLUE   MATTRESS  ',['printed-mattress-blue']]]){ui.search(query);assert.deepEqual(ui.visible(),expected);}
 assert.equal(ui.requests(),0);
});
test('distinct saved categories combine with search and update accessible selection state',()=>{
 const ui=setup();ui.api.setState('ready');ui.category('Mattresses');assert.deepEqual(ui.visible(),['printed-mattress-blue','pink-baby-mattress']);
 const active=ui.buttons().filter(b=>b.attributes['aria-pressed']==='true');assert.equal(active.length,1);assert.equal(normalize(active[0].dataset.shopCategory),key('Mattresses'));
 ui.search('pink');assert.deepEqual(ui.visible(),['pink-baby-mattress']);ui.category('Pillows');assert.deepEqual(ui.visible(),['baby-pillow-pink']);
 ui.category(null);assert.deepEqual(ui.visible(),['baby-pillow-pink','pink-baby-mattress']);assert.equal(ui.elements['shop-result-count'].textContent,'Showing 2 of 4 products');
});
test('a new Baby Lotion category becomes clickable without adding hardcoded category rules',()=>{
 const lotion={slug:'gentle-lotion',name:'Gentle Baby Lotion',description:'Moisturizing care',category:'Baby Lotion'};
 const ui=setup([...products,lotion]);ui.api.setState('ready');ui.api.setCategories(['Pillows','Mattresses','Baby Lotion']);ui.category('Baby Lotion');
 assert.deepEqual(ui.visible(),['gentle-lotion']);assert.equal(ui.buttons().find(b=>normalize(b.dataset.shopCategory)===key('Baby Lotion')).textContent,'Baby Lotion');
});
test('categories match exact saved labels instead of guessing from product names',()=>{
 const ui=setup([{slug:'mattress-cloud',name:'Mattress Cloud',description:'Accessory',category:'Pillows'},{slug:'sleep-soft',name:'Soft Pillow',description:'Accessory',category:'Baby Pillows'},{slug:'legacy-pillow',name:'Legacy Pillow',description:'Accessory',category:'Uncategorized'}]);
 ui.api.setState('ready');ui.category('Pillows');assert.deepEqual(ui.visible(),['mattress-cloud']);ui.category('Baby Pillows');assert.deepEqual(ui.visible(),['sleep-soft']);ui.category('Uncategorized');assert.deepEqual(ui.visible(),['legacy-pillow']);
});
test('no matches and reset preserve cards and product click handlers',()=>{
 const ui=setup();const first=ui.cards[0];let clicks=0;first.addEventListener('click',()=>++clicks);ui.api.setState('ready');ui.category('Pillows');ui.search('rattle');
 assert.deepEqual(ui.visible(),[]);assert.equal(ui.elements['shop-no-results'].hidden,false);assert.equal(ui.elements['shop-reset-filters'].hidden,false);ui.reset();
 assert.deepEqual(ui.visible(),products.map(p=>p.slug));assert.equal(ui.elements['shop-search'].value,'');assert.equal(ui.elements['shop-search'].focused,true);assert.equal(ui.elements['shop-no-results'].hidden,true);assert.equal(ui.cards[0],first);first.click();assert.equal(clicks,1);
});
test('dynamic hydration retains the active category/search and updates variants and removed products',()=>{
 const ui=setup();ui.search('cloud');ui.category('Pillows');
 ui.hydrate([{...products[0],name:'Cloud Cushion',has_variants:1,variants:[{id:1,is_available:1,stock_qty:2,price:'70.00'},{id:2,is_available:1,stock_qty:0,price:'95.50'}]},products[2],products[3]]);ui.api.setState('ready');
 assert.deepEqual(ui.visible(),['baby-pillow-blue']);assert.equal(ui.cards[0].price.textContent,'\u20b170.00 \u2013 \u20b195.50');assert.equal(ui.cards[0].stock.textContent,'2 options');assert.equal(ui.cards[1].dataset.catalogAvailable,'0');assert.equal(ui.elements['shop-search'].value,'cloud');
 ui.reset();assert.deepEqual(ui.visible(),['baby-pillow-blue','printed-mattress-blue','pink-baby-mattress']);
});
test('category list refresh keeps valid selection and falls back to All when selected category disappears',()=>{
 const ui=setup();ui.api.setState('ready');ui.category('Pillows');ui.search('pink');ui.api.setCategories(['Pillows','Mattresses','Baby Lotion']);assert.deepEqual(ui.visible(),['baby-pillow-pink']);
 ui.api.setCategories(['Mattresses']);assert.deepEqual(ui.visible(),['baby-pillow-pink','pink-baby-mattress']);assert.equal(ui.elements['shop-search'].value,'pink');assert.equal(ui.buttons().find(b=>b.dataset.shopCategory==='all').attributes['aria-pressed'],'true');
});
test('category text uses safe nodes, normalizes duplicate spellings and distinguishes a category named All',()=>{
 const malicious='Care <img src=x onerror=alert(1)> & More';
 const ui=setup([{slug:'one',name:'One',description:'Item',category:'All'},{slug:'two',name:'Two',description:'Item',category:malicious},{slug:'three',name:'Three',description:'Item',category:'Baby Lotion'}]);ui.api.setState('ready');
 ui.api.setCategories(['All',malicious,'Baby Lotion',' baby   lotion ','BABY LOTION']);
 assert.equal(ui.buttons().length,4);assert.ok(ui.buttons().some(b=>b.textContent===malicious));assert.equal(ui.buttons().some(b=>b.children.length),false);
 ui.category('All');assert.deepEqual(ui.visible(),['one']);ui.category(null);assert.equal(ui.visible().length,3);
});
test('blank categories have the Uncategorized button and accent/case variants match consistently',()=>{
 const ui=setup([{slug:'blank',name:'Blank',description:'Item',category:''},{slug:'accent',name:'Accent',description:'Item',category:'B\u00e9b\u00e9 Care'}]);ui.api.setCategories(['Uncategorized','B\u00e9b\u00e9 Care','bebe care']);ui.api.setState('ready');
 assert.equal(ui.buttons().length,3);ui.category('Uncategorized');assert.deepEqual(ui.visible(),['blank']);ui.category('BEBE CARE');assert.deepEqual(ui.visible(),['accent']);
});
test('loading and unavailable catalog states remain distinct from empty results',()=>{
 const ui=setup([]);assert.equal(ui.elements['shop-catalog-status'].hidden,false);assert.equal(ui.elements['shop-no-results'].hidden,true);ui.api.setState('error','Catalog unavailable.');assert.equal(ui.elements['shop-catalog-status'].textContent,'Catalog unavailable.');assert.equal(ui.elements['shop-no-results'].hidden,true);ui.api.setState('ready');assert.equal(ui.elements['shop-no-results'].hidden,false);assert.match(ui.elements['shop-no-results'].textContent,/No products are available/);
});
test('later categories/cards refresh without clearing the current search',()=>{
 const ui=setup();ui.api.setState('ready');ui.search('travel');const card=new Card({slug:'travel-lotion',name:'Travel Lotion',description:'Portable care',category:'Baby Lotion'});ui.cards.push(card);ui.api.setCategories(['Pillows','Mattresses','Baby Lotion']);ui.api.refresh();
 assert.deepEqual(ui.visible(),['travel-lotion']);ui.category('Baby Lotion');assert.deepEqual(ui.visible(),['travel-lotion']);assert.equal(ui.elements['shop-search'].value,'travel');assert.equal(ui.elements['shop-result-count'].textContent,'Showing 1 of 5 products');
});

test('price sorting is numeric, combines with filters, and moves original cards without losing handlers',()=>{
 const ui=setup([{slug:'high',name:'High Pillow',category:'Pillows',price:'2400.00'},
  {slug:'low',name:'Low Pillow',description:'Budget choice',category:'Pillows',price:'95.50'},
  {slug:'middle',name:'Middle Mattress',category:'Mattresses',price:'350.00'}]);
 const nodes=new Map(ui.cards.map(card=>[card.dataset.productId,card]));let clicks=0;nodes.get('low').addEventListener('click',()=>clicks++);
 ui.api.setState('ready');ui.sort('price-asc');assert.deepEqual(ui.visible(),['low','middle','high']);
 ui.sort('price-desc');assert.deepEqual(ui.visible(),['high','middle','low']);ui.category('Pillows');assert.deepEqual(ui.visible(),['high','low']);
 ui.search('budget');assert.deepEqual(ui.visible(),['low']);assert.equal(ui.cards.find(card=>card.dataset.productId==='low'),nodes.get('low'));
 nodes.get('low').click();assert.equal(clicks,1);assert.equal(ui.requests(),0);
});

test('Newest uses actual timestamps and product ID as a deterministic tie break',()=>{
 const ui=setup([{slug:'old',name:'Old',category:'Care',id:20,created_at:'2025-01-01 12:00:00'},
  {slug:'new-low-id',name:'New lower ID',category:'Care',id:2,created_at:'2026-11-30 12:00:00'},
  {slug:'new-high-id',name:'New higher ID',category:'Care',id:3,created_at:'2026-11-30 12:00:00'}]);
 assert.deepEqual(ui.visible(),['new-high-id','new-low-id','old']);ui.sort('price-asc');ui.sort('newest');assert.deepEqual(ui.visible(),['new-high-id','new-low-id','old']);
});

test('hydrated option prices drive sorting and products without selectable prices stay last both ways',()=>{
 const initial=[{slug:'options',name:'Options',category:'Care',price:'9000.00'},
  {slug:'plain',name:'Plain',category:'Care',price:'500.00'},
  {slug:'blocked',name:'Blocked',category:'Care',price:'1.00'}];
 const ui=setup(initial);ui.api.setState('ready');ui.sort('price-asc');
 ui.hydrate([{...initial[0],has_variants:1,variants:[{id:1,is_available:1,stock_qty:3,price:'100.00'},{id:2,is_available:1,stock_qty:2,price:'150.00'}]},
  initial[1],{...initial[2],has_variants:1,variants:[]}]);
 assert.deepEqual(ui.visible(),['options','plain','blocked']);ui.sort('price-desc');assert.deepEqual(ui.visible(),['plain','options','blocked']);
 assert.equal(ui.cards.find(c=>c.dataset.productId==='options').dataset.sortPrice,'100');
});

test('wishlist filter composes with search/category/sort and updates after removing a saved item',()=>{
 const ui=setup(products,{saved:['baby-pillow-blue','pink-baby-mattress']});ui.api.setState('ready');ui.wishlist();
 assert.deepEqual(ui.visible(),['baby-pillow-blue','pink-baby-mattress']);assert.equal(ui.elements['shop-wishlist-only'].attributes['aria-pressed'],'true');
 ui.category('Pillows');assert.deepEqual(ui.visible(),['baby-pillow-blue']);ui.saved([]);assert.deepEqual(ui.visible(),[]);
 assert.match(ui.elements['shop-no-results'].textContent,/saved products/);ui.reset();assert.equal(ui.elements['shop-sort'].value,'newest');assert.equal(ui.visible().length,4);
});

test('wishlist deep link opens saved-only view while asynchronous account state can refresh it',()=>{
 const ui=setup(products,{url:'http://localhost/shop.php?wishlist=1'});ui.api.setState('ready');assert.deepEqual(ui.visible(),[]);
 ui.saved(['baby-pillow-pink']);assert.deepEqual(ui.visible(),['baby-pillow-pink']);assert.equal(ui.elements['shop-wishlist-only'].attributes['aria-pressed'],'true');
});

test('unchanged refresh avoids DOM moves and a moved focused heart retains focus without stealing from sort',()=>{
 const ui=setup([{slug:'high',name:'High',category:'Care',price:'900.00'},{slug:'low',name:'Low',category:'Care',price:'95.00'}]);
 const grid=ui.elements['product-grid'],document=ui.context.document,heart=new Element({},'button'),body=new Element({},'body');
 ui.cards[1].appendChild(heart);document.body=body;document.activeElement=heart;heart.isConnected=true;
 heart.focus=()=>{document.activeElement=heart;};let moves=0;
 const insert=grid.insertBefore;grid.insertBefore=(card,anchor)=>{moves++;if(card.contains(document.activeElement))document.activeElement=body;return insert(card,anchor);};
 ui.api.refresh();assert.equal(moves,0);assert.equal(document.activeElement,heart);
 ui.sort('price-asc');assert.equal(moves,1);assert.equal(document.activeElement,heart);
 ui.api.refresh();assert.equal(moves,1);assert.equal(document.activeElement,heart);
 document.activeElement=ui.elements['shop-sort'];ui.sort('price-desc');assert.equal(document.activeElement,ui.elements['shop-sort']);
});
