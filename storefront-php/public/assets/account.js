/*
 * The account page (PHP-only additions, see docs/API_CONTRACT.md 11.3), in plain JavaScript: no libraries, no inline scripts.
 *  - "Verify your email": Send code -> POST /api/v1/auth/email/resend, then the 6-digit code -> POST /api/v1/auth/email/verify {code}.
 *  - "Complete your account": a name (POST /auth/profile/name), Add mobile number (POST /auth/mobile/request and /verify) and Add email
 *    (POST /auth/email/link/request and /verify). Each add is: send a code to the typed value, then enter the code.
 * Every call is same-origin with the cookie and a JSON body. Text is set with textContent only; nothing is written into the page as HTML.
 * After a verification the visitor goes to the landing page "/", as after every sign-in.
 */
(function (win) {
  'use strict';
  if (window.__pfAccount) return; window.__pfAccount = true; // REQ1: loaded twice = set up once
  var doc = win.document;
  var GENERIC = 'Something went wrong. Please try again.';
  var UNREACHABLE = 'We could not reach the server. Check your connection and try again.';
  var RESEND_SECONDS = 45;

  function qs(sel, scope) { return (scope || doc).querySelector(sel); }
  function qsa(sel, scope) { return Array.prototype.slice.call((scope || doc).querySelectorAll(sel)); }

  /** POST JSON to /api/v1 with the cookie. Resolves { ok, status, data } (never rejects on an HTTP error). */
  function post(path, body) {
    return win.fetch('/api/v1' + path, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        return { ok: response.ok, status: response.status, data: data || {} };
      });
    }, function () {
      return { ok: false, status: 0, data: { message: UNREACHABLE } };
    });
  }

  function say(el, text, bad) {
    if (!el) return;
    el.textContent = text;
    el.hidden = !text;
    if (bad) el.setAttribute('data-bad', '1'); else el.removeAttribute('data-bad');
  }
  function messageOf(result) {
    return typeof result.data.message === 'string' && result.data.message ? result.data.message : GENERIC;
  }
  function goHome(el, text) {
    say(el, text + ' Taking you to the home page…', false);
    win.setTimeout(function () { win.location.assign('/'); }, 1200);
  }
  function normaliseMobile(value) {
    var match = /^(?:\+?91)?([6-9]\d{9})$/.exec(String(value).replace(/ /g, '').trim());
    return match ? '+91' + match[1] : '';
  }
  function validEmail(value) {
    var email = String(value).trim();
    return email.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email);
  }
  /** A button that counts down before it can be pressed again. */
  function cooldown(button, idleText, seconds) {
    var left = seconds;
    (function tick() {
      button.disabled = left > 0;
      button.textContent = left > 0 ? (idleText === 'Resend code' ? 'Resend' : idleText) + ' in ' + Math.floor(left / 60) + ':' + (left % 60 < 10 ? '0' : '') + (left % 60) : idleText;
      if (left > 0) { left -= 1; win.setTimeout(tick, 1000); }
    })();
  }

  /* ------------------------------------------------------------------ verify the email already on the account */

  (function () {
    var send = qs('[data-pf="email-send"]');
    var form = qs('[data-pf="email-code-form"]');
    var input = qs('[data-pf="email-code"]');
    var result = qs('[data-pf="email-result"]');
    if (!send || !form || !input || !result) return;
    var busy = false;

    send.addEventListener('click', function () {
      if (busy || send.disabled) return;
      busy = true;
      send.disabled = true;
      send.textContent = 'Sending…';
      say(result, '', false);
      post('/auth/email/resend', {}).then(function (r) {
        busy = false;
        if (r.ok) {
          say(result, messageOf(r), false);
          form.hidden = false;
          input.focus();
          cooldown(send, 'Resend code', r.data.resendAfter || RESEND_SECONDS);
        } else {
          say(result, messageOf(r), true);
          if (r.status === 429 && r.data.retryAfter) cooldown(send, 'Send code', r.data.retryAfter);
          else { send.disabled = false; send.textContent = 'Send code'; }
        }
      });
    });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (busy) return;
      var code = input.value.trim();
      if (!/^\d{6}$/.test(code)) { say(result, 'Enter the 6-digit code.', true); return; }
      busy = true;
      var vb = qs('button[type="submit"]', form); vb.disabled = true;
      post('/auth/email/verify', { code: code }).then(function (r) {
        busy = false; vb.disabled = false;
        if (r.ok) goHome(result, 'Your email is verified.');
        else say(result, messageOf(r), true);
      });
    });
  })();

  /* ------------------------------------------------------------------ FIX1: delete my account (a code to the account's email, then the code) */

  (function () {
    var send = qs('[data-pf="delete-send"]');
    var form = qs('[data-pf="delete-form"]');
    var input = qs('[data-pf="delete-code"]');
    var result = qs('[data-pf="delete-result"]');
    if (!send || !form || !input) return;
    send.addEventListener('click', function () {
      send.disabled = true;
      post('/account/delete/request', {}).then(function (r) {
        if (r.ok && r.data.manual) { send.hidden = true; say(result, r.data.message, false); return; } // FIX2: no email and SMS off: write to us
        if (r.ok) {
          form.hidden = false;
          say(result, typeof r.data.message === 'string' ? r.data.message : 'We sent you a code.', false);
          cooldown(send, 'Resend code', r.data.resendAfter || 45);
          input.focus();
        } else {
          send.disabled = false;
          say(result, messageOf(r), true);
        }
      });
    });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var code = input.value.trim();
      if (!/^\d{6}$/.test(code)) { say(result, 'Enter the 6-digit code.', true); return; }
      var b = qs('button[type="submit"]', form);
      // SF19: was win.confirm(), which returns false with no dialog when the browser suppresses dialogs = "nothing happens"
      if (b.getAttribute('data-armed') !== '1') {
        b.setAttribute('data-armed', '1'); b.textContent = 'Yes, delete';
        say(result, 'This cannot be undone. Tap "Yes, delete" to delete your account.', true);
        return;
      }
      b.disabled = true;
      say(result, 'Deleting your account…', false);
      post('/account/delete/confirm', { code: code }).then(function (r) {
        b.disabled = false; b.removeAttribute('data-armed'); b.textContent = 'Delete my account';
        if (r.ok) { say(result, 'Your account was deleted. Taking you to the home page…', false); win.setTimeout(function () { win.location.assign('/?deleted=1'); }, 800); }
        else say(result, r.status >= 500 ? 'We could not delete your account just now. Nothing was changed. Please try again.' : messageOf(r), true);
      });
    });
    input.addEventListener('input', function () { var b = qs('button[type="submit"]', form); b.removeAttribute('data-armed'); b.textContent = 'Delete my account'; });
  })();

  /* ------------------------------------------------------------------ add a name */

  (function () {
    var form = qs('[data-pf="name-form"]');
    if (!form) return;
    var input = qs('[data-pf="name-input"]', form);
    var result = qs('[data-pf="name-result"]', form);
    var busy = false;
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (busy) return;
      var name = input.value.trim();
      if (name.length < 2) { say(result, 'Enter your full name (at least 2 characters).', true); return; }
      if (name.length > 80) { say(result, 'That name is too long (80 characters at most).', true); return; }
      busy = true;
      var nb = qs('button[type="submit"]', form); nb.disabled = true;
      post('/auth/profile/name', { name: name }).then(function (r) {
        busy = false; nb.disabled = false;
        if (r.ok) win.location.reload();
        else say(result, messageOf(r), true);
      });
    });
  })();

  /* ------------------------------------------------------------------ add a mobile number or an email */

  var KINDS = {
    mobile: {
      request: '/auth/mobile/request', verify: '/auth/mobile/verify', key: 'mobile',
      clean: function (value) { return normaliseMobile(value); },
      problem: function (value) { return normaliseMobile(value) ? '' : 'Enter a valid 10-digit mobile number.'; },
      done: 'Your mobile number is added.'
    },
    email: {
      request: '/auth/email/link/request', verify: '/auth/email/link/verify', key: 'email',
      clean: function (value) { return String(value).trim().toLowerCase(); },
      problem: function (value) { return validEmail(value) ? '' : 'Enter a valid email address, like name@example.com.'; },
      done: 'Your email is added and verified.'
    }
  };

  qsa('[data-pf-link]').forEach(function (block) {
    var kind = KINDS[block.getAttribute('data-pf-link')];
    if (!kind) return;
    var open = qs('[data-pf="link-open"]', block);
    var form = qs('[data-pf="link-form"]', block);
    var target = qs('[data-pf="link-target"]', block);
    var send = qs('[data-pf="link-send"]', block);
    var codeWrap = qs('[data-pf="link-code-wrap"]', block);
    var code = qs('[data-pf="link-code"]', block);
    var verify = qs('[data-pf="link-verify"]', block);
    var resend = qs('[data-pf="link-resend"]', block);
    var result = qs('[data-pf="link-result"]', block);
    var step = 'target';
    var typed = '';
    var busy = false;

    function ask(again) {
      var value = again ? typed : kind.clean(target.value);
      var body = {};
      body[kind.key] = value;
      busy = true;
      send.disabled = true;
      resend.disabled = true;
      say(result, '', false);
      return post(kind.request, body).then(function (r) {
        busy = false;
        send.disabled = false;
        if (!r.ok) {
          say(result, messageOf(r), true);
          var wait = r.status === 429 && r.data.retryAfter ? r.data.retryAfter : 0;
          if (step === 'code') cooldown(resend, 'Resend code', wait);
          else if (wait) cooldown(send, 'Send code', wait);
          return;
        }
        typed = value;
        step = 'code';
        target.readOnly = true;
        send.hidden = true;
        codeWrap.hidden = false;
        say(result, 'We sent a 6-digit code. Enter it below.', false);
        cooldown(resend, 'Resend code', r.data.resendAfter || RESEND_SECONDS);
        code.focus();
      });
    }

    open.addEventListener('click', function () {
      open.hidden = true;
      form.hidden = false;
      target.focus();
    });
    resend.addEventListener('click', function () {
      if (!busy && !resend.disabled) ask(true);
    });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (busy) return;
      if (step === 'target') {
        var problem = kind.problem(target.value);
        if (problem) { say(result, problem, true); return; }
        ask(false);
        return;
      }
      var digits = code.value.trim();
      if (!/^\d{6}$/.test(digits)) { say(result, 'Enter the 6-digit code.', true); return; }
      var body = { code: digits };
      body[kind.key] = typed;
      busy = true;
      verify.disabled = true;
      post(kind.verify, body).then(function (r) {
        busy = false;
        verify.disabled = false;
        if (r.ok) goHome(result, kind.done);
        else say(result, messageOf(r), true);
      });
    });
  });
  /* ------------------------------------------------------------------ Notifications: offers and new arrivals, per channel (offers.js) */

  (function () {
    var panel = qs('[data-pf="consent-panel"]');
    if (!panel || !win.PratyangiOffers) return;
    var boxes = qsa('[data-pf-consent]', panel);
    var result = qs('[data-pf="consent-result"]', panel);
    win.PratyangiOffers.get().then(function (state) {
      if (!state) { say(result, GENERIC, true); return; }
      boxes.forEach(function (box) { box.checked = !!state[box.getAttribute('data-pf-consent')]; box.disabled = false; });
    });
    boxes.forEach(function (box) {
      box.addEventListener('change', function () {
        var change = {};
        change[box.getAttribute('data-pf-consent')] = box.checked;
        box.disabled = true;
        win.PratyangiOffers.set(change, 'account').then(function (state) {
          box.disabled = false;
          if (!state) { box.checked = !box.checked; say(result, GENERIC, true); return; }
          say(result, 'Saved.', false);
        });
      });
    });
  })();

  // UI8-F: profile photo dialog. The crop happens here on a canvas (512 px JPEG); the server decodes and re-encodes it again with GD.
  (function () {
    var dlg = doc.querySelector('[data-pf="photo-dialog"]');
    var opens = doc.querySelectorAll('[data-pf="photo-open"]'); // P5: phone menu + profile header
    if (!dlg || !opens.length || !dlg.showModal) return;
    var q = function (n) { return dlg.querySelector('[data-pf="' + n + '"]'); };
    var canvas = q('photo-canvas'), ctx = canvas.getContext('2d'), zoom = q('photo-zoom'), msg = q('photo-msg'), save = q('photo-save');
    var img = null, turn = 0;
    function draw(c, size) {
      var x = c.getContext('2d');
      x.fillStyle = '#fff'; x.fillRect(0, 0, size, size);
      if (!img) return;
      var side = turn % 2 ? [img.height, img.width] : [img.width, img.height];
      var s = Math.max(size / side[0], size / side[1]) * parseFloat(zoom.value); // cover the circle, then zoom
      x.save(); x.translate(size / 2, size / 2); x.rotate(turn * Math.PI / 2); x.scale(s, s);
      x.drawImage(img, -img.width / 2, -img.height / 2); x.restore();
    }
    function show() { draw(canvas, canvas.width); }
    function step(d) { zoom.value = Math.min(3, Math.max(1, parseFloat(zoom.value) + d)); show(); }
    function send(method, body) {
      msg.textContent = method === 'DELETE' ? 'Removing…' : 'Saving…';
      var opts = { method: method, credentials: 'same-origin' };
      if (body) { opts.body = body; opts.headers = { 'Content-Type': 'image/jpeg' }; }
      return fetch('/api/v1/auth/profile/photo', opts).then(function (r) {
        if (r.ok) { win.location.reload(); return; }
        return r.json().then(function (j) { msg.textContent = (j && j.message) || GENERIC; }, function () { msg.textContent = GENERIC; });
      }, function () { msg.textContent = UNREACHABLE; });
    }
    Array.prototype.forEach.call(opens, function (open) { open.addEventListener('click', function () { msg.textContent = ''; show(); dlg.showModal(); }); });
    q('photo-cancel').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { var r = dlg.getBoundingClientRect(); if (e.target === dlg && (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom)) dlg.close(); }); // SF19-4: a backdrop click closes (outside the box, not its padding)
    q('photo-zoom-out').addEventListener('click', function () { step(-0.1); });
    q('photo-zoom-in').addEventListener('click', function () { step(0.1); });
    zoom.addEventListener('input', show);
    q('photo-rot-left').addEventListener('click', function () { turn = (turn + 3) % 4; show(); });
    q('photo-rot-right').addEventListener('click', function () { turn = (turn + 1) % 4; show(); });
    q('photo-file').addEventListener('change', function () {
      var f = this.files && this.files[0];
      if (!f) return;
      if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size > 2097152) { msg.textContent = 'Choose a JPG, PNG or WebP photo up to 2 MB.'; return; }
      var reader = new FileReader(); // a data: address, as the page's image policy allows no blob:
      reader.onload = function () {
        var i = new Image();
        i.onload = function () { img = i; turn = 0; zoom.value = 1; msg.textContent = ''; save.disabled = false; show(); };
        i.onerror = function () { msg.textContent = 'Choose a JPG, PNG or WebP photo up to 2 MB.'; };
        i.src = reader.result;
      };
      reader.readAsDataURL(f);
    });
    save.addEventListener('click', function () {
      if (!img) return;
      var out = doc.createElement('canvas'); out.width = out.height = 512;
      draw(out, 512);
      save.disabled = true;
      out.toBlob(function (b) { if (b) send('POST', b).then(function () { save.disabled = false; }); }, 'image/jpeg', 0.9);
    });
    var rm = q('photo-remove');
    if (rm) rm.addEventListener('click', function () { send('DELETE'); });
  })();
})(window);