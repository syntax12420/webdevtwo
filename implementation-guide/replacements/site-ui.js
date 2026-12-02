(() => {
  'use strict';
  const authDialog = document.getElementById('site-auth-dialog');
  const signoutDialog = document.getElementById('site-signout-dialog');
  let lastOpener = null;
  let signoutOpener = null;
  const byId = (id) => document.getElementById(id);

  function clearFeedback(view) {
    const output = document.querySelector(`[data-auth-feedback="${view}"]`);
    if (output) { output.textContent = ''; output.hidden = true; }
  }
  function selectAuthView(view) {
    if (!authDialog) return;
    const active = view === 'register' ? 'register' : 'login';
    document.querySelectorAll('[data-auth-panel]').forEach((panel) => { panel.hidden = panel.dataset.authPanel !== active; });
    document.querySelectorAll('[data-auth-view]').forEach((tab) => {
      const selected = tab.dataset.authView === active;
      tab.setAttribute('aria-selected', selected ? 'true' : 'false');
      tab.tabIndex = selected ? 0 : -1;
    });
    const title = byId('site-auth-dialog-title');
    const intro = byId('site-auth-dialog-intro');
    if (title) title.textContent = active === 'register' ? 'Create your account' : 'Welcome back';
    if (intro) intro.textContent = active === 'register'
      ? 'Create a customer account to keep your cart and order history available across sessions.'
      : 'Sign in to access your account and saved cart.';
    clearFeedback(active);
  }
  function openAuth(view, next, opener) {
    if (!authDialog) return false;
    lastOpener = opener || document.activeElement;
    const nextInput = authDialog.querySelector('form[data-auth-form="login"] input[name="next"]');
    if (nextInput) nextInput.value = next || 'index.php';
    selectAuthView(view);
    if (!authDialog.open) authDialog.showModal();
    const target = view === 'register' ? byId('site-register-name') : byId('site-login-email');
    window.requestAnimationFrame(() => target?.focus());
    return true;
  }
  function closeDialog(dialog, opener) {
    if (dialog?.open) dialog.close();
    const focusTarget = opener || lastOpener;
    if (focusTarget && focusTarget.isConnected && typeof focusTarget.focus === 'function') {
      window.requestAnimationFrame(() => focusTarget.focus({ preventScroll: true }));
    }
  }
  function openSignout(opener) {
    if (!signoutDialog) return false;
    signoutOpener = opener || document.activeElement;
    if (!signoutDialog.open) signoutDialog.showModal();
    signoutDialog.querySelector('[data-dialog-close]')?.focus();
    return true;
  }

  document.addEventListener('click', (event) => {
    const orderToggle = event.target.closest?.('[data-order-panel-toggle]');
    if (orderToggle) {
      const panel = byId(orderToggle.dataset.orderPanelToggle);
      if (!panel) return;
      const opening = panel.hidden;
      const row = orderToggle.closest('tr');
      if (opening && row) {
        row.querySelectorAll('.order-action-panel').forEach((otherPanel) => {
          if (otherPanel === panel) return;
          otherPanel.hidden = true;
          const otherToggle = row.querySelector(`[data-order-panel-toggle=\"${otherPanel.id}\"]`);
          otherToggle?.setAttribute('aria-expanded', 'false');
        });
      }
      panel.hidden = !opening;
      orderToggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
      if (opening) {
        window.requestAnimationFrame(() => {
          const focusable = panel.querySelector('input:not([type=hidden]), select, textarea, button, a[href]');
          if (focusable) focusable.focus({ preventScroll: true });
          else panel.focus({ preventScroll: true });
        });
      }
      return;
    }
    const switchButton = event.target.closest?.('[data-auth-view], [data-auth-switch]');
    if (switchButton && authDialog) {
      event.preventDefault();
      selectAuthView(switchButton.dataset.authView || switchButton.dataset.authSwitch);
      const focusTarget = (switchButton.dataset.authView || switchButton.dataset.authSwitch) === 'register'
        ? byId('site-register-name') : byId('site-login-email');
      window.requestAnimationFrame(() => focusTarget?.focus());
      return;
    }
    const closeButton = event.target.closest?.('[data-dialog-close]');
    if (closeButton) {
      const parentDialog = closeButton.closest('dialog');
      event.preventDefault();
      closeDialog(parentDialog, parentDialog === signoutDialog ? signoutOpener : lastOpener);
      return;
    }
    const anchor = event.target.closest?.('a[href]');
    if (!anchor || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || anchor.target === '_blank' || anchor.hasAttribute('download')) return;
    let destination;
    try { destination = new URL(anchor.href, window.location.href); } catch { return; }
    if (destination.origin !== window.location.origin) return;
    const leaf = destination.pathname.split('/').filter(Boolean).pop() || '';
    if (leaf === 'login.php' && authDialog) {
      event.preventDefault();
      openAuth('login', destination.searchParams.get('next') || 'index.php', anchor);
    } else if (leaf === 'signup.php' && authDialog) {
      event.preventDefault();
      openAuth('register', 'index.php', anchor);
    } else if (leaf === 'logout.php' && signoutDialog) {
      event.preventDefault();
      openSignout(anchor);
    }
  });

  [authDialog, signoutDialog].forEach((dialog) => {
    if (!dialog) return;
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog) closeDialog(dialog, dialog === signoutDialog ? signoutOpener : lastOpener);
    });
    dialog.addEventListener('close', () => {
      const focusTarget = dialog === signoutDialog ? signoutOpener : lastOpener;
      if (focusTarget && focusTarget.isConnected) window.requestAnimationFrame(() => focusTarget.focus({ preventScroll: true }));
    });
  });
  authDialog?.addEventListener('keydown', (event) => {
    const currentTab = event.target.closest?.('[role="tab"][data-auth-view]');
    if (!currentTab || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const tabs = [...authDialog.querySelectorAll('[role="tab"][data-auth-view]')];
    const currentIndex = tabs.indexOf(currentTab);
    const nextIndex = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
      : (currentIndex + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    const nextTab = tabs[nextIndex];
    if (nextTab) {
      selectAuthView(nextTab.dataset.authView);
      nextTab.focus();
    }
  });

  async function submitAuth(form) {
    const view = form.dataset.authForm;
    const feedback = document.querySelector(`[data-auth-feedback="${view}"]`);
    const submitButton = form.querySelector('button[type="submit"]');
    const originalLabel = submitButton?.textContent || (view === 'register' ? 'Create Account' : 'Sign In');
    if (submitButton) { submitButton.disabled = true; submitButton.textContent = view === 'register' ? 'Creating account…' : 'Signing in…'; }
    form.setAttribute('aria-busy', 'true');
    if (feedback) { feedback.textContent = ''; feedback.hidden = true; }
    try {
      const response = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        redirect: 'follow',
        headers: { 'Accept': 'text/html,application/xhtml+xml' }
      });
      const requestedPath = new URL(form.action, window.location.href).pathname;
      const finalUrl = new URL(response.url, window.location.href);
      // Existing PHP handlers remain authoritative: successful authentication
      // redirects away from login.php/signup.php; failures render their normal form.
      if (response.redirected && finalUrl.pathname !== requestedPath) {
        window.location.assign(finalUrl.href);
        return;
      }
      const html = await response.text();
      const parsed = new DOMParser().parseFromString(html, 'text/html');
      let message = parsed.querySelector('.form-alert[role="alert"]')?.textContent?.trim() || '';
      const responseMessage = parsed.body?.textContent?.trim() || '';
      if (response.status === 419 || (response.status === 403 && responseMessage.startsWith('Your session token has expired.'))) {
        message = 'Your session token has expired. Refresh the page and try again.';
      }
      if (!response.ok && !message) message = 'The request could not be completed. Please try again.';
      if (!message) message = view === 'register'
        ? 'Registration could not be completed. Please check your details and try again.'
        : 'Sign-in could not be completed. Please check your details and try again.';
      if (feedback) { feedback.textContent = message; feedback.hidden = false; }
      const invalidInput = view === 'register' ? byId('site-register-name') : byId('site-login-email');
      invalidInput?.focus();
    } catch (_error) {
      if (feedback) {
        feedback.textContent = 'Could not reach the server. Check your connection and try again.';
        feedback.hidden = false;
      }
    } finally {
      if (submitButton && document.contains(submitButton)) { submitButton.disabled = false; submitButton.textContent = originalLabel; }
      form.removeAttribute('aria-busy');
    }
  }
  document.querySelectorAll('form[data-auth-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      if (!form.reportValidity()) return;
      submitAuth(form);
    });
  });
})();
