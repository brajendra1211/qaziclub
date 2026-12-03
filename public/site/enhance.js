/* QAZI CLUB — site enhancements: mobile contact bar (Book · Call · WhatsApp · Chat · Email),
   booking popup for every "Book" link/button, desktop Book button. Vanilla JS + Shadow DOM. */
(function () {
  'use strict';
  if (window.__qzSite || /^\/crm(\/|$)/.test(location.pathname)) return;
  window.__qzSite = 1;

  var CAT_MAP = {
    'brand collab': 'Brand Collaborations & Endorsements', 'brand': 'Brand Collaborations & Endorsements',
    'clubs & superlounges': 'Clubs & Superlounges', 'clubs': 'Clubs & Superlounges', 'college fest': 'College Fest',
    'corporate': 'Corporate Events', 'live concerts': 'Live Concerts & Live Shows', 'meet qazi': 'Meet Qazi in Person',
    'wedding': 'Royal Milestones & VIP', 'royal': 'Royal Milestones & VIP'
  };
  var ICON = {
    book: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 2v2H5a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2V2h-2v2H9V2H7Zm12 8H5v9h14v-9ZM5 8h14V6H5v2Zm2 4h4v4H7v-4Z"/></svg>',
    call: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1L6.6 10.8Z"/></svg>',
    wa: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2Zm4.5-6.1c-.25-.12-1.47-.72-1.7-.8-.23-.09-.4-.13-.56.12-.17.25-.65.8-.8.97-.14.17-.3.19-.54.06a6.7 6.7 0 0 1-3.3-2.9c-.25-.43.25-.4.71-1.33.08-.17.04-.31-.02-.43l-.76-1.83c-.2-.48-.4-.41-.56-.42h-.48a.9.9 0 0 0-.66.31 2.8 2.8 0 0 0-.87 2.08 4.9 4.9 0 0 0 1.02 2.58 11.1 11.1 0 0 0 4.26 3.77c1.6.69 2.22.75 3.02.63.49-.07 1.47-.6 1.68-1.18.2-.58.2-1.08.14-1.18-.06-.1-.23-.17-.48-.29Z"/></svg>',
    chat: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H8l-5 4V5a2 2 0 0 1 2-2Zm3 6v2h2V9H7Zm4 0v2h2V9h-2Zm4 0v2h2V9h-2Z"/></svg>',
    mail: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Zm9 7.3L4 7.2V17h16V7.2l-8 5.1ZM4.5 7l7.5 4.8L19.5 7h-15Z"/></svg>',
    close: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.4 5 12 10.6 17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6 10.6 12 5 6.4 6.4 5Z"/></svg>',
    tick: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9.5 16.2-4.2-4.2-1.4 1.4 5.6 5.6 11-11-1.4-1.4-9.6 9.6Z"/></svg>'
  };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function mapCat(raw) {
    if (!raw) return '';
    var k = String(raw).toLowerCase().trim();
    return CAT_MAP[k] || (cfg.categories || []).filter(function (c) { return c.toLowerCase().indexOf(k) === 0; })[0] || '';
  }
  var cfg = null, root = null, modal = null, lastFocus = null;

  fetch('/api/site.php?action=config', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (c) { cfg = c || {}; init(); })
    .catch(function () { cfg = { bar: true, popup: true, desktop_book: true, categories: [] }; init(); });

  // "Developed by Urgent IT Solution" under the footer copyright. The footer is React-rendered
  // (and on some pages client-only), so re-add the line whenever React re-renders it.
  function footerCredit() {
    var busy = false;
    function add() {
      busy = false;
      var f = document.querySelector('footer');
      if (!f || /Urgent IT Solution/.test(f.textContent)) return;
      var ps = f.querySelectorAll('p'), anchor = null;
      for (var i = 0; i < ps.length; i++) if (/rights reserved|Artist Management/i.test(ps[i].textContent)) anchor = ps[i];
      var p = document.createElement('p');
      p.setAttribute('data-qz-credit', '');
      p.style.cssText = 'font-size:11px;color:#9C9487;padding-top:4px;margin:0;text-align:center';
      p.innerHTML = 'Developed by <span style="font-weight:600;color:#B68938">Urgent IT Solution</span>';
      if (anchor) anchor.parentNode.insertBefore(p, anchor.nextSibling); else f.appendChild(p);
    }
    add();
    if (window.MutationObserver) new MutationObserver(function () {
      if (!busy) { busy = true; setTimeout(add, 150); }
    }).observe(document.body, { childList: true, subtree: true });
  }

  function init() {
    // page-level styles: room for the bar, scroll lock for the popup, no sideways scrolling on phones
    var st = document.createElement('style');
    st.id = 'qz-site-style';
    st.textContent = 'html.qz-has-bar body{padding-bottom:calc(68px + env(safe-area-inset-bottom))!important}'
      + '@media (min-width:769px){html.qz-has-bar body{padding-bottom:0!important}}'
      // top contact strip: push the site's fixed header and the page down by the strip height
      + 'html.qz-has-strip{--qz-strip:32px;--qz-strip-live:32px}'
      + '@media (min-width:769px){html.qz-has-strip{--qz-strip:36px;--qz-strip-live:36px}}'
      + 'html.qz-has-strip.qz-strip-away{--qz-strip-live:0px}'
      + 'html.qz-has-strip body{padding-top:var(--qz-strip)!important}'
      + 'html.qz-has-strip header.fixed{top:var(--qz-strip-live)!important;transition:top .28s cubic-bezier(.2,.8,.2,1),background-color .3s,box-shadow .3s!important}'
      // desktop: give the footer room so the floating Quick Booking / Chat buttons never cover the copyright lines
      + '@media (min-width:769px){html.qz-site footer{padding-bottom:88px!important}}'
      + 'html.qz-lock,html.qz-lock body{overflow:hidden!important}'
      + 'html,body{overflow-x:clip}img,video,iframe{max-width:100%}';
    document.head.appendChild(st);
    document.documentElement.classList.add('qz-site');
    footerCredit();
    var host = document.createElement('div');
    host.id = 'qz-site-root';
    document.body.appendChild(host);
    root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    root.innerHTML = '<link rel="stylesheet" href="/site/enhance.css?v=10"><div class="qs"></div>';
    var wrap = root.querySelector('.qs');

    // ---------- top contact strip (phone · email; desktop adds tagline + WhatsApp). Desktop: always shown. Mobile: hides on scroll down.
    var strip = null;
    if (cfg.topbar && (cfg.tel || cfg.email)) {
      strip = document.createElement('div');
      strip.className = 'strip';
      strip.setAttribute('role', 'region');
      strip.setAttribute('aria-label', 'Booking contact');
      strip.innerHTML = '<div class="sin">'
        + '<span class="lead">Bookings</span>'
        + (cfg.tel ? '<a href="tel:' + esc(cfg.tel) + '">' + ICON.call + '<span>' + esc(cfg.tel_display || cfg.tel) + '</span></a>' : '')
        + (cfg.email ? '<a href="mailto:' + esc(cfg.email) + '?subject=' + encodeURIComponent('Booking inquiry — Qazi Touqeer') + '">' + ICON.mail + '<span>' + esc(cfg.email) + '</span></a>' : '')
        + '<span class="sp"></span><span class="tag">Direct artist management · No brokers</span>'
        + (cfg.whatsapp ? '<a class="wa" href="' + esc(cfg.whatsapp) + '" target="_blank" rel="noopener">' + ICON.wa + '<span>WhatsApp</span></a>' : '')
        + '</div>';
      wrap.appendChild(strip);
      document.documentElement.classList.add('qz-has-strip');
    }

    // ---------- mobile contact bar
    var bar = null;
    if (cfg.bar) {
      // order: Call · WhatsApp · [Book Now] · Chat · Email — Book always in the middle
      var items = [];
      if (cfg.tel) items.push('<a class="it" href="tel:' + esc(cfg.tel) + '" data-ev="call">' + ICON.call + '<span>Call</span></a>');
      if (cfg.whatsapp) items.push('<a class="it wa" href="' + esc(cfg.whatsapp) + '" target="_blank" rel="noopener" data-ev="whatsapp">' + ICON.wa + '<span>WhatsApp</span></a>');
      items.push('<button type="button" class="it" data-chat>' + ICON.chat + '<span>Chat</span></button>');
      if (cfg.email) items.push('<a class="it" href="mailto:' + esc(cfg.email) + '?subject=' + encodeURIComponent('Booking inquiry — Qazi Touqeer') + '" data-ev="email">' + ICON.mail + '<span>Email</span></a>');
      items.splice(Math.floor(items.length / 2), 0, '<button type="button" class="it book" data-book><span>Quick Booking</span></button>');
      bar = document.createElement('nav');
      bar.className = 'bar';
      bar.setAttribute('aria-label', 'Quick contact');
      bar.innerHTML = items.join('');
      wrap.appendChild(bar);
      document.documentElement.classList.add('qz-has-bar');
      window.__qzBar = true;
      try { window.dispatchEvent(new Event('qz:bar')); } catch (e) {}
    }

    // ---------- one scroll handler: scrolling down hides the bottom bar (and, on phones, the top strip);
    // scrolling up, the top of the page and the end of the page bring them back. Desktop keeps the strip.
    if (bar || strip) {
      var mobile = window.matchMedia('(max-width:768px)');
      var setAway = function (away) {
        if (bar) bar.classList.toggle('away', away);
        if (strip) {
          var hideStrip = away && mobile.matches;
          strip.classList.toggle('away', hideStrip);
          document.documentElement.classList.toggle('qz-strip-away', hideStrip);
        }
      };
      var lastY = window.scrollY, ticking = false;
      window.addEventListener('scroll', function () {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(function () {
          var y = window.scrollY, dy = y - lastY;
          var nearEnd = window.innerHeight + y >= document.documentElement.scrollHeight - 80;
          if (y < 120 || nearEnd || dy < -6) setAway(false);
          else if (dy > 6) setAway(true);
          lastY = y;
          ticking = false;
        });
      }, { passive: true });
      var onMq = function () { if (!mobile.matches) setAway(bar ? bar.classList.contains('away') : false); };
      if (mobile.addEventListener) mobile.addEventListener('change', onMq);
    }
    // ---------- desktop floating Book button
    if (cfg.popup && cfg.desktop_book && !/^\/book-me(\/|$)/.test(location.pathname)) {
      var fab = document.createElement('button');
      fab.type = 'button'; fab.className = 'fab'; fab.setAttribute('data-book', '');
      fab.innerHTML = '<span>Quick Booking</span>';
      wrap.appendChild(fab);
    }

    wrap.addEventListener('click', function (e) {
      var b = e.target.closest('[data-book]');
      if (b) { e.preventDefault(); openBooking(''); return; }
      var c = e.target.closest('[data-chat]');
      if (c) {
        e.preventDefault();
        if (window.qzChat && window.qzChat.open) window.qzChat.open();
        else if (cfg.whatsapp) window.open(cfg.whatsapp, '_blank', 'noopener');
        else openBooking('');
      }
    });

    // ---------- intercept every "Book" link / button on the site → popup
    if (cfg.popup) {
      document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var el = e.target.closest && e.target.closest('a[href], button, [data-qz-book]');
        if (!el || el.closest('#qz-site-root, #qz-chat-root')) return;
        var cat = '';
        if (el.hasAttribute('data-qz-book')) { cat = el.getAttribute('data-qz-book'); }
        else if (el.tagName === 'A') {
          var u; try { u = new URL(el.getAttribute('href'), location.href); } catch (x) { return; }
          if (u.origin !== location.origin || !/^\/book-me\/?$/.test(u.pathname)) return;
          if (/^\/book-me(\/|$)/.test(location.pathname)) return; // the full booking page keeps its own form
          cat = u.searchParams.get('cat') || '';
        } else {
          var t = (el.textContent || '').trim().toLowerCase();
          if (!/^(book( now| an event| me| qazi)?|get (a )?quote|enquire now|inquire now)$/.test(t) || el.closest('form')) return;
        }
        e.preventDefault();
        openBooking(mapCat(cat));
      }, true);
    }
    if (/[?&]book=1\b/.test(location.search)) openBooking(mapCat(new URLSearchParams(location.search).get('cat') || ''));
    window.qzBook = { open: openBooking };
  }

  // ---------- booking popup
  function buildModal() {
    var cats = (cfg.categories || []).map(function (c) { return '<option>' + esc(c) + '</option>'; }).join('');
    var m = document.createElement('div');
    m.className = 'ov';
    m.hidden = true;
    m.innerHTML =
      '<div class="dlg" role="dialog" aria-modal="true" aria-labelledby="qsb-title">' +
      '  <header><div><h2 id="qsb-title">Quick Booking</h2><p>Qazi Touqeer · direct artist management · reply on WhatsApp</p></div><button type="button" class="x" data-close aria-label="Close">' + ICON.close + '</button></header>' +
      '  <form novalidate>' +
      '    <div class="cgroup"><div class="clabel">Select event type <b>*</b></div>' +
      '    <div class="chips" role="radiogroup" aria-label="Event type" aria-required="true"></div></div>' +
      '    <label class="catlbl">Event type<select name="category" required><option value="">Choose…</option>' + cats + '</select></label>' +
      '    <div class="row"><label>Event date<input type="date" name="event_date" min="' + today() + '"></label><label>City / venue<input name="city" autocomplete="address-level2" placeholder="e.g. Jaipur"></label></div>' +
      '    <div class="row"><label>Audience<select name="expected_guests"><option value="">Select</option><option>Under 300</option><option>300 – 1,000</option><option>1,000 – 5,000</option><option>5,000+</option></select></label><label>Organisation<input name="org_name" autocomplete="organization" placeholder="College / company / family"></label></div>' +
      '    <label><span>Your name <b class="req">*</b></span><input name="name" required autocomplete="name" placeholder="Full name"></label>' +
      '    <div class="row"><label><span>WhatsApp / phone <b class="req">*</b></span><input name="phone" type="tel" required inputmode="tel" autocomplete="tel" placeholder="98XXXXXXXX"></label><label>Email (optional)<input name="email" type="email" autocomplete="email" placeholder="you@email.com"></label></div>' +
      '    <label>Anything else? (optional)<textarea name="message" rows="2" placeholder="Slot, duration, special requests…"></textarea></label>' +
      '    <label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>' +
      '    <p class="err" role="alert" hidden></p>' +
      '    <button type="submit" class="go"><span>Send booking request</span></button>' +
      '    <p class="fine">We reply within a few hours. Your details are used only to respond to this booking.</p>' +
      '  </form>' +
      '  <div class="done" hidden><div class="ok">' + ICON.tick + '</div><h3>Request received!</h3><p>Our team will contact you on WhatsApp / phone shortly with availability and a tailored quote.</p><div class="acts"></div></div>' +
      '</div>';
    root.querySelector('.qs').appendChild(m);
    var chips = m.querySelector('.chips'), sel = m.querySelector('select[name="category"]');
    ['Live Concerts & Live Shows', 'College Fest', 'Royal Milestones & VIP', 'Corporate Events', 'Brand Collaborations & Endorsements', 'Clubs & Superlounges', 'Meet Qazi in Person'].forEach(function (c) {
      if ((cfg.categories || []).indexOf(c) === -1) return;
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'chip'; b.textContent = c.replace(' & Endorsements', '').replace(' & Live Shows', '').replace('Royal Milestones & VIP', 'Wedding / Sangeet').replace('Meet Qazi in Person', 'Meet Qazi');
      b.setAttribute('data-v', c);
      b.addEventListener('click', function () { sel.value = c; syncChips(); clearBad(chips); });
      chips.appendChild(b);
    });
    // chips replace the dropdown (shorter form); the select stays as the value holder
    if (chips.children.length) m.querySelector('.catlbl').hidden = true; else chips.hidden = true;
    function syncChips() { Array.prototype.forEach.call(chips.children, function (b) { b.classList.toggle('on', b.getAttribute('data-v') === sel.value); }); }
    sel.addEventListener('change', syncChips);
    m.syncChips = syncChips;
    m.addEventListener('click', function (e) { if (e.target === m || e.target.closest('[data-close]')) closeBooking(); });
    m.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { closeBooking(); return; }
      if (e.key === 'Tab') {
        var f = m.querySelectorAll('button, input:not([tabindex="-1"]), select, textarea, a[href]');
        var vis = Array.prototype.filter.call(f, function (x) { return x.offsetParent !== null; });
        if (!vis.length) return;
        var first = vis[0], last = vis[vis.length - 1], act = root.activeElement;
        if (e.shiftKey && act === first) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && act === last) { e.preventDefault(); first.focus(); }
      }
    });
    var form = m.querySelector('form');
    form.addEventListener('submit', submit);
    // typing in / changing a field clears its red error
    form.addEventListener('input', function (e) { if (e.target.classList && e.target.classList.contains('bad')) clearBad(e.target); });
    form.addEventListener('change', function (e) { if (e.target.classList && e.target.classList.contains('bad')) clearBad(e.target); });
    return m;
  }

  // ---------- inline field errors: red outline + message right under the field, scroll to the first one
  function markBad(el, msg) {
    el.classList.remove('shake'); void el.offsetWidth; el.classList.add('bad', 'shake');
    el.setAttribute('aria-invalid', 'true');
    var holder = el.classList.contains('chips') ? el.parentNode : el.parentNode;
    var fe = holder.querySelector('.fe');
    if (!fe) { fe = document.createElement('div'); fe.className = 'fe'; fe.setAttribute('role', 'alert'); holder.appendChild(fe); }
    fe.textContent = msg;
  }
  function clearBad(el) {
    el.classList.remove('bad', 'shake');
    el.removeAttribute('aria-invalid');
    var fe = el.parentNode && el.parentNode.querySelector('.fe');
    if (fe) fe.remove();
  }

  function openBooking(cat) {
    if (!cfg) return;
    if (!modal) modal = buildModal();
    var form = modal.querySelector('form'), done = modal.querySelector('.done');
    form.hidden = false; done.hidden = true;
    var fld = function (n) { return form.elements.namedItem(n); };
    if (cat) { fld('category').value = cat; }
    modal.syncChips();
    lastFocus = document.activeElement;
    modal.hidden = false;
    document.documentElement.classList.add('qz-lock');
    setTimeout(function () { var first = cat ? fld('name') : modal.querySelector('.chip'); (first || fld('name')).focus(); }, 30);
    track('open_booking', cat);
  }
  function closeBooking() {
    if (!modal) return;
    modal.hidden = true;
    document.documentElement.classList.remove('qz-lock');
    if (lastFocus && lastFocus.focus) try { lastFocus.focus(); } catch (e) {}
  }

  function submit(e) {
    e.preventDefault();
    var f = e.target, err = f.querySelector('.err'), btn = f.querySelector('.go');
    var v = function (n) { var x = f.elements.namedItem(n); return (x && x.value || '').trim(); };
    var digits = v('phone').replace(/\D/g, '');
    var el = function (n) { return f.elements.namedItem(n); };
    var chipsBox = f.querySelector('.chips');
    var bad = [];
    // check every field, mark all problems in red, scroll to the first one
    if (!v('category')) bad.push([chipsBox.hidden ? el('category') : chipsBox, '👆 Please select the type of event']);
    if (v('event_date') && v('event_date') < today()) bad.push([el('event_date'), 'This date is in the past']);
    if (v('name').length < 2) bad.push([el('name'), 'Please enter your name']);
    if (!(digits.length === 10 && /^[6-9]/.test(digits)) && !(v('phone').charAt(0) === '+' && digits.length >= 8 && digits.length <= 15) && !(digits.length === 12 && digits.indexOf('91') === 0)) {
      bad.push([el('phone'), digits.length ? 'Enter a valid 10-digit mobile number' : 'Please enter your WhatsApp / phone number']);
    }
    if (v('email') && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v('email'))) bad.push([el('email'), 'Please check the email address']);
    err.hidden = true;
    if (bad.length) {
      bad.forEach(function (b) { markBad(b[0], b[1]); });
      var first = bad[0][0];
      try { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (x) { first.scrollIntoView(); }
      setTimeout(function () { var t = first.classList.contains('chips') ? first.querySelector('.chip') : first; if (t && t.focus) t.focus({ preventScroll: true }); }, 350);
      return;
    }
    btn.disabled = true; btn.querySelector('span').textContent = 'Sending…';
    var payload = {
      source: 'Booking Popup: ' + v('category'), category: v('category'), name: v('name'), phone: v('phone'), email: v('email'),
      city: v('city'), event_date: v('event_date'), expected_guests: v('expected_guests'), org_name: v('org_name'),
      message: v('message') + (location.pathname !== '/' ? '\n\n(Sent from ' + location.pathname + ')' : ''), website: v('website'), budget: 'INR'
    };
    fetch('/api/inquiry.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (res) {
        if (!res.ok || !res.j || !res.j.success) { err.textContent = (res.j && res.j.error) || 'Could not send. Please try again.'; err.hidden = false; return; }
        f.reset(); modal.syncChips();
        f.hidden = true;
        var done = modal.querySelector('.done'), acts = done.querySelector('.acts');
        acts.innerHTML = (cfg.whatsapp ? '<a class="btn wa" href="' + esc(cfg.whatsapp) + '" target="_blank" rel="noopener">' + ICON.wa + 'WhatsApp us now</a>' : '') +
          (cfg.chat ? '<button type="button" class="btn" data-chat-now>' + ICON.chat + 'Chat with us</button>' : '') +
          '<button type="button" class="btn ghost" data-close>Close</button>';
        var cn = acts.querySelector('[data-chat-now]');
        if (cn) cn.addEventListener('click', function () { closeBooking(); if (window.qzChat) window.qzChat.open(); });
        done.hidden = false;
        track('booking_sent', payload.category);
      })
      .catch(function () { err.textContent = 'Network problem — please try again.'; err.hidden = false; })
      .then(function () { btn.disabled = false; btn.querySelector('span').textContent = 'Send booking request'; });
  }

  function track(name, value) {
    try { if (window.gtag) window.gtag('event', name, { event_category: 'booking', event_label: value || '' }); } catch (e) {}
  }
})();
