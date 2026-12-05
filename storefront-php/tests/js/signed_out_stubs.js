// p29: runs public/assets/coupon.js and tryon.js against a tiny fake page (no browser) and prints one JSON line:
// signed out = no fetch, an inline sign-in link, the code kept for after the sign-in; signed in = the API is called.
const fs = require('fs'), path = require('path');
const root = path.join(__dirname, '..', '..', 'public', 'assets');
function el(extra) {
  const o = { attributes: {}, children: [], textContent: '', className: '', value: '', href: '', listeners: {}, style: {},
    setAttribute(k, v) { this.attributes[k] = String(v); }, getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; },
    appendChild(c) { this.children.push(c); return c; }, addEventListener(t, f) { this.listeners[t] = f; }, contains() { return false; },
    querySelector() { return null; }, querySelectorAll() { return []; }, remove() {}, classList: { add() {}, remove() {} } };
  return Object.assign(o, extra || {});
}
function page(signedIn) {
  const calls = [], store = {}, session = {};
  const input = el({ value: '', closest: null }), msg = el(), held = el();
  const form = el({ querySelector(sel) { return sel.includes('coupon-code') ? input : sel.includes('coupon-msg') ? msg : sel.includes('coupon-applied') ? held : null; }, requestSubmit() {} });
  const docListeners = {};
  const doc = el({ documentElement: el(), body: el(), activeElement: null,
    querySelector(sel) { return sel === '[data-pf="coupon-form"]' ? form : sel === '.pSCCwa_accountLink' ? (signedIn ? el() : null) : null; },
    createElement() { return el(); }, addEventListener(t, f) { docListeners[t] = f; } });
  const win = { document: doc, location: { pathname: '/bag', search: '', href: '/bag' }, localStorage: { getItem: () => null, setItem() {} },
    sessionStorage: { getItem: (k) => session[k] ?? null, setItem: (k, v) => { session[k] = v; }, removeItem: (k) => { delete session[k]; } },
    fetch: (u) => { calls.push(String(u)); return Promise.resolve({ ok: false, status: 401, json: () => Promise.resolve({}) }); },
    addEventListener() {}, PratyangiMoney: (n) => String(n), setTimeout: (f) => 0 };
  return { calls, win, input, msg, form, session, docListeners };
}
function run(file, p) { new Function('window', 'document', 'fetch', fs.readFileSync(path.join(root, file), 'utf8') + '\n').call(p.win, p.win, p.win.document, p.win.fetch); } // coupon.js calls a bare fetch()
const out = {};
for (const signedIn of [false, true]) {
  const p = page(signedIn); run('coupon.js', p);
  p.input.value = 'diwali10'; p.form.listeners.submit({ preventDefault() {} });
  const a = p.msg.children[0];
  out['coupon_' + (signedIn ? 'in' : 'out')] = { fetches: p.calls.length, linkHref: a ? a.href : null, linkText: a ? a.textContent : null, kept: p.session['pf-coupon'] || null };
}
for (const signedIn of [false, true]) {
  const p = page(signedIn); run('tryon.js', p);
  const click = p.docListeners.click, target = { closest: () => ({ getAttribute: () => '' }) };
  try { click({ target, preventDefault() {}, stopImmediatePropagation() {} }); } catch (e) { out['tryon_err_' + signedIn] = String(e); }
  out['tryon_' + (signedIn ? 'in' : 'out')] = { fetches: p.calls.length, href: p.win.location.href };
}
console.log(JSON.stringify(out));
