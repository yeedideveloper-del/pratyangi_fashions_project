/*
 * Page behaviour for the landing page, in plain JavaScript (no libraries, no inline scripts, no network).
 * It reproduces what the Node web app does with React + framer-motion + Lenis: the same classes, timings, easings and
 * breakpoints. See docs/UI_PARITY.md for the table of behaviours and what is only approximated.
 *
 * With JavaScript off, nothing is hidden: the page is fully visible and the links work (the menu and search dialog need JS).
 * With prefers-reduced-motion: reduce, nothing is hidden or animated either (like the web: instant, no smooth scroll,
 * no marquee, no parallax, the hero stays still).
 */
(function () {
  'use strict';
  if (window.__pfSite) return; window.__pfSite = true; // REQ1: loaded twice = set up once

  var doc = document;
  var win = window;
  var reduce = !!(win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var canAnimate = typeof Element !== 'undefined' && typeof Element.prototype.animate === 'function';
  var hasIO = typeof win.IntersectionObserver === 'function';

  // easeOutExpo from the web's motion presets
  var EXPO = 'cubic-bezier(0.22, 1, 0.36, 1)';

  function qs(sel, root) { return (root || doc).querySelector(sel); }
  function qsa(sel, root) { return Array.prototype.slice.call((root || doc).querySelectorAll(sel)); }
  // The one price format (UI9c), same as PHP View::rs: 1799 -> "₹1,799", 1888.95 -> "₹1,888.95", 100000 -> "₹1,00,000"
  function money(rupees) {
    var paise = Math.round(Number(rupees) * 100), abs = Math.abs(paise), whole = String(Math.floor(abs / 100)), fr = abs % 100;
    if (whole.length > 3) whole = whole.slice(0, -3).replace(/\B(?=(\d{2})+$)/g, ",") + "," + whole.slice(-3);
    return (paise < 0 ? "-" : "") + "₹" + whole + (fr ? "." + (fr < 10 ? "0" : "") + fr : "");
  }
  win.PratyangiMoney = money;
  // FIX3: the price shown = the ERP price as is (it includes GST), same as PHP View::incl; null = "Price on request" (no ERP tax rate)
  function incl(p) { return typeof p.taxPercent === 'number' ? p.price : null; }
  win.PratyangiIncl = incl;
  // PX1: a product picture through /img (resized WebP), like PHP ProductImage::attrs: no ERP base or no path = the placeholder
  win.PratyangiImg = function (img, base, path, sizes) {
    var k = encodeURIComponent(base && path ? String(path).replace(/^\/+/, '') : '/assets/figma/model-1.webp'); // SF24
    img.src = '/img?src=' + k + '&w=640';
    img.srcset = [160, 320, 480, 640, 960, 1280].map(function (w) { return '/img?src=' + k + '&w=' + w + ' ' + w + 'w'; }).join(', ');
    img.sizes = sizes;
    img.width = 640;
    img.height = 853;
    img.loading = 'lazy';
    img.decoding = 'async';
    return img;
  };
  function clamp(v, lo, hi) { return v < lo ? lo : v > hi ? hi : v; }

  /** cubic-bezier(x1, y1, x2, y2) as a function of progress (what framer-motion's cubicBezier returns). */
  function bezier(x1, y1, x2, y2) {
    function at(t, a, b) { var u = 1 - t; return 3 * a * t * u * u + 3 * b * t * t * u + t * t * t; }
    return function (x) {
      if (x <= 0) return 0;
      if (x >= 1) return 1;
      var lo = 0, hi = 1, t = x;
      for (var i = 0; i < 24; i++) {
        if (at(t, x1, x2) < x) lo = t; else hi = t;
        t = (lo + hi) / 2;
      }
      return at(t, y1, y2);
    };
  }
  var soft = bezier(0.45, 0, 0.2, 1);        // Hero.tsx
  var headingEase = bezier(0.25, 0.1, 0.25, 1); // page.tsx heading fade

  /** framer-motion's useTransform for one segment: input range -> output range, clamped, optional easing. */
  function mapRange(v, inLo, inHi, outLo, outHi, ease) {
    var t = clamp((v - inLo) / (inHi - inLo), 0, 1);
    if (ease) t = ease(t);
    return outLo + (outHi - outLo) * t;
  }

  /* ------------------------------------------------------------------ small animation helper */

  /** Plays a Web Animation between two keyframes; ends on the element's normal style. fill:backwards shows `from` during the delay. */
  function play(el, from, to, duration, delay, easing) {
    if (!canAnimate || reduce || !el) return null;
    return el.animate([from, to], { duration: duration, delay: delay || 0, easing: easing || EXPO, fill: 'backwards' });
  }

  /* ------------------------------------------------------------------ 1. page-load entrances (header, hero) */

  function entrances() {
    if (!canAnimate || reduce) return;
    // (PX1b: no header entrance: it slid the header in from -24px on every page load; NAV1 = the header arrives finished and never moves)
    // hero stage settles in: scale 1.08 -> 1, 1s
    play(qs('.RSeura_plateIntro'), { opacity: 0, transform: 'scale(1.08)' }, { opacity: 1, transform: 'none' }, 1000, 0);
    // models rise (y 56 -> 0, 1s): centre first at 0.25s, then 0.4 / 0.55 / 0.7 outwards
    qsa('.RSeura_model').forEach(function (model) {
      var id = model.getAttribute('data-hero-model') || '';
      var delay = id === 'center' ? 250 : /-1$/.test(id) ? 400 : /-2$/.test(id) ? 550 : 700;
      play(qs('.RSeura_modelIntro', model), { opacity: 0, transform: 'translateY(56px)' }, { opacity: 1, transform: 'none' }, 1000, delay);
    });
  }

  /* ------------------------------------------------------------------ 2. scroll-linked hero and category heading */

  // Per model: how far it drifts sideways (artboard px), its width, and whether it fades (Hero heroLayers.ts)
  var HERO = {
    'left-3': { w: 72, travel: -490 },
    'left-2': { w: 189, travel: -374 },
    'left-1': { w: 229, travel: -288 },
    'center': { w: 267, travel: 0, fade: [0.08, 0.7] },
    'right-1': { w: 214, travel: 288 },
    'right-2': { w: 197, travel: 374 },
    'right-3': { w: 79, travel: 490 }
  };

  function scrollLinked() {
    var category = qs('#categories');
    var stage = qs('.RSeura_stage');
    var heading = qs('.YnyroG_categoryHeading');
    var models = qsa('.RSeura_model').map(function (el) {
      return { el: el, cfg: HERO[el.getAttribute('data-hero-model') || ''] || null, lastT: '', lastO: '' };
    });
    if (!category || !stage) return;
    var queued = false;

    function update() {
      queued = false;
      var height = category.offsetTop; // the hero's height inside the layered wrapper
      var p = height > 0 ? clamp(win.scrollY / height, 0, 1) : 0;
      // the whole scene dims as it is covered (reduced motion: flat)
      stage.style.opacity = String(mapRange(p, 0.25, 1, 1, reduce ? 1 : 0.6, soft));
      models.forEach(function (m) {
        if (!m.cfg) return;
        var x = reduce ? 0 : (m.cfg.travel / m.cfg.w) * 100 * soft(p);
        var t = 'translateX(' + x + '%)';
        if (t !== m.lastT) { m.el.style.transform = t; m.lastT = t; }
        var o = '1';
        if (m.cfg.fade && !reduce) o = String(mapRange(p, m.cfg.fade[0], m.cfg.fade[1], 1, 0, soft));
        if (o !== m.lastO) { m.el.style.opacity = o; m.lastO = o; }
      });
      if (heading) {
        // "Shop by Category" appears only as the page is scrolled; a soft blur only while it overlaps the hero
        heading.style.opacity = String(mapRange(p, 0.05, 0.45, reduce ? 1 : 0, 1, headingEase));
        var blur = 0;
        if (!reduce) blur = p < 0.35 ? mapRange(p, 0.1, 0.35, 0, 2.5) : mapRange(p, 0.35, 0.8, 2.5, 0);
        heading.style.filter = blur > 0.05 ? 'blur(' + blur + 'px)' : 'none';
      }
    }
    function schedule() { if (!queued) { queued = true; win.requestAnimationFrame(update); } }

    win.addEventListener('scroll', schedule, { passive: true });
    win.addEventListener('resize', schedule);
    update();
  }

  /* ------------------------------------------------------------------ 3. scroll-reveal entrances */

  var shown = { opacity: '1', transform: 'none', filter: 'none' };

  /** The hidden look of a part, written inline (no transition, so nothing slides before the reveal). */
  function hide(part) {
    var s = part.el.style;
    s.opacity = String(part.op);
    if (part.tf) s.transform = part.tf;
    if (part.fl) s.filter = part.fl;
    s.transition = 'none';
  }
  /** Back to the stylesheet's own look (so CSS hover effects work again). */
  function unhide(part) {
    var s = part.el.style;
    s.removeProperty('opacity');
    if (part.tf) s.removeProperty('transform');
    if (part.fl) s.removeProperty('filter');
    s.removeProperty('transition');
  }
  function frame(part, hidden, from) {
    var f = { opacity: hidden ? String(part.op) : shown.opacity };
    if (part.tf) f.transform = hidden ? part.tf : shown.transform;
    if (part.fl) f.filter = hidden ? part.fl : shown.filter;
    if (from) { // start where the element is right now
      var cs = win.getComputedStyle(part.el);
      f.opacity = cs.opacity;
      if (part.tf) f.transform = cs.transform;
      if (part.fl) f.filter = cs.filter;
    }
    return f;
  }
  /** Moves one part to its shown or hidden look with its own duration, delay and easing. */
  function transitionPart(part, toShown) {
    var from = frame(part, false, true);
    var to = frame(part, !toShown, false);
    if (part.anim) part.anim.cancel();
    var timing = toShown ? part.inT : part.outT;
    var a = part.el.animate([from, to], { duration: timing.dur, delay: timing.delay, easing: timing.ease, fill: 'both' });
    part.anim = a;
    a.onfinish = function () {
      if (toShown) unhide(part); else hide(part);
      a.cancel();
      if (part.anim === a) part.anim = null;
    };
  }

  var observers = {};
  function observerFor(amount, margin) {
    var key = amount + '|' + margin;
    if (observers[key]) return observers[key];
    var io = new win.IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        var item = entry.target.__pfReveal;
        if (!item) return;
        var inView = entry.isIntersecting && entry.intersectionRatio >= amount - 0.005;
        if (inView === item.inView) return;
        item.inView = inView;
        item.parts.forEach(function (part) { transitionPart(part, inView); });
      });
    }, { threshold: [0, amount], rootMargin: margin });
    observers[key] = io;
    return io;
  }

  var T_UP = function (delaySec) { return { dur: 550, delay: delaySec * 1000, ease: EXPO }; };

  /** One watched element and the parts that animate with it. Reveals repeat in both directions (viewport once:false). */
  function reveal(watch, parts, amount, margin) {
    if (!watch) return;
    var list = parts.filter(function (p) { return p.el; });
    list.forEach(function (p) { p.anim = null; hide(p); });
    watch.__pfReveal = { parts: list, inView: false };
    observerFor(amount, margin || '0px').observe(watch);
  }
  /** fadeUp / fadeIn presets (lib/motion/presets.ts): the exit uses the same timing. */
  function fadeUp(el, delaySec) {
    var t = T_UP(delaySec);
    reveal(el, [{ el: el, op: 0, tf: 'translateY(28px)', inT: t, outT: t }], 0.2);
  }
  function fadeIn(el, delaySec) {
    var t = { dur: 450, delay: delaySec * 1000, ease: EXPO };
    reveal(el, [{ el: el, op: 0, inT: t, outT: t }], 0.15);
  }

  /** p23: category circles, the three try-on blocks and their cards rise once (opacity + 12px), staggered by position; visible without JS */
  function riseOnce() {
    if (!hasIO || reduce) return;
    var io = new win.IntersectionObserver(function (entries) {
      entries.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('pf_in'); io.unobserve(e.target); } });
    }, { threshold: 0.15 });
    qsa('#categories .YnyroG_categoryCard, .pf_offerCard, .pf_reviewEmpty, .pf24_card, #try-on > div, #try-access > div, #try-access ._3CJUpq_card, #try-access ._3CJUpq_growth li').forEach(function (el) {
      var i = Array.prototype.indexOf.call(el.parentNode.children, el);
      el.style.setProperty('--d', Math.min(i, 6) * 0.08 + 's');
      el.classList.add('pf_rise');
      io.observe(el);
    });
  }
  function scrollReveals() {
    if (!canAnimate || !hasIO || reduce) return;

    // section headings: the title rises and sharpens from a blur, then "See all" follows (RevealHeading)
    ['#new-arrivals-row > .YnyroG_sectionHeading', '#reviews > .YnyroG_sectionHeading'].forEach(function (sel) {
      var box = qs(sel);
      if (!box) return;
      var h2 = qs('h2', box);
      var link = qs('.YnyroG_seeAll', box);
      var out = { dur: 400, delay: 0, ease: 'ease-out' }; // framer's default for a variant without its own timing
      reveal(box, [
        { el: h2, op: 0, tf: 'translateY(26px)', fl: 'blur(6px)', inT: { dur: 800, delay: 0, ease: EXPO }, outT: out },
        { el: link, op: 0, tf: 'translateX(-10px)', inT: { dur: 800, delay: 250, ease: EXPO }, outT: out }
      ], 0.6);
    });

    // product cards: fade up one after another (index % 4 * 0.09s), amount 0.15, bottom margin -6%
    qsa('.JEjkwq_card').forEach(function (card, i) {
      reveal(card, [{ el: card, op: 0, tf: 'translateY(36px)',
        inT: { dur: 700, delay: (i % 4) * 90, ease: EXPO }, outT: { dur: 220, delay: 0, ease: 'ease-out' } }], 0.15, '0px 0px -6% 0px');
    });

    // reviews frame
    var frameEl = qs('.YnyroG_reviewFrame');
    if (frameEl) {
      var t = { dur: 800, delay: 200, ease: EXPO };
      reveal(frameEl, [{ el: frameEl, op: 0, tf: 'translateY(32px)', inT: t, outT: t }], 0.2);
    }

    // exclusive offers
    fadeUp(qs('.YnyroG_exclusiveOffers'), 0);
    fadeUp(qs('.YnyroG_exclusiveOffers > h2'), 0);
    qsa('.YnyroG_offerCard').forEach(function (el, i) { fadeUp(el, 0.1 + i * 0.12); });

    // join our world
    var copy = '.YnyroG_socialCopy > ';
    fadeUp(qs(copy + '.YnyroG_eyebrow'), 0);
    fadeUp(qs(copy + 'h2'), 0.08);
    fadeUp(qs(copy + 'h2 + p'), 0.16);
    fadeUp(qs(copy + '.YnyroG_socialLinks'), 0.24);
    fadeUp(qs(copy + '.YnyroG_whatsapp'), 0.32);
    fadeUp(qs(copy + '.YnyroG_joinStrip'), 0.4);
    fadeIn(qs('.YnyroG_portrait'), 0.1);

    // latest from our socials
    fadeUp(qs('._4EXm3W_inner'), 0);
    qsa('._4EXm3W_card').forEach(function (el, i) { fadeUp(el, 0.08 + i * 0.1); });

    // why Pratyangi: heading, cards (amount 0.3) and the icon that pops in a moment after its card
    fadeUp(qs('.OL4btW_section > h2'), 0);
    qsa('.OL4btW_card').forEach(function (card, i) {
      var cardT = { dur: 700, delay: 100 + i * 90, ease: EXPO };
      reveal(card, [{ el: card, op: 0, tf: 'translateY(36px)', inT: cardT, outT: cardT }], 0.3);
      var icon = qs(':scope > span', card);
      var iconT = { dur: 600, delay: 300 + i * 90, ease: EXPO };
      if (icon) reveal(icon, [{ el: icon, op: 0, tf: 'scale(0.6)', inT: iconT, outT: iconT }], 0.3);
    });

    // newsletter
    var news = doc.getElementById('newsletter');
    if (news) fadeUp(news.parentElement, 0);
    fadeUp(qs('.YnyroG_newsletterContent > h2'), 0);
    fadeUp(qs('.YnyroG_newsletterForm'), 0.12);
    fadeUp(qs('.YnyroG_newsletterNote'), 0.24);

    // footer: no reveal (UI9). The company details are a legal duty and must show at once on every width, never wait for a scroll.
  }

  /* ------------------------------------------------------------------ 4. parallax (portrait and social photos) */

  function parallax() {
    if (reduce) return;
    var layers = [];
    qsa('.YnyroG_portraitLayer').forEach(function (el) { layers.push({ el: el, range: 3, y: 0 }); });
    qsa('._4EXm3W_photoLayer').forEach(function (el) { layers.push({ el: el, range: 2.5, y: 0 }); });
    if (!layers.length || !win.matchMedia) return;
    var wide = win.matchMedia('(min-width: 701px)'); // minWidth 701 like ParallaxLayer
    var queued = false;

    function update() {
      queued = false;
      var vh = win.innerHeight;
      layers.forEach(function (layer) {
        if (!wide.matches) {
          if (layer.y !== null) { layer.el.style.removeProperty('transform'); layer.y = null; }
          return;
        }
        var rect = layer.el.getBoundingClientRect();
        var h = rect.height;
        if (!h) return;
        var top = rect.top - (layer.y ? (layer.y / 100) * h : 0); // position without our own shift
        // offset ["start end", "end start"]: 0 when the layer's top meets the viewport bottom, 1 when its bottom meets the top
        var p = clamp((vh - top) / (vh + h), 0, 1);
        layer.y = -layer.range + 2 * layer.range * p;
        layer.el.style.transform = 'translateY(' + layer.y + '%)';
      });
    }
    function schedule() { if (!queued) { queued = true; win.requestAnimationFrame(update); } }
    win.addEventListener('scroll', schedule, { passive: true });
    win.addEventListener('resize', schedule);
    if (wide.addEventListener) wide.addEventListener('change', schedule);
    update();
  }

  /* ------------------------------------------------------------------ 5. smooth wheel scroll (Lenis: lerp 0.085, wheel x0.9, anchors offset -80) */

  var smooth = { go: null };

  function smoothScroll() {
    if (reduce) return;
    var target = win.scrollY;
    var current = target;
    var raf = 0;
    var last = 0;
    var animating = false;
    var lambda = 0.085 * 60; // Lenis damps with lerp * 60 per second

    function maxScroll() { return Math.max(0, doc.documentElement.scrollHeight - win.innerHeight); }

    function tick(time) {
      var dt = last ? Math.min((time - last) / 1000, 0.1) : 1 / 60;
      last = time;
      current += (target - current) * (1 - Math.exp(-lambda * dt));
      if (Math.abs(target - current) < 0.5) current = target;
      win.scrollTo(0, current);
      if (current === target) { stop(); return; }
      raf = win.requestAnimationFrame(tick);
    }
    function start() { if (!animating) { animating = true; last = 0; raf = win.requestAnimationFrame(tick); } }
    function stop() { win.cancelAnimationFrame(raf); animating = false; raf = 0; last = 0; }

    // does something under the pointer scroll by itself in this direction (menus, dialogs, text areas)?
    function scrollsInside(node, dy) {
      for (var el = node; el && el !== doc.body && el !== doc.documentElement; el = el.parentElement) {
        var cs = win.getComputedStyle(el);
        if ((cs.overflowY === 'auto' || cs.overflowY === 'scroll') && el.scrollHeight > el.clientHeight + 1) {
          if (dy < 0 ? el.scrollTop > 0 : el.scrollTop + el.clientHeight < el.scrollHeight - 1) return true;
        }
      }
      return false;
    }

    win.addEventListener('wheel', function (event) {
      if (event.defaultPrevented || event.ctrlKey || event.metaKey) return; // ctrl+wheel is zoom
      if (Math.abs(event.deltaX) > Math.abs(event.deltaY)) return;
      if (event.deltaY === 0 || scrollsInside(event.target, event.deltaY)) return;
      var dy = event.deltaY;
      if (event.deltaMode === 1) dy *= 16; else if (event.deltaMode === 2) dy *= win.innerHeight;
      if (!animating) { current = target = win.scrollY; }
      target = clamp(target + dy * 0.9, 0, maxScroll());
      event.preventDefault();
      start();
    }, { passive: false });

    // anything else that moves the page (keys, scrollbar, touch) wins: follow it
    win.addEventListener('scroll', function () {
      if (animating) {
        if (Math.abs(win.scrollY - current) > 2) { stop(); current = target = win.scrollY; }
      } else {
        current = target = win.scrollY;
      }
    }, { passive: true });

    smooth.go = function (y) { // used by in-page links
      if (!animating) current = win.scrollY;
      target = clamp(y, 0, maxScroll());
      start();
    };

    // in-page links (#arrivals, /#arrivals): glide there, 80px above the target
    doc.addEventListener('click', function (event) {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
      if (!a || a.target === '_blank') return;
      var url;
      try { url = new URL(a.href, win.location.href); } catch (e) { return; }
      if (url.origin !== win.location.origin || url.pathname !== win.location.pathname || !url.hash || url.hash.length < 2) return;
      var el = doc.getElementById(decodeURIComponent(url.hash.slice(1)));
      if (!el) return;
      event.preventDefault();
      smooth.go(el.getBoundingClientRect().top + win.scrollY - 80);
    });
  }

  /* ------------------------------------------------------------------ 5b. scroll lock for every dialog, sheet and overlay (iOS-safe: the page is pinned with position:fixed and put back where it was) */

  var lockDepth = 0;
  var lockY = 0;
  function lockScroll() {
    if (lockDepth++ > 0) return;
    lockY = win.pageYOffset || 0;
    var b = doc.body, head = qs('.pSCCwa_header'), headTop = head ? head.getBoundingClientRect().top : 0;
    b.style.overflow = 'hidden';
    b.style.position = 'fixed';
    b.style.top = -lockY + 'px';
    b.style.left = '0';
    b.style.right = '0';
    b.style.width = '100%';
    if (head) head.style.transform = 'translateY(' + (headTop - head.getBoundingClientRect().top) + 'px)'; // SF19: a fixed body drops the sticky header off-screen; keep it where it was
    doc.documentElement.classList.add('pf_locked'); // UI9: the bottom bars and the WhatsApp button step aside while a menu, sheet or overlay is open
  }
  function unlockScroll() {
    if (lockDepth === 0 || --lockDepth > 0) return;
    var b = doc.body;
    b.style.overflow = b.style.position = b.style.top = b.style.left = b.style.right = b.style.width = '';
    var head = qs('.pSCCwa_header');
    if (head) head.style.transform = '';
    doc.documentElement.classList.remove('pf_locked');
    win.scrollTo(0, lockY);
  }
  win.PratyangiScroll = { lock: lockScroll, unlock: unlockScroll };

  /* ------------------------------------------------------------------ 5c. announcement bar: one message at a time, slides up every 4 s, stops while hovered or touched; reduced motion = the first message only */

  function announce() {
    var box = qs('[data-pf="announce"]');
    if (!box) return;
    var items = qsa('p', box);
    if (items.length < 2 || reduce) return;
    box.classList.add('pf_annJs');
    var now = 0, paused = false, timer = 0;
    items[0].classList.add('pf_annOn');
    function next() {
      if (paused) return;
      var out = items[now];
      now = (now + 1) % items.length;
      out.classList.remove('pf_annOn');
      out.classList.add('pf_annOut');
      win.setTimeout(function () { out.classList.remove('pf_annOut'); }, 500);
      items[now].classList.add('pf_annOn');
    }
    function start() { win.clearInterval(timer); timer = win.setInterval(next, 4000); }
    box.addEventListener('mouseenter', function () { paused = true; });
    box.addEventListener('mouseleave', function () { paused = false; });
    box.addEventListener('touchstart', function () { paused = true; }, { passive: true });
    box.addEventListener('touchend', function () { win.setTimeout(function () { paused = false; }, 2500); }, { passive: true });
    start();
  }
  /* ------------------------------------------------------------------ 6. header: shop menu, search dialog, account */

  var header = {};

  function initHeader() {
    var toggle = qs('[data-pf="shop-toggle"]');
    var panel = qs('[data-pf="menu-panel"]');
    var backdrop = qs('[data-pf="menu-backdrop"]');
    var icon = qs('.pSCCwa_menuIcon');
    var searchOpen = qs('[data-pf="search-open"]');
    var scrim = qs('[data-pf="search-scrim"]');
    var dialog = qs('[data-pf="search-dialog"]');
    var closeBtn = qs('[data-pf="search-close"]');
    var input = qs('#catalog-search');
    var results = qs('[data-pf="search-results"]');
    header.el = qs('[data-pf="header"]');
    var empty = qs('[data-pf="search-empty"]');
    if (!toggle || !panel) return;

    var menuOpen = false;
    var searchIsOpen = false;
    var menuExit = null;
    var scrimExit = null;

    function setMenu(open) {
      if (open === menuOpen) return;
      menuOpen = open;
      if (open) lockScroll(); else unlockScroll();
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (icon) icon.setAttribute('data-open', open ? 'true' : 'false');
      if (backdrop) backdrop.hidden = !open;
      if (menuExit) { menuExit.cancel(); menuExit = null; }
      if (win.PratyangiSheet) { if (open) win.PratyangiSheet.open(null, panel, function () { setMenu(false); }, true); else win.PratyangiSheet.close(panel, null, null, true); } // SF15: Back closes, Tab stays in
      if (open) {
        panel.hidden = false;
        // the panel unrolls from the top; its columns rise in one after another (0.12s + 0.07s each)
        play(panel, { opacity: 0, clipPath: 'inset(0 0 100% 0)' }, { opacity: 1, clipPath: 'inset(0 0 0% 0)' }, 420, 0);
        qsa('.pSCCwa_menuGroup', panel).forEach(function (group, i) {
          play(group, { opacity: 0, transform: 'translateY(14px)' }, { opacity: 1, transform: 'none' }, 450, 120 + i * 70);
        });
      } else if (canAnimate && !reduce) {
        var a = panel.animate([{ opacity: 1, clipPath: 'inset(0 0 0% 0)' }, { opacity: 0, clipPath: 'inset(0 0 100% 0)' }], { duration: 420, easing: EXPO, fill: 'forwards' });
        menuExit = a;
        a.onfinish = function () { panel.hidden = true; a.cancel(); if (menuExit === a) menuExit = null; };
      } else {
        panel.hidden = true;
      }
    }

    /* ---- search (GIVA-style): a full-screen overlay on a phone, a panel under the header from 1024px.
       Empty box: recent searches (this browser only) and popular collections. From 2 characters (300 ms after typing stops, the old request cancelled):
       Suggestions, Collections and up to 6 Products with the matched letters in bold, then "See all results". */
    var RECENT_KEY = 'pf_recent_search';
    var PLACEHOLDERS = ['Search \u2018Kanchipuram silk\u2019\u2026', 'Search \u2018Uppada\u2019\u2026', 'Search \u2018Banarasi\u2019\u2026'];
    var recentBox = qs('[data-pf="search-recent"]');
    var popularBox = qs('[data-pf="search-popular"]');
    var liveBox = qs('[data-pf="search-live"]');
    var suggList = qs('[data-pf="search-sugg"]');
    var collList = qs('[data-pf="search-coll"]');
    var allLink = qs('[data-pf="search-all"]');
    var clearBtn = qs('[data-pf="search-clear"]');
    var searchForm = qs('[data-pf="search-form"]');
    var productsBox = qs('[data-pf="search-products"]');
    var imgBase = dialog ? dialog.getAttribute('data-pf-img') || '' : '';
    var typing = 0;
    var inflight = null;
    var phTimer = 0;
    var phIndex = 0;

    function recentRead() {
      try { var l = JSON.parse(win.localStorage.getItem(RECENT_KEY) || '[]'); return Array.isArray(l) ? l.filter(function (x) { return typeof x === 'string'; }).slice(0, 8) : []; } catch (e) { return []; }
    }
    function recentWrite(list) { try { win.localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, 8))); } catch (e) { /* private mode: no history, search still works */ } }
    function remember(term) {
      var list = recentRead().filter(function (x) { return x.toLowerCase() !== term.toLowerCase(); });
      list.unshift(term);
      recentWrite(list);
    }
    function el(tag, className, text) { var n = doc.createElement(tag); if (className) n.className = className; if (text) n.textContent = text; return n; }
    /** The text with the letters the visitor typed in bold (DOM nodes only, never HTML). */
    function bold(text, term) {
      var frag = doc.createDocumentFragment();
      var at = term ? text.toLowerCase().indexOf(term.toLowerCase()) : -1;
      if (at < 0) { frag.appendChild(doc.createTextNode(text)); return frag; }
      frag.appendChild(doc.createTextNode(text.slice(0, at)));
      frag.appendChild(el('b', '', text.slice(at, at + term.length)));
      frag.appendChild(doc.createTextNode(text.slice(at + term.length)));
      return frag;
    }
    function searchUrl(term) { return '/search?q=' + encodeURIComponent(term); }

    function paintRecent() {
      if (!recentBox) return;
      var list = recentRead();
      var ul = qs('ul', recentBox);
      ul.textContent = '';
      list.forEach(function (term) {
        var li = doc.createElement('li');
        var a = el('a', 'pf_sitem', term);
        a.href = searchUrl(term);
        a.addEventListener('click', function () { remember(term); closeSearch(); });
        li.appendChild(a);
        ul.appendChild(li);
      });
      recentBox.hidden = !list.length;
    }
    function showIdle() {
      if (liveBox) liveBox.hidden = true;
      if (popularBox) popularBox.hidden = false;
      if (empty) empty.hidden = true;
      paintRecent();
    }
    function itemLinks(box, entries, term, max) {
      var ul = qs('ul', box);
      ul.textContent = '';
      entries.slice(0, max).forEach(function (e) {
        var li = doc.createElement('li');
        var a = el('a', 'pf_sitem');
        a.href = e.href;
        var label = doc.createElement('span');
        label.appendChild(bold(e.label, term));
        a.appendChild(label);
        a.addEventListener('click', function () { remember(term); closeSearch(); });
        li.appendChild(a);
        ul.appendChild(li);
      });
      box.hidden = !entries.length;
      return entries.length;
    }
    // same rule as the server: every typed word (2+ characters) must start a word of the text
    function wordsOf(s) { return s.toLowerCase().split(/[^a-z0-9\u00c0-\uffff]+/).filter(Boolean); }
    function allMatch(term, text) {
      var typed = wordsOf(term).filter(function (w) { return w.length >= 2; }), have = wordsOf(text);
      return typed.length > 0 && typed.every(function (w) { return have.some(function (h) { return h.indexOf(w) === 0; }); });
    }
    function localMatches(term) {
      var sugg = qsa('a[data-pf-text]', popularBox).filter(function (a) { return (a.getAttribute('data-pf-text') || '').split('|').some(function (w) { return allMatch(term, w); }); })
        .map(function (a) { return { label: a.firstChild ? a.firstChild.textContent.trim() : '', href: a.getAttribute('href') }; });
      var group = qsa('.pSCCwa_menuGroup').filter(function (g) { var h = qs('h2', g); return h && h.textContent.trim() === 'COLLECTIONS'; })[0];
      var colls = group ? qsa('a', group).filter(function (a) { return allMatch(term, a.textContent); }).map(function (a) { return { label: a.textContent.trim(), href: a.getAttribute('href') }; }) : [];
      return { sugg: sugg, colls: colls };
    }
    function showProducts(products, term) {
      productsBox.textContent = '';
      if (products.length) productsBox.appendChild(el('h3', '', 'Products'));
      products.slice(0, 6).forEach(function (p) {
        var a = el('a', 'pf_searchHit pf_sitem');
        a.href = '/product?sku=' + encodeURIComponent(p.sku);
        var img = doc.createElement('img');
        img.alt = '';
        win.PratyangiImg(img, imgBase, p.imagePath, '48px');
        img.width = 48; img.height = 48;
        var name = el('span', 'pf_shName');
        name.appendChild(bold(p.name, term));
        var inc = incl(p);
        var price = el('strong', '', inc === null ? 'Price on request' : money(inc));
        if (inc !== null && p.mrp > inc) { var mrp = el('del', '', money(p.mrp)); price.appendChild(mrp); }
        a.appendChild(img); a.appendChild(name); a.appendChild(price);
        a.addEventListener('click', function () { remember(term); closeSearch(); });
        productsBox.appendChild(a);
      });
      productsBox.hidden = !products.length;
    }
    function searchCatalog(term) {
      if (inflight) inflight.abort();
      inflight = new win.AbortController();
      var mine = inflight;
      win.fetch('/api/v1/catalog/products?limit=6&q=' + encodeURIComponent(term), { signal: mine.signal, credentials: 'same-origin' })
        .then(function (response) { if (!response.ok) throw new Error('search'); return response.json(); })
        .then(function (data) {
          var products = Array.isArray(data.products) ? data.products : [];
          showProducts(products, term);
          var local = localMatches(term);
          if (empty) { empty.textContent = "No products found for '" + term + "'"; empty.hidden = products.length > 0 || local.sugg.length > 0 || local.colls.length > 0; }
        })
        .catch(function (error) {
          if (error && error.name === 'AbortError') return; // a newer search replaced this one
          productsBox.hidden = true;
          if (empty) { empty.textContent = 'Search is not available right now.'; empty.hidden = false; }
        });
    }
    function filter() {
      var term = input ? input.value.trim() : '';
      win.clearTimeout(typing);
      if (inflight) { inflight.abort(); inflight = null; }
      if (clearBtn) clearBtn.hidden = !input.value;
      if (input.value) stopPlaceholder(); else startPlaceholder();
      if (term.length < 2) { showIdle(); return; }
      if (recentBox) recentBox.hidden = true;
      if (popularBox) popularBox.hidden = true;
      liveBox.hidden = false;
      var local = localMatches(term);
      itemLinks(suggList, local.sugg, term, 5);
      itemLinks(collList, local.colls, term, 4);
      if (allLink) { allLink.href = searchUrl(term); allLink.hidden = false; }
      productsBox.hidden = true;
      if (empty) empty.hidden = true;
      typing = win.setTimeout(function () { searchCatalog(term); }, 300);
    }
    function nextPlaceholder() {
      if (!input || input.value) return;
      input.classList.add('pf_phFade');
      win.setTimeout(function () { phIndex = (phIndex + 1) % PLACEHOLDERS.length; input.placeholder = PLACEHOLDERS[phIndex]; input.classList.remove('pf_phFade'); }, 220);
    }
    function startPlaceholder() { win.clearInterval(phTimer); if (!reduce) phTimer = win.setInterval(nextPlaceholder, 3000); }
    function stopPlaceholder() { win.clearInterval(phTimer); phTimer = 0; }

    function openSearch() {
      if (!scrim || !dialog || searchIsOpen) return;
      searchIsOpen = true;
      setMenu(false);
      var bar = header.el || qs('[data-pf="header"]');
      dialog.style.setProperty('--pf-sd-top', (bar ? Math.max(0, Math.round(bar.getBoundingClientRect().bottom)) : 0) + 'px');
      var topbar = qs('.pf_topbar');
      scrim.style.setProperty('--pf-bar-b', (topbar ? Math.max(0, Math.round(topbar.getBoundingClientRect().bottom)) : 0) + 'px');
      scrim.hidden = false;
      lockScroll();
      dialog.setAttribute('data-pf-slide', 'down');
      if (win.PratyangiSheet) win.PratyangiSheet.open(scrim, dialog, closeSearch); // SF17: 220 ms slide down + fade, Back closes, Tab stays in
      if (input) { input.placeholder = PLACEHOLDERS[phIndex]; showIdle(); input.focus(); startPlaceholder(); }
    }
    function closeSearch() {
      if (!searchIsOpen) return;
      searchIsOpen = false;
      unlockScroll();
      var hide = function () { if (!searchIsOpen) scrim.hidden = true; };
      if (win.PratyangiSheet) win.PratyangiSheet.close(dialog, hide, scrim); else hide();
      stopPlaceholder();
      win.clearTimeout(typing);
      if (inflight) { inflight.abort(); inflight = null; }
      if (searchOpen) searchOpen.focus({ preventScroll: true });
    }
    function submit() {
      var term = input ? input.value.trim() : '';
      if (term.length < 2) return;
      remember(term);
      win.location.assign(searchUrl(term));
    }
    function searchItems() { return qsa('.pf_sitem', results).filter(function (n) { return n.offsetParent !== null; }); }

    toggle.addEventListener('click', function () { setMenu(!menuOpen); });
    if (backdrop) backdrop.addEventListener('mousedown', function () { setMenu(false); });
    qsa('.pSCCwa_menuGroup a', panel).forEach(function (a) { a.addEventListener('click', function () { setMenu(false); }); });
    if (searchOpen) searchOpen.addEventListener('click', openSearch);
    if (closeBtn) closeBtn.addEventListener('click', closeSearch);
    if (scrim) scrim.addEventListener('mousedown', function (event) { if (event.target === scrim) closeSearch(); });
    if (searchForm) searchForm.addEventListener('submit', function (event) { event.preventDefault(); submit(); });
    if (clearBtn) clearBtn.addEventListener('click', function () { input.value = ''; filter(); input.focus(); });
    var clearAll = qs('[data-pf="search-recent-clear"]');
    if (clearAll) clearAll.addEventListener('click', function () { recentWrite([]); paintRecent(); input.focus(); });
    if (input) input.addEventListener('input', filter);
    if (popularBox) qsa('a', popularBox).forEach(function (a) { a.classList.add('pf_sitem'); a.addEventListener('click', closeSearch); });
    if (allLink) allLink.addEventListener('click', function () { remember(input.value.trim()); });

    // Esc closes the search first, otherwise the menu; the arrow keys walk the suggestions, and ArrowUp from the first one goes back to the box
    win.addEventListener('keydown', function (event) {
      if (!searchIsOpen && !menuOpen) return;
      if (event.key === 'Escape') {
        if (searchIsOpen) closeSearch(); else setMenu(false);
        return;
      }
      if (!searchIsOpen || (event.key !== 'ArrowDown' && event.key !== 'ArrowUp')) return;
      var list = searchItems();
      if (!list.length) return;
      var at = list.indexOf(doc.activeElement);
      event.preventDefault();
      if (event.key === 'ArrowDown') list[Math.min(list.length - 1, at + 1)].focus();
      else if (at <= 0) input.focus();
      else list[at - 1].focus();
    });
    header.setMenu = setMenu;
  }

  /* ------------------------------------------------------------------ 7. category carousel */

  function categories() {
    var track = qs('.YnyroG_categoryTrack');
    var left = qs('.YnyroG_leftArrow');
    var right = qs('.YnyroG_rightArrow');
    if (!track || !left || !right) return;
    function sync() {
      var max = track.scrollWidth - track.clientWidth;
      left.disabled = track.scrollLeft <= 2;
      right.disabled = max <= 2 || track.scrollLeft >= max - 2;
    }
    function move(direction) {
      var card = qs('a', track);
      var step = card ? card.getBoundingClientRect().width : 248;
      track.scrollTo({ left: track.scrollLeft + direction * step * 3, behavior: reduce ? 'auto' : 'smooth' });
    }
    left.addEventListener('click', function () { move(-1); });
    right.addEventListener('click', function () { move(1); });
    track.addEventListener('scroll', sync, { passive: true });
    if (typeof win.ResizeObserver === 'function') new win.ResizeObserver(sync).observe(track);
    sync();
  }

  /* p24: the phone Try-it-on tab scrolls smoothly to #try-on (only this link, so the page's other jumps stay instant) */
  function heroTab() {
    var a = qs('.pf_heroTab'), t = qs('#try-on');
    if (!a || !t) return;
    a.addEventListener('click', function (e) { e.preventDefault(); t.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' }); });
  }

  /* p23e newsletter: validate, post JSON, say the result inline (no reload) */
  function newsletter() {
    var f = qs('[data-pf="newsletter"]');
    if (!f) return;
    var msg = qs('.pf_newsMsg', f), btn = qs('button', f);
    function say(text, bad) { msg.textContent = text; msg.className = 'pf_newsMsg' + (bad ? ' pf_newsErr' : ''); }
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var email = f.email.value.replace(/^\s+|\s+$/g, '');
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { say('Enter a valid email address.', true); return; }
      btn.disabled = true;
      win.fetch('/api/v1/newsletter/subscribe', { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ email: email, website: f.website.value }) })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }, function () { return { ok: r.ok, d: {} }; }); }, function () { return { ok: false, d: {} }; })
        .then(function (r) {
          btn.disabled = false;
          if (r.ok) { f.email.value = ''; say(r.d.already ? "You're already subscribed." : "Thank you, you're subscribed.", false); }
          else say(r.d.message || 'Something went wrong. Please try again.', true);
        });
    });
  }

  /* ------------------------------------------------------------------ 8. customer reviews marquee (useMarquee: 36 px/s, resume after 2.2 s) */

  function marquee() {
    var row = qs('.YnyroG_reviewViewport');
    if (!row || reduce || !hasIO) return;
    var speed = 36;
    var resumeDelay = 2200;
    function group() { return row.scrollWidth / 3; }
    var position = group();
    row.scrollLeft = position;
    var frameId = 0, last = 0, hovering = false, touching = false, focused = false, dragging = false, resumeAt = 0, lastSet = row.scrollLeft;
    function holdFor(ms) { resumeAt = performance.now() + (ms === undefined ? resumeDelay : ms); }
    function wrap() {
      var width = group();
      if (!width) return;
      if (row.scrollLeft >= width * 2) row.scrollLeft -= width;
      else if (row.scrollLeft <= 0) row.scrollLeft += width;
    }
    function tick(time) {
      var dt = last ? Math.min(time - last, 64) : 0;
      last = time;
      if (!hovering && !touching && !focused && !dragging && time >= resumeAt && !doc.hidden) {
        position += (speed * dt) / 1000;
        if (position >= group() * 2) position -= group();
        row.scrollLeft = position;
        lastSet = row.scrollLeft;
      } else {
        position = row.scrollLeft; // follow wherever the visitor has taken it
      }
      frameId = win.requestAnimationFrame(tick);
    }
    function start() { if (!frameId) { last = 0; frameId = win.requestAnimationFrame(tick); } }
    function stop() { win.cancelAnimationFrame(frameId); frameId = 0; }
    new win.IntersectionObserver(function (entries) {
      if (entries[0].isIntersecting) start(); else stop(); // only runs while on screen
    }).observe(row);

    row.addEventListener('scroll', function () {
      if (Math.abs(row.scrollLeft - lastSet) > 1.5) holdFor();
      wrap();
      lastSet = row.scrollLeft;
    }, { passive: true });

    var dragStartX = 0, dragStartLeft = 0;
    row.addEventListener('pointerdown', function (event) {
      if (event.pointerType !== 'mouse' || event.button !== 0) return;
      dragging = true;
      dragStartX = event.clientX;
      dragStartLeft = row.scrollLeft;
      row.setPointerCapture(event.pointerId);
      row.dataset.dragging = 'true';
    });
    row.addEventListener('pointermove', function (event) {
      if (dragging) row.scrollLeft = dragStartLeft - (event.clientX - dragStartX);
    });
    function endDrag(event) {
      if (!dragging) return;
      dragging = false;
      delete row.dataset.dragging;
      holdFor();
      if (row.hasPointerCapture(event.pointerId)) row.releasePointerCapture(event.pointerId);
    }
    row.addEventListener('pointerup', endDrag);
    row.addEventListener('pointercancel', endDrag);
    row.addEventListener('pointerenter', function (event) { if (event.pointerType === 'mouse') hovering = true; });
    row.addEventListener('pointerleave', function (event) { if (event.pointerType === 'mouse') { hovering = false; holdFor(600); } });
    row.addEventListener('touchstart', function () { touching = true; }, { passive: true });
    function touchEnd() { touching = false; holdFor(); }
    row.addEventListener('touchend', touchEnd, { passive: true });
    row.addEventListener('touchcancel', touchEnd, { passive: true });
    row.addEventListener('wheel', function () { holdFor(); }, { passive: true });
    row.addEventListener('focusin', function () { focused = true; });
    row.addEventListener('focusout', function () { focused = false; holdFor(); });
    if (typeof win.ResizeObserver === 'function') {
      new win.ResizeObserver(function () { position = row.scrollLeft; wrap(); }).observe(row);
    }
  }

  /* ------------------------------------------------------------------ 9. try-on: compare slider and the access dialog */

  function tryOn() {
    qsa('.mH2uza_compare').forEach(function (box) {
      var range = qs('.mH2uza_range', box);
      if (range) range.addEventListener('input', function () { box.style.setProperty('--split', Number(range.value) + '%'); });
    });

    var scrim = qs('[data-pf="tryon-scrim"]');
    var dialog = qs('[data-pf="tryon-dialog"]');
    if (!scrim || !dialog) return;
    var title = qs('[data-pf="tryon-title"]', dialog);
    var text = qs('[data-pf="tryon-text"]', dialog);
    var silverBtn = qs('[data-pf="tryon-silver"]', dialog);
    var isOpen = false;
    var exitAnims = null;

    var views = {
      silver: { title: 'AI Try-On', text: 'AI Try-On is not part of this version of the store yet. It arrives in a later build phase.', silver: false },
      platinum: { title: 'Unlock Platinum Try-On', text: 'Platinum Try-On unlocks once a Silver saree is in your bag. Add one now to try on Platinum sarees straight away.', silver: true },
      gold: { title: 'Gold Collection', text: 'Our Gold sarees are available for direct purchase only, so AI Try-On isn’t offered for this collection.', silver: true }
    };
    function show(tier) {
      var v = views[tier] || views.silver;
      title.textContent = v.title;
      text.textContent = v.text;
      silverBtn.hidden = !v.silver;
    }
    function open(tier) {
      show(tier);
      if (isOpen) return;
      isOpen = true;
      if (exitAnims) { exitAnims.forEach(function (a) { a.cancel(); }); exitAnims = null; }
      scrim.hidden = false;
      play(scrim, { opacity: 0 }, { opacity: 1 }, 300, 0, 'ease');
      play(dialog, { opacity: 0, transform: 'translateY(16px) scale(0.98)' }, { opacity: 1, transform: 'none' }, 240, 0);
    }
    function close() {
      if (!isOpen) return;
      isOpen = false;
      if (canAnimate && !reduce) {
        var a1 = scrim.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 300, easing: 'ease', fill: 'forwards' });
        var a2 = dialog.animate([{ opacity: 1, transform: 'none' }, { opacity: 0, transform: 'translateY(12px) scale(0.98)' }], { duration: 240, easing: EXPO, fill: 'forwards' });
        exitAnims = [a1, a2];
        a1.onfinish = function () { scrim.hidden = true; a1.cancel(); a2.cancel(); exitAnims = null; };
      } else {
        scrim.hidden = true;
      }
    }

    qsa('._3CJUpq_primary, ._3CJUpq_uploadButton').forEach(function (b) {
      if (!dialog.contains(b)) b.addEventListener('click', function () { open('silver'); });
    });
    qsa('._3CJUpq_tierButton').forEach(function (b) {
      var card = b.closest('article');
      var tier = card && /_3CJUpq_gold\b/.test(card.className) ? 'gold' : card && /_3CJUpq_platinum\b/.test(card.className) ? 'platinum' : 'silver';
      b.addEventListener('click', function () { open(tier); });
    });
    silverBtn.addEventListener('click', function () { show('silver'); });
    qs('[data-pf="tryon-close"]', dialog).addEventListener('click', close);
    scrim.addEventListener('mousedown', function (event) { if (event.target === scrim) close(); });
    win.addEventListener('keydown', function (event) { if (isOpen && event.key === 'Escape') close(); });
  }

  /* ------------------------------------------------------------------ 10. offers and newsletter */

  function forms() {
    var offers = qs('.YnyroG_exclusiveOffers');
    var message = null;
    qsa('.YnyroG_offerCard button').forEach(function (button, index) {
      button.addEventListener('click', function () {
        if (!message) {
          message = doc.createElement('p');
          message.className = 'YnyroG_offerMessage';
          message.setAttribute('role', 'status');
          offers.appendChild(message);
        }
        message.textContent = index === 0
          ? 'Local demo only — code FIRST20 is displayed but cannot be redeemed.'
          : 'Local demo only — this offer is not redeemable.';
      });
    });

    var form = qs('.YnyroG_newsletterForm');
    var note = qs('.YnyroG_newsletterNote');
    if (form && note) {
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        var email = qs('input', form);
        if (!email.value.trim()) {
          note.textContent = 'Please enter your email address.';
          return;
        }
        note.textContent = 'Thanks for joining us — this is a local demo, no subscription was sent.';
        email.value = '';
      });
    }
  }

  /* ------------------------------------------------------------------ 11. Logout button (AccountShell) */

  // The web's Logout: POST /auth/logout (cookie sent, no body, no Content-Type), then the home page. A failed call changes nothing.
  function logout() {
    qsa('[data-pf="logout"]').forEach(function (button) {
      button.addEventListener('click', function () {
        if (button.disabled) return;
        confirmLogout(button);
      });
    });
  }
  // P2 (Figma Logout): ask first; Yes runs the web's logout
  var logoutDlg = null;
  function confirmLogout(button) {
    if (!logoutDlg) {
      logoutDlg = doc.createElement('dialog');
      logoutDlg.className = 'pf_confirm'; logoutDlg.setAttribute('aria-labelledby', 'pf-logout-h');
      logoutDlg.innerHTML = '<button type="button" class="pf_confirmX" aria-label="Close" data-x>\u00D7</button><span class="pf_confirmIcon" aria-hidden="true"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg></span><h2 id="pf-logout-h">Log Out</h2><p>Are you sure you want to log out from your account?</p><div class="pf_confirmActs"><button type="button" class="pf_btnGhost" data-x>Cancel</button><button type="button" class="pf_btnSolid" data-yes>Yes, Logout</button></div>';
      doc.body.appendChild(logoutDlg);
      qsa('[data-x]', logoutDlg).forEach(function (x) { x.addEventListener('click', function () { logoutDlg.close(); }); });
    }
    var yes = logoutDlg.querySelector('[data-yes]');
    yes.onclick = function () {
      yes.disabled = true; button.disabled = true;
        win.fetch('/api/v1/auth/logout', { method: 'POST', credentials: 'include' }).then(function (response) {
          if (response.ok) win.location.assign('/'); else { button.disabled = false; yes.disabled = false; }
        }).catch(function () { button.disabled = false; yes.disabled = false; });
    };
    if (logoutDlg.showModal) logoutDlg.showModal(); else logoutDlg.setAttribute('open', '');
  }
  // P2: Buy Again puts the order's sarees back in the bag (bag.js checks stock), then opens the bag
  doc.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-pf-buy-again]') : null;
    if (!b || !win.PratyangiBag) return;
    var skus = []; try { skus = JSON.parse(b.getAttribute('data-pf-buy-again') || '[]'); } catch (x) { skus = []; }
    skus.forEach(function (sku) { win.PratyangiBag.add(sku); });
    win.location.assign('/bag');
  });

  /* ------------------------------------------------------------------ 11b. Header bag count */

  // The web's header shows the sum of the bag quantities (lib/bag.ts) and says it in the link's label. It follows the bag live: this tab
  // (window event "pratyangi-bag-change") and other tabs (the browser "storage" event). An unreadable bag counts as empty.
  var BAG_KEY = 'pratyangi-demo-bag';
  var BAG_EVENT = 'pratyangi-bag-change';

  function bagCountNow() {
    try {
      var parsed = JSON.parse(win.localStorage.getItem(BAG_KEY));
      if (!Array.isArray(parsed)) return 0;
      var total = 0;
      for (var i = 0; i < parsed.length; i++) {
        var entry = parsed[i];
        var line = typeof entry === 'string' ? { id: entry, quantity: 1 } : entry;
        if (!line || typeof line.id !== 'string' || typeof line.quantity !== 'number') return 0;
        total += Math.min(Math.max(1, Math.round(line.quantity)), 10);
      }
      return total;
    } catch (error) {
      return 0;
    }
  }

  // every count badge (header and tab bar): hidden at 0, "9+" above 9
  function badge(span, n) { span.hidden = n < 1; span.textContent = n > 9 ? '9+' : String(n); }

  // NAV1: the server paints the badges from this cookie, so the next page's header arrives finished ("<bag>.<wish>", a year, first-party, no secret).
  // Never written while the page is being prerendered: a prerendered page must not change state before it is shown.
  function syncCounts() {
    if (doc.prerendering) { doc.addEventListener('prerenderingchange', syncCounts, { once: true }); return; }
    var value = Math.min(bagCountNow(), 999) + '.' + Math.min(wishRead().length, 999);
    if (doc.cookie.indexOf('pf_counts=' + value) === -1) doc.cookie = 'pf_counts=' + value + '; path=/; max-age=31536000; samesite=lax' + (win.location.protocol === 'https:' ? '; secure' : '');
  }

  doc.addEventListener('focusin', function (e) { if (e.target.matches && e.target.matches('input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]),textarea,select')) doc.body.classList.add('pf_kb'); });
  doc.addEventListener('focusout', function () { doc.body.classList.remove('pf_kb'); });

  // the empty pages fill the screen below the top bar and header (site.css --pf-head)
  function headHeight() {
    var bar = qs('.pf_topbar'), head = qs('[data-pf="header"]');
    if (bar && head) doc.documentElement.style.setProperty('--pf-head', (bar.offsetHeight + head.offsetHeight) + 'px');
  }
  headHeight();
  win.addEventListener('resize', headHeight);
  win.addEventListener('load', headHeight);

  function bagCount() {
    function show() {
      var n = bagCountNow();
      qsa('[data-pf="bag-count"]').forEach(function (span) { badge(span, n); });
      qsa('[data-pf="bag-link"]').forEach(function (link) { link.setAttribute('aria-label', 'Open your bag, ' + n + ' items'); });
      syncCounts();
    }
    show();
    win.addEventListener('storage', function (event) { if (event.key === null || event.key === BAG_KEY) show(); });
    win.addEventListener(BAG_EVENT, show);
  }

  /* ------------------------------------------------------------------ 11b2. The shared empty state, for lists drawn in the browser */

  // The same box as partials/empty_state.php. actions: [{label, href}]; the first is the filled button.
  var EMPTY_ICONS = {
    'shopping-bag': '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path><path d="M3 6h18"></path><path d="M16 10a4 4 0 0 1-8 0"></path>',
    heart: '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"></path>'
  };
  win.PratyangiEmptyState = function (icon, title, line) {
    var box = doc.createElement('div');
    box.className = 'pf_emptyState';
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + EMPTY_ICONS[icon] + '</svg>';
    box.insertAdjacentHTML('afterbegin', svg);
    [['h2', title], ['p', line]].forEach(function (pair) { if (!pair[1]) return; var n = doc.createElement(pair[0]); n.textContent = pair[1]; box.appendChild(n); });
    var actions = doc.createElement('div');
    actions.className = 'pf_emptyActions';
    var shop = doc.createElement('a');
    shop.className = 'pf_emptyBtn';
    shop.href = '/new-arrivals';
    shop.textContent = 'Start shopping';
    actions.appendChild(shop);
    box.appendChild(actions);
    return box;
  };

  /* ------------------------------------------------------------------ 11c. Wishlist (browser only), quick view, picture fallback */

  // shortcut: the wishlist lives in this browser only (a JSON array of SKUs, like the bag); move it to the database with accounts later.
  var WISH_KEY = 'pratyangi-demo-wishlist';
  var WISH_EVENT = 'pratyangi-wishlist-change';
  var PLACEHOLDER = '/assets/figma/model-1.webp'; // SF24

  function wishRead() {
    try {
      var parsed = JSON.parse(win.localStorage.getItem(WISH_KEY));
      return Array.isArray(parsed) ? parsed.filter(function (s) { return typeof s === 'string'; }) : [];
    } catch (error) {
      return [];
    }
  }

  function wishWrite(list) {
    try { win.localStorage.setItem(WISH_KEY, JSON.stringify(list)); } catch (error) { return; }
    win.dispatchEvent(new win.Event(WISH_EVENT));
  }

  win.PratyangiWishlist = {
    KEY: WISH_KEY, EVENT: WISH_EVENT, read: wishRead,
    add: function (sku) { var list = wishRead(); if (list.indexOf(sku) === -1) wishWrite(list.concat(sku)); },
    remove: function (sku) { wishWrite(wishRead().filter(function (s) { return s !== sku; })); }
  };

  function wishlist() {
    function paint() {
      var list = wishRead();
      qsa('[data-pf="wish-count"]').forEach(function (span) { badge(span, list.length); });
      qsa('[data-pf="wish-link"]').forEach(function (link) { link.setAttribute('aria-label', 'Open your wishlist, ' + list.length + ' items'); });
      syncCounts();
      qsa('[data-pf="wish"]').forEach(function (button) {
        var on = list.indexOf(button.getAttribute('data-sku')) !== -1;
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        button.classList.toggle('pf_wished', on);
        if (button.classList.contains('pf_wishText')) button.textContent = on ? 'Remove from wishlist' : 'Add to wishlist';
        else button.setAttribute('aria-label', on ? 'Remove from wishlist' : 'Add to wishlist');
      });
    }
    doc.addEventListener('click', function (event) {
      var button = event.target.closest ? event.target.closest('[data-pf="wish"]') : null;
      var sku = button ? button.getAttribute('data-sku') : '';
      if (!sku) return;
      var list = wishRead();
      wishWrite(list.indexOf(sku) === -1 ? list.concat(sku) : list.filter(function (s) { return s !== sku; }));
    });
    paint();
    win.addEventListener(WISH_EVENT, paint);
    win.addEventListener('storage', function (event) { if (event.key === null || event.key === WISH_KEY) paint(); });
    return paint;
  }

  // A picture the ERP cannot serve shows the placeholder, on every page (the picture paths all sit under /uploads/products/).
  // A Google avatar that cannot load is removed: the initial letter under it shows (the current look).
  function avatarFallback() {
    qsa('img[data-pf="avatar-img"]').forEach(function (img) {
      var drop = function () { if (img.parentNode) img.parentNode.removeChild(img); };
      img.addEventListener('error', drop);
      if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) drop();
    });
  }

  // UI9 phone tab bar: the pill slides to the tapped tab at once (CSS transition).
  // No prefetch: every page is sent "no-store", so a prefetched copy can never be used and the tap fetched the page twice (REQ1).
  function trayTabs() {
    var tray = qs('[data-pf="tray"]');
    if (!tray) return;
    qsa('.pf_trayTab', tray).forEach(function (tab, i) {
      tab.addEventListener('click', function () {
        var pill = qs('.pf_trayPill', tray);
        if (pill) pill.hidden = false;
        tray.style.setProperty('--pf-tab', String(i));
        qsa('.pf_trayTab', tray).forEach(function (t) { t.classList.toggle('pf_trayOn', t === tab); });
      });
    });
  }

  function pictureFallback() {
    function swap(img) {
      if ((img.src.indexOf('/uploads/products/') !== -1 || img.src.indexOf('/img?') !== -1) && !img.hasAttribute('data-pf-fallback')) { // SF8: resized product photos too
        img.setAttribute('data-pf-fallback', '');
        img.src = PLACEHOLDER;
      }
    }
    doc.addEventListener('error', function (event) { if (event.target && event.target.tagName === 'IMG') swap(event.target); }, true);
    qsa('img').forEach(function (img) { if (img.complete && img.naturalWidth === 0) swap(img); });
  }

  // The eye on a product card: a dialog built from the card's data-qv-* values. Add to bag and the heart use the same delegated buttons as the cards.
  function quickView(paint) {
    var open = null;
    function el(tag, className, text) {
      var node = doc.createElement(tag);
      if (className) node.className = className;
      if (text) node.textContent = text;
      return node;
    }
    function close() {
      if (!open) return;
      var gone = open.scrim;
      if (win.PratyangiSheet) win.PratyangiSheet.close(open.box, function () { gone.remove(); }, gone); else gone.remove();
      unlockScroll();
      var back = open.opener;
      open = null;
      if (back) back.focus();
    }
    function show(card, opener) {
      close();
      var d = function (name) { return card.getAttribute('data-qv-' + name) || ''; };
      var scrim = el('div', 'pf_qv_scrim');
      var box = el('section', 'pf_qv');
      box.setAttribute('role', 'dialog');
      box.setAttribute('aria-modal', 'true');
      box.setAttribute('aria-label', d('name'));
      var x = el('button', 'pf_qv_close', '×');
      x.type = 'button';
      x.setAttribute('aria-label', 'Close quick view');
      var img = el('img', 'pf_qv_img');
      img.alt = d('name');
      img.src = d('img');
      var info = el('div', 'pf_qv_info');
      info.appendChild(el('h2', '', d('name')));
      if (d('sub')) info.appendChild(el('p', 'pf_qv_sub', d('sub')));
      var price = el('p', 'pf_qv_price');
      price.appendChild(el('strong', '', d('price')));
      if (d('mrp')) price.appendChild(el('del', '', d('mrp')));
      info.appendChild(price);
      if (d('tax')) info.appendChild(el('p', 'pf_qv_line', d('tax')));
      if (d('size')) info.appendChild(el('p', 'pf_qv_line', 'Size: ' + d('size')));
      info.appendChild(el('p', d('instock') === '1' ? 'pf_qv_line' : 'pf_qv_line pf_qv_out', d('stock')));
      var add = el('button', 'pf_qv_add', d('instock') === '1' ? 'Add to bag' : 'Out of stock');
      add.type = 'button';
      add.setAttribute('data-pf', 'add-to-bag');
      add.setAttribute('data-sku', d('sku'));
      if (d('instock') !== '1') add.disabled = true;
      var wish = el('button', 'pf_qv_wish pf_wishText', 'Add to wishlist');
      wish.type = 'button';
      wish.setAttribute('data-pf', 'wish');
      wish.setAttribute('data-sku', d('sku'));
      if (d('sizes')) add.setAttribute('data-sizes', d('sizes'));
      var link = el('a', 'pf_qv_link', 'View full details');
      link.href = d('href');
      var share = el('button', 'pf_share', 'Share');
      share.type = 'button';
      share.setAttribute('data-pf', 'share');
      share.setAttribute('data-share-title', d('name'));
      share.setAttribute('data-share-price', d('price'));
      share.setAttribute('data-share-url', d('href'));
      [add, wish, share, link].forEach(function (n) { info.appendChild(n); });
      box.appendChild(x); box.appendChild(img); box.appendChild(info);
      scrim.appendChild(box);
      doc.body.appendChild(scrim);
      open = { scrim: scrim, box: box, opener: opener };
      if (win.PratyangiSheet) win.PratyangiSheet.open(scrim, box, close); // SF15
      lockScroll();
      x.addEventListener('click', close);
      scrim.addEventListener('mousedown', function (event) { if (event.target === scrim) close(); });
      add.addEventListener('click', function () { add.textContent = 'Added'; win.setTimeout(function () { add.textContent = 'Add to bag'; }, 1200); });
      paint();
      x.focus();
    }
    doc.addEventListener('click', function (event) {
      var button = event.target.closest ? event.target.closest('[data-pf="quick-view"]') : null;
      var card = button ? button.closest('[data-qv-sku]') : null;
      if (card) show(card, button);
    });
    doc.addEventListener('keydown', function (event) {
      if (!open) return;
      if (event.key === 'Escape') { event.stopPropagation(); close(); return; }
      if (event.key !== 'Tab') return;
      var items = qsa('button:not([disabled]), a[href]', open.box);
      var first = items[0];
      var last = items[items.length - 1];
      if (event.shiftKey && doc.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && doc.activeElement === last) { event.preventDefault(); first.focus(); }
    }, true);
  }

  /* ------------------------------------------------------------------ 11b. UI10: size picker, size guide, share */

  // A small sheet (phones: bottom sheet with a handle, page scroll locked) or, from 768px, a popover under the opener. Returns {box, close}.
  function sheet(opener, label, onClose) {
    var phone = !win.matchMedia('(min-width: 768px)').matches;
    var scrim = doc.createElement('div');
    scrim.className = phone ? 'pf_sheetBack' : 'pf_popBack';
    var box = doc.createElement('section');
    box.className = phone ? 'pf_sheet' : 'pf_pop';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-label', label);
    if (phone) { var handle = doc.createElement('span'); handle.className = 'pf_sheetHandle'; handle.setAttribute('aria-hidden', 'true'); box.appendChild(handle); }
    scrim.appendChild(box);
    doc.body.appendChild(scrim);
    if (!phone && opener) {
      var r = opener.getBoundingClientRect();
      box.style.top = Math.round(r.bottom + 8) + 'px';
      box.style.left = Math.round(Math.max(12, Math.min(r.left, doc.documentElement.clientWidth - 332))) + 'px';
    }
    lockScroll();
    var done = false;
    function close() {
      if (done) return;
      done = true;
      scrim.remove();
      unlockScroll();
      win.removeEventListener('keydown', onKey, true);
      if (onClose) onClose();
      if (opener && opener.isConnected) opener.focus();
    }
    function onKey(event) { if (event.key === 'Escape') { event.stopPropagation(); close(); } }
    win.addEventListener('keydown', onKey, true); // window capture runs before Quick View's document listener: Escape closes only this sheet
    scrim.addEventListener('mousedown', function (event) { if (event.target === scrim) close(); });
    return { box: box, close: close };
  }

  function sizeGuide(opener) {
    var s = sheet(opener, 'Size guide');
    var h = doc.createElement('h2'); h.textContent = 'Size guide'; s.box.appendChild(h);
    var note = doc.createElement('p'); note.className = 'pf_sheetNote'; note.textContent = 'DRAFT measurements (inches), to be confirmed by the shop.'; s.box.appendChild(note);
    var t = doc.createElement('table'); t.className = 'pf_sizeTable';
    t.innerHTML = '<thead><tr><th>Size</th><th>Bust</th><th>Waist</th><th>Length</th></tr></thead><tbody>'
      + [['S', 34, 28, 44], ['M', 36, 30, 44], ['L', 38, 32, 45], ['XL', 40, 34, 45], ['XXL', 42, 36, 46]].map(function (r) { return '<tr><td>' + r.join('</td><td>') + '</td></tr>'; }).join('') + '</tbody>';
    s.box.appendChild(t);
    var ok = doc.createElement('button'); ok.type = 'button'; ok.className = 'pf_sheetBtn'; ok.textContent = 'Close'; ok.addEventListener('click', s.close); s.box.appendChild(ok);
    ok.focus();
  }

  // "S:1,M:1,L:0" -> chips; Add to bag stays disabled until a size is chosen; the bag line id is the variant SKU "<sku>~<size>" (DEMO, see docs/figma/DEMO_MAP.md).
  function sizePicker(opener, sku, sizes) {
    var s = sheet(opener, 'Choose a size');
    var h = doc.createElement('h2'); h.textContent = 'Select size'; s.box.appendChild(h);
    var chips = doc.createElement('div'); chips.className = 'pf_sizeChips'; chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', 'Sizes');
    var add = doc.createElement('button'); add.type = 'button'; add.className = 'pf_sheetBtn'; add.textContent = 'Add to bag'; add.disabled = true;
    var chosen = '';
    sizes.split(',').forEach(function (pair) {
      var bits = pair.split(':');
      var chip = doc.createElement('button');
      chip.type = 'button';
      chip.className = 'pf_sizeChip';
      chip.textContent = bits[0];
      chip.setAttribute('aria-pressed', 'false');
      if (bits[1] !== '1') { chip.disabled = true; chip.setAttribute('aria-label', bits[0] + ', out of stock'); }
      chip.addEventListener('click', function () {
        chosen = bits[0];
        qsa('.pf_sizeChip', chips).forEach(function (c) { c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
        add.disabled = false;
      });
      chips.appendChild(chip);
    });
    s.box.appendChild(chips);
    var guide = doc.createElement('button'); guide.type = 'button'; guide.className = 'pf_sizeGuide'; guide.textContent = 'Size guide';
    guide.addEventListener('click', function () { sizeGuide(guide); });
    s.box.appendChild(guide);
    s.box.appendChild(add);
    add.addEventListener('click', function () {
      if (!chosen || !win.PratyangiBag) return;
      var id = sku + '~' + chosen;
      var result = win.PratyangiBag.add(id);
      var card = opener && opener.closest ? opener.closest('article, li') : null, title = card && card.querySelector('h2, h3, h4');
      doc.dispatchEvent(new win.CustomEvent('pf:bag-added', { detail: { sku: id, ok: result.ok, message: result.message, opener: opener, name: title ? title.textContent.trim() + ' · Size ' + chosen : 'Size ' + chosen } }));
      s.close(); // EP3f: the cart popup / toast (pf:bag-added) tells the result
    });
    var first = qs('.pf_sizeChip:not([disabled])', chips);
    if (first) first.focus();
  }

  function toast(text) {
    var t = doc.createElement('div');
    t.className = 'pf_toast';
    t.setAttribute('role', 'status');
    t.textContent = text;
    doc.body.appendChild(t);
    win.setTimeout(function () { t.remove(); }, 2200);
  }
  // B2 (p9): "Claim Offer" copies the coupon code (bag/checkout box picks it up from sessionStorage)
  doc.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-pf-copy]');
    if (!b) return;
    var code = b.getAttribute('data-pf-copy');
    try { win.sessionStorage.setItem('pf-coupon', code); } catch (x) { /* storage off */ }
    function ok() { toast('Code copied'); }
    if (win.navigator.clipboard && win.navigator.clipboard.writeText) win.navigator.clipboard.writeText(code).then(ok, ok); else ok();
  });

  function shareSheet(opener, title, text, url) {
    var s = sheet(opener, 'Share');
    var h = doc.createElement('h2'); h.textContent = 'Share'; s.box.appendChild(h);
    var msg = title + ' – ' + text + ' ' + url;
    [['WhatsApp', 'https://wa.me/?text=' + encodeURIComponent(msg)], ['Facebook', 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url)]].forEach(function (pair) {
      var a = doc.createElement('a'); a.className = 'pf_shareItem'; a.textContent = pair[0]; a.href = pair[1]; a.target = '_blank'; a.rel = 'noopener noreferrer';
      s.box.appendChild(a);
    });
    var copy = doc.createElement('button'); copy.type = 'button'; copy.className = 'pf_shareItem'; copy.textContent = 'Copy link';
    copy.addEventListener('click', function () {
      var ok = function () { s.close(); toast('Link copied'); };
      if (win.navigator.clipboard && win.navigator.clipboard.writeText) win.navigator.clipboard.writeText(url).then(ok, ok); else ok();
    });
    s.box.appendChild(copy);
    qs('.pf_shareItem', s.box).focus();
  }

  function productExtras() {
    // capture phase: a sized product's "Add to bag" opens the picker instead of adding the plain SKU (bag.js / product.js listen later)
    doc.addEventListener('click', function (event) {
      var button = event.target.closest ? event.target.closest('[data-pf="add-to-bag"], [data-pf="add-product"]') : null;
      if (!button || button.disabled) return;
      var card = button.closest('[data-qv-sizes]');
      var sizes = button.getAttribute('data-sizes') || (card ? card.getAttribute('data-qv-sizes') : '') || '';
      if (!sizes) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      sizePicker(button, button.getAttribute('data-sku') || '', sizes);
    }, true);
    doc.addEventListener('click', function (event) {
      var button = event.target.closest ? event.target.closest('[data-pf="share"]') : null;
      if (!button) return;
      var url = new win.URL(button.getAttribute('data-share-url') || win.location.href, win.location.href).href;
      var title = button.getAttribute('data-share-title') || doc.title;
      var text = (button.getAttribute('data-share-price') || '') + ' · Pratyangi Fashions';
      if (win.navigator.share) win.navigator.share({ title: title, text: text, url: url }).catch(function () {});
      else shareSheet(button, title, text, url);
    });
  }

  /* ------------------------------------------------------------------ 12. "Try again" of the catalogue message */

  // The web's CatalogState retry asks for the catalogue again; the PHP page is built on the server, so it loads the page again.
  function retry() {
    qsa('[data-pf="retry"]').forEach(function (button) {
      button.addEventListener('click', function () { win.location.reload(); });
    });
  }

  /* ------------------------------------------------------------------ start */

  /** SF19-3: a card title is as tall as its own lines; in a row where another title has 2 lines, the 1-line ones get that height so prices line up. */
  function alignCardTitles() {
    var grids = qsa('.YnyroG_productGrid, [data-pf="grid"]');
    if (!grids.length) return;
    var frame = 0;
    function run() {
      frame = 0;
      grids.forEach(function (grid) {
        var heads = qsa('.JEjkwq_card:not([hidden]) .JEjkwq_meta h3', grid), rows = {};
        heads.forEach(function (h) { h.style.minHeight = ''; });
        heads.forEach(function (h) { var top = h.closest('.JEjkwq_card').offsetTop; (rows[top] = rows[top] || []).push(h); });
        Object.keys(rows).forEach(function (top) {
          var tall = Math.max.apply(null, rows[top].map(function (h) { return h.offsetHeight; }));
          rows[top].forEach(function (h) { if (h.offsetHeight < tall) h.style.minHeight = tall + 'px'; });
        });
      });
    }
    function later() { if (!frame) frame = win.requestAnimationFrame(run); }
    run();
    if (win.ResizeObserver) { var ro = new win.ResizeObserver(later); grids.forEach(function (g) { ro.observe(g); }); } // resizes, filters, fonts
    else win.addEventListener('resize', later);
  }

  function init() {
    alignCardTitles();
    if (/(?:^|[?&])deleted=1(?:&|$)/.test(win.location.search)) { // SF19: after Delete my account
      toast('Your account was deleted');
      if (win.history.replaceState) win.history.replaceState(null, '', win.location.pathname);
    }
    logout();
    bagCount();
    quickView(wishlist());
    // the account tabs scroll sideways on a phone: bring the open one into view
    var tab = qs('.pnvDaq_navActive'), strip = tab && tab.parentNode; // p17c: sideways only; scrollIntoView also scrolled the page at 1440 (10-row sidebar)
    if (strip && strip.scrollWidth > strip.clientWidth) { var sr = strip.getBoundingClientRect(), tr = tab.getBoundingClientRect(); strip.scrollLeft += tr.left - sr.left - (sr.width - tr.width) / 2; }
    pictureFallback();
    avatarFallback();
    trayTabs();
    productExtras();
    // help FAQs: one open at a time (details name="pf-faq" does it natively; this covers browsers without it)
    qsa('details[name="pf-faq"]').forEach(function (d) {
      d.addEventListener('toggle', function () {
        if (d.open) qsa('details[name="pf-faq"]').forEach(function (o) { if (o !== d) o.open = false; });
      });
    });
    retry();
    initHeader();
    qsa('[data-pf="wish-stat"]').forEach(function (n) { n.textContent = String(wishRead().length); });
    announce();
    categories();
    newsletter();
    heroTab();
    tryOn();
    forms();
    marquee();
    smoothScroll();
    scrollLinked();
    scrollReveals();
    riseOnce();
    parallax();
    entrances();
  }

  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', init); else init();
})();

/* SF15: one motion + behaviour for every sheet/dialog (address, quick view, cookie settings, filters/sort, menu Back):
   open = 220 ms slide-up + backdrop fade, close = the same reversed; Tab stays inside; the phone/browser Back button closes the top one;
   prefers-reduced-motion = no animation. Each caller keeps its own Escape and its own show/hide; it calls open() after showing and
   close(box, hide) instead of hiding, so hide() runs after the exit animation. */
(function (win, doc) {
  'use strict';
  if (win.PratyangiSheet) return;
  var stack = [];
  var skipPop = false;
  function still() { return !doc.body.animate || (win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches); }
  function motion(scrim, box, out, done) {
    if (still()) { if (done) done(); return; }
    var dir = out ? 'reverse' : 'normal';
    // a bottom sheet rises from the edge, a centred dialog a little; data-pf-slide="down" (search, under the header) drops in from above
    var from = box.getAttribute('data-pf-slide') === 'down' ? '-24px' : box.getBoundingClientRect().bottom >= win.innerHeight - 1 ? '100%' : '24px';
    var opts = { duration: 220, easing: 'ease-out', direction: dir, fill: out ? 'forwards' : 'none' };
    var anims = [box.animate([{ transform: 'translateY(' + from + ')', opacity: 0 }, { transform: 'none', opacity: 1 }], opts)];
    if (scrim && scrim !== box) anims.push(scrim.animate([{ opacity: 0 }, { opacity: 1 }], opts));
    if (!done) return;
    // v52: hide even if onfinish never comes (a paused/throttled timeline), and a reopen cancels a pending hide (box.__pfOut)
    var t, fin = function () { if (box.__pfOut !== stop) return; box.__pfOut = null; win.clearTimeout(t); anims.forEach(function (a) { a.cancel(); }); done(); };
    var stop = function () { win.clearTimeout(t); anims.forEach(function (a) { a.cancel(); }); };
    box.__pfOut = stop; anims[0].onfinish = fin; t = win.setTimeout(fin, 320);
  }
  function open(scrim, box, onBack, own) { // own = the caller animates itself (the menu)
    if (box.__pfOut) { box.__pfOut(); box.__pfOut = null; } // v52: a close still animating must not hide this new open
    if (!own) motion(scrim, box, false, null);
    stack.push({ box: box, onBack: onBack, back: false });
    try { win.history.scrollRestoration = 'manual'; win.history.pushState({ pfSheet: stack.length }, ''); } catch (e) { /* no history API: Back just leaves the page */ } // SF19: manual, or closing (Back) restores the locked page's scroll 0
  }
  function close(box, hide, scrim, own) {
    var i = -1;
    for (var k = stack.length - 1; k >= 0; k--) { if (stack[k].box === box) { i = k; break; } }
    if (i >= 0) {
      var entry = stack.splice(i, 1)[0];
      if (!entry.back && win.history.state && win.history.state.pfSheet) { skipPop = true; win.history.back(); }
    }
    if (own) { if (hide) hide(); } else motion(scrim, box, true, hide);
  }
  win.addEventListener('popstate', function () {
    if (skipPop) { skipPop = false; var y = win.pageYOffset; win.setTimeout(function () { if (lockDepth === 0) win.scrollTo(0, y); try { win.history.scrollRestoration = 'auto'; } catch (e) { /* old browser */ } }, 0); return; } // SF19: Chrome restores the pushed entry's scroll (0) after popstate; put it back, then page-to-page Back restores again
    var top = stack[stack.length - 1];
    if (top) { top.back = true; top.onBack(); }
  });
  doc.addEventListener('keydown', function (e) {
    var top = stack[stack.length - 1];
    if (e.key !== 'Tab' || !top) return;
    var items = Array.prototype.filter.call(top.box.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'),
      function (n) { return n.offsetWidth || n.offsetHeight || n.getClientRects().length; });
    if (!items.length) return;
    var first = items[0], last = items[items.length - 1];
    if (!top.box.contains(doc.activeElement)) { e.preventDefault(); first.focus(); }
    else if (e.shiftKey && doc.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && doc.activeElement === last) { e.preventDefault(); first.focus(); }
  });
  win.PratyangiSheet = { open: open, close: close };
})(window, document);

/* SF15 (d): the shared phone field: every input[type=tel] (signup, login, help, address, alternate mobile, profile).
   Digits only (a pasted +91 / 0 is dropped), at most 10, shown "98765 43210"; on leaving the field a number that is not 10 digits
   starting 6-9 gets the inline error under it. The server strips non-digits, so the space is harmless. */
(function (doc) {
  'use strict';
  var MSG = 'Enter a valid 10-digit mobile number';
  function digits(v) { var d = String(v || '').replace(/\D/g, ''); if (d.length > 10) d = d.replace(/^(91|0)/, ''); return d.slice(0, 10); }
  function errOf(input, make) {
    var box = input.parentElement, e = box.nextElementSibling;
    if (e && e.classList.contains('pf_phoneErr')) return e;
    if (!make) return null;
    e = doc.createElement('p'); e.className = 'pf_phoneErr'; e.id = (input.id || 'pf-phone') + '-err'; e.setAttribute('role', 'alert'); e.hidden = true;
    box.parentNode.insertBefore(e, box.nextSibling);
    return e;
  }
  function mark(input, bad) {
    // the sign-in pages and the address sheet already show this same message in their own error line
    if (input.closest('.neurva_control') || (input.form && input.name && input.form.querySelector('[data-pf-error="' + input.name + '"]'))) return;
    var e = errOf(input, bad);
    if (!e) return;
    e.hidden = !bad; e.textContent = bad ? MSG : '';
    if (bad) { input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', e.id); } else input.removeAttribute('aria-invalid');
  }
  function isTel(t) { return t && t.matches && t.matches('input[type=tel]'); }
  doc.addEventListener('input', function (ev) {
    var t = ev.target;
    if (!isTel(t)) return;
    var d = digits(t.value), v = d.length > 5 ? d.slice(0, 5) + ' ' + d.slice(5) : d;
    if (v !== t.value) t.value = v;
    if (/^[6-9]\d{9}$/.test(d)) mark(t, false);
  }, true); // capture: formatted before the page's own listeners read it
  doc.addEventListener('focusout', function (ev) {
    var t = ev.target;
    if (!isTel(t)) return;
    var d = digits(t.value);
    mark(t, d !== '' && !/^[6-9]\d{9}$/.test(d));
  });
})(document);

/* SF15: a photo that has loaded (or failed) stops its skeleton shimmer. */
(function (doc) {
  'use strict';
  function done(img) { if (img && img.tagName === 'IMG') img.classList.add('pf_imgDone'); }
  doc.addEventListener('load', function (e) { done(e.target); }, true);
  doc.addEventListener('error', function (e) { done(e.target); }, true);
  function sweep() { Array.prototype.forEach.call(doc.images, function (img) { if (img.complete) done(img); }); }
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', sweep); else sweep();
})(document);

/* EP3f (1) AI try-on with AI_TRYON_ENABLED off: every try-on button/card ([data-pf-trysoon]) opens one "launching soon" popup. A native modal
   <dialog>: Esc closes it, the page behind is inert (focus stays inside), focus goes back to the button on close.
   (2) Add to cart result (event pf:bag-added): phones (<768px) = bottom popup with "View cart" / "Continue shopping", desktop = top-right toast
   that hides after 3 s. Errors use the same element in the error style. ONE element, reused: fast clicks update it, never stack popups. */
(function (doc, win) {
  'use strict';
  if (win.__pfEp3f) return; win.__pfEp3f = true;

  var soon = null;
  doc.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('[data-pf-trysoon]') : null;
    if (!a) return;
    e.preventDefault();
    if (!soon) {
      soon = doc.createElement('dialog');
      soon.className = 'pf_soonDlg';
      soon.setAttribute('aria-labelledby', 'pf-soon-text');
      soon.innerHTML = '<p id="pf-soon-text">Virtual try-on is launching soon. Stay tuned!</p><button type="button" class="pf_soonClose">Close</button>';
      soon.querySelector('button').addEventListener('click', function () { soon.close(); });
      soon.addEventListener('click', function (ev) { if (ev.target === soon) soon.close(); }); // a tap on the dimmed backdrop
      soon.addEventListener('close', function () { if (soon.pfOpener && soon.pfOpener.focus) soon.pfOpener.focus(); });
      doc.body.appendChild(soon);
    }
    soon.pfOpener = a;
    if (!soon.open) { if (typeof soon.showModal === 'function') soon.showModal(); else soon.setAttribute('open', ''); }
    soon.querySelector('button').focus();
  });

  var box = null, timer = 0;
  function phone() { return !!(win.matchMedia && win.matchMedia('(max-width: 767px)').matches); }
  function hide() { if (box) box.hidden = true; }
  function build() {
    box = doc.createElement('div');
    box.className = 'pf_cartNote';
    box.setAttribute('role', 'status');
    box.setAttribute('aria-live', 'polite');
    box.hidden = true;
    box.innerHTML = '<p class="pf_cartNoteTitle"></p><p class="pf_cartNoteName"></p><div class="pf_cartNoteActions"><a class="pf_cartNoteView" href="/bag">View cart</a><button type="button" class="pf_cartNoteMore">Continue shopping</button></div>';
    box.querySelector('.pf_cartNoteMore').addEventListener('click', hide);
    doc.addEventListener('keydown', function (e) { if (e.key === 'Escape' && box && !box.hidden) hide(); });
    doc.body.appendChild(box);
  }
  doc.addEventListener('pf:bag-added', function (e) {
    var d = e.detail || {}, ok = d.ok !== false, small = phone();
    if (ok && 'vibrate' in navigator) navigator.vibrate(12); // CART-UX-1: haptic on a successful add (no vibrate on iPhone = nothing)
    if (!box) build();
    win.clearTimeout(timer);
    box.className = 'pf_cartNote' + (small ? ' pf_cartNotePhone' : '') + (ok ? '' : ' pf_cartNoteErr');
    box.querySelector('.pf_cartNoteTitle').textContent = ok ? 'Added to cart' : 'Could not add to cart';
    var line = ok ? (d.name || '') : (d.message || 'Please try again.'), name = box.querySelector('.pf_cartNoteName');
    name.textContent = line; name.hidden = line === '';
    box.querySelector('.pf_cartNoteView').hidden = !ok;
    box.querySelector('.pf_cartNoteMore').textContent = ok ? 'Continue shopping' : 'Close';
    box.hidden = false;
    if (!small) timer = win.setTimeout(hide, 3000);
  });
})(document, window);
