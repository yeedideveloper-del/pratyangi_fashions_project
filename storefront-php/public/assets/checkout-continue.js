/* SF36: /checkout Continue -> /checkout/review?address=<the chosen address>. No address chosen = the default one; none at all = the server sends you back here. */
(function (doc) {
  'use strict';
  var a = doc.querySelector('[data-pf-continue]');
  if (!a) return;
  function update() {
    var r = doc.querySelector('input[name="selected_address"]:checked');
    a.href = '/checkout/review' + (r ? '?address=' + encodeURIComponent(r.value) : '');
  }
  doc.addEventListener('change', update);
  doc.addEventListener('click', function () { setTimeout(update, 0); });
  update();
})(document);
