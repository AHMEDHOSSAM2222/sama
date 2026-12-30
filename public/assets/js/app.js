/* Sama HR — small progressive-enhancement helpers (no framework). */
(function () {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const T = (key) => (window.I18N && window.I18N[key]) || key;

  // Sidebar on small screens
  $$('[data-toggle-sidebar]').forEach((el) =>
    el.addEventListener('click', () => document.body.classList.toggle('sidebar-open'))
  );

  // On phones the tabs of a section scroll sideways: start with the open one in view
  const tab = $('.section-nav .active');
  if (tab && tab.parentElement.scrollWidth > tab.parentElement.clientWidth) {
    const bar = tab.parentElement.getBoundingClientRect(), box = tab.getBoundingClientRect();
    tab.parentElement.scrollLeft += box.left + box.width / 2 - bar.left - bar.width / 2;
  }

  // Light/dark button: switch at once and remember it on this browser (without JavaScript the link reloads the page)
  $$('[data-theme-set]').forEach((link) =>
    link.addEventListener('click', (e) => {
      e.preventDefault();
      const mode = link.dataset.themeSet;
      document.documentElement.dataset.theme = mode;
      document.cookie = `theme=${mode}; path=/; max-age=31536000; samesite=lax`;
      const other = $(`[data-theme-set="${mode === 'dark' ? 'light' : 'dark'}"]`, link.parentElement);
      if (other && document.activeElement === link) other.focus(); // the pressed button hides; keep the keyboard in place
    })
  );

  // Close the user / notification menus when clicking elsewhere
  document.addEventListener('click', (e) => {
    $$('details.user-menu[open], details.notif-menu[open]').forEach((d) => { if (!d.contains(e.target)) d.removeAttribute('open'); });
  });

  // Notifications bell: refresh every 30 s and pop up a message when something new arrives
  const bell = $('[data-notifications]');
  if (bell) {
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (n) => {
      const el = document.createElement('a');
      el.className = 'toast';
      el.href = n.url;
      el.innerHTML = `<span class="toast-icon">🔔</span><span><b>${esc(n.title)}</b><small>${esc(n.body)}</small></span>`;
      document.body.appendChild(el);
      requestAnimationFrame(() => el.classList.add('show'));
      setTimeout(() => { el.classList.remove('show'); setTimeout(() => el.remove(), 400); }, 9000);
    };
    const refresh = async () => {
      try {
        const res = await fetch(bell.dataset.notifications, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) return;
        const data = await res.json();
        const count = bell.querySelector('.notif-count');
        count.textContent = data.unread;
        count.hidden = data.unread === 0;
        const last = Number(bell.dataset.last || 0);
        const fresh = data.items.filter((n) => n.id > last && n.unread).reverse();
        fresh.slice(-3).forEach(toast);
        if (data.items.length) bell.dataset.last = data.items[0].id;
        const list = bell.querySelector('[data-notif-items]');
        list.innerHTML = data.items.length
          ? data.items.map((n) => `<a class="notif-item${n.unread ? ' unread' : ''}" href="${esc(n.url)}"><b>${esc(n.title)}</b><span>${esc(n.body)}</span><small>${esc(n.ago)}</small></a>`).join('')
          : `<div class="notif-empty">${esc(T('No notifications yet.'))}</div>`;
      } catch (_) { /* offline — try again later */ }
    };
    setInterval(() => { if (!document.hidden) refresh(); }, 30000); // a tab in the background asks again when it comes back
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  }

  // Confirm before submitting dangerous forms
  document.addEventListener('submit', (e) => {
    const msg = e.submitter?.getAttribute('data-confirm-click') || e.target.getAttribute('data-confirm'); // per button, or per form
    if (msg && !window.confirm(msg)) e.preventDefault();
    const wait = !e.defaultPrevented && e.target.getAttribute('data-wait'); // slow work: the button says so and is pressed once
    if (wait) $$('button', e.target).forEach((b) => { b.disabled = true; if (!b.hasAttribute('data-close')) b.textContent = wait; });
  });

  // Auto-submit filter forms
  $$('[data-autosubmit]').forEach((el) =>
    el.addEventListener('change', () => (el.form || el.closest('form')).requestSubmit())
  );

  // Dialogs: <button data-open="dialogId" data-action="/url" data-values='{"name":"x"}'>
  $$('[data-open]').forEach((btn) =>
    btn.addEventListener('click', () => {
      const dlg = document.getElementById(btn.getAttribute('data-open'));
      if (!dlg) return;
      const form = $('form', dlg);
      if (form) {
        if (btn.dataset.action) form.action = btn.dataset.action;
        form.reset(); // then apply this button's values, so nothing is left over from the last edit
        const values = btn.dataset.values ? JSON.parse(btn.dataset.values) : {};
        Object.entries(values).forEach(([name, value]) => {
          const fields = $$(`[name="${name}"], [name="${name}[]"]`, form);
          fields.forEach((f) => {
            if (f.type === 'checkbox') {
              f.checked = Array.isArray(value) ? value.map(String).includes(f.value) : !!Number(value) || value === true;
            } else {
              f.value = value ?? '';
            }
          });
        });
        const title = $('[data-dialog-title]', dlg);
        if (title && btn.dataset.title) title.textContent = btn.dataset.title;
        form.dispatchEvent(new Event('values-applied'));
      }
      dlg.showModal();
    })
  );
  $$('[data-close]').forEach((btn) => btn.addEventListener('click', () => btn.closest('dialog').close()));

  // Settings → Attendance and pay: only the fields of the chosen way to count overtime, and what the rules give for a salary
  $$('form[data-pay-rules]').forEach((form) => {
    const num = (name) => Number(form.elements[name].value) || 0;
    const show = (key, value, digits = 2) => $$(`[data-out="${key}"]`, form).forEach((el) => {
      el.textContent = value.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: digits });
    });
    const sync = () => {
      const only = (name, value) => $$(`[data-${name}]`, form).forEach((box) => {
        const off = !box.dataset[name].split(' ').includes(value);
        box.classList.toggle('hidden', off);
        if (off) $$('input', box).forEach((el) => { if (!el.validity.valid) el.value = el.defaultValue; }); // a wrong number out of sight would stop the save
      });
      const mode = form.elements.overtime_mode.value;
      only('modes', mode);
      only('late', form.elements.late_mode.value); // by the table of each shift, or by the minute

      const example = (name) => Number($(`[data-example="${name}"]`, form).value) || 0;
      const salary = example('salary');
      const allowances = example('allowances');
      const day = (salary + (form.elements.day_rate_allowances.checked ? allowances : 0)) / Math.max(1, num('day_divisor'));
      const hours = num('pay_day_hours') || Number(form.dataset.shiftHours);
      const from = num('absence_repeat_from');
      let absent = 0;
      for (let n = 1; n <= Math.min(31, example('absent')); n++) absent += from > 0 && n >= from ? num('absence_repeat_days') : num('absence_deduction_rate');
      const overtime = mode === 'off' ? 0 : example('overtime') * day * num('overtime_rate');
      show('day', day); show('hours', hours); show('hour', day / hours);
      show('absent', absent * day); show('absent-days', absent); show('overtime', overtime);
      show('net', Math.max(0, salary + allowances - absent * day + overtime));

      const chips = $('[data-overtime-chips]', form); // 2 hours = a quarter of a day, …
      const names = JSON.parse(chips.dataset.names);
      $$('span', chips).forEach((chip, i) => {
        const part = [0.25, 0.5, 0.75, 1][i];
        chip.textContent = `${chips.dataset.hours.replace(':n', String(Math.round(hours * part * 100) / 100))} = ${names[i]}`;
      });
    };
    form.addEventListener('input', (event) => {
      const same = event.target.dataset.same; // one setting shown with the words of the chosen way
      if (same) {
        form.elements[same].value = event.target.value;
        $$(`[data-same="${same}"]`, form).forEach((el) => { el.value = event.target.value; });
      }
      sync();
    });
    form.addEventListener('change', sync);
    form.addEventListener('invalid', (event) => { // a wrong number inside "More options": open it, else the browser cannot show it
      const box = event.target.closest('details');
      if (box) box.open = true;
    }, true);
    sync();
  });

  // A shift: its lateness table in times of arrival; the times move with the start of the shift
  $$('form[data-shift-form]').forEach((form) => {
    const steps = $('[data-late-steps]', form);
    const add = $('[data-add-step]', form);
    const minutes = (t) => Number(t.slice(0, 2)) * 60 + Number(t.slice(3, 5));
    const clock = (m) => {
      const day = ((m % 1440) + 1440) % 1440;
      return `${String(Math.floor(day / 60)).padStart(2, '0')}:${String(day % 60).padStart(2, '0')}`;
    };
    const pick = (select, days) => {
      select.value = String(days);
      if (select.selectedIndex < 0) select.add(new Option(String(days), String(days), true, true)); // days that are not one of the usual choices
    };
    const full = () => { add.hidden = steps.children.length >= Number(add.dataset.max); };
    const step = (time, days) => {
      const row = $('[data-late-step]', form).content.firstElementChild.cloneNode(true);
      $('input', row).value = time;
      pick($('select', row), days);
      $('[data-remove-step]', row).addEventListener('click', () => { steps.removeChild(row); full(); });
      steps.append(row);
    };
    let start = '';
    form.addEventListener('values-applied', () => {
      const values = JSON.parse(form.elements.late_steps.value || '{}');
      steps.replaceChildren();
      (values.steps || []).forEach(([time, days]) => step(time, days));
      pick(form.elements.late_last, values.last);
      start = form.elements.start_time.value;
      full();
    });
    form.elements.start_time.addEventListener('change', () => {
      const now = form.elements.start_time.value;
      if (now && start) {
        [form.elements.grace_until, ...$$('input', steps)].forEach((el) => {
          if (el.value) el.value = clock(minutes(el.value) + minutes(now) - minutes(start));
        });
      }
      if (now) start = now;
    });
    add.addEventListener('click', () => {
      const last = $$('input', steps).pop() || form.elements.grace_until;
      step(clock(minutes(last.value || form.elements.start_time.value || '09:00') + 30), 1);
      full();
    });
  });

  // HR adjusts a month or a day: show only the parts this day has, never more than it has, and what stays after it
  $$('form[data-adjust]').forEach((form) => {
    const left = () => $$('[data-left]', form).forEach((out) => {
      const from = Number(out.dataset.from);
      const value = form.elements[out.dataset.left].value;
      if (out.dataset.hours !== undefined) { // "1:30" or 1.5
        const [h, m] = value.split(':');
        const left = Math.max(0, from - Math.round(Number(h || 0) * 60 + Number(m || 0)) || 0);
        out.textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
        return;
      }
      out.textContent = String(Math.max(0, from - (Number(value) || 0)));
    });
    form.addEventListener('input', left);
    form.addEventListener('values-applied', () => {
      $$('[data-when]', form).forEach((box) => {
        const input = form.elements[box.dataset.when];
        box.classList.toggle('hidden', input.tagName === 'SELECT' ? input.value === '' : !Number(input.value)); // "No deduction" is a choice too
        if (input.type === 'number') input.max = input.value;
      });
      left();
    });
  });

  // Users and Departments pages: picking a role fills in its usual pages; an admin opens every page, so the boxes are locked
  $$('select[data-role-select]').forEach((select) => {
    const form = select.form;
    const presets = JSON.parse(select.dataset.presets || '{}');
    const boxes = $$('input[name="permissions[]"]', form);
    const note = $('[data-admin-note]', form);
    const pagesField = $('[data-pages-field]', form); // Departments page: no role chosen = no pages to pick
    const sync = () => {
      const admin = select.value === 'admin';
      boxes.forEach((b) => { b.disabled = admin; if (admin) b.checked = true; });
      if (note) note.hidden = !admin;
      if (pagesField) pagesField.hidden = select.value === '';
    };
    select.addEventListener('change', () => {
      const pages = presets[select.value] || [];
      boxes.forEach((b) => { b.checked = pages.includes(b.value); });
      sync();
    });
    form.addEventListener('values-applied', sync);
    sync();
  });

  // New employee: say which role and pages the login gets from the chosen department
  $$('[data-dept-login]').forEach((hint) => {
    const form = hint.closest('form');
    const select = $('select[name="department_id"]', form);
    const role = $('select[name="role"]', form);
    if (!select) return;
    const sync = () => {
      const pages = select.selectedOptions[0]?.dataset.login;
      hint.textContent = pages ? hint.dataset.some.replace(':pages', pages) : hint.dataset.none;
      hint.hidden = !!role && role.value !== 'dept';
    };
    select.addEventListener('change', sync);
    if (role) role.addEventListener('change', sync);
    sync();
  });

  // A box that ticks or unticks every box of its table (emails waiting for HR's approval)
  $$('[data-tick-all]').forEach((all) => {
    const boxes = $$('tbody input[type=checkbox]', all.closest('table'));
    all.addEventListener('change', () => boxes.forEach((b) => { b.checked = all.checked; }));
    boxes.forEach((b) => b.addEventListener('change', () => { all.checked = boxes.every((x) => x.checked); }));
  });

  // Leave forms: show the attachment field (and require it) when the chosen leave type needs one
  $$('[data-attachment-select]').forEach((select) => {
    const field = $('[data-attachment-field][data-required]', select.form);
    if (!field) return;
    const input = $('input[type=file]', field);
    const sync = () => {
      const needs = select.selectedOptions[0]?.dataset.requiresAttachment === '1';
      field.hidden = !needs;
      input.required = needs;
    };
    select.addEventListener('change', sync);
    sync();
  });

  // A checkbox that shows a block while it is ticked: <input type=checkbox data-reveals="x"> … <div data-revealed-by="x">.
  // The block's inputs stay enabled, so their values are kept when the box is unticked.
  $$('input[type=checkbox][data-reveals]').forEach((box) => {
    const sync = () => $$('[data-revealed-by="' + box.dataset.reveals + '"]').forEach((block) => block.classList.toggle('hidden', !box.checked));
    box.addEventListener('change', sync);
    sync();
  });

  // A select that shows only the matching blocks: <select data-switch="mode"> … <div data-case="mode:pull">.
  // Inputs in hidden blocks are disabled, so they are neither required nor sent.
  $$('select[data-switch]').forEach((select) => {
    const name = select.dataset.switch;
    const sync = () => $$('[data-case^="' + name + ':"]', select.form).forEach((block) => {
      const on = block.dataset.case.slice(name.length + 1).split(',').includes(select.value);
      block.hidden = !on;
      $$('input, select, textarea', block).forEach((i) => { i.disabled = !on; });
    });
    select.addEventListener('change', sync);
    if (select.form) select.form.addEventListener('values-applied', sync); // a dialog filled in for another row
    sync();
  });

  // Employee form: the team and branch lists follow the chosen company / bank, and picking a team or a bank's branch picks
  // its company. Our own offices (data-company="0") fit staff of any company; a team belongs to exactly one company.
  $$('select[data-company-select]').forEach((company) => {
    const followers = $$('select[data-follows-company]', company.form);
    if (!followers.length) return;
    const filter = () => {
      const id = company.value;
      followers.forEach((select) => {
        const ownAlways = select.hasAttribute('data-own-always');
        $$('option[data-company]', select).forEach((o) => {
          const show = id === '' || o.dataset.company === id || (ownAlways && o.dataset.company === '0');
          o.hidden = !show;
          o.disabled = !show;
        });
        $$('optgroup', select).forEach((g) => { g.hidden = !$$('option', g).some((o) => !o.hidden); });
        if (select.selectedOptions[0]?.disabled) select.value = '';
      });
    };
    company.addEventListener('change', filter);
    company.form.addEventListener('values-applied', filter); // a dialog was just filled in for another row
    followers.forEach((select) => select.addEventListener('change', () => {
      const owner = select.selectedOptions[0]?.dataset.company;
      if (owner === undefined) return;
      if (owner !== '0' && company.value !== owner) { company.value = owner; filter(); }
      else if (owner === '0' && !select.hasAttribute('data-own-always') && company.value !== '') { company.value = ''; filter(); } // our own team
    }));
    filter();
  });

  // Phone photos are often 4–8 MB: shrink them (max 2000 px, JPEG) before upload so they stay under the server limit
  $$('input[type=file][data-shrink-images]').forEach((input) =>
    input.addEventListener('change', async () => {
      const file = input.files[0];
      if (!file || !/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 1.5 * 1024 * 1024 || !window.DataTransfer || !window.createImageBitmap) return;
      const button = $('button:not([type=button])', input.form);
      if (button) button.disabled = true;
      try {
        const img = await createImageBitmap(file);
        const scale = Math.min(1, 2000 / Math.max(img.width, img.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));
        if (blob && blob.size < file.size) {
          const dt = new DataTransfer();
          dt.items.add(new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }));
          input.files = dt.files;
        }
      } catch (_) {
        // keep the original file
      } finally {
        if (button) button.disabled = false;
      }
    })
  );

  // Live clock in the company time zone, corrected for the browser's clock drift.
  $$('[data-clock]').forEach((el) => {
    const tz = el.dataset.tz || undefined;
    const drift = el.dataset.now ? Number(el.dataset.now) - Date.now() : 0;
    const lang = document.documentElement.lang === 'ar' ? 'ar-EG' : 'en-GB';
    const timeFmt = new Intl.DateTimeFormat(lang === 'en-GB' ? 'en-US' : lang, { timeZone: tz, hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
    const dateFmt = new Intl.DateTimeFormat(lang, { timeZone: tz, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    const dateEl = el.dataset.dateTarget ? document.getElementById(el.dataset.dateTarget) : null;
    const tick = () => {
      const d = new Date(Date.now() + drift);
      el.textContent = timeFmt.format(d);
      if (dateEl) dateEl.textContent = dateFmt.format(d);
    };
    tick();
    setInterval(tick, 1000);
  });

  // Chart tooltips: any element with data-tip (the value) and data-tip-label (what it is)
  if (document.querySelector('[data-tip]')) {
    const tip = document.createElement('div');
    tip.className = 'viz-tip';
    tip.hidden = true;
    tip.setAttribute('role', 'status');
    const val = document.createElement('b');
    const lab = document.createElement('span');
    tip.append(val, lab);
    document.body.append(tip);
    const place = (x, y) => {
      const r = tip.getBoundingClientRect();
      let left = x + 14, top = y - r.height - 12;
      if (left + r.width > window.innerWidth - 8) left = x - r.width - 14;
      if (left < 8) left = 8;
      if (top < 8) top = y + 18;
      tip.style.left = left + 'px';
      tip.style.top = top + 'px';
    };
    const show = (el, x, y) => {
      val.textContent = el.dataset.tip;
      lab.textContent = el.dataset.tipLabel || '';
      lab.hidden = !el.dataset.tipLabel;
      tip.hidden = false;
      if (x === undefined) {
        const r = el.getBoundingClientRect();
        x = r.left + r.width / 2; y = r.top;
      }
      place(x, y);
    };
    document.addEventListener('pointermove', (ev) => {
      const el = ev.target.closest && ev.target.closest('[data-tip]');
      if (el) show(el, ev.clientX, ev.clientY); else tip.hidden = true;
    });
    document.addEventListener('focusin', (ev) => {
      const el = ev.target.closest && ev.target.closest('[data-tip]');
      if (el) show(el); else tip.hidden = true;
    });
    document.addEventListener('focusout', () => { tip.hidden = true; });
    document.addEventListener('scroll', () => { tip.hidden = true; }, { passive: true, capture: true });
  }
})();
