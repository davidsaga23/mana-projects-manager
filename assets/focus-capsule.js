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
  // Pressing the link while already on My tasks with the hash set changes
  // nothing the browser would notice, so it is handled here.
  var back = cap.querySelector('.fcap-back');
  if (back) back.addEventListener('click', function (ev) {
    if (onMyTasks && location.hash === '#timer-running') { ev.preventDefault(); showRow(); }
  });
}());
