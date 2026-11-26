/* QAZI CLUB CRM — small progressive-enhancement helpers (CSP: script-src 'self') */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  // Dismiss flash messages
  $$('.flash-x').forEach(function (b) { b.addEventListener('click', function () { b.parentNode.remove(); }); });

  // Mobile sidebar
  var tog = $('[data-toggle="side"]'), side = $('#side');
  if (tog && side) {
    tog.addEventListener('click', function (e) { e.stopPropagation(); side.classList.toggle('open'); });
    document.addEventListener('click', function (e) { if (side.classList.contains('open') && !side.contains(e.target)) side.classList.remove('open'); });
  }

  // Confirm dialogs on forms
  $$('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault(); });
  });

  // Auto-submit filters
  $$('[data-autosubmit]').forEach(function (el) { el.addEventListener('change', function () { el.form && el.form.submit(); }); });

  // Bulk selection
  var all = $('[data-checkall]'), count = $('[data-selcount]');
  var boxes = $$('input[name="ids[]"][form="bulk"]');
  function refresh() {
    var n = boxes.filter(function (b) { return b.checked; }).length;
    boxes.forEach(function (b) { var tr = b.closest('tr'); if (tr) tr.classList.toggle('sel', b.checked); });
    if (count) count.textContent = n ? n + ' selected' : '';
    if (all) all.checked = n > 0 && n === boxes.length;
  }
  if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); refresh(); });
  boxes.forEach(function (b) { b.addEventListener('change', refresh); b.addEventListener('click', function (e) { e.stopPropagation(); }); });
  var bulk = $('#bulk');
  if (bulk) {
    bulk.addEventListener('submit', function (e) {
      var n = boxes.filter(function (b) { return b.checked; }).length;
      var sel = bulk.querySelector('select[name="op"]');
      var opt = sel && sel.options[sel.selectedIndex];
      if (!n) { e.preventDefault(); window.alert('Select at least one lead first.'); return; }
      var msg = opt && opt.getAttribute('data-confirm');
      if (msg && !window.confirm(msg + ' (' + n + ' selected)')) e.preventDefault();
    });
  }

  // Whole-row click opens lead
  $$('table.leads tbody tr[data-href]').forEach(function (tr) {
    tr.addEventListener('click', function (e) {
      if (e.target.closest('a,button,input,label,select')) return;
      window.location.href = tr.getAttribute('data-href');
    });
  });

  // Copy buttons
  $$('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = b.getAttribute('data-copy');
      var done = function () { b.textContent = 'copied'; b.classList.add('done'); setTimeout(function () { b.textContent = 'copy'; b.classList.remove('done'); }, 1500); };
      if (navigator.clipboard) navigator.clipboard.writeText(v).then(done, function () {}); else done();
    });
  });

  // Quick follow-up chips
  $$('[data-fu]').forEach(function (c) {
    c.addEventListener('click', function () {
      var inp = c.closest('form').querySelector('input[name="follow_up_date"]');
      var d = parseInt(c.getAttribute('data-fu'), 10);
      if (!inp) return;
      if (!d) { inp.value = ''; return; }
      var t = new Date(); t.setDate(t.getDate() + d);
      inp.value = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0');
    });
  });

  // Log Call / WhatsApp / Email clicks on the lead timeline (fire-and-forget)
  var logForm = $('#contactlog');
  if (logForm) {
    $$('[data-log]').forEach(function (a) {
      a.addEventListener('click', function () {
        logForm.querySelector('input[name="kind"]').value = a.getAttribute('data-log');
        try {
          fetch('./', { method: 'POST', body: new FormData(logForm), credentials: 'same-origin', keepalive: true, redirect: 'manual' });
        } catch (e) { /* ignore */ }
      });
    });
  }
})();
