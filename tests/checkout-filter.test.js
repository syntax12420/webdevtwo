'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '..', 'checkout-validation.js'), 'utf8');

class Input extends EventTarget {
  constructor(id, value = '', maxLength = 80) {
    super();
    Object.assign(this, {id, value, maxLength, dataset: {}, attributes: {}, selectionStart: value.length, selectionEnd: value.length, selectionDirection: 'none', validationMessage: ''});
  }
  setCustomValidity(message) { this.validationMessage = message; }
  setAttribute(name, value) { this.attributes[name] = value; }
  focus() { this.focused = true; }
  setSelectionRange(start, end, direction = 'none') { this.selectionStart = start; this.selectionEnd = end; this.selectionDirection = direction; }
  setRangeText(text, start, end) {
    this.value = this.value.slice(0, start) + text + this.value.slice(end);
    this.setSelectionRange(start + text.length, start + text.length);
  }
}
function event(type, properties = {}, cancelable = false) {
  const value = new Event(type, {bubbles: true, cancelable});
  for (const [key, data] of Object.entries(properties)) Object.defineProperty(value, key, {value: data});
  return value;
}
function setup({phone = false} = {}) {
  const elements = {
    'checkout-form': {},
    'first-name': new Input('first-name', 'Juan'),
    'last-name': new Input('last-name', 'Cruz'),
    address: new Input('address', '12 Main St.', 1000),
    zip: new Input('zip', '0123', 4),
    email: new Input('email', 'juan+shop@example.com', 254),
    password: new Input('password', 'Valid!Password#123', 200)
  };
  if (phone) {
    elements.phone = new Input('phone', '09123456789', 11);
    elements.phone.type = 'tel';
  }
  for (const id of ['first-name', 'last-name', 'address', 'zip', ...(phone ? ['phone'] : [])]) elements[`${id}-error`] = {textContent: '', hidden: true};
  let timerId = 0;
  const timers = new Map();
  const context = {
    window: {}, Event,
    document: {getElementById: id => elements[id] || null},
    setTimeout(callback) { timers.set(++timerId, callback); return timerId; },
    clearTimeout(id) { timers.delete(id); }
  };
  vm.runInNewContext(source, context, {filename: 'checkout-validation.js'});
  return {
    elements, api: context.window.CheckoutValidation,
    expireNotices() { const active = [...timers.values()]; timers.clear(); active.forEach(callback => callback()); },
    insert(id, text, inputType = 'insertText', properties = {}) {
      const input = elements[id];
      const before = event('beforeinput', {inputType, data: text, ...properties}, true);
      input.dispatchEvent(before);
      if (!before.defaultPrevented) {
        const room = Math.max(0, input.maxLength - (input.value.length - (input.selectionEnd - input.selectionStart)));
        input.setRangeText(text.slice(0, room), input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(event('input', {inputType, data: text, isComposing: properties.isComposing || false}));
      }
      return before;
    },
    rawInput(id, text, start = text.length, end = start, direction = 'none', properties = {}) {
      const input = elements[id];
      input.value = text;
      input.setSelectionRange(start, end, direction);
      input.dispatchEvent(event('input', properties));
    }
  };
}

test('beforeinput blocks forbidden typed symbols while the valid value remains submittable', () => {
  const ui = setup(), input = ui.elements['first-name'];
  assert.equal(ui.insert('first-name', '@').defaultPrevented, true);
  assert.equal(input.value, 'Juan');
  assert.equal(input.selectionStart, 4);
  assert.equal(input.validationMessage, '');
  assert.equal(input.attributes['aria-invalid'], 'false');
  assert.match(ui.elements['first-name-error'].textContent, /blocked or removed/);
  assert.equal(ui.api.validateAll(), true);
  ui.expireNotices();
  assert.equal(ui.elements['first-name-error'].hidden, true);
});

test('legal Unicode letters, combining marks, spaces and normal replacements use native editing', () => {
  const ui = setup(), input = ui.elements['first-name'];
  input.setSelectionRange(0, input.value.length);
  assert.equal(ui.insert('first-name', 'Pe\u00f1a Jose\u0301').defaultPrevented, false);
  assert.equal(input.value, 'Pe\u00f1a Jose\u0301');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('entirely forbidden typing or paste preserves selected valid text', () => {
  const ui = setup(), input = ui.elements['first-name'];
  input.setSelectionRange(0, input.value.length, 'backward');
  assert.equal(ui.insert('first-name', '@').defaultPrevented, true);
  assert.equal(input.value, 'Juan');
  assert.equal(input.selectionStart, 0);
  assert.equal(input.selectionEnd, 4);
  const paste = event('paste', {clipboardData: {getData: () => '!@#'}}, true);
  input.dispatchEvent(paste);
  assert.equal(paste.defaultPrevented, true);
  assert.equal(input.value, 'Juan');
  assert.equal(input.selectionDirection, 'backward');
});

test('mixed paste is cleaned before native ZIP maxlength can discard later digits', () => {
  const ui = setup(), input = ui.elements.zip;
  input.setSelectionRange(0, 4);
  const paste = event('paste', {clipboardData: {getData: () => '1a2b3c45'}}, true);
  input.dispatchEvent(paste);
  assert.equal(paste.defaultPrevented, true);
  assert.equal(input.value, '1234');
  assert.equal(input.selectionStart, 4);
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
  assert.match(ui.elements['zip-error'].textContent, /maximum is 4 digits/);
});

test('beforeinput paste replacement preserves unselected text and places caret after inserted text', () => {
  const ui = setup(), input = ui.elements['first-name'];
  input.value = 'Ana Cruz';
  input.setSelectionRange(0, 3);
  assert.equal(ui.insert('first-name', 'Jo@n!', 'insertFromPaste').defaultPrevented, true);
  assert.equal(input.value, 'Jon Cruz');
  assert.equal(input.selectionStart, 3);
  assert.equal(input.selectionEnd, 3);
});

test('ZIP paste 10@00 keeps all four valid digits before native maxlength applies', () => {
  const ui = setup(), input = ui.elements.zip;
  input.setSelectionRange(0, input.value.length);
  const paste = event('paste', {clipboardData: {getData: () => '10@00'}}, true);
  input.dispatchEvent(paste);
  assert.equal(paste.defaultPrevented, true);
  assert.equal(input.value, '1000');
  assert.equal(input.selectionStart, 4);
  assert.equal(input.validationMessage, '');
});

test('input fallback cleans pasted/autofilled values and maps a backward selection to kept characters', () => {
  const ui = setup(), input = ui.elements['first-name'];
  ui.rawInput('first-name', 'J@u#an', 2, 5, 'backward');
  assert.equal(input.value, 'Juan');
  assert.equal(input.selectionStart, 1);
  assert.equal(input.selectionEnd, 3);
  assert.equal(input.selectionDirection, 'backward');
  assert.equal(input.validationMessage, '');
});

test('address keeps its documented punctuation while removing blocked symbols and newlines', () => {
  const ui = setup(), input = ui.elements.address;
  ui.rawInput('address', 'Unit 5-A, 12/3 Pe\u00f1a St. &%$#@!^*+\n');
  assert.equal(input.value, 'Unit 5-A, 12/3 Pe\u00f1a St. ');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('drop text is filtered through beforeinput dataTransfer when data is unavailable', () => {
  const ui = setup(), input = ui.elements.address;
  input.setSelectionRange(0, input.value.length);
  const before = event('beforeinput', {inputType: 'insertFromDrop', data: null, dataTransfer: {getData: () => '12 Main & Second'}}, true);
  input.dispatchEvent(before);
  assert.equal(before.defaultPrevented, true);
  assert.equal(input.value, '12 Main  Second');
});

test('ZIP accepts only ASCII digits and truncates to four without sticky validity', () => {
  const ui = setup(), input = ui.elements.zip;
  ui.rawInput('zip', '0a1\u06622b3c45');
  assert.equal(input.value, '0123');
  assert.equal(input.selectionStart, 4);
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('ZIP rejects a fifth typed digit but permits replacing a selected digit', () => {
  const ui = setup(), input = ui.elements.zip;
  assert.equal(ui.insert('zip', '4').defaultPrevented, true);
  assert.equal(input.value, '0123');
  input.setSelectionRange(1, 2);
  assert.equal(ui.insert('zip', '9').defaultPrevented, false);
  assert.equal(input.value, '0923');
});

test('ordinary deletion does not move the caret or erase remaining text', () => {
  const ui = setup(), input = ui.elements['first-name'];
  ui.rawInput('first-name', 'Jan', 1, 1, 'none', {inputType: 'deleteContentBackward', data: null});
  assert.equal(input.value, 'Jan');
  assert.equal(input.selectionStart, 1);
});

test('IME composition is left untouched until compositionend and retains accents', () => {
  const ui = setup(), input = ui.elements['first-name'];
  input.dispatchEvent(event('compositionstart'));
  ui.rawInput('first-name', 'Pe\u00f1a! Jose\u0301', 11, 11, 'none', {isComposing: true});
  assert.equal(input.value, 'Pe\u00f1a! Jose\u0301');
  const composing = event('beforeinput', {inputType: 'insertCompositionText', data: '!'}, true);
  input.dispatchEvent(composing);
  assert.equal(composing.defaultPrevented, false);
  input.dispatchEvent(event('compositionend'));
  assert.equal(input.value, 'Pe\u00f1a Jose\u0301');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('composition cannot be submitted midway and validation resumes afterwards', () => {
  const ui = setup(), input = ui.elements['first-name'];
  input.dispatchEvent(event('compositionstart'));
  assert.equal(ui.api.validateAll(), false);
  input.dispatchEvent(event('compositionend'));
  assert.equal(ui.api.validateAll(), true);
});

test('maxlength filtering preserves whole supplementary Unicode letters', () => {
  const ui = setup(), input = ui.elements['first-name'];
  ui.rawInput('first-name', 'A'.repeat(79) + '\u{10400}');
  assert.equal(input.value, 'A'.repeat(79));
  assert.equal(input.value.includes('\ud801'), false);
  assert.match(ui.elements['first-name-error'].textContent, /maximum is 80 characters/);
});

test('removal does not conceal a required or incomplete ZIP validation error', () => {
  const ui = setup(), input = ui.elements.zip;
  ui.rawInput('zip', 'ab!');
  assert.equal(input.value, '');
  assert.equal(input.validationMessage, 'This field is required.');
  assert.equal(input.attributes['aria-invalid'], 'true');
  assert.equal(ui.api.validateAll(), false);
  ui.expireNotices();
  assert.equal(input.validationMessage, 'This field is required.');
});

test('server field errors survive transient notice cleanup and clear after correction', () => {
  const ui = setup(), input = ui.elements['first-name'];
  ui.insert('first-name', '@');
  ui.api.showServerErrors({first_name: 'Server rejected this name.'});
  assert.equal(input.focused, true);
  assert.equal(input.validationMessage, 'Server rejected this name.');
  ui.expireNotices();
  assert.equal(input.validationMessage, 'Server rejected this name.');
  assert.equal(ui.api.validateAll(), false);
  ui.rawInput('first-name', 'Maria');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('email and password inputs remain exempt from character filtering', () => {
  const ui = setup();
  for (const id of ['email', 'password']) {
    const input = ui.elements[id], original = input.value;
    assert.equal(ui.insert(id, '!@#$%').defaultPrevented, false);
    assert.equal(input.value, original + '!@#$%');
  }
});

test('noncancelable beforeinput still receives input-event fallback filtering', () => {
  const ui = setup(), input = ui.elements['last-name'];
  const before = event('beforeinput', {inputType: 'insertText', data: '@'}, false);
  input.dispatchEvent(before);
  assert.equal(before.defaultPrevented, false);
  ui.rawInput('last-name', 'C@ruz');
  assert.equal(input.value, 'Cruz');
  assert.equal(input.validationMessage, '');
});

test('phone blocks typed letters, symbols and a twelfth digit while accepting numeric edits', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  input.value = '09';
  input.setSelectionRange(2, 2);
  assert.equal(ui.insert('phone', 'a').defaultPrevented, true);
  assert.equal(ui.insert('phone', '+').defaultPrevented, true);
  assert.equal(input.value, '09');
  assert.equal(ui.insert('phone', '123456789').defaultPrevented, false);
  assert.equal(input.value, '09123456789');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.insert('phone', '0').defaultPrevented, true);
  assert.equal(input.value, '09123456789');
  assert.match(ui.elements['phone-error'].textContent, /maximum is 11 digits/);
  assert.equal(ui.api.validateAll(), true);
});

test('phone paste removes letters and symbols before native maxlength truncation', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  input.setSelectionRange(0, input.value.length);
  const paste = event('paste', {clipboardData: {getData: () => '09a12-345 6789xyz0'}}, true);
  input.dispatchEvent(paste);
  assert.equal(paste.defaultPrevented, true);
  assert.equal(input.value, '09123456789');
  assert.equal(input.selectionStart, 11);
  assert.equal(input.validationMessage, '');
  assert.equal(input.attributes['aria-invalid'], 'false');
  assert.equal(ui.api.validateAll(), true);
  ui.expireNotices();
  assert.equal(ui.elements['phone-error'].hidden, true);
});

test('phone input fallback strips non-ASCII digits and maps the caret to remaining digits', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  ui.rawInput('phone', '09a12\u06633456789!0', 5);
  assert.equal(input.value, '09123456789');
  assert.equal(input.selectionStart, 4);
  assert.equal(input.selectionEnd, 4);
  assert.equal(input.validationMessage, '');
});

test('phone requires the 09 prefix and exactly eleven digits after filtering', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  for (const invalid of ['08123456789', '0912345678']) {
    ui.rawInput('phone', invalid);
    assert.equal(input.value, invalid);
    assert.match(input.validationMessage, /exactly 11 digits starting with 09/);
    assert.equal(input.attributes['aria-invalid'], 'true');
    assert.equal(ui.api.validateAll(), false);
  }
  ui.rawInput('phone', '09123456789');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('phone mixed replacement preserves unselected digits and the insertion caret', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  input.setSelectionRange(2, 5);
  assert.equal(ui.insert('phone', 'a987!', 'insertFromPaste').defaultPrevented, true);
  assert.equal(input.value, '09987456789');
  assert.equal(input.selectionStart, 5);
  assert.equal(input.selectionEnd, 5);
  assert.equal(input.validationMessage, '');
});

test('phone composition waits until compositionend before sanitizing', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  input.dispatchEvent(event('compositionstart'));
  ui.rawInput('phone', '09a123456789', 12, 12, 'none', {isComposing: true});
  assert.equal(input.value, '09a123456789');
  assert.equal(ui.api.validateAll(), false);
  input.dispatchEvent(event('compositionend'));
  assert.equal(input.value, '09123456789');
  assert.equal(input.selectionStart, 11);
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});

test('phone server errors remain accessible until the phone value is edited', () => {
  const ui = setup({phone: true}), input = ui.elements.phone;
  ui.api.showServerErrors({phone: 'Enter the mobile number saved with this order.'});
  assert.equal(input.focused, true);
  assert.equal(input.attributes['aria-invalid'], 'true');
  assert.match(ui.elements['phone-error'].textContent, /mobile number saved/);
  assert.equal(ui.api.validateAll(), false);
  ui.rawInput('phone', '09987654321');
  assert.equal(input.validationMessage, '');
  assert.equal(ui.api.validateAll(), true);
});
