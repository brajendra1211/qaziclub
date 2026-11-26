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

  // Segmented switch (WhatsApp: Message / Template)
  $$('[data-seg]').forEach(function (seg) {
    var btns = $$('[data-seg-show]', seg);
    btns.forEach(function (b) {
      b.addEventListener('click', function () {
        btns.forEach(function (x) {
          x.classList.toggle('active', x === b);
          var el = document.getElementById(x.getAttribute('data-seg-show'));
          if (el) el.classList.toggle('hidden', x !== b);
        });
      });
    });
  });

  // Quick reply → fill the message box
  $$('select[data-fill]').forEach(function (s) {
    s.addEventListener('change', function () {
      var t = $(s.getAttribute('data-fill'));
      if (t && s.value) { t.value = s.value; t.focus(); }
    });
  });

  // Template preview
  $$('select[data-tpl-preview]').forEach(function (s) {
    var box = $(s.getAttribute('data-tpl-preview'));
    var show = function () { var o = s.options[s.selectedIndex]; if (box) box.textContent = o ? (o.getAttribute('data-body') || '') : ''; };
    s.addEventListener('change', show); show();
  });

  // Print / save quotation as PDF
  $$('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });

  // Pipeline board: drag & drop + dropdown move
  var csrfEl = document.getElementById('board-csrf');
  if (csrfEl) {
    var moveLead = function (id, status, card, fromCol) {
      var fd = new FormData();
      fd.append('csrf', csrfEl.value); fd.append('do', 'board_move'); fd.append('id', id); fd.append('status', status); fd.append('ajax', '1');
      return fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) throw new Error(j.msg || 'Could not move');
          if (j.msg) window.alert(j.msg);
          recount();
        })
        .catch(function (e) { if (fromCol && card) fromCol.appendChild(card); recount(); window.alert(e.message || 'Move failed'); });
    };
    var recount = function () {
      $$('.kcol').forEach(function (c) { var n = $('[data-count]', c); if (n) n.textContent = $$('.kcard', c).length; });
    };
    var dragged = null, origin = null;
    $$('.kcard').forEach(function (card) {
      card.addEventListener('dragstart', function (e) { dragged = card; origin = card.parentNode; card.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', card.getAttribute('data-id')); });
      card.addEventListener('dragend', function () { card.classList.remove('dragging'); });
    });
    $$('.kcol').forEach(function (col) {
      var drop = $('.kdrop', col);
      col.addEventListener('dragover', function (e) { e.preventDefault(); col.classList.add('over'); });
      col.addEventListener('dragleave', function () { col.classList.remove('over'); });
      col.addEventListener('drop', function (e) {
        e.preventDefault(); col.classList.remove('over');
        if (!dragged || dragged.parentNode === drop) return;
        drop.insertBefore(dragged, drop.firstChild);
        var sel = $('.kmove', dragged); if (sel) sel.value = col.getAttribute('data-status');
        moveLead(dragged.getAttribute('data-id'), col.getAttribute('data-status'), dragged, origin);
      });
    });
    $$('.kmove').forEach(function (sel) {
      sel.addEventListener('change', function () {
        var card = sel.closest('.kcard'), from = card.parentNode;
        var target = $('.kcol[data-status="' + sel.value + '"] .kdrop');
        if (target) target.insertBefore(card, target.firstChild); else card.remove();
        moveLead(sel.getAttribute('data-id'), sel.value, card, from);
      });
    });
  }

  // Live chat transcript: keep scrolled to the newest message and refresh while idle
  $$(".chat-log").forEach(function (lg) {
    lg.scrollTop = lg.scrollHeight;
    var sec = parseInt(lg.getAttribute("data-autorefresh") || "0", 10);
    if (sec > 0) {
      setInterval(function () {
        var ta = document.querySelector(".chat-reply textarea");
        var busy = ta && (ta.value.trim() !== "" || document.activeElement === ta);
        var openTeach = document.querySelector(".teach[open]");
        if (!busy && !openTeach && !document.hidden) window.location.reload();
      }, sec * 1000);
    }
  });

  // ---------- Desktop alerts (Live chats)
  var canNotify = 'Notification' in window;
  function notify(title, body, href) {
    if (!canNotify || Notification.permission !== 'granted' || localStorage.getItem('qz_notify') !== '1') return;
    try { var n = new Notification(title, { body: body }); n.onclick = function () { window.focus(); if (href) location.href = href; }; } catch (e) {}
  }
  $$('[data-notify]').forEach(function (b) {
    var paint = function () { b.textContent = (canNotify && Notification.permission === 'granted' && localStorage.getItem('qz_notify') === '1') ? '🔔 Alerts on' : '🔕 Enable desktop alerts'; };
    paint();
    b.addEventListener('click', function () {
      if (!canNotify) { window.alert('This browser does not support desktop alerts.'); return; }
      if (localStorage.getItem('qz_notify') === '1' && Notification.permission === 'granted') { localStorage.setItem('qz_notify', '0'); paint(); return; }
      Notification.requestPermission().then(function (p) { localStorage.setItem('qz_notify', p === 'granted' ? '1' : '0'); paint(); });
    });
  });

  // ---------- Live chats list: refresh while idle, title count, alert on new waiting chats
  $$('[data-list-refresh]').forEach(function (el) {
    var n = parseInt(el.getAttribute('data-inbox') || '0', 10);
    var prev = parseInt(sessionStorage.getItem('qz_inbox') || '0', 10);
    if (n > prev) notify('Website chat needs the team', n + ' chat(s) waiting', location.href);
    sessionStorage.setItem('qz_inbox', String(n));
    if (n > 0) document.title = '(' + n + ') ' + document.title;
    var sec = parseInt(el.getAttribute('data-list-refresh'), 10) || 15;
    setInterval(function () { if (!document.querySelector('input:focus, textarea:focus, select:focus')) location.reload(); }, sec * 1000);
  });

  // ---------- Open chat: live feed, AJAX replies, reply drafts, take-back countdown
  var live = document.getElementById('live-log');
  if (live) {
    var feed = live.getAttribute('data-live');
    var replyForm = document.getElementById('reply-form');
    var replyText = document.getElementById('reply-text');
    var waitBar = document.getElementById('wait-bar');
    var onlineEl = document.querySelector('[data-online]');
    var baseTitle = document.title;
    var lastSeenMsg = parseInt(live.getAttribute('data-last') || '0', 10);
    live.scrollTop = live.scrollHeight;
    var pulling = false;
    var pull = function () {
      if (pulling) return;
      pulling = true;
      fetch(feed + (feed.indexOf('?') > -1 ? '&' : '?') + 'json=1&after=' + live.getAttribute('data-last'), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.html) {
            var nearBottom = live.scrollHeight - live.scrollTop - live.clientHeight < 120;
            live.insertAdjacentHTML('beforeend', j.html);
            live.setAttribute('data-last', j.last);
            if (nearBottom) live.scrollTop = live.scrollHeight;
            if (/cb-user/.test(j.html)) {
              if (document.hidden) { document.title = '💬 New message · ' + baseTitle; notify('New message from the visitor', 'Open the chat to reply', location.href); }
            }
            lastSeenMsg = j.last;
          }
          if (onlineEl) onlineEl.textContent = j.online ? '● online' : 'offline';
          if (waitBar) {
            if (j.mode === 'human' && j.wait >= 0 && j.takeback > 0) { waitBar.hidden = false; waitBar.textContent = '⏱ Visitor is waiting — the AI will answer in ' + j.wait + 's unless you reply.'; }
            else if (j.mode === 'human' && j.wait >= 0) { waitBar.hidden = false; waitBar.textContent = '⏱ Visitor is waiting for your reply.'; }
            else waitBar.hidden = true;
          }
        })
        .catch(function () {})
        .then(function () { pulling = false; });
    };
    setInterval(pull, 3000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { document.title = baseTitle; pull(); } });

    if (replyForm) {
      replyForm.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!replyText.value.trim()) return;
        var fd = new FormData(replyForm);
        fd.append('ajax', '1');
        var btn = replyForm.querySelector('button.btn-gold');
        if (btn) btn.disabled = true;
        fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) { if (j.ok) { replyText.value = ''; pull(); } else window.alert(j.error || 'Could not send'); })
          .catch(function () { window.alert('Network error — reply not sent.'); })
          .then(function () { if (btn) btn.disabled = false; replyText.focus(); });
      });
      replyText.addEventListener('keydown', function (e) { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); replyForm.requestSubmit ? replyForm.requestSubmit() : replyForm.dispatchEvent(new Event('submit')); } });
    }
    $$('[data-suggest]').forEach(function (b) {
      var st = document.querySelector('[data-suggest-status]');
      b.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('csrf', replyForm.querySelector('input[name="csrf"]').value);
        fd.append('do', 'chat_suggest'); fd.append('id', b.getAttribute('data-suggest')); fd.append('ajax', '1');
        b.disabled = true; if (st) st.textContent = 'Drafting…';
        fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) { if (j.ok && j.text) { replyText.value = j.text; replyText.focus(); if (st) st.textContent = 'Draft ready — edit and send'; } else if (st) st.textContent = j.error || 'Could not draft'; })
          .catch(function () { if (st) st.textContent = 'Network error'; })
          .then(function () { b.disabled = false; });
      });
    });
  }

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
