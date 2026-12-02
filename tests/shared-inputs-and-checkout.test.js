'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '..');
const namesSource = fs.readFileSync(path.join(root, 'person-name-validation.js'), 'utf8');
const checkoutSource = fs.readFileSync(path.join(root, 'checkout-app.js'), 'utf8');
const filterSource = fs.readFileSync(path.join(root, 'checkout-validation.js'), 'utf8');
class Input extends EventTarget {
  constructor(id, value = '', maximum = 160) {
    super();
    Object.assign(this, {id, value, maxLength: maximum, minLength: 2, dataset: {}, attributes: {}, selectionStart: value.length, selectionEnd: value.length, selectionDirection: 'none', form: new EventTarget(), validationMessage: ''});
  }
  setCustomValidity(message) { this.validationMessage = message; }
  setAttribute(key, value) { this.attributes[key] = value; }
  setSelectionRange(start, end, direction = 'none') { this.selectionStart = start; this.selectionEnd = end; this.selectionDirection = direction; }
  setRangeText(value, start, end) { this.value = this.value.slice(0, start) + value + this.value.slice(end); this.setSelectionRange(start + value.length, start + value.length); }
  reportValidity() { return !this.validationMessage; }
  focus() { this.focused = true; }
}
function event(type, data = {}, cancelable = true) {
  const instance = new Event(type, {cancelable});
  for (const [key, value] of Object.entries(data)) Object.defineProperty(instance, key, {value});
  return instance;
}
function namesSetup() {
  const ids = ['full_name', 'site-register-name', 'name', 'staff-full-name'];
  const nodes = {};
  for (const id of ids) {
    nodes[id] = new Input(id, 'Juan');
    nodes[`${id}-error`] = {hidden: true, textContent: ''};
  }
  nodes.email = new Input('email', 'juan+shop@example.com');
  nodes.password = new Input('password', 'Password!@#123');
  const timers = new Map(); let next = 0;
  vm.runInNewContext(namesSource, {Event,
    document: {readyState: 'interactive', querySelectorAll: () => ids.map(id => nodes[id]), getElementById: id => nodes[id]},
    setTimeout(callback) { timers.set(++next, callback); return next; }, clearTimeout(id) { timers.delete(id); }
  });
  return {nodes, expire() { [...timers.values()].forEach(callback => callback()); timers.clear(); }};
}
function actualFunction(name, async = false) {
  const start = checkoutSource.indexOf(`  ${async ? 'async ' : ''}function ${name}(`);
  if (start < 0) throw new Error('Missing actual checkout function: ' + name);
  const end = checkoutSource.indexOf('\n  }', start);
  return checkoutSource.slice(start, end + 4);
}

test('all shared person-name fields block typed symbols and filter paste while retaining accents', () => {
  const {nodes} = namesSetup();
  for (const id of ['full_name', 'site-register-name', 'name', 'staff-full-name']) {
    const input = nodes[id];
    const typed = event('beforeinput', {inputType: 'insertText', data: '@'});
    input.dispatchEvent(typed);
    assert.equal(typed.defaultPrevented, true);
    assert.equal(input.value, 'Juan');
    input.setSelectionRange(0, input.value.length);
    const paste = event('paste', {clipboardData: {getData: () => 'Ma@ria 123Pe\u00f1a'}});
    input.dispatchEvent(paste);
    assert.equal(paste.defaultPrevented, true);
    assert.equal(input.value, 'Maria Pe\u00f1a');
    assert.equal(input.validationMessage, '');
    assert.equal(input.attributes['aria-invalid'], 'false');
    assert.equal(nodes[`${id}-error`].hidden, false);
  }
});

test('legitimate name punctuation survives filtering and malformed separators are rejected', () => {
  const {nodes} = namesSetup(), input = nodes.full_name;
  for (const value of ["O'Connor", 'Anne-Marie', 'D\u2019Arcy', "Anne-Marie O'Connor"]) {
    input.value = value;
    input.dispatchEvent(event('input'));
    assert.equal(input.value, value);
    assert.equal(input.validationMessage, '');
  }
  for (const value of ["O''Connor", '-Anne', 'Anne-', 'Anne--Marie']) {
    input.value = value;
    input.dispatchEvent(event('input'));
    assert.notEqual(input.validationMessage, '');
  }
});

test('shared name filtering preserves selected text when a paste has no permitted characters', () => {
  const {nodes} = namesSetup(), input = nodes.full_name;
  input.setSelectionRange(0, 4, 'backward');
  input.dispatchEvent(event('paste', {clipboardData: {getData: () => '@123!'}}));
  assert.equal(input.value, 'Juan');
  assert.equal(input.selectionStart, 0);
  assert.equal(input.selectionEnd, 4);
});

test('shared name IME composition is sanitized after completion with caret preserved', () => {
  const {nodes} = namesSetup(), input = nodes['site-register-name'];
  input.dispatchEvent(event('compositionstart'));
  input.value = 'Pe\u00f1a! Jose\u0301';
  input.setSelectionRange(input.value.length, input.value.length);
  input.dispatchEvent(event('input', {isComposing: true}));
  assert.equal(input.value, 'Pe\u00f1a! Jose\u0301');
  input.dispatchEvent(event('compositionend'));
  assert.equal(input.value, 'Pe\u00f1a Jose\u0301');
  assert.equal(input.selectionStart, input.value.length);
  assert.equal(input.validationMessage, '');
});

test('name notices expire without hiding required errors and other inputs retain symbols', () => {
  const ui = namesSetup(), input = ui.nodes.name;
  input.value = '';
  input.dispatchEvent(event('input'));
  assert.equal(input.validationMessage, 'Enter your name.');
  ui.expire();
  assert.equal(input.attributes['aria-invalid'], 'true');
  assert.equal(ui.nodes['name-error'].hidden, false);
  for (const id of ['email', 'password']) {
    ui.nodes[id].value += '&!';
    ui.nodes[id].dispatchEvent(event('input'));
    assert.equal(ui.nodes[id].value.endsWith('&!'), true);
  }
});

test('manual barangay ignores disabled controls and filters unsupported characters when enabled', () => {
  const input = new Input('barangay-custom', '', 120);
  input.disabled = true;
  const output = {hidden: true, textContent: ''}, context = {Event, window: {}, setTimeout: () => 1, clearTimeout: () => {},
    document: {getElementById: id => id === 'checkout-form' ? {} : id === 'barangay-custom' ? input : id === 'barangay-custom-error' ? output : null}};
  vm.runInNewContext(filterSource, context);
  assert.equal(context.window.CheckoutValidation.validateAll(), true);
  input.disabled = false;
  assert.equal(context.window.CheckoutValidation.validateAll(), false);
  input.value = 'Maru@las% 2-A/3.';
  input.setSelectionRange(input.value.length, input.value.length);
  input.dispatchEvent(event('input'));
  assert.equal(input.value, 'Marulas 2-A/3.');
  assert.equal(context.window.CheckoutValidation.validateAll(), true);
});

test('checkout payment switching uses helper-generated COD and prepaid estimate anchors', () => {
  let method = 'gcash';
  const nodes = {'card-entry': {style: {}}, 'gcash-info': {style: {}}, 'checkout-turnaround': {dataset: {cod: 'after order placement', online: 'after payment approval'}}};
  let selected;
  const context = {$: id => nodes[id], document: {querySelector: () => ({value: method})}, window: {InlineCard: {setSelected(value) { selected = value; }}}};
  vm.runInNewContext(actualFunction('togglePayment'), context);
  for (const [payment, expected] of [['gcash', 'after payment approval'], ['card', 'after payment approval'], ['cod', 'after order placement']]) {
    method = payment;
    vm.runInNewContext('togglePayment()', context);
    assert.equal(nodes['checkout-turnaround'].textContent, expected);
    assert.equal(selected, payment === 'card');
  }
});

test('checkout retains strict customer inputs and sends inline card details only to the processor', () => {
  for (const [filename, id] of [['signup.php', 'full_name'], ['contact.php', 'name'], ['includes/site-ui.php', 'site-register-name']]) {
    const source = fs.readFileSync(path.join(root, filename), 'utf8').replace(/<\?=[\s\S]*?\?>/g, 'PHP_VALUE');
    const tag = source.match(new RegExp('<input[^>]*id="' + id + '"[^>]*>'))[0];
    const regex = new RegExp('^(?:' + tag.match(/pattern="([^"]+)"/)[1] + ')$', 'v');
    assert.equal(regex.test('Pe\u00f1a'), true);
    assert.equal(regex.test("O'Connor"), true);
    assert.equal(regex.test('Anne-Marie'), true);
    assert.equal(regex.test('D\u2019Arcy'), true);
    assert.equal(regex.test('Juan@123'), false);
    assert.match(tag, /data-person-name/);
    assert.match(tag, new RegExp('aria-describedby="' + id + '-error"'));
  }
  const checkout = fs.readFileSync(path.join(root, 'checkout.php'), 'utf8');
  const entry = fs.readFileSync(path.join(root, 'includes/card-entry.php'), 'utf8');
  for (const id of ['cardholder', 'card-number', 'card-expiry', 'card-cvv']) {
    const tag = entry.match(new RegExp('<input[^>]*id="' + id + '"[^>]*>'))[0];
    assert.doesNotMatch(tag, /\bname=/, 'Card fields cannot be submitted by a native form');
    assert.match(tag, /aria-describedby=/);
  }
  assert.match(checkout, /inline_card_payments_enabled\(\)/);
  assert.match(checkout, /render_inline_card_entry\(/);
  const cardRadio = checkout.match(/<input[^>]*name="payment"[^>]*value="card"[^>]*>/)[0];
  assert.doesNotMatch(cardRadio, /\bdisabled\b/);
  const payload = actualFunction('collectFields');
  assert.doesNotMatch(payload, /card-number|card-cvv|card-expiry|cardholder|card_number|cvv|cvc/);
  assert.match(checkout, /data-online="<\?=e\(order_turnaround_text/);
  assert.ok(checkout.indexOf('src="inline-card.js') < checkout.indexOf('src="checkout-app.js'));
});

test('inline card retry handles provider failure without losing the saved order', async () => {
  const nodes = new Proxy({}, {get(target, id) { return target[id] ||= {value: 'unused', textContent: '', className: ''}; }});
  const order = {order_ref: 'SAVED-ORDER', payment_method: 'card', payment_status: 'pending', email: 'saved@example.test', phone: '09123456789'};
  let argumentsReceived;
  const context = {activeOrder: order, $: id => nodes[id], window: {WBDV_CARD_PAYMENTS_ENABLED: true, InlineCard: {async start(...args) { argumentsReceived = args; throw new Error('Provider unavailable.'); }}}};
  vm.runInNewContext(actualFunction('openCardCheckout', true), context);
  await vm.runInNewContext('openCardCheckout()', context);
  assert.equal(argumentsReceived[0], order);
  assert.equal(argumentsReceived[1].email, order.email);
  assert.equal(argumentsReceived[1].phone, order.phone);
  assert.equal(nodes['open-card-checkout'].disabled, false);
  assert.equal(nodes['open-card-checkout'].textContent, 'Complete payment');
  assert.equal(nodes['card-checkout-result'].textContent, 'Provider unavailable.');
  assert.equal(context.activeOrder, order);
});

test('old saved cards cannot open checkout when unconfigured or already approved', async () => {
  let called = false;
  const nodes = new Proxy({}, {get(target, id) { return target[id] ||= {}; }});
  const context = {activeOrder: {payment_method: 'card', payment_status: 'pending'}, $: id => nodes[id], window: {WBDV_CARD_PAYMENTS_ENABLED: false, InlineCard: {async start() { called = true; }}}};
  vm.runInNewContext(actualFunction('openCardCheckout', true), context);
  await vm.runInNewContext('openCardCheckout()', context);
  assert.equal(called, false);
  assert.equal(nodes['open-card-checkout'].disabled, true);
  context.window.WBDV_CARD_PAYMENTS_ENABLED = true;
  context.activeOrder.payment_status = 'approved';
  await vm.runInNewContext('openCardCheckout()', context);
  assert.equal(called, false);
});
