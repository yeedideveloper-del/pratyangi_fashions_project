/*
 * Delivery addresses: the add / edit dialog and the saved-address list, on /checkout and on /account. Talks to /api/v1/addresses (cookie, same origin).
 * The dialog opens by itself on /checkout when the customer has no address; on /account it only opens from "+ Add address" or Edit.
 * Moved here unchanged from bag-page.js; every value is written with textContent / value, never as HTML.
 */
(function (win) {
  'use strict';
  if (window.__pfAddressBook) return; window.__pfAddressBook = true; // REQ1: loaded twice = set up once

  var doc = win.document;
  // FIX2: "Use my location" (asks for permission only on the tap) and pincode -> city + state. The position is sent once in a POST body
  // and never kept; the customer checks the filled fields before saving. Typed values are never overwritten by a pincode answer.
  (function initGeo() {
    var btn = doc.querySelector('[data-pf-geo]');
    var status = doc.querySelector('[data-pf-geo-status]');
    function field(k) { return doc.querySelector('[data-pf-field="' + k + '"]'); }
    function say(text) { if (status) status.textContent = text; }
    function put(k, v, onlyIfEmpty) {
      var el = field(k);
      if (!el || !v || (onlyIfEmpty && el.value && el.getAttribute('data-pf-auto') !== '1')) return;
      if (el.tagName === 'SELECT') {
        var want = String(v).toLowerCase();
        var match = Array.prototype.filter.call(el.options, function (o) { return o.value && o.value.toLowerCase() === want; })[0];
        if (!match) return;
        el.value = match.value;
      } else {
        el.value = v;
      }
      el.setAttribute('data-pf-auto', '1');
      el.dispatchEvent(new win.Event('change', { bubbles: true })); // SF12: the step's Next button re-checks
    }
    function json(res) { return res.json().catch(function () { return {}; }).then(function (d) { return { ok: res.ok, data: d }; }); }
    if (btn) btn.addEventListener('click', function () {
      if (!win.navigator.geolocation) { say('Your browser cannot share its location. Please type your address.'); return; }
      btn.disabled = true;
      say('Finding your location…');
      win.navigator.geolocation.getCurrentPosition(function (pos) {
        win.fetch('/api/v1/geo/reverse', { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ lat: pos.coords.latitude, lon: pos.coords.longitude }) }).then(json, function () { return { ok: false, data: {} }; }).then(function (r) {
          btn.disabled = false;
          if (!r.ok) { say(r.data.message || 'We could not find an address for your location. Please type it.'); return; }
          ['street', 'city', 'state', 'pincode'].forEach(function (k) { put(k, r.data[k], false); });
          say('We filled in the address from your location. Please check it and add your house or flat number. Map data ' + (r.data.attribution || '© OpenStreetMap contributors'));
        });
      }, function (err) {
        btn.disabled = false;
        say(err && err.code === 1 ? 'Location permission was not given. Please type your address.' : 'We could not get your location. Please type your address.');
      }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    });
    var pin = field('pincode');
    var lastPin = '';
    if (pin) pin.addEventListener('input', function () {
      var v = pin.value.trim();
      if (!/^[1-9]\d{5}$/.test(v) || v === lastPin) return;
      lastPin = v;
      win.fetch('/api/v1/pincode/' + v + '?fill=1', { credentials: 'include' }).then(json, function () { return { ok: false, data: {} }; }).then(function (r) {
        if (!r.ok || pin.value.trim() !== v) return;
        put('city', r.data.city, true);
        put('state', r.data.state, true);
      });
    });
    ['city', 'state'].forEach(function (k) { var el = field(k); if (el) el.addEventListener('input', function () { el.removeAttribute('data-pf-auto'); }); });
  })();
  // the tick box at checkout: a tick records the choice at once (it is never ticked for the visitor and an untick does not undo an earlier yes)
  (function initOffers() {
    var box = doc.querySelector('[data-pf-offers="checkout"]');
    if (box && win.PratyangiOffers) box.addEventListener('change', function () { win.PratyangiOffers.save('checkout', box.checked); });
  })();
  (function initAddressBook() {
    var checkoutPage = !!doc.querySelector('[data-pf-bag-page="checkout"]');
    function syncType() { doc.querySelectorAll('[data-pf-type-label]').forEach(function (l) { l.setAttribute('aria-checked', l.classList.contains('mdI9xa_typeActive') ? 'true' : 'false'); }); } // the chips announce which one is chosen
    var modal = doc.querySelector('[data-pf-address-modal]');
    var openBtn = doc.querySelector('[data-pf-open-address]');
    var form = doc.querySelector('[data-pf-modal-form]');
    var title = doc.querySelector('[data-pf-modal-title]');
    var genError = doc.querySelector('[data-pf-modal-general-error]');
    var list = doc.querySelector('[data-pf-address-list]');
    // SF18 (was in checkout-pay.js, which loads only with payments on): Use this address ticks the card; Change shows every saved card
    var deliver = checkoutPage ? doc.querySelector('[data-pf-deliver]') : null;
    if (deliver) {
      var useBtn = deliver.querySelector('[data-pf-use-address]'), change = deliver.querySelector('[data-pf-change-address]');
      useBtn.addEventListener('click', function () {
        var r = doc.querySelector('input[name="selected_address"][value="' + deliver.getAttribute('data-pf-deliver') + '"]');
        if (r) { r.checked = true; r.dispatchEvent(new win.Event('change', { bubbles: true })); }
        deliver.querySelector('[data-pf-deliver-ok]').hidden = false;
        useBtn.hidden = true;
      });
      if (change) change.addEventListener('click', function () {
        if (list) list.classList.remove('pf_onlyPick');
        change.setAttribute('aria-expanded', 'true');
        deliver.hidden = true;
      });
    }
    // p13: the chosen address's pincode is checked with the courier; "not serviceable" = a message under the address and the Pay button off (the server 422 stays as backstop)
    var courierOn = doc.querySelector('[data-pf="pincode"]'); // v54: the line follows the chosen address even without the courier check
    if (checkoutPage && list && courierOn) {
      list.addEventListener('change', function (e) {
        if (!e.target || e.target.name !== 'selected_address') return;
        var card = e.target.closest('[data-pf-address-id]'), edit = card && card.querySelector('[data-address]');
        var pin = ''; try { pin = String(JSON.parse(edit.getAttribute('data-address')).pincode || ''); } catch (err) { pin = ''; }
        var pay = doc.querySelector('[data-pf-continue]'), note = doc.querySelector('[data-pf-pin-block]');
        var block = function (bad, text) {
          if (bad && !note) { note = doc.createElement('p'); note.className = 'pf_pinNo pf_pinBlock'; note.setAttribute('role', 'alert'); note.setAttribute('data-pf-pin-block', ''); list.parentNode.insertBefore(note, list.nextSibling); }
          if (note) { note.textContent = bad ? text : ''; note.hidden = !bad; }
          if (pay) { pay.classList.toggle('pf_payOff', bad); if (bad) pay.setAttribute('aria-disabled', 'true'); else pay.removeAttribute('aria-disabled'); }
        };
        block(false, '');
        if (!/^[1-9]\d{5}$/.test(pin)) return;
        (win.pfPin ? win.pfPin.check(pin).then(function () { return win.pfPin.quote; }) : win.fetch('/api/v1/pincode/' + pin, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; })).then(function (d) { // v54: the line + charge follow the chosen address
          if (d && d.status === 'no') block(true, typeof d.message === 'string' ? d.message : "We can't deliver to this pincode yet");
        }, function () { /* courier down = allowed (Ships across India) */ });
      });
      doc.addEventListener('click', function (e) { var a = e.target.closest && e.target.closest('[data-pf-continue][aria-disabled="true"]'); if (a) e.preventDefault(); });
    }

    function clearErrors() {
      if (genError) { genError.textContent = ''; genError.hidden = true; }
      var errs = doc.querySelectorAll('[data-pf-error]');
      for (var i = 0; i < errs.length; i++) {
        errs[i].textContent = '';
        errs[i].hidden = true;
      }
    }

    function showFieldErrors(errors) {
      clearErrors();
      for (var f in errors) {
        if (Object.prototype.hasOwnProperty.call(errors, f)) {
          var el = doc.querySelector('[data-pf-error="' + f + '"]');
          if (el) {
            el.textContent = errors[f];
            el.hidden = false;
          }
        }
      }
    }

    function openModal(editingData) {
      if (!modal) return;
      clearErrors();
      if (form) form.reset();
      var idField = doc.querySelector('[data-pf-field="id"]');
      if (idField) idField.value = '';

      var typeLabels = doc.querySelectorAll('[data-pf-type-label]');
      typeLabels.forEach(function (l) { l.classList.remove('mdI9xa_typeActive'); });
      var homeLabel = doc.querySelector('[data-pf-type-label="Home"]');
      if (homeLabel) homeLabel.classList.add('mdI9xa_typeActive');
      syncType();

      if (editingData) {
        if (title) title.textContent = 'Edit Address';
        if (idField) idField.value = editingData.id || '';
        ['name', 'house', 'street', 'city', 'state', 'pincode', 'label'].forEach(function (k) {
          var input = doc.querySelector('[data-pf-field="' + k + '"]');
          if (input) input.value = editingData[k] || '';
        });
        var phoneInput = doc.querySelector('[data-pf-field="phone"]');
        if (phoneInput && editingData.phone) {
          phoneInput.value = editingData.phone.replace(/^\+91\s*/, '');
        }
        var altInput = doc.querySelector('[data-pf-field="alternatePhone"]');
        if (altInput && editingData.alternatePhone) {
          altInput.value = editingData.alternatePhone.replace(/^\+91\s*/, '');
        }
        var isDef = doc.querySelector('[data-pf-field="isDefault"]');
        if (isDef) isDef.checked = !!editingData.isDefault;
        var giftBox = doc.querySelector('[data-pf-field="isGift"]');
        if (giftBox) giftBox.checked = !!editingData.isGift;
        var t = editingData.type || 'Home';
        var typeInput = doc.querySelector('[data-pf-field="type"][value="' + t + '"]');
        if (typeInput) {
          typeInput.checked = true;
          typeLabels.forEach(function (l) { l.classList.remove('mdI9xa_typeActive'); });
          var targetLabel = doc.querySelector('[data-pf-type-label="' + t + '"]');
          if (targetLabel) targetLabel.classList.add('mdI9xa_typeActive');
          syncType();
        }
      } else {
        if (title) title.textContent = 'Add New Address';
      }
      var gift = doc.querySelector('[data-pf-field="isGift"]');
      if (gift) gift.dispatchEvent(new win.Event('change')); // SF19-7: labels, pre-fill, verify step

      modal.hidden = false;
      if (form) form.dispatchEvent(new win.Event("pf-open")); // v52: the steps restart at 1 (a reopen during the close animation never flips hidden)
      if (held) return; // v52: one lock per open sheet (a second open must not lock twice: one close would leave the page frozen)
      held = true;
      if (win.PratyangiScroll) win.PratyangiScroll.lock(); // only the sheet scrolls
      if (win.PratyangiSheet) win.PratyangiSheet.open(modal, modal.querySelector('[role=dialog]'), closeModal); // SF15
    }

    var held = false; // this sheet holds the page scroll lock (not "is visible": a closing sheet is still visible)
    function closeModal() {
      if (!modal || !held) return;
      held = false;
      if (win.PratyangiScroll) win.PratyangiScroll.unlock();
      if (win.PratyangiSheet) win.PratyangiSheet.close(modal.querySelector('[role=dialog]'), function () { modal.hidden = true; }, modal); else modal.hidden = true;
      clearErrors();
    }

    if (openBtn) {
      openBtn.addEventListener('click', function () { openModal(null); });
    }

    // after a save the page reloads; pick the address that was just saved
    try {
      var picked = win.sessionStorage.getItem('pf-select-address');
      win.sessionStorage.removeItem('pf-select-address');
      var pickedCard = picked && list && list.querySelector('[data-pf-address-id="' + picked.replace(/[^0-9A-Za-z_-]/g, '') + '"]');
      var pickedRadio = pickedCard && pickedCard.querySelector('[data-pf-address-radio]');
      if (pickedRadio) { pickedRadio.checked = true; pickedRadio.dispatchEvent(new Event('change', { bubbles: true })); }
    } catch (x) { /* no storage: keep the default selection */ }

    // no saved address: the add-address form is the first thing the customer sees
    if (checkoutPage && !deliver && list && !list.querySelector('[data-pf-address-id]')) openModal(null);

    var closeBtns = doc.querySelectorAll('[data-pf-modal-close]');
    closeBtns.forEach(function (b) {
      b.addEventListener('click', closeModal);
    });

    doc.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && modal && !modal.hidden) closeModal();
    });

    if (modal) {
      modal.addEventListener('click', function (e) {
        if (e.target === modal) closeModal();
      });
    }

    var typeRadios = doc.querySelectorAll('[data-pf-field="type"]');
    typeRadios.forEach(function (r) {
      r.addEventListener('change', function () {
        var typeLabels = doc.querySelectorAll('[data-pf-type-label]');
        typeLabels.forEach(function (l) { l.classList.remove('mdI9xa_typeActive'); });
        var l = doc.querySelector('[data-pf-type-label="' + r.value + '"]');
        if (l) l.classList.add('mdI9xa_typeActive');
        syncType();
      });
    });

    if (list) {
      list.addEventListener('change', function (e) {
        if (e.target && e.target.matches('[data-pf-address-radio]')) {
          var cards = list.querySelectorAll('[data-pf-address-id]');
          cards.forEach(function (c) { c.classList.remove('FVHMJa_selected'); });
          var parent = e.target.closest('[data-pf-address-id]');
          if (parent) parent.classList.add('FVHMJa_selected');
        }
      });

      list.addEventListener('click', function (e) {
        var editBtn = e.target.closest('[data-pf-edit-address]');
        if (editBtn) {
          var raw = editBtn.getAttribute('data-address');
          if (raw) {
            try { openModal(JSON.parse(raw)); } catch (err) {}
          }
          return;
        }

        var deleteBtn = e.target.closest('[data-pf-delete-address]');
        if (deleteBtn) {
          var addrId = deleteBtn.getAttribute('data-pf-delete-address');
          if (!addrId) return;
          deleteBtn.disabled = true;
          win.fetch('/api/v1/addresses/' + encodeURIComponent(addrId), {
            method: 'DELETE',
            credentials: 'include'
          }).then(function (res) {
            if (res.ok || res.status === 204) {
              win.location.reload();
            } else {
              deleteBtn.disabled = false;
              alert('We could not delete that address. Please try again.');
            }
          }, function () {
            deleteBtn.disabled = false;
            alert('Connection problem. Please try again.');
          });
        }
      });
    }

    if (form) {
      var saving = false; // REQ1: a double tap or Enter while saving sends ONE request
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (saving) return;
        clearErrors();
        var idField = doc.querySelector('[data-pf-field="id"]');
        var addrId = idField ? idField.value.trim() : '';
        var isEdit = addrId !== '';

        var body = {
          type: (doc.querySelector('[data-pf-field="type"]:checked') || {}).value || 'Home',
          name: (doc.querySelector('[data-pf-field="name"]') || {}).value || '',
          phone: (doc.querySelector('[data-pf-field="phone"]') || {}).value || '',
          alternatePhone: (doc.querySelector('[data-pf-field="alternatePhone"]') || {}).value || '',
          label: (doc.querySelector('[data-pf-field="label"]') || {}).value || '',
          house: (doc.querySelector('[data-pf-field="house"]') || {}).value || '',
          street: (doc.querySelector('[data-pf-field="street"]') || {}).value || '',
          city: (doc.querySelector('[data-pf-field="city"]') || {}).value || '',
          state: (doc.querySelector('[data-pf-field="state"]') || {}).value || '',
          pincode: (doc.querySelector('[data-pf-field="pincode"]') || {}).value || '',
          isDefault: !!(doc.querySelector('[data-pf-field="isDefault"]') || {}).checked,
          isGift: !!(doc.querySelector('[data-pf-field="isGift"]') || {}).checked
        };

        var saveBtn = doc.querySelector('[data-pf-modal-save]');
        if (saveBtn) { saveBtn.disabled = true; saveBtn.textContent = 'Saving…'; }

        var url = isEdit ? '/api/v1/addresses/' + encodeURIComponent(addrId) : '/api/v1/addresses';
        var method = isEdit ? 'PUT' : 'POST';

        saving = true;
        win.fetch(url, {
          method: method,
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(body)
        }).then(function (res) {
          return res.json().catch(function () { return {}; }).then(function (data) {
            return { ok: res.ok, status: res.status, data: data };
          });
        }, function () {
          return { ok: false, status: 0, data: { message: 'We could not reach the server. Check your connection and try again.' } };
        }).then(function (res) {
          saving = false;
          if (saveBtn) { saveBtn.disabled = false; saveBtn.textContent = 'Save Address'; }
          if (res.ok) {
            closeModal();
            try { win.sessionStorage.setItem('pf-select-address', String((res.data.address || {}).id || addrId)); } catch (x) { /* no storage: the list just reloads */ }
            var offersBox = doc.querySelector('[data-pf-field="offers"]');
            var saved = offersBox && offersBox.checked && win.PratyangiOffers ? win.PratyangiOffers.save('address', true) : win.Promise.resolve();
            saved.then(function () { win.location.reload(); }); // the choice is stored before the page reloads
          } else if (res.status === 422 && res.data.errors) {
            showFieldErrors(res.data.errors);
          } else {
            if (genError) {
              genError.textContent = res.data.message || 'Something went wrong. Please try again.';
              genError.hidden = false;
            }
          }
        });
      });
    }
  })();

  /* SF9: phone verified inline (SMS_ENABLED only: the Verify button exists). Save waits for the tick; a number already proved for
     this account comes back {verified:true} with no SMS. Web OTP fills the code on Android Chrome; iOS offers it above the keyboard. */
  (function () {
    var btn = doc.querySelector('[data-pf-verify]');
    var form = doc.querySelector('[data-pf-modal-form]');
    if (!btn || !form) return;
    var phone = doc.querySelector('[data-pf-field="phone"]');
    var otpRow = doc.querySelector('[data-pf-otp]');
    var otp = doc.querySelector('[data-pf-otp-input]');
    var tick = doc.querySelector('[data-pf-verified]');
    var status = doc.querySelector('[data-pf-verify-status]');
    var verifiedFor = '';
    var abort = null;
    function digits() { return (phone.value || '').replace(/\D/g, '').replace(/^91(?=\d{10}$)/, ''); }
    function post(path, body) {
      return win.fetch('/api/v1/numbers/otp/' + path, { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, status: r.status, data: d }; }); }, function () { return { ok: false, status: 0, data: {} }; });
    }
    var giftBox = doc.querySelector('[data-pf-field="isGift"]');
    function isGift() { return !!(giftBox && giftBox.checked); }
    function sync() {
      var ok = verifiedFor !== '' && verifiedFor === digits();
      tick.hidden = !ok || isGift();
      btn.hidden = ok || isGift();
      if (isGift()) { otpRow.hidden = true; status.textContent = ''; }
      if (ok) { otpRow.hidden = true; if (abort) { abort.abort(); abort = null; } }
      var more = form.querySelector('.pf_moreDetails');
      if (more && !more.open && ['alternatePhone', 'label'].some(function (k) { var f = form.querySelector('[data-pf-field="' + k + '"]'); return f && f.value; })) more.open = true;
    }
    function done() { win.clearInterval(timer); verifiedFor = digits(); status.textContent = ''; otp.value = ''; sync(); }
    function check() {
      if (!/^\d{6}$/.test(otp.value)) return;
      status.textContent = 'Checking…';
      post('verify', { phone: digits(), code: otp.value }).then(function (r) {
        if (r.ok) { done(); return; }
        status.textContent = r.data.message || 'That code did not work. Please try again.';
        otp.value = '';
      });
    }
    // SF14: masked number, resend after the server's resendAfter, change number; "sent" only when the provider took it
    var wait = doc.querySelector('[data-pf-otp-wait]');
    var resend = doc.querySelector('[data-pf-otp-resend]');
    var timer = null;
    function countdown(s) {
      win.clearInterval(timer); resend.hidden = true;
      function tick() {
        if (s <= 0) { win.clearInterval(timer); wait.textContent = ''; resend.hidden = false; return; }
        wait.textContent = 'Resend in ' + Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); s--;
      }
      tick(); timer = win.setInterval(tick, 1000);
    }
    resend.addEventListener('click', function () { btn.click(); });
    doc.querySelector('[data-pf-otp-change]').addEventListener('click', function () {
      win.clearInterval(timer); otpRow.hidden = true; otp.value = ''; status.textContent = ''; phone.focus();
      if (abort) { abort.abort(); abort = null; }
    });
    btn.addEventListener('click', function () {
      if (!/^[6-9]\d{9}$/.test(digits())) { status.textContent = 'Enter a valid 10-digit mobile number'; return; }
      btn.disabled = true; resend.hidden = true;
      status.textContent = 'Sending code…';
      post('request', { phone: digits(), check: true }).then(function (r) {
        btn.disabled = false;
        if (r.ok && r.data.verified) { done(); return; }
        if (!r.ok || r.data.sent !== true) {
          status.textContent = 'Could not send code. Try again.';
          if (r.status === 429 && r.data.message) status.textContent = r.data.message; // the server's own limit text (wait time)
          if (!otpRow.hidden) resend.hidden = false;
          return;
        }
        otpRow.hidden = false;
        status.textContent = 'Code sent to +91 XXXXX X' + digits().slice(6);
        countdown(Number(r.data.resendAfter) || 30);
        otp.focus();
        if ('OTPCredential' in win && win.AbortController) { // Web OTP: only where the browser has it
          if (abort) abort.abort();
          abort = new win.AbortController();
          win.navigator.credentials.get({ otp: { transport: ['sms'] }, signal: abort.signal }).then(function (c) {
            if (c && c.code) { otp.value = c.code; check(); }
          }, function () { /* typed by hand, or cancelled */ });
        }
      });
    });
    otp.addEventListener('input', function () { otp.value = otp.value.replace(/\D/g, '').slice(0, 6); check(); }); // auto-submit at 6 digits
    phone.addEventListener('input', sync);
    if (giftBox) giftBox.addEventListener('change', sync);
    var modal = doc.querySelector('[data-pf-address-modal]');
    if (modal && win.MutationObserver) new win.MutationObserver(sync).observe(modal, { attributes: true, attributeFilter: ['hidden'] });
    sync();
  })();

  /* SF19-7: "Sending to someone else (gift)": receiver labels, an empty number (no pre-fill, no code); unticked = the buyer's own number pre-filled. */
  (function () {
    var modal = doc.querySelector('[data-pf-address-modal]');
    var box = doc.querySelector('[data-pf-field="isGift"]');
    var phone = doc.querySelector('[data-pf-field="phone"]');
    var note = doc.querySelector('[data-pf-prefill-note]');
    if (!modal || !box || !phone) return;
    var mine = modal.getAttribute('data-pf-account-mobile') || '';
    var labels = Array.prototype.slice.call(doc.querySelectorAll('[data-pf-gift-label]'));
    labels.forEach(function (l) { l.setAttribute('data-pf-own-label', l.textContent); });
    var edited = false; // an address being edited keeps its own number
    box.addEventListener('change', function (e) {
      var gift = box.checked, id = doc.querySelector('[data-pf-field="id"]');
      edited = !!(id && id.value);
      labels.forEach(function (l) { l.textContent = l.getAttribute(gift ? 'data-pf-gift-label' : 'data-pf-own-label'); });
      if (e.isTrusted || !edited) phone.value = gift ? '' : (edited ? phone.value : mine);
      if (note) note.hidden = gift || mine === '';
      phone.dispatchEvent(new win.Event('input', { bubbles: true }));
    });
  })();

  /* SF12 + v52: the sheet is 3 steps (Contact, Location, Address). Next/Save are never dead: a tap with a bad field shows its
     message, focuses it and scrolls to it (an earlier step's bad field opens that step). Enter = Next; a server error jumps to its step. */
  (function () {
    var form = doc.querySelector('[data-pf-modal-form]');
    var modal = doc.querySelector('[data-pf-address-modal]');
    var steps = form ? Array.prototype.slice.call(form.querySelectorAll('[data-pf-step]')) : [];
    if (steps.length !== 3) return;
    var back = form.querySelector('[data-pf-step-back]');
    var next = form.querySelector('[data-pf-step-next]');
    var save = form.querySelector('[data-pf-modal-save]');
    var no = form.querySelector('[data-pf-step-no]');
    var bar = form.querySelector('[data-pf-step-bar]');
    var at = 1;
    function val(k) { var f = form.querySelector('[data-pf-field="' + k + '"]'); return f ? String(f.value || '').trim() : ''; }
    function verified() { // SMS on: the number needs its tick (a gift's number does not)
      var tick = form.querySelector('[data-pf-verified]'), gift = form.querySelector('[data-pf-field="isGift"]');
      return !form.querySelector('[data-pf-verify]') || (gift && gift.checked) || (tick && !tick.hidden);
    }
    // the same rules as AddressValidator (server), so a Save the sheet allows is never refused
    var rules = {
      1: [['name', function (v) { return v.length >= 2; }, 'Enter the full name (at least 2 letters).'],
        ['phone', function (v) { return /^[6-9]\d{9}$/.test(v.replace(/\D/g, '').replace(/^91(?=\d{10}$)/, '')); }, 'Enter a valid 10-digit mobile number.'],
        ['phone', verified, 'Tap Verify to confirm this mobile number.']],
      2: [['pincode', function (v) { return /^[1-9]\d{5}$/.test(v); }, 'Enter a valid 6-digit pincode.'],
        ['city', function (v) { return v.length >= 2; }, 'Enter the city.'],
        ['state', function (v) { return v !== ''; }, 'Select the state.']],
      3: [['house', function (v) { return v !== ''; }, 'Enter the house, flat or building.'],
        ['street', function (v) { return v !== ''; }, 'Enter the street address or area.']]
    };
    function bad(n) { return rules[n].filter(function (r) { return !r[1](val(r[0])); })[0]; }
    function mark(k, text) {
      var p = form.querySelector('[data-pf-error="' + k + '"]'), f = form.querySelector('[data-pf-field="' + k + '"]');
      if (p) { p.textContent = text; p.hidden = !text; }
      if (f) { if (text) f.setAttribute('aria-invalid', 'true'); else f.removeAttribute('aria-invalid'); }
    }
    function check(n) { // true = step n is fine; else its first bad field is flagged
      rules[n].forEach(function (r) { mark(r[0], ''); });
      var r = bad(n);
      if (!r) return true;
      if (at !== n) show(n, false);
      mark(r[0], r[2]);
      var f = form.querySelector('[data-pf-field="' + r[0] + '"]');
      if (f) { f.focus({ preventScroll: true }); f.scrollIntoView({ block: 'center', behavior: win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); }
      return false;
    }
    function show(n, focus) {
      at = n;
      steps.forEach(function (s) { var h = Number(s.getAttribute('data-pf-step')) !== n; if (s.hidden !== h) s.hidden = h; });
      if (no) no.textContent = String(n);
      if (bar) bar.style.width = (n * 100 / 3) + '%';
      next.hidden = n === 3;
      save.hidden = n !== 3;
      next.disabled = false; save.disabled = false;
      back.textContent = n === 1 ? 'Cancel' : 'Back';
      if (focus) { var first = steps[n - 1].querySelector('input:not([type="hidden"]):not([type="radio"]), select'); if (first) first.focus({ preventScroll: true }); }
    }
    next.addEventListener('click', function () { if (check(at)) show(at + 1, true); });
    back.addEventListener('click', function () {
      if (at > 1) { show(at - 1, true); return; }
      var close = modal && modal.querySelector('[data-pf-modal-close]');
      if (close) close.click();
    });
    form.addEventListener("pf-open", function () { show(1, false); });
    form.addEventListener('input', function (e) { var k = e.target.getAttribute && e.target.getAttribute('data-pf-field'); if (k && e.target.hasAttribute('aria-invalid')) mark(k, ''); });
    form.addEventListener('submit', function (e) { // Enter before step 3 moves on; Save checks every step first (the save handler runs only when all are fine)
      if (at < 3) { e.preventDefault(); e.stopImmediatePropagation(); if (check(at)) show(at + 1, true); return; }
      if (!check(1) || !check(2) || !check(3)) { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);
    if (win.MutationObserver) {
      new win.MutationObserver(function () { if (modal.hidden === false && !modal.__pfOpen) { modal.__pfOpen = true; show(1, false); } else if (modal.hidden) { modal.__pfOpen = false; } })
        .observe(modal, { attributes: true, attributeFilter: ['hidden'] });
      new win.MutationObserver(function () { // a server error: show its step (only when it is another step: no observer <-> show() loop)
        var err = Array.prototype.filter.call(form.querySelectorAll('[data-pf-error]'), function (p) { return !p.hidden && p.textContent; })[0];
        var step = err && err.closest('[data-pf-step]'), n = step && Number(step.getAttribute('data-pf-step'));
        if (n && n !== at) show(n, false);
        var more = err && err.closest('details'); if (more && !more.open) more.open = true; // an optional field in "More details" opens it
      }).observe(form, { subtree: true, attributes: true, attributeFilter: ['hidden'] });
    }
    show(1, false);
  })();
  // P2 (Figma Addresses): the radio on /account/addresses makes that address the default
  doc.addEventListener('change', function (e) {
    var r = e.target;
    if (!r.matches || !r.matches('[data-pf-make-default]')) return;
    win.fetch('/api/v1/addresses/' + encodeURIComponent(r.value) + '/default', { method: 'POST', credentials: 'include' }).then(function (res) { if (res.ok) win.location.reload(); else r.checked = false; }, function () { r.checked = false; });
  });
})(window);
