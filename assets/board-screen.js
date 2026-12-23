// Spell (spell.php, formerly the Board and board.php, 2026-10-22): expanding, searching, and saving a cell
// without reloading the page.
//
// ⚠ NAMED board-screen.js, NOT board.js, which is already taken — by the
// TASKS kanban that tasks.php loads ("the tasks board: drag between columns").
// Two different screens have a fair claim on the word, and the older one had
// it first; renaming that file would have touched a screen in daily use for
// the sake of a filename.
//
// ⚠ NOTHING HERE IS A PERMISSION. Every control this file touches was already
// drawn as editable by spell.php, and board_api.php checks the same rules again
// on the way in. This only carries the value.
//
// ⚠ AND NOTHING SAVES SILENTLY. A board people live in all day has to say what
// it did, because the alternative — a status that looks changed and was not —
// is the failure this codebase keeps paying for (lesson 11). Every save marks
// the cell while it is in flight, confirms it, and on a refusal puts the old
// value back and says why.
(function () {
  'use strict';

  // Spell's grid, OR a page that borrows its task panel: My tasks opens the
  // same panel from its own rows (David, 2026-10-29), so artists upload versions
  // and read notes without leaving their list. Everything below already checks
  // for the board's own controls before touching them.
  var root = document.querySelector('.board-grid-head');
  if (!root && !document.getElementById('boardPanel')) return;

  // --- saying what happened -------------------------------------------------
  var note = document.createElement('div');
  note.className = 'board-note-bar';
  note.setAttribute('role', 'status');
  note.setAttribute('aria-live', 'polite');
  note.hidden = true;
  document.body.appendChild(note);

  var noteTimer = null;
  function say(text, bad) {
    note.textContent = text;
    note.classList.toggle('is-bad', !!bad);
    note.hidden = false;
    if (noteTimer) clearTimeout(noteTimer);
    // A refusal stays up longer: it has to be read, not glimpsed.
    noteTimer = setTimeout(function () { note.hidden = true; }, bad ? 7000 : 2600);
  }

  /**
   * Post one cell and report. `field` is the action, exactly as
   * artist_may_post() names it — the field being present IS the instruction.
   */
  function save(el, field, extra, onOk) {
    // ⚠ WHAT IT HELD BEFORE, CAPTURED HERE. The first version re-remembered the
    // cell straight after calling this, which ran before the answer came back —
    // so a refusal "restored" the value that had just been refused, and the
    // board showed a status the database did not hold. Taken at the moment the
    // request leaves, and only overwritten once the server has agreed.
    var was = el.getAttribute('data-was');
    var body = new URLSearchParams();
    body.set(field, '1');
    body.set('project_id', el.getAttribute('data-project'));
    // A container's own note has no step: that is what distinguishes it from a
    // task's note, here and in board_api.php.
    if (el.getAttribute('data-step')) body.set('step_id', el.getAttribute('data-step'));
    body.set('item_key', el.getAttribute('data-item'));
    Object.keys(extra).forEach(function (k) { body.set(k, extra[k]); });

    el.classList.add('is-saving');
    el.disabled = true;

    fetch('board_api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().catch(function () {
        // A login that expired returns the login page, not JSON. Saying so
        // beats "Unexpected token <".
        throw new Error('The server did not answer in a way this page understands. '
                      + 'Your session may have expired — reload the page.');
      });
    }).then(function (data) {
      if (!data.ok) throw new Error(data.error || 'That did not save.');
      el.classList.remove('is-saving');
      el.disabled = false;
      el.classList.add('is-saved');
      setTimeout(function () { el.classList.remove('is-saved'); }, 900);
      el.setAttribute('data-was', el.value);     // agreed: this is the value now
      mirror(el);                                // the row and the panel agree
      if (onOk) onOk(data);
      if (data.message) say(data.message, false);
    }).catch(function (err) {
      el.classList.remove('is-saving');
      el.disabled = false;
      // Put back what was there. A cell showing a value the database does not
      // hold is the one outcome worse than a visible failure.
      if (was !== null && (el.tagName === 'SELECT' || el.tagName === 'INPUT')) {
        el.value = was;
        if (el.matches('.board-status')) {
          var opt = el.options[el.selectedIndex];
          var back = opt ? opt.getAttribute('data-color') : '';
          el.style.background = back ? tint(back) : '';
          el.style.color = back || '';
        }
      }
      say(err.message, true);
    });
  }

  // Remember what a control held, so a refusal can put it back.
  function remember(el) { el.setAttribute('data-was', el.value); }
  document.addEventListener('focusin', function (e) {
    if (e.target.matches('.board-status, .board-crew, .board-due, .board-text')) remember(e.target);
  });

  // --- status ----------------------------------------------------------------
  document.addEventListener('change', function (e) {
    var el = e.target;

    if (el.matches('.board-status')) {
      save(el, 'set_status', { status_id: el.value }, function (data) {
        // The pill follows the status it now holds, so the colour never
        // disagrees with the word next to it.
        el.style.background = data.color ? tint(data.color) : '';
        el.style.color = data.color || '';
        var item = el.closest('.board-item');
        if (item) { redrawDerived(item); redrawBar(item); }
        redrawGroupBar(el.closest('.board-group'));
      });
      return;
    }

    if (el.matches('.board-crew')) {
      save(el, 'set_crew', { crew_id: el.value });
      return;
    }

    if (el.matches('.board-due')) {
      save(el, 'set_due', { due: el.value }, function (data) {
        el.classList.toggle('is-late', !!data.late);
      });
      return;
    }
  });

  // A text box saves when it is left, not on every keystroke: a link is pasted
  // in one go, and a note is a sentence.
  document.addEventListener('blur', function (e) {
    var el = e.target;
    if (!el.matches || !el.matches('.board-text')) return;
    if (el.value === el.getAttribute('data-was')) return;
    if (el.classList.contains('board-item-text')) {
      save(el, 'set_item_note', { value: el.value });
      return;
    }
    save(el, 'set_text', { field: el.getAttribute('data-field'), value: el.value });
  }, true);

  /** A hex at the opacity the pills use. Mirrors board_tint() in PHP. */
  function tint(hex) {
    var h = String(hex).replace('#', '');
    if (h.length === 3) h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
    if (!/^[0-9a-f]{6}$/i.test(h)) return '';
    return 'rgba(' + parseInt(h.slice(0, 2), 16) + ',' + parseInt(h.slice(2, 4), 16)
         + ',' + parseInt(h.slice(4, 6), 16) + ',.15)';
  }

  /**
   * A shot's own status, redrawn from the tasks under it.
   *
   * ⚠ THE SAME THREE ANSWERS board_item_status() GIVES IN PHP, in the same
   * order. These two must move together: a derived figure that disagrees with
   * the page it was rendered on is worse than no figure.
   */
  function redrawDerived(item) {
    var cell = item.querySelector('.board-row-item .board-derived');
    if (!cell) return;
    var picks = item.querySelectorAll('.board-row-task .board-status');
    if (!picks.length) return;

    // Read from what each status MEANS, carried on the option by spell.php —
    // never from its name, which every show spells its own way.
    var live = 0, done = 0, started = 0;
    Array.prototype.forEach.call(picks, function (sel) {
      var opt = sel.options[sel.selectedIndex];
      if (!opt) return;
      if (opt.getAttribute('data-excluded') === '1') return;   // N/A leaves the reckoning
      live++;
      if (opt.getAttribute('data-approved') === '1') done++;
      if (opt.getAttribute('data-begun') === '1') started++;
    });

    var name = 'Waiting to start', color = 'var(--violet)';
    if (live > 0 && done === live) { name = 'Finished'; color = 'var(--ok)'; }
    else if (started > 0) { name = 'In progress'; color = 'var(--warn)'; }

    var dot = cell.querySelector('.board-dot');
    var text = cell.querySelector('span:last-child');
    if (dot) dot.style.background = color;
    if (text) { text.textContent = name; text.style.color = color; }
  }

  // --- expanding ------------------------------------------------------------
  document.addEventListener('click', function (e) {
    var caret = e.target.closest ? e.target.closest('.board-caret') : null;
    if (!caret || caret.classList.contains('board-caret-blank')) return;

    var group = caret.closest('.board-group-head');
    if (group) {
      var section = caret.closest('.board-group');
      var shut = section.classList.toggle('is-shut');
      caret.classList.toggle('is-open', !shut);
      caret.setAttribute('aria-expanded', shut ? 'false' : 'true');
      keepForDay();                          // kept for the day, like the filters
      return;
    }

    var item = caret.closest('.board-item');
    if (!item) return;
    var open = item.classList.toggle('is-open');
    caret.setAttribute('aria-expanded', open ? 'true' : 'false');
    noteOpen(item, open);
    keepForDay();
  });

  /**
   * Open or shut every shot in `scope` (the whole page, or one group).
   *
   * ⚠ OPENING ALSO UN-SHUTS THE GROUP. Expanding the shots inside a collapsed
   * group would change nothing anybody can see, which reads as a broken button.
   */
  function setAll(open, scope) {
    scope = scope || document;
    if (open) {
      Array.prototype.forEach.call(scope.querySelectorAll('.board-group'), unshutGroup);
      if (scope.classList && scope.classList.contains('board-group')) unshutGroup(scope);
    }
    Array.prototype.forEach.call(scope.querySelectorAll('.board-item'), function (item) {
      if (!item.querySelector('.board-row-task')) return;
      item.classList.toggle('is-open', open);
      var c = item.querySelector('.board-row-item .board-caret');
      if (c) c.setAttribute('aria-expanded', open ? 'true' : 'false');
      noteOpen(item, open);
    });
    keepForDay();
  }

  function unshutGroup(section) {
    section.classList.remove('is-shut');
    var c = section.querySelector('.board-group-head .board-caret');
    if (c) { c.classList.add('is-open'); c.setAttribute('aria-expanded', 'true'); }
  }

  var openAll = document.getElementById('boardOpenAll');
  var shutAll = document.getElementById('boardShutAll');
  if (openAll) openAll.addEventListener('click', function () { setAll(true); });
  if (shutAll) shutAll.addEventListener('click', function () { setAll(false); });

  // --- the per-group menu ---------------------------------------------------
  function shutMenus(except) {
    Array.prototype.forEach.call(document.querySelectorAll('.board-group-pop'), function (pop) {
      if (pop === except) return;
      pop.hidden = true;
      var btn = pop.parentNode.querySelector('.board-group-menu-btn');
      if (btn) btn.setAttribute('aria-expanded', 'false');
    });
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('.board-group-menu-btn') : null;
    if (btn) {
      var pop = btn.parentNode.querySelector('.board-group-pop');
      var show = pop.hidden;
      shutMenus(show ? pop : null);
      pop.hidden = !show;
      btn.setAttribute('aria-expanded', show ? 'true' : 'false');
      return;
    }

    var act = e.target.closest ? e.target.closest('.board-group-pop button') : null;
    if (act) {
      setAll(act.getAttribute('data-act') === 'open', act.closest('.board-group'));
      shutMenus(null);
      return;
    }
    shutMenus(null);                       // a click anywhere else closes it
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') shutMenus(null);
  });

  // --- the bar on a shot ----------------------------------------------------
  //
  // ⚠ THE SAME ORDER board_item_bar() USES IN PHP, from the same facts carried
  // on each option: finished first, then delivered, then blocked, then started,
  // then nothing yet. These two must move together, or a bar would re-sort
  // itself the moment somebody touched a status.
  function rankOf(opt) {
    if (!opt || opt.value === '') return 4;
    if (opt.getAttribute('data-approved') === '1') return 0;
    if (opt.getAttribute('data-delivered') === '1') return 1;
    if (opt.getAttribute('data-blocked') === '1') return 2;
    return 3;
  }

  function redrawBar(item) {
    drawBar(item.querySelector('.board-row-item .board-bar'),
            item.querySelectorAll('.board-row-task .board-status'));
  }

  /**
   * The group's own bar, over every task in it.
   *
   * ⚠ EVERY TASK, not its shots' bars averaged — averaging percentages weights
   * a 2-task deliverable the same as an 8-task shot, and a phase would read
   * finished with half its work outstanding. board_item_bar() in PHP builds it
   * the same way.
   */
  function redrawGroupBar(section) {
    if (!section) return;
    drawBar(section.querySelector('.board-group-head .board-bar'),
            section.querySelectorAll('.board-status'));
  }

  function drawBar(bar, picks) {
    if (!bar || !picks || !picks.length) return;
    var track = bar.querySelector('.board-bar-track');
    var pop = bar.querySelector('.board-bar-pop');
    if (!track) return;

    var buckets = {}, total = 0, done = 0;
    Array.prototype.forEach.call(picks, function (sel) {
      var opt = sel.options[sel.selectedIndex];
      if (!opt || opt.getAttribute('data-excluded') === '1') return;   // N/A is not work
      total++;
      if (opt.getAttribute('data-approved') === '1') done++;
      var key = opt.value === '' ? '__none' : opt.value;
      if (!buckets[key]) {
        buckets[key] = {
          name: opt.value === '' ? 'Waiting to start' : (opt.textContent || '').trim(),
          color: opt.getAttribute('data-color') || 'var(--border-strong)',
          rank: rankOf(opt),
          order: opt.index,
          n: 0
        };
      }
      buckets[key].n++;
    });
    if (!total) { track.innerHTML = ''; if (pop) pop.innerHTML = ''; return; }

    var segs = Object.keys(buckets).map(function (k) { return buckets[k]; });
    segs.sort(function (a, b) { return (a.rank - b.rank) || (a.order - b.order); });

    var sum = done + ' of ' + total + ' tasks finished';
    track.innerHTML = '';
    if (pop) pop.innerHTML = '';

    segs.forEach(function (seg) {
      var span = document.createElement('span');
      span.className = 'board-bar-seg';
      span.style.width = (seg.n / total * 100) + '%';
      span.style.background = seg.color;
      span.title = seg.name + ', ' + seg.n + ' of ' + total;
      track.appendChild(span);

      if (!pop) return;
      // Built as nodes, never as a string of HTML: a status is named by a
      // person, and this one is dropped straight into the page.
      var key = document.createElement('span');
      key.className = 'board-bar-key';
      var dot = document.createElement('i');
      dot.style.background = seg.color;
      key.appendChild(dot);
      key.appendChild(document.createTextNode(seg.name));
      var n = document.createElement('b');
      n.textContent = seg.n;
      key.appendChild(n);
      pop.appendChild(key);
    });

    if (pop) {
      var foot = document.createElement('span');
      foot.className = 'board-bar-sum';
      foot.textContent = sum;
      pop.appendChild(foot);
    }
    bar.setAttribute('aria-label', sum);
  }

  // --- searching and filtering ----------------------------------------------
  //
  // In the browser, like every other filter on this platform, and for the same
  // reason: these rows hold unsaved typing, and a server-side filter would
  // reload the page under somebody's hands.
  //
  // ⚠ A MATCH DEEP IN A SHUT SHOT IS NO USE HIDDEN, so a shot whose TASKS match
  // is opened. Its own open/shut state is put back the moment the filters are
  // cleared, so filtering never quietly rearranges somebody's board.
  var search = document.getElementById('boardSearch');
  var fStatus = document.getElementById('fStatus');
  var fCrew = document.getElementById('fCrew');
  // A supervisor's two: which department, and what can start today.
  var fStep = document.getElementById('fStep');
  var fReady = document.getElementById('fReady');
  // Asset type (David, 2026-11-18): BG, CH, Environments, as the show names them.
  var fAssetType = document.getElementById('fAssetType');
  var fDue = document.getElementById('fDue');
  var fDueOn = document.getElementById('fDueOn');
  var fDueOnDate = document.getElementById('fDueOnDate');
  var fDueRange = document.getElementById('fDueRange');
  var fDueFrom = document.getElementById('fDueFrom');
  var fDueTo = document.getElementById('fDueTo');
  var clearBtn = document.getElementById('boardClear');
  var keptEl = document.getElementById('boardKept');
  var filtersBar = document.querySelector('.board-filters[data-remember]');
  var countEl = document.getElementById('boardCount');
  var wasOpen = null;                 // what was expanded before filtering began

  /**
   * Somebody opened or shut a shot BY HAND while a filter was on.
   *
   * ⚠ THAT IS THE STATE TO COME BACK TO, not the one from before they started
   * filtering. Without this, filtering, pressing Collapse all and then Clear
   * re-opened everything — the board undoing a choice the person had just made.
   */
  function noteOpen(item, open) {
    if (wasOpen) wasOpen[item.getAttribute('data-item')] = open;
  }

  function today() { return new Date().toISOString().slice(0, 10); }
  function inDays(n) {
    var d = new Date();
    d.setDate(d.getDate() + n);
    return d.toISOString().slice(0, 10);
  }

  /**
   * Monday to Friday of the week we are in.
   *
   * ⚠ BUILT FROM LOCAL DATE PARTS, never by parsing or formatting through UTC.
   * This platform has been bitten by that before (the timeline's rule 2): a
   * 'YYYY-MM-DD' string handed to new Date() is read as UTC and comes back a
   * day early west of Greenwich, which here would quietly shift the whole week.
   */
  function weekMonFri() {
    var d = new Date();
    var dow = d.getDay();                         // 0 Sunday … 6 Saturday
    // Sunday belongs to the week that has just ended, which is how a studio
    // reads "this week" on a Sunday evening.
    var backToMonday = dow === 0 ? 6 : dow - 1;
    var mon = new Date(d.getFullYear(), d.getMonth(), d.getDate() - backToMonday);
    var fri = new Date(mon.getFullYear(), mon.getMonth(), mon.getDate() + 4);
    return { from: ymd(mon), to: ymd(fri) };
  }

  function ymd(d) {
    var m = d.getMonth() + 1, day = d.getDate();
    return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
  }

  function dueMatches(want, due) {
    if (want === '') return true;
    if (want === '__none') return due === '';
    if (due === '') return false;                 // every answer below needs a date
    if (want === 'set') return true;
    if (want === 'late') return due < today();
    if (want === 'soon') return due >= today() && due <= inDays(7);
    if (want === 'today') return due === today();
    if (want === 'yesterday') return due === inDays(-1);
    if (want === 'week') {
      var w = weekMonFri();
      return due >= w.from && due <= w.to;
    }
    if (want === 'on') {
      var on = fDueOnDate ? fDueOnDate.value : '';
      // Nothing picked yet filters nothing, rather than hiding the whole board.
      return on === '' ? true : due === on;
    }
    if (want === 'range') {
      var from = fDueFrom ? fDueFrom.value : '';
      var to = fDueTo ? fDueTo.value : '';
      if (from !== '' && due < from) return false;
      if (to !== '' && due > to) return false;
      return true;
    }
    return true;
  }

  // ⚠ EVERY DROPDOWN HERE PICKS SEVERAL, with Include / Exclude (David,
  // 2026-11-20: "Multiple selection … Reverse selection: exclude from filtering
  // the selected options"). assets/multi-filter.js draws them; the <select>
  // still holds the ticks, so these read it through MultiFilter. A row passes
  // when its value is ANY of the ticked ones, or NONE of them under Exclude.
  var MF = window.MultiFilter || {
    // Without the control (it failed to load) the plain dropdowns still work.
    state: function (el) { return { values: el && el.value ? [el.value] : [], exclude: false }; },
    active: function (el) { return !!(el && el.value); },
    matches: function (el, v) { return !el || !el.value || el.value === v; },
    set: function (el, v) { if (el) el.value = Array.isArray(v) ? (v[0] || '') : v; },
    clear: function (el) { if (el) el.value = ''; }
  };
  function dueOk(due) {
    if (!fDue) return true;
    var s = MF.state(fDue);
    if (!s.values.length) return true;
    var hit = s.values.some(function (w) { return dueMatches(w, due); });
    return s.exclude ? !hit : hit;
  }

  function applyFilters() {
    var q = search ? search.value.trim().toLowerCase() : '';
    var dues = fDue ? MF.state(fDue).values : [];

    // The extra boxes belong to their own choice and nothing else.
    if (fDueOn) fDueOn.hidden = dues.indexOf('on') === -1;
    if (fDueRange) fDueRange.hidden = dues.indexOf('range') === -1;

    var on = q !== '' || [fStatus, fCrew, fDue, fStep, fReady, fAssetType]
      .some(function (el) { return el && MF.active(el); });

    // Remember the board as the person left it, once, so Clear can restore it.
    if (on && wasOpen === null) {
      wasOpen = {};
      Array.prototype.forEach.call(document.querySelectorAll('.board-item'), function (item) {
        wasOpen[item.getAttribute('data-item')] = item.classList.contains('is-open');
      });
    }

    var shown = 0, all = 0;
    Array.prototype.forEach.call(document.querySelectorAll('.board-item'), function (item) {
      var itemRow = item.querySelector('.board-row-item');
      var itemHit = itemRow && (itemRow.getAttribute('data-search') || '').indexOf(q) !== -1;
      var tasks = item.querySelectorAll('.board-row-task');
      var any = false;
      // ⚠ A SHOT IS NOT AN ASSET: with a type picked, shots and whole-show
      // deliverables carry no type and drop out, and only that type's assets
      // (with the departments scoped to them) stay.
      var typeOk = !fAssetType || MF.matches(fAssetType, item.getAttribute('data-asset-type') || '');

      Array.prototype.forEach.call(tasks, function (r) {
        all++;
        // The search matches a shot OR a task; the three dropdowns are about a
        // task alone, so a shot's name never satisfies them.
        var hit = typeOk
               && (q === '' || itemHit || (r.getAttribute('data-search') || '').indexOf(q) !== -1)
               && (!fStatus || MF.matches(fStatus, r.getAttribute('data-status')))
               && (!fCrew || MF.matches(fCrew, r.getAttribute('data-crew')))
               && (!fStep || MF.matches(fStep, r.getAttribute('data-step-id')))
               && (!fReady || MF.matches(fReady, r.getAttribute('data-ready')))
               && dueOk(r.getAttribute('data-due') || '');
        r.hidden = on && !hit;
        if (hit) { any = true; shown++; }
      });

      if (!on) {
        item.hidden = false;
        if (wasOpen) item.classList.toggle('is-open', !!wasOpen[item.getAttribute('data-item')]);
        return;
      }
      // A row with no tasks at all (a whole-show deliverable) rides on its name.
      item.hidden = tasks.length ? !any : !(itemHit && typeOk);
      if (any) item.classList.add('is-open');
    });

    // A group left with nothing in it says nothing but its own name, and with an
    // asset type picked that would be every Production heading on the show.
    Array.prototype.forEach.call(document.querySelectorAll('.board-group'), function (g) {
      g.hidden = on && !g.querySelector('.board-item:not([hidden])');
    });

    if (!on) wasOpen = null;
    if (clearBtn) clearBtn.hidden = !on;
    if (keptEl) keptEl.hidden = !on;
    if (countEl) {
      countEl.textContent = on ? (shown + ' of ' + all + ' tasks match') : '';
      countEl.classList.toggle('is-empty', on && shown === 0);
    }
    // The selection drops what the filters just hid (subscribing, below).
    document.dispatchEvent(new CustomEvent('board:filtered'));
  }

  var filterEls = [fStatus, fCrew, fStep, fReady, fAssetType, fDue, fDueOnDate, fDueFrom, fDueTo];
  if (search) search.addEventListener('input', function () { applyFilters(); keepForDay(); });
  filterEls.forEach(function (el) {
    if (el) el.addEventListener('change', function () { applyFilters(); keepForDay(); });
  });
  function clearFilters() {
    if (search) search.value = '';
    filterEls.forEach(function (el) {
      if (!el) return;
      if (el.tagName === 'SELECT') MF.clear(el); else el.value = '';
    });
    applyFilters();
    keepForDay();                          // the filters leave the memory with it
  }
  if (clearBtn) clearBtn.addEventListener('click', clearFilters);
  var keptClear = document.getElementById('boardKeptClear');
  if (keptClear) keptClear.addEventListener('click', clearFilters);

  // --- remembered until midnight Pacific -------------------------------------
  //
  // David, 2026-11-18: "let's add persistent memory for a day (resets at 12 am
  // PST) to spell. If someone applies a filter it sticks like that until next
  // day." Kept in this browser (localStorage), one entry per person and per show
  // (the key spell.php writes on the filter bar), stamped with the PACIFIC date
  // it was saved on. A different Pacific date when the page loads means it is
  // tomorrow at the studio, and the entry is dropped.
  //
  // ⚠ PACIFIC, NOT THE BROWSER'S OWN ZONE: the studio's clock is Los Angeles,
  // so somebody working from Madrid resets at the studio's midnight too. Intl
  // knows the daylight-saving dates; nothing here does arithmetic on hours.
  //
  // ⚠ WHAT IS OPEN IS REMEMBERED THE SAME WAY, so coming back to a board you had
  // laid out finds it laid out. While a filter is on, the board's own open
  // state is `wasOpen` (filtering opens the shots it matches), so that is what
  // is kept, never the shots a filter opened by itself.
  var memKey = filtersBar ? filtersBar.getAttribute('data-remember') : '';
  function pacificDay() {
    try {
      return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'America/Los_Angeles', year: 'numeric', month: '2-digit', day: '2-digit'
      }).format(new Date());
    } catch (e) { return ''; }
  }
  function memRead() {
    if (!memKey) return null;
    try {
      var raw = window.localStorage.getItem(memKey);
      if (!raw) return null;
      var m = JSON.parse(raw);
      if (!m || !m.day || m.day !== pacificDay()) { window.localStorage.removeItem(memKey); return null; }
      return m;
    } catch (e) { return null; }
  }
  function keepForDay() {
    if (!memKey) return;
    var f = {};
    if (search && search.value.trim() !== '') f.q = search.value;
    // A dropdown is kept as { v: [ticked], x: excluding? }; a date box as its
    // text. Entries saved before 2026-11-20 hold one string per dropdown, and
    // restore() below still reads those.
    filterEls.forEach(function (el) {
      if (!el) return;
      if (el.tagName === 'SELECT') {
        var s = MF.state(el);
        if (s.values.length) f[el.id] = { v: s.values, x: s.exclude };
      } else if (el.value !== '') {
        f[el.id] = el.value;
      }
    });

    var open = [];
    if (wasOpen) {
      Object.keys(wasOpen).forEach(function (k) { if (wasOpen[k]) open.push(k); });
    } else {
      Array.prototype.forEach.call(document.querySelectorAll('.board-item.is-open'), function (it) {
        open.push(it.getAttribute('data-item'));
      });
    }
    var shut = [];
    Array.prototype.forEach.call(document.querySelectorAll('.board-group.is-shut'), function (g) {
      shut.push(g.getAttribute('data-group'));
    });

    try {
      // Everything back at its default is nothing to remember.
      if (!Object.keys(f).length && !open.length && !shut.length) {
        window.localStorage.removeItem(memKey);
      } else {
        window.localStorage.setItem(memKey, JSON.stringify({
          day: pacificDay(), f: f, open: open, shut: shut
        }));
      }
    } catch (e) { /* a private window or storage switched off: the board works without it */ }
  }

  (function restore() {
    var m = memRead();
    if (!m) return;

    // What was open and what was folded away, before any filter runs, so the
    // filters take their "before" snapshot from the board as it was left.
    (m.open || []).forEach(function (k) {
      var item = document.querySelector('.board-item[data-item="' + CSS.escape(k) + '"]');
      if (!item || !item.querySelector('.board-row-task')) return;
      item.classList.add('is-open');
      var c = item.querySelector('.board-row-item .board-caret');
      if (c) c.setAttribute('aria-expanded', 'true');
    });
    (m.shut || []).forEach(function (k) {
      var g = document.querySelector('.board-group[data-group="' + CSS.escape(k) + '"]');
      if (!g) return;
      g.classList.add('is-shut');
      var c = g.querySelector('.board-group-head .board-caret');
      if (c) { c.classList.remove('is-open'); c.setAttribute('aria-expanded', 'false'); }
    });

    // ⚠ A LINK WINS OVER THE MEMORY. Somebody following ?open= from a
    // notification, My tasks or Slack came to see THAT task, and a filter left
    // on from this morning could hide it. So the remembered filters sit this
    // page view out and stay remembered for the next plain visit, unless the
    // person changes a filter here, which saves what they now have. The other
    // names are for any link that one day carries a filter of its own.
    var q = new URLSearchParams(window.location.search);
    var linked = ['open', 'q', 'status', 'crew', 'step', 'type', 'due'].some(function (p) { return q.has(p); });
    if (linked) return;

    var f = m.f || {};
    if (search && typeof f.q === 'string') search.value = f.q;
    filterEls.forEach(function (el) {
      if (!el || f[el.id] == null) return;
      var kept = f[el.id];
      if (el.tagName !== 'SELECT') {
        if (typeof kept === 'string') el.value = kept;
        return;
      }
      // An old entry is one string, meaning "only this one".
      var vals = typeof kept === 'string' ? [kept] : (Array.isArray(kept.v) ? kept.v : []);
      // A choice no longer on the list (somebody left the show) is dropped,
      // rather than leaving the box reading "Anybody" over a filtered board.
      vals = vals.filter(function (v) {
        return typeof v === 'string' && v !== ''
          && Array.prototype.some.call(el.options, function (o) { return o.value === v; });
      });
      if (vals.length) MF.set(el, vals, typeof kept === 'object' && kept.x === true);
    });
    applyFilters();
  }());

  // ⚠ A ROW CARRIES WHAT THE FILTERS READ, so a cell that has just been saved
  // has to update it — otherwise a task moved to Final stays visible under a
  // filter for In progress, and the board quietly disagrees with itself.
  document.addEventListener('change', function (e) {
    var el = e.target;
    if (!el.matches) return;
    var row = el.closest ? el.closest('.board-row-task') : null;
    if (!row) return;
    if (el.matches('.board-status')) {
      row.setAttribute('data-status', el.value === '' ? '__none' : el.value);
    } else if (el.matches('.board-crew')) {
      row.setAttribute('data-crew', el.value === '' ? '__none' : el.value);
    } else if (el.matches('.board-due')) {
      row.setAttribute('data-due', el.value);
    }
  });

  // --- the task panel -------------------------------------------------------
  //
  // David, 2026-10-22: the detailed view of a task, "instead of taking you to
  // another page it should just pop up in the same screen so you can open,
  // adjust, close and open another one".
  //
  // ⚠ THE PANEL'S CONTROLS ARE THE BOARD'S CONTROLS. board_task.php renders the
  // same helpers with the same classes and the same three data attributes, so
  // every handler above already saves them and nothing about saving is written
  // twice. What IS needed is keeping the two copies of a cell in step, which
  // mirror() below does.
  var panel = document.getElementById('boardPanel');
  var panelInner = document.getElementById('boardPanelInner');
  var veil = document.getElementById('boardVeil');
  var panelClose = document.getElementById('boardPanelClose');
  var cameFrom = null;              // the button that opened it, to return focus to
  var panelWants = null;            // a tab and a row asked for by the URL, once

  // tab: open on that tab rather than Details. reviewsOf: a version id whose
  // review notes to show — the Notes column leads straight to what it counts.
  function panelOpen(btn, tab, reviewsOf) {
    if (!panel) return;
    cameFrom = btn;
    tlModal = null;      // a pop-up from the last task went with its contents
    panelInner.innerHTML = '<p class="muted small">Opening…</p>';
    panel.hidden = false;
    if (veil) veil.hidden = false;
    document.body.classList.add('has-board-panel');

    var url = 'board_task.php?project=' + encodeURIComponent(btn.getAttribute('data-project'))
            + '&step=' + encodeURIComponent(btn.getAttribute('data-step'))
            + '&item=' + encodeURIComponent(btn.getAttribute('data-item'));

    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.text(); })
      .then(function (html) {
        panelInner.innerHTML = html;
        // Into the panel, so the keyboard is where the eye is.
        var first = panelInner.querySelector('select, input, button, a');
        if (first) first.focus();
        paneReady('comments');
        paneReady('versions');
        if (window.animaDropzone) window.animaDropzone.attachAll(panelInner);

        // A link from Slack says which tab and which row. Done once, and
        // cleared, so closing and reopening a task by hand behaves normally.
        if (panelWants) {
            var wants = panelWants;
            panelWants = null;
            if (wants.tab) showTab(wants.tab);
            if (wants.frag) {
                var target = panelInner.querySelector('#' + CSS.escape(wants.frag));
                if (target) {
                    target.scrollIntoView({ block: 'center' });
                    // Said, not just scrolled to: in a long thread "it is the
                    // one in the middle of your screen" is not obvious.
                    target.classList.add('is-linked');
                    setTimeout(function () { target.classList.remove('is-linked'); }, 2400);
                }
            }
        }
        if (tab) showTab(tab);
        if (reviewsOf) {
          var thread = panelInner.querySelector('#vr' + CSS.escape(String(reviewsOf)));
          var opener = panelInner.querySelector('[data-version-reviews="vr' + CSS.escape(String(reviewsOf)) + '"]');
          if (thread) { thread.hidden = false; thread.scrollIntoView({ block: 'start' }); }
          if (opener) opener.setAttribute('aria-expanded', 'true');
        }
      })
      .catch(function () {
        panelInner.innerHTML = '<p class="err">That did not open. Check your connection and try again.</p>';
      });
  }

  function panelShut() {
    if (!panel || panel.hidden) return;
    panel.hidden = true;
    if (veil) veil.hidden = true;
    document.body.classList.remove('has-board-panel');
    tlModal = null;      // went with the panel's contents
    panelInner.innerHTML = '';
    if (cameFrom) { cameFrom.focus(); cameFrom = null; }
  }

  document.addEventListener('click', function (e) {
    var open = e.target.closest ? e.target.closest('.board-open-task') : null;
    // data-tab: a page that borrows the panel may ask for a tab (Reviews opens
    // on Versions, 2026-11-06). Spell's own rows carry none and open on Details.
    if (open) { panelOpen(open, open.getAttribute('data-tab') || ''); return; }
    // The Notes column: straight to that version's review notes, shown.
    var notesBtn = e.target.closest ? e.target.closest('.board-notes-btn') : null;
    if (notesBtn) { panelOpen(notesBtn, 'versions', notesBtn.getAttribute('data-version')); return; }
    if (e.target === veil) panelShut();
    var tab = e.target.closest ? e.target.closest('.panel-tab') : null;
    if (tab) {
      Array.prototype.forEach.call(panelInner.querySelectorAll('.panel-tab'), function (t) {
        var on = t === tab;
        t.classList.toggle('is-on', on);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      Array.prototype.forEach.call(panelInner.querySelectorAll('.panel-body'), function (b) {
        b.hidden = b.getAttribute('data-pane') !== tab.getAttribute('data-tab');
      });
    }
  });


  // --- the Comments tab -----------------------------------------------------
  //
  // David, 2026-10-22: "let's also add a comments section tab between details
  // and activity", then "those comments are the ones that currently live under
  // my tasks, they're the exact same just displayed in this context too", and
  // "remember to have the option to create threads".
  //
  // ⚠ THE SERVER RENDERS THE PANE, BEFORE AND AFTER. board_comment.php answers
  // a post with the whole comments pane, drawn by the same PHP function that
  // drew it when the panel opened — so nothing about a comment's shape, its
  // indent or its highlighted mentions is written a second time here. This is
  // only the three things a page reload would otherwise have done: send the
  // form, swap the pane, put the picker back on the new box.

  // What each refreshable pane is made of: where it posts, and what one of its
  // rows looks like for the count on its tab. Two entries, one piece of code —
  // the versions pane arrived (2026-10-22) and needed none of this written
  // again.
  var PANES = {
    comments: { url: 'board_comment.php', row: '.comment' },
    versions: { url: 'board_version.php', row: '.version' }
  };

  /** Re-arm a freshly rendered pane: the @ picker where there is one, and the count. */
  function paneReady(which) {
    var spec = PANES[which];
    var pane = panelInner ? panelInner.querySelector('[data-pane="' + which + '"]') : null;
    if (!spec || !pane) return;

    var box = pane.querySelector('.board-comment-box');
    var json = pane.querySelector('.board-comment-people');
    if (box && json && window.animaMentions) {
      var people = [];
      try { people = JSON.parse(json.textContent || '[]'); } catch (err) { people = []; }
      // The same picker the ticket screen uses, attached to a box that did not
      // exist when the page loaded. See assets/mentions.js.
      window.animaMentions.attach(box, people);
    }

    // "Drop files here" over the native picker, on whatever this pane just
    // rendered. See assets/dropzone.js — it enhances the real input and the
    // form still submits exactly what it submitted before.
    if (window.animaDropzone) window.animaDropzone.attachAll(pane);

    // "Comments · 4" on the tab, kept honest after a post without reloading
    // anything: the pane in front of us IS the count.
    var tab = panelInner.querySelector('.panel-tab[data-tab="' + which + '"]');
    if (!tab) return;
    var n = pane.querySelectorAll(spec.row).length;
    var badge = tab.querySelector('.muted');
    if (n === 0) { if (badge) badge.remove(); return; }
    if (!badge) {
      badge = document.createElement('span');
      badge.className = 'muted';
      tab.appendChild(document.createTextNode(' '));
      tab.appendChild(badge);
    }
    badge.textContent = '· ' + n;
  }

  /** Show one tab, as if its button had been pressed. */
  function showTab(which) {
    if (!panelInner) return;
    var tab = panelInner.querySelector('.panel-tab[data-tab="' + which + '"]');
    if (tab) tab.click();
  }

  /** The hidden parent_id is what makes a comment a reply (migration 039). */
  function replyTo(form, id, who) {
    var field = form.querySelector('input[name="parent_id"]');
    var banner = form.querySelector('.reply-banner');
    var box = form.querySelector('.board-comment-box');
    if (field) field.value = id || '';
    if (banner) {
      banner.hidden = !id;
      var name = banner.querySelector('strong');
      if (name) name.textContent = who || 'that comment';
    }
    if (box) box.focus();
  }

  document.addEventListener('click', function (e) {
    if (!e.target.closest) return;
    var form = e.target.closest('.board-comment-form');

    var reply = e.target.closest('.comment-reply-btn');
    if (reply && panelInner && panelInner.contains(reply)) {
      // The button sits above the form, not inside it — one box per pane, the
      // same shape the ticket screen settled on.
      form = panelInner.querySelector('.board-comment-form');
      if (form) {
        replyTo(form, reply.getAttribute('data-reply-to'), reply.getAttribute('data-reply-name'));
        form.scrollIntoView({ block: 'nearest' });
      }
      return;
    }

    if (form && e.target.closest('[data-reply-cancel]')) replyTo(form, '', '');

    // A version's own button (2026-10-22): its review notes, shown or hidden in
    // place, or — where there are none and you review — the form, set to it.
    var notes = e.target.closest('.version-reviews-btn');
    if (notes && panelInner && panelInner.contains(notes)) {
      var target = notes.getAttribute('data-version-reviews');
      if (target) {
        var thread = panelInner.querySelector('#' + CSS.escape(target));
        if (thread) {
          thread.hidden = !thread.hidden;
          notes.setAttribute('aria-expanded', thread.hidden ? 'false' : 'true');
        }
      } else {
        var rf = panelInner.querySelector('.board-review-form');
        if (rf) {
          // ⚠ OPEN THE FOLD FIRST. The form lives in a <details> since
          // 2026-10-23; without this the button would scroll to a collapsed
          // box and focus a textarea nobody can see.
          var fold = rf.closest('details');
          if (fold) fold.open = true;
          var pick = rf.querySelector('select[name="version_id"]');
          if (pick) pick.value = notes.getAttribute('data-review-version');
          rf.scrollIntoView({ block: 'nearest' });
          var rb = rf.querySelector('.board-review-box');
          if (rb) rb.focus();
        }
      }
      return;
    }

    // Jumping to the Versions tab from the Current version line on Details.
    var jump = e.target.closest('.panel-tab-link');
    if (jump && panelInner && panelInner.contains(jump)) {
      e.preventDefault();
      showTab(jump.getAttribute('data-tab') || 'versions');
      return;
    }

    // EDITING YOUR OWN COMMENT (David, 2026-12-02), in place: the text turns
    // into a box with Save and Cancel; Save posts edit_comment and the pane is
    // redrawn by the server, exactly as after a delete.
    var ed = e.target.closest('.board-comment-edit');
    if (ed && panelInner && panelInner.contains(ed)) {
      e.preventDefault();
      var com = ed.closest('.comment');
      if (!com || com.querySelector('.comment-edit-box')) return;
      var bodyEl = com.querySelector('.comment-body');
      var box = document.createElement('div');
      box.className = 'comment-edit-box';
      var ta = document.createElement('textarea');
      ta.rows = 3;
      ta.value = ed.getAttribute('data-body') || '';
      var save = document.createElement('button');
      save.type = 'button'; save.className = 'primary'; save.textContent = 'Save';
      save.setAttribute('data-edit-save', ed.getAttribute('data-comment'));
      var cancel = document.createElement('button');
      cancel.type = 'button'; cancel.className = 'linkish'; cancel.textContent = 'Cancel';
      cancel.setAttribute('data-edit-cancel', '1');
      box.appendChild(ta); box.appendChild(save); box.appendChild(cancel);
      if (bodyEl) { bodyEl.hidden = true; bodyEl.parentNode.insertBefore(box, bodyEl.nextSibling); }
      else { var head = com.querySelector('.comment-head'); com.insertBefore(box, head ? head.nextSibling : com.firstChild); }
      ta.focus();
      ta.setSelectionRange(ta.value.length, ta.value.length);
      return;
    }
    var edCancel = e.target.closest('[data-edit-cancel]');
    if (edCancel && panelInner && panelInner.contains(edCancel)) {
      var eb = edCancel.closest('.comment-edit-box');
      var ec = eb && eb.closest('.comment');
      var hiddenBody = ec && ec.querySelector('.comment-body');
      if (hiddenBody) hiddenBody.hidden = false;
      if (eb) eb.remove();
      return;
    }
    var edSave = e.target.closest('[data-edit-save]');
    if (edSave && panelInner && panelInner.contains(edSave)) {
      var epane = edSave.closest('[data-pane]');
      var ehost = epane && epane.querySelector('form[data-project]');
      var espec = epane && PANES[epane.getAttribute('data-pane')];
      var eta = edSave.closest('.comment-edit-box').querySelector('textarea');
      if (!epane || !ehost || !espec || !eta) return;
      edSave.disabled = true;
      var fd = new FormData();
      fd.append('edit_comment', edSave.getAttribute('data-edit-save'));
      fd.append('body', eta.value);
      fd.append('project_id', ehost.getAttribute('data-project'));
      fd.append('step_id', ehost.getAttribute('data-step'));
      fd.append('item_key', ehost.getAttribute('data-item'));
      var ewhich = epane.getAttribute('data-pane');
      fetch(espec.url, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.text(); })
        .then(function (html) { epane.innerHTML = html; paneReady(ewhich); timelineRefresh(); })
        .catch(function () { edSave.disabled = false; window.alert('That did not save. Check your connection and try again.'); });
      return;
    }

    // Taking a file back — a comment's attachment, or the latest version.
    // Asked first, because both delete the file from the server, not just a row.
    var del = e.target.closest('.board-att-del, .board-version-del, .board-comment-del');
    if (del && panelInner && panelInner.contains(del)) {
      e.preventDefault();
      var isVersion = del.classList.contains('board-version-del');
      var isComment = del.classList.contains('board-comment-del');
      if (!window.confirm(isComment
            ? 'Delete this comment? Its replies and attached files go with it, and it cannot be undone.'
            : isVersion
            ? 'Remove this version? The file is deleted from the server.'
            : 'Remove this file? It is deleted from the server.')) return;

      var pane = del.closest('[data-pane]');
      if (!pane) return;
      var which = pane.getAttribute('data-pane');
      var spec = PANES[which];
      var host = pane.querySelector('form[data-project]');
      if (!spec || !host) return;
      del.disabled = true;

      var gone = new FormData();
      if (isComment) gone.append('delete_comment', del.getAttribute('data-comment'));
      else gone.append(isVersion ? 'delete_version' : 'delete_attachment',
                       del.getAttribute(isVersion ? 'data-version' : 'data-att'));
      gone.append('project_id', host.getAttribute('data-project'));
      gone.append('step_id', host.getAttribute('data-step'));
      gone.append('item_key', host.getAttribute('data-item'));

      fetch(spec.url, { method: 'POST', body: gone, credentials: 'same-origin' })
        .then(function (r) { return r.text(); })
        .then(function (html) { pane.innerHTML = html; paneReady(which); timelineRefresh(); })
        .catch(function () { del.disabled = false; });
    }
  });

  /**
   * Re-draw the Timeline tab after anything was posted or taken back in the
   * panel (David, 2026-10-22: "I just left a comment and it didn't update in
   * the timeline"). The task is read off any control in the panel that names
   * it; the count on the tab follows. Quiet on failure: the post itself worked,
   * and reopening the task shows the timeline as it is.
   */
  function timelineRefresh() {
    if (!panelInner) return;
    var pane = panelInner.querySelector('[data-pane="activity"]');
    var who = panelInner.querySelector('[data-project][data-step][data-item]');
    if (!pane || !who) return;
    var url = 'board_task.php?pane=timeline&project=' + encodeURIComponent(who.getAttribute('data-project'))
            + '&step=' + encodeURIComponent(who.getAttribute('data-step'))
            + '&item=' + encodeURIComponent(who.getAttribute('data-item'));
    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.text() : null; })
      .then(function (html) {
        if (html === null || !panelInner.contains(pane)) return;
        pane.innerHTML = html;
        var tab = panelInner.querySelector('.panel-tab[data-tab="activity"]');
        if (!tab) return;
        var n = pane.querySelectorAll('.tl-entry').length;
        var badge = tab.querySelector('.muted');
        if (n === 0) { if (badge) badge.remove(); return; }
        if (!badge) {
          badge = document.createElement('span');
          badge.className = 'muted';
          tab.appendChild(document.createTextNode(' '));
          tab.appendChild(badge);
        }
        badge.textContent = '· ' + n;
      })
      .catch(function () {});
  }

  /** "41.2 MB", the way the drop zone and the ticket uploader say a size. */
  function humanSize(b) {
    if (b >= 1048576) return (b / 1048576).toFixed(1) + ' MB';
    if (b >= 1024) return Math.round(b / 1024) + ' KB';
    return b + ' B';
  }

  /**
   * " · about 3 min left", from the average speed since the upload began.
   *
   * David, 2026-10-23: "and include time remaining". Nothing for the first two
   * seconds — the opening burst fills the browser's buffer, not the wire, and
   * an estimate built on it says "2 s left" for a ten-minute file.
   */
  function timeLeft(loaded, total, started) {
    var secs = (Date.now() - started) / 1000;
    if (secs < 2 || loaded <= 0) return '';
    var left = Math.round((total - loaded) / (loaded / secs));
    if (left < 60) return ' · ' + Math.max(left, 1) + ' s left';
    if (left < 3600) return ' · about ' + Math.round(left / 60) + ' min left';
    return ' · about ' + Math.floor(left / 3600) + ' h ' + Math.round((left % 3600) / 60) + ' min left';
  }

  /** The upload's notes pop-up: how many are left, and Send for review only when none are. */
  function nfCount(dlg) {
    var boxes = dlg.querySelectorAll('input[name="notes_done[]"]');
    var left = Array.prototype.filter.call(boxes, function (b) { return !b.checked; }).length;
    var send = dlg.querySelector('.nf-send');
    var say = dlg.querySelector('.nf-left');
    if (send) send.disabled = left > 0;
    if (say) say.textContent = left ? left + (left === 1 ? ' note' : ' notes') + ' still to tick' : 'All ticked';
  }
  document.addEventListener('change', function (e) {
    var dlg = e.target.closest && e.target.closest('dialog.nf-dialog');
    if (dlg) nfCount(dlg);
  });
  document.addEventListener('click', function (e) {
    var c = e.target.closest && e.target.closest('dialog.nf-dialog .nf-cancel');
    if (!c) return;
    var dlg = c.closest('dialog');
    if (dlg.close) dlg.close(); else dlg.removeAttribute('open');
  });

  document.addEventListener('submit', function (e) {
    var form = e.target.closest
      ? e.target.closest('.board-comment-form, .board-version-form') : null;
    if (!form) return;
    e.preventDefault();

    var pane = form.closest('[data-pane]');
    if (!pane) return;
    var which = pane.getAttribute('data-pane');
    var spec = PANES[which];
    if (!spec) return;

    var btn = form.querySelector('button[type="submit"]');
    var box = form.querySelector('.board-comment-box');
    var picker = form.querySelector('input[type="file"]');

    // A comment needs words or a file; a version IS a file, so it needs one.
    // A review, like a comment, needs words or a picture.
    if (which === 'comments' || form.classList.contains('board-review-form')) {
      var hasFile = picker && picker.files && picker.files.length > 0;
      if ((!box || !box.value.trim()) && !hasFile) { if (box) box.focus(); return; }
    } else if (form.getAttribute('data-naming-bad') === '1') {
      return;   // a file that breaks the naming convention: listed under the picker
    } else if (form.getAttribute('data-length-bad') === '1') {
      return;   // a film longer than the shot: said under the picker
    } else if (!picker || !picker.files || !picker.files.length) {
      picker.focus();
      return;
    } else {
      // THE OPEN NOTES FIRST (David, 2026-12-23: "when he hit Send for review, a
      // pop up ... showing all the current open notes ... If even one of the notes
      // is not selected as done, he can't upload his version"). The list is a
      // <dialog> inside this form (includes/note_checks.php), so its ticks go with
      // the upload; until all are ticked, Send for review opens it instead.
      // board_version.php refuses an upload with a note left unticked anyway.
      var dlg = form.querySelector('dialog.nf-dialog');
      if (dlg) {
        var boxes = dlg.querySelectorAll('input[name="notes_done[]"]');
        var left = Array.prototype.filter.call(boxes, function (b) { return !b.checked; }).length;
        if (left) {
          nfCount(dlg);
          if (dlg.showModal) { if (!dlg.open) dlg.showModal(); } else dlg.setAttribute('open', '');
          return;
        }
        if (dlg.open && dlg.close) dlg.close();
      }
    }

    // ⚠ LOCKED WHILE IT IS IN FLIGHT. Naming somebody opens SMTP inline and a
    // version can be tens of megabytes — either is long enough for an impatient
    // second click to send the same thing twice.
    var was = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Working…'; }

    var data = new FormData(form);
    data.append('project_id', form.getAttribute('data-project'));
    data.append('step_id', form.getAttribute('data-step'));
    data.append('item_key', form.getAttribute('data-item'));

    // ⚠ XHR, NOT fetch(), BECAUSE fetch() CANNOT REPORT UPLOAD PROGRESS. David,
    // 2026-10-23, once versions could be 512 MB: "Is there a way we can put a
    // progress bar for uploads?" A file that takes ten minutes to go up behind
    // a button saying "Working…" looks exactly like a frozen page. The bar is
    // the same .upload-progress the ticket and task forms draw (tickets.js),
    // built here because this form is re-rendered by the server after every post.
    var bytes = 0;
    if (picker && picker.files) {
      for (var i = 0; i < picker.files.length; i++) bytes += picker.files[i].size;
    }
    var meter = null, fill = null, say = null;
    if (bytes > 0) {
      meter = document.createElement('div');
      meter.className = 'upload-progress';
      meter.innerHTML = '<div class="progress-track"><div class="progress-fill"></div></div>'
                      + '<div class="progress-label muted small">Preparing upload…</div>';
      fill = meter.querySelector('.progress-fill');
      say = meter.querySelector('.progress-label');
      var anchor = btn ? (btn.closest('.actions') || btn) : null;
      if (anchor && anchor.parentNode === form) form.insertBefore(meter, anchor);
      else form.appendChild(meter);
    }

    function failed(why) {
      if (btn) { btn.disabled = false; btn.textContent = was; }
      if (meter) meter.remove();
      var warn = document.createElement('p');
      warn.className = 'err';
      warn.textContent = why + ' Nothing in this box has been lost.';
      form.insertBefore(warn, form.firstChild);
    }

    var xhr = new XMLHttpRequest();
    var started = Date.now();
    xhr.open('POST', spec.url, true);
    xhr.upload.addEventListener('progress', function (ev) {
      if (!fill || !ev.lengthComputable) return;
      var pct = Math.round((ev.loaded / ev.total) * 100);
      fill.style.width = pct + '%';
      if (btn) btn.textContent = pct < 100 ? 'Uploading ' + pct + '%' : 'Saving…';
      // At 100% the bytes are on the server but the reply is not back yet —
      // saying "done" there would be the lie the bar exists to prevent.
      say.textContent = pct < 100
        ? 'Uploading… ' + pct + '% (' + humanSize(ev.loaded) + ' of ' + humanSize(ev.total) + ')'
          + timeLeft(ev.loaded, ev.total, started)
        : 'Saving on the server…';
    });
    xhr.addEventListener('load', function () {
      // The endpoints answer 200 with their own red line for anything they
      // refuse. Anything else is the host talking (a size limit, the firewall),
      // and its page is not something to pour into the pane.
      if (xhr.status < 200 || xhr.status >= 300) {
        failed('The server refused that (HTTP ' + xhr.status + ')'
               + (xhr.status === 413 ? ' — the file is over the host\'s size limit.' : '.'));
        return;
      }
      pane.innerHTML = xhr.responseText;
      paneReady(which);
      timelineRefresh();
      var fresh = pane.querySelector('.board-comment-box');
      if (fresh) fresh.focus();
    });
    xhr.addEventListener('error', function () {
      failed('That did not go through. Check your connection and try again.');
    });
    xhr.send(data);
  });

  // --- ?open=<step>:<item> --------------------------------------------------
  //
  // What a mention email links to (notify_mentioned_task()): the task itself,
  // not a screen of four hundred rows with "somewhere in here" as the
  // instruction. The group it sits in has to be opened first, because the board
  // starts with every item collapsed.
  // --- the files going with a review --------------------------------------------
  // Pasting, picking and dropping files onto a review, with their thumbnails,
  // moved to assets/review-files.js (2026-10-29) so the review viewer's own
  // box and the Reviews screen get the same list without a second copy.

  // --- the show's naming convention, checked as files are picked -------------
  //
  // David, 2026-10-22: the Brief carries the convention, and an upload whose
  // file does not match it is blocked. The rule rides on the form as
  // data-naming (includes/naming.php built it); each picked file is checked
  // here, the result is listed under the picker, and Send for review stays off
  // until every one passes. board_version.php refuses the same files anyway.
  function namingPad(n, width) {
    var s = String(n);
    while (s.length < width) s = '0' + s;
    return s;
  }

  // ⚠ ON TWO EVENTS. A file PICKED fires 'change'; a file DROPPED or taken off
  // the drop zone's list fires only 'anima:files' (assets/dropzone.js), because
  // writing input.files raises nothing. Listening to 'change' alone let a
  // wrongly named dropped file straight through (David, 2026-10-23).
  function namingCheck(e) {
    var input = e.target;
    if (!input.matches || !input.matches('.board-version-form[data-naming] input[name="versions[]"]')) return;
    var form = input.closest('form');
    var rule;
    try { rule = JSON.parse(form.getAttribute('data-naming')); } catch (err) { return; }
    var re = new RegExp(rule.re, 'i');
    var out = form.querySelector('.naming-check');
    var btn = form.querySelector('button[type="submit"]');
    var bad = 0;
    if (out) out.innerHTML = '';

    Array.prototype.forEach.call(input.files || [], function (f, i) {
      var base = f.name.replace(/\.[^.]*$/, '');
      var expect = rule.next + i - 1 + rule.first;
      var m = re.exec(base);
      var why = '';
      // ⚠ THE NAME IS WORKED OUT PER FILE, because each file picked becomes
      // its OWN version: drop two and the second is v05, not v04. The one
      // shared "rename it to..." line below used to carry the server's example,
      // which is built for the FIRST file only — so on a multi-file upload it
      // told you to name the second one V04, then went on refusing it when you
      // did (David, 2026-10-23).
      var want = (rule.exampleTpl || rule.example).replace('{V}', namingPad(expect, rule.pad));
      // And it says WHICH name it wanted, as the server's identical check has
      // always done. One rule, two implementations, and the one everybody
      // actually reads was the less helpful of them.
      if (!m) why = 'does not follow the naming convention — it should be ' + want;
      else if (parseInt(m[1], 10) !== expect) {
        why = 'is numbered ' + parseInt(m[1], 10) + ', but this one is ' + want;
      }
      if (why) bad++;
      if (!out) return;
      var row = document.createElement('div');
      row.className = 'naming-row ' + (why ? 'is-bad' : 'is-ok');
      row.textContent = (why ? '✗ ' : '✓ ') + f.name + (why ? ' ' + why + '.' : '');
      out.appendChild(row);
    });

    if (out) {
      out.hidden = !input.files || !input.files.length;
      if (bad) {
        var tip = document.createElement('div');
        tip.className = 'naming-row muted';
        // The name is on each line now, so this only says what to do with it.
        tip.textContent = bad === 1
          ? 'Rename it and pick it again.'
          : 'Rename them and pick them again — each file is its own version.';
        out.appendChild(tip);
      }
    }
    form.setAttribute('data-naming-bad', bad ? '1' : '0');
    if (btn) btn.disabled = bad > 0 || form.getAttribute('data-length-bad') === '1';
  }
  document.addEventListener('change', namingCheck);
  document.addEventListener('anima:files', namingCheck);

  // --- no film longer than the shot (David, 2026-12-18) ----------------------
  //
  // "don't allow the new video to be uploaded if it's longer than the system. If
  // it's shorter that's fine, we'll notice in the franky". The shot's frame count
  // and the show's fps ride on the form (board_version_length_attr()); each film
  // picked is measured here by the browser, without uploading it, and Send for
  // review stays off while one is too long. board_version.php reads the length
  // from the file itself and refuses it too.
  function lengthCheck(e) {
    var input = e.target;
    if (!input.matches || !input.matches('.board-version-form[data-frames] input[name="versions[]"]')) return;
    var form = input.closest('form');
    var want = parseInt(form.getAttribute('data-frames'), 10);
    var fps = parseInt(form.getAttribute('data-fps'), 10) || 24;
    var btn = form.querySelector('button[type="submit"]');
    var out = form.querySelector('.length-check');
    if (!out) {
      out = document.createElement('div');
      out.className = 'naming-check length-check';
      var after = form.querySelector('.naming-check') || input.closest('label');
      after.insertAdjacentElement('afterend', out);
    }
    out.innerHTML = '';
    out.hidden = true;
    var films = Array.prototype.filter.call(input.files || [], function (f) {
      return /^video\//.test(f.type) || /\.mp4$/i.test(f.name);
    });
    var check = (form.fkLenCheck = (form.fkLenCheck || 0) + 1);   // a newer pick wins
    var settle = function (bad) {
      if (check !== form.fkLenCheck) return;
      form.setAttribute('data-length-bad', bad ? '1' : '0');
      if (btn) btn.disabled = bad || form.getAttribute('data-naming-bad') === '1';
    };
    if (!films.length || !want) { settle(false); return; }
    if (btn) btn.disabled = true;   // until every film is measured
    var left = films.length, bad = 0;
    films.forEach(function (f) {
      var v = document.createElement('video');
      var url = URL.createObjectURL(f);
      var done = function (sec) {
        URL.revokeObjectURL(url);
        v.removeAttribute('src');
        if (check !== form.fkLenCheck) return;
        if (sec !== null) {
          var got = Math.round(sec * fps);
          var row = document.createElement('div');
          if (got > want) {
            bad++;
            row.className = 'naming-row is-bad';
            row.textContent = '✗ ' + f.name + ' is ' + got + ' frames, but this shot is ' + want
              + ' on the breakdown (' + (got - want) + ' too many). Trim it, or ask Production to lengthen the shot on the Shots tab.';
          } else {
            row.className = 'naming-row is-ok';
            row.textContent = '✓ ' + f.name + ' is ' + got + ' frames' + (got < want
              ? ', ' + (want - got) + ' short of the breakdown (' + want + '): that is allowed, Franky will show the gap.'
              : ', as the breakdown says.');
          }
          out.appendChild(row);
          out.hidden = false;
        }
        if (--left === 0) settle(bad > 0);
      };
      v.preload = 'metadata';
      v.muted = true;
      v.onloadedmetadata = function () {
        if (isFinite(v.duration) && v.duration > 0) { done(v.duration); return; }
        // Some recordings only know their length once read to the end.
        v.ontimeupdate = function () { v.ontimeupdate = null; done(isFinite(v.duration) ? v.duration : null); };
        try { v.currentTime = 1e9; } catch (err) { done(null); }
      };
      v.onerror = function () { done(null); };   // cannot tell here: the server checks it
      v.src = url;
    });
  }
  document.addEventListener('change', lengthCheck);
  document.addEventListener('anima:files', lengthCheck);

  // --- the task's Timeline: every entry opens in a pop-up --------------------
  //
  // David, 2026-10-22: "in every scroll I can access virtually anything that
  // will open with a pop up so I don't have to leave the timeline. Everything
  // should be interactive." Each entry carries its whole content in a
  // <template>; clicking the entry shows it over the panel. Links, thumbnails
  // and buttons INSIDE an entry keep their own job — a vignette expands in the
  // lightbox, a link opens — so only a click on the entry itself opens this.
  var tlModal = null;

  function tlClose() {
    if (!tlModal) return;
    tlModal.remove();
    tlModal = null;
  }

  function tlOpen(entry) {
    var tpl = entry.querySelector('template.tl-pop');
    if (!tpl || !panelInner) return;
    tlClose();
    tlModal = document.createElement('div');
    tlModal.className = 'tl-modal-veil';
    var box = document.createElement('div');
    box.className = 'tl-modal';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    var x = document.createElement('button');
    x.type = 'button';
    x.className = 'tl-modal-close';
    x.setAttribute('aria-label', 'Close');
    x.textContent = '×';
    box.appendChild(x);
    box.appendChild(tpl.content.cloneNode(true));
    tlModal.appendChild(box);
    // Inside the panel, so the panel's own handlers (the jump to a tab) see
    // what is clicked in it.
    panelInner.appendChild(tlModal);
    x.focus();
  }

  document.addEventListener('click', function (e) {
    if (!e.target.closest) return;
    if (tlModal) {
      // A button that goes to another tab has already done so (the panel's
      // handler runs first); the pop-up has nothing left to show.
      if (e.target === tlModal || e.target.closest('.tl-modal-close') || e.target.closest('.tl-go')) {
        tlClose();
      }
      return;
    }
    var entry = e.target.closest('.tl-entry');
    if (!entry || e.target.closest('a, button, video, input, select, textarea')) return;
    tlOpen(entry);
  });

  document.addEventListener('keydown', function (e) {
    var entry = e.target.closest ? e.target.closest('.tl-entry') : null;
    if (entry && !tlModal && (e.key === 'Enter' || e.key === ' ') && e.target === entry) {
      e.preventDefault();
      tlOpen(entry);
    }
  });

  // Escape closes the pop-up and nothing else — not the panel behind it. A
  // picture expanded from inside the pop-up closes first, by its own handler.
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || !tlModal) return;
    if (document.body.classList.contains('lightbox-lock')) return;
    e.stopImmediatePropagation();
    tlClose();
  }, true);

  (function openFromUrl() {
    var q = new URLSearchParams(window.location.search);
    var want = q.get('open');
    if (!want) return;
    // Which tab, and which row inside it — what board_task_path() writes.
    // "timeline" is what the tab is CALLED; "activity" is what its data-tab
    // has always been, and renaming that would break every link already
    // pasted into Slack. So the URL says the friendly word and this maps it.
    var tabWanted = q.get('tab') || '';
    if (tabWanted === 'timeline') tabWanted = 'activity';
    var fragWanted = (window.location.hash || '').replace(/^#/, '');
    panelWants = { tab: tabWanted, frag: fragWanted };
    var bits = want.split(':');
    if (bits.length < 2) return;
    var btn = document.querySelector('.board-open-task[data-step="' + CSS.escape(bits[0])
            + '"][data-item="' + CSS.escape(bits.slice(1).join(':')) + '"]');
    if (!btn) return;
    // Both wrappers, in the board's own vocabulary: a group is shut with
    // `is-shut`, a shot is opened with `is-open`. Un-shutting the group first,
    // for the reason setAll() gives — opening a row inside a collapsed group
    // changes nothing anybody can see.
    var group = btn.closest('.board-group');
    if (group) unshutGroup(group);
    var item = btn.closest('.board-item');
    if (item) {
      item.classList.add('is-open');
      var c = item.querySelector('.board-row-item .board-caret');
      if (c) c.setAttribute('aria-expanded', 'true');
    }
    btn.scrollIntoView({ block: 'center' });
    panelOpen(btn);
  }());

  // --- Copy URL --------------------------------------------------------------
  //
  // David asked for this in four places on 2026-10-23 — the board's own
  // column, each comment, each version and review, and the timeline — so
  // there is one handler and one button class for all of them. The element
  // carries a PATH; the absolute address is the browser's to build, because
  // PHP guessing the host is how "http://localhost" ends up in Slack.
  function copied(btn, ok, url) {
    var was = btn.textContent;
    btn.textContent = ok ? 'Copied' : 'Copy failed';
    btn.classList.toggle('is-copied', ok);
    setTimeout(function () {
      btn.textContent = was;
      btn.classList.remove('is-copied');
    }, ok ? 1400 : 2000);
    // ⚠ NEVER A DEAD END. Both clipboard routes can be refused — an insecure
    // origin, a browser policy, a window that does not have focus — and a
    // button that just says "failed" leaves somebody with no way to get the
    // link at all. The prompt is ugly and it is selectable, which is the whole
    // point: Ctrl-C works from it.
    if (!ok && url) window.prompt('Copy this link:', url);
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('.board-copy-url') : null;
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();          // never also opens the row behind it

    var url = new URL(btn.getAttribute('data-copy') || '', window.location.href).href;

    // navigator.clipboard needs a secure context; the fallback is for a studio
    // running this over plain http on the LAN, where it would otherwise fail
    // silently and look like a broken button.
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(url)
        .then(function () { copied(btn, true); })
        .catch(function () { copied(btn, false, url); });
      return;
    }
    var box = document.createElement('textarea');
    box.value = url;
    box.setAttribute('readonly', '');
    box.style.cssText = 'position:fixed;top:-1000px;opacity:0';
    document.body.appendChild(box);
    box.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
    document.body.removeChild(box);
    copied(btn, ok, url);
  });

  if (panelClose) panelClose.addEventListener('click', panelShut);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && panel && !panel.hidden) panelShut();
  });

  /**
   * The same cell exists twice while the panel is open — once in the row behind
   * it, once in the panel. A save through either has to move both, or closing
   * the panel would reveal a row still showing the old value.
   */
  function mirror(el) {
    var step = el.getAttribute('data-step');
    var item = el.getAttribute('data-item');
    var field = el.getAttribute('data-field');
    if (!step || !item) return;

    // ⚠ MATCHED ON THE CONTROL'S KIND, never on its whole class string. The
    // first version compared className, and save() adds `is-saved` to the cell
    // it has just written one line before calling this — so the two copies
    // never looked alike and the row silently kept the old value.
    var KINDS = ['board-status', 'board-crew', 'board-due', 'board-text'];
    var kind = null;
    KINDS.forEach(function (k) { if (el.classList.contains(k)) kind = k; });
    if (!kind) return;

    var sel = '[data-step="' + step + '"][data-item="' + item + '"]';
    Array.prototype.forEach.call(document.querySelectorAll(sel), function (other) {
      if (other === el || !other.classList.contains(kind)) return;
      // A text cell is only the same cell when it is the same field.
      if (field && other.getAttribute('data-field') !== field) return;
      if (other.value === el.value) return;
      other.value = el.value;
      if (other.matches('.board-status')) {
        var opt = other.options[other.selectedIndex];
        var color = opt ? opt.getAttribute('data-color') : '';
        other.style.background = color ? tint(color) : '';
        other.style.color = color || '';
      }
    });

    // The row's own attributes feed the filters, and its shot's bar and derived
    // status are drawn from the row, so both are refreshed from whichever copy
    // was touched.
    var rowCtl = document.querySelector('.board-row-task ' + sel);
    var host = rowCtl ? rowCtl.closest('.board-row-task') : null;
    if (host) {
      var st = host.querySelector('.board-status');
      var cr = host.querySelector('.board-crew');
      var du = host.querySelector('.board-due');
      if (st) host.setAttribute('data-status', st.value === '' ? '__none' : st.value);
      if (cr) host.setAttribute('data-crew', cr.value === '' ? '__none' : cr.value);
      if (du) host.setAttribute('data-due', du.value);
      var item2 = host.closest('.board-item');
      if (item2) { redrawDerived(item2); redrawBar(item2); }
      redrawGroupBar(host.closest('.board-group'));
    }
  }

  // For the review viewer (assets/review-viewer.js), which posts a review from
  // outside the panel's own forms and has to leave the pane exactly as a post
  // from inside it would: re-rendered, re-armed, and the timeline caught up.
  window.animaBoard = {
    paneReady: paneReady,
    timelineRefresh: timelineRefresh
  };

  // --- subscribing to tasks (David, 2026-11-20, migration 108) ---------------
  //
  // "a way to select all or by and the tasks and add a subscription button,
  // that will basically means that whoever is subscribed to a task, will get
  // notifications on all the tasks they're subscribed to".
  //
  // A box on every task row (.board-pick), one on each shot or asset that ticks
  // all of its tasks (.board-pick-item), and one in the heading (#boardPickAll).
  // Shift-click ticks the run between the last box and this one. While anything
  // is ticked the bar at the bottom says how many and offers Subscribe,
  // Unsubscribe and Clear; each is ONE post to board_api.php for the lot.
  //
  // ⚠ "ALL" IS WHAT THE FILTERS SHOW. A row the filters hid (hidden on the row,
  // its shot or its group) is never ticked by "all", a shot's box or a shift
  // run, and is unticked the moment a filter hides it, so the number on the bar
  // is always the tasks you can see. A row inside a SHUT shot still counts:
  // shutting a shot is tidying, not filtering, and the shot's box says so.
  //
  // The panel's bell (.board-follow-btn) is the same post for one task.

  function followPost(projectId, keys, on) {
    var body = new URLSearchParams();
    body.set('follow_tasks', '1');
    body.set('project_id', projectId);
    body.set('on', on ? '1' : '0');
    body.set('tasks', JSON.stringify(keys));
    return fetch('board_api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().catch(function () {
        throw new Error('The server did not answer in a way this page understands. '
                      + 'Your session may have expired — reload the page.');
      });
    }).then(function (data) {
      if (!data.ok) throw new Error(data.error || 'That did not save.');
      return data;
    });
  }

  function pickKey(cb) {
    var item = cb.closest('.board-item');
    return cb.getAttribute('data-step') + ':' + (item ? item.getAttribute('data-item') : '');
  }

  // The little bell on the row of each task just (un)subscribed.
  function markFollowing(keys, on) {
    keys.forEach(function (k) {
      var at = k.indexOf(':');
      var step = k.slice(0, at), itemKey = k.slice(at + 1);
      // Any row's: a whole-show deliverable's button sits on its item row (2026-11-24).
      var btn = document.querySelector('.board-open-task[data-step="' + step + '"][data-item="'
                                        + (window.CSS && CSS.escape ? CSS.escape(itemKey) : itemKey) + '"]');
      var bell = btn ? btn.parentNode.querySelector('.board-following') : null;
      if (bell) bell.hidden = !on;
    });
  }

  // The panel's own button: one task.
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.board-follow-btn');
    if (!btn || btn.disabled) return;
    var on = btn.getAttribute('aria-pressed') !== 'true';
    var key = btn.getAttribute('data-step') + ':' + btn.getAttribute('data-item');
    btn.disabled = true;
    followPost(btn.getAttribute('data-project'), [key], on).then(function (data) {
      btn.disabled = false;
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      btn.classList.toggle('is-on', on);
      var label = btn.querySelector('span');
      if (label) label.textContent = on ? 'Subscribed' : 'Subscribe';
      btn.title = on ? 'You subscribed to this task. Press to stop hearing about it.'
                     : 'Hear about every change to this task in your bell and your email summary.';
      markFollowing([key], on);
      say(on ? 'Subscribed. You will hear about every change to this task.' : 'Unsubscribed from this task.', false);
    }).catch(function (err) {
      btn.disabled = false;
      say(err.message, true);
    });
  });

  var pickBar = document.getElementById('boardPickBar');
  if (pickBar) {
    var pickAll = document.getElementById('boardPickAll');
    var pickCount = document.getElementById('boardPickCount');
    var pickOn = document.getElementById('boardPickOn');
    var pickOff = document.getElementById('boardPickOff');
    var pickClear = document.getElementById('boardPickClear');
    var lastPick = null;

    function allPicks() { return Array.prototype.slice.call(document.querySelectorAll('.board-pick')); }

    // Shown by the filters: not hidden on its row, its shot or its group.
    function shown(el) {
      var row = el.closest('.board-row');
      var item = el.closest('.board-item');
      var group = el.closest('.board-group');
      return !(row && row.hidden) && !(item && item.hidden) && !(group && group.hidden);
    }

    function syncPicks() {
      var picks = allPicks();
      var vis = picks.filter(shown);
      var ticked = picks.filter(function (c) { return c.checked; });

      // Each shot's box: ticked when all its shown tasks are, half when some.
      Array.prototype.forEach.call(document.querySelectorAll('.board-pick-item'), function (box) {
        var mine = Array.prototype.filter.call(box.closest('.board-item').querySelectorAll('.board-pick'), shown);
        var on = mine.filter(function (c) { return c.checked; }).length;
        box.checked = mine.length > 0 && on === mine.length;
        box.indeterminate = on > 0 && on < mine.length;
      });
      if (pickAll) {
        var onAll = vis.filter(function (c) { return c.checked; }).length;
        pickAll.checked = vis.length > 0 && onAll === vis.length;
        pickAll.indeterminate = onAll > 0 && onAll < vis.length;
      }

      pickBar.hidden = ticked.length === 0;
      document.body.classList.toggle('has-pickbar', ticked.length > 0);
      if (pickCount) pickCount.textContent = ticked.length + (ticked.length === 1 ? ' task' : ' tasks') + ' selected';
      Array.prototype.forEach.call(document.querySelectorAll('.board-row'), function (row) {
        var c = row.querySelector('.board-pick');
        row.classList.toggle('is-picked', !!(c && c.checked));
      });
    }

    function setPicks(list, on) { list.forEach(function (c) { c.checked = on; }); }

    // A task's box. `click` rather than `change`, because only the click knows
    // whether Shift was held.
    document.addEventListener('click', function (e) {
      var cb = e.target.closest('.board-pick');
      if (!cb) return;
      if (e.shiftKey && lastPick && lastPick !== cb && document.contains(lastPick)) {
        var vis = allPicks().filter(shown);
        var a = vis.indexOf(lastPick), b = vis.indexOf(cb);
        if (a !== -1 && b !== -1) setPicks(vis.slice(Math.min(a, b), Math.max(a, b) + 1), cb.checked);
      }
      lastPick = cb;
      syncPicks();
    });

    // A shot's or asset's box: all of its tasks the filters show.
    document.addEventListener('change', function (e) {
      var box = e.target.closest('.board-pick-item');
      if (!box) return;
      setPicks(Array.prototype.filter.call(box.closest('.board-item').querySelectorAll('.board-pick'), shown), box.checked);
      syncPicks();
    });

    if (pickAll) pickAll.addEventListener('change', function () {
      if (pickAll.checked) setPicks(allPicks().filter(shown), true);
      else setPicks(allPicks(), false);
      syncPicks();
    });

    // A filter that hides a ticked task unticks it.
    document.addEventListener('board:filtered', function () {
      allPicks().forEach(function (c) { if (c.checked && !shown(c)) c.checked = false; });
      syncPicks();
    });

    function clearPicks() { setPicks(allPicks(), false); lastPick = null; syncPicks(); }
    if (pickClear) pickClear.addEventListener('click', clearPicks);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !pickBar.hidden && (!panel || panel.hidden)) clearPicks();
    });

    var pickCrew = document.getElementById('boardPickCrew');
    var pickStatus = document.getElementById('boardPickStatus');
    var barControls = [pickOn, pickOff, pickCrew, pickStatus].filter(Boolean);
    function busy(on) { barControls.forEach(function (c) { c.disabled = on; }); }

    function sendPicks(on) {
      var keys = allPicks().filter(function (c) { return c.checked; }).map(pickKey);
      if (!keys.length) return;
      busy(true);
      followPost(pickBar.getAttribute('data-project'), keys, on).then(function (data) {
        busy(false);
        markFollowing(keys, on);
        clearPicks();
        say(data.message || 'Saved.', false);
      }).catch(function (err) {
        busy(false);
        say(err.message, true);
      });
    }
    if (pickOn) pickOn.addEventListener('click', function () { sendPicks(true); });
    if (pickOff) pickOff.addEventListener('click', function () { sendPicks(false); });

    // ASSIGN and CHANGE STATUS on every ticked task (David, 2026-11-20). One
    // post; when it is agreed, each ticked row's own dropdown is set to match,
    // so the row, its shot's bar and the filters read the new value without a
    // reload. The selection stays ticked, so a status and an assignee can be
    // given to the same tasks one after the other.
    function bulkApply(sel, field) {
      var value = sel.value;
      if (value === '__pick') return;
      var ticked = allPicks().filter(function (c) { return c.checked; });
      var keys = ticked.map(pickKey);
      if (!keys.length) { sel.value = '__pick'; return; }

      var body = new URLSearchParams();
      body.set(field, '1');
      body.set('project_id', pickBar.getAttribute('data-project'));
      body.set('value', value);
      body.set('tasks', JSON.stringify(keys));
      busy(true);
      fetch('board_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
        credentials: 'same-origin'
      }).then(function (r) {
        return r.json().catch(function () {
          throw new Error('The server did not answer in a way this page understands. '
                        + 'Your session may have expired — reload the page.');
        });
      }).then(function (data) {
        if (!data.ok) throw new Error(data.error || 'That did not save.');
        busy(false);
        sel.value = '__pick';
        var items = [], groups = [];
        ticked.forEach(function (c) {
          var row = c.closest('.board-row');
          var ctl = row && row.querySelector(field === 'bulk_status' ? '.board-status' : '.board-crew');
          if (ctl && ctl.tagName === 'SELECT') {
            ctl.value = value;
            ctl.setAttribute('data-was', value);
            if (field === 'bulk_status') {
              ctl.style.background = data.color ? tint(data.color) : '';
              ctl.style.color = data.color || '';
            }
          }
          if (row && row.classList.contains('board-row-task')) {
            row.setAttribute(field === 'bulk_status' ? 'data-status' : 'data-crew', value === '' ? '__none' : value);
          }
          var item = c.closest('.board-item');
          if (item && items.indexOf(item) === -1) items.push(item);
          var group = c.closest('.board-group');
          if (group && groups.indexOf(group) === -1) groups.push(group);
        });
        if (field === 'bulk_status') {
          items.forEach(function (it) { redrawDerived(it); redrawBar(it); });
          groups.forEach(redrawGroupBar);
        }
        say(data.message || 'Saved.', false);
      }).catch(function (err) {
        busy(false);
        sel.value = '__pick';
        say(err.message, true);
      });
    }
    if (pickCrew) pickCrew.addEventListener('change', function () { bulkApply(pickCrew, 'bulk_crew'); });
    if (pickStatus) pickStatus.addEventListener('change', function () { bulkApply(pickStatus, 'bulk_status'); });

    syncPicks();
  }

}());
