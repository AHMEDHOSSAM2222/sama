(() => {
  const panel = document.querySelector('[data-live-attendance]');
  if (!panel) return;
  const select = panel.querySelector('[data-live-device]');
  const status = panel.querySelector('[data-live-status]');
  let timer, active;

  async function refresh() {
    clearTimeout(timer);
    active?.abort();
    status.textContent = '';
    if (!select.value || document.hidden) return;
    active = new AbortController();
    const {signal} = active;
    status.textContent = panel.dataset.loading;
    try {
      const response = await fetch(select.value, {
        method: 'POST', signal, redirect: 'error',
        headers: {'X-CSRF-Token': panel.querySelector('[name="_csrf"]').value}
      });
      const {message} = await response.json();
      if (!response.ok) throw new Error();
      const page = await fetch(location.href, {signal, cache: 'no-store', redirect: 'error'});
      const html = new DOMParser().parseFromString(await page.text(), 'text/html');
      const next = html.querySelector('[data-daily-results]');
      if (!next || !html.querySelector('[data-live-attendance]')) {
        location.reload();
        return;
      }
      if (signal.aborted) return;
      document.querySelector('[data-daily-results]').replaceWith(next);
      status.textContent = message;
    } catch {
      if (!signal.aborted) status.textContent = panel.dataset.error;
    } finally {
      if (!signal.aborted) timer = setTimeout(refresh, 10000);
    }
  }
  select.addEventListener('change', refresh);
  document.addEventListener('visibilitychange', refresh);
})();
