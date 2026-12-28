// Names and texts: marks the changed texts, brings an original back, counts what is not saved and warns before leaving.
(() => {
  const form = document.querySelector('[data-texts-form]');
  if (!form) return;
  const areas = [...form.querySelectorAll('textarea')];
  const out = form.querySelector('[data-changed]');
  const label = (window.I18N && window.I18N[':n changed, not saved yet']) || ':n changed, not saved yet';
  let dirty = false;

  const fit = (a) => { a.style.height = 'auto'; a.style.height = a.scrollHeight + 2 + 'px'; };
  const show = (a) => {
    const cell = a.closest('[data-text]');
    cell.classList.toggle('text-changed', a.value.trim() !== a.dataset.was);
    cell.querySelector('.text-original').hidden = a.value.trim() === a.dataset.original;
  };
  const count = () => {
    const n = form.querySelectorAll('.text-changed').length;
    dirty = n > 0;
    out.textContent = n ? label.replace(':n', n) : '';
  };

  areas.forEach((a) => { fit(a); show(a); });
  count();
  window.addEventListener('resize', () => areas.forEach(fit));
  if (document.fonts) document.fonts.ready.then(() => areas.forEach(fit));
  form.addEventListener('input', (e) => {
    if (e.target.matches('textarea')) { fit(e.target); show(e.target); count(); }
  });
  form.addEventListener('keydown', (e) => { // every text is one line
    if (e.key === 'Enter' && e.target.matches('textarea')) e.preventDefault();
  });
  form.addEventListener('click', (e) => {
    const b = e.target.closest('[data-restore]');
    if (!b) return;
    const a = b.closest('[data-text]').querySelector('textarea');
    a.value = a.dataset.original;
    fit(a); show(a); count();
    a.focus();
  });
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', (e) => {
    if (dirty) { e.preventDefault(); e.returnValue = ''; }
  });
})();
