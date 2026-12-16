// The floating timer capsule (David, 2026-12-16: "once you hit focus time on
// any task, let's have a floating capsule you can move around where you can see
// how much time has passed, add the option to leave the clock running and
// include a button to take you back to my tasks"). Drawn by includes/header.php
// from includes/focus_capsule.php; this only brings it to life.
//
// ⚠ NO REQUESTS. The live server has 10 PHP processes and PR #312 (2026-12-16)
// cut background requests to fit them. This script never calls the server: it
// ticks from the seconds MySQL measured when the page was built, as a duration
// since load (a background tab throttles timers, and a counter would lose that
// time), exactly like the readout on My tasks. Stop is an ordinary form post.
//
// Cosmetic only. Without this script the capsule still shows the time as it was
// at page load, Stop still logs the right minutes (MySQL measures them on stop)
// and the My tasks link still works. It just does not tick, move or hide.
(function () {
  var cap = document.getElementById('focusCapsule');
  if (!cap) return;

  var KEY_POS = 'anima.focusCapsule.pos';   // per computer, as David asked
  var KEY_MIN = 'anima.focusCapsule.min';
  function load(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function save(k, v) { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) {} }

  // --- the clock ---------------------------------------------------------
  var t0 = Date.now();
  var baseElapsed = parseInt(cap.getAttribute('data-elapsed'), 10) || 0;
  var leftAttr = cap.getAttribute('data-left');
  var baseLeft = leftAttr === '' || leftAttr === null ? null : (parseInt(leftAttr, 10) || 0);
  var phase = cap.getAttribute('data-phase') || '';
  var onMyTasks = cap.getAttribute('data-mytasks') === '1';
  var elEl = cap.querySelector('.fcap-elapsed');
  var leftEl = cap.querySelector('.fcap-left');
  var subEl = cap.querySelector('.fcap-sub');
  // A pomodoro phase has an end. Past it the server logs the block's 25 minutes
  // and no more (pomodoro_settle), so the capsule stops counting there too
  // rather than showing time that will never be logged.
  var phaseLen = baseLeft === null ? null : baseElapsed + baseLeft;
  var due = false;

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function fmt(s) {
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
    return h > 0 ? h + ':' + pad(m) + ':' + pad(s % 60) : m + ':' + pad(s % 60);
  }
  function tick() {
    var on = Math.floor((Date.now() - t0) / 1000);
    var el = baseElapsed + on;
    if (phaseLen !== null) el = Math.min(el, phaseLen);
    if (elEl) elEl.textContent = fmt(el);
    if (baseLeft !== null) {
      var left = Math.max(0, baseLeft - on);
      if (leftEl) leftEl.textContent = fmt(left);
      if (left === 0 && !due) phaseOver();
    }
  }

  // The end of a focus block or a break. On My tasks that page's own script
  // chimes and reloads, so the server logs the block there. Anywhere else the
  // capsule says so and leaves the page alone: reloading somebody's board under
  // them could throw away what they were typing, and the next page they open
  // logs the block anyway (the header settles it).
  function phaseOver() {
    due = true;
    cap.classList.add('fcap-due');
    if (onMyTasks) return;
    var text = phase === 'focus'
      ? 'Focus block done. It is logged as soon as you open another page. Take a break.'
      : 'Break over. Start the next focus block on My tasks.';
    if (subEl) subEl.textContent = phase === 'focus' ? 'Focus done · break time' : 'Break over';
    try {
      if ('Notification' in window && Notification.permission === 'granted') {
        // The same tag My tasks uses, so a second open tab replaces this one
        // instead of stacking two alerts for one block.
        var n = new Notification('Anima · My tasks', { body: text, tag: 'anima-pomodoro' });
        n.onclick = function () { window.focus(); n.close(); };
      }
    } catch (e) { /* some browsers only notify from a service worker */ }
  }

  // A break that was already over when this page was built: say so quietly.
  // Alerting here would ping again on every page somebody opens after it.
  if (baseLeft === 0) {
    due = true;
    cap.classList.add('fcap-due');
    if (subEl && phase !== 'focus') subEl.textContent = 'Break over';
  }
  tick();
  setInterval(tick, 1000);

  // --- hide / show ("leave the clock running") ---------------------------
  function setMin(on) {
    cap.classList.toggle('fcap-min', on);
    save(KEY_MIN, on ? '1' : null);
    clamp();
  }
  if (load(KEY_MIN) === '1') cap.classList.add('fcap-min');
  Array.prototype.forEach.call(cap.querySelectorAll('[data-fcap-toggle]'), function (b) {
    b.addEventListener('click', function () { setMin(!cap.classList.contains('fcap-min')); });
  });

  // --- position -----------------------------------------------------------
  // Kept as the top-left corner in pixels, and pulled back inside the window
  // whenever the window is smaller than where it was left (a laptop that was on
  // a big screen yesterday, or a phone turned sideways).
  var M = 8;
  function place(x, y) {
    var w = cap.offsetWidth, h = cap.offsetHeight;
    var maxX = Math.max(M, window.innerWidth - w - M);
    var maxY = Math.max(M, window.innerHeight - h - M);
    x = Math.min(Math.max(M, x), maxX);
    y = Math.min(Math.max(M, y), maxY);
    cap.style.left = x + 'px';
    cap.style.top = y + 'px';
    cap.style.bottom = 'auto';
    cap.style.right = 'auto';
    return { x: x, y: y };
  }
  function clamp() {
    // Never moved: the stylesheet's bottom-left corner already fits.
    if (!cap.style.top) return;
    var r = cap.getBoundingClientRect();
    place(r.left, r.top);
  }
  var saved = null;
  try { saved = JSON.parse(load(KEY_POS) || 'null'); } catch (e) { saved = null; }
  if (saved && typeof saved.x === 'number' && typeof saved.y === 'number') place(saved.x, saved.y);
  window.addEventListener('resize', clamp);

  // --- dragging (mouse, pen and finger alike) -----------------------------
  // On the text, which is the capsule's widest part. A press that does not move
  // is a tap: on the hidden tab it opens the capsule again.
  var grip = cap.querySelector('[data-fcap-grip]');
  var drag = null;
  if (grip && window.PointerEvent) {
    grip.addEventListener('pointerdown', function (ev) {
      if (ev.button !== undefined && ev.button !== 0) return;
      var r = cap.getBoundingClientRect();
      drag = { id: ev.pointerId, sx: ev.clientX, sy: ev.clientY, ox: r.left, oy: r.top, moved: false };
      try { grip.setPointerCapture(ev.pointerId); } catch (e) {}
    });
    grip.addEventListener('pointermove', function (ev) {
      if (!drag || ev.pointerId !== drag.id) return;
      var dx = ev.clientX - drag.sx, dy = ev.clientY - drag.sy;
      // A few pixels of slack, so a slightly shaky tap is still a tap.
      if (!drag.moved && Math.abs(dx) + Math.abs(dy) < 5) return;
      drag.moved = true;
      cap.classList.add('fcap-dragging');
      place(drag.ox + dx, drag.oy + dy);
      ev.preventDefault();
    });
    function end(ev) {
      if (!drag || ev.pointerId !== drag.id) return;
      var was = drag;
      drag = null;
      cap.classList.remove('fcap-dragging');
      if (was.moved) {
        var r = cap.getBoundingClientRect();
        save(KEY_POS, JSON.stringify({ x: Math.round(r.left), y: Math.round(r.top) }));
      } else if (ev.type === 'pointerup' && cap.classList.contains('fcap-min')) {
        setMin(false);
      }
    }
    grip.addEventListener('pointerup', end);
    grip.addEventListener('pointercancel', end);
  }

  // --- "Back to My tasks", at the row ---------------------------------------
  // The link is mytasks.php#timer-running. No element carries that id, so the
  // browser does not jump anywhere by itself; on My tasks this finds the row
  // whose timer is running and brings it into view with a brief outline.
  function showRow() {
    if (!onMyTasks || location.hash !== '#timer-running') return;
    var mark = document.querySelector('.timer-elapsed[data-since], .timer-countdown[data-left], .timer-btn.running');
    var row = mark && mark.closest ? mark.closest('tr') : null;
    if (!row) return;
    row.scrollIntoView({ block: 'center' });
    row.classList.add('fcap-here');
    setTimeout(function () { row.classList.add('fcap-here-fade'); }, 50);
    setTimeout(function () { row.classList.remove('fcap-here', 'fcap-here-fade'); }, 4500);
  }
  // After the page's own place-keeping (keepplace.js) has had its turn.
  window.addEventListener('load', function () { setTimeout(showRow, 60); });
  window.addEventListener('hashchange', showRow);
  // --- "My tasks": the open tasks, over this page ----------------------------
  // David, 2026-12-16, on the live capsule: "when you hit my tasks let's display
  // a pop up listing all the open tasks". So the button no longer leaves the
  // page: it opens a list of this person's open cards and production tasks,
  // with the one being timed marked, a ▶ Focus on every other row, and a link
  // to My tasks itself at the bottom.
  //
  // ⚠ ONE REQUEST PER PRESS, NEVER BEFORE. focus_tasks.php is asked only when
  // the button is pressed, and nothing refreshes it while it is open: the live
  // server has 10 PHP processes (PR #312) and a list nobody opened costs none.
  //
  // ⚠ EVERY VALUE GOES IN AS TEXT (textContent / setAttribute), never as HTML,
  // so a card titled "<script>" is shown as those characters. Links are only
  // followed when they are one of Anima's own pages.
  //
  // ▶ Focus is an ordinary form to My tasks' own timer handler, the path the
  // Focus button on the row uses, with its ownership check: there is still one
  // way to start a clock. `back` brings the page back to where it was pressed.
  var pop = null, popBody = null, popNow = null, loading = false;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }
  function hidden(name, value) {
    var i = document.createElement('input');
    i.type = 'hidden'; i.name = name; i.value = String(value);
    return i;
  }
  // Only Anima's own pages, relative ("spell.php?…", "ticket.php?id=3").
  function safeLink(h) { return /^[a-z0-9_\-]+\.php(\?[^\s]*)?$/i.test(String(h || '')) ? String(h) : ''; }

  function buildPop() {
    pop = el('dialog', 'fcap-pop');
    pop.setAttribute('aria-labelledby', 'fcapPopTitle');
    var head = el('div', 'fcap-pop-head');
    var h = el('h3', '', 'Your open tasks'); h.id = 'fcapPopTitle';
    var x = el('button', 'fcap-pop-x', '×');
    x.type = 'button'; x.setAttribute('aria-label', 'Close'); x.title = 'Close (Esc)';
    x.addEventListener('click', function () { pop.close(); });
    head.appendChild(h); head.appendChild(x);
    popNow = el('div', 'fcap-pop-now');
    popBody = el('div', 'fcap-pop-body');
    var foot = el('div', 'fcap-pop-foot');
    var go = el('a', '', 'Go to My tasks →');
    go.href = 'mytasks.php#timer-running';
    foot.appendChild(go);
    pop.appendChild(head); pop.appendChild(popNow); pop.appendChild(popBody); pop.appendChild(foot);
    // A click on the dimmed backdrop lands on the <dialog> itself (its padding is
    // 0 and the content fills it), so that is "a click outside". Esc is the
    // browser's own.
    pop.addEventListener('click', function (ev) { if (ev.target === pop) pop.close(); });
    document.body.appendChild(pop);
  }

  function row(t, timing) {
    var li = el('li', 'fcap-pop-row' + (t.key === timing ? ' is-timed' : ''));
    var main = el('div', 'fcap-pop-main');
    var link = safeLink(t.link);
    var title = el(link ? 'a' : 'span', 'fcap-pop-title', t.title || '(untitled)');
    if (link) { title.href = link; title.title = t.title || ''; }
    main.appendChild(title);
    var meta = el('span', 'fcap-pop-meta');
    if (t.ref) meta.appendChild(el('span', 'fcap-pop-ref', t.ref + ' · '));
    meta.appendChild(document.createTextNode(t.show || ''));
    main.appendChild(meta);
    li.appendChild(main);
    li.appendChild(el('span', 'fcap-pop-due' + (t.late ? ' is-late' : ''), t.due || '—'));
    if (t.key === timing) {
      li.appendChild(el('span', 'fcap-pop-tag', '● Timing'));
    } else {
      var f = el('form');
      f.method = 'post'; f.action = 'mytasks.php';
      f.appendChild(hidden('timer', 'start'));
      f.appendChild(hidden(t.kind === 'progress' ? 'progress_id' : 'ticket_id', t.id));
      f.appendChild(hidden('project_id', t.pid));
      f.appendChild(hidden('back', location.pathname + location.search));
      var b = el('button', 'fcap-pop-go', '▶ Focus');
      b.type = 'submit';
      b.title = 'Switch the timer to this. The one running now is stopped and logged first.';
      f.appendChild(b);
      li.appendChild(f);
    }
    return li;
  }

  function draw(data) {
    popBody.textContent = '';
    if (!data || !data.ok) {
      popBody.appendChild(el('p', 'fcap-pop-msg', (data && data.error) || 'Your tasks could not be loaded just now.'));
      return;
    }
    var timing = data.timing || '';
    var groups = [['ticket', 'Tasks / Tickets'], ['progress', 'Production tasks']];
    var any = false;
    groups.forEach(function (g) {
      var list = (data.tasks || []).filter(function (t) { return t.kind === g[0]; });
      if (!list.length) return;
      any = true;
      popBody.appendChild(el('p', 'fcap-pop-sec', g[1] + ' (' + list.length + ')'));
      var ul = el('ul', 'fcap-pop-list');
      list.forEach(function (t) { ul.appendChild(row(t, timing)); });
      popBody.appendChild(ul);
    });
    if (!any) popBody.appendChild(el('p', 'fcap-pop-msg', 'Nothing open is assigned to you right now.'));
  }

  function openPop() {
    if (!pop) buildPop();
    var what = cap.querySelector('.fcap-what');
    popNow.textContent = '';
    popNow.appendChild(document.createTextNode('Timing now: '));
    popNow.appendChild(el('strong', '', what ? what.textContent : ''));
    popBody.textContent = '';
    popBody.appendChild(el('p', 'fcap-pop-msg', 'Loading your tasks…'));
    pop.showModal();
    if (loading) return;
    loading = true;
    fetch('focus_tasks.php', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(draw, function () { draw({ ok: false, error: 'Your tasks could not be loaded just now. Try again, or open My tasks.' }); })
      .then(function () { loading = false; }, function () { loading = false; });
  }

  var back = cap.querySelector('.fcap-back');
  if (back && window.HTMLDialogElement && window.fetch && document.createElement('dialog').showModal) {
    back.addEventListener('click', function (ev) {
      // A new tab or window (Ctrl/Cmd/middle click) still opens My tasks itself.
      if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) return;
      ev.preventDefault();
      openPop();
    });
  }
}());
