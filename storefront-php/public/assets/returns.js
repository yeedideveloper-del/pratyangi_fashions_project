// EP4f: the Request a return form (/account/orders/<no>/return). Sends JSON to the API; 201 = reload, the page then shows the return and next steps.
(function () {
  'use strict';
  var f = document.querySelector('[data-pf="return-form"]');
  if (!f) { return; }
  var out = f.querySelector('[data-pf="return-result"]');
  var FAILED = 'We could not send your return request. Please try again in a few minutes.';
  function say(t) { out.textContent = t; out.hidden = false; }
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var ids = Array.prototype.map.call(f.querySelectorAll('input[name=item]:checked'), function (i) { return parseInt(i.value, 10); });
    var reason = f.querySelector('input[name=reason]:checked');
    if (!ids.length) { say('Pick at least one item.'); return; }
    if (!reason) { say('Pick a reason.'); return; }
    if (!f.photos.checked) { say('Please tick the box to confirm you will send the photos on WhatsApp.'); return; }
    var btn = f.querySelector('button[type=submit]');
    btn.disabled = true;
    fetch('/api/v1/orders/' + encodeURIComponent(f.getAttribute('data-order')) + '/returns', {
      method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ itemIds: ids, reason: reason.value, note: f.note.value, photosOnWhatsapp: true })
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (j) {
        if (res.status === 201) { window.location.reload(); return; }
        btn.disabled = false;
        // the API only sends fixed customer texts below 500; never show a code or a server message otherwise
        say(res.status === 429 ? 'Too many return requests. Please try again in an hour.' : (res.status < 500 && res.status !== 401 && res.status !== 403 && j && typeof j.message === 'string' ? j.message : FAILED));
      });
    }).catch(function () { btn.disabled = false; say(FAILED); });
  });
}());
