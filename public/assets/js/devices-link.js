// Link terminal numbers: shows the chosen employee's name, fills in a suggestion, counts the changed rows
// and warns before leaving the page with unsaved changes.
(() => {
  const form = document.querySelector('[data-link-form]');
  const list = document.getElementById('emp-codes');
  if (!form || !list) return;
  const t = (key, vars) => {
    let s = (window.I18N && window.I18N[key]) || key;
    Object.entries(vars || {}).forEach(([k, v]) => { s = s.split(k).join(String(v)); });
    return s;
  };
  const byCode = new Map();
  const byName = new Map();
  list.querySelectorAll('option').forEach((o) => {
    byCode.set(o.value.toLowerCase(), o.label);
    const name = o.label.split(' · ')[0].replace(/ \(.*\)$/, '').trim().toLowerCase();
    byName.set(name, byName.has(name) ? null : o.label); // a name two employees share is not enough
  });
  const out = form.querySelector('[data-changed]');
  let dirty = false;

  const show = (input) => {
    const cell = input.closest('td');
    const name = cell.querySelector('[data-emp-name]');
    const v = input.value.trim();
    const found = v === '' ? '' : (byCode.get(v.toLowerCase()) ?? byName.get(v.toLowerCase()) ?? null);
    name.textContent = found === null ? t('No employee with this code or name') : found;
    name.classList.toggle('error-text', found === null);
    name.classList.toggle('muted', found !== null);
    input.closest('tr').classList.toggle('row-changed', v !== (input.dataset.was || ''));
  };
  const count = () => {
    const n = form.querySelectorAll('tr.row-changed').length;
    dirty = n > 0;
    out.textContent = n ? t(':n changed, not saved yet', { ':n': n }) : '';
  };

  form.addEventListener('input', (e) => {
    if (e.target.matches('[data-emp-pick]')) { show(e.target); count(); }
  });
  form.addEventListener('click', (e) => {
    const b = e.target.closest('[data-use]');
    if (!b) return;
    const input = b.closest('td').querySelector('[data-emp-pick]');
    input.value = b.dataset.use;
    show(input);
    count();
  });
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', (e) => {
    if (dirty) { e.preventDefault(); e.returnValue = ''; }
  });
})();
