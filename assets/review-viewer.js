// The review viewer: a version full screen, with a pen to draw on it.
//
// David, 2026-10-27, showing Frame.io: "can we work on a very basic image
// editor to review new versions online? Something like the attached image
// might work." So: the version big in the middle, the versions of the task to
// step through at the top, zoom, a pen with a few colours and sizes down the
// left, the review notes on that version down the right, and a box to write a
// review in at the bottom.
//
// Then, the same day: "can you do a better preview for video? Like the option
// to go frame by frame, 2x, 3x, etc". So a video opens here too, with a
// transport under it: play, a frame back and forward, a scrubber, the frame
// number and timecode, speeds from a quarter to four times, and loop. The pen
// draws on a paused frame, and the review says which frame it was.
//
// ⚠ IT IS BUILT FROM THE VERSIONS PANE, NOT FROM ITS OWN ENDPOINT. Everything
// it shows is already in the pane the server drew (includes/board.php,
// board_versions_html()): each version's file, label and notes, the people a
// review can name, and — only for somebody allowed to review — the review
// form. So who may draw and post is decided where it always was, and a note
// can never look different here from how it looks on the tab.
//
// ⚠ A DRAWING IS POSTED AS A PICTURE ON A REVIEW. The frame and the strokes
// are flattened into one JPEG and sent as an attachment through the same
// add_review that the "Make a review" form uses (board_version.php), so the
// artist sees the paint-over wherever review notes already show: on the
// Versions tab, in the timeline, in the email. No new table, no new format to
// keep drawing forever. The cost is that a drawing cannot be edited after it
// is posted, which is also true of a supervisor's paint-over today.
//
// SEVERAL NOTES, PUBLISHED TOGETHER (David, 2026-11-19: "Right now if you paint
// on a frame and move to a different frame, it deletes the first one. We need
// to be able to leave several notes at once and then we can publish them all
// together including the text"). So a note is a DRAFT PER FRAME — its text, its
// strokes and its pin — kept while you move about, listed above the box, marked
// on the timeline, and copied into this browser's storage so a refresh does not
// lose them. "Publish N notes" sends each one as its own review, exactly as a
// single one always went, one after the other. A picture has one draft.
//
// ⚠ A PIN, LIKE FRAME.IO (same day, with a screenshot): a numbered teardrop on
// the picture with the matching #number on the note. Stored as a fraction of
// the width and height (migration 105, ticket_comments.pin_x / pin_y), so it
// lands on the same spot at any size. It is ALSO painted into the picture sent
// with the note, so the email and the Versions tab show where it was even
// before 105 runs, and anywhere this viewer is not.
//
// ⚠ THE FRAME RATE IS ASKED, NOT READ. A browser can play a video but will not
// say how many frames a second it has, and the server has no ffmpeg to ask.
// So it is a picker, 24 to start (Mana's shows are 24), remembered in this
// browser. A wrong rate makes a frame step land between frames, which is why
// it sits right beside the counter it affects.
//
// Strokes live on a transparent canvas laid over the picture, in the
// version's OWN pixels, not the screen's: zooming mid-drawing keeps them where
// they were drawn, and the export is at the version's full resolution.
(function () {
  'use strict';

  var COLORS = ['#ff4d4d', '#ffd400', '#26fe89', '#5fb2ff', '#ffffff', '#111111'];
  // On-screen thickness. Divided by the zoom when a stroke starts, so a line
  // looks as thick as the button promised at whatever zoom it was drawn.
  var SIZES = [{ px: 3, name: 'Thin' }, { px: 7, name: 'Medium' }, { px: 14, name: 'Thick' }];
  var ZOOMS = [0.1, 0.25, 0.35, 0.5, 0.75, 1, 1.5, 2, 3, 4];
  var SPEEDS = [0.25, 0.5, 1, 1.5, 2, 3, 4];
  var RATES = [12, 23.976, 24, 25, 29.97, 30, 48, 50, 60];
  var RATE_KEY = 'anima.reviewFps';
  // Unpublished notes, per task, in this browser: anima.reviewDrafts:<project>:<step>:<item>.
  var DRAFT_KEY = 'anima.reviewDrafts:';
  var DRAFT_DAYS = 14;   // older than this and they are forgotten, not brought back

  var S = null;   // the open viewer's state; null while closed

  // ON A PHONE (David, 2026-11-19: "review on the go"). The same width as the
  // phone rules in assets/style.css. There the verdicts move from the top bar
  // to the bottom, under the review box, where a thumb reaches them.
  var PHONE = window.matchMedia ? window.matchMedia('(max-width: 700px)') : null;
  // A PHONE TURNED SIDEWAYS (David, 2026-12-16: "able to rotate in landscape
  // mode"). Wider than 700px, so not PHONE, but far too short for the
  // computer layout: style.css lays the picture out big on the left with the
  // review box and the verdicts in a column on the right. Same query as there.
  var SHORT = window.matchMedia ? window.matchMedia('(max-height: 500px) and (orientation: landscape)') : null;
  function isPhone() { return !!((PHONE && PHONE.matches) || (SHORT && SHORT.matches)); }
  // A finger, not a mouse: the pen starts off, so a finger pans and swipes
  // until ✎ is tapped. A pen started on would turn every swipe into a line.
  function isTouch() { return !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches); }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  function btn(cls, text, title, fn) {
    var b = el('button', cls, text);
    b.type = 'button';
    if (title) b.title = title;
    if (fn) b.addEventListener('click', fn);
    return b;
  }

  function savedRate() {
    try {
      var r = parseFloat(window.localStorage.getItem(RATE_KEY));
      if (RATES.indexOf(r) !== -1) return r;
    } catch (err) { /* private window: the default is fine */ }
    return 24;
  }

  /**
   * What the info overlay says about the task (board_viewer_info_html() draws
   * it into the pane): the shot, the Department, the status and its date. All
   * blank when the pane has no marker: the overlay then shows what it has.
   */
  function readTask(pane) {
    var m = pane.querySelector('.rv-task-info');
    var g = function (k) { return m ? (m.getAttribute('data-' + k) || '') : ''; };
    return { item: g('item'), dept: g('dept'), status: g('status'), color: g('status-color'),
             date: g('status-date'), logged: g('status-logged') === '1' };
  }

  // The overlay is on unless it was turned off, in this browser, like Franky's.
  var INFO_KEY = 'anima.reviewInfo';
  function savedInfo() {
    try { return window.localStorage.getItem(INFO_KEY) !== '0'; } catch (err) { return true; }
  }

  /** The pictures and videos in the pane, newest first, as the pane lists them. */
  function readVersions(pane) {
    var out = [];
    pane.querySelectorAll('li.version').forEach(function (li) {
      var img = li.querySelector('img.version-img');
      var vid = li.querySelector('video.version-vid');
      if (!img && !vid) return;   // a PDF: nothing to show here
      out.push({
        id: li.id.replace(/^v/, ''),
        label: (li.querySelector('.version-no') || {}).textContent || '',
        current: li.classList.contains('is-current'),
        video: !!vid,
        src: (img || vid).getAttribute('src'),
        name: (img ? img.getAttribute('alt') : vid.getAttribute('data-name')) || ''
      });
    });
    return out;
  }

  // --- open and close ---------------------------------------------------------

  /**
   * opts.actions, optional: verdict buttons for the top bar, each
   * { label, cls, title, run }. The Reviews screen passes Approve and Retake
   * (David, 2026-10-29), so a verdict can be given without leaving the
   * picture; Spell passes none. run() is the caller's: this file only says
   * when a review is still being written, and closes before it runs.
   */
  function open(pane, versionId, opts) {
    if (S) close(true);
    var versions = readVersions(pane);
    if (!versions.length) return;
    var idx = 0;
    versions.forEach(function (v, i) { if (v.id === String(versionId)) idx = i; });

    // The little inline players in the pane would go on talking underneath.
    pane.querySelectorAll('video').forEach(function (v) { v.pause(); });

    // Reviewing is offered exactly where the pane offered it: the review form
    // is only drawn for supervisors, Production and admins.
    var reviewForm = pane.querySelector('.board-review-form');

    S = {
      pane: pane, versions: versions, idx: idx, canDraw: !!reviewForm,
      who: reviewForm, media: null, w: 0, h: 0, scale: 1, fitted: true,
      // drafts[versionId][key]: one unpublished note per frame ('img' on a
      // picture): { frame, t, text, strokes, pin }. t is the frame's time, so
      // a change of frame rate can find the same picture again.
      drafts: {}, live: null, liveDraft: null, boxKey: null, published: [],
      pinSig: '', pendingFrame: null, busy: false, restored: 0,
      color: COLORS[0], size: SIZES[1].px, tool: (reviewForm && !isTouch()) ? 'pen' : null,
      touches: {}, pinch: null, swipe: null,
      fps: savedRate(), speed: 1, loop: true,
      actions: (opts && opts.actions) || [],
      // Compare (David, 2026-12-23): null, or the version beside this one. See setCompare().
      cmp: null, loopGen: 0, scrollLock: null,
      task: readTask(pane), infoOn: savedInfo()
    };
    S.restored = restoreDrafts();
    build();
    document.body.classList.add('rv-open');
    window.addEventListener('beforeunload', onLeave);
    load();
    changed();
  }

  function close(force) {
    if (!S) return;
    if (!force && pickedFiles().length
        && !window.confirm('Close the viewer? The files you picked have not been posted and will be dropped.')) return;
    var n = draftList().length;
    // ⚠ CLOSING DOES NOT THROW THE NOTES AWAY: they are in this browser and come
    // back when the viewer opens on this task again. Said, so nobody thinks
    // they went out.
    if (!force && n && !window.confirm(n + (n === 1 ? ' note is' : ' notes are') + ' not published yet. '
        + 'Close the viewer? They stay saved in this browser and come back when you open this task again.')) return;
    saveDrafts(true);
    stopMedia();
    cmpStop();
    if (S.full) setFull(false);
    if (S.stageWatch) S.stageWatch.disconnect();
    S.root.remove();
    document.body.classList.remove('rv-open');
    document.removeEventListener('keydown', onKey, true);
    window.removeEventListener('resize', onResize);
    window.removeEventListener('orientationchange', onTurn);
    document.removeEventListener('fullscreenchange', onFsChange);
    document.removeEventListener('webkitfullscreenchange', onFsChange);
    window.removeEventListener('beforeunload', onLeave);
    if (PHONE && PHONE.removeListener) PHONE.removeListener(placeVerdict);
    if (SHORT && SHORT.removeListener) SHORT.removeListener(placeVerdict);
    S = null;
  }

  /** Leaving the page (or refreshing) with notes not published: the browser asks first. */
  function onLeave(e) {
    if (!S || !draftList().length) return;
    saveDrafts(true);
    e.preventDefault();
    e.returnValue = '';
  }

  /** Is a review half written: a note on any frame, or files waiting? */
  function unposted() {
    if (!S) return false;
    return draftList().length > 0 || pickedFiles().length > 0;
  }

  // --- drafts: one unpublished note per frame ------------------------------------

  function curVid() { return S.versions[S.idx] ? S.versions[S.idx].id : ''; }
  function curKey() { return isVideo() ? String(curFrame()) : 'img'; }
  function versionIndex(vid) {
    for (var i = 0; i < S.versions.length; i++) if (S.versions[i].id === String(vid)) return i;
    return -1;
  }

  function draftAt(vid, key, make) {
    if (!S.drafts[vid]) { if (!make) return null; S.drafts[vid] = {}; }
    var all = S.drafts[vid];
    if (!all[key] && make) {
      var f = key === 'img' ? null : parseInt(key, 10);
      all[key] = { frame: f, t: f === null ? null : (f + 0.5) / S.fps, text: '', strokes: [], pin: null };
    }
    return all[key] || null;
  }

  function curDraft(make) { return draftAt(curVid(), curKey(), make); }

  function isEmptyDraft(d) { return !d || (!String(d.text || '').trim() && !d.strokes.length && !d.pin); }

  function pruneDrafts() {
    Object.keys(S.drafts).forEach(function (vid) {
      var all = S.drafts[vid];
      Object.keys(all).forEach(function (k) { if (isEmptyDraft(all[k]) && all[k] !== S.liveDraft) delete all[k]; });
      if (!Object.keys(all).length) delete S.drafts[vid];
    });
  }

  /** Every note waiting, the version on screen first, then by frame. */
  function draftList() {
    if (!S) return [];
    var out = [];
    Object.keys(S.drafts).forEach(function (vid) {
      Object.keys(S.drafts[vid]).forEach(function (k) {
        var d = S.drafts[vid][k];
        if (!isEmptyDraft(d)) out.push({ vid: vid, key: k, d: d, vi: versionIndex(vid) });
      });
    });
    var here = S.idx;
    out.sort(function (a, b) {
      var av = a.vi === here ? -1 : a.vi, bv = b.vi === here ? -1 : b.vi;
      if (av !== bv) return av - bv;
      return (a.d.frame || 0) - (b.d.frame || 0);
    });
    return out;
  }

  /** How many notes a version already has, as the pane drew them. */
  function publishedCount(vid) {
    return S.pane.querySelectorAll('#vr' + vid + ' .version-review').length;
  }

  /** The number a waiting note will get when it is published: after the ones there, in frame order. */
  function draftNo(vid, key) {
    var mine = draftList().filter(function (x) { return x.vid === String(vid); });
    for (var i = 0; i < mine.length; i++) if (mine[i].key === key) return publishedCount(vid) + i + 1;
    return publishedCount(vid) + mine.length + 1;
  }

  /** After any change to the notes: tidy, keep a copy, redraw what shows them. */
  function changed() {
    if (!S) return;
    pruneDrafts();
    saveDrafts(false);
    renderDrafts();
    marks();
    postLabel();
    drawState();
    paint();
  }

  // ⚠ A COPY IN THIS BROWSER, so a refresh, a crash or a closed tab does not
  // lose ten notes (David asked for exactly that). Per task, and only notes:
  // never the files picked, which a browser cannot keep.
  function draftStoreKey() {
    if (!S || !S.who) return null;
    return DRAFT_KEY + S.who.getAttribute('data-project') + ':' + S.who.getAttribute('data-step')
      + ':' + S.who.getAttribute('data-item');
  }

  function saveDrafts(now) {
    if (!S) return;
    if (S.saveTimer) { window.clearTimeout(S.saveTimer); S.saveTimer = null; }
    var write = function () {
      if (!S) return;
      var k = draftStoreKey();
      if (!k) return;
      try {
        if (!draftList().length) window.localStorage.removeItem(k);
        else window.localStorage.setItem(k, JSON.stringify({ at: Date.now(), drafts: S.drafts }));
      } catch (err) { /* private window or full: the notes are still on screen */ }
    };
    // Typing saves a moment after the last key, not on every key.
    if (now) write(); else S.saveTimer = window.setTimeout(write, 400);
  }

  /** The notes kept from last time, for versions still on the task. @return how many */
  function restoreDrafts() {
    var k = draftStoreKey(), n = 0;
    if (!k) return 0;
    try {
      var raw = window.localStorage.getItem(k);
      if (!raw) return 0;
      var data = JSON.parse(raw);
      if (!data || !data.drafts || Date.now() - (data.at || 0) > DRAFT_DAYS * 864e5) {
        window.localStorage.removeItem(k);
        return 0;
      }
      Object.keys(data.drafts).forEach(function (vid) {
        if (versionIndex(vid) === -1) return;   // that version was taken back
        var all = data.drafts[vid] || {};
        Object.keys(all).forEach(function (key) {
          var d = all[key] || {};
          var pin = d.pin && isFinite(d.pin.x) && isFinite(d.pin.y) ? { x: +d.pin.x, y: +d.pin.y } : null;
          var nd = {
            frame: d.frame === null || d.frame === undefined ? null : parseInt(d.frame, 10),
            t: isFinite(d.t) ? +d.t : null,
            text: String(d.text || ''),
            strokes: Array.isArray(d.strokes) ? d.strokes.filter(function (s) {
              return s && Array.isArray(s.pts) && s.pts.length;
            }) : [],
            pin: pin
          };
          if (isEmptyDraft(nd)) return;
          if (!S.drafts[vid]) S.drafts[vid] = {};
          S.drafts[vid][key] = nd;
          n++;
        });
      });
    } catch (err) { return 0; }
    return n;
  }

  /** A new frame rate moves every frame number: find each note's picture again by its time. */
  function rekeyDrafts() {
    Object.keys(S.drafts).forEach(function (vid) {
      var old = S.drafts[vid], fresh = {};
      Object.keys(old).forEach(function (key) {
        var d = old[key];
        if (d.frame !== null && d.t !== null) d.frame = frameAt(d.t);
        var k = d.frame === null ? 'img' : String(d.frame);
        if (fresh[k]) {   // two notes landed on one frame: keep both, as one
          fresh[k].text = [fresh[k].text, d.text].filter(function (x) { return x.trim(); }).join('\n');
          fresh[k].strokes = fresh[k].strokes.concat(d.strokes);
          fresh[k].pin = fresh[k].pin || d.pin;
        } else {
          fresh[k] = d;
        }
      });
      S.drafts[vid] = fresh;
    });
    S.boxKey = null;
  }

  /**
   * The review box shows the note of the frame on screen. While a video plays
   * it stays with the note it had; pausing on another frame swaps it over.
   */
  function bindBox() {
    if (!S || !S.box || S.busy) return;
    if (running()) return;
    var k = curVid() + '|' + curKey();
    if (k === S.boxKey) return;
    S.boxKey = k;
    var d = curDraft(false);
    S.box.value = d ? d.text : '';
    renderDrafts();
  }

  /** What is in the box, into the note it belongs to. */
  function syncBox() {
    if (!S || !S.box) return;
    if (!S.boxKey) {
      if (S.box.value === '') return;
      S.boxKey = curVid() + '|' + curKey();
    }
    var at = S.boxKey.split('|');
    var d = draftAt(at[0], at[1], S.box.value.trim() !== '');
    if (d) d.text = S.box.value;
  }

  /** Go to a waiting note: its version, its frame, its text in the box. */
  function goToDraft(vid, key, focus) {
    var i = versionIndex(vid);
    if (i === -1) return;
    var f = key === 'img' ? null : parseInt(key, 10);
    if (i !== S.idx) {
      S.pendingFrame = f;
      go(i);
    } else if (f !== null && isVideo()) {
      pause();
      seekFrame(f);
    }
    bindBox();
    if (focus && S.box) S.box.focus();
  }

  function deleteDraft(vid, key) {
    var d = draftAt(vid, key, false);
    if (!d) return;
    if ((String(d.text).trim() || d.strokes.length > 2) && !window.confirm('Delete this note?')) return;
    delete S.drafts[vid][key];
    if (S.boxKey === vid + '|' + key) S.box.value = '';
    changed();
  }

  /** The list of notes waiting, above the box. */
  function renderDrafts() {
    if (!S || !S.draftsEl) return;
    var list = draftList();
    var box = S.draftsEl;
    box.innerHTML = '';
    box.hidden = !list.length;
    if (!list.length) return;

    var head = el('div', 'rv-drafts-head');
    head.appendChild(el('strong', '', list.length + (list.length === 1 ? ' note' : ' notes') + ' not published yet'));
    head.appendChild(el('span', 'muted small', S.restored
      ? ' · brought back from last time, saved in this browser'
      : ' · saved in this browser until you publish'));
    var clear = btn('rv-drafts-clear link-danger', 'Discard all', 'Delete every note not published yet', function () {
      if (!window.confirm('Delete all ' + list.length + ' notes not published yet? This cannot be undone.')) return;
      S.drafts = {};
      if (S.box) S.box.value = '';
      S.restored = 0;
      changed();
    });
    head.appendChild(clear);
    box.appendChild(head);

    var ol = el('ol', 'rv-drafts-list');
    list.forEach(function (x) {
      var v = S.versions[x.vi] || {};
      var li = el('li', 'rv-draft' + (S.boxKey === x.vid + '|' + x.key ? ' is-here' : ''));
      li.appendChild(el('span', 'rv-draft-no', '#' + draftNo(x.vid, x.key)));
      var at = x.d.frame !== null ? timecode(x.d.frame) : 'Picture';
      if (x.vi !== S.idx) at = v.label + ' · ' + at;
      li.appendChild(el('span', 'rv-draft-at', at));
      var what = String(x.d.text || '').trim();
      var bits = [];
      if (x.d.pin) bits.push('pin');
      if (x.d.strokes.length) bits.push('drawing');
      li.appendChild(el('span', 'rv-draft-text' + (what ? '' : ' muted'),
        what || '(' + (bits.join(' and ') || 'empty') + ', no text yet)'));
      if (what && bits.length) li.appendChild(el('span', 'rv-draft-bits muted', '+ ' + bits.join(' + ')));
      li.title = 'Go to this note';
      li.addEventListener('click', function () { goToDraft(x.vid, x.key, false); });
      li.appendChild(btn('rv-draft-btn', '✎', 'Edit this note', function (e) {
        e.stopPropagation();
        goToDraft(x.vid, x.key, true);
      }));
      li.appendChild(btn('rv-draft-btn rv-draft-del', '×', 'Delete this note', function (e) {
        e.stopPropagation();
        deleteDraft(x.vid, x.key);
      }));
      ol.appendChild(li);
    });
    box.appendChild(ol);
  }

  function postLabel() {
    if (!S || !S.post || S.busy) return;
    var n = draftList().length;
    S.post.textContent = n > 1 ? 'Publish ' + n + ' notes' : 'Post review';
  }

  /** The files going with the review, kept by assets/review-files.js. */
  function pickedFiles() {
    if (!S || !S.form) return [];
    if (window.animaReviewFiles) return window.animaReviewFiles.files(S.form);
    var input = S.form.querySelector('input[type="file"]');
    return input ? Array.prototype.slice.call(input.files || []) : [];
  }

  /** Let go of the video, so it stops downloading as well as playing. */
  function stopMedia() {
    if (S && S.media && S.media.tagName === 'VIDEO') {
      S.media.pause();
      S.media.removeAttribute('src');
      S.media.load();
    }
  }

  // --- the frame --------------------------------------------------------------

  function build() {
    var root = el('div', 'rv');
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');
    root.setAttribute('aria-label', 'Review viewer');

    // Top bar: close, the file, which version, zoom.
    var top = el('div', 'rv-top');
    top.appendChild(btn('rv-btn rv-close', '←', 'Back to the task (Esc)', function () { close(false); }));

    var title = el('div', 'rv-title');
    S.nameEl = el('strong', 'rv-name');
    title.appendChild(S.nameEl);
    top.appendChild(title);

    var nav = el('div', 'rv-nav');
    nav.appendChild(btn('rv-btn', '‹', 'Older version ([)', function () { go(S.idx + 1); }));
    S.pick = el('select', 'rv-pick');
    S.pick.setAttribute('aria-label', 'Which version');
    S.versions.forEach(function (v, i) {
      var o = el('option', '', v.label + (v.current ? ' (current)' : ''));
      o.value = String(i);
      S.pick.appendChild(o);
    });
    S.pick.addEventListener('change', function () { go(parseInt(S.pick.value, 10)); });
    nav.appendChild(S.pick);
    nav.appendChild(btn('rv-btn', '›', 'Newer version (])', function () { go(S.idx - 1); }));
    // COMPARE (David, 2026-12-23: "a way to see and compare side by side versions
    // by picking them in a selector and putting them side by side"). Only when
    // there is something to compare with.
    S.cmpBtn = btn('rv-btn rv-compare-btn', undefined, 'Compare two versions side by side (C)',
                   function () { setCompare(!S.cmp); });
    S.cmpBtn.appendChild(el('span', 'rv-compare-ico', '⇆'));
    S.cmpBtn.appendChild(el('span', 'rv-compare-word', ' Compare'));
    S.cmpBtn.setAttribute('aria-pressed', 'false');
    S.cmpBtn.hidden = S.versions.length < 2;
    nav.appendChild(S.cmpBtn);
    top.appendChild(nav);

    var zoom = el('div', 'rv-zoom');
    zoom.appendChild(btn('rv-btn', '−', 'Zoom out (-)', function () { zoomStep(-1); }));
    S.pct = el('span', 'rv-pct', '100%');
    zoom.appendChild(S.pct);
    zoom.appendChild(btn('rv-btn', '+', 'Zoom in (+)', function () { zoomStep(1); }));
    zoom.appendChild(btn('rv-btn rv-fit', 'Fit', 'Fit to the window (0)', function () { S.fitted = true; layout(); }));
    zoom.appendChild(btn('rv-btn rv-fit', '100%', 'Actual size (1)', function () { setScale(1); }));
    top.appendChild(zoom);

    // DOWNLOAD the version on screen (David, 2026-11-18). A link, not a button: the
    // file comes from attachment.php with ?download=1, which sends it as a download
    // under its original name; load() keeps it pointing at the version shown.
    S.dl = el('a', 'rv-btn rv-download', 'Download');
    S.dl.title = 'Download this version';
    S.dl.setAttribute('download', '');
    top.appendChild(S.dl);

    // The notes column is hidden on a narrow screen (style.css, 900px); there
    // this button lays it over the picture instead. Not drawn wider than that.
    S.notesBtn = btn('rv-btn rv-notes-toggle', 'Notes', 'Show the review notes on this version', function () {
      var on = S.root.classList.toggle('rv-notes-open');
      S.notesBtn.classList.toggle('is-on', on);
    });
    top.appendChild(S.notesBtn);

    // FULL SCREEN (David, 2026-12-16, on his iPhone: "can we make the preview to
    // have a full screen option"). Only the picture and its transport on black;
    // see setFull() below.
    S.fullBtn = btn('rv-btn rv-full-btn', '⛶', 'Full screen (F)', function () { setFull(!S.full); });
    S.fullBtn.setAttribute('aria-label', 'Full screen');
    top.appendChild(S.fullBtn);

    // THE INFO OVERLAY (David, 2026-12-23: "Include the frame count, task and
    // status the same way you did on the franky display"): ⓘ or I, as in Franky.
    S.infoBtn = btn('rv-btn rv-info-btn', 'ⓘ', 'Shot, frame and status over the picture (I)',
                    function () { setInfo(!S.infoOn); });
    S.infoBtn.setAttribute('aria-label', 'Info over the picture');
    top.appendChild(S.infoBtn);

    S.verdict = null;
    if (S.actions.length) {
      var verdict = el('div', 'rv-verdict');
      S.verdict = verdict;
      S.actions.forEach(function (a) {
        verdict.appendChild(btn('rv-verdict-btn ' + (a.cls || ''), a.label, a.title || '', function () {
          // APPROVE CONFIRMS EVERY NOTE NOT CONFIRMED YET (David, 2026-12-23: "if
          // he hit approve, a warning should appear saying something like no
          // notes are marked as done, if you click continue (approve) all of those
          // notes will be marked as done"). Only at Pending review: the pane's
          // list says how many (data-warn), and review_apply() does the marking.
          var fl = S.pane.querySelector('.note-follow');
          var nw = fl ? parseInt(fl.getAttribute('data-warn'), 10) || 0 : 0;
          if (nw && a.verdict === 'approve' && !window.confirm(nw + (nw === 1 ? ' note is' : ' notes are')
              + ' not marked as done by you yet. If you continue and approve, '
              + (nw === 1 ? 'it' : 'all of them') + ' will be marked as done.')) return;
          var n = draftList().length;
          if (n && !window.confirm(n + (n === 1 ? ' note is' : ' notes are') + ' not published yet, so the artist '
              + 'will not see ' + (n === 1 ? 'it' : 'them') + '. ' + a.label + ' anyway? (They stay saved in '
              + 'this browser.)')) return;
          if (!n && pickedFiles().length && !window.confirm('The files you picked have not been posted and will be '
              + 'dropped. ' + a.label + ' anyway?')) return;
          close(true);
          a.run();
        }));
      });
      top.appendChild(verdict);
    }

    root.appendChild(top);

    // Body: tools | the picture and its transport | the notes.
    var body = el('div', 'rv-body');
    if (S.canDraw) body.appendChild(buildTools());

    var center = el('div', 'rv-center');
    // Two columns, each a heading over a stage. Normally only the first is
    // there, with no heading, exactly as before; Compare shows both
    // (setCompare()). The first is always the version being reviewed: the
    // drawing, the pins, the notes and the verdicts are about it.
    var split = el('div', 'rv-split');
    var colA = el('div', 'rv-col rv-col-a');
    S.headA = buildColHead(true);
    S.headA.hidden = true;
    colA.appendChild(S.headA);
    S.stage = el('div', 'rv-stage');
    S.frame = el('div', 'rv-frame');
    S.canvas = el('canvas', 'rv-canvas');
    S.frame.appendChild(S.canvas);
    // The overlay: DOM over the canvas, never drawn into it, and it lets every
    // click through, so it can neither end up in a note's picture nor get in
    // the way of the pen or a pin.
    S.info = infoBox();
    S.frame.appendChild(S.info);
    // The numbered pins, over the drawing: DOM, not canvas, so each one can be
    // hovered and clicked to find its note.
    S.pinLayer = el('div', 'rv-pins');
    S.frame.appendChild(S.pinLayer);
    S.stage.appendChild(S.frame);
    S.status = el('p', 'rv-loading muted', 'Loading…');
    S.stage.appendChild(S.status);
    colA.appendChild(S.stage);
    split.appendChild(colA);

    // The other side, for looking only: a picture and its overlay, nothing to draw on.
    S.colB = el('div', 'rv-col rv-col-b');
    S.colB.hidden = true;
    S.headB = buildColHead(false);
    S.colB.appendChild(S.headB);
    S.stageB = el('div', 'rv-stage rv-stage-b');
    S.frameB = el('div', 'rv-frame');
    S.infoB = infoBox();
    S.frameB.appendChild(S.infoB);
    S.frameB.hidden = true;
    S.stageB.appendChild(S.frameB);
    S.statusB = el('p', 'rv-loading muted', '');
    S.stageB.appendChild(S.statusB);
    S.colB.appendChild(S.stageB);
    split.appendChild(S.colB);
    center.appendChild(split);
    S.transport = buildTransport();
    center.appendChild(S.transport);
    body.appendChild(center);

    var side = el('aside', 'rv-side');
    S.notesTitle = el('h3', 'rv-side-title', 'Review notes');
    side.appendChild(S.notesTitle);
    S.notes = el('div', 'rv-notes');
    side.appendChild(S.notes);
    body.appendChild(side);

    root.appendChild(body);
    if (S.canDraw) root.appendChild(buildCompose());
    // Where the verdicts go on a phone: the bottom edge, under the review box.
    S.bottom = el('div', 'rv-bottom');
    S.bottom.hidden = true;
    root.appendChild(S.bottom);
    // The way back out of full screen: the only button left over the picture.
    S.fullExit = btn('rv-btn rv-full-exit', '✕', 'Leave full screen (Esc or F)', function () { setFull(false); });
    S.fullExit.setAttribute('aria-label', 'Leave full screen');
    root.appendChild(S.fullExit);

    document.body.appendChild(root);
    S.root = root;
    S.top = top;
    placeVerdict();
    if (PHONE && PHONE.addListener) PHONE.addListener(placeVerdict);
    if (SHORT && SHORT.addListener) SHORT.addListener(placeVerdict);
    setTool(S.tool);

    // Fingers on the picture: two pinch and pan, one pans (or, at fit size,
    // swipes to the next version) while the pen is off. Capture phase, so a
    // second finger is known before the canvas's penDown would start a line.
    ['pointerdown', 'pointermove', 'pointerup', 'pointercancel'].forEach(function (ev) {
      S.stage.addEventListener(ev, onTouch, true);
      S.stageB.addEventListener(ev, onTouch, true);
    });
    // Compare: the two sides pan together, whichever one is moved.
    S.stage.addEventListener('scroll', function () { syncScroll(S.stage, S.stageB); });
    S.stageB.addEventListener('scroll', function () { syncScroll(S.stageB, S.stage); });

    S.canvas.addEventListener('pointerdown', penDown);
    S.canvas.addEventListener('pointermove', penMove);
    S.canvas.addEventListener('pointerup', penUp);
    S.canvas.addEventListener('pointercancel', penUp);
    // Ctrl + wheel zooms, plain wheel scrolls the picture as any page would.
    var wheel = function (e) {
      if (!e.ctrlKey) return;
      e.preventDefault();
      zoomStep(e.deltaY < 0 ? 1 : -1);
    };
    S.stage.addEventListener('wheel', wheel, { passive: false });
    S.stageB.addEventListener('wheel', wheel, { passive: false });
    S.root.classList.toggle('rv-info-off', !S.infoOn);
    S.infoBtn.classList.toggle('is-on', S.infoOn);
    S.infoBtn.setAttribute('aria-pressed', S.infoOn ? 'true' : 'false');
    document.addEventListener('keydown', onKey, true);
    window.addEventListener('resize', onResize);
    window.addEventListener('orientationchange', onTurn);
    document.addEventListener('fullscreenchange', onFsChange);
    document.addEventListener('webkitfullscreenchange', onFsChange);
    // The list of notes waiting grows and shrinks under the picture: refit,
    // or a fitted picture spills into scroll bars.
    if (window.ResizeObserver) {
      S.stageWatch = new ResizeObserver(function () { onResize(); });
      S.stageWatch.observe(S.stage);
      S.stageWatch.observe(S.stageB);
    }
  }

  function buildTools() {
    var bar = el('div', 'rv-tools');
    bar.setAttribute('aria-label', 'Drawing tools');

    S.penBtn = btn('rv-tool is-on', '✎', 'Pen — draw on the version (P)', function () {
      setTool(S.tool === 'pen' ? null : 'pen');
    });
    bar.appendChild(S.penBtn);
    // THE PIN (David, 2026-11-19, "like Frame.io"): click the picture to drop a
    // numbered pin for this frame's note, then type the note.
    S.pinBtn = btn('rv-tool rv-pin-tool', '📍', 'Pin — click the picture to mark the spot, then write the note (N)',
                   function () { setTool(S.tool === 'pin' ? null : 'pin'); });
    bar.appendChild(S.pinBtn);
    bar.appendChild(el('span', 'rv-tools-gap'));

    S.swatches = [];
    COLORS.forEach(function (c) {
      var b = btn('rv-swatch' + (c === S.color ? ' is-on' : ''), undefined, 'Draw in this colour', function () {
        S.color = c;
        S.swatches.forEach(function (s) { s.classList.toggle('is-on', s === b); });
        setTool('pen');
      });
      b.style.background = c;
      b.setAttribute('aria-label', 'Colour ' + c);
      S.swatches.push(b);
      bar.appendChild(b);
    });
    bar.appendChild(el('span', 'rv-tools-gap'));

    S.sizeBtns = [];
    SIZES.forEach(function (sz) {
      var b = btn('rv-tool rv-size' + (sz.px === S.size ? ' is-on' : ''), undefined, sz.name + ' line', function () {
        S.size = sz.px;
        S.sizeBtns.forEach(function (s) { s.classList.toggle('is-on', s === b); });
        setTool('pen');
      });
      var dot = el('span', 'rv-size-dot');
      dot.style.width = dot.style.height = Math.min(sz.px + 2, 16) + 'px';
      b.appendChild(dot);
      S.sizeBtns.push(b);
      bar.appendChild(b);
    });
    bar.appendChild(el('span', 'rv-tools-gap'));

    bar.appendChild(btn('rv-tool', '↶', 'Undo the last line, then the pin (Ctrl+Z)', undoStroke));
    bar.appendChild(btn('rv-tool', '🗑', 'Clear the drawing and pin on this frame', function () {
      var d = curDraft(false);
      if (!d || (!d.strokes.length && !d.pin)) return;
      if (window.confirm('Clear the drawing and pin on this frame? Its text stays.')) clearDrawing();
    }));
    return bar;
  }

  /** Play, step, scrub, speed, loop, frame rate. Hidden for a picture. */
  function buildTransport() {
    var t = el('div', 'rv-transport');
    t.hidden = true;

    S.scrub = el('input', 'rv-scrub');
    S.scrub.type = 'range';
    S.scrub.min = '0';
    S.scrub.step = '1';
    S.scrub.value = '0';
    S.scrub.setAttribute('aria-label', 'Frame');
    S.scrub.addEventListener('input', function () { pause(); seekFrame(parseInt(S.scrub.value, 10)); });
    // Where the notes are, over the scrubber: published ones and the ones
    // waiting, each a click away (David, 2026-11-19).
    var track = el('div', 'rv-scrub-wrap');
    S.marks = el('div', 'rv-marks');
    track.appendChild(S.marks);
    track.appendChild(S.scrub);
    t.appendChild(track);

    var row = el('div', 'rv-transport-row');
    row.appendChild(btn('rv-btn', '⏮', 'First frame (Home)', function () { pause(); seekFrame(0); }));
    row.appendChild(btn('rv-btn', '◀︎|', 'One frame back (← or ,)', function () { stepFrame(-1); }));
    S.playBtn = btn('rv-btn rv-play', '▶', 'Play / pause (Space)', togglePlay);
    row.appendChild(S.playBtn);
    row.appendChild(btn('rv-btn', '|▶︎', 'One frame forward (→ or .)', function () { stepFrame(1); }));
    row.appendChild(btn('rv-btn', '⏭', 'Last frame (End)', function () { pause(); seekFrame(clkLast()); }));

    S.counter = el('span', 'rv-counter', '');
    row.appendChild(S.counter);

    row.appendChild(el('span', 'rv-transport-gap'));

    S.speedBtns = [];
    var speeds = el('div', 'rv-speeds');
    speeds.setAttribute('aria-label', 'Playback speed');
    SPEEDS.forEach(function (sp) {
      var b = btn('rv-speed' + (sp === S.speed ? ' is-on' : ''), (sp < 1 ? String(sp).replace(/^0/, '') : sp) + '×',
                  'Play at ' + sp + '×', function () { setSpeed(sp); });
      b.setAttribute('data-speed', String(sp));
      S.speedBtns.push(b);
      speeds.appendChild(b);
    });
    row.appendChild(speeds);

    S.loopBtn = btn('rv-btn rv-loop is-on', '⟲', 'Loop (L)', function () { setLoop(!S.loop); });
    row.appendChild(S.loopBtn);

    S.muteBtn = btn('rv-btn', '🔇', 'Sound on / off (M)', toggleMute);
    row.appendChild(S.muteBtn);

    var rate = el('label', 'rv-rate');
    S.rate = el('select', 'rv-pick');
    S.rate.title = 'Frames per second. The browser cannot read it from the file, so say it here.';
    RATES.forEach(function (r) {
      var o = el('option', '', String(r));
      o.value = String(r);
      if (r === S.fps) o.selected = true;
      S.rate.appendChild(o);
    });
    S.rate.addEventListener('change', function () {
      S.fps = parseFloat(S.rate.value);
      try { window.localStorage.setItem(RATE_KEY, String(S.fps)); } catch (err) { /* fine */ }
      // A note is kept by frame NUMBER, which a new rate would quietly move to
      // another picture; each note's time finds its picture again.
      syncBox();
      rekeyDrafts();
      frameMeta();
      tick();
      changed();
    });
    rate.appendChild(S.rate);
    rate.appendChild(document.createTextNode(' fps'));
    row.appendChild(rate);

    t.appendChild(row);
    return t;
  }

  function buildCompose() {
    // ⚠ board-review-form / board-review-box / board-review-thumbs ARE
    // assets/review-files.js's hooks: pasting an image into the box, picking
    // or dropping files on the form, and the thumbnails with an ×, exactly as
    // the "Make a review" form in the panel does it (David, 2026-10-29: "the
    // option to attach images the same way the side panel works in spell").
    var f = el('form', 'rv-compose board-review-form');
    S.form = f;
    S.draftsEl = el('div', 'rv-drafts');
    S.draftsEl.hidden = true;
    f.appendChild(S.draftsEl);
    S.box = el('textarea', 'rv-box board-review-box');
    S.box.rows = 2;
    S.box.placeholder = 'Write the note for this frame… paste an image straight in, type @ to name somebody';
    f.appendChild(S.box);

    var thumbs = el('div', 'board-review-thumbs');
    thumbs.hidden = true;
    f.appendChild(thumbs);

    var row = el('div', 'rv-compose-row');
    var attach = el('label', 'rv-attach', 'Attach files');
    attach.title = 'Pictures or files to go with the review. You can also paste or drop them here.';
    var input = el('input');
    input.type = 'file';
    input.name = 'attachments[]';
    input.multiple = true;
    input.setAttribute('data-no-drop', '');   // review-files.js keeps the list, not dropzone.js
    attach.appendChild(input);
    row.appendChild(attach);
    S.drawSay = el('span', 'muted small rv-draw-say', '');
    row.appendChild(S.drawSay);
    S.err = el('span', 'err small rv-err', '');
    row.appendChild(S.err);
    S.post = el('button', 'primary rv-post', 'Post review');
    S.post.type = 'submit';
    row.appendChild(S.post);
    f.appendChild(row);

    f.addEventListener('submit', function (e) { e.preventDefault(); post(); });
    // Writing stops the video on the frame the note is about.
    S.box.addEventListener('focus', function () { if (running()) pause(); });
    var typed = function () {
      if (S.busy) return;
      var was = draftList().length;
      syncBox();
      pruneDrafts();
      saveDrafts(false);
      if (draftList().length !== was) changed(); else { renderDrafts(); postLabel(); }
    };
    S.box.addEventListener('input', typed);
    S.box.addEventListener('change', typed);
    S.box.addEventListener('blur', function () { typed(); renderDrafts(); marks(); });

    // The same @ picker as every other box on the task, offered the same people.
    var json = S.pane.querySelector('.board-comment-people');
    if (json && window.animaMentions) {
      var people = [];
      try { people = JSON.parse(json.textContent || '[]'); } catch (err) { people = []; }
      window.animaMentions.attach(S.box, people);
    }
    return f;
  }

  // --- the version on screen ----------------------------------------------------

  function load() {
    var v = S.versions[S.idx];
    stopMedia();
    if (S.media) S.media.remove();
    S.media = null;
    S.pick.value = String(S.idx);
    S.nameEl.textContent = v.name;
    S.nameEl.title = v.name;
    if (S.dl) {
      S.dl.href = v.src + (v.src.indexOf('?') === -1 ? '?' : '&') + 'download=1';
      if (v.name) S.dl.setAttribute('download', v.name);
    }
    S.notesTitle.textContent = 'Review notes on ' + v.label;
    showNotes();
    S.status.hidden = false;
    S.status.textContent = 'Loading ' + v.label + '…';
    S.frame.hidden = true;
    transportShown();
    syncPicks();

    var m;
    var ready = function (w, h) {
      if (!S || S.media !== m) return;   // moved on while it loaded
      S.w = w;
      S.h = h;
      S.canvas.width = w;
      S.canvas.height = h;
      S.frame.hidden = false;
      S.status.hidden = true;
      layout();
      paint();
      roles();
      info();
      if (v.video) {
        frameMeta();
        // Opened from a note in the list: go to its frame.
        if (S.pendingFrame !== null) { var pf = S.pendingFrame; S.pendingFrame = null; seekFrame(pf); }
        tick();
      }
      bindBox();
      marks();
    };

    if (v.video) {
      m = document.createElement('video');
      m.className = 'rv-media';
      m.preload = 'auto';
      m.playsInline = true;
      // The attributes too: older iPhones read only these, and without them
      // a video jumps to the phone's own full-screen player on Play.
      m.setAttribute('playsinline', '');
      m.setAttribute('webkit-playsinline', '');
      m.muted = true;   // sound is one click away; a review room is often shared
      m.loop = S.loop;
      m.playbackRate = S.speed;
      m.addEventListener('loadedmetadata', function () { ready(m.videoWidth, m.videoHeight); });
      m.addEventListener('play', onPlayState);
      m.addEventListener('pause', onPlayState);
      m.addEventListener('seeked', tick);
      // Also while playing: requestVideoFrameCallback goes quiet in a tab the
      // browser is not drawing, and the counter must not freeze with it.
      m.addEventListener('timeupdate', function () { tick(); });
      m.addEventListener('ended', onPlayState);
      m.addEventListener('error', function () {
        if (S && S.media === m) {
          S.status.textContent = 'This browser cannot play that file. A .mov in ProRes is the usual '
            + 'reason: export it as an H.264 .mp4 and upload that.';
        }
      });
    } else {
      m = new Image();
      m.className = 'rv-media';
      m.alt = v.name;
      m.addEventListener('load', function () { ready(m.naturalWidth, m.naturalHeight); });
      m.addEventListener('error', function () {
        if (S && S.media === m) S.status.textContent = 'That version could not be loaded. It may be missing from the server.';
      });
    }
    S.media = m;
    S.frame.insertBefore(m, S.canvas);
    m.src = v.src;
    S.pinSig = '';
    if (!v.video) S.pendingFrame = null;
    bindBox();
    renderDrafts();
    marks();
    drawState();
    muteLabel();
  }

  /** The notes on this version, as the pane drew them. */
  function showNotes() {
    var v = S.versions[S.idx];
    var src = S.pane.querySelector('#vr' + v.id);
    S.notes.innerHTML = '';
    // WHAT CHANGED, the uploader's words for this version, on top (David,
    // 2026-12-23: "the what changed section should appear in the review screen
    // somewhere so it's easier for the supervisors and director"). Copied from the
    // version's row in the pane, @names already drawn as they are there.
    var said = S.pane.querySelector('#v' + v.id + ' .version-note');
    if (said && said.textContent.trim() !== '') {
      var box = el('div', 'rv-changed');
      box.appendChild(el('div', 'rv-changed-head', 'What changed in ' + v.label));
      var body = said.cloneNode(true);
      body.className = 'rv-changed-text';
      box.appendChild(body);
      S.notes.appendChild(box);
    }
    // EVERY OPEN NOTE, FROM EVERY VERSION, next (David, 2026-12-23): the list
    // includes/note_checks.php draws in the pane, with the artist's and the
    // supervisor's ticks and, for a reviewer, Confirm and Reopen. Below it, the
    // notes on the version on screen, as before.
    var follow = S.pane.querySelector('.note-follow');
    if (follow) S.notes.appendChild(follow.cloneNode(true));
    if (!src) {
      S.notes.appendChild(el('p', 'muted small', 'No review notes on ' + v.label + ' yet.'));
    } else {
      S.notes.appendChild(notesCopy(src));
    }
    // EVERY OTHER VERSION'S NOTES BELOW, newest first (David, 2026-12-23: "I still
    // only see the latest note linked to the latest version, but not all of the
    // notes"). Each under its version's name; a click on one goes to that version
    // and its frame. Only the version on screen gives the pins and marks over the
    // picture (readPublished() leaves .rv-other out), since they belong to its pixels.
    var others = 0;
    S.versions.forEach(function (o, i) {
      if (i === S.idx) return;
      var os = S.pane.querySelector('#vr' + o.id);
      if (!os || !os.querySelector('.version-review')) return;
      var box = el('div', 'rv-other');
      box.setAttribute('data-idx', String(i));
      box.appendChild(el('div', 'rv-other-head', 'Notes on ' + o.label));
      box.appendChild(notesCopy(os));
      S.notes.appendChild(box);
      others++;
    });
    if (others) S.notes.scrollTop = 0; else S.notes.scrollTop = S.notes.scrollHeight;
    readPublished();
  }

  /** A version's notes, copied from the pane for the side panel. */
  function notesCopy(src) {
    var copy = src.cloneNode(true);
    copy.hidden = false;
    copy.removeAttribute('id');
    var t = copy.querySelector('.version-reviews-title');
    if (t) t.remove();
    // Ids belong to the pane's copy; two of each would confuse a #link.
    copy.querySelectorAll('[id]').forEach(function (n) { n.removeAttribute('id'); });
    return copy;
  }

  /**
   * The notes on this version as things with a place: their #number, their
   * frame and their pin (migration 105, drawn by board_versions_html() as
   * data-*). A note from before 105 still says its frame in its text, "Frame 12
   * (00:00:00:11) — …", which is read instead, so old notes jump to their frame too.
   */
  function readPublished() {
    S.published = [];
    S.pinSig = '';
    var n = 0;
    // A note on another version (below, in .rv-other) goes to that version instead.
    S.notes.querySelectorAll('.rv-other .version-review').forEach(function (node) {
      var box = node.closest('.rv-other');
      var fa = node.getAttribute('data-frame');
      var f = fa !== null && fa !== '' ? parseInt(fa, 10) : null;
      if (f === null) {
        var b = node.querySelector(':scope > .comment-body');
        var m = /^\s*Frame (\d+) \(/.exec(b ? b.textContent : '');
        if (m) f = parseInt(m[1], 10) - 1;
      }
      node.classList.add('rv-note-jump');
      node.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('a, button, img, video, input, textarea, select')) return;
        var i = parseInt(box.getAttribute('data-idx'), 10);
        if (isNaN(i) || i === S.idx) return;
        S.pendingFrame = f;
        go(i);
      });
    });
    S.notes.querySelectorAll('.version-review').forEach(function (node) {
      if (node.closest('.rv-other')) return;
      n++;
      var no = parseInt(node.getAttribute('data-note-no'), 10) || n;
      var fa = node.getAttribute('data-frame');
      var f = fa !== null && fa !== '' ? parseInt(fa, 10) : null;
      if (f === null) {
        var body = node.querySelector(':scope > .comment-body');   // the note's, not a reply's
        var m = /^\s*Frame (\d+) \(/.exec(body ? body.textContent : '');
        if (m) f = parseInt(m[1], 10) - 1;
      }
      var x = parseFloat(node.getAttribute('data-pin-x')), y = parseFloat(node.getAttribute('data-pin-y'));
      var p = { no: no, frame: f, x: isFinite(x) ? x : null, y: isFinite(y) ? y : null, el: node };
      S.published.push(p);
      node.classList.toggle('rv-note-jump', f !== null || p.x !== null);
      node.addEventListener('mouseenter', function () { highlight(no, true); });
      node.addEventListener('mouseleave', function () { highlight(no, false); });
      node.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('a, button, img, video, input, textarea, select')) return;
        jumpTo(p);
      });
    });
    marks();
    paint();
  }

  /** A note's frame, with its pin lit. */
  function jumpTo(p) {
    if (p.frame !== null && isVideo()) {
      pause();
      seekFrame(p.frame);
    }
    S.pinSig = '';
    paint();
    highlight(p.no, true);
  }

  /** Light a note and its pin together, so either one finds the other. */
  function highlight(no, on) {
    if (!S) return;
    S.published.forEach(function (p) { p.el.classList.toggle('is-hl', on && p.no === no); });
    S.pinLayer.querySelectorAll('.rv-pin.is-pub').forEach(function (pin) {
      pin.classList.toggle('is-hl', on && pin.getAttribute('data-no') === String(no));
    });
  }

  /** The published notes' pins on the frame on screen, and the waiting note's. */
  function pins() {
    if (!S || !S.pinLayer) return;
    var list = [];
    var playing = running();
    if (!playing && S.w) {
      var f = isVideo() ? curFrame() : null;
      S.published.forEach(function (p) {
        if (p.x === null) return;
        if (isVideo() ? p.frame === f : true) list.push({ no: p.no, x: p.x, y: p.y, pub: true });
      });
      var d = curDraft(false);
      if (d && d.pin) list.push({ no: draftNo(curVid(), curKey()), x: d.pin.x, y: d.pin.y, pub: false });
    }
    var sig = JSON.stringify(list);
    if (sig === S.pinSig) return;
    S.pinSig = sig;
    S.pinLayer.innerHTML = '';
    list.forEach(function (p) {
      var pin = el('button', 'rv-pin ' + (p.pub ? 'is-pub' : 'is-draft'));
      pin.type = 'button';
      pin.style.left = (p.x * 100) + '%';
      pin.style.top = (p.y * 100) + '%';
      pin.setAttribute('data-no', String(p.no));
      pin.title = p.pub ? 'Note #' + p.no : 'Your note #' + p.no + ', not published yet';
      pin.appendChild(el('span', 'rv-pin-no', String(p.no)));
      if (p.pub) {
        pin.addEventListener('mouseenter', function () { highlight(p.no, true); });
        pin.addEventListener('mouseleave', function () { highlight(p.no, false); });
        pin.addEventListener('click', function () {
          highlight(p.no, true);
          var hit = S.published.filter(function (q) { return q.no === p.no; })[0];
          if (!hit) return;
          // On a narrow screen the notes are behind a button: open them.
          if (S.notesBtn && window.getComputedStyle(S.notesBtn).display !== 'none'
              && !S.root.classList.contains('rv-notes-open')) S.notesBtn.click();
          hit.el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        });
      } else {
        pin.addEventListener('click', function () { if (S.box) S.box.focus(); });
      }
      S.pinLayer.appendChild(pin);
    });
  }

  /** Ticks over the scrubber: every note with a frame, published or waiting. */
  function marks() {
    if (!S || !S.marks) return;
    S.marks.innerHTML = '';
    if (!isVideo()) return;
    var last = clkLast();
    if (!last) return;
    var add = function (frame, cls, label, title, fn) {
      var m = btn('rv-mark ' + cls, label, title, fn);
      var at = Math.max(0, Math.min(1, frame / last));
      // The thumb's own half-width (8px) each side, so a mark sits over the thumb at that frame.
      m.style.left = 'calc(8px + (100% - 16px) * ' + at.toFixed(5) + ')';
      S.marks.appendChild(m);
    };
    S.published.forEach(function (p) {
      if (p.frame === null) return;
      add(p.frame, 'is-pub', String(p.no), 'Note #' + p.no + ' · ' + timecode(p.frame), function () { jumpTo(p); });
    });
    var vid = curVid();
    draftList().forEach(function (x) {
      if (x.vid !== vid || x.d.frame === null) return;
      var no = draftNo(x.vid, x.key);
      add(x.d.frame, 'is-draft', String(no), 'Your note #' + no + ', not published · ' + timecode(x.d.frame),
          function () { goToDraft(x.vid, x.key, false); });
    });
  }

  function go(i) {
    if (!S || i < 0 || i >= S.versions.length || i === S.idx) { if (S) S.pick.value = String(S.idx); return; }
    // A note belongs to the version it was made on, and waits there: nothing
    // is lost by looking at another one.
    syncBox();
    // Compare: the other side stops with it and waits on the same frame.
    if (S.cmp) pause();
    S.live = null;
    S.liveDraft = null;
    S.idx = i;
    S.fitted = true;
    load();
  }

  function isVideo() { return !!(S && S.media && S.media.tagName === 'VIDEO'); }

  // --- the transport --------------------------------------------------------------
  //
  // Frame N is the picture shown from N/fps to (N+1)/fps. A seek aims at the
  // MIDDLE of that span, because aiming at its first instant lands on the
  // previous frame as often as not once the float rounding is done.

  function frameAt(t) { return Math.max(0, Math.floor(t * S.fps + 0.001)); }
  /** The frame of the version under review: what a note, a drawing and a pin are kept by. */
  function curFrame() { return isVideo() ? frameAt(S.media.currentTime) : 0; }
  function lastOf(m) {
    var d = m ? m.duration : 0;
    return isFinite(d) && d > 0 ? Math.max(0, Math.ceil(d * S.fps) - 1) : 0;
  }
  function lastFrame() { return isVideo() ? lastOf(S.media) : 0; }

  // THE CLOCK. One transport drives everything (David, 2026-12-23, Compare: one
  // set of controls for both films, frame-locked). Normally that is simply the
  // film under review. In Compare it is the LONGER of the two films, so the
  // scrubber reaches the end of both; the other one follows it (follow()) and
  // holds its last frame once it runs out. A still beside a film: the film.
  // Both start at 0, so frame N is the same moment on either side.
  function clk() {
    var a = isVideo() ? S.media : null;
    var c = S.cmp;
    var b = (c && c.ready && c.media && c.media.tagName === 'VIDEO') ? c.media : null;
    if (!b) return a;
    if (!a) return b;
    return lastOf(b) > lastOf(a) ? b : a;
  }
  function clkFrame() { var m = clk(); return m ? frameAt(m.currentTime) : 0; }
  function clkLast() { return lastOf(clk()); }
  function running() { var m = clk(); return !!(m && !m.paused && !m.ended); }

  /** Every film on screen: one, or two in Compare. */
  function eachVideo(fn) {
    if (isVideo()) fn(S.media);
    var c = S.cmp;
    if (c && c.ready && c.media && c.media.tagName === 'VIDEO') fn(c.media);
  }

  /**
   * Sound comes from one side only: the film under review, or the other side's
   * film when this one is a still. Only the clock loops; a follower is moved by it.
   */
  function soundEl() { return isVideo() ? S.media : clk(); }
  function roles() {
    if (!S) return;
    var m = clk(), snd = soundEl();
    eachVideo(function (v) {
      v.loop = v === m ? S.loop : false;
      v.playbackRate = S.speed;
      if (v !== snd) v.muted = true;
    });
    muteLabel();
  }

  /**
   * The follower kept on the clock's frame. While playing it plays too, and is
   * only put right when it drifts more than two frames (a seek every frame
   * would stutter). Past its own end it waits on its last frame.
   */
  function follow() {
    if (!S || !S.cmp) return;
    var m = clk();
    if (!m) return;
    var t = m.currentTime, on = !m.paused && !m.ended, half = 0.5 / S.fps;
    eachVideo(function (v) {
      if (v === m || !isFinite(v.duration)) return;
      var end = Math.max(0, v.duration - half);
      var want = Math.min(t, end);
      if (on && t < end) {
        if (v.paused) {
          v.currentTime = want;
          var p = v.play();
          if (p && p.catch) p.catch(function () {});
        } else if (Math.abs(v.currentTime - want) > 2 / S.fps) {
          v.currentTime = want;
        }
      } else {
        if (!v.paused) v.pause();
        if (Math.abs(v.currentTime - want) > half / 2 && !v.seeking) v.currentTime = want;
      }
    });
  }

  function seekFrame(n) {
    var m = clk();
    if (!m) return;
    n = Math.max(0, Math.min(clkLast(), n));
    m.currentTime = (n + 0.5) / S.fps;
    tick(n);
  }

  function stepFrame(d) {
    if (!clk()) return;
    pause();
    seekFrame(clkFrame() + d);
  }

  function pause() {
    var m = clk();
    if (m && !m.paused) m.pause();
    follow();
  }

  function togglePlay() {
    var m = clk();
    if (!m) return;
    if (m.paused) {
      if (m.ended || clkFrame() >= clkLast()) m.currentTime = 0;
      var p = m.play();
      if (p && p.catch) p.catch(function () {});
    } else {
      m.pause();
    }
  }

  function setSpeed(sp) {
    S.speed = sp;
    eachVideo(function (v) { v.playbackRate = sp; });
    S.speedBtns.forEach(function (b) { b.classList.toggle('is-on', parseFloat(b.getAttribute('data-speed')) === sp); });
  }

  function setLoop(on) {
    S.loop = on;
    roles();
    S.loopBtn.classList.toggle('is-on', on);
  }

  function toggleMute() {
    var v = soundEl();
    if (!v) return;
    v.muted = !v.muted;
    muteLabel();
  }

  function muteLabel() {
    if (!S.muteBtn) return;
    var v = soundEl();
    var muted = !v || v.muted;
    S.muteBtn.textContent = muted ? '🔇' : '🔊';
    S.muteBtn.classList.toggle('is-on', !muted);
  }

  function onPlayState() {
    if (!S) return;
    var m = clk();
    if (!m) return;
    var playing = !m.paused && !m.ended;
    S.playBtn.textContent = playing ? '❚❚' : '▶';
    if (playing) loop(); else tick();
    paint();
  }

  /**
   * While it plays, the counter follows the picture on screen, frame by frame.
   * One chain at a time: each start retires the one before (loopGen), since in
   * Compare both films' play events come here.
   */
  function loop() {
    var m = clk();
    if (!S || !m || m.paused) return;
    var gen = S.loopGen = S.loopGen + 1;
    var next = function () {
      if (!S || S.loopGen !== gen || clk() !== m || m.paused) return;
      if (m.requestVideoFrameCallback) {
        m.requestVideoFrameCallback(function (now, meta) {
          if (!S || S.loopGen !== gen) return;
          tick(frameAt(meta.mediaTime));
          next();
        });
      } else {
        tick();
        window.requestAnimationFrame(next);
      }
    };
    next();
  }

  function frameMeta() {
    if (!clk()) return;
    S.scrub.max = String(clkLast());
    marks();
  }

  /** HH:MM:SS:FF, the way an editor says it. */
  function timecode(n) {
    var fpsWhole = Math.round(S.fps);
    var secs = Math.floor(n / fpsWhole);
    var ff = n % fpsWhole;
    var pad = function (x) { return (x < 10 ? '0' : '') + x; };
    return pad(Math.floor(secs / 3600)) + ':' + pad(Math.floor(secs / 60) % 60) + ':' + pad(secs % 60) + ':' + pad(ff);
  }

  /** Draw the counter and scrubber for frame n (or wherever the video is). */
  function tick(n) {
    if (!S) return;   // a late event from a film of a viewer since closed
    var m = clk();
    if (!m) { info(); return; }
    if (typeof n !== 'number') n = frameAt(m.currentTime);
    follow();
    var last = clkLast();
    S.counter.textContent = 'Frame ' + (n + 1) + ' / ' + (last + 1) + '  ·  ' + timecode(n);
    if (document.activeElement !== S.scrub) S.scrub.value = String(n);
    bindBox();
    paint();
    info(n);
  }

  // --- zoom -------------------------------------------------------------------------

  function fitScale() { return fitOf(S.stage, S.w, S.h); }

  function fitOf(stage, pw, ph) {
    // The stage's own padding is the air round the picture (16px a side on a
    // computer, as before). Read, not assumed: full screen has none, so every
    // pixel goes to the picture (David, 2026-12-16), and a turned phone less.
    var cs = window.getComputedStyle(stage);
    var w = stage.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
    var h = stage.clientHeight - (parseFloat(cs.paddingTop) || 0) - (parseFloat(cs.paddingBottom) || 0);
    return Math.max(0.05, Math.min(w / pw, h / ph));
  }

  function layout() {
    if (!S) return;
    if (S.w) {
      if (S.fitted) S.scale = fitScale();
      var w = Math.round(S.w * S.scale) + 'px', h = Math.round(S.h * S.scale) + 'px';
      S.frame.style.width = w;
      S.frame.style.height = h;
      S.pct.textContent = Math.round(S.scale * 100) + '%';
      // A picture too small to read it on (two stacked on a phone): the
      // overlay would cover all of it, so it steps aside.
      S.info.classList.toggle('is-small', S.w * S.scale < 200 || S.h * S.scale < 110);
    }
    // Compare: the other side zooms with this one. Both start fitted to their
    // own half; zooming in on one zooms the other by the same amount, so two
    // files of different sizes still show the same part of the shot.
    var c = S.cmp;
    if (c && c.w) {
      var fb = fitOf(S.stageB, c.w, c.h);
      var sb = (S.fitted || !S.w) ? fb : fb * S.scale / fitScale();
      S.frameB.style.width = Math.round(c.w * sb) + 'px';
      S.frameB.style.height = Math.round(c.h * sb) + 'px';
      S.infoB.classList.toggle('is-small', c.w * sb < 200 || c.h * sb < 110);
      syncScroll(S.stage, S.stageB);
    }
  }

  function setScale(s) {
    if (!S || !S.w) return;
    // Keep the middle of what you were looking at in the middle.
    var st = S.stage;
    var cx = (st.scrollLeft + st.clientWidth / 2) / S.scale;
    var cy = (st.scrollTop + st.clientHeight / 2) / S.scale;
    S.fitted = false;
    S.scale = Math.max(0.05, Math.min(8, s));
    layout();
    st.scrollLeft = cx * S.scale - st.clientWidth / 2;
    st.scrollTop = cy * S.scale - st.clientHeight / 2;
  }

  function zoomStep(d) {
    if (!S || !S.w) return;
    var cur = S.scale, nextZ = cur;
    if (d > 0) { for (var i = 0; i < ZOOMS.length; i++) if (ZOOMS[i] > cur + 0.001) { nextZ = ZOOMS[i]; break; } }
    else { for (var j = ZOOMS.length - 1; j >= 0; j--) if (ZOOMS[j] < cur - 0.001) { nextZ = ZOOMS[j]; break; } }
    setScale(nextZ);
  }

  function onResize() { if (S && S.fitted) layout(); }

  // --- compare two versions side by side (David, 2026-12-23) ---------------------------
  //
  // "Let's have a way to see and compare side by side versions by picking them in
  // a selector and putting them side by side." The left side is always the
  // version being reviewed: the pen, the pins, the review box, the notes and
  // Approve / Retake stay about it, and its heading says "Reviewing". The right
  // side is for looking only, with no canvas at all, so nothing can be drawn on
  // it or posted against it by mistake. One transport drives both (clk() and
  // follow() above), the zoom and the panning are shared (layout(), syncScroll()).
  //
  // The second film is only fetched when Compare is turned on, through the same
  // attachment.php link the pane already gives, and dropped when it is turned off.

  /** A side's heading: whose side it is, and which version is on it. */
  function buildColHead(isA) {
    var h = el('div', 'rv-col-head' + (isA ? ' is-review' : ''));
    h.appendChild(el('span', 'rv-col-role', isA ? 'Reviewing' : 'Compare · view only'));
    var pick = el('select', 'rv-pick rv-col-pick');
    pick.setAttribute('aria-label', isA ? 'Version being reviewed' : 'Version to compare with');
    S.versions.forEach(function (v, i) {
      var o = el('option', '', v.label + (v.current ? ' (current)' : ''));
      o.value = String(i);
      pick.appendChild(o);
    });
    pick.addEventListener('change', function () {
      var i = parseInt(pick.value, 10);
      if (isA) go(i); else cmpGo(i);
    });
    h.appendChild(pick);
    if (isA) S.pickA = pick; else S.pickB = pick;
    return h;
  }

  function syncPicks() {
    if (!S) return;
    S.pick.value = String(S.idx);
    if (S.pickA) S.pickA.value = String(S.idx);
    if (S.pickB && S.cmp) S.pickB.value = String(S.cmp.idx);
  }

  /** The transport, when there is a film on either side. */
  function transportShown() {
    var a = S.versions[S.idx], c = S.cmp;
    S.transport.hidden = !((a && a.video) || (c && S.versions[c.idx].video));
  }

  function setCompare(on) {
    if (!S || S.versions.length < 2 || !!S.cmp === !!on) return;
    pause();
    if (on) {
      // Beside it: the version before this one, or the one after for the oldest.
      var b = S.idx + 1 < S.versions.length ? S.idx + 1 : S.idx - 1;
      S.cmp = { idx: b, media: null, ready: false, w: 0, h: 0 };
    } else {
      cmpStop();
      S.cmp = null;
    }
    var cmp = !!S.cmp;
    S.root.classList.toggle('rv-comparing', cmp);
    S.colB.hidden = !cmp;
    S.headA.hidden = !cmp;
    S.cmpBtn.classList.toggle('is-on', cmp);
    S.cmpBtn.setAttribute('aria-pressed', cmp ? 'true' : 'false');
    if (cmp) cmpLoad();
    syncPicks();
    transportShown();
    roles();
    frameMeta();
    S.fitted = true;
    layout();
    tick();
  }

  function cmpGo(i) {
    if (!S || !S.cmp || i < 0 || i >= S.versions.length) return;
    pause();
    S.cmp.idx = i;
    cmpLoad();
    syncPicks();
  }

  function cmpStop() {
    var c = S && S.cmp;
    if (!c || !c.media) return;
    if (c.media.tagName === 'VIDEO') {
      c.media.pause();
      c.media.removeAttribute('src');
      c.media.load();
    }
    c.media.remove();
    c.media = null;
    c.ready = false;
    c.w = c.h = 0;
  }

  function cmpLoad() {
    var c = S.cmp, v = S.versions[c.idx];
    cmpStop();
    S.frameB.hidden = true;
    S.statusB.hidden = false;
    S.statusB.textContent = 'Loading ' + v.label + '…';
    var m;
    var ready = function (w, h) {
      if (!S || S.cmp !== c || c.media !== m) return;   // moved on while it loaded
      c.w = w;
      c.h = h;
      c.ready = true;
      S.frameB.hidden = false;
      S.statusB.hidden = true;
      transportShown();
      roles();
      frameMeta();
      layout();
      tick();
    };
    if (v.video) {
      m = document.createElement('video');
      m.className = 'rv-media';
      m.preload = 'auto';
      m.playsInline = true;
      m.setAttribute('playsinline', '');
      m.setAttribute('webkit-playsinline', '');
      m.muted = true;
      m.playbackRate = S.speed;
      m.addEventListener('loadedmetadata', function () { ready(m.videoWidth, m.videoHeight); });
      m.addEventListener('play', onPlayState);
      m.addEventListener('pause', onPlayState);
      m.addEventListener('ended', onPlayState);
      m.addEventListener('seeked', function () { tick(); });
      m.addEventListener('timeupdate', function () { tick(); });
      m.addEventListener('error', function () {
        if (S && S.cmp === c && c.media === m) {
          S.statusB.textContent = 'This browser cannot play ' + v.label + '. A .mov in ProRes is the usual reason.';
        }
      });
    } else {
      m = new Image();
      m.className = 'rv-media';
      m.alt = v.name;
      m.addEventListener('load', function () { ready(m.naturalWidth, m.naturalHeight); });
      m.addEventListener('error', function () {
        if (S && S.cmp === c && c.media === m) S.statusB.textContent = v.label + ' could not be loaded.';
      });
    }
    c.media = m;
    S.frameB.insertBefore(m, S.infoB);
    m.src = v.src;
    transportShown();
  }

  /** Compare: the other side shows the same part of the shot, whichever side was moved. */
  function syncScroll(from, to) {
    if (!S || !S.cmp || S.scrollLock === to) return;
    var fx = from.scrollWidth > from.clientWidth ? from.scrollLeft / (from.scrollWidth - from.clientWidth) : 0;
    var fy = from.scrollHeight > from.clientHeight ? from.scrollTop / (from.scrollHeight - from.clientHeight) : 0;
    S.scrollLock = from;   // the scroll event this causes on the other side is ours
    to.scrollLeft = fx * (to.scrollWidth - to.clientWidth);
    to.scrollTop = fy * (to.scrollHeight - to.clientHeight);
    window.requestAnimationFrame(function () { if (S && S.scrollLock === from) S.scrollLock = null; });
  }

  // --- the info overlay (David, 2026-12-23) ----------------------------------------------
  //
  // Franky's overlay, here: the same classes and so the same look (style.css,
  // .fk-label), and the same three lines — shot and version (here with the
  // Department, the task being SH260 Rough Animation rather than just SH260),
  // the frame, and the task's status with the date it last changed. In Compare
  // each side says its own version and frame; the status is the task's, not a
  // version's, so it shows once, on the side being reviewed, and says "Task now"
  // when that side is not the current version.

  function infoBox() {
    var b = el('div', 'fk-label rv-info');
    b.setAttribute('aria-hidden', 'true');   // the same words are in the bar and the counter
    b.appendChild(el('div', 'fk-ov-shot'));
    b.appendChild(el('div', 'fk-ov-frame'));
    var st = el('div', 'fk-ov-status');
    st.hidden = true;
    b.appendChild(st);
    return b;
  }

  function fillInfo(box, v, film, mine, n) {
    if (!box || !v) return;
    var T = S.task;
    box.children[0].textContent = [T.item, T.dept, v.label].filter(Boolean).join(' · ') || v.name;
    var fr = box.children[1];
    if (film && film.readyState > 0) {
      var last = lastOf(film), f = frameAt(film.currentTime);
      var held = !!S.cmp && film !== clk() && typeof n === 'number' && n > last;
      fr.textContent = 'Frame ' + (Math.min(f, last) + 1) + ' / ' + (last + 1) + (held ? ' · ended, holding' : '');
    } else {
      fr.textContent = v.video ? '' : 'Still';
    }
    var st = box.children[2];
    st.textContent = '';
    st.hidden = !(mine && T.status);
    if (st.hidden) return;
    var dot = el('span', 'fk-ov-dot');
    if (/^#[0-9a-f]{3,8}$/i.test(T.color || '')) dot.style.background = T.color;
    st.appendChild(dot);
    st.appendChild(document.createTextNode((v.current ? '' : 'Task now: ') + T.status
      + (T.date ? ' · ' + (T.logged ? 'changed ' : 'updated ') + T.date : '')));
    st.title = T.logged ? 'The date the task\'s status last changed'
      : 'No status change is on record for this task, so this is the date it was last updated';
  }

  /** n: the transport's frame, when known (so a shorter film can say it has ended). */
  function info(n) {
    if (!S || !S.info || !S.infoOn) return;
    if (typeof n !== 'number') n = clk() ? clkFrame() : 0;
    fillInfo(S.info, S.versions[S.idx], isVideo() ? S.media : null, true, n);
    var c = S.cmp;
    if (c) fillInfo(S.infoB, S.versions[c.idx], (c.ready && c.media && c.media.tagName === 'VIDEO') ? c.media : null, false, n);
  }

  function setInfo(on) {
    S.infoOn = !!on;
    S.root.classList.toggle('rv-info-off', !S.infoOn);
    S.infoBtn.classList.toggle('is-on', S.infoOn);
    S.infoBtn.setAttribute('aria-pressed', S.infoOn ? 'true' : 'false');
    try { window.localStorage.setItem(INFO_KEY, S.infoOn ? '1' : '0'); } catch (err) { /* private window */ }
    info();
  }

  // --- full screen and turning the phone (David, 2026-12-16) -------------------------
  //
  // "can we make the preview to have a full screen option and able to rotate in
  // landscape mode?" — asked on his iPhone, where the picture was a small strip
  // between the controls.
  //
  // Full screen is two things at once. The class rv-full on the viewer hides
  // everything but the picture and its transport, on black (style.css); that
  // alone already fills the screen, because the viewer is a fixed layer over
  // the page. And, where the browser allows it, the Fullscreen API takes the
  // browser's own bars away too. iPhone Safari does not allow it for anything
  // but a bare <video> (which would lose the drawing and the pins), so there
  // the class is all there is: still the whole screen below Safari's bar.
  //
  // The drawing needs nothing special: the canvas holds the picture's own
  // pixels and is only stretched over it, and the pins are placed in percent,
  // so both stay on the right spot at any size. layout() refits the picture.

  function fsElement() { return document.fullscreenElement || document.webkitFullscreenElement || null; }

  function setFull(on) {
    if (!S || !!S.full === !!on) return;
    S.full = !!on;
    S.root.classList.toggle('rv-full', S.full);
    S.fullBtn.classList.toggle('is-on', S.full);
    var r = S.root;
    if (S.full) {
      var ask = r.requestFullscreen || r.webkitRequestFullscreen;
      if (ask) {
        try {
          var p = ask.call(r);
          var turn = function () {
            // Android Chrome can hold the screen sideways while in full screen.
            // Only on a touch screen, and any refusal is fine: iPhone cannot,
            // and there turning the phone simply works.
            if (isTouch() && window.screen && screen.orientation && screen.orientation.lock) {
              screen.orientation.lock('landscape').catch(function () { /* not allowed here: fine */ });
            }
          };
          if (p && p.then) p.then(turn, function () { /* refused: the class still fills the window */ });
          else turn();
        } catch (err) { /* older browser: the class still fills the window */ }
      }
    } else {
      try { if (window.screen && screen.orientation && screen.orientation.unlock) screen.orientation.unlock(); }
      catch (err) { /* nothing was locked */ }
      if (fsElement()) {
        var out = document.exitFullscreen || document.webkitExitFullscreen;
        if (out) { try { var q = out.call(document); if (q && q.catch) q.catch(function () {}); } catch (err) { /* fine */ } }
      }
    }
    S.fitted = true;
    layout();
  }

  /** The browser's own way out (its Esc, its button, a swipe): leave full screen with it. */
  function onFsChange() {
    if (S && S.full && !fsElement()) setFull(false);
    else if (S && S.fitted) layout();
  }

  // Turning the phone: fit the picture to the new shape. Twice, because a phone
  // reports the new size a moment after it says it turned.
  function onTurn() {
    if (!S) return;
    S.fitted = true;
    layout();
    window.setTimeout(function () { if (S && S.fitted) layout(); }, 300);
  }

  /** The verdicts: in the top bar on a computer, along the bottom on a phone. */
  function placeVerdict() {
    if (!S || !S.verdict) return;
    var phone = isPhone();
    (phone ? S.bottom : S.top).appendChild(S.verdict);
    S.bottom.hidden = !phone;
  }

  // --- fingers ------------------------------------------------------------------------
  //
  // The stage has touch-action: none (style.css), so the browser leaves every
  // finger to this: the page itself never scrolls or zooms under the viewer,
  // and a line drawn with a finger stays a line. Mouse and pen-tablet input
  // never come here; they work exactly as before.

  var SWIPE_PX = 60;

  function onTouch(e) {
    if (!S || e.pointerType !== 'touch') return;
    var T = S.touches, id = e.pointerId;
    if (e.type === 'pointerdown') {
      T[id] = { x: e.clientX, y: e.clientY };
      var ids = Object.keys(T);
      // Keep hearing this finger when it slides off the picture, so its
      // lifting is never missed. Not a finger drawing a line: the canvas
      // holds on to that one itself.
      if (!(ids.length === 1 && S.tool && e.target === S.canvas)) {
        try { S.stage.setPointerCapture(id); } catch (err) { /* already gone */ }
      }
      if (ids.length === 2) {
        // A second finger: this is a pinch, not a line. Drop the line the
        // first finger had just started.
        if (S.live) {
          if (S.liveDraft) S.liveDraft.strokes.pop();
          S.live = null;
          S.liveDraft = null;
          changed();
        }
        S.swipe = null;
        if (!S.w) return;
        var a = T[ids[0]], b = T[ids[1]];
        var r = S.frame.getBoundingClientRect();
        var mx = (a.x + b.x) / 2, my = (a.y + b.y) / 2;
        S.pinch = {
          d: Math.max(1, Math.hypot(a.x - b.x, a.y - b.y)), scale: S.scale,
          // The point of the picture between the fingers, in its own pixels.
          fx: (mx - r.left) / S.scale, fy: (my - r.top) / S.scale
        };
      } else if (ids.length === 1 && !(S.tool && e.target === S.canvas)) {
        S.swipe = { id: id, x: e.clientX, y: e.clientY,
                    sl: S.stage.scrollLeft, st: S.stage.scrollTop };
      }
      return;
    }
    if (!T[id]) return;
    if (e.type === 'pointermove') {
      T[id] = { x: e.clientX, y: e.clientY };
      var keys = Object.keys(T);
      if (S.pinch && keys.length >= 2) {
        e.preventDefault();
        var p = T[keys[0]], q = T[keys[1]];
        var cx = (p.x + q.x) / 2, cy = (p.y + q.y) / 2;
        S.fitted = false;
        S.scale = Math.max(0.05, Math.min(8, S.pinch.scale * Math.hypot(p.x - q.x, p.y - q.y) / S.pinch.d));
        layout();
        // Keep that same point of the picture between the fingers.
        var nr = S.frame.getBoundingClientRect();
        S.stage.scrollLeft += nr.left + S.pinch.fx * S.scale - cx;
        S.stage.scrollTop += nr.top + S.pinch.fy * S.scale - cy;
      } else if (S.swipe && S.swipe.id === id && !S.fitted) {
        // Zoomed in: one finger moves the picture about.
        S.stage.scrollLeft = S.swipe.sl - (e.clientX - S.swipe.x);
        S.stage.scrollTop = S.swipe.st - (e.clientY - S.swipe.y);
      }
      return;
    }
    // pointerup / pointercancel
    delete T[id];
    if (S.pinch) {
      if (Object.keys(T).length < 2) {
        S.pinch = null;
        // Pinched smaller than the screen: back to fit, rather than a postage stamp.
        if (S.w && S.scale <= fitScale() + 0.001) { S.fitted = true; layout(); }
      }
      return;
    }
    var sw = S.swipe;
    S.swipe = null;
    // Not in Compare: there each side has its own picker, and a swipe could mean either.
    if (!sw || sw.id !== id || e.type !== 'pointerup' || !S.fitted || S.cmp) return;
    var dx = e.clientX - sw.x, dy = e.clientY - sw.y;
    // At fit size a sideways swipe walks the versions, as the arrow keys do:
    // to the left for the older one, to the right for the newer one.
    if (Math.abs(dx) > SWIPE_PX && Math.abs(dx) > 1.5 * Math.abs(dy)) go(dx < 0 ? S.idx + 1 : S.idx - 1);
  }

  // --- the pen and the pin ----------------------------------------------------------

  /** 'pen', 'pin' or null (fingers pan and swipe). Only for somebody who may review. */
  function setTool(t) {
    if (!S || !S.canDraw) return;
    S.tool = t || null;
    if (S.penBtn) S.penBtn.classList.toggle('is-on', S.tool === 'pen');
    if (S.pinBtn) S.pinBtn.classList.toggle('is-on', S.tool === 'pin');
    S.canvas.classList.toggle('is-pen', S.tool === 'pen');
    S.canvas.classList.toggle('is-pin', S.tool === 'pin');
  }

  function toImage(e) {
    var r = S.canvas.getBoundingClientRect();
    return [
      (e.clientX - r.left) / r.width * S.canvas.width,
      (e.clientY - r.top) / r.height * S.canvas.height
    ];
  }

  function penDown(e) {
    if (!S || !S.tool || !S.w || e.button !== 0 || S.pinch || S.busy) return;
    e.preventDefault();
    // You draw on a still. Pressing on a playing video stops it on the frame
    // you were looking at, and that frame's note is the one drawn on —
    // a note on another frame is left exactly as it was.
    pause();
    bindBox();
    if (S.tool === 'pin') { placePin(e); return; }
    var d = curDraft(true);
    S.liveDraft = d;
    S.canvas.setPointerCapture(e.pointerId);
    S.live = { color: S.color, width: S.size / S.scale, pts: [toImage(e)] };
    d.strokes.push(S.live);
    paint();
  }

  /** One pin per note: a second click on the same frame moves it. */
  function placePin(e) {
    var p = toImage(e);
    var d = curDraft(true);
    var clamp = function (x) { return Math.max(0, Math.min(1, x)); };
    d.pin = { x: +clamp(p[0] / S.w).toFixed(5), y: +clamp(p[1] / S.h).toFixed(5) };
    changed();
    // Then the note itself. Not on a phone, where the keyboard would jump up
    // over the picture before the pin has even been seen.
    if (S.box && !isTouch()) S.box.focus();
  }

  function penMove(e) {
    if (!S || !S.live) return;
    var pts = S.live.pts, a = pts[pts.length - 1], b = toImage(e);
    pts.push(b);
    // Only the new piece of line, not every stroke again: redrawing them all
    // on each mouse move is what makes a pen lag behind the hand.
    var c = S.canvas.getContext('2d');
    c.strokeStyle = S.live.color;
    c.lineWidth = S.live.width;
    c.lineCap = 'round';
    c.beginPath();
    c.moveTo(a[0], a[1]);
    c.lineTo(b[0], b[1]);
    c.stroke();
  }

  function penUp() {
    if (!S || !S.live) return;
    // A tenth of a pixel is plenty, and keeps the copy in this browser small.
    S.live.pts = S.live.pts.map(function (q) { return [Math.round(q[0] * 10) / 10, Math.round(q[1] * 10) / 10]; });
    S.live.width = Math.round(S.live.width * 100) / 100;
    S.live = null;
    S.liveDraft = null;
    changed();
  }

  /** The last line on this frame; once there are none, its pin. */
  function undoStroke() {
    var d = S && curDraft(false);
    if (!d) return;
    if (d.strokes.length) d.strokes.pop();
    else if (d.pin) d.pin = null;
    else return;
    changed();
  }

  /** This frame's drawing and pin. Its text stays. */
  function clearDrawing() {
    var d = curDraft(false);
    if (!d) return;
    d.strokes = [];
    d.pin = null;
    changed();
  }

  /** Strokes onto the canvas c. */
  function strokesOnto(c, strokes) {
    c.lineCap = 'round';
    c.lineJoin = 'round';
    strokes.forEach(function (s) {
      c.strokeStyle = s.color;
      c.fillStyle = s.color;
      c.lineWidth = s.width;
      if (s.pts.length === 1) {   // a click is a dot, not nothing
        c.beginPath();
        c.arc(s.pts[0][0], s.pts[0][1], s.width / 2, 0, Math.PI * 2);
        c.fill();
        return;
      }
      c.beginPath();
      c.moveTo(s.pts[0][0], s.pts[0][1]);
      for (var i = 1; i < s.pts.length; i++) c.lineTo(s.pts[i][0], s.pts[i][1]);
      c.stroke();
    });
  }

  /**
   * A numbered teardrop with its point on (x, y), the way the viewer draws it,
   * painted into the picture that goes with the note. r is the round part's
   * radius in the picture's own pixels.
   */
  function pinOnto(c, x, y, no, r) {
    var cy = y - 1.5 * r;
    var a = Math.acos(1 / 1.5);   // where the sides meet the circle, from straight down
    c.save();
    c.beginPath();
    c.moveTo(x, y);
    c.arc(x, cy, r, Math.PI / 2 + a, Math.PI / 2 - a + Math.PI * 2);
    c.closePath();
    c.fillStyle = '#111111';
    c.fill();
    c.lineWidth = Math.max(2, r / 7);
    c.strokeStyle = '#ffffff';
    c.stroke();
    c.fillStyle = '#ffffff';
    c.font = 'bold ' + Math.round(r * 1.05) + 'px system-ui, sans-serif';
    c.textAlign = 'center';
    c.textBaseline = 'middle';
    c.fillText(String(no), x, cy + r * 0.05);
    c.restore();
  }

  /**
   * The overlay. On a video, a note's drawing shows only while the video is
   * paused on its frame — a circle round a hand means nothing three frames later.
   */
  function paint() {
    if (!S || !S.w) return;
    var c = S.canvas.getContext('2d');
    c.clearRect(0, 0, S.canvas.width, S.canvas.height);
    var playing = running();
    var d = playing ? null : curDraft(false);
    if (d) strokesOnto(c, d.strokes);
    pins();
  }

  function drawState() {
    if (!S || !S.drawSay) return;
    var list = draftList(), n = list.length;
    var video = isVideo() || (S.versions[S.idx] || {}).video;
    // Before database update 105 a pin cannot be kept as a pin: say where it goes instead.
    if (S.who && !S.who.hasAttribute('data-pins') && list.some(function (x) { return x.d.pin; })) {
      S.drawSay.textContent = 'Pins are painted into the picture that goes with each note. '
        + 'Clickable pins need database update 105.';
    } else if (n > 1) {
      S.drawSay.textContent = 'Each note goes as its own review, with its frame, drawing and pin. '
        + 'Attached files go with the first.';
    } else if (n) {
      S.drawSay.textContent = video
        ? 'Move to another frame to start the next note; this one waits in the list.'
        : 'Your drawing and pin go with the review as a picture.';
    } else {
      S.drawSay.textContent = video
        ? 'Pause on a frame, draw (✎) or drop a pin (📍), and write the note. Then the next frame.'
        : 'Draw (✎) or drop a pin (📍) on the version to show what to change.';
    }
  }

  // --- publishing -----------------------------------------------------------------------

  /**
   * The picture under a note, at full size: the version on screen when it is
   * that one (sought to the note's frame), otherwise a copy loaded off screen.
   * cb(source, width, height), or cb(null) if it would not load.
   */
  function grab(v, frame, cb) {
    if (v.id === curVid() && S.media && S.w) {
      if (!isVideo()) { cb(S.media, S.w, S.h); return; }
      var m = S.media;
      m.pause();
      if (curFrame() === frame && !m.seeking) { cb(m, S.w, S.h); return; }
      m.addEventListener('seeked', function once() { m.removeEventListener('seeked', once); cb(m, S.w, S.h); });
      m.currentTime = (frame + 0.5) / S.fps;
      return;
    }
    var done = false;
    var finish = function (src, w, h) {
      if (done) return;
      done = true;
      window.clearTimeout(timer);
      cb(src, w, h);
    };
    var timer = window.setTimeout(function () { finish(null); }, 20000);
    if (v.video) {
      var o = document.createElement('video');
      o.muted = true;
      o.preload = 'auto';
      o.playsInline = true;
      o.setAttribute('playsinline', '');
      o.addEventListener('loadeddata', function () {
        o.addEventListener('seeked', function () { finish(o, o.videoWidth, o.videoHeight); });
        o.currentTime = ((frame || 0) + 0.5) / S.fps;
      });
      o.addEventListener('error', function () { finish(null); });
      o.src = v.src;
      o.load();
    } else {
      var im = new Image();
      im.addEventListener('load', function () { finish(im, im.naturalWidth, im.naturalHeight); });
      im.addEventListener('error', function () { finish(null); });
      im.src = v.src;
    }
  }

  /** The frame (or picture) with the note's strokes and pin on top, as a JPEG at full size. */
  function flatten(src, w, h, d, no, done) {
    var out = document.createElement('canvas');
    out.width = w;
    out.height = h;
    var c = out.getContext('2d');
    c.drawImage(src, 0, 0, w, h);
    strokesOnto(c, d.strokes);
    if (d.pin) pinOnto(c, d.pin.x * w, d.pin.y * h, no, Math.max(14, Math.min(w, h) / 28));
    // JPEG, not PNG: a 4K paint-over as PNG is tens of megabytes for nothing
    // a reviewer can see. 0.9 keeps line edges clean.
    out.toBlob(done, 'image/jpeg', 0.9);
  }

  /**
   * PUBLISH EVERY NOTE WAITING (David, 2026-11-19), one review each, one after
   * the other: each is the same add_review a single note always was, so the
   * mentions, the bell and the email work for every one, and a failure halfway
   * leaves the rest waiting rather than half-saved. Attached files go with
   * the first.
   */
  function post() {
    if (!S || !S.who || S.busy) return;
    syncBox();
    pruneDrafts();
    var list = draftList();
    var files = pickedFiles();
    S.err.textContent = '';
    if (!list.length && !files.length) {
      S.box.focus();
      S.err.textContent = 'Write something, attach a file, draw or drop a pin first.';
      return;
    }
    // Only files: a review of their own, on the frame on screen, as before.
    if (!list.length) {
      var f0 = isVideo() ? curFrame() : null;
      list = [{ vid: curVid(), key: curKey(), only: true,
                d: { frame: f0, t: null, text: '', strokes: [], pin: null } }];
    }

    S.busy = true;
    S.post.disabled = true;
    var total = list.length, done = 0;
    var next = function () {
      if (!S) return;
      if (!list.length) { finished(total); return; }
      var it = list[0];
      S.post.textContent = total > 1 ? 'Publishing ' + (done + 1) + ' of ' + total + '…' : 'Posting…';
      sendNote(it, done === 0 ? files : [], function (err) {
        if (!S) return;
        if (err) { failed(err, done); return; }
        list.shift();
        if (!it.only && S.drafts[it.vid]) delete S.drafts[it.vid][it.key];
        if (S.boxKey === it.vid + '|' + it.key) { S.box.value = ''; }
        // The files went with the first; they must not go again.
        if (done === 0) {
          if (window.animaReviewFiles) window.animaReviewFiles.clear(S.form);
          else { var inp = S.form.querySelector('input[type="file"]'); if (inp) inp.value = ''; }
        }
        done++;
        pruneDrafts();
        saveDrafts(true);
        next();
      });
    };
    next();
  }

  /** One note, as one add_review. cb(null) when the server took it, cb(why) when not. */
  function sendNote(it, files, cb) {
    var vi = versionIndex(it.vid);
    var v = S.versions[vi];
    if (!v) { cb('That version is no longer on the task.'); return; }
    var d = it.d, frame = d.frame;
    // On a video the review says WHERE, in its text too, so the email and the
    // Comments tab say it without any of this.
    var where = frame !== null ? 'Frame ' + (frame + 1) + ' (' + timecode(frame) + ')' : '';
    var text = String(d.text || '').trim();
    var body = where ? (text ? where + ' — ' + text : where) : text;
    var no = publishedCount(v.id) + 1;

    var send = function (blob) {
      var data = new FormData();
      data.append('add_review', '1');
      data.append('version_id', v.id);
      data.append('body', body);
      data.append('project_id', S.who.getAttribute('data-project'));
      data.append('step_id', S.who.getAttribute('data-step'));
      data.append('item_key', S.who.getAttribute('data-item'));
      if (frame !== null) data.append('frame', String(frame));
      if (d.pin) {
        data.append('pin_x', String(d.pin.x));
        data.append('pin_y', String(d.pin.y));
      }
      files.forEach(function (file) { data.append('attachments[]', file, file.name); });
      if (blob) {
        var base = v.name.replace(/\.[^.]+$/, '') || v.label;
        if (frame !== null) base += '_f' + String(frame + 1).padStart(4, '0');
        data.append('attachments[]', blob, base + '_review.jpg');
      }

      var xhr = new XMLHttpRequest();
      xhr.open('POST', 'board_version.php', true);
      xhr.addEventListener('load', function () {
        if (!S) return;
        if (xhr.status < 200 || xhr.status >= 300) { cb('The server refused that (HTTP ' + xhr.status + ').'); return; }
        cb(applyPane(xhr.responseText));
      });
      xhr.addEventListener('error', function () {
        cb('That did not go through. Check your connection and try again.');
      });
      xhr.send(data);
    };

    if (!d.strokes.length && !d.pin) { send(null); return; }
    grab(v, frame, function (src, w, h) {
      if (!S) return;
      if (!src) { cb('The picture under the note on ' + v.label + ' could not be loaded.'); return; }
      try {
        flatten(src, w, h, d, no, function (blob) {
          if (!blob) { cb('The drawing could not be saved as a picture.'); return; }
          send(blob);
        });
      } catch (err) {
        cb('The drawing could not be saved as a picture.');
      }
    });
  }

  /**
   * Put the pane the server sent back in place, keeping the version on screen.
   * @return null, or the server's own red line when it refused the note
   */
  function applyPane(html) {
    var pane = S.pane, here = curVid();
    pane.innerHTML = html;
    if (window.animaBoard) {
      window.animaBoard.paneReady('versions');
      window.animaBoard.timelineRefresh();
    }
    // The endpoint answers 200 with its own red line for anything it refused.
    var bad = pane.querySelector(':scope > p.err');
    S.who = pane.querySelector('.board-review-form') || S.who;
    var fresh = readVersions(pane);
    if (fresh.length) {
      S.versions = fresh;
      var i = versionIndex(here);
      if (i !== -1) S.idx = i;
    }
    showNotes();
    return bad ? bad.textContent : null;
  }

  function failed(why, done) {
    if (!S) return;
    S.busy = false;
    S.post.disabled = false;
    S.boxKey = null;
    bindBox();
    changed();
    S.err.textContent = (done ? done + ' published, then: ' : '') + why
      + ' The notes not published yet are still here.';
  }

  function finished(total) {
    S.busy = false;
    S.post.disabled = false;
    S.restored = 0;
    S.boxKey = null;
    bindBox();
    changed();
    S.drawSay.textContent = total > 1 ? total + ' notes published.' : 'Posted.';
  }

  // --- keys -------------------------------------------------------------------------

  function onKey(e) {
    if (!S) return;
    var tag = e.target && e.target.tagName;
    var typing = tag === 'TEXTAREA' || (tag === 'INPUT' && e.target.type !== 'range') || tag === 'SELECT';
    if (e.key === 'Escape') {
      // The lightbox over a note's picture closes first.
      if (document.querySelector('.lightbox.is-open')) return;
      // A reply being written closes itself, not the viewer (see replies below).
      if (e.target && e.target.closest && e.target.closest('.version-reply-form, .review-note-editbox')) return;
      e.preventDefault();
      // In full screen, Esc steps back to the viewer, not out of it.
      if (S.full) { setFull(false); return; }
      // Then out of Compare, back to the one version.
      if (S.cmp) { setCompare(false); return; }
      close(false);
      return;
    }
    if (typing) return;
    if ((e.ctrlKey || e.metaKey) && (e.key === 'z' || e.key === 'Z')) { e.preventDefault(); undoStroke(); return; }
    if (e.ctrlKey || e.metaKey || e.altKey) return;

    var vid = !!clk();   // a film on either side: the transport keys work
    var k = e.key;
    // On a video the arrows walk frames, as in every review tool; on a
    // picture they walk versions. [ and ] walk versions on either.
    if (vid && (k === 'ArrowLeft' || k === ',')) { e.preventDefault(); stepFrame(-1); }
    else if (vid && (k === 'ArrowRight' || k === '.')) { e.preventDefault(); stepFrame(1); }
    else if (vid && k === ' ') { e.preventDefault(); togglePlay(); }
    else if (vid && k === 'Home') { e.preventDefault(); pause(); seekFrame(0); }
    else if (vid && k === 'End') { e.preventDefault(); pause(); seekFrame(clkLast()); }
    else if (vid && (k === 'l' || k === 'L')) { setLoop(!S.loop); }
    else if (vid && (k === 'm' || k === 'M')) { toggleMute(); }
    else if (k === 'ArrowLeft' || k === '[') { e.preventDefault(); go(S.idx + 1); }
    else if (k === 'ArrowRight' || k === ']') { e.preventDefault(); go(S.idx - 1); }
    else if (k === '+' || k === '=') { e.preventDefault(); zoomStep(1); }
    else if (k === '-') { e.preventDefault(); zoomStep(-1); }
    else if (k === '0') { S.fitted = true; layout(); }
    else if (k === '1') { setScale(1); }
    else if (k === 'p' || k === 'P') { setTool(S.tool === 'pen' ? null : 'pen'); }
    else if (k === 'n' || k === 'N') { setTool(S.tool === 'pin' ? null : 'pin'); }
    else if (k === 'f' || k === 'F') { setFull(!S.full); }
    else if (k === 'i' || k === 'I') { setInfo(!S.infoOn); }
    else if ((k === 'c' || k === 'C') && S.versions.length > 1) { setCompare(!S.cmp); }
  }

  // --- replies to a note ---------------------------------------------------------------
  //
  // David, 2026-11-20: "can we implement a reply to this note so we can keep the
  // conversation going inside the review of any version?" includes/board.php
  // draws each note's replies and a Reply button under it; the box is built here
  // when the button is pressed. Delegated from the document, because the same
  // thread is in two places: the Versions pane, and the viewer's copy of it
  // beside the picture. Either way the answer is the Versions pane re-drawn,
  // which goes back into the pane — and, with the viewer open, through
  // applyPane(), so the viewer's copy, its pins and its drafts follow.

  /** Where a reply posts, and what it can @name: the thread's own data-*. */
  function replyThread(node) {
    return node.closest('.version-reviews[data-project]');
  }

  function openReply(btnNode) {
    var note = btnNode.closest('.version-review'), thread = replyThread(btnNode);
    if (!note || !thread) return;
    var form = note.querySelector('.version-reply-form');
    if (!form) {
      form = el('div', 'version-reply-form');
      form.setAttribute('data-reply-note', btnNode.getAttribute('data-reply-note'));
      var box = document.createElement('textarea');
      box.className = 'version-reply-box';
      box.rows = 2;
      box.placeholder = 'Reply… type @ to name somebody';
      box.setAttribute('aria-label', 'Your reply to this note');
      var row = el('div', 'version-reply-actions');
      var say = el('span', 'version-reply-say small', '');
      var cancel = el('button', 'secondary version-reply-cancel', 'Cancel');
      cancel.type = 'button';
      cancel.setAttribute('data-reply-cancel', '1');
      var send = el('button', 'version-reply-send', 'Reply');
      send.type = 'button';
      send.setAttribute('data-reply-send', '1');
      row.appendChild(say);
      row.appendChild(cancel);
      row.appendChild(send);
      form.appendChild(box);
      form.appendChild(row);
      btnNode.parentNode.insertBefore(form, btnNode);
      var people = [];
      try { people = JSON.parse(thread.getAttribute('data-people') || '[]'); } catch (err) { people = []; }
      if (window.animaMentions) window.animaMentions.attach(box, people);
    }
    btnNode.hidden = true;
    form.querySelector('textarea').focus();
  }

  function closeReply(form) {
    var note = form.closest('.version-review');
    form.remove();
    var b = note ? note.querySelector('.version-reply-btn') : null;
    if (b) b.hidden = false;
  }

  /**
   * Post to board_version.php from a thread, and put the pane it sends back in
   * place. ⚠ A REFUSAL KEEPS WHAT WAS TYPED: the server answers 200 with its own
   * red line first, and then the pane is NOT replaced, so the box stays as it was.
   */
  function replyPost(from, fields, onBad) {
    var thread = replyThread(from);
    if (!thread) return;
    var inViewer = !!(S && S.notes && S.notes.contains(from));
    var pane = inViewer ? S.pane : from.closest('[data-pane]');
    if (!pane) { onBad('This thread is not in a Versions pane.'); return; }
    var data = new FormData();
    Object.keys(fields).forEach(function (k) { data.append(k, fields[k]); });
    data.append('project_id', thread.getAttribute('data-project'));
    data.append('step_id', thread.getAttribute('data-step'));
    data.append('item_key', thread.getAttribute('data-item'));
    // The re-drawn pane shuts every thread but the current version's: the ones
    // open now stay open, the one being answered first of all.
    var keepOpen = [];
    pane.querySelectorAll('.version-reviews[id]').forEach(function (t) { if (!t.hidden) keepOpen.push(t.id); });
    if (!inViewer && thread.id && keepOpen.indexOf(thread.id) === -1) keepOpen.push(thread.id);

    fetch('board_version.php', { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (r) { return r.text(); })
      .then(function (html) {
        var probe = document.createElement('div');
        probe.innerHTML = html;
        var bad = probe.querySelector(':scope > p.err');
        if (bad) { onBad(bad.textContent); return; }
        if (inViewer && S) {
          applyPane(html);
          S.notes.scrollTop = S.notes.scrollHeight;
        } else {
          pane.innerHTML = html;
          if (window.animaBoard) {
            window.animaBoard.paneReady('versions');
            window.animaBoard.timelineRefresh();
          }
        }
        keepOpen.forEach(function (id) {
          var t = pane.querySelector('#' + CSS.escape(id));
          if (!t) return;
          t.hidden = false;
          var opener = pane.querySelector('[data-version-reviews="' + id + '"]');
          if (opener) opener.setAttribute('aria-expanded', 'true');
        });
      })
      .catch(function () { onBad('Could not reach the server.'); });
  }

  function sendReply(form) {
    var box = form.querySelector('textarea');
    var send = form.querySelector('[data-reply-send]');
    var say = form.querySelector('.version-reply-say');
    if (!box.value.trim()) { box.focus(); return; }
    if (send.disabled) return;
    send.disabled = true;
    say.textContent = 'Posting…';
    say.classList.remove('err');
    replyPost(form, { add_reply: '1', reply_to: form.getAttribute('data-reply-note'), body: box.value },
      function (why) {
        send.disabled = false;
        say.textContent = why + ' Your reply is still here.';
        say.classList.add('err');
      });
  }

  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target : null;
    if (!t) return;
    var b = t.closest('.version-reply-btn');
    if (b) { e.preventDefault(); openReply(b); return; }
    var form = t.closest('.version-reply-form');
    if (form && t.closest('[data-reply-cancel]')) { closeReply(form); return; }
    if (form && t.closest('[data-reply-send]')) { sendReply(form); return; }
    // A REVIEW NOTE'S OWN EDIT AND DELETE (David, 2026-12-03). The same
    // replyPost() as a reply, so it works in the viewer's side bar and on the
    // Versions tab alike, and a refusal keeps what was typed.
    var nEdit = t.closest('.review-note-edit');
    if (nEdit) {
      e.preventDefault();
      var note = nEdit.closest('.version-review');
      if (!note || note.querySelector(':scope > .review-note-editbox')) return;
      var body = note.querySelector(':scope > .comment-body');
      var box = el('div', 'review-note-editbox comment-edit-box');
      var ta = document.createElement('textarea');
      ta.rows = 3;
      ta.value = nEdit.getAttribute('data-body') || '';
      ta.setAttribute('aria-label', 'What this note says');
      var row = el('div', 'version-reply-actions');
      var say = el('span', 'version-reply-say small', '');
      var cancel = el('button', 'secondary', 'Cancel');
      cancel.type = 'button';
      cancel.setAttribute('data-note-cancel', '1');
      var save = el('button', '', 'Save');
      save.type = 'button';
      save.setAttribute('data-note-save', nEdit.getAttribute('data-note'));
      row.appendChild(say); row.appendChild(cancel); row.appendChild(save);
      box.appendChild(ta); box.appendChild(row);
      var head = note.querySelector(':scope > .comment-head');
      if (body) body.hidden = true;
      note.insertBefore(box, head ? head.nextSibling : note.firstChild);
      var thread = replyThread(nEdit), people = [];
      try { people = JSON.parse((thread && thread.getAttribute('data-people')) || '[]'); } catch (err) { people = []; }
      if (window.animaMentions) window.animaMentions.attach(ta, people);
      ta.focus();
      ta.setSelectionRange(ta.value.length, ta.value.length);
      return;
    }
    var nBox = t.closest('.review-note-editbox');
    if (nBox && t.closest('[data-note-cancel]')) {
      var n0 = nBox.closest('.version-review');
      var b0 = n0 ? n0.querySelector(':scope > .comment-body') : null;
      if (b0) b0.hidden = false;
      nBox.remove();
      return;
    }
    if (nBox && t.closest('[data-note-save]')) {
      var sv = t.closest('[data-note-save]');
      var nsay = nBox.querySelector('.version-reply-say');
      if (sv.disabled) return;
      sv.disabled = true;
      nsay.textContent = 'Saving…';
      nsay.classList.remove('err');
      replyPost(nBox, { edit_review: sv.getAttribute('data-note-save'), body: nBox.querySelector('textarea').value },
        function (why) {
          sv.disabled = false;
          nsay.textContent = why + ' What you typed is still here.';
          nsay.classList.add('err');
        });
      return;
    }
    var nDel = t.closest('.review-note-del');
    if (nDel) {
      e.preventDefault();
      if (!window.confirm('Delete this review note? Its drawing, files and replies go with it, and it cannot be undone.')) return;
      nDel.disabled = true;
      replyPost(nDel, { delete_review: nDel.getAttribute('data-note') }, function (why) {
        nDel.disabled = false;
        window.alert(why);
      });
      return;
    }

    var del = t.closest('.version-reply-del');
    if (del) {
      e.preventDefault();
      if (!window.confirm('Delete this reply? It cannot be undone.')) return;
      del.disabled = true;
      replyPost(del, { delete_reply: del.getAttribute('data-reply') }, function (why) {
        del.disabled = false;
        window.alert(why);
      });
    }
  });

  // Ctrl/⌘+Enter sends, Escape puts the box away. The viewer's own keys
  // (onKey) leave a reply box alone while it has the cursor.
  document.addEventListener('keydown', function (e) {
    var form = e.target && e.target.closest ? e.target.closest('.version-reply-form') : null;
    if (!form) return;
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); sendReply(form); }
    else if (e.key === 'Escape' && !e.defaultPrevented) {
      e.preventDefault();
      closeReply(form);
    }
  });

  // --- the way in ---------------------------------------------------------------------

  // Clicking an image version, or a version's "Review & draw" button.
  // Delegated, because the pane is re-drawn after every post. Ctrl- and
  // middle-click still open the file on its own, the way the link underneath
  // always did.
  document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('[data-review-open]') : null;
    if (!t || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
    var pane = t.closest('[data-pane]');
    if (!pane) return;
    e.preventDefault();
    open(pane, t.getAttribute('data-review-open'), { actions: paneVerdicts(pane) });
  });

  /**
   * APPROVE AND RETAKE WHEN OPENED FROM A TASK (David, 2026-10-29), not only
   * from the Reviews screen: built from the marker includes/board.php puts in
   * the Versions pane for the reviewer whose turn it is (board_verdict_html()).
   * Each posts the verdict to board_version.php, the same rules as the Reviews
   * screen, and puts the pane it sends back in place.
   */
  function paneVerdicts(pane) {
    var mark = pane.querySelector('.board-verdict');
    if (!mark) return [];
    var out = [];
    var give = function (verdict) {
      var data = new FormData();
      data.append('add_review', '1');
      data.append('verdict', verdict);
      data.append('project_id', mark.getAttribute('data-project'));
      data.append('step_id', mark.getAttribute('data-step'));
      data.append('item_key', mark.getAttribute('data-item'));
      fetch('board_version.php', { method: 'POST', body: data, credentials: 'same-origin' })
        .then(function (r) { return r.text(); })
        .then(function (html) {
          pane.innerHTML = html;
          if (window.animaBoard) {
            window.animaBoard.paneReady('versions');
            window.animaBoard.timelineRefresh();
          }
          var said = pane.querySelector(':scope > p.err, :scope > p.ok');
          if (said) said.scrollIntoView({ block: 'nearest' });
        })
        .catch(function () {
          window.alert('That did not go through. Check your connection and try again.');
        });
    };
    var to = mark.getAttribute('data-to');
    var retake = mark.getAttribute('data-retake');
    if (to) out.push({ label: 'Approve', cls: 'primary', title: 'Approve: moves the task to ' + to,
                       verdict: 'approve', run: function () { give('approve'); } });
    if (retake) out.push({ label: 'Retake', cls: 'secondary danger', title: 'Send it to ' + retake,
                           run: function () { give('retake'); } });
    return out;
  }

  // --- followed notes: Confirm, Reopen, and a click to go to one (David, 2026-12-23) ---
  //
  // The list is in the Versions pane and, with the viewer open, copied beside
  // the picture (showNotes()). Delegated from the document for that reason, like
  // the replies above. Confirm and Reopen post to board_version.php, which checks
  // the account reviews and the note is this task's, and answers with the pane
  // redrawn, which goes back in place (and through applyPane() in the viewer).
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.nf-btn');
    var li = e.target.closest && e.target.closest('.nf-note');
    if (!b && !li) return;
    var box = (b || li).closest('.note-follow');
    if (!box) return;
    var inViewer = !!(S && S.notes && S.notes.contains(box));
    if (!b) {
      // Only in the viewer: go to the note's version and frame.
      if (!inViewer) return;
      var i = versionIndex(li.getAttribute('data-version'));
      var fa = li.getAttribute('data-frame');
      var f = fa !== null && fa !== '' ? parseInt(fa, 10) : null;
      if (i === -1) return;
      if (i !== S.idx) { S.pendingFrame = f; go(i); }
      else if (f !== null && clk()) { pause(); seekFrame(f); }
      return;
    }
    var pane = inViewer ? S.pane : box.closest('[data-pane]');
    if (!pane || b.disabled) return;
    b.disabled = true;
    var data = new FormData();
    data.append('note_check', b.getAttribute('data-nf'));
    data.append('note_id', b.getAttribute('data-note'));
    data.append('project_id', box.getAttribute('data-project'));
    data.append('step_id', box.getAttribute('data-step'));
    data.append('item_key', box.getAttribute('data-item'));
    fetch('board_version.php', { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (r) { return r.text(); })
      .then(function (html) {
        var probe = document.createElement('div');
        probe.innerHTML = html;
        var bad = probe.querySelector(':scope > p.err');
        if (bad) { b.disabled = false; window.alert(bad.textContent); return; }
        if (inViewer && S) {
          var keep = S.notes.scrollTop;
          applyPane(html);
          S.notes.scrollTop = keep;
        } else {
          pane.innerHTML = html;
          if (window.animaBoard) {
            window.animaBoard.paneReady('versions');
            window.animaBoard.timelineRefresh();
          }
        }
      })
      .catch(function () { b.disabled = false; window.alert('Could not reach the server.'); });
  });

  // The same warning on the Reviews cards' own Approve (review.php marks the
  // button with how many notes are not confirmed). Not again when the viewer
  // has just asked (data-nf-ok, set by review.php's viewer actions).
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.classList || !form.classList.contains('rq-verdict')) return;
    var sb = e.submitter;
    if (!sb || sb.value !== 'approve') return;
    var nw = parseInt(sb.getAttribute('data-nf-warn'), 10) || 0;
    var ok = sb.getAttribute('data-nf-ok') === '1';
    sb.removeAttribute('data-nf-ok');
    if (!nw || ok) return;
    if (!window.confirm(nw + (nw === 1 ? ' note is' : ' notes are') + ' not marked as done by you yet. '
        + 'If you continue and approve, ' + (nw === 1 ? 'it' : 'all of them') + ' will be marked as done.')) {
      e.preventDefault();
    }
  }, true);

  window.animaReviewViewer = { open: open, close: close };
}());
