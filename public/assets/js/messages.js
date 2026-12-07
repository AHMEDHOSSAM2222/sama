// New message form: shows how many employees the choice reaches (and how many by email), and filters the employee list.
(() => {
  const form = document.querySelector('[data-message-form]');
  if (!form) return;
  const out = form.querySelector('[data-recipient-count]');
  const target = form.querySelector('select[name="target"]');
  const t = (key, vars) => {
    let s = (window.I18N && window.I18N[key]) || key;
    Object.entries(vars || {}).forEach(([k, v]) => { s = s.split(k).join(String(v)); });
    return s;
  };
  let timer = null;
  const update = () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const params = new URLSearchParams({ target: target.value });
      const list = form.querySelector('select[name="' + target.value + '_ids[]"]');
      if (list) Array.from(list.selectedOptions).forEach((o) => params.append('ids[]', o.value));
      try {
        const res = await fetch(form.dataset.countUrl + '?' + params, { headers: { Accept: 'application/json' } });
        const data = await res.json();
        out.innerHTML = '';
        const b = document.createElement('b');
        b.textContent = t(':n employees', { ':n': data.count });
        out.append(t('Goes to') + ': ', b, ' · ' + t(':m by email', { ':m': data.email }));
      } catch (e) {
        out.textContent = '';
      }
    }, 150);
  };
  form.addEventListener('change', update);
  update();

  form.querySelectorAll('[data-filter-options]').forEach((input) => {
    const select = form.querySelector('select[name="' + input.dataset.filterOptions + '[]"]');
    input.addEventListener('input', () => {
      const q = input.value.trim().toLowerCase();
      Array.from(select.options).forEach((o) => { o.hidden = q !== '' && !o.textContent.toLowerCase().includes(q) && !o.selected; });
    });
  });
})();
