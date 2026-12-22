// Live punches: asks the server, which waits on the terminal, and shows a new punch about a second after it happens.
(() => {
  const panel = document.querySelector('[data-live-attendance]');
  if (!panel) return;
  const select = panel.querySelector('[data-live-device]');   // the attendance page; a terminal's page has its own address
  const status = panel.querySelector('[data-live-status]');
  const remembered = 'sama-live-terminal';
  let timer, active, after;

  if (select) {
    let last = null;
    try { last = localStorage.getItem(remembered); } catch { /* private window */ }
    const options = [...select.options].map((o) => o.value);
    select.value = last !== null && options.includes(last) ? last : options[1] ?? '';
  }

  async function showNew(signal) {
    const page = await fetch(location.href, {signal, cache: 'no-store', redirect: 'error'});
    const html = new DOMParser().parseFromString(await page.text(), 'text/html');
    if (!html.querySelector('[data-live-results]')) {
      location.reload();
      return;
    }
    if (signal.aborted) return;
    for (const part of ['[data-live-results]', '[data-live-badge]']) {
      const next = html.querySelector(part);
      if (next) document.querySelector(part)?.replaceWith(next);
    }
  }

  async function refresh() {
    clearTimeout(timer);
    active?.abort();
    const url = select ? select.value : panel.dataset.liveUrl;
    if (!url || document.hidden) {
      panel.removeAttribute('data-live-on');
      status.textContent = '';
      return;
    }
    active = new AbortController();
    const {signal} = active;
    if (!status.textContent) status.textContent = panel.dataset.loading;
    let wait = 10000;
    try {
      const body = new URLSearchParams({wait: after === undefined ? 0 : 20, ...(after === undefined ? {} : {after}), ...(select ? {all: 1} : {})});
      const response = await fetch(url, {
        method: 'POST', signal, body, redirect: 'error',
        headers: {'X-CSRF-Token': panel.querySelector('[name="_csrf"]').value, Accept: 'application/json'}
      });
      const {message, newest, live} = await response.json();
      if (signal.aborted) return;
      if (newest !== undefined) {
        if (after === undefined || newest > after) await showNew(signal);
        after = newest;
      }
      status.textContent = message || panel.dataset.error;
      panel.toggleAttribute('data-live-on', !!live);
      wait = live ? 300 : 3000;
    } catch {
      if (!signal.aborted) {
        status.textContent = panel.dataset.error;
        panel.removeAttribute('data-live-on');
      }
    } finally {
      if (!signal.aborted) timer = setTimeout(refresh, wait);
    }
  }
  select?.addEventListener('change', () => {
    try { localStorage.setItem(remembered, select.value); } catch { /* private window */ }
    status.textContent = '';
    after = undefined;
    refresh();
  });
  document.addEventListener('visibilitychange', refresh);
  refresh();
})();
