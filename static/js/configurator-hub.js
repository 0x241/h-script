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
  const initialize = () => {
    const panel = getPanel();
    if (!panel || panel.dataset.statusReady) return;
    panel.dataset.statusReady = '1';
    watchValidity(panel);
    // The request was issued in Hub before the response was generated, so
    // five minutes is an upper bound. Only Hub decides whether to accept it.
    const input = panel.querySelector('#hh-response');
    if (input) {
      setTimeout(() => {
        if (!input.isConnected) return;
        const hint = panel.querySelector('#hh-return');
        hint.textContent = hint.dataset.expired;
        input.value = '';
        input.disabled = true;
        panel.querySelector('[data-copy-target="hh-response"]').disabled = true;
        if (panel.dataset.ownershipStatus === 'pending') void refresh();
      }, 300000);
    }
  };
  initialize();
  document.addEventListener('htmx:afterSwap', initialize);
  document.addEventListener('click', event => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-refresh-ownership]') || event.defaultPrevented ||
        event.button !== 0 || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    void refresh();
  });
  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('pageshow', event => { if (event.persisted) void refresh(); });
})();
