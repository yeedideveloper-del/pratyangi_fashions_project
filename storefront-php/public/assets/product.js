/*
 * The product page's "Add to bag" button, in plain JavaScript (needs bag.js first).
 * Like the web's ProductView: a sold-out button does nothing; otherwise the SKU goes into the bag (key pratyangi-demo-bag,
 * event pratyangi-bag-change) and "Added to your bag. View bag" appears under the button.
 * SF1: with colours the bag line is "<sku>@<colourId>" with the colour's name and hex (same product, other colour = another line).
 * One difference: if the browser refuses to store the bag, the web still says "Added"; here the note says that bag changes will not persist.
 */
(function () {
  'use strict';
  if (window.__pfProduct) return; window.__pfProduct = true; // REQ1: loaded twice = set up once

  var doc = document;
  var button = doc.querySelector('[data-pf="add-product"]');
  var bag = window.PratyangiBag;
  if (!button || !bag) return;

  // EP3f: the result goes to the shared cart popup / toast (site.js, event pf:bag-added); no note under the button
  function show(result) {
    var title = doc.getElementById('product-title');
    doc.dispatchEvent(new window.CustomEvent('pf:bag-added', { detail: { sku: button.getAttribute('data-sku') || '', ok: result.ok, message: result.message, name: title ? title.textContent.trim() : '' } }));
  }


  button.addEventListener('click', function () {
    if (button.disabled) return;
    var sku = button.getAttribute('data-sku') || '';
    if (!sku) return;
    var colour = button.getAttribute('data-colour-id');
    var id = colour ? sku + '@' + colour : sku;
    var qtyBox = doc.querySelector('[data-pf="qty"]'); // SF5: 1..stock (max 10)
    var qty = qtyBox ? Math.max(1, Number(qtyBox.value) || 1) : 1;
    var before = 0;
    try { (bag.read().lines || []).forEach(function (l) { if (l.id === id) before = l.quantity; }); } catch (e) { before = 0; }
    var max = qtyBox ? Number(qtyBox.getAttribute('data-max')) || 1 : 0; // SF13A: never more in the bag than in stock
    if (max && before + qty > max) { show({ ok: false, message: 'Only ' + max + ' available' + (before ? ' (' + before + ' already in your bag).' : '.') }); return; }
    var result = colour ? bag.add(id, { colourId: Number(colour), colourName: button.getAttribute('data-colour-name') || '', hex: button.getAttribute('data-colour-hex') || '' }) : bag.add(id);
    if (result.ok && qty > 1) bag.setQuantity(id, before + qty);
    show(result);
  });

  /* SF13A: Recently viewed (this browser only, product pages of this shop, newest first, max 8, the open product left out) */
  (function () {
    var box = doc.querySelector('[data-pf-recent]');
    var win = window;
    if (!box) return;
    var KEY = 'pratyangi-recent';
    var me = { sku: box.getAttribute('data-rv-sku') || '', name: box.getAttribute('data-rv-name') || '', img: box.getAttribute('data-rv-img') || '', price: box.getAttribute('data-rv-price') || '' };
    var list = [];
    try { list = JSON.parse(win.localStorage.getItem(KEY)) || []; } catch (e) { list = []; }
    if (!Array.isArray(list)) list = [];
    list = list.filter(function (r) { return r && typeof r.sku === 'string' && r.sku !== '' && r.sku !== me.sku && typeof r.name === 'string' && /^\/(img\?|assets\/|uploads\/)/.test(String(r.img)); });
    var ul = box.querySelector('ul');
    list.slice(0, 8).forEach(function (r) {
      var a = doc.createElement('a');
      a.href = '/product?sku=' + encodeURIComponent(r.sku);
      var img = doc.createElement('img');
      img.src = r.img; img.alt = ''; img.width = 240; img.height = 300; img.loading = 'lazy'; img.decoding = 'async';
      var span = doc.createElement('span'); span.textContent = r.name;
      a.appendChild(img); a.appendChild(span);
      if (r.price) { var s = doc.createElement('strong'); s.textContent = String(r.price); a.appendChild(s); }
      var li = doc.createElement('li'); li.appendChild(a); ul.appendChild(li);
    });
    box.hidden = ul.children.length === 0;
    if (me.sku) {
      try { win.localStorage.setItem(KEY, JSON.stringify([me].concat(list).slice(0, 12))); } catch (e) { /* storage off: nothing remembered */ }
    }
  })();

  /* SF5: Description / Product details / Shipping & Returns tabs */
  var tabs = Array.prototype.slice.call(doc.querySelectorAll('[data-pf-tab]'));
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      tabs.forEach(function (t) {
        var on = t === tab, panel = doc.getElementById(t.getAttribute('aria-controls'));
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        if (panel) panel.hidden = !on;
      });
    });
  });

  /* SF13A: − 1 + stepper; + stops at stock (max 10) */
  var qtyIn = doc.querySelector('[data-pf="qty"]');
  var qLess = doc.querySelector('[data-pf-qty-less]');
  var qMore = doc.querySelector('[data-pf-qty-more]');
  function paintQty() {
    if (!qtyIn) return;
    var max = Number(qtyIn.getAttribute('data-max')) || 1, v = Math.min(Math.max(1, Number(qtyIn.value) || 1), max);
    qtyIn.value = String(v);
    if (qLess) qLess.disabled = v <= 1;
    if (qMore) qMore.disabled = v >= max;
  }
  if (qLess) qLess.addEventListener('click', function () { qtyIn.value = String((Number(qtyIn.value) || 1) - 1); paintQty(); });
  if (qMore) qMore.addEventListener('click', function () { qtyIn.value = String((Number(qtyIn.value) || 1) + 1); paintQty(); });
  function setQtyMax(left) {
    if (!qtyIn) return;
    qtyIn.setAttribute('data-max', String(Math.max(1, Math.min(left, 10))));
    paintQty();
    if (left < 1 && qMore) qMore.disabled = true;
  }

  /* SF1: colour chips. A tap shows that colour's gallery and puts ?colour=<id> in the address (back/forward work); a sold-out colour disables Add to bag. */
  var chips = Array.prototype.slice.call(doc.querySelectorAll('.pf_colourChip'));
  if (!chips.length) return;
  var stockLines = doc.querySelectorAll('.udK_nG_info p.udK_nG_stock:not(.pf_offerTill)'); // SF6: the stock line sits in .pf_buyRow
  var colourLabel = doc.querySelector('[data-pf="colour-label"]');
  var stockLine = stockLines[stockLines.length - 1]; // the last one; "Inclusive of all taxes" comes before it
  var soldNote = doc.querySelector('[data-pf="sold-note"]'), article = doc.querySelector('[data-pf="product"]'); // v54h
  var priceOk = button.textContent !== 'Price on request';

  function select(id) {
    // v54g: a sold-out colour can be chosen to see its photos (Add to bag stays off); the fallback prefers an in-stock colour
    var chip = chips.filter(function (c) { return c.getAttribute('data-colour-id') === String(id); })[0] || chips.filter(function (c) { return Number(c.getAttribute('data-avail')) > 0; })[0] || chips[0];
    if (!chip) return null;
    chips.forEach(function (c) { c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
    Array.prototype.forEach.call(doc.querySelectorAll('[data-colour-gal]'), function (g) {
      if (g.getAttribute('data-colour-gal') === chip.getAttribute('data-colour-id')) g.removeAttribute('hidden'); else g.setAttribute('hidden', '');
    });
    var left = Number(chip.getAttribute('data-avail')) || 0;
    button.setAttribute('data-colour-id', chip.getAttribute('data-colour-id'));
    button.setAttribute('data-colour-name', chip.getAttribute('data-colour-name') || '');
    button.setAttribute('data-colour-hex', chip.getAttribute('data-colour-hex') || '');
    if (priceOk) {
      button.disabled = left < 1;
      button.textContent = left < 1 ? 'Sold out' : 'Add to bag';
    }
    if (stockLine) {
      stockLine.textContent = left < 1 ? 'Sold out' : (left <= 3 ? 'Only ' + left + ' left' : 'In stock');
      stockLine.className = left < 1 ? 'udK_nG_stock udK_nG_soldOut' : 'udK_nG_stock';
    }
    setQtyMax(left);
    if (colourLabel) colourLabel.textContent = chip.getAttribute('data-colour-name') || '';
    var cn = chip.getAttribute('data-colour-name') || '', sub = doc.querySelector('[data-pf="subtitle"]'), hlc = doc.querySelector('[data-pf="hl-colour"]'); // v54h2: follow the chosen colour
    if (sub && cn && sub.getAttribute('data-fabric')) sub.textContent = sub.getAttribute('data-fabric') + ' | ' + cn;
    if (hlc && cn) hlc.textContent = 'Colour: ' + cn;
    if (article && priceOk) article.classList.toggle('pf_soldSel', left < 1); // v54h: CSS swaps the buy area
    if (soldNote) soldNote.textContent = soldNote.getAttribute(chips.some(function (c) { return c !== chip && Number(c.getAttribute('data-avail')) > 0; }) ? 'data-other' : 'data-all');
    var nf = doc.querySelector('[data-pf="notify"]'); // v54g: the Notify box follows the chosen colour
    if (nf) { nf.setAttribute('data-colour-id', chip.getAttribute('data-colour-id')); nf.parentNode.setAttribute('hidden', ''); var ok = nf.parentNode.querySelector('.pf_notifyOk'), er = nf.parentNode.querySelector('.pf_notifyErr'); if (ok) ok.textContent = ''; if (er) er.setAttribute('hidden', ''); var cta = doc.querySelector('[data-pf="notify-open"]'); if (cta) cta.setAttribute('aria-expanded', 'false'); }
    return chip;
  }

  chips.forEach(function (chip) {
    chip.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey) return; // a new tab keeps the plain link
      e.preventDefault();
      var id = chip.getAttribute('data-colour-id');
      select(id);
      var url = new URL(window.location.href);
      url.searchParams.set('colour', id);
      window.history.pushState({ colour: id }, '', url.pathname + url.search);
    });
  });
  window.addEventListener('popstate', function () {
    select(new URL(window.location.href).searchParams.get('colour') || '');
  });
})();

/*
 * STORE16b + SF1: the product galleries (one per colour). Thumbnails, dots and the desktop arrows scroll the photo strip only; swipe is the
 * browser's own scroll-snap; arrow keys move between photos. Without this script the thumbnails stay plain anchor links.
 */
(function () {
  'use strict';
  if (window.__pfGallery) return; window.__pfGallery = true;
  Array.prototype.forEach.call(document.querySelectorAll('.pf_galWrap'), function (wrap) {
    var gal = wrap.querySelector('.pf_gal');
    if (!gal || gal.children.length < 2) return;
    var thumbs = Array.prototype.slice.call(wrap.querySelectorAll('.pf_galThumbs a'));
    var dots = Array.prototype.slice.call(wrap.querySelectorAll('.pf_galDots span'));
    var count = gal.children.length;

    function current() { return Math.max(0, Math.min(count - 1, Math.round(gal.scrollLeft / (gal.clientWidth || 1)))); }
    function mark(i) {
      thumbs.forEach(function (a, n) {
        if (n === i) { a.setAttribute('aria-current', 'true'); a.classList.add('pf_galOn'); }
        else { a.removeAttribute('aria-current'); a.classList.remove('pf_galOn'); }
      });
      dots.forEach(function (d, n) { d.className = n === i ? 'pf_dotOn' : ''; });
    }
    function show(i) {
      i = Math.max(0, Math.min(count - 1, i));
      gal.scrollTo({ left: i * gal.clientWidth, behavior: 'smooth' });
      mark(i);
      return i;
    }

    thumbs.forEach(function (a, i) {
      a.addEventListener('click', function (e) { e.preventDefault(); show(i); }); // no hash, no page jump
    });
    var prev = wrap.querySelector('.pf_galPrev');
    var next = wrap.querySelector('.pf_galNext');
    if (prev) prev.addEventListener('click', function () { show(current() - 1); });
    if (next) next.addEventListener('click', function () { show(current() + 1); });
    var timer = 0;
    gal.addEventListener('scroll', function () { clearTimeout(timer); timer = setTimeout(function () { mark(current()); }, 80); }, { passive: true });
    function keys(e) {
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
        e.preventDefault();
        var i = show(current() + (e.key === 'ArrowRight' ? 1 : -1));
        if (e.currentTarget !== gal && thumbs[i]) thumbs[i].focus();
      }
    }
    gal.addEventListener('keydown', keys);
    thumbs.forEach(function (a) { a.addEventListener('keydown', keys); });
    mark(0);
  });
})();
// p11b C4: "Notify me" on a sold-out product / colour: one POST, the answer in the status line
(function () {
  var f = document.querySelector('[data-pf="notify"]');
  if (!f) return;
  var panel = f.parentNode, ok = panel.querySelector('.pf_notifyOk'), er = panel.querySelector('.pf_notifyErr'), cta = document.querySelector('[data-pf="notify-open"]');
  // v54h: the outline button opens the panel in place (no popup); on a phone it scrolls into view above the sticky button
  if (cta) cta.addEventListener('click', function () {
    var open = panel.hasAttribute('hidden');
    if (open) panel.removeAttribute('hidden'); else panel.setAttribute('hidden', '');
    cta.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) { panel.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); f.contact.focus({ preventScroll: true }); }
  });
  f.contact.addEventListener('focus', function () { setTimeout(function () { panel.scrollIntoView({ block: 'center' }); }, 300); }); // after the phone keyboard opens
  var what = function () { var b = document.querySelector('[data-pf="add-product"]'), n = b && b.getAttribute('data-colour-name'); return n || 'this saree'; };
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = f.querySelector('button'); btn.disabled = true;
    fetch('/api/v1/catalog/notify', { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign(/^[+\d][\d\s-]{9,}$/.test(f.contact.value.trim()) ? { mobile: f.contact.value.trim() } : { email: f.contact.value.trim() }, { sku: f.getAttribute('data-sku'), colourId: parseInt(f.getAttribute('data-colour-id'), 10) || 0 })) }) // v54g: 10+ digits = mobile, else email
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; }); }, function () { return { ok: false, d: {} }; })
      .then(function (r) {
        btn.disabled = false;
        if (r.ok) { er.setAttribute('hidden', ''); ok.textContent = '\u2713 We\'ll tell you when ' + what() + ' is back.'; }
        else { ok.textContent = ''; er.textContent = r.d.message || 'Please try again.'; er.removeAttribute('hidden'); f.contact.focus(); }
      });
  });
})();
