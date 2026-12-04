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

  // Users page: picking a role fills in its usual pages; an admin opens every page, so the boxes are locked
  $$('select[data-role-select]').forEach((select) => {
    const form = select.form;
    const presets = JSON.parse(select.dataset.presets || '{}');
    const boxes = $$('input[name="permissions[]"]', form);
    const note = $('[data-admin-note]', form);
    const sync = () => {
      const admin = select.value === 'admin';
      boxes.forEach((b) => { b.disabled = admin; if (admin) b.checked = true; });
      if (note) note.hidden = !admin;
    };
    select.addEventListener('change', () => {
      const pages = presets[select.value] || [];
      boxes.forEach((b) => { b.checked = pages.includes(b.value); });
      sync();
    });
    form.addEventListener('values-applied', sync);
    sync();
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
    const timeFmt = new Intl.DateTimeFormat(lang, { timeZone: tz, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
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

  // Dashboard live punch feed
  const feed = $('[data-live-feed]');
  if (feed) {
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let last = feed.dataset.first || '';
    const refresh = async () => {
      try {
        const res = await fetch(feed.dataset.liveFeed, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) return;
        const data = await res.json();
        const first = data.punches[0] ? data.punches[0].date + data.punches[0].time + data.punches[0].name : '';
        if (first !== last) {
          feed.innerHTML = data.punches.length
            ? data.punches.map((p, i) => `<li class="${i === 0 && last ? 'flash' : ''}"><span class="time">${esc(p.time)}</span>
                <span class="who"><b>${esc(p.name)}</b><small>${esc(p.source)}${p.device ? ' · ' + esc(p.device) : ''}</small></span>
                <small class="muted">${esc(p.date)}</small></li>`).join('')
            : `<li class="muted">${esc(T('No punches yet'))}</li>`;
          last = first;
        }
        data.devices.forEach((d) => {
          const badge = document.querySelector(`[data-device-status="${d.id}"]`);
          if (badge) {
            badge.className = 'badge ' + (d.online ? 'badge-online' : 'badge-offline');
            badge.innerHTML = `<span class="dot"></span> ${esc(T(d.online ? 'Online' : 'Offline'))}`;
          }
        });
      } catch (_) { /* offline — try again next tick */ }
    };
    setInterval(() => { if (!document.hidden) refresh(); }, 15000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  }
})();
