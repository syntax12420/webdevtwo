'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '..', 'password-ui.js'), 'utf8');

class Element extends EventTarget {
  constructor(tag, document) {
    super();
    Object.assign(this, {tagName: tag.toUpperCase(), ownerDocument: document, children: [], parentElement: null,
      attributes: {}, dataset: {}, id: '', value: '', defaultValue: '', type: '', selectionStart: 0,
      selectionEnd: 0, selectionDirection: 'none', validationMessage: ''});
  }
  append(...elements) {
    for (const element of elements) {
      if (element.parentElement) element.parentElement.children.splice(element.parentElement.children.indexOf(element), 1);
      element.parentElement = this;
      this.children.push(element);
    }
  }
  replaceWith(element) {
    const parent = this.parentElement;
    parent.children.splice(parent.children.indexOf(this), 1, element);
    element.parentElement = parent;
    this.parentElement = null;
  }
  setAttribute(name, value) {
    this.attributes[name] = String(value);
    if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = String(value);
  }
  hasAttribute(name) { return Object.hasOwn(this.attributes, name); }
  getAttribute(name) { return this.attributes[name] ?? null; }
  contains(element) { return this === element || this.children.some(child => child.contains(element)); }
  closest(tag) {
    for (let current = this; current; current = current.parentElement) if (current.tagName === tag.toUpperCase()) return current;
    return null;
  }
  get form() { return this.closest('form'); }
  focus() { this.ownerDocument.activeElement = this; }
  setSelectionRange(start, end, direction) { Object.assign(this, {selectionStart: start, selectionEnd: end, selectionDirection: direction}); }
  setCustomValidity(message) { this.validationMessage = message; }
  reportValidity() { this.validationReported = true; return !this.validationMessage; }
  querySelectorAll(selector) {
    const all = this.children.flatMap(child => [child, ...child.querySelectorAll('*')]);
    if (selector === '*') return all;
    if (selector === 'input[data-password-toggle]') return all.filter(child => child.tagName === 'INPUT' && child.hasAttribute('data-password-toggle'));
    return all.filter(child => child.tagName === selector.toUpperCase());
  }
  reset() {
    const event = new Event('reset', {cancelable: true});
    this.dispatchEvent(event);
    if (!event.defaultPrevented) for (const input of this.querySelectorAll('input')) input.value = input.defaultValue;
  }
}
function setup() {
  const document = new Element('document', null);
  document.ownerDocument = document;
  document.createElement = tag => new Element(tag, document);
  document.getElementById = id => document.querySelectorAll('*').find(element => element.id === id) || null;
  const window = new EventTarget();
  const signup = document.createElement('form');
  const dialog = document.createElement('dialog');
  const login = document.createElement('form');
  const change = document.createElement('form');
  document.append(signup, dialog, change);
  dialog.append(login);
  function field(form, id, value, policy = false, match = '') {
    const input = document.createElement('input');
    Object.assign(input, {id, type: 'password', value, defaultValue: value, selectionStart: value.length, selectionEnd: value.length});
    input.setAttribute('data-password-toggle', '');
    input.setAttribute('data-password-label', id.replaceAll('_', ' '));
    if (policy) input.setAttribute('data-password-policy', '');
    if (match) input.setAttribute('data-password-match', match);
    form.append(input);
    return input;
  }
  const password = field(signup, 'password', 'abcdefghijkl', true);
  const confirm = field(signup, 'confirm_password', 'abcdefghijkl', true, 'password');
  const legacy = field(login, 'login_password', 'admin123');
  const current = field(change, 'current_password', 'admin123');
  const next = field(change, 'new_password', 'mnopqrstuvwx', true);
  const nextConfirm = field(change, 'confirm_new_password', 'mnopqrstuvwx', true, 'new_password');
  const cvv = document.createElement('input');
  Object.assign(cvv, {id: 'card-cvv', type: 'password', value: '123'});
  document.append(cvv);
  vm.runInNewContext(source, {document, window, TextEncoder, queueMicrotask}, {filename: 'password-ui.js'});
  const button = input => input.parentElement.children.find(element => element.tagName === 'BUTTON');
  const click = input => button(input).dispatchEvent(new Event('click', {cancelable: true}));
  const enter = (input, value) => { input.value = value; input.dispatchEvent(new Event('input')); };
  return {document, window, signup, dialog, login, change, password, confirm, legacy, current, next, nextConfirm, cvv, button, click, enter};
}

test('each clickable eye toggles only its own field and exposes accessible state', () => {
  const ui = setup();
  for (const input of [ui.password, ui.confirm, ui.legacy, ui.current, ui.next, ui.nextConfirm]) {
    const button = ui.button(input);
    assert.equal(button.type, 'button');
    assert.equal(button.getAttribute('aria-controls'), input.id);
    assert.equal(button.getAttribute('aria-pressed'), 'false');
    assert.match(button.getAttribute('aria-label'), /^Show /);
    assert.match(button.innerHTML, /<svg.*aria-hidden="true"/);
  }
  ui.click(ui.password);
  assert.equal(ui.password.type, 'text');
  assert.equal(ui.confirm.type, 'password');
  assert.equal(ui.button(ui.password).getAttribute('aria-pressed'), 'true');
  assert.match(ui.button(ui.password).getAttribute('aria-label'), /^Hide /);
  ui.click(ui.confirm);
  ui.click(ui.password);
  assert.equal(ui.password.type, 'password');
  assert.equal(ui.confirm.type, 'text');
  assert.equal(ui.cvv.type, 'password');
  assert.equal(ui.cvv.parentElement, ui.document, 'card security field is never enhanced');
});

test('pointer clicks preserve input focus/caret and keyboard clicks retain button focus', () => {
  const ui = setup(), button = ui.button(ui.password);
  ui.password.focus();
  ui.password.setSelectionRange(2, 7, 'backward');
  const down = new Event('pointerdown', {cancelable: true});
  button.dispatchEvent(down);
  assert.equal(down.defaultPrevented, true);
  ui.click(ui.password);
  assert.equal(ui.document.activeElement, ui.password);
  assert.equal(ui.password.selectionStart, 2);
  assert.equal(ui.password.selectionEnd, 7);
  assert.equal(ui.password.selectionDirection, 'backward');
  button.focus();
  ui.click(ui.password);
  assert.equal(ui.document.activeElement, button);
});

test('form reset, modal close and pagehide return revealed passwords to hidden', async () => {
  const ui = setup();
  ui.click(ui.password); ui.click(ui.confirm); ui.click(ui.legacy);
  ui.signup.reset();
  assert.equal(ui.password.type, 'password');
  assert.equal(ui.confirm.type, 'password');
  assert.equal(ui.legacy.type, 'text');
  ui.dialog.dispatchEvent(new Event('close'));
  assert.equal(ui.legacy.type, 'password');
  ui.click(ui.next); ui.click(ui.current);
  ui.window.dispatchEvent(new Event('pagehide'));
  assert.equal(ui.next.type, 'password');
  assert.equal(ui.current.type, 'password');
  await Promise.resolve();
  assert.equal(ui.password.validationMessage, '');
});

test('new password policy counts Unicode characters, bounds UTF-8 bytes and checks confirmation', () => {
  const ui = setup();
  for (const value of ['a'.repeat(11), 'ñ'.repeat(11), '🙂'.repeat(11)]) {
    ui.enter(ui.password, value);
    assert.match(ui.password.validationMessage, /at least 12/);
  }
  for (const value of ['a'.repeat(12), 'ñ'.repeat(12), '🙂'.repeat(12), 'a'.repeat(72), '🙂'.repeat(18)]) {
    ui.enter(ui.password, value);
    assert.equal(ui.password.validationMessage, '', value);
  }
  for (const value of ['a'.repeat(73), '🙂'.repeat(19)]) {
    ui.enter(ui.password, value);
    assert.match(ui.password.validationMessage, /too long/);
  }
  ui.enter(ui.password, '  valid password!  ');
  assert.equal(ui.password.value, '  valid password!  ', 'password content is not trimmed or filtered');
  ui.enter(ui.confirm, 'a different password');
  assert.match(ui.confirm.validationMessage, /do not match/);
  ui.enter(ui.confirm, ui.password.value);
  assert.equal(ui.confirm.validationMessage, '');
  ui.enter(ui.password, 'null-password\0');
  assert.match(ui.password.validationMessage, /valid password/);
  assert.equal(ui.legacy.validationMessage, '', 'legacy sign-in password gets no new minimum policy');
});

test('invalid submission is stopped before a later AJAX listener can send the form', () => {
  const ui = setup();
  let requests = 0;
  ui.signup.addEventListener('submit', () => ++requests);
  ui.enter(ui.password, '🙂'.repeat(11));
  const invalid = new Event('submit', {cancelable: true});
  ui.signup.dispatchEvent(invalid);
  assert.equal(invalid.defaultPrevented, true);
  assert.equal(requests, 0);
  assert.equal(ui.password.validationReported, true);
  ui.enter(ui.password, 'abcdefghijkl');
  ui.enter(ui.confirm, 'abcdefghijkl');
  ui.signup.dispatchEvent(new Event('submit', {cancelable: true}));
  assert.equal(requests, 1);
});

test('auth templates mark only account passwords and provide a real recovery destination', () => {
  const root = path.join(__dirname, '..');
  for (const file of ['signup.php','change-password.php','reset-password.php','includes/site-ui.php']) {
    const text = fs.readFileSync(path.join(root, file), 'utf8');
    assert.match(text, /minlength="12" maxlength="72"/);
    assert.doesNotMatch(text, /minlength="10"/);
  }
  for (const file of ['login.php','includes/site-ui.php']) {
    const text = fs.readFileSync(path.join(root, file), 'utf8');
    assert.match(text, /href="forgot-password.php">Forgot your password\?/);
  }
  assert.match(fs.readFileSync(path.join(root, 'forgot-password.php'), 'utf8'), /does not send password reset emails automatically/);
});
