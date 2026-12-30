// A return from Hub checks the latest decision with a GET. Never replay a proof
// POST or replace an in-progress form, its CSRF token, focus or disclosure state.
(() => {
  let current, validTimer;
  const getPanel = () => document.getElementById('hh-ownership');
  const watchValidity = panel => {
    clearTimeout(validTimer);
    if (panel.dataset.ownershipStatus !== 'active') return;
    const seconds = Number(panel.querySelector('time')?.dataset.validSeconds);
    validTimer = setTimeout(() => {
      if (panel.isConnected) show(panel, null);
    }, Math.max(0, seconds || 0) * 1000);
  };
  const show = (panel, updated) => {
    const next = updated?.dataset.ownershipStatus;
    const label = updated?.querySelector('.hh-status');
    const detail = updated?.querySelector('.hh-description');
    const valid = label && detail && (next === 'inactive' ||
      (next === 'active' && Number(detail.querySelector('time')?.dataset.validSeconds) > 0));
    const state = valid ? next : 'unknown';
    const badge = panel.querySelector('.hh-status');
    badge.className = 'hh-status hh-' + state;
    badge.textContent = valid ? label.textContent : panel.dataset.unknown;
    const message = panel.querySelector('.hh-description');
    if (valid) message.replaceChildren(...detail.childNodes);
    else {
      const explanation = document.createElement('p');
      explanation.textContent = panel.dataset.retry;
      message.replaceChildren(explanation);
    }
    const summary = panel.querySelector('[data-repeat]');
    summary.textContent = state === 'active' ? summary.dataset.repeat : summary.dataset.request;
    const answer = panel.querySelector('.hh-verification');
    if (answer && state === 'active' && !answer.contains(document.activeElement)) answer.open = false;
    panel.dataset.ownershipStatus = state;
    watchValidity(panel);
  };
  const refresh = async () => {
    const panel = getPanel();
    if (!panel || document.hidden || !new URLSearchParams(location.search).has('hub')) return;
    current?.abort();
    const controller = new AbortController();
    current = controller;
    const timeout = setTimeout(() => controller.abort(), 10000);
    let updated = null;
    try {
      const result = await fetch('?hub', {
        signal: controller.signal, cache: 'no-store', credentials: 'same-origin', redirect: 'error',
      });
      if (result.ok && result.headers.get('content-type')?.includes('text/html')) {
        updated = new DOMParser().parseFromString(await result.text(), 'text/html').getElementById('hh-ownership');
      }
    } catch {
      // Network errors, timeouts and redirects all invalidate an older success.
    } finally {
      clearTimeout(timeout);
      if (panel.isConnected && current === controller) show(panel, controller.signal.aborted ? null : updated);
    }
  };
  // A suspended browser can resume before its timers run. Check wall time as
  // well as the timer, both when returning and before app.js can copy a value.
  const deadlines = new WeakMap();
  const expireResponse = (panel, timerFired = false) => {
    const input = panel.querySelector('#hh-response');
    if (!input || input.disabled) return false;
    const deadline = deadlines.get(input);
    if (!timerFired && deadline && Date.now() < deadline.until) return false;
    clearTimeout(deadline?.timer);
    deadlines.delete(input);
    const hint = panel.querySelector('#hh-return');
    hint.textContent = hint.dataset.expired;
    input.value = input.defaultValue = '';
    input.disabled = true;
    panel.querySelector('[data-copy-target="hh-response"]').disabled = true;
    if (panel.dataset.ownershipStatus === 'pending') show(panel, null);
    return true;
  };
  const initialize = () => {
    const panel = getPanel();
    if (!panel || panel.dataset.statusReady) return;
    panel.dataset.statusReady = '1';
    watchValidity(panel);
    // The request was issued in Hub before the response was generated, so
    // five minutes is an upper bound. Only Hub decides whether to accept it.
    const input = panel.querySelector('#hh-response');
    if (input) {
      const lifetime = 300000;
      const until = Date.now() + lifetime;
      const timer = setTimeout(() => {
        if (!input.isConnected) return;
        const pending = panel.dataset.ownershipStatus === 'pending';
        if (expireResponse(panel, true) && pending) void refresh();
      }, lifetime);
      deadlines.set(input, { until, timer });
    }
  };
  const guardCopy = event => {
    const panel = getPanel();
    if (!panel || !(event.target instanceof Element) || !panel.contains(event.target)) return;
    const selector = event.type === 'copy' ? '#hh-response' : '[data-copy-target="hh-response"]';
    if (!event.target.closest(selector)) return;
    expireResponse(panel);
    if (panel.querySelector('#hh-response')?.disabled) {
      event.preventDefault();
      event.stopImmediatePropagation();
    }
  };
  document.addEventListener('click', guardCopy, true);
  document.addEventListener('copy', guardCopy, true);
  initialize();
  document.addEventListener('htmx:afterSwap', initialize);
  document.addEventListener('click', event => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-refresh-ownership]') || event.defaultPrevented ||
        event.button !== 0 || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    void refresh();
  });
  // A bfcache restore may emit pageshow and visibilitychange in either order.
  // The first visible signal owns the GET. A new departure resets the pair.
  let resumedBy;
  const resume = event => {
    if (event.type === 'pagehide' || document.hidden) {
      resumedBy = null;
      return;
    }
    const panel = getPanel();
    if (!panel) return;
    expireResponse(panel);
    if (resumedBy && resumedBy !== event.type) {
      resumedBy = null;
      return;
    }
    resumedBy = event.type;
    void refresh();
  };
  document.addEventListener('visibilitychange', resume);
  window.addEventListener('pagehide', resume);
  window.addEventListener('pageshow', event => { if (event.persisted) resume(event); });
})();
