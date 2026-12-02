/* Homepage presentation only. Authentication, cart, and pricing remain in their existing modules. */
(() => {
  'use strict';

  function countdownParts(deadline, now) {
    const remaining = Math.max(0, Math.ceil((deadline - now) / 1000));
    return {
      hours: String(Math.floor(remaining / 3600)).padStart(2, '0'),
      minutes: String(Math.floor(remaining % 3600 / 60)).padStart(2, '0'),
      seconds: String(remaining % 60).padStart(2, '0'),
      ended: remaining === 0
    };
  }

  function initCarousel(root, doc, win) {
    const slides = [...root.querySelectorAll('[data-home-slide]')];
    const dots = [...root.querySelectorAll('[data-carousel-dot]')];
    const controls = root.querySelector('[data-carousel-controls]');
    const pause = root.querySelector('[data-carousel-pause]');
    const status = root.querySelector('[data-carousel-status]');
    if (!slides.length || !controls || !pause) return;
    const motion = win.matchMedia ? win.matchMedia('(prefers-reduced-motion: reduce)') : null;
    let userPaused = Boolean(motion?.matches);
    let hovered = false;
    let focused = false;
    let index = 0;
    let interval = null;
    const delay = Math.max(4000, Number(root.dataset.carouselInterval) || 4000);
    const sync = () => {
      if (interval !== null) win.clearInterval(interval);
      interval = null;
      if (!userPaused && !hovered && !focused && !doc.hidden && slides.length > 1) {
        interval = win.setInterval(() => show(index + 1, false), delay);
      }
      pause.textContent = userPaused ? 'Play' : 'Pause';
      pause.setAttribute('aria-label', userPaused ? 'Play automatic slides' : 'Pause automatic slides');
      pause.setAttribute('aria-pressed', String(userPaused));
    };
    const show = (next, announce = true) => {
      index = (next + slides.length) % slides.length;
      slides.forEach((slide, i) => {
        slide.hidden = false;
        slide.classList.toggle('is-active', i === index);
        slide.setAttribute('aria-hidden', String(i !== index));
        slide.inert = i !== index;
      });
      dots.forEach((dot, i) => dot.setAttribute('aria-current', String(i === index)));
      if (announce && status) status.textContent = slides[index].getAttribute('aria-label') || 'Collection ' + (index + 1);
    };
    const move = next => { show(next); sync(); };
    root.querySelector('[data-carousel-prev]')?.addEventListener('click', () => move(index - 1));
    root.querySelector('[data-carousel-next]')?.addEventListener('click', () => move(index + 1));
    dots.forEach((dot, i) => dot.addEventListener('click', () => move(i)));
    pause.addEventListener('click', () => { userPaused = !userPaused; sync(); });
    root.addEventListener('mouseenter', () => { hovered = true; sync(); });
    root.addEventListener('mouseleave', () => { hovered = false; sync(); });
    root.addEventListener('focusin', () => { focused = true; sync(); });
    root.addEventListener('focusout', event => {
      focused = Boolean(event.relatedTarget && root.contains(event.relatedTarget));
      sync();
    });
    root.addEventListener('keydown', event => {
      if (event.target !== root && event.target?.tagName !== 'BUTTON') return;
      if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        event.preventDefault();
        move(index + (event.key === 'ArrowRight' ? 1 : -1));
      }
    });
    doc.addEventListener('visibilitychange', sync);
    motion?.addEventListener?.('change', event => {
      if (event.matches) userPaused = true;
      sync();
    });
    root.tabIndex = 0;
    controls.hidden = false;
    root.classList.add('is-enhanced');
    show(0, false);
    sync();
  }

  function initCountdown(root, doc, win) {
    const deadline = Date.parse(root.dataset.countdownEnd || '');
    const startRaw = root.dataset.countdownStart || '';
    const startsAt = Date.parse(startRaw);
    const configured = Number.isFinite(deadline)
      && (!startRaw || (Number.isFinite(startsAt) && startsAt < deadline));
    const serverNow = Date.parse(root.dataset.countdownNow || '');
    const now = win.performance?.now ? () => win.performance.now() : () => Date.now();
    const bootTime = now();
    const responseStart = win.performance?.getEntriesByType?.('navigation')?.[0]?.responseStart;
    // Include time spent loading the page/scripts after the server response.
    const startedAt = Number.isFinite(responseStart) && responseStart >= 0 && responseStart <= bootTime
      ? responseStart : bootTime;
    const epoch = Number.isFinite(serverNow) ? serverNow : Date.now();
    const fields = ['hours', 'minutes', 'seconds'].map(part => root.querySelector('[data-countdown-' + part + ']'));
    const status = root.querySelector('[data-countdown-status]');
    let interval = null;
    let ended = !configured;
    const paint = () => {
      const currentTime = epoch + Math.max(0, now() - startedAt);
      const scheduled = configured && Number.isFinite(startsAt) && currentTime < startsAt;
      const parts = countdownParts(configured ? (scheduled ? startsAt : deadline) : 0, currentTime);
      ['hours', 'minutes', 'seconds'].forEach((part, i) => { if (fields[i]) fields[i].textContent = parts[part]; });
      const state = !configured ? 'coming-soon' : scheduled ? 'scheduled' : parts.ended ? 'ended' : 'active';
      ended = !configured || state === 'ended';
      root.dataset.countdownState = state;
      if (status) {
        const text = state === 'coming-soon' ? 'Coming soon' : state === 'scheduled' ? 'Sale starts in' : state === 'ended' ? 'This sale has ended' : 'Time remaining';
        if (status.textContent !== text) status.textContent = text;
      }
      const verb = root.querySelector('[data-countdown-deadline-verb]');
      if (verb) verb.textContent = state === 'ended' ? 'Ended' : 'Ends';
      if (ended && interval !== null) { win.clearInterval(interval); interval = null; }
    };
    const sync = () => {
      if (interval !== null) win.clearInterval(interval);
      interval = null;
      paint();
      if (!ended && !doc.hidden) interval = win.setInterval(paint, 1000);
    };
    doc.addEventListener('visibilitychange', sync);
    sync();
  }

  if (typeof module !== 'undefined' && module.exports) module.exports = {countdownParts, initCarousel, initCountdown};
  if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    document.querySelectorAll('[data-home-carousel]').forEach(root => initCarousel(root, document, window));
    document.querySelectorAll('[data-countdown-end]').forEach(root => initCountdown(root, document, window));
  }
})();
