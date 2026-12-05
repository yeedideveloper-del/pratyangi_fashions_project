/*
 * The bag page (/bag) and the order summary of the checkout page (/checkout), in plain JavaScript. It does what the web's BagView, CheckoutView,
 * lib/bag.ts, lib/useCatalog.ts (useBagItems), lib/catalogApi.ts and lib/pricing.ts do for the real store:
 *   - the lines are the saved bag (window.PratyangiBag, bag.js: key "pratyangi-demo-bag", event "pratyangi-bag-change", the "storage" event for other tabs);
 *   - each line is checked against GET /api/v1/catalog/products?limit=100[&cursor=...] (a public read: no cookies, 10 s timeout, at most 20 pages,
 *     one request shared for 30 s) and is ok / limited / soldOut / gone / checking / unverified; a line is never dropped from the saved bag;
 *   - prices are rupees; tax is added on top line by line in whole paise (rounded half up), the same rule as the order will use.
 * Every value from the catalogue or the bag is written with textContent / setAttribute, never as HTML. No libraries, no inline script.
 */
(function (win) {
  'use strict';
  if (win.__pfBagPage) return; win.__pfBagPage = true; // REQ1: loaded twice = set up once
  // p12 B5 / v54: the delivery charge for goods (after coupon) in paise and qty items: the pincode's zone rates (pincode.js, same sum as
  // Shipping\Zones::chargePaise); no pincode yet = the fallback charge in the Shipping cell (ShopInfo::shippingCell). Also fills the cell.
  win.pfShipPaise = function (goodsPaise, qty) {
    var cell = win.document.querySelector('[data-pf="shipping"]'), box = win.document.querySelector('[data-pf="pincode"]');
    if (!cell) return 0;
    if (box) { box.setAttribute('data-goods', String(goodsPaise)); if (qty) box.setAttribute('data-qty', String(qty)); }
    var flat = parseInt(cell.getAttribute('data-flat'), 10) || 0, min = parseInt(cell.getAttribute('data-min'), 10) || 0;
    var zoned = win.pfPin && win.pfPin.charge();
    var ship = goodsPaise <= 0 ? 0 : typeof zoned === 'number' ? zoned : (min > 0 && goodsPaise >= min ? 0 : flat); // EP4i: nothing to sell = no delivery charge
    if (win.pfPin && win.pfPin.quote) win.pfPin.render();
    win.pfShipLast = typeof zoned === 'number' ? ship : undefined; // only a pincode-based charge is checked at Pay
    cell.textContent = ship > 0 ? '₹' + (ship / 100).toLocaleString('en-IN') : 'Free';
    return ship;
  };

  var doc = win.document;
  var Bag = win.PratyangiBag;
  var root = doc.querySelector('[data-pf-bag-page]');
  if (!root || !Bag) return;
  var checkoutMode = root.getAttribute('data-pf-bag-page') === 'checkout';
  var P = checkoutMode ? 'FVHMJa_' : 'BpPmcW_';
  var PLACEHOLDER = '/assets/figma/model-1.webp'; // SF24
  var IMAGE_BASE = root.getAttribute('data-pf-image-base') || ''; // the ERP serves its pictures at its own address: base + "/" + image_path
  var FIGMA = '/assets/images/figma/';

  /* ---------------------------------------------------------------- formatting and pricing (lib/catalog.ts, lib/pricing.ts) */

  function formatInr(value) { return win.PratyangiMoney(value); } // the shared price format (site.js)
  var formatRs = formatInr;
  function discountPercent(product) { return Math.round((1 - lineInclPaise(product, 1) / 100 / product.compareAtInr) * 100); }
  function productHref(sku) { return '/product?sku=' + encodeURIComponent(sku); }
  // FIX3: prices include GST. The GST inside a line, the server's rule (app/Support/Gst.php): taxable = line x 100 / (100 + rate) half up, GST = line - taxable
  function gstInside(linePaise, taxBp) { return taxBp > 0 && linePaise > 0 ? linePaise - Math.floor((linePaise * 20000 + 10000 + taxBp) / ((10000 + taxBp) * 2)) : 0; }
  function lineTaxPaise(unitPaise, quantity, taxBp) { return gstInside(unitPaise * quantity, taxBp); }
  function lineInclPaise(product, quantity) { return Math.round(product.priceInr * 100) * quantity; } // the price as is
  // Telangana delivery = CGST + SGST (SGST gets the odd paisa), else IGST; per line, summed
  function gstSplit(lineTaxes, state) {
    var intra = String(state || '').trim().toLowerCase() === 'telangana', out = { cgst: 0, sgst: 0, igst: 0 };
    lineTaxes.forEach(function (t) { if (intra) { out.cgst += Math.floor(t / 2); out.sgst += Math.floor((t + 1) / 2); } else out.igst += t; });
    return out;
  }
  // the "GST inside" row: on checkout it follows the chosen delivery address (Telangana = CGST + SGST, else IGST); on the bag one line
  var lastView = null;
  function deliveryState() {
    var b = checkoutMode ? doc.querySelector('.FVHMJa_selected [data-address]') : null;
    try { return b ? (JSON.parse(b.getAttribute('data-address')) || {}).state || '' : ''; } catch (x) { return ''; }
  }
  function renderTax() {
    var row = qs('tax-row'), label = row && row.querySelector('dt'), value = qs('tax');
    if (!row || !lastView) return;
    row.hidden = !(lastView.taxPaise > 0);
    var st = deliveryState(), s = gstSplit(lastView.lineTaxes, st);
    // SF18: "GST included ₹X" on one line, the split small and grey under it
    var split = qs('tax-split');
    if (split) {
      split.hidden = st === '';
      split.textContent = st === '' ? '' : s.igst > 0 ? '(IGST ' + formatRs(s.igst / 100) + ')' : '(CGST ' + formatRs(s.cgst / 100) + ' + SGST ' + formatRs(s.sgst / 100) + ')';
    } else if (label) label.textContent = 'GST included';
    if (value) value.textContent = formatRs(lastView.taxPaise / 100);
  }
  if (checkoutMode) doc.addEventListener('click', function () { win.setTimeout(renderTax, 0); }); // a new address may have been picked

  /* ---------------------------------------------------------------- the catalogue (lib/catalogApi.ts, lib/useCatalog.ts) */

  var PAGE_LIMIT = 100;
  var MAX_PAGES = 20;
  var TIMEOUT_MS = 10000;
  var REUSE_MS = 30000;
  var shared = null;

  function CatalogError(message, canRetry) {
    this.message = message;
    this.canRetry = canRetry !== false;
  }

  function isApiProduct(item) {
    return !!item && typeof item === 'object'
      && typeof item.sku === 'string' && typeof item.name === 'string'
      && typeof item.price === 'number' && typeof item.mrp === 'number'
      && typeof item.inStock === 'boolean' && typeof item.availableQuantity === 'number'
      && (item.taxPercent === undefined || item.taxPercent === null || (typeof item.taxPercent === 'number' && item.taxPercent >= 0 && item.taxPercent <= 100));
  }

  function mapProduct(item) {
    return {
      id: item.sku,
      name: item.name,
      subtitle: [item.color, item.size].filter(Boolean).join(' · '),
      priceInr: item.price,
      compareAtInr: item.mrp,
      inStock: item.inStock,
      availableQuantity: item.availableQuantity,
      taxPercent: item.taxPercent === null ? null : item.taxPercent || 0, // null = no ERP tax rate: "Price on request", not sold
      imagePath: typeof item.imagePath === 'string' ? item.imagePath : '',
      colours: Array.isArray(item.colours) ? item.colours : null, // SF1: [{id, name, hex, available}] or null (no colours)
      tags: typeof item.fabric === 'string' && item.fabric.trim() ? [item.fabric.trim()] : [] // P2: chips = the ERP fabric only (the API's contract keys have no occasion); none = no chip
    };
  }

  function fetchPage(url) {
    var controller = typeof win.AbortController === 'function' ? new win.AbortController() : null;
    var timer = win.setTimeout(function () { if (controller) controller.abort(); }, TIMEOUT_MS);
    var options = { credentials: 'same-origin' }; // SF5: 'omit' dropped the staging Directory Privacy login (401 -> "could not check stock")
    if (controller) options.signal = controller.signal;
    return win.fetch(url, options).then(function (response) {
      if (!response.ok) {
        if (response.status === 503) throw new CatalogError('The catalogue is not available right now. Please try again in a moment.');
        if (response.status === 429) throw new CatalogError('Too many requests. Please wait a minute and try again.');
        throw new CatalogError('We could not load the catalogue. Please try again.');
      }
      return response.json().then(function (body) {
        if (!body || !Array.isArray(body.products)) throw new CatalogError('The store sent an answer we could not read. Please try again.');
        return { products: body.products.filter(isApiProduct), nextCursor: typeof body.nextCursor === 'string' ? body.nextCursor : null };
      }, function () {
        throw new CatalogError('The store sent an answer we could not read. Please try again.');
      });
    }, function () {
      throw new CatalogError('We could not reach the store. Check your connection and try again.');
    }).then(function (page) {
      win.clearTimeout(timer);
      return page;
    }, function (error) {
      win.clearTimeout(timer);
      throw error;
    });
  }

  function fetchCatalog() {
    var products = [];
    function next(cursor, pageNumber) {
      if (pageNumber >= MAX_PAGES) throw new CatalogError('The catalogue is too large to load in one go. Please try again later.');
      var url = '/api/v1/catalog/products?limit=' + PAGE_LIMIT + (cursor ? '&cursor=' + encodeURIComponent(cursor) : '');
      return fetchPage(url).then(function (page) {
        page.products.forEach(function (item) { products.push(mapProduct(item)); });
        return page.nextCursor ? next(page.nextCursor, pageNumber + 1) : products;
      });
    }
    return next(null, 0);
  }

  function loadCatalog(forceFresh) {
    if (!forceFresh && shared && Date.now() - shared.at < REUSE_MS) return shared.promise;
    var entry = { at: Date.now(), promise: fetchCatalog() };
    shared = entry;
    entry.promise.then(null, function () { if (shared === entry) shared = null; });
    return entry.promise;
  }

  /* ---------------------------------------------------------------- state */

  var state = {
    lines: [],
    ready: false,
    message: '',
    flash: '',
    catalog: { status: 'loading' }
  };

  function loadBag() {
    var saved = Bag.read();
    state.lines = saved.lines;
    state.message = saved.message;
    state.ready = true;
  }

  function loadProducts(forceFresh) {
    state.catalog = { status: 'loading' };
    var attempt = loadCatalog(forceFresh);
    attempt.then(function (products) {
      state.catalog = { status: 'ready', products: products };
      render();
    }, function (error) {
      state.catalog = {
        status: 'error',
        message: error instanceof CatalogError ? error.message : 'We could not load the catalogue. Please try again.',
        canRetry: error instanceof CatalogError ? error.canRetry : true
      };
      render();
    });
  }

  function baseSku(id) { return id.split('@')[0].split('~')[0]; }

  /** SF1: "Colour: Red" with its swatch (nothing for a line without a colour). */
  function colourLine(item, cls) {
    var p = h('p', cls || null);
    if (!item.colourName) return p;
    var dot = h('span', 'pf_swatch' + (item.hex ? '' : ' pf_swatchMulti'));
    if (item.hex) dot.style.background = item.hex;
    dot.setAttribute('aria-hidden', 'true');
    p.appendChild(dot);
    p.appendChild(doc.createTextNode('Colour: ' + item.colourName));
    return p;
  }

  /** The bag checked against the catalogue (useBagItems). */
  function bagItems() {
    var items = state.lines.map(function (line) {
      var product;
      if (state.catalog.status === 'ready') {
        for (var i = 0; i < state.catalog.products.length; i++) {
          if (state.catalog.products[i].id === baseSku(line.id)) { product = state.catalog.products[i]; break; }
        }
      }
      // a sized line's id is the variant SKU "<sku>~<size>" (UI10 DEMO); a colour line's is "<sku>@<colourId>" (SF1); the product is the base SKU
      var item = { id: line.id, quantity: line.quantity, sku: baseSku(line.id), size: line.id.split('@')[0].split('~')[1] || '', colourName: line.colourName || '', hex: line.hex || '' };
      if (state.catalog.status === 'loading') { item.state = 'checking'; return item; }
      if (state.catalog.status === 'error') { item.state = 'unverified'; return item; }
      if (!product) { item.state = 'gone'; return item; }
      item.product = product;
      var colour = null;
      var colourId = line.id.indexOf('@') > 0 ? Number(line.id.split('@')[1]) : 0;
      if (colourId && product.colours) {
        colour = product.colours.filter(function (c) { return c.id === colourId; })[0] || null;
        if (!colour) { item.state = 'gone'; return item; } // the colour is no longer sold
        item.colourName = colour.name; item.hex = colour.hex || '';
      }
      if (!(colour ? colour.available > 0 : product.inStock) || product.taxPercent === null) { item.state = 'soldOut'; return item; }
      var available = colour ? colour.available : product.availableQuantity;
      if (available !== undefined && available < line.quantity) { item.state = 'limited'; item.available = available; return item; }
      item.state = 'ok';
      if (available !== undefined) item.available = available;
      return item;
    });
    function counted(item) { return item.state === 'ok' ? item.quantity : item.state === 'limited' ? (item.available || 0) : 0; }
    var netPaise = 0;
    var taxPaise = 0;
    var lineTaxes = [];
    var finalTotals = true;
    var problem = null;
    items.forEach(function (item) {
      if (item.state !== 'ok') finalTotals = false;
      if (!item.product) return;
      var unit = Math.round(item.product.priceInr * 100);
      var quantity = counted(item);
      netPaise += unit * quantity;
      var t = lineTaxPaise(unit, quantity, Math.round(item.product.taxPercent * 100));
      lineTaxes.push(t);
      taxPaise += t;
    });
    function any(names) { return items.some(function (item) { return names.indexOf(item.state) !== -1; }); }
    if (any(['unverified'])) problem = 'unverified';
    else if (any(['checking'])) problem = 'checking';
    else if (any(['soldOut', 'gone', 'limited'])) problem = 'unavailable';
    // FIX3: the GST is inside the prices, so the total is the sum of the prices
    return { items: items, counted: counted, netPaise: netPaise, taxPaise: taxPaise, lineTaxes: lineTaxes, totalPaise: netPaise, totalsFinal: finalTotals, problem: problem };
  }

  /* ---------------------------------------------------------------- small DOM helpers */

  function h(tag, className, text) {
    var node = doc.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function figmaImg(file, size) {
    var image = doc.createElement('img');
    image.alt = '';
    image.setAttribute('loading', 'lazy');
    image.width = size;
    image.height = size;
    image.setAttribute('decoding', 'async');
    image.setAttribute('data-nimg', '1');
    image.style.color = 'transparent';
    image.src = FIGMA + file;
    return image;
  }

  function fillImg(name, imagePath) {
    var image = doc.createElement('img');
    image.alt = name;
    image.setAttribute('loading', 'lazy');
    image.setAttribute('decoding', 'async');
    image.setAttribute('data-nimg', 'fill');
    image.setAttribute('style', 'position:absolute;height:100%;width:100%;left:0;top:0;right:0;bottom:0;object-position:center top;color:transparent');
    win.PratyangiImg(image, IMAGE_BASE, imagePath, '(max-width: 767px) 110px, 200px'); // PX1: resized through /img
    image.onerror = function () { image.onerror = null; image.removeAttribute('srcset'); image.src = PLACEHOLDER; }; // a picture the ERP cannot give
    return image;
  }

  function button(label, className, onClick) {
    var node = h('button', className, label);
    node.type = 'button';
    if (onClick) node.addEventListener('click', onClick);
    return node;
  }

  function qs(name) { return root.querySelector('[data-pf="' + name + '"]'); }
  function qsa(name) { return Array.prototype.slice.call(root.querySelectorAll('[data-pf="' + name + '"]')); }
  function clear(node) { while (node.firstChild) node.removeChild(node.firstChild); }

  /* ---------------------------------------------------------------- actions (lib/bag.ts commit) */

  function commit(update) {
    var next = update(state.lines);
    var result = Bag.write(next);
    state.lines = next;
    if (!result.ok) state.message = result.message;
    render();
  }

  function removeLine(id) {
    commit(function (current) { return current.filter(function (line) { return line.id !== id; }); });
  }

  // CART-UX-1: "−" at qty 1 removes the line; "Removed · Undo" (toast style, fixed = no layout shift) for 5 s puts it back at qty 1
  var undoBar = null, undoTimer = 0;
  function removeByMinus(id) {
    var at = -1, line = null;
    state.lines.forEach(function (l, i) { if (l.id === id) { at = i; line = l; } });
    if (!line) return;
    removeLine(id);
    if ('vibrate' in navigator) navigator.vibrate(12);
    if (undoBar) undoBar.remove();
    win.clearTimeout(undoTimer);
    undoBar = doc.createElement('div');
    undoBar.className = 'pf_toast';
    undoBar.setAttribute('role', 'status');
    undoBar.setAttribute('data-pf', 'undo-bar');
    undoBar.appendChild(doc.createTextNode('Removed · '));
    var undo = button('Undo', null, function () {
      win.clearTimeout(undoTimer); undoBar.remove(); undoBar = null;
      commit(function (current) {
        if (current.some(function (l) { return l.id === id; })) return current;
        var next = current.slice();
        next.splice(Math.min(at, next.length), 0, Bag.withColour({ id: id, quantity: 1 }, line));
        return next;
      });
    });
    undo.setAttribute('data-pf', 'undo');
    undo.style.cssText = 'background:none;border:0;color:inherit;font:inherit;text-decoration:underline;padding:0;cursor:pointer';
    undoBar.appendChild(undo);
    doc.body.appendChild(undoBar);
    undoTimer = win.setTimeout(function () { if (undoBar) { undoBar.remove(); undoBar = null; } }, 5000);
  }

  function setQuantity(id, quantity) {
    var value = Math.min(Math.max(1, quantity), Bag.MAX);
    commit(function (current) {
      return current.map(function (line) { return line.id === id ? Bag.withColour({ id: line.id, quantity: value }, line) : line; });
    });
  }

  /* ---------------------------------------------------------------- rendering */

  var UNKNOWN_NOTE = {
    checking: 'Checking availability…',
    unverified: 'Price and stock could not be checked.',
    gone: 'This item is no longer available.'
  };
  var BAG_PROBLEM = {
    unverified: 'Bag saved. Totals are not final yet.',
    checking: 'Checking stock and prices…',
    unavailable: 'Some items are unavailable. Remove or reduce them.'
  };
  var CHECKOUT_PROBLEM = {
    unverified: 'Stock not checked. Totals are not final.',
    checking: 'Checking stock and prices…',
    unavailable: 'Some items are unavailable. Change them in your bag.'
  };

  function bagLine(item, view) {
    var product = item.product;
    var article = h('article', P + 'item');
    if (!product) {
      article.appendChild(h('div', P + 'photo'));
      var info = h('div', P + 'info');
      var details = h('div', P + 'details');
      details.appendChild(h('h2', null, 'Item ' + item.id));
      var note = h('p', null, UNKNOWN_NOTE[item.state]);
      if (item.state === 'checking') note.setAttribute('role', 'status');
      details.appendChild(note);
      info.appendChild(details);
      var actions = h('div', P + 'actions');
      var secondary = h('div', P + 'secondary');
      var remove = button('Remove', null, function () { removeLine(item.id); });
      remove.insertBefore(figmaImg('trash.svg', 19), remove.firstChild);
      secondary.appendChild(remove);
      actions.appendChild(secondary);
      info.appendChild(actions);
      article.appendChild(info);
      return article;
    }
    var photo = h('div', P + 'photo');
    var pic = fillImg(product.name, product.imagePath);
    photo.appendChild(pic);
    quickViewData(article, photo, product, item, pic);
    article.appendChild(photo);

    var body = h('div', P + 'info');
    var text = h('div', P + 'details');
    var title = h('h2');
    var link = h('a', null, product.name);
    link.setAttribute('href', productHref(item.sku));
    title.appendChild(link);
    text.appendChild(title);
    if (product.tags.length) text.appendChild(tagChips(product));
    var sub = item.colourName ? '' : product.subtitle.replace(/ · [^·]*$/, ''); // SF13A: a colour line shows only "Colour: X"
    if (item.size || (!item.colourName && product.subtitle)) text.appendChild(h('p', null, item.size ? (sub ? sub + ' · ' : '') + 'Size ' + item.size : product.subtitle));
    if (item.colourName) text.appendChild(colourLine(item));
    body.appendChild(text);

    if (item.state === 'soldOut') {
      var out = h('p', P + 'status', 'Out of stock. Not in total; please remove.');
      out.setAttribute('role', 'alert');
      body.appendChild(out);
    }
    if (item.state === 'limited') {
      var limited = h('p', P + 'status', 'Only ' + item.available + ' left, but you have ' + item.quantity + ' in your bag. ');
      limited.setAttribute('role', 'alert');
      limited.appendChild(button('Change to ' + item.available, null, function () { setQuantity(item.id, Math.max(1, item.available || 1)); }));
      body.appendChild(limited);
    }

    var row = h('div', P + 'actions');
    var group = h('div', P + 'quantity');
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', 'Quantity for ' + product.name);
    var less = button('−', null, function () { if (item.quantity > 1) setQuantity(item.id, item.quantity - 1); else removeByMinus(item.id); });
    less.setAttribute('aria-label', item.quantity <= 1 ? 'Remove ' + product.name : 'Decrease quantity');
    var shown = h('output', null, String(item.quantity));
    shown.setAttribute('aria-live', 'polite');
    var more = button('+', null, function () { setQuantity(item.id, item.quantity + 1); });
    more.setAttribute('aria-label', 'Increase quantity');
    more.disabled = item.state === 'soldOut' || item.quantity >= Math.min(Bag.MAX, item.available !== undefined ? item.available : Bag.MAX);
    group.appendChild(less);
    group.appendChild(shown);
    group.appendChild(more);
    row.appendChild(group);

    var secondaryRow = h('div', P + 'secondary');
    var wish = button(' Move to Wishlist', null, function () {
      if (win.PratyangiWishlist) win.PratyangiWishlist.add(item.sku);
      removeLine(item.id);
    });
    wish.insertBefore(figmaImg('wishlist-heart.svg', 22), wish.firstChild);
    var drop = button(' Remove', null, function () { removeLine(item.id); });
    drop.insertBefore(figmaImg('trash.svg', 19), drop.firstChild);
    secondaryRow.appendChild(wish);
    secondaryRow.appendChild(drop);
    row.appendChild(secondaryRow);
    body.appendChild(row);
    article.appendChild(body);

    var price = h('div', P + 'price');
    if (item.state === 'soldOut') {
      price.appendChild(h('strong', null, 'Unavailable'));
    } else {
      var quantity = view.counted(item);
      price.appendChild(h('strong', null, formatInr(lineInclPaise(product, quantity) / 100)));
      var percent = discountPercent(product);
      if (percent > 0) {
        price.appendChild(h('del', null, formatInr(product.compareAtInr * quantity)));
        price.appendChild(h('span', null, percent + '% OFF'));
      }
    }
    article.appendChild(price);
    return article;
  }

  function checkoutLine(item, view) {
    var product = item.product;
    var li = h('li', P + 'line');
    if (!product) {
      li.appendChild(h('div', P + 'thumb'));
      var plain = h('div', P + 'lineBody');
      plain.appendChild(h('p', P + 'lineName', 'Item ' + item.id));
      plain.appendChild(h('p', P + 'lineSub', item.state === 'checking' ? 'Checking availability…' : item.state === 'gone' ? 'No longer available' : 'Stock and price could not be checked'));
      li.appendChild(plain);
      var removeUnknown = button('', P + 'remove', function () { removeLine(item.id); });
      removeUnknown.setAttribute('aria-label', 'Remove item ' + item.id);
      removeUnknown.appendChild(trashIcon());
      li.appendChild(removeUnknown);
      return li;
    }
    var thumb = h('div', P + 'thumb');
    thumb.appendChild(fillImg(product.name, product.imagePath));
    li.appendChild(thumb);
    var body = h('div', P + 'lineBody');
    body.appendChild(h('p', P + 'lineName', product.name));
    if (!item.colourName && product.subtitle) body.appendChild(h('p', P + 'lineSub', product.subtitle)); // SF13A: no plain colour line
    if (item.colourName) body.appendChild(colourLine(item, P + 'lineSub'));
    if (item.state === 'soldOut') {
      var out = h('p', P + 'lineSub', 'Out of stock: not included in the total');
      out.setAttribute('role', 'alert');
      body.appendChild(out);
    }
    if (item.state === 'limited') {
      var limited = h('p', P + 'lineSub', 'Only ' + item.available + ' available: change the quantity to continue');
      limited.setAttribute('role', 'alert');
      body.appendChild(limited);
    }
    var row = h('div', P + 'priceRow');
    row.appendChild(h('strong', null, item.state === 'soldOut' ? 'Unavailable' : formatInr(lineInclPaise(product, view.counted(item)) / 100)));
    if (root.classList.contains('pf_review') && item.state !== 'soldOut') { // Figma order review: Product | Price | Quantity | Total
      if (product.tags.length) body.appendChild(tagChips(product));
      li.className += ' pf_rowTable'; li.appendChild(body);
      var unitInr = lineInclPaise(product, 1) / 100, cell = h('div', 'pf_cellPrice');
      cell.appendChild(h('span', null, formatInr(unitInr)));
      if (product.compareAtInr > unitInr) cell.appendChild(h('del', null, formatInr(product.compareAtInr)));
      li.appendChild(cell); li.appendChild(stepper(item, product));
      li.appendChild(h('strong', 'pf_cellTotal', formatInr(lineInclPaise(product, view.counted(item)) / 100)));
      li.appendChild(dropBtn(item, product)); return li;
    }
    var label = h('label', P + 'qty');
    label.appendChild(h('span', null, 'Qty:'));
    var select = doc.createElement('select');
    select.setAttribute('aria-label', 'Quantity for ' + product.name);
    var qMax = item.available !== undefined ? Math.max(1, Math.min(10, item.available)) : 10; // SF13A: never more than in stock
    for (var q = 1; q <= Math.max(qMax, Math.min(item.quantity, 10)); q++) { // the current (too high) value stays visible to lower it
      var option = h('option', null, String(q));
      option.value = String(q);
      select.appendChild(option);
    }
    select.value = String(item.quantity);
    select.addEventListener('change', function () { setQuantity(item.id, Number(select.value)); });
    label.appendChild(select);
    label.appendChild(chevronDown());
    row.appendChild(label);
    body.appendChild(row);
    li.appendChild(body);
    var drop = button('', P + 'remove', function () { removeLine(item.id); });
    drop.setAttribute('aria-label', 'Remove ' + product.name);
    drop.appendChild(trashIcon());
    li.appendChild(drop);
    return li;
  }

  function tagChips(product) {
    var box = h('div', 'pf_tags');
    product.tags.forEach(function (t, i) { box.appendChild(h('span', 'pf_tag' + (i % 2 ? ' pf_tagAlt' : ''), t)); });
    return box;
  }
  function stepper(item, product) {
    var max = item.available !== undefined ? Math.max(1, Math.min(10, item.available)) : 10;
    var box = h('div', 'pf_stepper');
    var minus = button('−', null, function () { if (item.quantity > 1) setQuantity(item.id, item.quantity - 1); else removeByMinus(item.id); });
    var plus = button('+', null, function () { if (item.quantity < max) setQuantity(item.id, item.quantity + 1); });
    minus.setAttribute('aria-label', (item.quantity <= 1 ? 'Remove ' : 'Fewer of ') + product.name); plus.setAttribute('aria-label', 'More of ' + product.name);
    plus.disabled = item.quantity >= max;
    var n = h('span', null, String(item.quantity)); n.setAttribute('aria-live', 'polite');
    box.appendChild(minus); box.appendChild(n); box.appendChild(plus);
    return box;
  }
  function dropBtn(item, product) {
    var d = button('', P + 'remove', function () { removeLine(item.id); });
    d.setAttribute('aria-label', 'Remove ' + product.name);
    d.appendChild(trashIcon());
    return d;
  }

  // UI10: the eye on the picture opens site.js's Quick View, which reads these data-qv-* values (same as a product card)
  function quickViewData(card, photo, product, item, pic) {
    var unitIncl = product.taxPercent === null ? null : lineInclPaise(product, 1) / 100;
    var qv = { sku: item.sku, name: product.name, price: unitIncl === null ? 'Price on request' : formatInr(unitIncl), mrp: unitIncl !== null && product.compareAtInr > unitIncl ? formatInr(product.compareAtInr) : '', tax: unitIncl === null ? '' : 'incl. of all taxes',
      sub: product.subtitle, stock: item.state === 'soldOut' ? 'Out of stock' : 'In stock', instock: item.state === 'soldOut' ? '0' : '1',
      img: pic.src, href: productHref(item.sku), size: item.size };
    Object.keys(qv).forEach(function (k) { card.setAttribute('data-qv-' + k, qv[k] || ''); });
    var eye = button('', 'pf_eye');
    eye.setAttribute('data-pf', 'quick-view');
    eye.setAttribute('aria-haspopup', 'dialog');
    eye.setAttribute('aria-label', 'Quick view ' + product.name);
    eye.appendChild(svgIcon(18, ['M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0', 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6z']));
    photo.appendChild(eye);
  }

  function svgIcon(size, paths) {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = doc.createElementNS(ns, 'svg');
    svg.setAttribute('width', String(size));
    svg.setAttribute('height', String(size));
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    paths.forEach(function (d) {
      var path = doc.createElementNS(ns, 'path');
      path.setAttribute('d', d);
      svg.appendChild(path);
    });
    return svg;
  }
  function trashIcon() { return svgIcon(18, ['M3 6h18', 'M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6', 'M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2', 'M10 11v6', 'M14 11v6']); }
  function chevronDown() { return svgIcon(15, ['m6 9 6 6 6-6']); }

  function problemBox(text, view) {
    var box = h('div', P + 'status');
    box.setAttribute('role', view.problem === 'checking' ? 'status' : 'alert');
    box.appendChild(h('p', null, text));
    if (view.problem === 'unverified' && state.catalog.status === 'error' && state.catalog.canRetry) {
      box.appendChild(button('Try again', checkoutMode ? P + 'backLink' : null, function () { loadProducts(true); render(); }));
    }
    return box;
  }

  var emptyNode = null;

  function render() {
    var view = bagItems();
    var items = view.items;
    var bagCount = state.lines.reduce(function (total, line) { return total + line.quantity; }, 0);
    var itemLabel = bagCount + ' ' + (bagCount === 1 ? 'item' : 'items');

    [['title-count', '(' + itemLabel + ')'], ['subtotal-label', 'Subtotal (' + itemLabel + ')'], ['bag-size', itemLabel + ' in your bag']].forEach(function (pair) {
      var node = qs(pair[0]);
      if (node) node.textContent = pair[1];
    });
    var lead = qs('bag-lead');
    if (lead) lead.textContent = ''; // SF16: no unapproved marketing line (UI rule e)

    // notices
    var notices = qs('bag-notices');
    if (notices) {
      clear(notices);
      if (state.message) { var saved = h('p', P + 'status', state.message); saved.setAttribute('role', 'status'); notices.appendChild(saved); }
      if (state.flash) { var flash = h('p', P + 'status', state.flash); flash.setAttribute('role', 'status'); notices.appendChild(flash); }
      if (!checkoutMode && items.length > 0 && view.problem) notices.appendChild(problemBox(BAG_PROBLEM[view.problem], view));
    }

    // the lines
    var list = qs('bag-items');
    if (list) {
      clear(list);
      // the empty state: inside the items column on the bag page; before the list on checkout (a list cannot hold a div)
      if (emptyNode && emptyNode.parentNode) emptyNode.parentNode.removeChild(emptyNode);
      emptyNode = null;
      list.hidden = false;
      if (state.ready && items.length === 0) {
        emptyNode = window.PratyangiEmptyState('shopping-bag', checkoutMode ? 'Your bag is empty.' : 'There are no sarees in your bag yet.', 'Add a saree you love and it will wait here.');
        if (checkoutMode) {
          list.parentNode.insertBefore(emptyNode, list);
          list.hidden = true;
        } else {
          list.appendChild(emptyNode);
        }
      }
      items.forEach(function (item) { list.appendChild(checkoutMode ? checkoutLine(item, view) : bagLine(item, view)); });
    }

    // an empty bag has nothing to total: only the empty state shows
    var summary = root.querySelector(checkoutMode ? '.FVHMJa_summary' : '.BpPmcW_summary');
    if (summary) summary.style.display = state.ready && items.length > 0 ? '' : 'none'; // the page starts with it hidden

    // the totals
    var subtotal = qs('subtotal');
    if (subtotal) subtotal.textContent = formatRs(view.totalPaise / 100); // prices include GST, so the subtotal does too
    lastView = view;
    renderTax();
    var totalLabel = qs('total-label');
    if (totalLabel) totalLabel.textContent = !view.totalsFinal ? 'Total (not final)' : 'Total'; // SF16: "incl. all taxes" is the small line under it
    var sellQty = items.reduce(function (n, item) { return n + view.counted(item); }, 0); // EP4i: gone / sold-out lines are shown (with Remove) but never charged for
    var shipPaise = sellQty > 0 ? win.pfShipPaise(view.totalPaise, sellQty) : items.length > 0 ? win.pfShipPaise(0, 0) : 0; // v54: by zone and item count (coupon.js redoes it after a discount)
    win.pfGrandPaise = view.totalPaise + shipPaise; // COD-1: before the COD fee (checkout-pay.js compares it with the COD max)
    var grandPaise = view.totalPaise + shipPaise + (win.pfCodFeePaise ? win.pfCodFeePaise() : 0);
    var total = qs('total');
    if (total) total.textContent = formatRs(grandPaise / 100);

    var note = qs('total-note');
    if (note) {
      clear(note);
      if (checkoutMode) {
        if (items.length > 0 && view.problem) note.appendChild(problemBox(CHECKOUT_PROBLEM[view.problem], view));
      } else if (items.length > 0 && !view.totalsFinal) {
        var notFinal = h('p', P + 'status', 'Not final: unavailable items left out.');
        notFinal.setAttribute('role', 'status');
        note.appendChild(notFinal);
      }
    }

    // "Proceed to Checkout": a link when every line is checked and fine, otherwise a disabled button (the bag page only)
    var slot = qs('checkout-slot');
    if (slot && !checkoutMode) {
      var ready = items.length > 0 && view.totalsFinal;
      var next;
      if (ready) {
        next = h('a', P + 'checkout', 'Proceed to Checkout');
        next.setAttribute('href', root.getAttribute('data-checkout-href') || '/checkout');
      } else {
        next = button('Proceed to Checkout', P + 'checkout');
        next.disabled = true;
      }
      next.setAttribute('data-pf', 'checkout-slot');
      next.setAttribute('data-total', formatRs(grandPaise / 100)); // the phone's sticky bar shows the total beside the button text
      next.appendChild(figmaImg('checkout-arrow.svg', 27));
      slot.parentNode.replaceChild(next, slot);
      // UI9c: on phones a floating card above the tray (CSS shows it under 768px): the total, "incl. GST · View details", Checkout →
      var bar = doc.querySelector('.pf_cbar') || doc.body.appendChild(h('div', 'pf_cbar'));
      bar.textContent = '';
      bar.hidden = items.length === 0;
      var sum = h('div', 'pf_cbarSum');
      var price = h('span', 'pf_cbarPrice'); // SF16: "₹11 incl. taxes" on one line, "View details" under it
      price.appendChild(h('strong', null, formatInr(grandPaise / 100)));
      price.appendChild(h('small', null, 'incl. taxes'));
      sum.appendChild(price);
      var more = h('small', null);
      more.appendChild(button('View details', null, function () {
        var box = doc.querySelector('[data-pf="total"]');
        if (box) box.closest('div').parentNode.scrollIntoView({ behavior: win.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
      }));
      sum.appendChild(more);
      bar.appendChild(sum);
      var go = ready ? h('a', 'pf_cbarGo', 'Checkout') : button('Checkout', 'pf_cbarGo');
      if (ready) go.setAttribute('href', next.getAttribute('href')); else go.disabled = true;
      bar.appendChild(go);
    }
  }

  /* ---------------------------------------------------------------- start */

  // a card's "Add to cart" under "You May Also Like": bag.js adds it, this page says so (the web does the same)
  doc.addEventListener('pf:cod', function () { render(); }); // COD-1: the payment method changed (COD fee in or out of the total)
  doc.addEventListener('pf:pin', function () { if (!win.__pfPinRendering) { win.__pfPinRendering = true; render(); win.__pfPinRendering = false; } }); // v54: a pincode answer changes the charge
  doc.addEventListener('pf:bag-added', function () {
    state.flash = 'Added to your bag.';
    loadBag();
    render();
  });

  function reload(event) {
    if (event && event.type === 'storage' && event.key !== null && event.key !== Bag.KEY) return;
    loadBag();
    render();
  }
  win.addEventListener('storage', reload);
  win.addEventListener(Bag.EVENT, reload);

  // delivery addresses: public/assets/address-book.js

  loadBag();
  render();
  loadProducts(false);
})(window);
