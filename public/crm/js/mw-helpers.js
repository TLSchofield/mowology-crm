/* Helpers page: copy the invitation link, ask before removing, and keep "needs" toggles honest (approving receipts needs receipts; quotes need clients). */
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (t && t.id === 'helper-copy') {
      var f = document.getElementById(t.getAttribute('data-target'));
      if (!f) return;
      f.select();
      var done = function () { if (window.mwToast) mwToast('Link copied'); };
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(f.value).then(done, function () { document.execCommand('copy'); done(); });
      else { document.execCommand('copy'); done(); }
    }
    var c = t && t.closest ? t.closest('[data-confirm]') : null;
    if (c && !window.confirm(c.getAttribute('data-confirm'))) e.preventDefault();
  });
  // One click sends once: the buttons go quiet as soon as a form is submitted.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || !form.querySelectorAll) return;
    setTimeout(function () { form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; }); }, 0);
  });
  document.addEventListener('change', function (e) {
    var box = e.target;
    if (!box || box.type !== 'checkbox' || !box.form) return;
    var needs = (box.getAttribute('data-needs') || '').split(' ').filter(Boolean);
    if (box.checked) {
      needs.forEach(function (n) { var b = box.form.querySelector('input[name="g_' + n + '"]'); if (b) b.checked = true; });
    } else {
      box.form.querySelectorAll('input[type=checkbox][data-needs]').forEach(function (other) {
        if ((other.getAttribute('data-needs') || '').split(' ').indexOf((box.name || '').replace('g_', '')) !== -1) other.checked = false;
      });
    }
  });
})();
