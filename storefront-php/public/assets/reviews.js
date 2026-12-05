/* SF32 (REVIEWS_ENABLED): the real review form and delete. The stars, tabs and the delete dialog are demo.js (shared with the preview). */
(function (win) {
  'use strict';
  if (win.__pfReviews) return; win.__pfReviews = true;
  var doc = win.document;
  function call(method, url, body) {
    return fetch(url, { method: method, credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, data: d }; }); },
        function () { return { ok: false, data: { message: 'No connection. Please try again.' } }; });
  }

  var form = doc.querySelector('[data-pf="review-form"]');
  if (form) {
    var err = form.querySelector('[data-pf="rv-error"]');
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var on = form.querySelector('[data-star][aria-checked="true"]');
      var stars = on ? Number(on.getAttribute('data-star')) : 0;
      if (!stars) { err.textContent = 'Choose 1 to 5 stars.'; return; }
      var btn = form.querySelector('button[type="submit"]');
      btn.disabled = true;
      call('POST', '/api/v1/reviews', { orderItemId: Number(form.getAttribute('data-item')), stars: stars, text: form.querySelector('[data-pf="rv-text"]').value })
        .then(function (r) {
          btn.disabled = false;
          if (r.ok) { win.location.href = '/account/reviews'; return; }
          err.textContent = (r.data && r.data.message) || 'We could not save your review. Please try again.';
        });
    });
  }

  doc.addEventListener('click', function (e) {
    var del = e.target.closest ? e.target.closest('[data-pf="review-delete"]') : null;
    if (!del) return;
    e.preventDefault();
    del.disabled = true;
    call('DELETE', '/api/v1/reviews/' + encodeURIComponent(del.getAttribute('data-id'))).then(function (r) {
      if (r.ok) { win.location.reload(); return; }
      del.disabled = false;
      var d = del.closest('dialog'); if (d) d.close();
    });
  });
})(window);
