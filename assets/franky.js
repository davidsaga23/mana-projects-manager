/*
 * FRANKY — a show's shots played back to back, under an editing timeline.
 *
 * David, 2026-12-17: "a 'timeline' like in an editorial software where we can
 * see one shot after the other in chronological order ... The system will
 * 'create a playlist' and play one video after the other so we can see shots in
 * context".
 *
 * The playlist is in the page (#fkData, written by includes/franky_view.php from
 * franky_playlist()); this file asks the server for nothing but the films and
 * stills themselves, through attachment.php, which checks the show each time.
 *
 * HOW THE CUTS ARE MADE ALMOST SEAMLESS. Two <video> elements, A and B, stacked.
 * One plays; the other is already loading the NEXT shot's film. When the
 * playing one ends, the other is shown and started at once, and the old one is
 * handed the shot after that. A browser cannot promise a frame-perfect cut
 * between two files, but with the next one decoded and waiting the gap is
 * usually invisible.
 *
 * ⚠ SERVER LOAD (ten PHP processes on the host). At most two films stream at a
 * time: the one playing and the next one. The small pictures on the strip are
 * fetched only once their shot scrolls into view, two at a time, and only the
 * start of each film ("metadata"), never the whole of it.
 *
 * A STILL (a picture, not a film) holds for the shot's length; a shot with
 * nothing up yet is a grey card, "SH050, no version yet", for its planned
 * length. The length is frames ÷ fps from the Shots tab; a shot without a frame
 * count takes its film's own length, or three seconds.
 */
(function () {
  'use strict';

  var root = document.getElementById('fk');
  var dataEl = document.getElementById('fkData');
  if (!root || !dataEl) return;
  var data;
  try { data = JSON.parse(dataEl.textContent); } catch (e) { return; }
  var C = (data && data.clips) || [];
  if (!C.length) return;

  var stage = document.getElementById('fkStage');
  var vids = Array.prototype.slice.call(stage.querySelectorAll('.fk-vid'));
  var img = stage.querySelector('.fk-img');
  var gap = stage.querySelector('.fk-gap');
  var label = stage.querySelector('.fk-label');
  var wait = stage.querySelector('.fk-wait');
  var strip = document.getElementById('fkStrip');
  var track = document.getElementById('fkTrack');
  var head = track.querySelector('.fk-head');
  var timeEl = root.querySelector('.fk-time');
  var btn = {};
  root.querySelectorAll('[data-fk]').forEach(function (b) { btn[b.getAttribute('data-fk')] = b; });

  var DEFAULT_LEN = 3;            // seconds, for a still or a gap with no frame count
  var cur = 0;                    // which of the two <video>s is showing
  var i = 0;                      // which shot
  var playing = false;
  var holdT = 0;                  // how far into a still or a gap, in seconds
  var lastTs = 0;
  var raf = 0;
  var follow = true;              // keep the playhead in view on the strip
  var full = false;

  // Loop and sound are remembered in this browser, like the viewer's settings.
  var store = {
    get: function (k, d) { try { var v = window.localStorage.getItem('anima.franky.' + k); return v === null ? d : v === '1'; } catch (e) { return d; } },
    set: function (k, v) { try { window.localStorage.setItem('anima.franky.' + k, v ? '1' : '0'); } catch (e) { /* private window */ } }
  };
  var loop = store.get('loop', false);
  var muted = store.get('mute', false);

  // --- lengths and places --------------------------------------------------------

  C.forEach(function (c) { c.dur = null; c.broken = false; });

  function len(c) { return c.sec || c.dur || DEFAULT_LEN; }

  var total = 0;
  function measure() {
    total = 0;
    C.forEach(function (c) { c.start = total; total += len(c); });
  }

  function fmt(s) {
    s = Math.max(0, s);
    var m = Math.floor(s / 60);
    var r = s - m * 60;
    return (m < 10 ? '0' : '') + m + ':' + (r < 10 ? '0' : '') + r.toFixed(1);
  }

  // --- the strip -----------------------------------------------------------------

  var clipEls = [];
  C.forEach(function (c, k) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'fk-clip is-' + c.kind;
    b.setAttribute('data-i', String(k));
    var th = document.createElement('span');
    th.className = 'fk-thumb';
    if (c.kind === 'image') {
      var im = document.createElement('img');
      im.alt = '';
      im.loading = 'lazy';
      im.src = c.url;
      th.appendChild(im);
    }
    b.appendChild(th);
    var t = document.createElement('span');
    t.className = 'fk-clip-text';
    var code = document.createElement('strong');
    code.textContent = c.code;
    var sub = document.createElement('span');
    sub.textContent = c.kind === 'gap' ? 'no version yet' : c.label;
    t.appendChild(code);
    t.appendChild(sub);
    b.appendChild(t);
    b.title = c.code + (c.kind === 'gap' ? ', no version yet' : ' · ' + c.label)
            + (c.sec ? ' · ' + c.sec.toFixed(1) + ' s' : '');
    b.addEventListener('click', function () { follow = true; go(k, 0); });
    track.insertBefore(b, head);
    clipEls.push(b);
  });

  /** Widths in proportion to length; a very short shot is still wide enough to tap. */
  var MIN_W = 30;
  function layout() {
    measure();
    var room = Math.max(200, strip.clientWidth - 2);
    var pps = Math.max(room / total, 14);   // a long show scrolls rather than squashes
    var x = 0;
    C.forEach(function (c, k) {
      var w = Math.max(MIN_W, Math.round(len(c) * pps));
      c.x = x; c.w = w;
      clipEls[k].style.width = w + 'px';
      clipEls[k].classList.toggle('is-narrow', w < 90);
      x += w;
    });
    track.style.width = x + 'px';
    draw();
  }

  // The small pictures of the films, two at a time, as they scroll into view.
  var queue = [], busy = 0;
  function pump() {
    // Two at a time; one while the player is streaming its own two films.
    while (busy < (playing ? 1 : 2) && queue.length) {
      var k = queue.shift();
      busy++;
      thumb(k, function () { busy--; pump(); });
    }
  }
  // ⚠ A FILM LEFT IN THE PAGE CAN HOLD ITS DOWNLOAD OPEN, and with it one of the
  // host's ten PHP processes. So each small picture is taken from the film once:
  // the frame at 0.1 s is copied onto a canvas, and the film is let go at once.
  function thumb(k, done) {
    var c = C[k];
    var box = clipEls[k].querySelector('.fk-thumb');
    var v = document.createElement('video');
    var finished = false;
    var end = function () {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      try {
        if (v.readyState >= 2 && v.videoWidth) {
          var cv = document.createElement('canvas');
          cv.width = 192;
          cv.height = Math.max(1, Math.round(192 * v.videoHeight / v.videoWidth));
          cv.getContext('2d').drawImage(v, 0, 0, cv.width, cv.height);
          box.appendChild(cv);
        }
      } catch (e) { /* no picture: the clip keeps its plain box */ }
      v.removeAttribute('src');   // ends the download
      try { v.load(); } catch (e) { /* fine */ }
      done();
    };
    var timer = setTimeout(end, 15000);
    v.muted = true;
    v.preload = 'metadata';
    v.setAttribute('playsinline', '');
    v.addEventListener('loadedmetadata', function () {
      if (!c.sec && isFinite(v.duration) && v.duration > 0) { c.dur = v.duration; layout(); }
      try { v.currentTime = 0.1; } catch (e) { end(); }
    });
    v.addEventListener('seeked', end);
    v.addEventListener('error', end);
    v.src = c.url;
  }
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (en) {
        if (!en.isIntersecting) return;
        io.unobserve(en.target);
        queue.push(+en.target.getAttribute('data-i'));
      });
      pump();
    }, { root: strip, rootMargin: '0px 200px' });
    clipEls.forEach(function (b, k) { if (C[k].kind === 'video') io.observe(b); });
  }

  // --- the player ----------------------------------------------------------------

  function setSrc(v, url) {
    v.setAttribute('data-src', url);
    v.src = url;
  }
  function srcOf(v) { return v.getAttribute('data-src') || ''; }

  function seekTo(v, t) {
    var doit = function () { try { if (Math.abs(v.currentTime - t) > 0.04) v.currentTime = t; } catch (e) { /* not seekable yet */ } };
    if (v.readyState >= 1) doit();
    else v.addEventListener('loadedmetadata', doit, { once: true });
  }

  /** Start a film; a browser that refuses sound without a tap gets it muted instead. */
  function playV(v) {
    var p;
    try { p = v.play(); } catch (e) { return; }
    if (p && p.catch) {
      p.catch(function (err) {
        if (!err || err.name !== 'NotAllowedError') return;   // AbortError: a newer load took over
        if (!v.muted) {
          setMuted(true);
          v.play().catch(function () { setPlaying(false); });
        } else {
          setPlaying(false);
        }
      });
    }
  }

  /** Show shot k, at seconds `at` into it, playing or not as the player is. */
  function go(k, at) {
    i = Math.max(0, Math.min(C.length - 1, k));
    var c = C[i];
    holdT = at || 0;
    wait.hidden = true;
    img.hidden = true;
    gap.hidden = true;
    if (c.kind === 'video' && !c.broken) {
      var v = vids[cur], o = vids[1 - cur];
      // The other one already has this shot loaded (it was "next"): use it.
      if (srcOf(v) !== c.url && srcOf(o) === c.url) { cur = 1 - cur; v = vids[cur]; o = vids[1 - cur]; }
      v.preload = 'auto';
      if (srcOf(v) !== c.url) setSrc(v, c.url);
      seekTo(v, holdT);
      v.classList.add('is-on');
      o.classList.remove('is-on');
      o.pause();
      if (playing) playV(v);
    } else {
      vids.forEach(function (v) { v.pause(); v.classList.remove('is-on'); });
      if (c.kind === 'image' && !c.broken) {
        if (img.getAttribute('src') !== c.url) img.src = c.url;
        img.hidden = false;
      } else {
        gap.querySelector('span').textContent = c.code + ', '
          + (c.broken ? c.label + ' could not be played' : 'no version yet');
        gap.hidden = false;
      }
    }
    label.textContent = c.code + (c.kind === 'gap' ? ' · no version yet' : ' · ' + c.label);
    clipEls.forEach(function (b, k2) { b.classList.toggle('is-on', k2 === i); });
    // "Review this shot" opens this shot's version in the review viewer (review.php's handler).
    var ob = btn.open;
    if (ob) {
      var can = c.kind !== 'gap';
      ob.disabled = !can;
      ob.setAttribute('data-rq-open', can ? String(c.vid) : '');
      ob.setAttribute('data-step', can ? String(c.step) : '');
      ob.setAttribute('data-item', c.item);
      ob.setAttribute('data-spell', c.spell || '');
    }
    preloadNext();
    draw();
  }

  function nextIndex() {
    if (i + 1 < C.length) return i + 1;
    return loop ? 0 : -1;
  }

  /** Have the next shot ready: its film loading in the spare <video>, or its still fetched. */
  function preloadNext() {
    var n = nextIndex();
    if (n < 0 || n === i) return;
    var c = C[n];
    if (c.broken) return;
    if (c.kind === 'video') {
      var o = vids[1 - cur];
      if (srcOf(o) !== c.url) {
        o.pause();
        o.preload = 'auto';
        setSrc(o, c.url);
      } else {
        seekTo(o, 0);
      }
    } else if (c.kind === 'image') {
      var pre = new Image();
      pre.src = c.url;
    }
  }

  function advance() {
    var n = nextIndex();
    if (n < 0) {   // the end, not looping: stop on the last frame
      setPlaying(false);
      holdT = len(C[i]);
      draw();
      return;
    }
    go(n, 0);
  }

  // Where the playhead is within the current shot, 0 to 1.
  function frac() {
    var c = C[i];
    if (c.kind === 'video' && !c.broken) {
      var v = vids[cur];
      var d = isFinite(v.duration) && v.duration > 0 ? v.duration : len(c);
      return Math.min(1, (v.currentTime || 0) / d);
    }
    return Math.min(1, holdT / len(c));
  }

  function draw() {
    var c = C[i];
    if (c.x === undefined) return;
    var f = frac();
    var x = c.x + f * c.w;
    head.style.transform = 'translateX(' + x + 'px)';
    timeEl.textContent = (i + 1) + ' / ' + C.length + ' · ' + fmt(c.start + f * len(c)) + ' / ' + fmt(total);
    if (follow && (x < strip.scrollLeft + 10 || x > strip.scrollLeft + strip.clientWidth - 40)) {
      strip.scrollLeft = Math.max(0, x - strip.clientWidth * 0.3);
    }
  }

  function tick(ts) {
    raf = 0;
    if (!playing) return;
    // Real time passed, so a still holds its true length even when the browser
    // draws fewer frames; capped at a second, so a tab left in the background
    // does not jump several shots on its return.
    var dt = lastTs ? Math.min(1, (ts - lastTs) / 1000) : 0;
    lastTs = ts;
    var c = C[i];
    if (c.kind !== 'video' || c.broken) {
      holdT += dt;
      if (holdT >= len(c)) advance();
    }
    draw();
    if (playing && !raf) raf = requestAnimationFrame(tick);
  }

  function setPlaying(on) {
    playing = !!on;
    btn.play.textContent = playing ? '❚❚' : '▶';
    btn.play.setAttribute('aria-label', playing ? 'Pause' : 'Play');
    btn.play.title = playing ? 'Pause (space)' : 'Play (space)';
    root.classList.toggle('is-playing', playing);
    var c = C[i];
    if (playing) {
      follow = true;
      if (c.kind === 'video' && !c.broken) playV(vids[cur]);
      lastTs = 0;
      if (!raf) raf = requestAnimationFrame(tick);
    } else {
      vids[cur].pause();
      if (raf) { cancelAnimationFrame(raf); raf = 0; }
    }
  }

  function toggle() {
    if (!playing && nextIndex() < 0 && frac() >= 0.999) go(0, 0);   // at the very end: from the top
    setPlaying(!playing);
  }

  function prev() {
    follow = true;
    var t = C[i].kind === 'video' && !C[i].broken ? vids[cur].currentTime : holdT;
    if (t > 1.5 || i === 0) go(i, 0); else go(i - 1, 0);
  }
  function next() {
    follow = true;
    if (i + 1 < C.length) go(i + 1, 0);
    else if (loop) go(0, 0);
  }

  function setMuted(on) {
    muted = !!on;
    vids.forEach(function (v) { v.muted = muted; });
    btn.mute.textContent = muted ? '🔇' : '🔊';
    btn.mute.setAttribute('aria-pressed', muted ? 'true' : 'false');
    btn.mute.setAttribute('aria-label', muted ? 'Sound off' : 'Sound on');
    store.set('mute', muted);
  }
  function setLoop(on) {
    loop = !!on;
    btn.loop.classList.toggle('is-on', loop);
    btn.loop.setAttribute('aria-pressed', loop ? 'true' : 'false');
    store.set('loop', loop);
    preloadNext();
  }

  // The films' own events. Only the one showing may move the playlist on.
  vids.forEach(function (v) {
    v.muted = muted;
    v.addEventListener('ended', function () {
      if (v === vids[cur] && C[i].kind === 'video') advance();
    });
    v.addEventListener('waiting', function () { if (v === vids[cur] && playing) wait.hidden = false; });
    ['playing', 'canplay', 'seeked'].forEach(function (ev) {
      v.addEventListener(ev, function () { if (v === vids[cur]) { wait.hidden = true; draw(); } });
    });
    v.addEventListener('loadedmetadata', function () {
      var c = C[i];
      if (v === vids[cur] && c.kind === 'video' && !c.sec && isFinite(v.duration) && v.duration > 0 && c.dur !== v.duration) {
        c.dur = v.duration;
        layout();
      }
    });
    // A film that will not load (gone from the server, refused) becomes a card
    // of its length, so the sequence carries on. It may fail while it is only
    // the NEXT one, loading in the spare <video>: it is marked then, because
    // that element will not say so a second time when the shot comes up.
    v.addEventListener('error', function () {
      var url = srcOf(v);
      if (!url) return;
      v.setAttribute('data-src', '');
      C.forEach(function (c, k) {
        if (c.kind === 'video' && c.url === url && !c.broken) {
          c.broken = true;
          clipEls[k].classList.add('is-broken');
        }
      });
      if (v === vids[cur] && C[i].kind === 'video' && C[i].url === url) go(i, 0);
    });
  });
  img.addEventListener('error', function () {
    var c = C[i];
    if (c.kind !== 'image' || c.broken) return;
    c.broken = true;
    clipEls[i].classList.add('is-broken');
    go(i, holdT);
  });

  // --- full screen and turning the phone ------------------------------------------
  // The review viewer's way (PR #401, assets/review-viewer.js setFull()): the class
  // fk-full fills the window with the player on black, and where the browser allows
  // it the Fullscreen API removes its own bars too and, on a touch phone, holds it
  // sideways. iPhone Safari allows full screen only for a bare <video>, so there the
  // class is all there is.
  function fsEl() { return document.fullscreenElement || document.webkitFullscreenElement || null; }
  function isTouch() { return window.matchMedia && window.matchMedia('(pointer: coarse)').matches; }
  function setFull(on) {
    if (full === !!on) return;
    full = !!on;
    root.classList.toggle('fk-full', full);
    document.body.classList.toggle('fk-full-open', full);
    btn.full.classList.toggle('is-on', full);
    if (full) {
      var ask = root.requestFullscreen || root.webkitRequestFullscreen;
      if (ask) {
        try {
          var p = ask.call(root);
          var turn = function () {
            if (isTouch() && window.screen && screen.orientation && screen.orientation.lock) {
              screen.orientation.lock('landscape').catch(function () { /* not allowed here: fine */ });
            }
          };
          if (p && p.then) p.then(turn, function () { /* refused: the class still fills the window */ });
          else turn();
        } catch (e) { /* older browser: the class still fills the window */ }
      }
    } else {
      try { if (window.screen && screen.orientation && screen.orientation.unlock) screen.orientation.unlock(); } catch (e) { /* nothing locked */ }
      if (fsEl()) {
        var out = document.exitFullscreen || document.webkitExitFullscreen;
        if (out) { try { var q = out.call(document); if (q && q.catch) q.catch(function () {}); } catch (e) { /* fine */ } }
      }
    }
    setTimeout(layout, 60);
  }
  function onFs() { if (full && !fsEl()) setFull(false); }
  document.addEventListener('fullscreenchange', onFs);
  document.addEventListener('webkitfullscreenchange', onFs);

  // --- the buttons and the keys -------------------------------------------------------

  btn.play.addEventListener('click', toggle);
  btn.prev.addEventListener('click', prev);
  btn.next.addEventListener('click', next);
  btn.loop.addEventListener('click', function () { setLoop(!loop); });
  btn.mute.addEventListener('click', function () { setMuted(!muted); });
  btn.full.addEventListener('click', function () { setFull(!full); });
  // "Review this shot": stop here and leave full screen; review.php's own click
  // handler (it answers any [data-rq-open]) then opens the viewer over the page.
  if (btn.open) btn.open.addEventListener('click', function () {
    setPlaying(false);
    setFull(false);
  });
  // Clicking the picture plays or pauses, as in any player.
  stage.addEventListener('click', toggle);
  // Scrolling the strip by hand stops it following the playhead until the next play or jump.
  strip.addEventListener('wheel', function () { follow = false; }, { passive: true });
  strip.addEventListener('touchstart', function () { follow = false; }, { passive: true });

  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    // Not while typing, nor while the review viewer or the task panel is over the page.
    var t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
    if (document.body.classList.contains('rv-open')) return;
    var panel = document.getElementById('boardPanel');
    if (panel && !panel.hidden) return;
    var k = e.key;
    if (k === ' ' || k === 'k' || k === 'K') { if (t && t.tagName === 'BUTTON' && k === ' ') return; toggle(); }
    else if (k === 'ArrowLeft') prev();
    else if (k === 'ArrowRight') next();
    else if (k === 'l' || k === 'L') setLoop(!loop);
    else if (k === 'm' || k === 'M') setMuted(!muted);
    else if (k === 'f' || k === 'F') setFull(!full);
    else if (k === 'Escape' && full) setFull(false);
    else return;
    e.preventDefault();
  });

  var rt = 0;
  window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(layout, 120); });
  window.addEventListener('orientationchange', function () { setTimeout(layout, 250); setTimeout(layout, 700); });

  setMuted(muted);
  setLoop(loop);
  layout();
  go(0, 0);
}());
