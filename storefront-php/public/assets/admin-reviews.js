/* REV-1: /admin/reviews. Sign in (admin key + name) and Approve / Reject; every call is a same-origin POST (the server checks the Origin). */
(function (win, doc) {
  'use strict';
  var note = doc.querySelector('[data-pf-note]');
  function say(t) { if (note) note.textContent = t || ''; }
  function post(url, body) {
    return win.fetch(url, { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, data: d || {} }; }); }, function () { return { ok: false, data: { message: 'Network problem. Try again.' } }; });
  }
  var form = doc.querySelector('[data-pf-admin-login]');
  if (form) form.addEventListener('submit', function (e) {
    e.preventDefault();
    post('/api/v1/admin/session', { key: form.querySelector('[data-pf-key]').value, name: form.querySelector('[data-pf-name]').value }).then(function (r) {
      if (r.ok) return win.location.reload();
      say(r.data.message || 'That key is not right.');
    });
  });
  doc.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-pf-act]') : null;
    if (!b) return;
    var li = b.closest('[data-pf-review]');
    var reason = li.querySelector('[data-pf-reason]');
    li.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
    post('/api/v1/admin/reviews/' + li.getAttribute('data-pf-review'), { action: b.getAttribute('data-pf-act'), reason: reason ? reason.value : '' }).then(function (r) {
      if (r.ok) { say(b.getAttribute('data-pf-act') === 'approve' ? 'Approved.' : 'Rejected.'); li.remove(); return; }
      li.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
      say(r.data.message || 'Could not save. Try again.');
    });
  });
})(window, document);
