/*
 * DL1 / p12 / v54: "Delivers to <pin>, <city> · by <date> · ₹<charge>" (or "FREE delivery") + Change, on the product page, bag and checkout.
 * The pin: signed in = the default address (GET /api/v1/addresses, asked once per browser session); guest = the last pin typed (localStorage "pf_pin").
 * GET /api/v1/pincode/<pin> gives the zone's date and rates (Shiprocket, else the zone map: never an outside map service); the charge is the same sum as
 * Shipping\Zones::chargePaise: first + extra x (qty - 1), free at or above freeAbovePaise. window.pfPin.quote = the last answer (bag-page.js uses it).
 */
(function (win, doc) {
  'use strict';
  var box = doc.querySelector('[data-pf="pincode"]');
  if (!box || box.__pf) return; box.__pf = true;
  var form = box.querySelector('[data-pf="pin-form"]'), text = box.querySelector('[data-pf="pin-text"]');
  var change = box.querySelector('[data-pf="pin-change"]'), err = box.querySelector('[data-pf="pincode-error"]');
  var api = win.pfPin = { quote: null, pin: '' };
  function store(k, v, session) { try { (session ? win.sessionStorage : win.localStorage)[v === null ? 'removeItem' : 'setItem'](k, v); } catch (e) { /* private mode */ } }
  function read(k, session) { try { return (session ? win.sessionStorage : win.localStorage).getItem(k) || ''; } catch (e) { return ''; } }
  function rs(p) { return '₹' + (p / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 }); }
  /** the charge for the box's data-goods / data-qty with quote q (null = not known yet) */
  api.charge = function (q) {
    q = q || api.quote;
    if (!q || typeof q.firstPaise !== 'number') return null;
    var goods = parseInt(box.getAttribute('data-goods'), 10) || 0, qty = Math.max(1, parseInt(box.getAttribute('data-qty'), 10) || 1);
    return q.freeAbovePaise > 0 && goods >= q.freeAbovePaise ? 0 : q.firstPaise + q.extraPaise * (qty - 1);
  };
  var fixed = box.getAttribute('data-pin') || ''; // the review page: the chosen address, no Change
  function editing(on) { if (fixed) on = false; form.hidden = !on; change.hidden = on || !api.pin || !!fixed; if (on) form.pincode.value = api.pin; }
  api.render = function () {
    var q = api.quote;
    if (!q) { text.textContent = 'Enter pincode for delivery date & charge'; return; }
    if (q.status === 'no') { text.textContent = q.message; box.classList.add('pf_pinNo'); return; }
    box.classList.remove('pf_pinNo');
    var c = api.charge(q);
    text.textContent = 'Delivers to ' + q.pincode + (q.city ? ', ' + q.city : '') + (q.eta ? ' · by ' + q.eta : '') + (c === null ? '' : c === 0 ? ' · FREE delivery' : ' · ' + rs(c));
    var opt = doc.querySelector('[data-pf="ship-option"]'); // checkout Delivery Options: this pincode's charge and date
    if (opt) { opt.textContent = (c === null ? '' : c === 0 ? 'FREE delivery' : rs(c)) + (q.eta ? ' · by ' + q.eta : '') + ' · to ' + q.pincode; opt.hidden = false; }
    doc.dispatchEvent(new CustomEvent('pf:pin', { detail: q })); // bag-page.js: the Shipping cell
  };
  function check(pin) {
    api.pin = pin; text.textContent = 'Checking ' + pin + '...'; editing(false);
    return win.fetch('/api/v1/pincode/' + pin, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      if (!d || d.status === 'invalid') { api.quote = null; api.render(); editing(true); if (d) { err.textContent = d.message; err.hidden = false; } return; }
      api.quote = d; err.hidden = true; api.render(); change.hidden = !!fixed;
    }, function () { api.quote = null; api.render(); editing(true); });
  }
  api.check = check;
  change.addEventListener('click', function () { editing(true); form.pincode.focus(); }); // focus only on a tap: on load it would raise the phone keyboard and hide the tray
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var pin = (form.pincode.value || '').replace(/\D/g, '');
    if (!/^[1-9]\d{5}$/.test(pin)) { err.textContent = 'Enter a 6-digit pincode.'; err.hidden = false; return; }
    err.hidden = true; store('pf_pin', pin); store('pf_pin_typed', pin, true); check(pin);
  });
  // the starting pin: the review page's address > the address picked on checkout > typed this session > the signed-in default address > the last typed (guest)
  var typed = read('pf_pin_typed', true), def = read('pf_pin_default', true), picked = '';
  try { var sel = doc.querySelector('input[name="selected_address"]:checked'), card = sel && sel.closest('[data-pf-address-id]'), ed = card && card.querySelector('[data-address]');
    picked = ed ? String(JSON.parse(ed.getAttribute('data-address')).pincode || '') : ''; } catch (e) { picked = ''; }
  function start(pin) { if (/^[1-9]\d{5}$/.test(pin)) check(pin); else { api.render(); editing(true); } }
  if (fixed || picked) start(fixed || picked);
  else if (typed) start(typed);
  else if (def) start(def === '-' ? read('pf_pin') : def);
  else {
    win.fetch('/api/v1/addresses', { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      var a = d && d.addresses && d.addresses[0]; // default first
      var pin = a && /^[1-9]\d{5}$/.test(a.pincode || '') ? a.pincode : '';
      store('pf_pin_default', pin || '-', true); start(pin || read('pf_pin'));
    }, function () { start(read('pf_pin')); });
  }
})(window, document);
