/*
 * Browser fingerprint (WebAuthn) helpers.
 * Enrol: navigator.credentials.create() with userVerification "required" → the device asks for the fingerprint.
 * Punch: navigator.credentials.get() → the server verifies the signature and records the punch.
 */
(function () {
  'use strict';

  const meta = (name) => (document.querySelector(`meta[name="${name}"]`) || {}).content || '';
  const BASE = meta('base-url');
  const T = (key) => (window.I18N && window.I18N[key]) || key;

  const toBuf = (s) => {
    s = s.replace(/-/g, '+').replace(/_/g, '/');
    const bin = atob(s + '='.repeat((4 - (s.length % 4)) % 4));
    return Uint8Array.from(bin, (c) => c.charCodeAt(0)).buffer;
  };
  const toB64 = (buf) => {
    const bytes = new Uint8Array(buf);
    let bin = '';
    for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  };

  async function api(path, body) {
    const res = await fetch(BASE + path, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': meta('csrf-token') },
      body: JSON.stringify(body || {}),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || 'HTTP ' + res.status);
    return data;
  }

  function friendlyError(err) {
    switch (err && err.name) {
      case 'NotAllowedError': return T('Fingerprint cancelled or timed out.');
      case 'InvalidStateError': return T('This device is already registered for this employee.');
      case 'NotSupportedError': return T('This device has no supported fingerprint sensor.');
      case 'SecurityError': return T('Fingerprint needs HTTPS (or localhost).');
      default: return (err && err.message) || T('Something went wrong.');
    }
  }

  function supported() {
    return !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);
  }

  function deviceLabel() {
    const ua = navigator.userAgent;
    if (/iPhone/.test(ua)) return 'iPhone';
    if (/iPad/.test(ua)) return 'iPad';
    if (/Android/.test(ua)) return 'Android';
    if (/Macintosh|Mac OS X/.test(ua)) return 'Mac';
    if (/Windows/.test(ua)) return 'Windows PC';
    if (/Linux/.test(ua)) return 'Linux PC';
    return 'Device';
  }

  async function enroll(employeeId, label) {
    const o = await api('/api/fingerprint/register/options', employeeId ? { employee_id: employeeId } : {});
    const publicKey = {
      ...o,
      challenge: toBuf(o.challenge),
      user: { ...o.user, id: toBuf(o.user.id) },
      excludeCredentials: (o.excludeCredentials || []).map((c) => ({ ...c, id: toBuf(c.id) })),
    };
    if (!publicKey.hints || !publicKey.hints.length) delete publicKey.hints;
    const cred = await navigator.credentials.create({ publicKey });
    const r = cred.response;
    return api('/api/fingerprint/register/verify', {
      label,
      credential: {
        id: cred.id,
        rawId: toB64(cred.rawId),
        type: cred.type,
        authenticatorAttachment: cred.authenticatorAttachment || null,
        response: {
          clientDataJSON: toB64(r.clientDataJSON),
          attestationObject: toB64(r.attestationObject),
          transports: typeof r.getTransports === 'function' ? r.getTransports() : [],
        },
        clientExtensionResults: cred.getClientExtensionResults ? cred.getClientExtensionResults() : {},
      },
    });
  }

  async function authenticate(optionsPath, verifyPath) {
    const o = await api(optionsPath);
    const publicKey = {
      ...o,
      challenge: toBuf(o.challenge),
      allowCredentials: (o.allowCredentials || []).map((c) => ({ ...c, id: toBuf(c.id) })),
    };
    const cred = await navigator.credentials.get({ publicKey });
    const r = cred.response;
    return api(verifyPath, {
      credential: {
        id: cred.id,
        rawId: toB64(cred.rawId),
        type: cred.type,
        response: {
          clientDataJSON: toB64(r.clientDataJSON),
          authenticatorData: toB64(r.authenticatorData),
          signature: toB64(r.signature),
          userHandle: r.userHandle ? toB64(r.userHandle) : null,
        },
        clientExtensionResults: cred.getClientExtensionResults ? cred.getClientExtensionResults() : {},
      },
    });
  }

  function show(el, text, ok) {
    if (!el) return;
    el.textContent = text;
    el.className = el.className.replace(/\b(ok|err)\b/g, '').trim() + (ok ? ' ok' : ' err');
  }

  // ---- Wire up buttons -------------------------------------------------------------------
  document.querySelectorAll('[data-fp-unsupported]').forEach((el) => { if (!supported()) el.classList.remove('hidden'); });

  document.querySelectorAll('[data-fp-enroll]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const out = document.querySelector(btn.dataset.result || '[data-fp-result]');
      if (!supported()) return show(out, T('Fingerprint needs HTTPS (or localhost).'), false);
      const label = window.prompt(T('Name this device (e.g. "Office kiosk", "My phone")'), deviceLabel());
      if (label === null) return;
      btn.disabled = true;
      try {
        const res = await enroll(btn.dataset.employeeId || null, label || deviceLabel());
        show(out, res.message, true);
        setTimeout(() => location.reload(), 1200);
      } catch (e) {
        show(out, friendlyError(e), false);
      } finally {
        btn.disabled = false;
      }
    });
  });

  document.querySelectorAll('[data-fp-punch]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const out = document.querySelector('[data-fp-result]');
      if (!supported()) return show(out, T('Fingerprint needs HTTPS (or localhost).'), false);
      btn.disabled = true;
      btn.classList.add('scanning');
      show(out, T('Touch the fingerprint sensor…'), true);
      try {
        const res = await authenticate('/api/fingerprint/punch/options', '/api/fingerprint/punch/verify');
        show(out, '✓ ' + res.message, true);
        setTimeout(() => location.reload(), 1500);
      } catch (e) {
        show(out, friendlyError(e), false);
        btn.disabled = false;
      } finally {
        btn.classList.remove('scanning');
      }
    });
  });

  // ---- Kiosk -----------------------------------------------------------------------------
  const kioskBtn = document.querySelector('[data-kiosk-punch]');
  if (kioskBtn) {
    const box = document.querySelector('[data-kiosk-result]');
    let busy = false;
    let timer = null;
    const render = (name, msg, ok) => {
      box.className = 'kiosk-result ' + (ok ? 'ok' : 'err');
      box.innerHTML = '';
      if (name) { const n = document.createElement('div'); n.className = 'name'; n.textContent = name; box.appendChild(n); }
      const m = document.createElement('div'); m.className = 'msg'; m.textContent = msg; box.appendChild(m);
      clearTimeout(timer);
      timer = setTimeout(() => { box.innerHTML = ''; box.className = 'kiosk-result'; }, 6000);
    };
    const punch = async () => {
      if (busy) return;
      if (!supported()) return render('', T('Fingerprint needs HTTPS (or localhost).'), false);
      busy = true;
      kioskBtn.classList.add('scanning');
      try {
        const res = await authenticate('/api/kiosk/options', '/api/kiosk/verify');
        kioskBtn.classList.toggle('out', res.type === 'out');
        render(res.name, (res.type === 'in' ? T('Welcome') : T('Goodbye')) + ' — ' + res.message, true);
        if (navigator.vibrate) navigator.vibrate(80);
      } catch (e) {
        render('', friendlyError(e), false);
      } finally {
        kioskBtn.classList.remove('scanning');
        busy = false;
      }
    };
    kioskBtn.addEventListener('click', punch);
    document.addEventListener('keydown', (e) => { if (e.code === 'Space' || e.code === 'Enter') { e.preventDefault(); punch(); } });
  }

  window.Fingerprint = { enroll, authenticate, supported };
})();
