/* SF34 + P1 (COUPONS_ENABLED only): the coupon box on /bag, /checkout and /checkout/review; the applied code is kept for this tab (sessionStorage) and quoted again on each page. A quote only: the server checks the code again when the order is made. */
(function (win) {
  'use strict';
  var doc = win.document;
  var form = doc.querySelector('[data-pf="coupon-form"]');
  if (!form) return;
  var input = form.querySelector('[data-pf="coupon-code"]'), msg = form.querySelector('[data-pf="coupon-msg"]'), held = form.querySelector('[data-pf-coupon-applied]');
  function q(name) { return doc.querySelector('[data-pf="' + name + '"]'); }
  function lines() {
    try {
      var raw = JSON.parse(win.localStorage.getItem('pratyangi-demo-bag') || '[]');
      return Array.isArray(raw) ? raw.filter(function (l) { return l && typeof l.id === 'string'; }).map(function (l) { return { sku: l.id, quantity: Math.max(1, Math.min(10, parseInt(l.quantity, 10) || 1)) }; }) : [];
    } catch (e) { return []; }
  }
  var baseTotal = null; // the total before any coupon, put back by remove()
  /** COUP2: drop the applied coupon: this tab forgets it, the Discount row goes, the total is the old one again; text = the message to show. */
  function remove(text) {
    keep(''); held.setAttribute('data-pf-coupon-applied', ''); input.value = '';
    var row = q('discount-row'); if (row) row.remove();
    if (baseTotal !== null && q('total')) q('total').textContent = baseTotal;
    baseTotal = null;
    msg.className = text ? 'pf_couponMsg pf_couponBad' : 'pf_couponMsg'; msg.textContent = text || '';
  }
  win.PratyangiCoupon = { remove: remove }; // checkout-pay.js: Pay refused the coupon
  function show(code, discount, total) {
    if (baseTotal === null && q('total')) baseTotal = q('total').textContent;
    held.setAttribute('data-pf-coupon-applied', code);
    var row = q('discount-row'), dl = doc.querySelector('.FVHMJa_prices dl, .BpPmcW_breakdown');
    if (!row && dl) { // only printed once a coupon applies (none = no Discount row)
      row = doc.createElement('div'); row.setAttribute('data-pf', 'discount-row');
      row.innerHTML = '<dt data-pf="discount-label"></dt><dd data-pf="discount" class="pf_couponOff"></dd>';
      dl.insertBefore(row, dl.lastElementChild);
    }
    if (row) { q('discount-label').textContent = 'Discount (' + code + ')'; q('discount').textContent = '- ' + win.PratyangiMoney(discount); }
    var ship = code && win.pfShipPaise ? win.pfShipPaise(Math.round(total * 100)) / 100 : 0; // p12 B5: below ₹2,000 after the coupon = ₹184
    if (code && q('total')) q('total').textContent = win.PratyangiMoney(total + ship + (win.pfCodFeePaise ? win.pfCodFeePaise() / 100 : 0)); // COD-1: + the COD fee when COD is chosen
  }
  var signedIn = !!doc.querySelector('.pSCCwa_accountLink'); // the header shows the account link only to a signed-in visitor
  /** p29: signed out = no API call (a 401 may open a browser sign-in box); an inline link, and the code waits in this tab for after the sign-in */
  function askSignIn(code) {
    keep(code); held.setAttribute('data-pf-coupon-applied', ''); msg.className = 'pf_couponMsg pf_couponBad'; msg.textContent = '';
    var a = doc.createElement('a'); a.href = '/login?next=' + encodeURIComponent(win.location.pathname); a.textContent = 'Sign in to use a coupon'; msg.appendChild(a);
  }
  function keep(code) { try { if (code) win.sessionStorage.setItem('pf-coupon', code); else win.sessionStorage.removeItem('pf-coupon'); } catch (e) { /* storage off: the code is typed again */ } }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var code = input.value.trim().toUpperCase();
    if (!code) { msg.textContent = 'Enter a coupon code.'; return; }
    if (!signedIn) { askSignIn(code); return; }
    fetch('/api/v1/checkout/coupon', { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ coupon: code, lines: lines() }) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, s: r.status, d: d }; }); }, function () { return { ok: false, s: 0, d: {} }; })
      .then(function (r) {
        if (!r.ok) { remove(r.s === 401 ? 'Sign in to use a coupon.' : r.s === 422 && r.d.message && r.d.field !== 'lines' ? r.d.message : r.s === 404 || r.s >= 500 || r.s === 0 ? "Offers aren't available right now. Please try again." : "This coupon isn't valid."); return; } // p19: 404 = COUPONS_ENABLED off, 5xx/0 = server or network
        msg.className = 'pf_couponMsg';
        keep(r.d.code); show(r.d.code, r.d.discount, r.d.total);
        msg.textContent = 'Coupon applied: ' + r.d.code + '. You save ' + win.PratyangiMoney(r.d.discount) + '. ';
        var rm = doc.createElement('button'); rm.type = 'button'; rm.className = 'pf_couponRemove'; rm.setAttribute('data-pf', 'coupon-remove'); rm.textContent = 'Remove';
        rm.addEventListener('click', function () { remove(''); input.focus(); }); // COUP2: a coupon that Pay refuses must not trap the customer
        msg.appendChild(rm);
      });
  });
  // B2 (p9): tap an offer chip = type its code and apply
  form.addEventListener('click', function (e) { var b = e.target.closest && e.target.closest('[data-pf-pick]'); if (!b) return; input.value = b.getAttribute('data-pf-pick'); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); });
  // shortcut: re-quotes after any click/change (the bag redraws its totals); upgrade to a bag-rendered event if it flickers
  function again() { if (input.value.trim()) win.setTimeout(function () { form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); }, 400); }
  var saved = ''; try { saved = win.sessionStorage.getItem('pf-coupon') || ''; } catch (e) { saved = ''; }
  if (saved) { input.value = saved; again(); }
  doc.addEventListener('change', function (e) { if (!form.contains(e.target) && held.getAttribute('data-pf-coupon-applied')) again(); });
  doc.addEventListener('click', function (e) { if (!form.contains(e.target) && held.getAttribute('data-pf-coupon-applied') && e.target.closest && e.target.closest('button')) again(); });
})(window);
