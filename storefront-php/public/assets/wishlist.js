/*
 * The /wishlist page: the SKUs saved by site.js (window.PratyangiWishlist) looked up in the catalogue (/api/v1/catalog/products, same cache as the
 * pages), each with Move to bag (bag.js, then removed from the wishlist) and Remove. A SKU the catalogue no longer has can only be removed.
 */
(function () {
  'use strict';
  if (window.__pfWishlistPage) return; window.__pfWishlistPage = true; // REQ1: loaded twice = set up once

  var doc = document;
  var root = doc.querySelector('[data-pf="wishlist"]');
  var strip = doc.querySelector('[data-pf="wish-strip"]'); // P2: the account overview's three cards
  var wish = window.PratyangiWishlist;
  var bag = window.PratyangiBag;
  if (!wish || !(strip || (root && bag))) return;
  var imgBase = '';
  var PER = 12, page = 1;
  var sizes = {}; // sku -> "S:1,M:1,..." from the page (Variants)

  function el(tag, className, text) {
    var node = doc.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }

  function note(text) {
    root.textContent = '';
    root.appendChild(el('p', 'pf_wishlist_note', text));
  }

  /** Every catalogue page until all wanted SKUs are found (the API pages 100 at a time). */
  function load(wanted, cursor, found) {
    var url = '/api/v1/catalog/products?limit=100' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : '');
    return window.fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('catalogue');
      return r.json();
    }).then(function (data) {
      (data.products || []).forEach(function (p) { if (wanted.indexOf(p.sku) !== -1) found[p.sku] = p; });
      return data.nextCursor && Object.keys(found).length < wanted.length ? load(wanted, data.nextCursor, found) : found;
    });
  }

  function row(sku, p) {
    var li = el('article', 'pf_wishlist_row');
    var img = el('img', 'pf_wishlist_img');
    img.alt = '';
    window.PratyangiImg(img, imgBase, p && p.imagePath, '(max-width: 767px) 110px, 25vw'); // PX1: resized through /img (lazy, async)
    // UI10: the picture sits in a 3:4 box with the eye (site.js Quick View reads the data-qv-* values below)
    var photo = el('div', 'pf_wishlist_photo');
    photo.appendChild(img);
    var inc = p ? window.PratyangiIncl(p) : null; // FIX2: incl. GST; null = "Price on request"
    var shown = inc === null ? 'Price on request' : window.PratyangiMoney(inc);
    if (p) {
      var qv = { sku: sku, name: p.name, price: shown, mrp: inc !== null && p.mrp > inc ? window.PratyangiMoney(p.mrp) : '', tax: inc === null ? '' : 'incl. of all taxes', sub: [p.color, p.size].filter(Boolean).join(' · '),
        stock: p.inStock ? 'In stock' : 'Out of stock', instock: p.inStock && inc !== null ? '1' : '0', img: img.src, href: '/product?sku=' + encodeURIComponent(sku) };
      Object.keys(qv).forEach(function (k) { li.setAttribute('data-qv-' + k, qv[k] || ''); });
      var eye = el('button', 'pf_eye', '');
      eye.type = 'button';
      eye.setAttribute('data-pf', 'quick-view');
      eye.setAttribute('aria-haspopup', 'dialog');
      eye.setAttribute('aria-label', 'Quick view ' + p.name);
      eye.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>';
      photo.appendChild(eye);
    }
    var info = el('div', 'pf_wishlist_info');
    var title = el('a', 'pf_wishlist_name', p ? p.name : 'No longer available');
    if (p) title.href = '/product?sku=' + encodeURIComponent(sku);
    info.appendChild(title);
    if (p) info.appendChild(el('p', 'pf_wishlist_price', shown + (p.inStock ? '' : ' \u00B7 Out of stock')));
    var actions = el('div', 'pf_wishlist_actions');
    if (p && p.inStock && inc !== null) {
      var move = el('button', 'pf_acct_btn', 'Move to bag');
      move.type = 'button';
      if (sizes[sku]) {
        // a sized product: site.js opens the size picker (never added without a size); it leaves the wishlist once the size is in the bag
        move.setAttribute('data-pf', 'add-to-bag');
        move.setAttribute('data-sku', sku);
        move.setAttribute('data-sizes', sizes[sku]);
      } else {
        move.addEventListener('click', function () {
          if (bag.add(sku).ok) wish.remove(sku);
        });
      }
      actions.appendChild(move);
    }
    var remove = el('button', 'pf_acct_link', 'Remove');
    remove.type = 'button';
    remove.addEventListener('click', function () { wish.remove(sku); });
    actions.appendChild(remove);
    li.appendChild(photo); li.appendChild(info); li.appendChild(actions);
    return li;
  }

  var tools = doc.querySelector('[data-pf="wish-tools"]');
  var total = doc.querySelector('[data-pf="wish-total"]');
  var sortBox = doc.querySelector('[data-pf="wish-sort"]');
  function showTools(n) {
    if (!tools) return;
    tools.hidden = n < 1;
    if (total) total.textContent = n + (n === 1 ? ' Item' : ' Items');
  }

  var token = 0;
  function draw() {
    var skus = wish.read();
    var mine = ++token;
    showTools(skus.length);
    if (!skus.length) {
      root.textContent = '';
      root.appendChild(window.PratyangiEmptyState('heart', 'Your wishlist is empty.', 'Tap the heart on any saree to save it here.'));
      return;
    }
    load(skus, '', {}).then(function (found) {
      if (mine !== token) return; // a newer draw replaced this one
      root.textContent = '';
      var order = skus.slice().reverse(); // newest first
      var by = sortBox ? sortBox.value : 'new';
      if (by !== 'new') order.sort(function (a, b) { var pa = found[a] ? window.PratyangiIncl(found[a]) || 0 : 0, pb = found[b] ? window.PratyangiIncl(found[b]) || 0 : 0; return by === 'low' ? pa - pb : pb - pa; });
      var pages = Math.max(1, Math.ceil(order.length / PER)); if (page > pages) page = pages;
      order.slice((page - 1) * PER, page * PER).forEach(function (sku) { root.appendChild(row(sku, found[sku] || null)); });
      pager(pages);
    }, function () { if (mine === token) note('We could not load your wishlist. Please try again.'); });
  }

  function pager(pages) {
    var nav = doc.querySelector('[data-pf="wish-pager"]');
    if (!nav) return;
    nav.textContent = ''; nav.hidden = pages < 2;
    function btn(label, to, aria) { var b = el('button', null, label); b.type = 'button'; if (aria) b.setAttribute('aria-label', aria); if (to === page && !aria) b.setAttribute('aria-current', 'page'); b.disabled = to < 1 || to > pages; b.addEventListener('click', function () { page = to; draw(); root.scrollIntoView({ block: 'start' }); }); nav.appendChild(b); }
    btn('\u2039', page - 1, 'Previous page');
    for (var i = 1; i <= pages; i++) btn(String(i), i);
    btn('\u203A', page + 1, 'Next page');
  }
  function drawStrip() { // three newest saved sarees; none = panel stays hidden
    var skus = wish.read().slice().reverse().slice(0, 3), panel = strip.closest('[data-pf="wish-panel"]');
    if (!skus.length) { if (panel) panel.hidden = true; return; }
    load(skus, '', {}).then(function (found) {
      strip.textContent = '';
      skus.forEach(function (sku) {
        var p = found[sku]; if (!p) return;
        var li = el('li'), a = el('a'), img = el('img'), inc = window.PratyangiIncl(p);
        a.href = '/product?sku=' + encodeURIComponent(sku); img.alt = '';
        window.PratyangiImg(img, strip.getAttribute('data-pf-img') || '', p.imagePath, '(max-width: 767px) 45vw, 22vw');
        a.appendChild(img); a.appendChild(el('span', null, p.name)); a.appendChild(el('b', null, inc === null ? 'Price on request' : window.PratyangiMoney(inc)));
        li.appendChild(a); strip.appendChild(li);
      });
      if (panel) panel.hidden = !strip.children.length;
    }, function () { if (panel) panel.hidden = true; });
  }
  if (strip) { drawStrip(); window.addEventListener(wish.EVENT, drawStrip); }
  if (!root || !bag) return;
  imgBase = root.getAttribute('data-pf-img') || '';
  try { sizes = JSON.parse(root.getAttribute('data-pf-sizes') || '{}'); } catch (e) { sizes = {}; }
  document.addEventListener('pf:bag-added', function (event) {
    var d = event.detail || {};
    if (d.ok && d.sku && d.opener && d.opener.closest && d.opener.closest('.pf_wishlist_actions')) wish.remove(d.sku.split('~')[0]); // only this page's "Move to bag"
  });
  if (sortBox) sortBox.addEventListener('change', draw);
  draw();
  window.addEventListener(wish.EVENT, draw);
})();
