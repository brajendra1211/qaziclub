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

  // ---------- first-party visit context (stays on this site; sent only with chat messages)
  function hex(n) { var a = new Uint8Array(n); (window.crypto || window.msCrypto).getRandomValues(a); return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }
  if (!store.vid) { store.vid = hex(16); store.first_seen = new Date().toISOString(); }
  var newVisit = false;
  try { if (!sessionStorage.getItem('qz_visit')) { sessionStorage.setItem('qz_visit', '1'); newVisit = true; } } catch (e) {}
  if (newVisit) {
    store.visits = (store.visits || 0) + 1;
    var ref = document.referrer || '';
    var ext = ref && ref.indexOf(location.host) === -1;
    store.ref = ext ? ref.slice(0, 300) : '';
    store.landing = (location.pathname + location.search).slice(0, 300);
    var utm = {};
    try {
      var sp = new URLSearchParams(location.search);
      ['source', 'medium', 'campaign', 'term', 'content'].forEach(function (k) { if (sp.get('utm_' + k)) utm[k] = sp.get('utm_' + k); });
      ['gclid', 'fbclid'].forEach(function (k) { if (sp.get(k)) utm[k] = sp.get(k).slice(0, 60); });
    } catch (e) {}
    store.utm = utm;
  }
  function trackPage() {
    var p = (location.pathname + location.search).slice(0, 200);
    store.trail = store.trail || [];
    var last = store.trail[store.trail.length - 1];
    if (!last || last.p !== p) { store.trail.push({ p: p, t: new Date().toISOString() }); if (store.trail.length > 30) store.trail = store.trail.slice(-30); save(); }
  }
  trackPage();
  ['pushState', 'replaceState'].forEach(function (fn) {
    var orig = history[fn];
    if (typeof orig !== 'function') return;
    history[fn] = function () { var r = orig.apply(this, arguments); setTimeout(trackPage, 0); return r; };
  });
  window.addEventListener('popstate', trackPage);
  save();
  function ctx() {
    var tz = ''; try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    return {
      vid: store.vid, visits: store.visits || 1, first_seen: store.first_seen || '', lang: navigator.language || '', tz: tz,
      screen: (screen.width || 0) + 'x' + (screen.height || 0), vp: (window.innerWidth || 0) + 'x' + (window.innerHeight || 0),
      ref: store.ref || '', landing: store.landing || '', utm: store.utm || {}, trail: (store.trail || []).slice(-15)
    };
  }
  function page() { return (location.pathname + location.search).slice(0, 200); }

  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function fmt(s) {
    return esc(s)
      .replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)])/g, '<a href="$1" target="_blank" rel="noopener">$1</a>')
      .replace(/\n/g, '<br>');
  }
  function event(type, value) {
    if (!store.token) return;
    try { fetch(API, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'event', token: store.token, type: type, value: value || '', page: page() }) }); } catch (e) {}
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
      '<link rel="stylesheet" href="/chat/widget.css?v=3">' +
      '<div class="qz">' +
      '  <div class="teaser" hidden><button class="teaser-x" aria-label="Dismiss">×</button><div class="teaser-txt"></div></div>' +
      '  <button class="launcher" aria-label="Chat with ' + esc(cfg.persona) + '"><span class="av">' + esc(initial) + '</span><span class="lbl">Chat with us</span><span class="dot" hidden></span></button>' +
      '  <section class="panel" role="dialog" aria-label="Chat with ' + esc(cfg.persona) + '" hidden>' +
      '    <header><span class="av">' + esc(initial) + '</span><div class="who"><b>' + esc(cfg.persona) + '</b><small class="status">Virtual assistant · replies instantly</small></div>' +
      '      <button class="close" aria-label="Close chat">×</button></header>' +
      '    <div class="log" role="log" aria-live="polite"></div>' +
      '    <div class="chips"></div>' +
      '    <form class="composer"><textarea rows="1" maxlength="1000" placeholder="Type your message…" aria-label="Message"></textarea><button type="submit" aria-label="Send">➤</button></form>' +
      '    <footer>AI assistant · chats are saved so our team can help you' + (cfg.whatsapp ? ' · <a href="' + esc(cfg.whatsapp) + '" target="_blank" rel="noopener">WhatsApp</a>' : '') + '</footer>' +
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
    function setMode(m, teamOnline) {
      mode = m || 'bot';
      statusEl.textContent = mode === 'human' ? (teamOnline ? 'Team member online · typing replies' : 'Team member will reply shortly') : 'Virtual assistant · replies instantly';
    }
    function renderChips() {
      chipsEl.innerHTML = '';
      if (store.token) return;
      (cfg.chips || []).forEach(function (c) {
        var b = document.createElement('button'); b.type = 'button'; b.textContent = c;
        b.addEventListener('click', function () { send(c, true); });
        chipsEl.appendChild(b);
      });
    }

    add('assistant', cfg.greeting || 'Hi! How can I help?');
    renderChips();

    function loadHistory() {
      if (!store.token) return;
      fetch(API + '?action=history&token=' + encodeURIComponent(store.token) + '&page=' + encodeURIComponent(page()), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          (j.messages || []).forEach(function (m) { add(m.role, m.text, m.name, m.id); });
          setMode(j.mode, j.team_online);
          if (!(j.messages || []).length) { delete store.token; delete store.lastId; save(); renderChips(); }
        }).catch(function () {});
    }

    function send(text, isChip) {
      text = (text || '').trim();
      if (!text || busy) return;
      busy = true;
      chipsEl.innerHTML = '';
      var mine = add('user', text);
      ta.value = ''; ta.style.height = '';
      if (mode !== 'human') typing(true);
      if (isChip) event('chip', text);
      fetch(API, {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'send', token: store.token || '', text: text, page: page(), ctx: ctx() })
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
          setMode(j.mode, j.team_online);
          if (!pollTimer) pollTimer = setInterval(poll, 4000);
        })
        .catch(function () { typing(false); add('note', 'Network problem. Please check your connection and try again.'); })
        .then(function () { busy = false; ta.focus(); });
    }

    function poll() {
      ticks++;
      if (!store.token) return;
      var open = !panel.hidden;
      if (!open && ticks % 5 !== 0) return;
      fetch(API + '?action=poll&token=' + encodeURIComponent(store.token) + '&after=' + (store.lastId || 0) + '&page=' + encodeURIComponent(page()), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          var fresh = 0;
          (j.messages || []).forEach(function (m) { if (m.role === 'user') { rendered[m.id] = true; return; } if (add(m.role, m.text, m.name, m.id)) fresh++; });
          if (fresh) typing(false);
          setMode(j.mode, j.team_online);
          if (fresh && panel.hidden) dot.hidden = false;
        }).catch(function () {});
    }

    function openPanel() {
      panel.hidden = false; teaser.hidden = true; dot.hidden = true; launcher.classList.add('hide');
      store.open = 1; save(); event('opened');
      setTimeout(function () { ta.focus(); }, 50);
      if (!pollTimer && store.token) pollTimer = setInterval(poll, 4000);
    }
    function closePanel() { panel.hidden = true; launcher.classList.remove('hide'); store.open = 0; save(); event('closed'); }

    launcher.addEventListener('click', openPanel);
    $('.close').addEventListener('click', closePanel);
    teaser.querySelector('.teaser-txt').addEventListener('click', openPanel);
    $('.teaser-x').addEventListener('click', function () { teaser.hidden = true; });
    form.addEventListener('submit', function (e) { e.preventDefault(); send(ta.value); });
    ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(ta.value); } });
    ta.addEventListener('input', function () { ta.style.height = ''; ta.style.height = Math.min(ta.scrollHeight, 110) + 'px'; });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) closePanel(); });

    // Public API for the site's contact bar ("Chat" button) — and hide our own launcher on phones when the bar is shown
    window.qzChat = { open: openPanel, close: closePanel };
    var qzBox = $('.qz');
    var syncBar = function () { qzBox.classList.toggle('with-bar', !!window.__qzBar); };
    syncBar();
    window.addEventListener('qz:bar', syncBar);

    loadHistory();
    if (store.token) pollTimer = setInterval(poll, 4000);
    if (store.open && window.innerWidth > 640) openPanel();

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
