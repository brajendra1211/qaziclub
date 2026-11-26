/* QAZI CLUB — website AI assistant widget. Vanilla JS, Shadow DOM (no clash with site styles). */
(function () {
  'use strict';
  if (window.__qzChat || /^\/crm(\/|$)/.test(location.pathname)) return;
  window.__qzChat = 1;

  var API = '/api/chat.php';
  var KEY = 'qz_chat_v1';
  var store = {};
  try { store = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { store = {}; }
  function save() { try { localStorage.setItem(KEY, JSON.stringify(store)); } catch (e) {} }

  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function fmt(s) {
    return esc(s)
      .replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)])/g, '<a href="$1" target="_blank" rel="noopener">$1</a>')
      .replace(/\n/g, '<br>');
  }

  fetch(API + '?action=config', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (cfg) { if (cfg && cfg.enabled) init(cfg); })
    .catch(function () {});

  function init(cfg) {
    var host = document.createElement('div');
    host.id = 'qz-chat-root';
    document.body.appendChild(host);
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    var initial = (cfg.persona || 'A').charAt(0).toUpperCase();

    root.innerHTML =
      '<link rel="stylesheet" href="/chat/widget.css?v=1">' +
      '<div class="qz">' +
      '  <div class="teaser" hidden><button class="teaser-x" aria-label="Dismiss">×</button><div class="teaser-txt"></div></div>' +
      '  <button class="launcher" aria-label="Chat with ' + esc(cfg.persona) + '"><span class="av">' + esc(initial) + '</span><span class="lbl">Chat with us</span><span class="dot" hidden></span></button>' +
      '  <section class="panel" role="dialog" aria-label="Chat with ' + esc(cfg.persona) + '" hidden>' +
      '    <header><span class="av">' + esc(initial) + '</span><div class="who"><b>' + esc(cfg.persona) + '</b><small class="status">Virtual assistant · replies instantly</small></div>' +
      '      <button class="close" aria-label="Close chat">×</button></header>' +
      '    <div class="log" role="log" aria-live="polite"></div>' +
      '    <div class="chips"></div>' +
      '    <form class="composer"><textarea rows="1" maxlength="1000" placeholder="Type your message…" aria-label="Message"></textarea><button type="submit" aria-label="Send">➤</button></form>' +
      '    <footer>AI assistant · bookings are confirmed by the Qazi Club team' + (cfg.whatsapp ? ' · <a href="' + esc(cfg.whatsapp) + '" target="_blank" rel="noopener">WhatsApp</a>' : '') + '</footer>' +
      '  </section>' +
      '</div>';

    var $ = function (s) { return root.querySelector(s); };
    var panel = $('.panel'), log = $('.log'), ta = $('textarea'), form = $('.composer'), chipsEl = $('.chips');
    var launcher = $('.launcher'), teaser = $('.teaser'), statusEl = $('.status'), dot = $('.dot');
    var rendered = {}, busy = false, mode = 'bot', pollTimer = null, ticks = 0;

    function add(role, text, name, id) {
      if (id && rendered[id]) return null;
      if (id) rendered[id] = true;
      var el = document.createElement('div');
      el.className = 'msg ' + role;
      el.innerHTML = (role === 'human' && name ? '<span class="nm">' + esc(name) + '</span>' : '') + '<div class="bub">' + fmt(text) + '</div>';
      log.appendChild(el);
      log.scrollTop = log.scrollHeight;
      if (id && id > (store.lastId || 0)) { store.lastId = id; save(); }
      return el;
    }
    function typing(on) {
      var t = $('.typing');
      if (on && !t) { t = document.createElement('div'); t.className = 'msg assistant typing'; t.innerHTML = '<div class="bub"><i></i><i></i><i></i></div>'; log.appendChild(t); log.scrollTop = log.scrollHeight; }
      if (!on && t) t.remove();
    }
    function setMode(m) {
      mode = m || 'bot';
      statusEl.textContent = mode === 'human' ? 'A team member is chatting with you' : 'Virtual assistant · replies instantly';
    }
    function renderChips() {
      chipsEl.innerHTML = '';
      if (store.token) return;
      (cfg.chips || []).forEach(function (c) {
        var b = document.createElement('button'); b.type = 'button'; b.textContent = c;
        b.addEventListener('click', function () { send(c); });
        chipsEl.appendChild(b);
      });
    }

    add('assistant', cfg.greeting || 'Hi! How can I help?');
    renderChips();

    function loadHistory() {
      if (!store.token) return;
      fetch(API + '?action=history&token=' + encodeURIComponent(store.token), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          (j.messages || []).forEach(function (m) { add(m.role, m.text, m.name, m.id); });
          setMode(j.mode);
          if (!(j.messages || []).length) { store = {}; save(); renderChips(); }
        }).catch(function () {});
    }

    function send(text) {
      text = (text || '').trim();
      if (!text || busy) return;
      busy = true;
      chipsEl.innerHTML = '';
      var mine = add('user', text);
      ta.value = ''; ta.style.height = '';
      if (mode !== 'human') typing(true);
      fetch(API, {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'send', token: store.token || '', text: text, page: location.pathname + location.search })
      })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          typing(false);
          var j = res.j || {};
          if (!res.ok) { add('note', j.error || 'Could not send. Please try again.'); return; }
          if (j.token) { store.token = j.token; save(); }
          (j.messages || []).forEach(function (m) {
            if (m.role === 'user' && mine && !mine.dataset.id) { mine.dataset.id = m.id; rendered[m.id] = true; if (m.id > (store.lastId || 0)) { store.lastId = m.id; save(); } return; }
            add(m.role, m.text, m.name, m.id);
          });
          setMode(j.mode);
          if (j.mode === 'human' && !(j.messages || []).some(function (m) { return m.role !== 'user'; })) {
            /* team member will reply; poll picks it up */
          }
        })
        .catch(function () { typing(false); add('note', 'Network problem. Please check your connection and try again.'); })
        .then(function () { busy = false; ta.focus(); });
    }

    function poll() {
      ticks++;
      if (!store.token) return;
      var open = !panel.hidden;
      if (!open && ticks % 5 !== 0) return;
      fetch(API + '?action=poll&token=' + encodeURIComponent(store.token) + '&after=' + (store.lastId || 0), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          var fresh = 0;
          (j.messages || []).forEach(function (m) { if (m.role !== 'user' && add(m.role, m.text, m.name, m.id)) fresh++; else if (m.role === 'user') { rendered[m.id] = true; } });
          setMode(j.mode);
          if (fresh && panel.hidden) dot.hidden = false;
        }).catch(function () {});
    }

    function openPanel() {
      panel.hidden = false; teaser.hidden = true; dot.hidden = true; launcher.classList.add('hide');
      store.open = 1; save();
      setTimeout(function () { ta.focus(); }, 50);
      if (!pollTimer) pollTimer = setInterval(poll, 4000);
    }
    function closePanel() { panel.hidden = true; launcher.classList.remove('hide'); store.open = 0; save(); }

    launcher.addEventListener('click', openPanel);
    $('.close').addEventListener('click', closePanel);
    teaser.querySelector('.teaser-txt').addEventListener('click', openPanel);
    $('.teaser-x').addEventListener('click', function () { teaser.hidden = true; });
    form.addEventListener('submit', function (e) { e.preventDefault(); send(ta.value); });
    ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(ta.value); } });
    ta.addEventListener('input', function () { ta.style.height = ''; ta.style.height = Math.min(ta.scrollHeight, 110) + 'px'; });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) closePanel(); });

    loadHistory();
    if (store.token) pollTimer = setInterval(poll, 4000);
    if (store.open && window.innerWidth > 640) openPanel();

    // gentle teaser once a day
    var today = new Date().toISOString().slice(0, 10);
    if (store.teased !== today && !store.open) {
      setTimeout(function () {
        if (!panel.hidden) return;
        teaser.querySelector('.teaser-txt').textContent = cfg.greeting || '';
        teaser.hidden = false; store.teased = today; save();
      }, 12000);
    }
  }
})();
