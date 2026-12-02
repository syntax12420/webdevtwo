const test = require('node:test');
const assert = require('node:assert/strict');
const {countdownParts, initCarousel, initCountdown} = require('../home-experience.js');

class Node {
  constructor() {
    this.dataset = {}; this.attributes = {}; this.listeners = {}; this.hidden = false;
    this.textContent = ''; this.tagName = 'DIV'; this.nodes = {}; this.lists = {};
    const classes = new Set();
    this.classList = {add: value => classes.add(value),
      toggle: (value, present) => present ? classes.add(value) : classes.delete(value),
      contains: value => classes.has(value)};
  }
  querySelector(key) { return this.nodes[key] || null; }
  querySelectorAll(key) { return this.lists[key] || []; }
  setAttribute(key, value) { this.attributes[key] = value; }
  getAttribute(key) { return this.attributes[key] ?? null; }
  addEventListener(type, handler) { (this.listeners[type] ||= []).push(handler); }
  emit(type, event = {}) { for (const handler of this.listeners[type] || []) handler({target:this, ...event}); }
  contains(node) { return node === this || Object.values(this.nodes).includes(node); }
}
function environment(reduced = false) {
  const doc = new Node(); let clock = 0; let id = 0; const timers = new Map();
  const motion = new Node(); motion.matches = reduced;
  const win = {performance:{now: () => clock}, matchMedia: () => motion,
    setInterval(fn, delay) { timers.set(++id, {fn, delay}); return id; },
    clearInterval(key) { timers.delete(key); }};
  return {doc, win, motion, timers, advance(ms) { clock += ms; }, tick() {
    for (const timer of [...timers.values()]) timer.fn();
  }};
}
function carousel(reduced = false) {
  const env = environment(reduced); const root = new Node(); root.dataset.carouselInterval = '4000';
  const slides = Array.from({length:3}, (_, i) => { const node = new Node(); node.setAttribute('aria-label', 'Slide ' + (i + 1)); return node; });
  const dots = slides.map(() => { const node = new Node(); node.tagName = 'BUTTON'; return node; });
  root.lists['[data-home-slide]'] = slides; root.lists['[data-carousel-dot]'] = dots;
  for (const key of ['controls','pause','prev','next','status']) root.nodes['[data-carousel-' + key + ']'] = new Node();
  initCarousel(root, env.doc, env.win);
  return {...env, root, slides, dots, control: key => root.nodes['[data-carousel-' + key + ']']};
}
function countdown(end, server = '2026-11-30T12:00:00+08:00', start = '') {
  const env = environment(); const root = new Node();
  root.dataset.countdownEnd = end; root.dataset.countdownNow = server; root.dataset.countdownStart = start;
  for (const key of ['hours','minutes','seconds','status','deadline-verb']) root.nodes['[data-countdown-' + key + ']'] = new Node();
  initCountdown(root, env.doc, env.win);
  return {...env, root, text: key => root.nodes['[data-countdown-' + key + ']'].textContent};
}

test('carousel rotates on a four-second schedule and keeps inactive links inert', () => {
  const ui = carousel();
  assert.equal([...ui.timers.values()][0].delay, 4000);
  assert.equal(ui.slides[0].inert, false); assert.equal(ui.slides[1].inert, true);
  ui.tick();
  assert.equal(ui.slides[1].classList.contains('is-active'), true);
  assert.equal(ui.slides[0].getAttribute('aria-hidden'), 'true');
  assert.equal(ui.dots[1].getAttribute('aria-current'), 'true');
  assert.equal(ui.control('status').textContent, '');
});
test('manual controls wrap, select dots, and announce the chosen collection', () => {
  const ui = carousel();
  ui.control('prev').emit('click'); assert.equal(ui.slides[2].inert, false);
  ui.dots[1].emit('click'); assert.equal(ui.slides[1].inert, false);
  ui.control('next').emit('click'); assert.equal(ui.control('status').textContent, 'Slide 3');
});
test('hover and keyboard focus pause rotation until both are clear', () => {
  const ui = carousel();
  ui.root.emit('mouseenter'); assert.equal(ui.timers.size, 0);
  ui.root.emit('focusin'); ui.root.emit('mouseleave'); assert.equal(ui.timers.size, 0);
  ui.root.emit('focusout', {relatedTarget:null}); assert.equal(ui.timers.size, 1);
  ui.control('pause').emit('click'); assert.equal(ui.timers.size, 0);
  ui.root.emit('mouseleave'); assert.equal(ui.timers.size, 0);
  ui.control('pause').emit('click'); assert.equal(ui.timers.size, 1);
});
test('hidden tabs pause and reduced-motion preference defaults to manual browsing', () => {
  const ui = carousel(true);
  assert.equal(ui.timers.size, 0); assert.equal(ui.control('pause').textContent, 'Play');
  ui.control('pause').emit('click'); assert.equal(ui.timers.size, 1);
  ui.doc.hidden = true; ui.doc.emit('visibilitychange'); assert.equal(ui.timers.size, 0);
  ui.doc.hidden = false; ui.doc.emit('visibilitychange'); assert.equal(ui.timers.size, 1);
  ui.motion.emit('change', {matches:true}); assert.equal(ui.timers.size, 0);
});
test('arrow keys work on the carousel without overriding a focused link', () => {
  const ui = carousel(); let prevented = 0;
  ui.root.emit('keydown', {key:'ArrowRight', preventDefault:() => prevented++});
  assert.equal(ui.slides[1].inert, false); assert.equal(prevented, 1);
  ui.root.emit('keydown', {target:{tagName:'A'}, key:'ArrowRight', preventDefault:() => prevented++});
  assert.equal(ui.slides[1].inert, false); assert.equal(prevented, 1);
});
test('countdown handles long durations and clamps expiry to zero', () => {
  assert.deepEqual(countdownParts(90061000, 0), {hours:'25', minutes:'01', seconds:'01', ended:false});
  assert.deepEqual(countdownParts(1000, 1001), {hours:'00', minutes:'00', seconds:'00', ended:true});
});
test('countdown uses the fixed server deadline and stops instead of restarting', () => {
  const ui = countdown('2026-11-30T12:00:03+08:00');
  assert.equal(ui.text('seconds'), '03');
  ui.advance(2000); ui.tick(); assert.equal(ui.text('seconds'), '01');
  ui.advance(1000); ui.tick();
  assert.equal(ui.root.dataset.countdownState, 'ended');
  assert.equal(ui.text('status'), 'This sale has ended');
  assert.equal(ui.text('deadline-verb'), 'Ended'); assert.equal(ui.timers.size, 0);
});
test('tab resumption and a fresh page calculate remaining time without extending the sale', () => {
  const ui = countdown('2026-11-30T13:00:00+08:00');
  ui.doc.hidden = true; ui.doc.emit('visibilitychange'); assert.equal(ui.timers.size, 0);
  ui.advance(3600000); ui.doc.hidden = false; ui.doc.emit('visibilitychange');
  assert.equal(ui.text('status'), 'This sale has ended');
  const reload = countdown('2026-11-30T13:00:00+08:00', '2026-11-30T12:30:00+08:00');
  assert.equal(reload.text('hours'), '00'); assert.equal(reload.text('minutes'), '30');
});
test('unconfigured campaign shows coming soon and never starts a timer', () => {
  const ui = countdown('');
  assert.equal(ui.text('status'), 'Coming soon'); assert.equal(ui.text('seconds'), '00');
  assert.equal(ui.timers.size, 0);
});

test('scheduled sale ticks toward opening, switches to its closing deadline, then stops', () => {
  const ui = countdown('2026-12-02T00:00:05+08:00', '2026-12-01T23:59:57+08:00', '2026-12-02T00:00:00+08:00');
  assert.equal(ui.root.dataset.countdownState, 'scheduled');
  assert.equal(ui.text('status'), 'Sale starts in');
  assert.equal(ui.text('seconds'), '03');
  assert.equal(ui.text('deadline-verb'), 'Ends');
  assert.equal([...ui.timers.values()][0].delay, 1000);
  ui.advance(1000); ui.tick(); assert.equal(ui.text('seconds'), '02');
  ui.advance(2000); ui.tick();
  assert.equal(ui.root.dataset.countdownState, 'active');
  assert.equal(ui.text('status'), 'Time remaining');
  assert.equal(ui.text('seconds'), '05');
  assert.equal(ui.timers.size, 1);
  ui.advance(5000); ui.tick();
  assert.equal(ui.text('seconds'), '00');
  assert.equal(ui.text('status'), 'This sale has ended');
  assert.equal(ui.text('deadline-verb'), 'Ended');
  assert.equal(ui.timers.size, 0);
});

test('PHT campaign shows total hours to the fixed December 12 deadline regardless of client timezone', () => {
  const ui = countdown('2026-12-12T23:59:00+08:00', '2026-12-01T16:00:00Z', '2026-12-02T00:00:00+08:00');
  assert.equal(ui.root.dataset.countdownState, 'active');
  assert.equal(ui.text('hours'), '263');
  assert.equal(ui.text('minutes'), '59');
  assert.equal(ui.text('seconds'), '00');
  ui.advance(1000); ui.tick();
  assert.equal(ui.text('minutes'), '58'); assert.equal(ui.text('seconds'), '59');
});

test('resuming a hidden page across opening uses elapsed server time and retains the deadline', () => {
  const ui = countdown('2026-12-02T00:10:00+08:00', '2026-12-01T23:59:59+08:00', '2026-12-02T00:00:00+08:00');
  ui.doc.hidden = true; ui.doc.emit('visibilitychange');
  assert.equal(ui.timers.size, 0);
  ui.advance(61000); ui.doc.hidden = false; ui.doc.emit('visibilitychange');
  assert.equal(ui.root.dataset.countdownState, 'active');
  assert.equal(ui.text('minutes'), '09'); assert.equal(ui.text('seconds'), '00');
  const reload = countdown('2026-12-02T00:10:00+08:00', '2026-12-02T00:01:00+08:00', '2026-12-02T00:00:00+08:00');
  assert.equal(reload.text('minutes'), ui.text('minutes'));
  assert.equal(reload.text('seconds'), ui.text('seconds'));
});

test('invalid or inverted opening schedules cannot imply an active sale', () => {
  for (const start of ['invalid','2026-12-12T23:59:00+08:00','2026-12-13T00:00:00+08:00']) {
    const ui = countdown('2026-12-12T23:59:00+08:00', '2026-12-01T12:00:00+08:00', start);
    assert.equal(ui.root.dataset.countdownState, 'coming-soon');
    assert.equal(ui.text('status'), 'Coming soon');
    assert.equal(ui.text('hours'), '00'); assert.equal(ui.timers.size, 0);
  }
});
