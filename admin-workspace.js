/* Visual-only admin enhancement: no requests, storage, form submission or data mutation. */
(() => {
  'use strict';
  const normalize = value => String(value ?? '').normalize('NFD').replace(/\p{M}/gu, '')
    .toLowerCase().replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
  const tones = new Map([
    ...['active','available','enabled','delivered','approved','cod collected','closed','resolved','healthy stock'].map(x => [x,'success']),
    ...['pending','cod pending','awaiting verification','processing','preparing for shipment','waiting for courier pickup','in transit','in progress','waiting for customer','information requested','low stock'].map(x => [x,'warning']),
    ...['cancelled','canceled','rejected','failed','disabled','out of stock','alert','error'].map(x => [x,'danger']),
    ...['new','order received','shipped','open'].map(x => [x,'info']),
    ...['hidden','inactive','unassigned'].map(x => [x,'neutral'])
  ]);
  const toneFor = value => tones.get(normalize(value)) || null;
  const directText = node => [...(node.childNodes || [])].filter(n => n.nodeType === 3)
    .map(n => n.textContent).join(' ').trim();
  const eventGroup = value => {
    const family = String(value ?? '').trim().split('.')[0];
    return family ? family.replace(/[_-]+/g, ' ') : 'Other';
  };
  function visibleRecordText(node) {
    if (!node) return '';
    if (node.nodeType === 3) return node.textContent || '';
    if (['FORM','INPUT','SELECT','TEXTAREA','BUTTON','DETAILS','SCRIPT'].includes(node.tagName) || node.hidden) return '';
    return [...(node.childNodes || [])].map(visibleRecordText).join(' ');
  }
  function markBadge(node, text = node.textContent) {
    const tone = toneFor(text);
    if (!tone || node.classList.contains('admin-badge')) return;
    node.classList.add('admin-badge');
    node.dataset.tone = tone;
  }
  function decorateBadges(main, doc) {
    main.querySelectorAll('.status-pill,.catalog-status,.inventory-stock-label').forEach(node => markBadge(node));
    main.querySelectorAll('table').forEach(table => {
      const headers = [...table.querySelectorAll('thead th')].map(n => normalize(n.textContent));
      table.querySelectorAll('tbody > tr').forEach(row => {
        [...row.children].forEach((cell, i) => {
          if (!/status|state|payment|review|fulfillment/.test(headers[i] || '')) return;
          const textNodes = [...cell.childNodes].filter(n => n.nodeType === 3);
          const text = textNodes.map(n => n.textContent).join(' ').trim();
          if (toneFor(text)) {
            const badge = doc.createElement('span');
            badge.className = 'admin-badge';
            badge.dataset.tone = toneFor(text);
            cell.insertBefore(badge, textNodes[0]);
            textNodes.forEach(n => badge.appendChild(n));
          }
          cell.querySelectorAll('small,strong,span').forEach(node => {
            if (!node.children.length && !node.closest('.admin-badge')) markBadge(node);
          });
        });
      });
    });
  }
  const paths = {
    save:'M5 12l4 4L19 6',
    add:'M12 5v14M5 12h14',
    search:'M10.5 3a7.5 7.5 0 1 0 0 15 7.5 7.5 0 0 0 0-15ZM16 16l5 5',
    edit:'m15 5 4 4M4 20l4-1 12-12a2.8 2.8 0 0 0-4-4L4 15l-1 6Z',
    document:'M6 3h8l4 4v14H6ZM14 3v5h5M9 12h6M9 16h6',
    person:'M12 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8ZM4 21v-2a8 8 0 0 1 16 0v2',
    cancel:'M6 6l12 12M18 6 6 18',
    print:'M7 8V3h10v5M7 17H4V9h16v8h-3M7 14h10v7H7Z',
    review:'M9 12l2 2 4-4M5 3h14v18H5Z'
  };
  function iconKind(value) {
    const text=normalize(value);
    if (/^(disable|delete|remove|cancel|reject|revoke)\b/.test(text)) return 'cancel';
    if (/^(create|add)\b/.test(text)) return 'add';
    if (/^(search|filter|browse)\b/.test(text)) return 'search';
    if (/^print\b/.test(text)) return 'print';
    if (/^(assign|claim|initiate|generate)\b/.test(text)) return 'person';
    if (/^(save|record|apply|enable|approve|grant|send|reset)\b/.test(text)) return 'save';
    if (/^(edit|update|manage)\b/.test(text)) return 'edit';
    if (/^review\b/.test(text)) return 'review';
    if (/^(view|preview|download|continue)\b/.test(text)) return 'document';
    return null;
  }
  function decorateActions(main, doc) {
    main.querySelectorAll('button,a.secondary-button,a.primary-button,a.order-action-link').forEach(button => {
      if (button.dataset.adminIcon || button.closest('.admin-filter-panel')) return;
      const kind=iconKind(button.textContent);
      if (!kind) return;
      const icon=doc.createElement('span');
      icon.className='admin-action-icon';
      icon.setAttribute('aria-hidden','true');
      const svg=doc.createElementNS('http://www.w3.org/2000/svg','svg');
      svg.setAttribute('viewBox','0 0 24 24');
      svg.setAttribute('width','16');svg.setAttribute('height','16');
      svg.setAttribute('fill','none');svg.setAttribute('stroke','currentColor');
      svg.setAttribute('stroke-width','1.7');svg.setAttribute('stroke-linecap','round');svg.setAttribute('stroke-linejoin','round');
      const path=doc.createElementNS('http://www.w3.org/2000/svg','path');
      path.setAttribute('d',paths[kind]);svg.appendChild(path);icon.appendChild(svg);
      button.insertBefore(icon,button.firstChild);
      button.dataset.adminIcon=kind;
    });
  }
  function createRecordFilter(doc, source, records, title) {
    if (source.dataset.adminFilterEnhanced) return null;
    source.dataset.adminFilterEnhanced='1';
    const panel=doc.createElement('section');
    panel.className='admin-filter-panel';panel.setAttribute('aria-label',title);
    const heading=doc.createElement('div');heading.className='admin-filter-heading';
    const label=doc.createElement('label');
    label.className='admin-filter-search';label.textContent='Filter displayed records';
    const input=doc.createElement('input');input.type='search';input.placeholder='Search these records';
    input.setAttribute('autocomplete','off');label.appendChild(input);heading.appendChild(label);
    const reset=doc.createElement('button');reset.type='button';reset.className='secondary-button';
    reset.textContent='Reset view';heading.appendChild(reset);
    const tabs=doc.createElement('div');tabs.className='admin-filter-tabs';
    tabs.setAttribute('role','group');tabs.setAttribute('aria-label',title);
    const options=new Map([['all','All']]);
    records.forEach(record=>{
      record.originalHidden=record.node.hidden;
      const key='record:'+normalize(record.group || 'Other');
      record.groupKey=key;
      if(!options.has(key))options.set(key,record.group || 'Other');
    });
    const buttons=[];
    const count=doc.createElement('p');count.className='admin-filter-count';
    count.setAttribute('role','status');count.setAttribute('aria-live','polite');
    const empty=doc.createElement('p');empty.className='admin-filter-empty';
    empty.textContent='No displayed records match this view.';empty.hidden=true;
    let selected='all';
    function apply() {
      const terms=normalize(input.value).split(' ').filter(Boolean);
      let visible=0;
      records.forEach(record=>{
        const match=!record.originalHidden && (selected==='all'||record.groupKey===selected)
          && terms.every(term=>normalize(record.text).includes(term));
        record.node.hidden=!match;
        if(match)++visible;
      });
      buttons.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.adminFilter===selected)));
      count.textContent='Showing '+visible+' of '+records.length+' loaded records';
      empty.hidden=visible!==0 || records.length===0;
      reset.disabled=selected==='all'&&!input.value;
    }
    function resetView(focus=false) {
      selected='all';input.value='';apply();if(focus)input.focus();
    }
    options.forEach((text,key)=>{
      const button=doc.createElement('button');button.type='button';
      button.className='admin-filter-tab';button.dataset.adminFilter=key;button.textContent=text;
      button.addEventListener('click',()=>{selected=key;apply();});
      buttons.push(button);tabs.appendChild(button);
    });
    input.addEventListener('input',apply);reset.addEventListener('click',()=>resetView(true));
    panel.appendChild(heading);panel.appendChild(tabs);panel.appendChild(count);panel.appendChild(empty);
    source.parentNode.insertBefore(panel,source);
    // Invalid controls retain their existing validation behavior and become visible.
    source.addEventListener('invalid',event=>{
      if(records.some(record=>record.node.contains(event.target)))resetView();
    },true);
    apply();
    return {panel,input,buttons,reset,apply,resetView,records};
  }
  function initialize(doc) {
    const body=doc.querySelector('body.admin-workspace,body.admin-report');
    if(!body || body.dataset.adminVisualEnhanced)return;
    body.dataset.adminVisualEnhanced='1';
    const main=body.querySelector('.admin-main') || body.querySelector('main') || body;
    const page=body.dataset.adminPage;
    if(page==='products') {
      const list=main.querySelector('.catalog-product-list');
      if(list)createRecordFilter(doc,list,[...list.querySelectorAll('.catalog-product-card')].map(card=>({
        node:card,group:card.querySelector('.catalog-status')?.textContent.trim() || 'Other',
        text:(card.querySelector('.catalog-product-summary')?.textContent || '')+' '+
          (card.querySelector('[name="description"]')?.value || '')+' '+(card.querySelector('[name="slug"]')?.value || '')
      })),'Product availability');
    } else if(['orders','audit','audit-report'].includes(page)) {
      const table=page==='orders'?main.querySelector('.order-management-table'):main.querySelector('table');
      if(table) {
        const headers=[...table.querySelectorAll('thead th')].map(node=>normalize(node.textContent));
        const index=headers.findIndex(text=>text===(page==='orders'?'fulfillment':'event'));
        const records=[...table.querySelectorAll('tbody > tr')].filter(row=>row.children.length>1).map(row=>{
          const cell=row.children[index];
          return {node:row,group:page==='orders'?(directText(cell || {}) || 'Other'):eventGroup(cell?.textContent),
            text:visibleRecordText(row)};
        });
        createRecordFilter(doc,table.closest('.table-wrap') || table,records,page==='orders'?'Fulfillment status':'Audit event families');
      }
    }
    decorateBadges(main,doc);decorateActions(main,doc);
  }
  if(typeof module!=='undefined'&&module.exports)module.exports={
    normalize,toneFor,eventGroup,visibleRecordText,iconKind,createRecordFilter,initialize,decorateBadges,decorateActions
  };
  if(typeof document!=='undefined') {
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',()=>initialize(document),{once:true});
    else initialize(document);
  }
})();
