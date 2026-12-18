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
  // THE OVERLAY over the picture (David, 2026-12-17: "can we add as an overlay the
  // Shot, the frame counter, status and last status change date?"): the shot and
  // its version, the frame within the shot, and the task's status with the date
  // it last changed (franky_statuses()). The ⓘ button or the I key hides it.
  var label = stage.querySelector('.fk-label');
  var ovShot = label.querySelector('.fk-ov-shot');
  var ovFrame = label.querySelector('.fk-ov-frame');
  var ovStatus = label.querySelector('.fk-ov-status');
  var wait = stage.querySelector('.fk-wait');
  var strip = document.getElementById('fkStrip');
  var track = document.getElementById('fkTrack');
  var head = track.querySelector('.fk-head');
  var timeEl = root.querySelector('.fk-time');
  var seqEl = timeEl.querySelector('.fk-time-seq');
  var shotEl = timeEl.querySelector('.fk-time-shot');
  var btn = {};
  root.querySelectorAll('[data-fk]').forEach(function (b) { btn[b.getAttribute('data-fk')] = b; });

  var DEFAULT_LEN = 3;            // seconds, for a still or a gap with no frame count
  var FPS = Math.max(1, +data.fps || 24);   // the show's frame rate, for stepping a frame at a time
  var seekTarget = null;          // where the film was last sent, while it is still getting there
  var scrub = null;               // a drag on the strip in progress
  var cur = 0;                    // which of the two <video>s is showing
  var i = 0;                      // which shot
  var playing = false;
  var holdT = 0;                  // how far into a still or a gap, in seconds
  var tail = false;               // past the end of a film shorter than its shot: the grey card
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
  var info = store.get('info', true);
  var muted = store.get('mute', false);

  // --- lengths and places --------------------------------------------------------

  C.forEach(function (c) { c.dur = null; c.broken = false; });

  function len(c) { return c.sec || c.dur || DEFAULT_LEN; }

  var total = 0;
  function measure() {
    total = 0;
    C.forEach(function (c) { c.start = total; total += len(c); });
  }

  /**
   * Editorial timecode, HH:MM:SS:FF, for a count of whole frames at the show's
   * fps (David, 2026-12-17: "a division for time code and frame count per shot").
   */
  function tc(frames) {
    frames = Math.max(0, Math.floor(frames));
    var ff = frames % FPS, secs = Math.floor(frames / FPS);
    var p2 = function (n) { return (n < 10 ? '0' : '') + n; };
    return p2(Math.floor(secs / 3600)) + ':' + p2(Math.floor(secs / 60) % 60) + ':' + p2(secs % 60) + ':'
         + (FPS > 99 ? String(ff) : p2(ff));
  }
  function num(n) { try { return n.toLocaleString('en-US'); } catch (e) { return String(n); } }
  /** A shot's planned length in frames, as the strip draws it. */
  function planFrames(c) { return Math.max(1, Math.round(len(c) * FPS)); }

  // --- films that do not match the breakdown ----------------------------------
  //
  // David, 2026-12-18: "The video should play the whole frame duration and for
  // those frames missing we just add the same background when there's no media,
  // and for the longer ones we only reproduce the frame count on the shot
  // breakdown ... we only need to flag the ones coming short, I suggest we do a
  // thick frame around the clip in the timeline". So the BREAKDOWN sets every
  // shot's length: a long film is cut at the shot's last frame, a short one is
  // followed by the grey card for the frames it lacks. Each clip says how far off
  // it is (−6f, +12f), and a short one gets the thick frame. A long one only gets
  // the number: uploads longer than the breakdown are refused now (board_version.php),
  // and the fix for a shot that needs more is to lengthen it on the Shots tab.
  //
  // The film's own length is read when its small picture is taken, or when it
  // plays, whichever comes first: no extra downloads.

  /** Film k turned out to be `d` seconds long: note it, and flag it on its clip. */
  function noteFilm(k, d) {
    var c = C[k];
    if (!c || c.kind !== 'video' || !isFinite(d) || d <= 0 || c.film === d) return;
    c.film = d;
    if (!c.sec) return;   // no frame count on the breakdown: nothing to measure against
    var diff = Math.round(d * FPS) - Math.round(c.sec * FPS);
    c.diff = diff;
    var b = clipEls[k];
    if (!b) return;
    var old = b.querySelector('.fk-len');
    if (old) old.remove();
    b.classList.toggle('is-short', diff < 0);
    b.classList.toggle('is-long', diff > 0);
    if (!b.getAttribute('data-title')) b.setAttribute('data-title', b.title);
    b.title = b.getAttribute('data-title');
    if (diff !== 0) {
      var tag = document.createElement('span');
      tag.className = 'fk-len';
      tag.textContent = (diff > 0 ? '+' : '−') + Math.abs(diff) + 'f';
      b.appendChild(tag);
      b.title += ' · the film is ' + Math.round(d * FPS) + ' frames, the breakdown ' + Math.round(c.sec * FPS)
        + (diff < 0 ? ' (' + (-diff) + ' short)' : ' (' + diff + ' long, cut to the breakdown)');
    }
    if (k === i) draw();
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
    // A BAR IN THE STATUS'S COLOUR on each clip (David, 2026-12-17: "I still don't
    // see the colored bars per status in the timeline"), so the state of the whole
    // sequence reads at a glance. The colour is the show's own, from the Statuses
    // screen; a status with none gets grey, a shot with no status no bar.
    if (c.status) {
      var bar = document.createElement('span');
      bar.className = 'fk-status';
      if (/^#[0-9a-f]{3,8}$/i.test(c.status.color || '')) bar.style.background = c.status.color;
      b.appendChild(bar);
    }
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
            + (c.sec ? ' · ' + c.sec.toFixed(1) + ' s' : '')
            + (c.status ? ' · ' + c.status.name : '');
    // A click (or a tap, on a phone) jumps to that spot in the shot; dragging
    // is handled on the whole strip below.
    // Enter or space on a focused clip (no pointer, detail 0) goes to its start.
    b.addEventListener('click', function (e) {
      if (scrub) return;
      if (!e.detail) { follow = true; go(k, 0); } else jumpTo(e.clientX);
    });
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
      noteFilm(k, v.duration);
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
    tail = false;
    seekTarget = c.kind === 'video' ? holdT : null;
    wait.hidden = true;
    img.hidden = true;
    gap.hidden = true;
    if (c.kind === 'video' && !c.broken) {
      var v = vids[cur], o = vids[1 - cur];
      // The other one already has this shot loaded (it was "next"): use it.
      if (srcOf(v) !== c.url && srcOf(o) === c.url) { cur = 1 - cur; v = vids[cur]; o = vids[1 - cur]; }
      v.preload = 'auto';
      if (srcOf(v) !== c.url) setSrc(v, c.url);
      o.classList.remove('is-on');
      o.pause();
      if (c.sec && c.film && holdT >= c.film) {
        enterTail(holdT);   // a spot past the end of a short film: the grey card
      } else {
        seekTo(v, holdT);
        v.classList.add('is-on');
        if (playing) playV(v);
      }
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
    ovShot.textContent = c.code + (c.kind === 'gap' ? ' · no version yet' : ' · ' + c.label);
    ovStatus.textContent = '';
    if (c.status) {
      var dot = document.createElement('span');
      dot.className = 'fk-ov-dot';
      if (/^#[0-9a-f]{3,8}$/i.test(c.status.color || '')) dot.style.background = c.status.color;
      ovStatus.appendChild(dot);
      ovStatus.appendChild(document.createTextNode(c.status.name
        + (c.status.date ? ' · ' + (c.status.logged ? 'changed ' : 'updated ') + c.status.date : '')));
      ovStatus.title = c.status.logged ? 'The date its status last changed'
        : 'No status change is on record for this task, so this is the date it was last updated';
    }
    ovStatus.hidden = !c.status;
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

  /** A short film has ended before its shot: the grey card for the frames it lacks. */
  function enterTail(t) {
    var c = C[i], v = vids[cur];
    tail = true;
    holdT = t;
    seekTarget = null;
    v.pause();
    v.classList.remove('is-on');
    var miss = Math.max(1, Math.round(c.sec * FPS) - Math.round((c.film || t) * FPS));
    gap.querySelector('span').textContent = c.code + ' · ' + miss + (miss === 1 ? ' frame' : ' frames')
      + ' short of the breakdown';
    gap.hidden = false;
    draw();
  }
  function leaveTail() {
    tail = false;
    gap.hidden = true;
    vids[cur].classList.add('is-on');
    if (playing) playV(vids[cur]);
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
      if (exp) { exportFinish(); return; }
      holdT = len(C[i]);
      draw();
      return;
    }
    go(n, 0);
  }

  // Where the playhead is within the current shot, 0 to 1.
  function frac() {
    return Math.min(1, pos() / curLen());
  }

  function draw() {
    var c = C[i];
    if (c.x === undefined) return;
    var f = frac();
    var x = c.x + f * c.w;
    head.style.transform = 'translateX(' + x + 'px)';
    var frames = Math.max(1, Math.round(curLen() * FPS));
    var fr = Math.min(frames, Math.floor(pos() * FPS + 1e-3) + 1);
    ovFrame.textContent = 'frame ' + fr + ' / ' + frames
      + (c.diff < 0 ? ' · film ' + (-c.diff) + 'f short' : c.diff > 0 ? ' · film ' + c.diff + 'f long, cut' : '');
    // TWO READOUTS, split by a line (David, 2026-12-17: "let's also add total frame
    // count and then a division for time code and frame count per shot"). The
    // whole sequence: shot n of all, its timecode, its frame of all frames (every
    // shot's frames, gaps included). Then the shot on screen: its own timecode and
    // frame. Frames count from 1, as the review viewer counts them; a timecode is
    // the time elapsed, so frame 1 is 00:00:00:00.
    var before = 0, all = 0;
    C.forEach(function (c2, k2) { var n = planFrames(c2); if (k2 < i) before += n; all += n; });
    var gfr = Math.min(all, before + fr);
    seqEl.textContent = (i + 1) + ' / ' + C.length + ' · ' + tc(gfr - 1) + ' / ' + tc(all)
                      + ' · fr ' + num(gfr) + ' / ' + num(all);
    shotEl.textContent = c.code + ' · ' + tc(fr - 1) + ' / ' + tc(frames) + ' · fr ' + num(fr) + ' / ' + num(frames);
    if (follow && (x < strip.scrollLeft + 10 || x > strip.scrollLeft + strip.clientWidth - 40)) {
      strip.scrollLeft = Math.max(0, x - strip.clientWidth * 0.3);
    }
  }

  // --- a frame at a time (David, 2026-12-17: "could you add a frame by frame
  // controls and be able to pass frames with the arrows?") ---------------------
  //
  // A frame is 1 ÷ the show's fps. Each step lands in the MIDDLE of a frame, so
  // the browser shows that frame and not its neighbour at the boundary. Stepping
  // past the shot's last frame goes on to the next shot's first, and back past
  // the first to the previous shot's last, as in an editing timeline. Held down,
  // the arrow keeps stepping: each step starts from where the film was sent, not
  // from where it has got to yet.

  /** Seconds into the current shot. */
  function pos() {
    var c = C[i];
    if (c.kind === 'video' && !c.broken && !tail) {
      var v = vids[cur];
      return (seekTarget !== null && v.seeking) ? seekTarget : (v.currentTime || 0);
    }
    return holdT;
  }

  /** How long the current shot is: the breakdown's length, or the film's when the breakdown has none. */
  function curLen() {
    var c = C[i], v = vids[cur];
    if (c.kind === 'video' && !c.broken && !c.sec && !tail && isFinite(v.duration) && v.duration > 0) return v.duration;
    return len(c);
  }

  /** Put the current shot at `t` seconds, playing or not as it is. */
  function setPos(t) {
    var c = C[i];
    t = Math.max(0, t);
    if (c.kind === 'video' && !c.broken) {
      if (c.sec) t = Math.min(t, c.sec);
      if (c.sec && c.film && t >= c.film) {
        enterTail(t);
        return;
      }
      if (tail) leaveTail();
      seekTarget = t;
      seekTo(vids[cur], t);
    } else {
      holdT = Math.min(t, len(c));
    }
    draw();
  }

  function stepFrame(dir) {
    setPlaying(false);
    follow = true;
    var n = Math.floor(pos() * FPS + 1e-3) + dir;
    var last = Math.max(0, Math.ceil(curLen() * FPS - 1e-3) - 1);
    if (n < 0) {
      if (i > 0) go(i - 1, (Math.max(0, Math.ceil(len(C[i - 1]) * FPS - 1e-3) - 1) + 0.5) / FPS);
      return;
    }
    if (n > last) {
      if (i + 1 < C.length) go(i + 1, 0.5 / FPS);
      return;
    }
    setPos((n + 0.5) / FPS);
  }

  // --- dragging the playhead (David, 2026-12-17: "is it possible to move the
  // slider? I can't manually move it atm") --------------------------------------
  //
  // With a mouse, press anywhere on the strip and drag: the picture follows,
  // frame by frame. On a phone a finger on the strip scrolls it, so there the
  // playhead itself is the handle (its knob at the top), and a tap on a clip
  // jumps to that spot. Playing stops while dragging and carries on after.

  /** The shot and the seconds into it under a point on the screen. */
  function spotAt(clientX) {
    var x = clientX - track.getBoundingClientRect().left;
    var k = 0;
    while (k < C.length - 1 && x >= C[k].x + C[k].w) k++;
    var c = C[k];
    var f = Math.max(0, Math.min(0.9999, (x - c.x) / c.w));
    return { k: k, f: f };
  }

  function jumpTo(clientX) {
    var s = spotAt(clientX);
    follow = false;
    if (s.k !== i) go(s.k, 0);
    var t = s.f * curLen();
    setPos((Math.floor(t * FPS) + 0.5) / FPS);
  }

  function scrubStart(e) {
    if (exp) return;
    if (e.button !== undefined && e.button !== 0) return;
    var onHead = e.target === head || head.contains(e.target);
    if (e.pointerType !== 'mouse' && !onHead) return;   // a finger scrolls the strip
    e.preventDefault();
    scrub = { id: e.pointerId, was: playing, x: e.clientX, raf: 0 };
    root.classList.add('is-scrubbing');
    setPlaying(false);
    try { track.setPointerCapture(e.pointerId); } catch (err) { /* fine */ }
    jumpTo(e.clientX);
  }
  function scrubMove(e) {
    if (!scrub || e.pointerId !== scrub.id) return;
    scrub.x = e.clientX;
    if (!scrub.raf) scrub.raf = requestAnimationFrame(function () { if (scrub) { scrub.raf = 0; jumpTo(scrub.x); } });
  }
  function scrubEnd(e) {
    if (!scrub || e.pointerId !== scrub.id) return;
    var was = scrub.was;
    if (scrub.raf) cancelAnimationFrame(scrub.raf);
    // The click that follows a mouse drag must not jump again.
    setTimeout(function () { scrub = null; }, 0);
    root.classList.remove('is-scrubbing');
    if (was) setPlaying(true);
  }
  if (window.PointerEvent) {
    track.addEventListener('pointerdown', scrubStart);
    track.addEventListener('pointermove', scrubMove);
    track.addEventListener('pointerup', scrubEnd);
    track.addEventListener('pointercancel', scrubEnd);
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
    if (c.kind !== 'video' || c.broken || tail) {
      holdT += dt;
      if (holdT >= len(c)) advance();
    } else if (c.sec && vids[cur].currentTime >= c.sec - 0.004) {
      advance();   // a film longer than the breakdown: cut at the shot's last frame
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
      if (c.kind === 'video' && !c.broken && !tail) playV(vids[cur]);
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
    var t = pos();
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
      if (v !== vids[cur] || C[i].kind !== 'video' || tail) return;
      var c = C[i];
      noteFilm(i, v.duration);
      // Short of the breakdown: hold the grey card for the rest of the shot.
      if (c.sec && isFinite(v.duration) && v.duration < c.sec - 0.5 / FPS) enterTail(v.duration);
      else advance();
    });
    v.addEventListener('waiting', function () { if (v === vids[cur] && playing) wait.hidden = false; });
    ['playing', 'canplay', 'seeked'].forEach(function (ev) {
      v.addEventListener(ev, function () { if (v === vids[cur]) { wait.hidden = true; draw(); } });
    });
    v.addEventListener('loadedmetadata', function () {
      var u = srcOf(v);
      C.forEach(function (c2, k2) { if (c2.kind === 'video' && c2.url === u) noteFilm(k2, v.duration); });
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


  // --- export a video (David, 2026-12-17: "is it possible you think to export a
  // video of that timeline?", and his pick, "Record in the browser") -------------
  //
  // The browser records it: the sequence plays once from the top, each frame is
  // painted onto a canvas (the film, the still or the grey card, and if asked the
  // shot, frame and status burned in), and MediaRecorder turns that canvas and the
  // films' sound into one file, downloaded at the end. Nothing new is asked of the
  // server: the films stream as they do when you press play, two at a time.
  //
  // What it costs: it takes as long as the sequence runs, and the tab must stay in
  // front, because a hidden tab stops painting (so a hidden tab PAUSES the export
  // and it carries on when you come back). The file is re-compressed, good for
  // watching and sending, not for mastering: .mp4 where the browser can write it
  // (Chrome, Edge, Safari), else .webm.

  var exp = null;            // the export in progress
  var actx = null;           // one AudioContext for the page: the films' sound, once routed, stays routed
  var EXP_W = 1920, EXP_H = 1080;

  function exportMime() {
    if (!window.MediaRecorder || !MediaRecorder.isTypeSupported) return '';
    var list = ['video/mp4;codecs=avc1.42E01E,mp4a.40.2', 'video/mp4',
                'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];
    for (var k = 0; k < list.length; k++) if (MediaRecorder.isTypeSupported(list[k])) return list[k];
    return '';
  }
  var canExport = !!(exportMime() && document.createElement('canvas').captureStream);

  /** Draw a picture into the frame, whole, centred on black (object-fit: contain). */
  function drawContain(g, src, w, h) {
    if (!w || !h) return;
    var k = Math.min(EXP_W / w, EXP_H / h);
    var dw = w * k, dh = h * k;
    g.drawImage(src, (EXP_W - dw) / 2, (EXP_H - dh) / 2, dw, dh);
  }

  function paintFrame() {
    var g = exp.g, c = C[i];
    g.fillStyle = '#000';
    g.fillRect(0, 0, EXP_W, EXP_H);
    var v = vids[cur];
    if (c.kind === 'video' && !c.broken && !tail && v.readyState >= 2) {
      drawContain(g, v, v.videoWidth, v.videoHeight);
    } else if (c.kind === 'image' && !c.broken && img.complete && img.naturalWidth) {
      drawContain(g, img, img.naturalWidth, img.naturalHeight);
    } else if (c.kind === 'gap' || c.broken || tail) {
      g.fillStyle = '#262626';
      g.fillRect(0, 0, EXP_W, EXP_H);
      g.fillStyle = 'rgba(255,255,255,.78)';
      g.font = '600 44px -apple-system, "Segoe UI", Roboto, sans-serif';
      g.textAlign = 'center';
      g.textBaseline = 'middle';
      g.fillText(gap.querySelector('span').textContent || (c.code + ', no version yet'), EXP_W / 2, EXP_H / 2);
    }
    if (exp.burn) {
      // The overlay's own three lines, as on screen, plus the sequence timecode.
      var lines = [ovShot.textContent, ovFrame.textContent + '  ·  ' + (seqEl.textContent.split(' · ')[1] || '')];
      if (!ovStatus.hidden && ovStatus.textContent) lines.push(ovStatus.textContent);
      g.font = '600 30px -apple-system, "Segoe UI", Roboto, sans-serif';
      g.textAlign = 'left';
      g.textBaseline = 'top';
      var pad = 16, lh = 40, w = 0;
      lines.forEach(function (l) { w = Math.max(w, g.measureText(l).width); });
      var dotted = lines.length > 2;
      g.fillStyle = 'rgba(0,0,0,.62)';
      g.fillRect(24, 24, w + pad * 2 + (dotted ? 26 : 0), lines.length * lh + pad * 2 - 8);
      lines.forEach(function (l, n) {
        var x = 24 + pad;
        if (n === 2) {
          g.fillStyle = (c.status && /^#[0-9a-f]{3,8}$/i.test(c.status.color || '')) ? c.status.color : '#999';
          g.beginPath();
          g.arc(x + 8, 24 + pad + n * lh + 17, 8, 0, Math.PI * 2);
          g.fill();
          x += 26;
        }
        g.fillStyle = n === 0 ? '#fff' : 'rgba(255,255,255,.85)';
        g.fillText(l, x, 24 + pad + n * lh);
      });
    }
  }

  function exportTick() {
    if (!exp || exp.done) return;
    exp.raf = requestAnimationFrame(exportTick);
    if (exp.paused) return;
    paintFrame();
    var at = C[i].start + frac() * len(C[i]);
    var pct = Math.min(100, Math.round(at / total * 100));
    exp.bar.style.width = pct + '%';
    exp.say.textContent = 'Recording… ' + C[i].code + ' · ' + Math.round(at) + ' of ' + Math.round(total) + ' s ('
      + pct + '%). Keep this tab in front.';
  }

  function onExportHidden() {
    if (!exp || exp.done) return;
    if (document.hidden) {
      exp.paused = true;
      setPlaying(false);
      try { exp.rec.pause(); } catch (e) { /* older browser: it keeps the still frame */ }
      exp.say.textContent = 'Paused: the tab was hidden. It carries on when you come back.';
    } else if (exp.paused) {
      exp.paused = false;
      try { exp.rec.resume(); } catch (e) { /* fine */ }
      setPlaying(true);
    }
  }

  function exportStart() {
    var mime = exportMime();
    var cv = document.createElement('canvas');
    cv.width = EXP_W; cv.height = EXP_H;
    var g = cv.getContext('2d');
    var stream = cv.captureStream(FPS);
    // The films' sound into the recording, and still to the speakers.
    try {
      var AC = window.AudioContext || window.webkitAudioContext;
      if (AC) {
        if (!actx) {
          actx = new AC();
          actx.fkDest = actx.createMediaStreamDestination();
          vids.forEach(function (v) {
            var src = actx.createMediaElementSource(v);
            src.connect(actx.destination);
            src.connect(actx.fkDest);
          });
        }
        if (actx.resume) actx.resume();
        actx.fkDest.stream.getAudioTracks().forEach(function (t) { stream.addTrack(t); });
      }
    } catch (e) { /* no sound in the file: the picture still records */ }

    var rec;
    try { rec = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: 8000000 }); }
    catch (e) { rec = new MediaRecorder(stream); }
    exp = { g: g, rec: rec, mime: rec.mimeType || mime, parts: [], burn: panel.burn.checked,
            loop: loop, raf: 0, paused: false, done: false, cancelled: false,
            bar: panel.fill, say: panel.say };
    rec.ondataavailable = function (e) { if (e.data && e.data.size) exp.parts.push(e.data); };
    rec.onstop = exportSave;
    loop = false;
    root.classList.add('is-exporting');
    panel.start.hidden = true;
    panel.burnRow.hidden = true;
    panel.progress.hidden = false;
    document.addEventListener('visibilitychange', onExportHidden);

    setPlaying(false);
    go(0, 0);
    paintFrame();
    // A moment for the first film to show its first frame, then roll.
    setTimeout(function () {
      if (!exp || exp.cancelled) return;
      rec.start(1000);
      setPlaying(true);
      exportTick();
    }, 600);
  }

  function exportFinish() {
    if (!exp || exp.done) return;
    paintFrame();
    // Hold the last frame a beat, so a player does not cut it off.
    setTimeout(function () { if (exp && !exp.done) { exp.done = true; try { exp.rec.stop(); } catch (e) { exportSave(); } } }, 300);
  }

  function exportCancel() {
    if (!exp) { closePanel(); return; }
    exp.cancelled = true;
    exp.done = true;
    setPlaying(false);
    try { exp.rec.stop(); } catch (e) { exportSave(); }
  }

  function exportSave() {
    var e = exp;
    if (!e) return;
    exp = null;
    if (e.raf) cancelAnimationFrame(e.raf);
    document.removeEventListener('visibilitychange', onExportHidden);
    loop = e.loop;
    root.classList.remove('is-exporting');
    panel.progress.hidden = true;
    panel.start.hidden = false;
    panel.burnRow.hidden = false;
    if (e.cancelled || !e.parts.length) {
      panel.say.textContent = e.cancelled ? 'Export cancelled. Nothing was saved.' : 'The recording came out empty; try again.';
      return;
    }
    var ext = /mp4/.test(e.mime) ? 'mp4' : 'webm';
    var blob = new Blob(e.parts, { type: e.mime.split(';')[0] });
    var d = new Date();
    var p2 = function (n) { return (n < 10 ? '0' : '') + n; };
    var name = (String(data.show || 'franky').replace(/[^A-Za-z0-9_-]+/g, '_')) + '_Franky_'
      + d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + (data.saved ? '_saved' : '') + '.' + ext;
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 60000);
    panel.say.textContent = 'Done: ' + name + ' (' + (blob.size / 1048576).toFixed(1) + ' MB) is in your downloads.';
  }

  // The panel under the transport: what it does, the burn-in choice, the progress.
  var panel = {};
  function closePanel() { panel.box.hidden = true; btn.export.classList.remove('is-on'); }
  if (btn.export) {
    if (!canExport) {
      btn.export.hidden = true;
    } else {
      var box = document.createElement('div');
      box.className = 'fk-export';
      box.hidden = true;
      box.innerHTML =
        '<p class="fk-export-say"></p>'
        + '<label class="fk-export-burn"><input type="checkbox" checked> Burn in the shot, frame and status</label>'
        + '<div class="fk-export-progress" hidden><span></span></div>'
        + '<div class="fk-export-btns"><button type="button" class="fk-export-go">Start export</button>'
        + '<button type="button" class="secondary fk-export-x">Close</button></div>';
      root.querySelector('.fk-bar').insertAdjacentElement('afterend', box);
      panel = { box: box, say: box.querySelector('.fk-export-say'), burnRow: box.querySelector('.fk-export-burn'),
                burn: box.querySelector('.fk-export-burn input'), progress: box.querySelector('.fk-export-progress'),
                fill: box.querySelector('.fk-export-progress span'), start: box.querySelector('.fk-export-go'),
                close: box.querySelector('.fk-export-x') };
      var intro = function () {
        panel.say.textContent = 'Plays the whole sequence once from the start and records it as one video ('
          + (/mp4/.test(exportMime()) ? '.mp4' : '.webm') + '). It takes about ' + Math.ceil(total) + ' seconds; '
          + 'keep this tab in front until it finishes. Sound is recorded if it is on.';
      };
      btn.export.addEventListener('click', function () {
        if (exp) return;
        var open = box.hidden;
        box.hidden = !open;
        btn.export.classList.toggle('is-on', open);
        if (open) intro();
      });
      panel.start.addEventListener('click', function () { if (!exp) exportStart(); });
      panel.close.addEventListener('click', function () { if (exp) exportCancel(); else closePanel(); });
      // While recording, Close means Cancel.
      new MutationObserver(function () {
        panel.close.textContent = root.classList.contains('is-exporting') ? 'Cancel' : 'Close';
      }).observe(root, { attributes: true, attributeFilter: ['class'] });
    }
  }

  // --- the buttons and the keys -------------------------------------------------------

  btn.play.addEventListener('click', toggle);
  btn.prev.addEventListener('click', prev);
  btn.fback.addEventListener('click', function () { stepFrame(-1); });
  btn.ffwd.addEventListener('click', function () { stepFrame(1); });
  btn.next.addEventListener('click', next);
  btn.loop.addEventListener('click', function () { setLoop(!loop); });
  btn.mute.addEventListener('click', function () { setMuted(!muted); });
  function setInfo(on) {
    info = !!on;
    label.hidden = !info;
    btn.info.classList.toggle('is-on', info);
    btn.info.setAttribute('aria-pressed', info ? 'true' : 'false');
    store.set('info', info);
  }
  btn.info.addEventListener('click', function () { setInfo(!info); });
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
    // ← → one frame; Shift + ← → a whole shot.
    // Not while typing, nor while the review viewer or the task panel is over the page.
    var t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
    if (document.body.classList.contains('rv-open')) return;
    if (exp) return;   // nothing moves the player while it is being recorded
    var panel = document.getElementById('boardPanel');
    if (panel && !panel.hidden) return;
    var k = e.key;
    if (k === ' ' || k === 'k' || k === 'K') { if (t && t.tagName === 'BUTTON' && k === ' ') return; toggle(); }
    else if (k === 'ArrowLeft') { if (e.shiftKey) prev(); else stepFrame(-1); }
    else if (k === 'ArrowRight') { if (e.shiftKey) next(); else stepFrame(1); }
    else if (k === 'l' || k === 'L') setLoop(!loop);
    else if (k === 'm' || k === 'M') setMuted(!muted);
    else if (k === 'i' || k === 'I') setInfo(!info);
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
  setInfo(info);
  layout();
  go(0, 0);
}());
