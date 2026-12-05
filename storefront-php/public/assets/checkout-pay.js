/*
 * UI7b: "Proceed to Pay" on /checkout, loaded only while PAYMENTS_ENABLED=true (otherwise the page says "Online payment opens soon").
 * 1. POST /api/v1/payments/razorpay/order {addressId, lines:[{sku, quantity}]} with an Idempotency-Key kept for this bag (a retry is the same order).
 *    The SERVER prices the order from the catalogue; nothing here sends a price.
 * 2. Razorpay Checkout opens with the server's order id and amount; card / UPI details are typed in Razorpay's own frame, never on this site.
 * 3. POST /api/v1/payments/razorpay/verify with Razorpay's three values; the order page opens (?placed=1). The bag is emptied only then.
 */
(function (win, doc) {
  'use strict';
  var btn = doc.querySelector('[data-pf-pay]');
  if (!btn || btn.__pf) return; btn.__pf = true;
  var note = doc.querySelector('[data-pf="pay-note"]');
  var BAG = 'pratyangi-demo-bag';
  var busy = false;

  function say(text) { if (note) note.textContent = text || ''; }
  function lines() {
    try {
      var raw = JSON.parse(win.localStorage.getItem(BAG) || '[]');
      return Array.isArray(raw) ? raw.filter(function (l) { return l && typeof l.id === 'string'; }).map(function (l) { return { sku: l.id, quantity: Math.max(1, Math.min(10, parseInt(l.quantity, 10) || 1)) }; }) : [];
    } catch (e) { return []; }
  }
  // SF4: the optional receipt address (only shown when the account has no email); empty = not sent
  function receiptBody(body) {
    var r = doc.querySelector('[data-pf-receipt-email]');
    var v = r ? r.value.trim() : '';
    if (v) body.receiptEmail = v;
    if (coupon()) body.coupon = coupon(); // SF34: only when COUPONS_ENABLED shows the box
    if (typeof win.pfShipLast === 'number') body.shippingPaise = win.pfShipLast; // v54: the charge on screen; the server says shipping-changed if it differs
    return body;
  }
  function coupon() { var c = doc.querySelector('[data-pf-coupon-applied]'); return c ? c.getAttribute('data-pf-coupon-applied') : ''; }
  function addressId() {
    var r = doc.querySelector('input[name="selected_address"]:checked');
    return r ? parseInt(r.value, 10) : 0;
  }
  function key() {
    var sig = JSON.stringify([addressId(), lines(), coupon(), codChosen()]); // COD-1: online and COD are separate checkout attempts
    try {
      var saved = JSON.parse(win.sessionStorage.getItem('pf-pay-key') || '{}');
      if (saved.sig === sig && saved.key) return saved.key;
      var k = Array.prototype.map.call(win.crypto.getRandomValues(new Uint8Array(16)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
      win.sessionStorage.setItem('pf-pay-key', JSON.stringify({ sig: sig, key: k }));
      return k;
    } catch (e) { return String(Date.now()) + Math.random().toString(16).slice(2, 10); }
  }
  function post(url, body, headers) {
    return win.fetch(url, { method: 'POST', credentials: 'include', headers: Object.assign({ 'Content-Type': 'application/json' }, headers || {}), body: JSON.stringify(body) })
      .then(function (r) {
        // GOLIVE2: the session ran out during checkout: sign in again and come back to this step (the bag is in this browser, it stays)
        if (r.status === 401) { win.location.assign('/login?next=' + (win.location.pathname === '/checkout/review' ? '/checkout/review' : '/checkout')); return new Promise(function () {}); }
        return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, status: r.status, data: d || {} }; });
      });
  }
  // COD-1: cash on delivery (the server put the option in the page only when every check passed; here only the max is checked against the bag)
  var codBox = doc.querySelector('[data-pf-cod]');
  var codVerify = doc.querySelector('[data-pf-cod-verify]'); // FIX-61: Send code -> code + Verify -> Verified, like the address dialog
  var codOtp = doc.querySelector('[data-pf-cod-otp]');
  var codCode = doc.querySelector('[data-pf-cod-code]');
  var codVerified = false; // the code for THIS COD order was accepted (the server checks it again and uses it up)
  var codMax = codBox ? parseInt(codBox.getAttribute('data-max'), 10) || 0 : 0;
  var codFee = codBox ? parseInt(codBox.getAttribute('data-fee'), 10) || 0 : 0;
  function codChosen() { var r = doc.querySelector('input[name="pay_method"]:checked'); return !!(codBox && !codBox.hidden && r && r.value === 'cod'); }
  win.pfCodFeePaise = function () { return codChosen() ? codFee : 0; };
  // shortcut: the max is checked on the total before a coupon (a little strict); the server checks the real total
  function codSync() {
    if (!codBox) return;
    var grand = win.pfGrandPaise || 0;
    var fits = grand > 0 && grand + codFee <= codMax;
    var was = codChosen();
    codBox.hidden = !fits;
    if (!fits && was) { var on = doc.querySelector('input[name="pay_method"][value="online"]'); if (on) on.checked = true; }
    var amt = codBox.querySelector('[data-pf-cod-amount]');
    if (amt) amt.textContent = win.PratyangiMoney ? win.PratyangiMoney((grand + codFee) / 100) : '₹' + Math.round((grand + codFee) / 100);
    var feeRow = doc.querySelector('[data-pf="cod-fee-row"]');
    if (feeRow) feeRow.hidden = !codChosen();
    if (codVerify) codVerify.hidden = !codChosen();
    if (was !== codChosen()) { doc.dispatchEvent(new Event('pf:cod')); ready(); }
  }
  doc.addEventListener('change', function (e) { if (e.target && e.target.name === 'pay_method') { doc.dispatchEvent(new Event('pf:cod')); codSync(); ready(); } });
  var codTimer = win.setInterval(codSync, 1000); // the bag redraws its totals on its own; this follows them
  if (!codBox) win.clearInterval(codTimer);

  var HINT = 'Confirm a delivery address to continue.';
  function ready() {
    btn.disabled = busy || !addressId() || lines().length === 0 || (codChosen() && !codVerified); // FIX-61: COD waits for the Verified mark
    if (!busy && !addressId() && (!note || !note.textContent || note.textContent === HINT)) say(HINT); // SF6: say why Pay is off
    else if (addressId() && note && note.textContent === HINT) say('');
    var codHint = 'Verify your number first.'; // FIX-61: the disabled button looks the same, so say why
    if (!busy && codChosen() && !codVerified && (!note || !note.textContent)) say(codHint);
    else if (note && note.textContent === codHint && (!codChosen() || codVerified)) say('');
  }
  function loadRazorpay() {
    if (win.Razorpay) return Promise.resolve();
    return new Promise(function (ok, fail) {
      var s = doc.createElement('script');
      s.src = 'https://checkout.razorpay.com/v1/checkout.js';
      s.onload = ok; s.onerror = function () { fail(new Error('load')); };
      doc.head.appendChild(s);
    });
  }
  function done(order) {
    try { win.localStorage.removeItem(BAG); win.sessionStorage.removeItem('pf-pay-key'); } catch (e) { /* storage off: the bag stays */ }
    win.location.assign('/account/orders/' + encodeURIComponent(order.orderNo) + '?placed=1');
  }
  function stop(text) { busy = false; ready(); say(text); }

  // P7: Razorpay has the money but the order is still being confirmed: a clear card that checks again every 5 s for 2 min
  function confirming() {
    busy = true; btn.disabled = true; say('');
    var card = doc.querySelector('[data-pf="confirming"]');
    if (!card) {
      card = doc.createElement('div'); card.className = 'pf_confirming'; card.setAttribute('data-pf', 'confirming'); card.setAttribute('role', 'status'); card.setAttribute('aria-live', 'polite');
      card.innerHTML = '<div class="pf_confirmingCard"><span class="pf_spin" aria-hidden="true"></span><h2>Confirming your order</h2><p>We have received your payment and are confirming your order. Please don\u2019t pay again.</p><p class="pf_confirmingNote" data-pf="confirming-note">Checking again in a few seconds\u2026</p><div class="pf_confirmingActs" hidden><a class="pf_btnSolid" href="/account/orders">View my orders</a><a class="pf_btnOutline" href="/contact">Contact us</a></div></div>';
      doc.body.appendChild(card);
    }
    var tries = 0;
    (function check() {
      post('/api/v1/payments/razorpay/order', receiptBody({ addressId: addressId(), lines: lines() }), { 'Idempotency-Key': key() }).then(function (res) {
        if (res.ok && res.data.order && res.data.order.paid) return done(res.data.order);
        if (++tries < 24) return void win.setTimeout(check, 5000);
        card.querySelector('[data-pf="confirming-note"]').textContent = 'This is taking longer than usual. Your order will appear in My Orders once confirmed.';
        card.querySelector('.pf_spin').hidden = true;
        card.querySelector('.pf_confirmingActs').hidden = false;
      }, function () { if (++tries < 24) win.setTimeout(check, 5000); });
    })();
  }

  win.PratyangiConfirming = confirming; // for the screenshot/layout tools only

  // COD-1: Place Order with cash on delivery: POST /orders/cod (no Razorpay). The first answer asks for the code sent to the delivery mobile.
  function codPhone() { return codBox ? codBox.getAttribute('data-phone') || '' : ''; }
  // FIX-61: the code step, as in the address dialog: Send code -> 6-digit code + Verify -> "Verified" -> Place Order enables.
  // Always a fresh code (no "check" flag): the server wants a code entered within 15 min for each COD order and uses it up.
  var codStatus = doc.querySelector('[data-pf-cod-status]');
  var codSendBtn = doc.querySelector('[data-pf-cod-send]');
  var codCheckBtn = doc.querySelector('[data-pf-cod-check]');
  var codTick = doc.querySelector('[data-pf-cod-verified]');
  var codWait = doc.querySelector('[data-pf-cod-wait]');
  var codResend = doc.querySelector('[data-pf-cod-resend]');
  var codClock = null;
  function codSay(t) { if (codStatus) codStatus.textContent = t || ''; }
  function codMark(ok) {
    codVerified = ok;
    if (codTick) codTick.hidden = !ok;
    if (codSendBtn) codSendBtn.hidden = ok;
    if (ok && codOtp) { codOtp.hidden = true; win.clearInterval(codClock); }
    ready();
  }
  function codCountdown(s) {
    win.clearInterval(codClock); codResend.hidden = true;
    function tick() {
      if (s <= 0) { win.clearInterval(codClock); codWait.textContent = ''; codResend.hidden = false; return; }
      codWait.textContent = 'Resend in ' + Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); s--;
    }
    tick(); codClock = win.setInterval(tick, 1000);
  }
  function codSend() {
    codSendBtn.disabled = true; codResend.hidden = true; codSay('Sending code…');
    post('/api/v1/numbers/otp/request', { mobile: codPhone() }).then(function (r) {
      codSendBtn.disabled = false;
      if (!r.ok || r.data.sent !== true) {
        codSay(r.status === 429 && r.data.message ? r.data.message : 'Could not send code. Try again.');
        if (!codOtp.hidden) codResend.hidden = false;
        return;
      }
      codOtp.hidden = false; codCode.value = ''; codCode.focus();
      codSay('Code sent to +91 XXXXX X' + codPhone().slice(-4));
      codCountdown(Number(r.data.resendAfter) || 30);
    }, function () { codSendBtn.disabled = false; codSay('Could not send code. Check your connection.'); });
  }
  function codCheck() {
    var code = codCode.value.replace(/\D/g, '');
    if (code.length !== 6) { codSay('Enter the 6-digit code.'); return; }
    codCheckBtn.disabled = true; codSay('Checking…');
    post('/api/v1/numbers/otp/verify', { mobile: codPhone(), code: code }).then(function (r) {
      codCheckBtn.disabled = false;
      if (r.ok) { codSay(''); codMark(true); return; }
      codCode.value = ''; codCode.focus();
      codSay(r.data.message || 'That code did not work. Please try again.');
    }, function () { codCheckBtn.disabled = false; codSay('Could not check the code. Check your connection.'); });
  }
  if (codSendBtn) codSendBtn.addEventListener('click', codSend);
  if (codResend) codResend.addEventListener('click', codSend);
  if (codCheckBtn) codCheckBtn.addEventListener('click', codCheck);
  if (codCode) codCode.addEventListener('input', function () { codCode.value = codCode.value.replace(/\D/g, '').slice(0, 6); });
  if (codCode) codCode.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); codCheck(); } });
  function placeCod() {
    busy = true; btn.disabled = true; say('Placing your order...');
    post('/api/v1/orders/cod', receiptBody({ addressId: addressId(), lines: lines(), codFeePaise: codFee }), { 'Idempotency-Key': key() }).then(function (res) {
      if (res.ok && res.data.order) return done(res.data.order);
      if (res.data.code === 'otp-required') { codMark(false); codSay('The code has expired. Send a new code.'); return stop(''); } // older than 15 min
      if (res.data.code === 'cod-unavailable') { try { win.sessionStorage.removeItem('pf-pay-key'); } catch (e) { /* storage off */ } } // COD-1: the next try is a new attempt
      if (res.data.code === 'shipping-changed' && win.pfPin && win.pfPin.pin) win.pfPin.check(win.pfPin.pin);
      if (res.status === 422 && res.data.field === 'coupon' && win.PratyangiCoupon) { win.PratyangiCoupon.remove("This offer can't be used. Coupon removed. Tap Place Order again."); return stop("This offer can't be used. Coupon removed. Tap Place Order again."); }
      return stop(res.data.message || res.data.error || 'We could not place this order. Please try again or pay online.');
    }).catch(function () { stop('We could not place this order. Check your connection and try again.'); });
  }

  btn.addEventListener('click', function () {
    if (btn.disabled) return;
    if (codChosen()) return placeCod(); // COD-1
    busy = true; btn.disabled = true; say('Preparing secure payment...');
    post('/api/v1/payments/razorpay/order', receiptBody({ addressId: addressId(), lines: lines() }), { 'Idempotency-Key': key() }).then(function (res) {
      if (!res.ok && res.data.code === 'payment-received') return confirming();
      if (!res.ok && res.data.code === 'otp-required') return stop('Please confirm this delivery number: go back to Delivery, edit the address and verify the number.');
      if (!res.ok && res.data.code === 'shipping-changed') { // v54: new rates since the page loaded: show the new total, nothing charged
        if (win.pfPin && win.pfPin.pin) win.pfPin.check(win.pfPin.pin);
        return stop(res.data.error || res.data.message || 'The delivery charge has changed. Check the new total and press Pay again.');
      }
      if (!res.ok && res.status === 422 && res.data.field === 'coupon' && win.PratyangiCoupon) { // COUP2: e.g. "already used": drop it, Pay works again
        win.PratyangiCoupon.remove("This offer can't be used. Coupon removed. Tap Pay again.");
        return stop("This offer can't be used. Coupon removed. Tap Pay again.");
      }
      if (!res.ok) return stop(res.data.message || 'Payment could not start. Please try again.');
      if (!res.data.razorpay) return res.data.order && res.data.order.paid ? done(res.data.order) : stop('This order is already being processed. Check My Orders.');
      var rp = res.data.razorpay;
      return loadRazorpay().then(function () {
        var checkout = new win.Razorpay({
          key: rp.keyId, order_id: rp.orderId, amount: rp.amountPaise, currency: rp.currency, name: 'Pratyangi Fashions',
          handler: function (r) {
            say('Confirming your payment...');
            post('/api/v1/payments/razorpay/verify', { razorpay_order_id: r.razorpay_order_id, razorpay_payment_id: r.razorpay_payment_id, razorpay_signature: r.razorpay_signature }).then(function (v) {
              if (v.ok && v.data.order) return done(v.data.order);
              // a payment reached Razorpay: never offer Pay again here (no second charge); My Orders shows it once confirmed
              say((v.data.message ? v.data.message + ' ' : '') + 'If money left your account, the order shows in My Orders shortly.');
            }, function () { say('Network issue. Payment safe; check My Orders soon.'); });
          },
          modal: { ondismiss: function () { stop('Payment was not completed. You can try again.'); } }
        });
        checkout.on('payment.failed', function (f) {
          // SF3: tell the server (it asks Razorpay itself before the "payment failed" SMS); the answer does not matter here
          var m = f && f.error && f.error.metadata ? f.error.metadata : {};
          if (m.payment_id) post('/api/v1/payments/razorpay/failed', { razorpay_order_id: m.order_id || rp.orderId, razorpay_payment_id: m.payment_id }).catch(function () {});
          stop('The payment failed. No money was taken; you can try again.');
        });
        checkout.open();
      });
    }).catch(function () { stop('Payment could not start. Check your connection and try again.'); });
  });
  doc.addEventListener('change', ready);
  win.addEventListener('storage', ready);
  ready();
})(window, document);
