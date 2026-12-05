/*
 * p26 AI try-on. Opened by: the product page button ([data-pf-try], this saree), the home "Try AI Now", hero "TRY NOW" and the phone pill (a saree picker).
 * Flow: sign-in (redirect and back) > picker (home only) > photo + consent > working > result with the before/after slider.
 * The photo is redrawn on a canvas (max 1536 px, JPEG, so no EXIF) and sent as raw bytes to POST /api/v1/tryon?sku=&consent=1.
 * Nothing is stored in the browser either: the photo and the result are object URLs / a data URL that go when the dialog closes or the page is left.
 * Loaded only when AI_TRYON_ENABLED is on. Plain JavaScript, no libraries.
 */
(function (win, doc) {
  'use strict';
  if (win.__pfTry) return; win.__pfTry = true;
  var CONSENT = 'I agree my photo is sent securely to our AI partner only to create this look. Pratyangi does not save it.';
  var box = null, body = null, lastFocus = null, urls = [], list = null, chosen = null, status = null, busy = null;

  function el(tag, cls, text) { var e = doc.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; return e; }
  function btn(label, cls, fn) { var b = el('button', cls || 'pf_tryB', label); b.type = 'button'; b.addEventListener('click', fn); return b; }
  function clear() { while (body.firstChild) body.removeChild(body.firstChild); }
  function keep(u) { urls.push(u); return u; }
  function resized(path, w) { return '/img?src=' + encodeURIComponent(path) + '&w=' + w; }
  function api(path, opts) { opts = opts || {}; opts.credentials = 'same-origin'; return win.fetch('/api/v1' + path, opts); }

  function close() {
    if (busy) busy.abort();
    urls.forEach(function (u) { if (u.indexOf('blob:') === 0) win.URL.revokeObjectURL(u); }); urls = [];
    if (box) { box.remove(); box = null; body = null; }
    doc.documentElement.classList.remove('pf_tryOpen');
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  function shell(title) {
    clear();
    var h = el('h2', 'pf_tryTitle', title); h.id = 'pf-try-title'; body.appendChild(h);
    return h;
  }
  function message(title, text, again) {
    shell(title); body.appendChild(el('p', 'pf_tryText', text));
    var row = el('div', 'pf_tryRowB'); if (again) row.appendChild(btn(again.label, 'pf_tryB', again.fn)); row.appendChild(btn('Close', 'pf_tryB pf_tryGhost', close)); body.appendChild(row);
  }
  function leftText() { return status ? status.left + ' of ' + status.total + ' tries left' : ''; }

  function open(sku, name, img) {
    if (!doc.querySelector('.pSCCwa_accountLink')) { win.location.href = '/login?next=' + encodeURIComponent(sku ? '/product?sku=' + encodeURIComponent(sku) + '&tryon=1' : '/?tryon=1'); return; } // signed out: no API call (a 401 may open a browser sign-in box)
    lastFocus = doc.activeElement; chosen = null;
    box = el('div', 'pf_try'); box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'pf-try-title');
    var sheet = el('div', 'pf_trySheet'); body = el('div', 'pf_tryBody');
    var x = btn('×', 'pf_tryX', close); x.setAttribute('aria-label', 'Close');
    sheet.appendChild(x); sheet.appendChild(body); box.appendChild(sheet); doc.body.appendChild(box);
    box.addEventListener('mousedown', function (e) { if (e.target === box) close(); });
    doc.documentElement.classList.add('pf_tryOpen');
    shell('AI Try-On'); body.appendChild(el('p', 'pf_tryText', 'One moment…'));
    api('/tryon/status').then(function (r) {
      if (r.status === 401) { win.location.href = '/login?next=' + encodeURIComponent(sku ? '/product?sku=' + encodeURIComponent(sku) + '&tryon=1' : '/?tryon=1'); return null; }
      return r.ok ? r.json() : null;
    }).then(function (s) {
      if (s === null) { if (box && !/\/login/.test(win.location.pathname)) message('AI Try-On', 'Try-on is not available right now.'); return; }
      status = s;
      if (!s.available) return message('AI Try-On', 'Try-on is not available right now.');
      if (s.left < 1) return message('AI Try-On', 'You have used all your free tries.');
      if (sku) { chosen = { sku: sku, name: name || '', img: img || '' }; return upload(); }
      picker();
    }, function () { message('AI Try-On', 'Try-on is not available right now.'); });
  }

  function picker() {
    shell('Choose a saree'); body.appendChild(el('p', 'pf_tryLeft', leftText()));
    var q = el('input', 'pf_trySearch'); q.type = 'search'; q.placeholder = 'Search sarees'; q.setAttribute('aria-label', 'Search sarees'); body.appendChild(q);
    var grid = el('div', 'pf_tryGrid'); body.appendChild(grid);
    function draw() {
      var t = q.value.trim().toLowerCase(); while (grid.firstChild) grid.removeChild(grid.firstChild);
      var n = 0;
      (list || []).forEach(function (p) {
        if (t && (p.name + ' ' + (p.fabric || '') + ' ' + (p.color || '') + ' ' + p.sku).toLowerCase().indexOf(t) < 0) return;
        n++;
        var b = el('button', 'pf_tryCard'); b.type = 'button';
        var i = el('img'); i.src = resized(p.imagePath, 320); i.alt = ''; i.loading = 'lazy'; i.width = 160; i.height = 213; b.appendChild(i); b.appendChild(el('span', '', p.name));
        b.addEventListener('click', function () { chosen = { sku: p.sku, name: p.name, img: p.imagePath }; upload(); });
        grid.appendChild(b);
      });
      if (!n) grid.appendChild(el('p', 'pf_tryText', list ? 'No sarees found.' : 'Loading…'));
    }
    q.addEventListener('input', draw);
    if (list) return draw();
    draw();
    win.fetch('/api/v1/catalog/products?limit=100', { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      list = ((d && d.products) || []).filter(function (p) { return p.inStock && p.imagePath; });
      if (box) draw();
    }, function () { list = []; if (box) draw(); });
  }

  function upload() {
    shell('Upload your photo');
    var pick = el('div', 'pf_tryPicked');
    if (chosen.img) { var i = el('img'); i.src = resized(chosen.img, 160); i.alt = ''; i.width = 48; i.height = 64; pick.appendChild(i); }
    pick.appendChild(el('span', '', chosen.name || 'Your saree')); body.appendChild(pick);
    body.appendChild(el('p', 'pf_tryLeft', leftText()));
    var tips = el('ul', 'pf_tryTips'); ['Full body, standing', 'Facing the camera', 'Good light, plain background'].forEach(function (t) { tips.appendChild(el('li', '', t)); }); body.appendChild(tips);
    var file = el('input', 'pf_tryFile'); file.type = 'file'; file.accept = 'image/jpeg,image/png,image/webp'; file.id = 'pf-try-file'; file.setAttribute('aria-label', 'Your photo (JPG, PNG or WebP, up to 10 MB)'); body.appendChild(file);
    var note = el('p', 'pf_tryNote', 'JPG, PNG or WebP, up to 10 MB.'); note.setAttribute('role', 'status'); body.appendChild(note);
    var lab = el('label', 'pf_tryConsent'); var cb = el('input'); cb.type = 'checkbox'; lab.appendChild(cb); lab.appendChild(el('span', '', CONSENT)); body.appendChild(lab);
    var go = btn('Create my look', 'pf_tryB', function () { run(file.files[0]); }); go.disabled = true;
    var row = el('div', 'pf_tryRowB'); row.appendChild(go); row.appendChild(btn('Close', 'pf_tryB pf_tryGhost', close)); body.appendChild(row);
    function sync() { go.disabled = !(file.files[0] && cb.checked); }
    file.addEventListener('change', function () {
      var f = file.files[0]; note.textContent = 'JPG, PNG or WebP, up to 10 MB.';
      if (f && (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size > 10485760)) { file.value = ''; note.textContent = 'Please use a JPG, PNG or WebP photo up to 10 MB.'; }
      sync();
    });
    cb.addEventListener('change', sync);
  }

  /** Redraws the photo on a canvas: max 1536 px a side, JPEG, so the EXIF data (location, camera) is gone. */
  function shrink(f) {
    return new Promise(function (ok, fail) {
      var u = win.URL.createObjectURL(f), im = new win.Image();
      im.onload = function () {
        win.URL.revokeObjectURL(u);
        var s = Math.min(1, 1536 / Math.max(im.naturalWidth, im.naturalHeight)), c = doc.createElement('canvas');
        c.width = Math.max(1, Math.round(im.naturalWidth * s)); c.height = Math.max(1, Math.round(im.naturalHeight * s));
        c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
        c.toBlob(function (b) { b ? ok(b) : fail(); }, 'image/jpeg', 0.9);
      };
      im.onerror = function () { win.URL.revokeObjectURL(u); fail(); };
      im.src = u;
    });
  }

  function run(f) {
    shell('Creating your look'); body.appendChild(el('p', 'pf_tryText', 'This can take up to a minute. Please keep this page open.')); body.appendChild(el('div', 'pf_trySpin'));
    shrink(f).then(function (blob) {
      var before = keep(win.URL.createObjectURL(blob)); busy = new win.AbortController();
      var t = win.setTimeout(function () { busy.abort(); }, 100000);
      return api('/tryon?sku=' + encodeURIComponent(chosen.sku) + '&consent=1', { method: 'POST', headers: { 'Content-Type': 'image/jpeg' }, body: blob, signal: busy.signal })
        .then(function (r) { win.clearTimeout(t); busy = null; return r.json().catch(function () { return {}; }).then(function (d) { return { r: r, d: d, before: before }; }); });
    }).then(function (x) {
      if (!box) return;
      if (x.r.ok && x.d.image) { status.left = x.d.left; return result(x.before, x.d.image); }
      var m = x.d.message || 'Please try again.';
      message('We could not create your look', m, x.r.status === 422 || x.r.status === 503 ? { label: 'Try again', fn: upload } : null);
    }, function () { if (box) message('We could not create your look', 'Please try again.', { label: 'Try again', fn: upload }); });
  }

  function result(before, after) {
    shell('Your look');
    var cmp = el('div', 'mH2uza_compare pf_tryCmp'); cmp.style.setProperty('--split', '50%');
    var a = el('img', 'mH2uza_after'); a.src = after; a.alt = 'You in ' + (chosen.name || 'the saree');
    var clip = el('div', 'mH2uza_beforeClip'), b = el('img', 'mH2uza_before'); b.src = before; b.alt = 'Your photo'; clip.appendChild(b);
    var d = el('span', 'mH2uza_divider'); d.setAttribute('aria-hidden', 'true'); d.appendChild(el('span', 'mH2uza_handle'));
    var rng = el('input', 'mH2uza_range'); rng.type = 'range'; rng.min = 0; rng.max = 100; rng.value = 50; rng.setAttribute('aria-label', 'Compare your photo and the look');
    rng.addEventListener('input', function () { cmp.style.setProperty('--split', rng.value + '%'); });
    [a, clip, el('span', 'mH2uza_pill mH2uza_pillBefore', 'Your Photo'), el('span', 'mH2uza_pill mH2uza_pillAfter', 'AI Try-On'), d, rng].forEach(function (n) { cmp.appendChild(n); });
    body.appendChild(cmp); body.appendChild(el('p', 'pf_tryLeft', leftText()));
    var dl = el('a', 'pf_tryB', 'Download'); dl.href = after; dl.download = 'pratyangi-try-on.png';
    var row = el('div', 'pf_tryRowB'); row.appendChild(dl);
    row.appendChild(btn('Add to bag', 'pf_tryB', function () { if (win.PratyangiBag) { win.PratyangiBag.add(chosen.sku); this.textContent = 'Added'; } else win.location.href = '/product?sku=' + encodeURIComponent(chosen.sku); }));
    row.appendChild(btn('Try another saree', 'pf_tryB pf_tryGhost', function () { urls.forEach(function (u) { if (u.indexOf('blob:') === 0) win.URL.revokeObjectURL(u); }); urls = []; if (status.left < 1) message('AI Try-On', 'You have used all your free tries.'); else picker(); }));
    body.appendChild(row);
  }

  doc.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('[data-pf-try], .pf_heroBtn, .pf_heroTab, #try-on ._3CJUpq_primary') : null;
    if (!t) return;
    e.preventDefault(); e.stopImmediatePropagation();
    open(t.getAttribute('data-sku') || '', t.getAttribute('data-name') || '', t.getAttribute('data-img') || '');
  }, true);
  win.addEventListener('keydown', function (e) { if (box && e.key === 'Escape') close(); });
  win.addEventListener('pagehide', close); // leaving the page = gone
  var qs = win.location.search;
  if (/[?&]tryon=1\b/.test(qs)) { var m = /[?&]sku=([^&]+)/.exec(qs); win.addEventListener('load', function () { var b = m && doc.querySelector('[data-pf-try]'); open(m ? decodeURIComponent(m[1]) : '', b ? b.getAttribute('data-name') : '', b ? b.getAttribute('data-img') : ''); }); }
})(window, document);
