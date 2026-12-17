<?php
// Every open card, on every show, in one list.
//
// David, 2026-10-07: "I still want the general task menu so we can see all the
// open tasks with and without project to see the progress across multiple
// projects."
//
// ⚠ THIS IS A VIEW, NOT A CONTAINER, and the distinction decided the whole
// build. The earlier reading of "a general Tasks area" was a place cards LIVE
// before they are sorted into shows — that needs a board with no project, which
// needs statuses with no project, which is a schema argument (ROADMAP). What was
// actually wanted is to SEE ACROSS the shows, and that needs nothing new at all:
// the cards already exist, each on its own project, and this reads them together.
//
// So there is no migration here, nothing is stored, and a card shown on this
// page is the same row the project's own board draws. The two cannot disagree,
// because ticket_select_sql() is the one place either of them asks.
//
// Most changes still happen on the card. Status is the exception (David,
// 2026-10-17: "make this status column editable in this context"): each row
// offers its own project's statuses, saved through set_ticket_status(), the
// same function the board's drag uses, so the two cannot disagree.
//
// THE GLOBAL OVERVIEW (David, 2026-12-15): "let's make studio tasks the global
// overview page where we can see, filter and check today, future and past tasks
// being work globally" (STUDIO-123). So since then this page also lists
// PRODUCTION TASKS (one Department's work on one shot or asset, from Spell,
// dated by the schedule) beside the cards, opens on a Today view with a count
// for Today / Upcoming / Overdue / All, and filters all of it by show, person,
// Department, status, priority, kind and dates. Still a VIEW: nothing new is
// stored, and a production task is changed where it always was.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/statuses.php';
require_once __DIR__ . '/includes/mailer.php';   // create_ticket() emails the assignee when a card is owned
require_once __DIR__ . '/includes/tickets.php';
require_once __DIR__ . '/includes/ai.php';   // ai_configured(), for the transcript button
require_once __DIR__ . '/includes/studio.php';
require_once __DIR__ . '/includes/episodes.php';
require_once __DIR__ . '/includes/timelog.php';
require_once __DIR__ . '/includes/project_color.php';
require_once __DIR__ . '/includes/breakdown.php';   // task_thumbs(), item_thumbs(): the row thumbnails   // the line in each show's colour    // the Logged column: fmt_hours(), logged_by_progress()   // episode_task_label(), naming an episode's production task
require_login();

$userId = (int)($_SESSION['user_id'] ?? 0);
$today  = date('Y-m-d');

// --- what is being looked at ------------------------------------------------
// Read FIRST, before any save below, because every save sends the page back to
// the same view and filters it was posted from. A status changed on page 3 of
// "Overdue, FCM" that landed on an unfiltered Today would lose the person their
// place on every single click.
//
// The default view is Today (David, 2026-12-15: "today and overview as
// default"). The filters are pick-several with Include / Exclude, read through
// includes/filters.php like every other filter on the platform.
$view      = (string)($_GET['view'] ?? 'today');
$fKind     = filter_get('kind');
$fProject  = filter_get('project');
$fPerson   = filter_get('person');
$fDept     = filter_get('dept');
$fStatus   = filter_get('status');
$fPrio     = filter_get('prio');
$okDate    = function ($v): string {
    $v = trim((string)$v);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';
};
$fromDate  = $okDate($_GET['from'] ?? '');
$toDate    = $okDate($_GET['to'] ?? '');
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) [$fromDate, $toDate] = [$toDate, $fromDate];
// Finished work is OFF by default and one click away. "Open tasks" is what was
// asked for, but "what did we get through" is a fair question too.
$showDone    = ($_GET['done'] ?? '') === '1';
$showSnoozed = ($_GET['snoozed'] ?? '') === '1';
$page        = max(1, (int)($_GET['page'] ?? 1));
// Group by show (the default) or by person (David, 2026-12-16: "in the studio
// task view, let's make a new feature to toggle the grouping by project or by
// assignee"). In the address with the filters, so it is remembered with them.
$groupBy     = (($_GET['group'] ?? '') === 'person') ? 'person' : 'project';
// Sort by the task's name as well as by due date (David, 2026-12-17: "let's also
// add a sort option for the tasks names"). Due date stays the default.
$sortBy      = in_array($_GET['sort'] ?? '', ['name', 'name_desc'], true) ? (string)$_GET['sort'] : 'due';

/** The current address's parameters, with some changed (null removes one). */
function st_params(array $over = []): array {
    global $view, $fKind, $fProject, $fPerson, $fDept, $fStatus, $fPrio, $fromDate, $toDate, $showDone, $page, $groupBy, $sortBy;
    $p = ['view' => $view];
    foreach (['kind' => $fKind, 'project' => $fProject, 'person' => $fPerson, 'dept' => $fDept,
              'status' => $fStatus, 'prio' => $fPrio] as $name => $f) {
        if (!$f['on']) continue;
        $p[$name] = $f['in'];
        if ($f['not']) $p[$name . '_not'] = '1';
    }
    if ($fromDate !== '') $p['from'] = $fromDate;
    if ($toDate !== '')   $p['to']   = $toDate;
    if ($showDone)        $p['done'] = '1';
    if ($page > 1)        $p['page'] = $page;
    if ($groupBy === 'person') $p['group'] = 'person';
    if ($sortBy !== 'due')     $p['sort'] = $sortBy;
    foreach ($over as $k => $v) {
        if ($v === null) unset($p[$k]); else $p[$k] = $v;
    }
    return $p;
}
function st_url(array $over = []): string {
    return 'alltasks.php?' . http_build_query(st_params($over));
}
// Where a save goes back to. Always carries at least the view, so a flash
// message is never lost to the "remembered view" hop (see the script below the
// table, which only steps in when the address is empty).
$back = $showSnoozed ? 'alltasks.php?snoozed=1' : st_url();

// Where a card can go: every live show, the Studio first. ticket_file_targets()
// is the one list the Project dropdown on every card list reads.
//
// ⚠ READ ONCE, UP HERE, FOR BOTH CONTROLS. The per-row Project picker and the
// New task dialog are the same choice asked in two places, and a second query
// for the second one could order them differently or include an archived show in
// one and not the other. It is also out of the "this page has rows" branch on
// purpose: the create dialog has to exist on an EMPTY Studio Tasks, which is
// exactly when somebody wants to add the first card.
$fileTargets = can_edit() ? ticket_file_targets($pdo) : [];

// --- create a card from here ------------------------------------------------
//
// David, 2026-10-16: "ok but I still can't create task from this view." The
// Studio Tasks tab had a button through to the Studio's board and nothing else,
// which answered a question he had not asked. A cross-project list is where a
// card that belongs to no show is thought of in the first place.
//
// ⚠ TASKS ONLY, DELIBERATELY. A ticket is a problem attached to a shot, an
// asset or a pipeline step on ONE show, and those pickers cannot be drawn until
// a project is chosen — a project selector that rebuilt three other selectors
// under it is the board, and the board already exists. The dialog says so and
// links there.
//
// The card is created through the same create_ticket() the board uses, so the
// seq race, the status rules and the assignee notification cannot drift between
// the two screens.
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    $newProject = !empty($_POST['project_id']) ? (int)$_POST['project_id'] : null;

    // ⚠ THE STATUS IS CHOSEN HERE, NOT ON THE FORM. Board columns are a
    // project's OWN vocabulary, so a status picker would have to be rebuilt
    // every time the project dropdown changed. A new card starts in its
    // project's first column, which is what dragging it onto the board would
    // have done anyway; an unfiled card gets no status because there is no
    // vocabulary it could belong to.
    $startStatus = null;
    if ($newProject) {
        [$cols] = ticket_board_columns($pdo, $newProject);
        if ($cols) $startStatus = (int)$cols[0]['id'];
    }

    try {
        $made = create_ticket($pdo, $newProject, [
            'title'             => $_POST['title'] ?? '',
            'description'       => $_POST['description'] ?? '',
            // Task or ticket, chosen on the form (David, 2026-10-19). create_ticket()
            // normalises anything but 'ticket' to 'task', and refuses a ticket with
            // no owner — the Owner field is made required for a ticket to match.
            'type'              => (($_POST['type'] ?? 'task') === 'ticket') ? 'ticket' : 'task',
            'status_id'         => $startStatus,
            'priority'          => $_POST['priority'] ?? 'medium',
            'assigned_crew_id'  => $_POST['assigned_crew_id'] ?? null,
            'due_date'          => $_POST['due_date'] ?? null,
        ], !empty($_FILES['attachments']) ? normalize_files_array($_FILES['attachments']) : [], $userId);
        flash('ok', ucfirst($made['type']) . ' ' . $made['ref'] . ' created. '
                  . trim(implode(' ', $made['notes'])));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: ' . $back);
    exit;
}


// --- file or move one card ----------------------------------------------------
//
// David, 2026-10-12: "make sure a dropdown is always available in this view for
// the tasks that don't have a project assigned yet." And 2026-10-16: "for the
// tasks we need to always have a drop down menu available so we can classify
// the tasks to any project or studio wise." So every row carries one now, filed
// or not: a card filed on the wrong show has to be movable from the same list
// that filed it, or the mistake costs a trip to the card.
//
// ⚠ PER CARD, NEVER A BULK BUTTON. "Confirm actual FCM/FIFA deadline with Corey"
// is FCM's work, not the studio's, and a card filed against the wrong show is
// harder to find than one filed against nothing — the wrong one looks handled.
// The handler and the dropdown live in includes/tickets.php, shared with My tasks.
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_ticket_project'])) {
    refile_ticket_from_post($pdo, $userId);
    // Back to the view and filters the save was made from ($back, above).
    header('Location: ' . $back);
    exit;
}

// The Status dropdown. Same rights as dragging a card on the board.
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_ticket_status'])) {
    try {
        $t = load_ticket($pdo, (int)($_POST['ticket_id'] ?? 0));
        $sid = (int)($_POST['status_id'] ?? 0);
        if (!$t || $sid <= 0) throw new RuntimeException('Pick a status for the card.');
        $st = set_ticket_status($pdo, $t, $sid, $userId);
        $said = ticket_ref($t) . ' moved to ' . $st['name'] . '.';
        // A finished card leaves this list (it shows open work), so say where it went.
        if (ticket_status_is_done($st) && !$showDone) {
            $said .= ' It is finished, so it is now under "include finished work".';
        }
        flash('ok', $said);
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: ' . $back);
    exit;
}

// --- the due date, edited where it is shown -----------------------------------
//
// David, 2026-12-17: "for some reason I can't select today's due date on a task".
// The only date box on a card's row was Snooze, which rightly refuses today (a
// snooze hides the card until a FUTURE day), and the due date itself was plain
// text. Now the due date is its own box, as on My tasks (2026-12-15), and Snooze
// is labelled. Editors + admins only, the same gate as Snooze and the card page's
// Due field; any card, since this is the cross-show list. set_ticket_due_date()
// writes the change into the card's thread.
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_due_date'])) {
    try {
        $t = load_ticket($pdo, (int)($_POST['ticket_id'] ?? 0));
        if (!$t) throw new RuntimeException('That card no longer exists.');
        flash('ok', set_ticket_due_date($pdo, $t, $_POST['due_date'] ?? '', $userId));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: ' . $back);
    exit;
}

// --- snooze / un-snooze (migration 054) -------------------------------------
// A wake-up date from the cross-project list. Editors + admins only, the same
// gate the status change above carries. Snooze hides the card from every active
// list; un-snooze brings it back. The hiding lives in snooze_exclude_sql().
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['snooze'])) {
    try {
        $ticketId = (int)($_POST['ticket_id'] ?? 0);
        if (!load_ticket($pdo, $ticketId)) throw new RuntimeException('That card no longer exists.');
        $date  = trim($_POST['snoozed_until'] ?? '');
        $clear = ($_POST['snooze'] === 'clear') || $date === '';
        if (!$clear && $date <= date('Y-m-d')) {
            throw new RuntimeException('Pick a date in the future to snooze to.');
        }
        flash('ok', snooze_ticket($pdo, $ticketId, $clear ? null : $date, $userId));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: ' . (!empty($_POST['from_snoozed']) ? 'alltasks.php?snoozed=1' : $back));
    exit;
}

$ready = column_exists($pdo, 'tickets', 'id');

// Snoozed cards (migration 054) are hidden here the same way they are hidden
// from the board and My tasks, with their own one-click view so they can be
// found and woken early. "Snoozed" and "Finished" are separate questions, so the
// Snoozed view shows snoozed cards whatever their status, and it keeps the plain
// list it always had: the time views below are about work, and a snoozed card is
// work somebody deliberately put away.
$hasSnooze = column_exists($pdo, 'tickets', 'snoozed_until');

// ===========================================================================
// LOAD. Two kinds of work, read separately and then poured into ONE list of
// plain rows ($items), so everything below this block (the time views, the
// filters, the counts, the table) treats a card and a production task alike.
//
// David, 2026-12-15: production tasks belong here, "yes, include them". A card
// is a ticket or task (tickets table); a production task is one Department's
// work on one shot or asset (progress), dated by the schedule.
// ===========================================================================
$items = [];
$tooMany = false;               // the production read hit its safety cap
$prodLimit = 5000;
$finishedCap = 500;
$stHasBegun = $ready && column_exists($pdo, 'statuses', 'counts_as_started');

/** Has this row's work begun and is somebody on it right now? See status_has_begun(). */
$isActive = function (?string $name, ?string $mapsTo, $blocked, $begun) use ($stHasBegun): bool {
    if ($name === null || $name === '') return false;           // no status: untouched
    if ($mapsTo === 'approved' || $mapsTo === 'delivered') return false;  // finished, or waiting on review
    if ((int)$blocked === 1) return false;                       // On hold is not being worked
    $st = ['name' => $name];
    if ($stHasBegun && $begun !== null) $st['counts_as_started'] = (int)$begun;
    return status_has_begun($st);
};

if ($ready && $showSnoozed && $hasSnooze) {
    $where = 't.archived = 0 AND t.snoozed_until IS NOT NULL AND t.snoozed_until > CURDATE()'
           . overhead_exclude_sql($pdo);
    foreach ($pdo->query(ticket_select_sql() . " WHERE {$where} ORDER BY t.snoozed_until, p.code, t.seq") as $r) {
        $items[] = ['kind' => 'card', 'row' => $r, 'done' => false];
    }
} elseif ($ready) {
    // --- open cards ---------------------------------------------------------
    // ⚠ "OPEN" IS A PROPERTY OF THE STATUS, not a guess from its name. A status
    // counts as finished when the project said it maps to approved — the same
    // test the dashboard and My tasks use. Overhead cards (migration 052) are
    // the standing time buckets, not work to get through, so they never belong
    // on a task list.
    $where = "t.archived = 0 AND (st.maps_to IS NULL OR st.maps_to <> 'approved')"
           . snooze_exclude_sql($pdo) . overhead_exclude_sql($pdo);
    foreach ($pdo->query(ticket_select_sql() . " WHERE {$where}") as $r) {
        $items[] = ['kind' => 'card', 'row' => $r, 'done' => false];
    }

    // --- open production tasks ----------------------------------------------
    // On live shows only (active / setup / signoff), the same gate My tasks
    // uses, so a wrapped show's leftovers do not haunt the overview. And only
    // work that is somebody's or is on the calendar: a show breaks down into
    // every shot times every Department, and the cells nobody is on and nobody
    // has planned are a to-do list for Production, not "work being done" —
    // Spell is where those are assigned.
    //
    // ⚠ CAPPED, because this is the one read that grows with the size of a show.
    // STUDIO-119 was Anima freezing; a page that pulled every progress row on
    // every show would be the next one. The schedule join uses its unique key
    // (step_id, item_key), and progress is reached through idx_progress_project.
    try {
        $begunCol = $stHasBegun ? 'st.counts_as_started' : 'NULL';
        $q = $pdo->query(
            "SELECT pr.id AS progress_id, pr.project_id, pr.step_id, pr.item_key, pr.status_id,
                    pr.crew_id, pr.updated_at,
                    p.code AS project_code, p.name AS project_name,
                    ps.name AS step_name, ps.color AS step_color, ps.deadline,
                    s.episode, s.shot_code, a.name AS asset_name,
                    st.name AS status_name, st.color AS status_color, st.maps_to AS status_maps_to,
                    st.is_blocked AS status_blocked, {$begunCol} AS status_begun,
                    sc.start_date, sc.end_date, c.name AS crew_name
               FROM progress pr
               JOIN projects p ON p.id = pr.project_id AND p.status IN ('active','setup','signoff')
               JOIN pipeline_steps ps ON ps.id = pr.step_id
               LEFT JOIN shots  s ON s.id = pr.shot_id
               LEFT JOIN assets a ON a.id = pr.asset_id
               LEFT JOIN statuses st ON st.id = pr.status_id
               LEFT JOIN schedule sc ON sc.step_id = pr.step_id AND sc.item_key = pr.item_key
               LEFT JOIN crew c ON c.id = pr.crew_id
              WHERE (st.maps_to IS NULL OR st.maps_to <> 'approved')
                AND COALESCE(st.is_excluded, 0) = 0
                AND (pr.crew_id IS NOT NULL OR sc.id IS NOT NULL
                     OR EXISTS (SELECT 1 FROM progress_crew pc WHERE pc.progress_id = pr.id))
              LIMIT " . ($prodLimit + 1)
        );
        $n = 0;
        foreach ($q as $r) {
            if (++$n > $prodLimit) { $tooMany = true; break; }
            $items[] = ['kind' => 'production', 'row' => $r, 'done' => false];
        }
    } catch (Throwable $e) {
        // Never take the whole page down for the newer half of it: the cards
        // above are still worth seeing. Logged, and said on screen below.
        error_log('[Anima studio tasks] production: ' . $e->getMessage());
        $prodError = true;
    }

    // --- finished work, only when asked ---------------------------------------
    // Off by default (open work is the question), one click away for looking
    // back: what was finished, and when. Between the From / To dates when given,
    // else the last 30 days, so the switch can never pull the studio's whole
    // history onto one page. Archived cards count: a finished card archives
    // itself after a few days, which is exactly the card somebody looks back for.
    if ($showDone) {
        $finFrom = $fromDate !== '' ? $fromDate : date('Y-m-d', strtotime('-30 days'));
        $finTo   = $toDate   !== '' ? $toDate   : $today;
        try {
            $when = 'COALESCE(t.completed_at, t.updated_at)';
            $sql = preg_replace('/^SELECT t\.\*,/', 'SELECT t.*, ' . $when . ' AS finished_at,', ticket_select_sql(), 1)
                 . " WHERE st.maps_to = 'approved' AND {$when} >= ? AND {$when} <= ?"
                 . overhead_exclude_sql($pdo)
                 . " ORDER BY {$when} DESC LIMIT {$finishedCap}";
            $f = $pdo->prepare($sql);
            $f->execute([$finFrom . ' 00:00:00', $finTo . ' 23:59:59']);
            foreach ($f as $r) $items[] = ['kind' => 'card', 'row' => $r, 'done' => true];

            // ⚠ A PRODUCTION TASK HAS NO "FINISHED ON" DATE. progress keeps only
            // updated_at, the last time anything on the row changed, so that is
            // what is shown, and the column says "last changed" for these rows
            // rather than pretending to a precision the data does not have.
            $f = $pdo->prepare(
                "SELECT pr.id AS progress_id, pr.project_id, pr.step_id, pr.item_key, pr.status_id,
                        pr.crew_id, pr.updated_at, pr.updated_at AS finished_at,
                        p.code AS project_code, p.name AS project_name,
                        ps.name AS step_name, ps.color AS step_color, ps.deadline,
                        s.episode, s.shot_code, a.name AS asset_name,
                        st.name AS status_name, st.color AS status_color, st.maps_to AS status_maps_to,
                        st.is_blocked AS status_blocked, NULL AS status_begun,
                        sc.start_date, sc.end_date, c.name AS crew_name
                   FROM progress pr
                   JOIN projects p ON p.id = pr.project_id
                   JOIN pipeline_steps ps ON ps.id = pr.step_id
                   JOIN statuses st ON st.id = pr.status_id AND st.maps_to = 'approved'
                   LEFT JOIN shots  s ON s.id = pr.shot_id
                   LEFT JOIN assets a ON a.id = pr.asset_id
                   LEFT JOIN schedule sc ON sc.step_id = pr.step_id AND sc.item_key = pr.item_key
                   LEFT JOIN crew c ON c.id = pr.crew_id
                  WHERE pr.updated_at >= ? AND pr.updated_at <= ?
                  ORDER BY pr.updated_at DESC LIMIT {$finishedCap}"
            );
            $f->execute([$finFrom . ' 00:00:00', $finTo . ' 23:59:59']);
            foreach ($f as $r) $items[] = ['kind' => 'production', 'row' => $r, 'done' => true];
        } catch (Throwable $e) {
            error_log('[Anima studio tasks] finished: ' . $e->getMessage());
        }
    }
}

// Second names on production tasks (progress_crew): real work often has two
// people on it, and dropping the second is what that table exists to stop. One
// read for all of them rather than one per row.
$extraCrew = [];
$prodIds = [];
foreach ($items as $it) if ($it['kind'] === 'production') $prodIds[(int)$it['row']['progress_id']] = true;
if ($prodIds) {
    try {
        foreach (array_chunk(array_keys($prodIds), 1000) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            foreach ($pdo->query("SELECT pc.progress_id, c.id, c.name FROM progress_crew pc
                                    JOIN crew c ON c.id = pc.crew_id
                                   WHERE pc.progress_id IN ({$in})") as $r) {
                $extraCrew[(int)$r['progress_id']][(int)$r['id']] = $r['name'];
            }
        }
    } catch (Throwable $e) {
        error_log('[Anima studio tasks] progress_crew: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// NORMALISE: every row gets the same handful of fields, so a filter or a time
// view is written once.
// ---------------------------------------------------------------------------
foreach ($items as $i => $it) {
    $r = $it['row'];
    if ($it['kind'] === 'card') {
        $people = $r['assigned_crew_id'] ? [(int)$r['assigned_crew_id'] => (string)$r['crew_name']] : [];
        $it += [
            'project_id' => $r['project_id'] !== null ? (int)$r['project_id'] : 0,
            'project'    => (string)($r['project_code'] ?? ''),
            'dept'       => (string)($r['step_name'] ?? ''),
            'status'     => (string)($r['status_name'] ?? ''),
            'priority'   => (string)$r['priority'],
            'start'      => '',
            'due'        => (string)($r['due_date'] ?? ''),
            'active'     => $isActive($r['status_name'] ?? null, $r['status_maps_to'] ?? null,
                                      $r['status_blocked'] ?? 0, null),
        ];
    } else {
        $pid = (int)$r['progress_id'];
        $people = $r['crew_id'] ? [(int)$r['crew_id'] => (string)$r['crew_name']] : [];
        foreach ($extraCrew[$pid] ?? [] as $cid => $nm) $people[$cid] = $nm;
        $item = shot_label($r['episode'] ?? '', $r['shot_code'] ?? '');
        if ($item === '') $item = (string)($r['asset_name'] ?? '');
        if ($item === '' && function_exists('episode_task_label')) $item = episode_task_label($r['item_key'] ?? null);
        if ($item === '') $item = 'Whole show';
        $it += [
            'project_id' => (int)$r['project_id'],
            'project'    => (string)$r['project_code'],
            'dept'       => (string)$r['step_name'],
            // A task with no status reads as Waiting to start, as Spell and My tasks draw it.
            'status'     => (string)($r['status_name'] ?? '') !== '' ? (string)$r['status_name'] : 'Waiting to start',
            'priority'   => '',
            // The schedule's dates; a task not on the calendar falls back to its
            // Department's deadline, so it still lands on a day.
            'start'      => (string)($r['start_date'] ?? ''),
            'due'        => (string)($r['end_date'] ?? '') !== '' ? (string)$r['end_date'] : (string)($r['deadline'] ?? ''),
            'item'       => $item,
            'active'     => $isActive($r['status_name'] ?? null, $r['status_maps_to'] ?? null,
                                      $r['status_blocked'] ?? 0, $r['status_begun'] ?? null),
        ];
    }
    $it['people']   = $people;
    $it['finished'] = $it['done'] ? substr((string)($r['finished_at'] ?? ''), 0, 10) : '';
    $items[$i] = $it;
}

// ---------------------------------------------------------------------------
// TIME VIEWS (David, 2026-12-15: "see, filter and check today, future and past
// tasks being worked globally").
//
// ⚠ BY THE DUE DATE ONLY, since 2026-12-17. David, circling the Today / Upcoming
// / Overdue tabs, the From / To boxes and the Due heading: "the criteria for
// filtering in the studio tasks should be the due date and only show all those
// tasks which comply with the filter in the due date column". The first version
// also counted a task as Today's when its schedule ran across today or its
// status said it was being worked, which put rows due weeks away under Today
// and made the tabs disagree with the column people read. Now every row in a
// tab is one whose Due cell answers the tab, and nothing else:
//
//   Today    due today
//   Upcoming due after today
//   Overdue  due before today, not finished
//   Finished only with "include finished work" on (by the day it finished,
//            which is what that column shows in that view)
//   All      everything that passed the filters, rows with no due date included
//
// A row with no due date is therefore only in All, and the line above the
// table says how many there are.
// ---------------------------------------------------------------------------
$inView = function (array $it, string $v) use ($today): bool {
    if ($v === 'all') return true;
    if ($v === 'finished') return $it['done'];
    if ($it['done']) return false;
    $d = $it['due'];
    if ($d === '') return false;
    if ($v === 'today')    return $d === $today;
    if ($v === 'overdue')  return $d < $today;
    if ($v === 'upcoming') return $d > $today;
    return true;
};

// Filter choices, built from the rows actually loaded, so a show or a person
// with nothing on the list is not offered as a filter that finds nothing.
$optProjects = []; $optPeople = []; $optDepts = []; $optStatuses = [];
foreach ($items as $it) {
    $optProjects[$it['project_id']] = $it['project'] !== '' ? $it['project'] : 'no project';
    foreach ($it['people'] as $cid => $nm) $optPeople[$cid] = $nm;
    if ($it['dept'] !== '')   $optDepts[mb_strtolower($it['dept'])] = $optDepts[mb_strtolower($it['dept'])] ?? $it['dept'];
    if ($it['status'] !== '') $optStatuses[mb_strtolower($it['status'])] = $optStatuses[mb_strtolower($it['status'])] ?? $it['status'];
}
asort($optProjects); asort($optPeople); asort($optDepts); asort($optStatuses);

// Apply the filters. Department and Status match by NAME, lower-cased: every
// show has its own status and Department rows, and "Animation" on FCM is a
// different id from "Animation" on MSD but the same question.
$filtered = [];
foreach ($items as $it) {
    if (!filter_hit($fKind, $it['kind'])) continue;
    if (!filter_hit($fProject, (string)$it['project_id'])) continue;
    if (!filter_hit($fPerson, $it['people'] ? array_map('strval', array_keys($it['people'])) : ['none'])) continue;
    if (!filter_hit($fDept, mb_strtolower($it['dept']))) continue;
    if (!filter_hit($fStatus, mb_strtolower($it['status']))) continue;
    // Priority is a card's; a production task has none, so picking a priority
    // narrows to cards (and Exclude keeps them), which is what the words say.
    if (!filter_hit($fPrio, $it['priority'])) continue;
    if ($fromDate !== '' || $toDate !== '') {
        // BY THE DATE IN THE DUE COLUMN (David, 2026-12-17, above): an open row
        // is kept when its due date falls between From and To; a finished row by
        // the day it finished, which is what that column shows for it. A row
        // with no due date cannot be in a range. The Start date plays no part.
        $d = $it['done'] ? $it['finished'] : $it['due'];
        if ($d === '') continue;
        if ($fromDate !== '' && $d < $fromDate) continue;
        if ($toDate   !== '' && $d > $toDate)   continue;
    }
    $filtered[] = $it;
}

$views = ['today' => 'Today', 'upcoming' => 'Upcoming', 'overdue' => 'Overdue'];
if ($showDone) $views['finished'] = 'Finished';
$views['all'] = 'All';
if (!isset($views[$view])) $view = 'today';

$counts = array_fill_keys(array_keys($views), 0);
$rows = [];
foreach ($filtered as $it) {
    foreach ($views as $v => $_) if ($inView($it, $v)) $counts[$v]++;
    if (!$showSnoozed && !$inView($it, $view)) continue;
    $rows[] = $it;
}

// Order: the soonest due date first, with no date last, then priority (the due
// date in every view since 2026-12-17, so the column reads in order). Finished
// goes newest first: looking back starts from yesterday.
$prioRank = ['urgent' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, '' => 4];
// BY NAME, when picked (2026-12-17, above): a card by its title, a production
// task by what the What column says (Department, then shot or asset). Natural
// order, so SH20 comes before SH100 and "Rough Animation" before "rough cut"
// regardless of capitals. Ties fall back to the due date. Still inside each
// show's (or person's) band: the grouping below keeps this order.
$nameOf = function (array $it): string {
    return $it['kind'] === 'card'
        ? (string)($it['row']['title'] ?? '')
        : trim($it['dept'] . ' ' . ($it['item'] ?? ''));
};
usort($rows, function ($a, $b) use ($view, $prioRank, $sortBy, $nameOf) {
    if ($sortBy !== 'due') {
        $c = strnatcasecmp($nameOf($a), $nameOf($b));
        if ($c !== 0) return $sortBy === 'name_desc' ? -$c : $c;
    }
    if ($view === 'finished') return strcmp($b['finished'], $a['finished']);
    $ka = $a['due'];
    $kb = $b['due'];
    if (($ka === '') !== ($kb === '')) return $ka === '' ? 1 : -1;
    if ($ka !== $kb) return strcmp($ka, $kb);
    $pa = $prioRank[$a['priority']] ?? 4; $pb = $prioRank[$b['priority']] ?? 4;
    if ($pa !== $pb) return $pa <=> $pb;
    return strcmp($a['project'], $b['project']);
});

// GROUPED BY SHOW, each under a line in its own colour (David, 2026-12-15: "can
// we divide with a project's color line each one of them vs the global tasks and
// tickets?"). The Studio's cards, the global work, come first; then each show
// A–Z; then cards with no project yet. Inside a group the view's order above is
// kept (usort is not stable in every PHP, so the position is carried along).
// Done BEFORE paging, so a show's rows stay together across pages.
$studioPid = (int)(studio_project_id($pdo) ?: 0);
$groupKey = function (array $it) use ($studioPid): string {
    if ($it['project_id'] === 0) return '2';
    if ($studioPid && $it['project_id'] === $studioPid) return '0';
    return '1' . strtolower($it['project']);
};
foreach ($rows as $i => $it) { $rows[$i]['pos'] = $i; $rows[$i]['gkey'] = $groupKey($it); }
if ($groupBy === 'project') {
    usort($rows, function ($a, $b) {
        $c = strcmp($a['gkey'], $b['gkey']);
        return $c !== 0 ? $c : $a['pos'] <=> $b['pos'];
    });
}
$projColors = project_colors($pdo);
$projNames = [];
foreach ($rows as $it) {
    if ($it['project_id'] && !isset($projNames[$it['project_id']])) {
        $projNames[$it['project_id']] = (string)($it['row']['project_name'] ?? '');
    }
}

// The overview line for the view on screen: how many per show, late, unowned.
$byProject = []; $overdue = 0; $unowned = 0; $undated = 0;
foreach ($rows as $it) {
    $key = $it['project'] !== '' ? $it['project'] : 'no project';
    if (!isset($byProject[$key])) $byProject[$key] = ['id' => $it['project_id'], 'n' => 0];
    $byProject[$key]['n']++;
    if (!$it['done'] && $it['due'] !== '' && $it['due'] < $today) $overdue++;
    if (!$it['done'] && !$it['people']) $unowned++;
}
foreach ($filtered as $it) if (!$it['done'] && $it['due'] === '') $undated++;
ksort($byProject);
// How many rows the view has, counted before grouping by person copies a shared
// row under each of its people: the number in the line above the table is
// pieces of work, not lines drawn.
$rowCount = count($rows);

// GROUPED BY PERSON (David, 2026-12-16, above). One band per person, A–Z, and
// "Unassigned" last. ⚠ A ROW WITH SEVERAL PEOPLE IS DRAWN UNDER EACH OF THEM:
// that is where each of them would look for it. So a band's count is that
// person's work, and the bands do NOT add up to the total; each band says how
// many of its rows are shared, and the note above the table says why. Nothing
// is read again: these are the rows already loaded, copied and re-sorted.
// Inside a band the view's order (soonest first) is kept, as in a show's band.
$personNames = [];
if ($groupBy === 'person') {
    $expanded = [];
    foreach ($rows as $it) {
        if (!$it['people']) {
            $it['gkey'] = "\u{10FFFF}";          // after every name: Unassigned last
            $it['gperson'] = 0;
            $expanded[] = $it;
            continue;
        }
        foreach ($it['people'] as $cid => $nm) {
            $copy = $it;
            $copy['gkey'] = mb_strtolower(trim((string)$nm)) . '#' . (int)$cid;
            $copy['gperson'] = (int)$cid;
            $personNames[(int)$cid] = (string)$nm;
            $expanded[] = $copy;
        }
    }
    usort($expanded, function ($a, $b) {
        $c = strcmp($a['gkey'], $b['gkey']);
        return $c !== 0 ? $c : $a['pos'] <=> $b['pos'];
    });
    $rows = $expanded;
}

// ⚠ PAGED. The table is the expensive part of this page in the browser — every
// card row carries two dropdowns and a snooze box — so it is drawn a page at a
// time. The counts above are over every row; only the drawing is split.
$perPage = 100;
$pages = max(1, (int)ceil(count($rows) / $perPage));
$page = min(max(1, $page), $pages);
$pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);

// How many cards are asleep, for the toggle. Overhead cards never count.
$snoozedCount = 0;
if ($ready && $hasSnooze) {
    $snoozedCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM tickets t WHERE t.archived = 0
           AND t.snoozed_until IS NOT NULL AND t.snoozed_until > CURDATE()"
         . overhead_exclude_sql($pdo)
    )->fetchColumn();
}

// Each show's own statuses, for the Status dropdowns on the cards on THIS page
// only (a page of 100 rows asks about a handful of shows, not all of them).
// Only for people who can change a card; everyone else sees chips.
$statusesByProject = [];
if (can_edit()) {
    foreach ($pageRows as $it) {
        if ($it['kind'] !== 'card' || $it['done']) continue;
        $pid = $it['project_id'];
        if ($pid && !isset($statusesByProject[$pid])) $statusesByProject[$pid] = project_statuses($pdo, $pid);
    }
}

// LOGGED, the total time everybody has put on each row (David, 2026-12-15: "can
// we add the total sum of time logged per task in my tasks and studio tasks
// view?"). For the rows on THIS page only: one grouped read per kind, through
// the indexed ticket_id / progress_id, rather than a sum over every row loaded.
//
// ⚠ logged_by_ticket() arrives in includes/timelog.php with the My tasks change
// (branch logged-totals). Until it is on master the same SUM is asked here, so
// this page works whichever of the two merges first, and neither redeclares it.
$hasLogs = $ready && time_logs_available($pdo);

// THUMBNAILS (David, 2026-12-17: "can we also include a thumbnail preview in the
// studio task tab for all the ones that applies?"). For the rows on THIS page
// only, in three batched reads whatever the page holds, never one per row:
//   - a production task: its OWN newest picture or film (task_thumbs());
//   - failing that, its shot's or asset's picture, by the breakdown's rule
//     (item_thumbs(), shared with breakdown_thumbs(): furthest Department's
//     newest version, else a shot's hand-added picture);
//   - a card: its first image attachment (ticket_first_images()).
// A row with none gets an empty cell, so the rows stay lined up.
$thumbProd = []; $thumbCard = [];
if ($ready && $pageRows) {
    $progIds = []; $cardIds = [];
    foreach ($pageRows as $it) {
        if ($it['kind'] === 'card') $cardIds[] = (int)$it['row']['id'];
        else $progIds[(int)$it['row']['progress_id']] = (string)$it['row']['item_key'];
    }
    $own = task_thumbs($pdo, array_keys($progIds));
    $need = [];
    foreach ($progIds as $pid => $key) if (!isset($own[$pid])) $need[$key] = true;
    $byItem = $need ? item_thumbs($pdo, array_keys($need)) : [];
    foreach ($progIds as $pid => $key) {
        $t = $own[$pid] ?? ($byItem[$key] ?? null);
        if ($t) $thumbProd[$pid] = $t;
    }
    $thumbCard = ticket_first_images($pdo, $cardIds);
}

/**
 * One thumbnail cell's contents. A picture opens in the lightbox (`att-zoom`,
 * assets/tickets.js); a film opens in a new tab, as the board's Version links
 * do. Its own link, in its own cell, so a click never lands on the row's.
 *
 * ⚠ GENTLE ON THE SERVER, which allows only ten PHP processes at a time and
 * serves every one of these through attachment.php: pictures load lazily, and a
 * film's source is set only when its row scrolls into view (the script at the
 * bottom of the page), so a long All tab does not fire a hundred requests at once.
 */
function st_thumb(?array $t, string $what): string {
    if (!$t) return '';
    $url = e((string)$t['url']);
    $title = e($what . ' · ' . (string)($t['label'] ?? ''));
    if (!empty($t['video'])) {
        return '<a href="' . $url . '" class="st-thumb" target="_blank" rel="noopener" title="' . $title . '">'
             . '<video data-src="' . $url . '#t=0.1" preload="none" muted playsinline aria-hidden="true"></video></a>';
    }
    return '<a href="' . $url . '" class="st-thumb att-zoom" data-name="' . $title . '" target="_blank" rel="noopener" title="' . $title . '">'
         . '<img src="' . $url . '" loading="lazy" decoding="async" alt="' . e($what) . '"></a>';
}
$loggedCard = []; $loggedProd = [];
if ($hasLogs && $pageRows) {
    $cardIds = []; $progIds = [];
    foreach ($pageRows as $it) {
        if ($it['kind'] === 'card') $cardIds[] = (int)$it['row']['id'];
        else $progIds[] = (int)$it['row']['progress_id'];
    }
    try {
        $loggedProd = logged_by_progress($pdo, $progIds);
        if ($cardIds) {
            if (function_exists('logged_by_ticket')) {
                $loggedCard = logged_by_ticket($pdo, $cardIds);
            } else {
                $in = implode(',', array_map('intval', $cardIds));
                foreach ($pdo->query("SELECT ticket_id, SUM(minutes) AS m FROM time_logs
                                       WHERE ticket_id IN ({$in}) GROUP BY ticket_id") as $r) {
                    $loggedCard[(int)$r['ticket_id']] = (int)$r['m'];
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[Anima studio tasks] logged: ' . $e->getMessage());
    }
}

$pageTitle = 'Studio Tasks';
require __DIR__ . '/includes/header.php';
// The remembered view (see the script below the table): opened from the menu
// with nothing in the address, go to the view and filters last used on this
// computer. Here, straight after the header, so the hop happens before the
// table is drawn rather than after.
if (($_SERVER['QUERY_STRING'] ?? '') === '') {
    echo "<script>try{var s=localStorage.getItem('anima.studiotasks.view');"
       . "if(s&&/^[\\w%=&.+\\[\\]-]+$/.test(s))location.replace('alltasks.php?'+s);}catch(e){}</script>";
}

/** A filter <select>, drawn the way includes/filters.php reads it back. */
function st_filter_select(string $name, string $label, string $any, array $f, array $opts): string {
    $h = '<select name="' . e($name) . '[]"' . filter_select_attrs($f, $label)
       . ' onchange="this.form.submit()" aria-label="' . e($label) . '">'
       . '<option value="">' . e($any) . '</option>';
    foreach ($opts as $v => $l) {
        $h .= '<option value="' . e((string)$v) . '"' . filter_sel($f, $v) . '>' . e((string)$l) . '</option>';
    }
    return $h . '</select>';
}
?>

<style>
  /* Local to Studio Tasks, kept out of style.css (a file most features touch). */
  .st-views { display: flex; flex-wrap: wrap; gap: 6px; margin: 4px 0 10px; }
  .st-views a { padding: 6px 14px; border-radius: 999px; border: 1px solid var(--border, #3a3f47);
                text-decoration: none; font-weight: 600; }
  .st-views a.is-on { background: var(--accent, #4a90d9); border-color: var(--accent, #4a90d9); color: #fff; }
  .st-views a .st-n { opacity: .75; font-weight: 500; margin-left: 4px; }
  .st-views a.st-late:not(.is-on) .st-n { color: var(--err, #e74c3c); opacity: 1; }
  .st-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
  .st-filters input[type=date] { width: auto; }
  .st-filters label.inline { display: inline-flex; gap: 4px; align-items: center; }
  .st-shows a { white-space: nowrap; }
  .st-kind-prod { color: var(--chip-indigo-ink, #9aa5ff); }
  /* Each show's block: a heading row under a line in the show's colour, and a
     thin stripe of the same colour down the left of each of its rows. */
  .alltasks-table tr.st-group td { border-top: 3px solid var(--pc); padding: 10px 12px 6px;
                                   background: color-mix(in srgb, var(--pc) 8%, transparent); }
  .alltasks-table tr.st-group strong { color: var(--pc); letter-spacing: .02em; }
  .alltasks-table tr.st-row > td:first-child { box-shadow: inset 3px 0 0 var(--pc); }
  .st-groupby { display: inline-flex; align-items: center; gap: 6px; }
  .st-groupby a { padding: 4px 10px; border: 1px solid var(--border, #3a3f47); text-decoration: none; }
  .st-groupby a:first-of-type { border-radius: 6px 0 0 6px; }
  .st-groupby a:last-of-type { border-radius: 0 6px 6px 0; border-left: 0; }
  .st-groupby a.is-on { background: var(--accent, #4a90d9); border-color: var(--accent, #4a90d9); color: #fff; }
  .st-shared { font-size: 11px; padding: 0 5px; border-radius: 3px; margin-left: 4px;
               background: var(--chip-indigo-bg, #2a2f4a); color: var(--chip-indigo-ink, #9aa5ff); }
  /* Thumbnails: 64×36, 16:9, the same box whether there is a picture or not. */
  .alltasks-table .st-thumb-col { width: 72px; padding-top: 4px; padding-bottom: 4px; }
  .st-thumb { display: block; width: 64px; height: 36px; border-radius: 4px; overflow: hidden;
              background: rgba(255,255,255,.06); }
  .st-thumb img, .st-thumb video { width: 100%; height: 100%; object-fit: cover; display: block; }
  .st-pager { display: flex; gap: 6px; align-items: center; margin: 8px 0; }
</style>

<div class="page-head">
  <?php // "Studio Tasks", not "Tasks" (David, 2026-10-07). Next to "My tasks"
        // the shorter name read as a subset of it; this one says whose they are,
        // which is everybody's. ?>
  <h2 class="wizard-title">Studio Tasks
    <span class="muted"><?= $showSnoozed ? 'snoozed cards' : 'all work, across every show' ?></span>
  </h2>
  <?php // HERE as well as on a project's board, because this is where David went
        // looking for it — and he was right: a meeting is rarely about one show,
        // so the natural place to drop its transcript is the screen that spans
        // them. Which project the cards land on is chosen after reading. ?>
  <?php if (can_edit() && ai_configured() && (!function_exists('feature_on') || feature_on('transcript'))): ?>
    <a class="button secondary" href="transcript.php"
       title="Read a meeting transcript and turn its action items into cards">Tasks from transcript</a>
  <?php endif; ?>
  <?php // ⚠ THE BOARD IS tasks.php, NOT A SECOND ONE BUILT HERE. The Studio is a
        // project row (migration 045), so its board already has the columns, the
        // filters, the archive and both create buttons, drawn by the code every
        // other show uses. This page stays a view ACROSS the shows.
        $studioId = studio_project_id($pdo); ?>
  <?php if (can_edit()): ?>
    <button type="button" class="primary" onclick="openStudioCreate('task')">+ New task</button>
    <button type="button" class="secondary" onclick="openStudioCreate('ticket')">+ New ticket</button>
  <?php endif; ?>
  <?php if ($studioId): ?>
    <a class="button" href="tasks.php?project=<?= $studioId ?>"
       title="The studio's own board, with columns and New task / New ticket">Studio board →</a>
  <?php endif; ?>
</div>

<?php if (!$ready): ?>
  <div class="empty-state">
    <p><strong>This screen needs a database update that hasn't been applied yet.</strong></p>
    <p class="muted">Migration <code>017_tickets.sql</code> creates the tasks tables.</p>
    <?php if (is_admin()): ?><p><a class="button" href="migrate.php">Review and apply it →</a></p><?php endif; ?>
  </div>

<?php else: ?>

  <?php if ($showSnoozed): ?>
    <p class="muted small">
      <strong><?= count($rows) ?></strong> snoozed card<?= count($rows) === 1 ? '' : 's' ?>, hidden from
      every list until the date each shows. · <a href="<?= e(st_url([])) ?>">← back to all work</a>
    </p>
  <?php else: ?>

  <?php // THE TIME VIEWS, with a count each: the overview David asked to open on
        // (2026-12-15, "today and overview as default"). Each is a link, so a view
        // can be bookmarked or sent to somebody. ?>
  <nav class="st-views" aria-label="Time view">
    <?php foreach ($views as $v => $label): ?>
      <a href="<?= e(st_url(['view' => $v, 'page' => null])) ?>"
         class="<?= $v === $view ? 'is-on' : '' ?> <?= $v === 'overdue' && $counts[$v] ? 'st-late' : '' ?>"
         <?= $v === $view ? 'aria-current="page"' : '' ?>><?= e($label) ?><span class="st-n"><?= (int)$counts[$v] ?></span></a>
    <?php endforeach; ?>
  </nav>

  <?php // THE FILTERS, which narrow every view at once (the counts above follow
        // them). Server-side, in the address, so the counts are true and a link
        // keeps them. Pick-several with Include / Exclude, the one control every
        // filter on the platform uses (assets/multi-filter.js). ?>
  <form method="get" action="alltasks.php" class="st-filters filter-bar" id="stFilters">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <?php // Kept on every filter change, so picking a show does not drop the grouping. ?>
    <?php if ($groupBy === 'person'): ?><input type="hidden" name="group" value="person"><?php endif; ?>
    <span class="st-groupby muted small" role="group" aria-label="Group by">Group by
      <a href="<?= e(st_url(['group' => null, 'page' => null])) ?>" class="<?= $groupBy === 'project' ? 'is-on' : '' ?>"
         <?= $groupBy === 'project' ? 'aria-current="true"' : '' ?>>Project</a><a
         href="<?= e(st_url(['group' => 'person', 'page' => null])) ?>" class="<?= $groupBy === 'person' ? 'is-on' : '' ?>"
         <?= $groupBy === 'person' ? 'aria-current="true"' : '' ?>>Assignee</a>
    </span>
    <label class="inline muted small">Sort
      <select name="sort" onchange="this.form.submit()" aria-label="Sort rows">
        <option value="due" <?= $sortBy === 'due' ? 'selected' : '' ?>>Due date</option>
        <option value="name" <?= $sortBy === 'name' ? 'selected' : '' ?>>Name A–Z</option>
        <option value="name_desc" <?= $sortBy === 'name_desc' ? 'selected' : '' ?>>Name Z–A</option>
      </select></label>
    <?= st_filter_select('kind', 'Kind', 'Cards and production', $fKind,
                         ['card' => 'Cards (tickets and tasks)', 'production' => 'Production tasks']) ?>
    <?= st_filter_select('project', 'Project', 'Any show', $fProject, $optProjects) ?>
    <?= st_filter_select('person', 'Owner / artist', 'Anybody', $fPerson, ['none' => 'Nobody'] + $optPeople) ?>
    <?= st_filter_select('dept', 'Department', 'Any Department', $fDept, $optDepts) ?>
    <?= st_filter_select('status', 'Status', 'Any status', $fStatus, $optStatuses) ?>
    <?= st_filter_select('prio', 'Priority', 'Any priority', $fPrio,
                         ['urgent' => 'Urgent', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low']) ?>
    <label class="inline muted small">From
      <input type="date" name="from" value="<?= e($fromDate) ?>" onchange="this.form.submit()"></label>
    <label class="inline muted small">To
      <input type="date" name="to" value="<?= e($toDate) ?>" onchange="this.form.submit()"></label>
    <label class="inline muted small" title="Adds a Finished view: what was finished, and when (the last 30 days unless From / To say otherwise)">
      <input type="checkbox" name="done" value="1" <?= $showDone ? 'checked' : '' ?> onchange="this.form.submit()">
      include finished work</label>
    <noscript><button type="submit">Apply</button></noscript>
    <a class="muted small" href="alltasks.php?view=today" data-reset>Clear filters</a>
  </form>

  <p class="muted small st-shows">
    <strong><?= (int)$rowCount ?></strong> in <?= e(strtolower($views[$view])) ?><?php
      if ($byProject): ?> ·
      <?php $bits = [];
            foreach ($byProject as $code => $b) {
                $bits[] = '<a href="' . e(st_url(['project' => [(string)$b['id']], 'project_not' => null, 'page' => null]))
                        . '" title="Only this show">' . e($code) . ' ' . (int)$b['n'] . '</a>';
            }
            echo implode(' · ', $bits); ?><?php endif; ?><?php
      if ($overdue && $view !== 'overdue'): ?> · <span class="err"><?= $overdue ?> past <?= $overdue === 1 ? 'its' : 'their' ?> date</span><?php endif; ?><?php
      if ($unowned): ?> · <span class="warn-text"><?= $unowned ?> with nobody on <?= $unowned === 1 ? 'it' : 'them' ?></span><?php endif; ?><?php
      if ($undated && $view !== 'all' && $view !== 'finished'): ?> · <?= $undated ?> with no due date (in All)<?php endif; ?>
    <?php if ($hasSnooze && $snoozedCount > 0): ?>
      · <a href="alltasks.php?snoozed=1">snoozed cards (<?= $snoozedCount ?>)</a>
    <?php endif; ?>
  </p>

  <?php if (!empty($prodError)): ?>
    <p class="flash flash-warn">Production tasks could not be read just now, so only cards are listed. Nothing is lost; try again in a moment.</p>
  <?php elseif ($tooMany): ?>
    <p class="flash flash-warn">There are more than <?= number_format($prodLimit) ?> open production tasks, so only the
      first <?= number_format($prodLimit) ?> were read. Pick a show or a Department to see the rest.</p>
  <?php endif; ?>
  <?php endif; ?>

  <?php if (!$rows): ?>
    <div class="empty-state">
      <?php if ($showSnoozed): ?>
        <h2>Nothing snoozed</h2>
        <p class="muted">A card snoozed from its detail page or My tasks lands here until its date.</p>
      <?php else: ?>
        <h2>Nothing in <?= e(strtolower($views[$view])) ?></h2>
        <p class="muted"><?= ($fKind['on'] || $fProject['on'] || $fPerson['on'] || $fDept['on'] || $fStatus['on']
                              || $fPrio['on'] || $fromDate !== '' || $toDate !== '')
            ? 'Nothing matches these filters here. Try another view, or clear the filters.'
            : 'Try another view above.' ?></p>
      <?php endif; ?>
    </div>
  <?php else: ?>

  <?php // ⚠ CARDS WITH NO PROJECT LIVE HERE, and nowhere else. A project's board
        // filters on project_id, so an unfiled card is on no board at all — this
        // list is the only screen that shows it, which is why it reads "no project"
        // in words rather than leaving the cell blank. Filing one is the dropdown
        // in its Project cell. ?>
  <?php if ($groupBy === 'person'): ?>
    <p class="muted small">Grouped by person. Work with several people on it is shown under each of
      them and marked <span class="st-shared">shared</span>, so the bands add up to more than the total.</p>
  <?php endif; ?>
  <div class="grid-scroll">
    <table class="grid-table alltasks-table">
      <thead>
        <tr>
          <th>Ref</th><th class="st-thumb-col" aria-label="Preview"></th><th>What</th><th>Project</th><th>Kind</th>
          <th>Status</th><th>Owner</th><th>Priority</th>
          <?php if ($hasLogs): ?><th title="Total time logged by everybody">Logged</th><?php endif; ?>
          <th>Start</th>
          <th><?= $view === 'finished' ? 'Finished' : 'Due' ?></th>
        </tr>
      </thead>
      <tbody>
      <?php $lastGroup = null;
            $groupCounts = []; $groupShared = [];
            foreach ($rows as $it) {
                $g = $it['gkey'];
                $groupCounts[$g] = ($groupCounts[$g] ?? 0) + 1;
                if ($groupBy === 'person' && count($it['people']) > 1) $groupShared[$g] = ($groupShared[$g] ?? 0) + 1;
            }
            // Keyed by crew id in id order, so a person keeps their colour whatever the view or filter.
            $personIdsSorted = array_keys($personNames); sort($personIdsSorted);
            // A colour per person for their band, from the palette the boards use for owners.
            $personColors = $groupBy === 'person'
                ? crew_color_map(array_map(fn($id) => ['id' => $id], $personIdsSorted)) : [];
            $colCount = $hasLogs ? 11 : 10;
      foreach ($pageRows as $it):
        $r = $it['row'];
        $g = $it['gkey'];
        $pc = $it['project_id'] ? ($projColors[$it['project_id']] ?? '#8a97a3') : '#8a97a3';
        $bandColor = $groupBy === 'person'
            ? ($it['gperson'] ? ($personColors[$it['gperson']] ?? '#8a97a3') : '#8a97a3') : $pc;
        if ($g !== $lastGroup):
          $lastGroup = $g; ?>
        <?php // The group's heading: a line in the show's colour, its code and name,
              // and how many rows it has in this view (all pages, not just this one). ?>
        <tr class="st-group" style="--pc:<?= e($bandColor) ?>;">
          <td colspan="<?= $colCount ?>">
            <?php if ($groupBy === 'person'): ?>
              <?php if ($it['gperson']): ?>
                <strong><?= e($personNames[$it['gperson']] ?? '') ?></strong>
              <?php else: ?>
                <strong class="warn-text">Unassigned</strong>
              <?php endif; ?>
            <?php elseif ($g === '0'): ?>
              <strong><?= e($it['project']) ?></strong> <span class="muted">· global tasks and tickets</span>
            <?php elseif ($g === '2'): ?>
              <strong class="warn-text">No project yet</strong>
            <?php else: ?>
              <strong><?= e($it['project']) ?></strong>
              <?php if (($projNames[$it['project_id']] ?? '') !== '' && strcasecmp($projNames[$it['project_id']], $it['project']) !== 0): ?><span class="muted">· <?= e($projNames[$it['project_id']]) ?></span><?php endif; ?>
            <?php endif; ?>
            <span class="muted small">· <?= (int)$groupCounts[$g] ?><?php
              if (!empty($groupShared[$g])): ?> (<?= (int)$groupShared[$g] ?> shared)<?php endif; ?></span>
          </td>
        </tr>
        <?php endif;
        $late = !$it['done'] && $it['due'] !== '' && $it['due'] < $today;
        $c = ($r['status_color'] ?? '') ?: '#8a97a3';
        $chip = '<span class="status-chip" style="background:' . e($c) . '1a;color:' . e($c) . ';border:1px solid ' . e($c) . '44;">'
              . e($it['status'] !== '' ? $it['status'] : 'no status') . '</span>';
        $owners = $it['people'] ? implode(', ', $it['people']) : '—';
        // The stripe down the row stays the SHOW's colour in both groupings, so
        // under a person you can still tell their shows apart at a glance.
      ?>
        <?php if ($it['kind'] === 'card'): ?>
        <tr class="st-row <?= $late ? 'row-overdue' : '' ?>" style="--pc:<?= e($pc) ?>;">
          <td><a href="ticket.php?id=<?= (int)$r['id'] ?>"
                 class="<?= $r['type'] === 'ticket' ? 'ref-ticket' : 'ref-task' ?>"><?= e(ticket_ref($r)) ?></a></td>
          <td class="st-thumb-col"><?= st_thumb($thumbCard[(int)$r['id']] ?? null, ticket_ref($r)) ?></td>
          <td><a href="ticket.php?id=<?= (int)$r['id'] ?>"><?= e($r['title']) ?></a>
            <?php if ($it['dept'] !== ''): ?><span class="ctx-chip ctx-step"><?= e($it['dept']) ?></span><?php endif; ?>
            <?php if (($r['about'] ?? '') === TICKET_ABOUT_PLATFORM): ?>
              <span class="ctx-chip ctx-platform"><?= e(ticket_about_label(TICKET_ABOUT_PLATFORM)) ?></span>
            <?php endif; ?>
          </td>
          <td><?php if ($fileTargets && !$it['done']): ?>
                <?= ticket_project_picker($r, $fileTargets) ?>
              <?php elseif ($it['project'] !== ''): ?>
                <?= e($it['project']) ?>
              <?php else: ?>
                <span class="warn-text">no project</span>
              <?php endif; ?></td>
          <td class="muted small"><?= $r['type'] === 'ticket' ? 'Ticket' : 'Task' ?></td>
          <td><?= !empty($statusesByProject[$it['project_id']])
                    ? ticket_status_picker($r, $statusesByProject[$it['project_id']]) : $chip ?></td>
          <td class="muted small"><?= e($owners) ?><?php
            if ($groupBy === 'person' && count($it['people']) > 1): ?><span class="st-shared" title="Also listed under the other people on it">shared</span><?php endif; ?></td>
          <td><span class="prio-dot priority-<?= e($r['priority']) ?>"></span> <?= e(ucfirst((string)$r['priority'])) ?></td>
          <?php if ($hasLogs): ?><td class="muted small"><?= e(fmt_hours($loggedCard[(int)$r['id']] ?? null)) ?></td><?php endif; ?>
          <td class="muted small">—</td>
          <td class="muted small <?= $late ? 'err' : '' ?>">
            <?php if ($showSnoozed): ?>
              back <?= ($r['snoozed_until'] ?? null) ? date('M j, Y', strtotime($r['snoozed_until'])) : '—' ?>
              <?php if (can_edit()): ?>
                <form method="post" class="inline-form" style="margin:3px 0 0;">
                  <input type="hidden" name="snooze" value="clear">
                  <input type="hidden" name="ticket_id" value="<?= (int)$r['id'] ?>">
                  <input type="hidden" name="from_snoozed" value="1">
                  <button type="submit" class="secondary">Un-snooze</button>
                </form>
              <?php endif; ?>
            <?php elseif ($it['done']): ?>
              <?= e($it['finished'] ?: '—') ?>
            <?php else: ?>
              <?php if (can_edit()): ?>
                <form method="post" class="due-form" title="Due date: pick a day to change it, empty it to clear it">
                  <input type="hidden" name="set_due_date" value="1">
                  <input type="hidden" name="ticket_id" value="<?= (int)$r['id'] ?>">
                  <input type="date" name="due_date" value="<?= e($it['due']) ?>"
                         class="day-input due-input <?= $late ? 'is-late' : '' ?>"
                         aria-label="Due date for <?= e(ticket_ref($r)) ?>" onchange="this.form.submit()">
                </form>
              <?php else: ?>
                <?= e($it['due'] ?: '—') ?>
              <?php endif; ?>
              <?php if (can_edit() && $hasSnooze): ?>
                <form method="post" class="snooze-form" style="margin:5px 0 0;"
                      title="Hide until a date; comes back on its own. Due date unchanged.">
                  <span class="muted small">Snooze until</span>
                  <input type="hidden" name="snooze" value="set">
                  <input type="hidden" name="ticket_id" value="<?= (int)$r['id'] ?>">
                  <input type="date" name="snoozed_until" min="<?= date('Y-m-d', strtotime('+1 day')) ?>"
                         class="day-input" aria-label="Snooze until" required>
                  <button type="submit" class="secondary">Snooze</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
        <?php else:
          $itemUrl = 'item.php?project=' . (int)$r['project_id'] . '&item=' . urlencode((string)$r['item_key']); ?>
        <?php // A PRODUCTION TASK. Read-only here: its status is set on Spell or
              // My tasks, under their own rules (who may set what), and a third
              // place to change it would be a third set of rules to keep in step.
              // The shot / asset opens its item page, where every Department's
              // work on it is. ?>
        <tr class="st-row <?= $late ? 'row-overdue' : '' ?>" style="--pc:<?= e($pc) ?>;">
          <td><a href="<?= e($itemUrl) ?>"><?= e($it['item']) ?></a></td>
          <td class="st-thumb-col"><?= st_thumb($thumbProd[(int)$r['progress_id']] ?? null, $it['dept'] . ' on ' . $it['item']) ?></td>
          <td><span class="dot" style="background:<?= e(($r['step_color'] ?? '') ?: '#ccc') ?>"></span>
              <?= e($it['dept']) ?> <span class="muted small">on <?= e($it['item']) ?></span></td>
          <td><a href="spell.php?project=<?= (int)$r['project_id'] ?>" title="Open this show on Spell"><?= e($it['project']) ?></a></td>
          <td class="muted small st-kind-prod">Production</td>
          <td><?= $chip ?></td>
          <td class="muted small"><?= e($owners) ?><?php
            if ($groupBy === 'person' && count($it['people']) > 1): ?><span class="st-shared" title="Also listed under the other people on it">shared</span><?php endif; ?></td>
          <td class="muted small">—</td>
          <?php if ($hasLogs): ?><td class="muted small"><?= e(fmt_hours($loggedProd[(int)$r['progress_id']] ?? null)) ?></td><?php endif; ?>
          <td class="muted small"><?= e($it['start'] ?: '—') ?></td>
          <td class="muted small <?= $late ? 'err' : '' ?>">
            <?php if ($it['done']): ?>
              <span title="Production tasks keep no finished date; this is when the row last changed"><?= e($it['finished'] ?: '—') ?> <span class="muted">(last changed)</span></span>
            <?php else: ?>
              <?= e($it['due'] ?: '—') ?>
              <?php if ($it['due'] !== '' && (string)($r['end_date'] ?? '') === ''): ?>
                <span class="muted" title="Not on the schedule; this is the Department's deadline">(Department deadline)</span>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($pages > 1): ?>
    <div class="st-pager muted small">
      <?php if ($page > 1): ?><a class="button secondary" href="<?= e(st_url(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
      Page <?= $page ?> of <?= $pages ?> · rows <?= ($page - 1) * $perPage + 1 ?>–<?= ($page - 1) * $perPage + count($pageRows) ?> of <?= count($rows) ?><?= $groupBy === 'person' && count($rows) !== $rowCount ? ' lines (shared work is drawn under each person)' : '' ?>
      <?php if ($page < $pages): ?><a class="button secondary" href="<?= e(st_url(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
    </div>
  <?php endif; ?>

  <p class="muted small">
    Cards are changed on the card itself, apart from their project and status, which change
    here too. Production tasks are changed on Spell or My tasks. Each card's Status offers its own
    project's columns, because every show names them its own way.
  </p>

  <?php // NO SORTABLE HEADINGS since the rows are grouped by show (2026-12-15): a
        // click on a heading would have sorted the rows out of their shows and
        // under the wrong coloured lines. The order is the view's: soonest first
        // within each show. ?>
  <?php endif; ?>

  <?php if (!$showSnoozed): ?>
  <script>
    // REMEMBERED PER COMPUTER (localStorage), the way My tasks keeps its status
    // filter: the view and filters last used here come back when the page is
    // opened from the menu with nothing in the address. A link that carries its
    // own view or filters always wins, so a sent link shows what was sent.
    // The page number is not kept: coming back means starting at the top.
    (function () {
      var KEY = 'anima.studiotasks.view';
      try {
        var q = location.search.replace(/^\?/, '')
          .split('&').filter(function (p) { return p && !/^page=/.test(p); }).join('&');
        if (q) localStorage.setItem(KEY, q);
      } catch (e) {}
      var reset = document.querySelector('#stFilters [data-reset]');
      if (reset) reset.addEventListener('click', function () {
        try { localStorage.setItem(KEY, 'view=today'); } catch (e) {}
      });
    }());
  </script>
  <?php endif; ?>

<?php endif; ?>

<?php // THE CREATE DIALOG. Outside every branch above, so it exists on an
      // EMPTY Studio Tasks too — the moment somebody most wants to add a
      // card is when there are none. It reads the same $fileTargets the
      // per-row Project pickers do, so the two cannot offer different shows.
      ?>
<?php if (can_edit()): ?>
<div id="studioCreate" class="modal" style="display:none;">
  <div class="modal-box">
    <h3 id="studioCreateHeading">New task</h3>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="create" value="1">

      <label>Title
        <input name="title" id="studioCreateTitle" required placeholder="What needs doing?">
      </label>
      <label>Description
        <textarea name="description" rows="3" placeholder="Details, links, notes…"></textarea>
      </label>

      <div class="modal-row">
        <?php // Task or ticket (David, 2026-10-19). Both saved through the same
              // create_ticket(); the only difference on this form is that a ticket
              // must have an owner, enforced below. A ticket's shot/asset/step are
              // added on the card afterwards — those pickers need a project and
              // belong to the show's own board. ?>
        <label>Type
          <select name="type" id="studioCreateType" onchange="studioSyncType()">
            <option value="task">Task</option>
            <option value="ticket">Ticket</option>
          </select>
        </label>
        <?php // ⚠ THE STUDIO IS FIRST AND SELECTED, because this is the Studio
              // Tasks screen and a card thought of here usually belongs to the
              // studio rather than to a show. "No project yet" is kept as a real
              // choice: capture-first (migration 041) says a card may exist
              // before anybody decides, and removing the option would quietly
              // undo that. ?>
        <label>Project
          <select name="project_id">
            <?php foreach ($fileTargets as $t): ?>
              <option value="<?= (int)$t['id'] ?>"><?= e($t['code']) ?> <?= e($t['name']) ?></option>
            <?php endforeach; ?>
            <option value="">no project yet</option>
          </select>
        </label>
      </div>

      <div class="modal-row">
        <?php // Everybody active, not one show's crew: the project is not chosen
              // until the dropdown above is, and a card can be handed to somebody
              // before it has a show at all. Same list ticket.php falls back to
              // for an unfiled card. ?>
        <label>Owner
          <select name="assigned_crew_id" id="studioCreateOwner">
            <option value="">nobody</option>
            <?php foreach (new_ticket_owners($pdo, $pdo->query('SELECT id, name, role, email, is_team, is_placeholder
                                          FROM crew WHERE active = 1 ORDER BY name')) as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= e(assignee_label($c)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Priority
          <select name="priority">
            <?php foreach (ticket_priorities() as $p): ?>
              <option value="<?= $p ?>" <?= $p === 'medium' ? 'selected' : '' ?>><?= ucfirst($p) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>

      <div class="modal-row">
        <label>Due
          <input type="date" name="due_date">
        </label>
      </div>

      <?php // Files on a new card (David, 2026-10-29: "let's make attaching files or in
            // line paste images for tickets"). The drop zone (assets/dropzone.js)
            // takes a pick, a drop, or a screenshot pasted anywhere in this form;
            // create_ticket() saves them through the same checks as the board's form. ?>
      <label>Attachments
        <input type="file" name="attachments[]" multiple data-drop="Drop files here"
               accept="image/png,image/jpeg,image/gif,image/webp,video/mp4,application/pdf">
        <small>Up to <?= (int)($config['upload_max_files'] ?? 5) ?> files · images, video or PDF ·
               max <?= human_size((int)($config['upload_max_bytes'] ?? 26214400)) ?> each</small>
      </label>

      <p class="muted small" id="studioCreateHint">
        A task starts in the first column of whichever board you picked, with no status if you
        leave it unfiled.
      </p>

      <div class="modal-actions">
        <button type="button" class="secondary"
                onclick="document.getElementById('studioCreate').style.display='none';">Cancel</button>
        <button type="submit" id="studioCreateSubmit">Create task</button>
      </div>
    </form>
  </div>
</div>

<script>
  // Small and local on purpose: assets/board.js owns the board's modals and is
  // not loaded here, and pulling it in for one dialog would bring the drag and
  // drop with it.

  // Task vs ticket: the one real difference on this form is that a ticket MUST
  // have an owner (create_ticket() refuses one without). So the Owner is made
  // required, and the wording and button follow, so the form says what it will
  // do before it is sent.
  function studioSyncType() {
    var type = (document.getElementById('studioCreateType') || {}).value || 'task';
    var owner = document.getElementById('studioCreateOwner');
    var head  = document.getElementById('studioCreateHeading');
    var hint  = document.getElementById('studioCreateHint');
    var go    = document.getElementById('studioCreateSubmit');
    var isTicket = type === 'ticket';
    if (owner) owner.required = isTicket;
    if (head) head.textContent = isTicket ? 'New ticket' : 'New task';
    if (go)   go.textContent   = isTicket ? 'Create ticket' : 'Create task';
    if (hint) hint.textContent = isTicket
      ? 'A ticket needs an owner. It starts in the first column of whichever show you '
        + 'picked. To tie it to a specific shot, asset or department, open the card '
        + 'after creating it, or raise it on the show’s own board.'
      : 'A task starts in the first column of whichever board you picked, with no status if '
        + 'you leave it unfiled.';
  }

  function openStudioCreate(kind) {
    var m = document.getElementById('studioCreate');
    var ty = document.getElementById('studioCreateType');
    if (ty && (kind === 'task' || kind === 'ticket')) ty.value = kind;
    studioSyncType();
    m.style.display = 'flex';
    var t = document.getElementById('studioCreateTitle');
    if (t) t.focus();
  }
  // Escape and a click on the backdrop close it, matching the board's modals so
  // the two behave the same way.
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') document.getElementById('studioCreate').style.display = 'none';
  });
  document.getElementById('studioCreate').addEventListener('mousedown', function (e) {
    if (e.target === this) this.style.display = 'none';
  });
</script>
<?php endif; ?>

</div>
<script src="assets/dropzone.js<?= asset_ver('dropzone.js') ?>"></script>
<script>if (window.animaDropzone) window.animaDropzone.attachAll(document);</script>
<?php // tickets.js for its lightbox (the thumbnails' att-zoom); its uploader only
      // wakes for form[data-ticket-form], which this page does not have. ?>
<script src="assets/tickets.js<?= asset_ver('tickets.js') ?>"></script>
<script>
  // Films in the thumbnail column get their source only when their row comes
  // into view (see st_thumb()): each is a request to attachment.php, and the
  // server runs ten at a time. Without IntersectionObserver, all load at once.
  (function () {
    var vids = Array.prototype.slice.call(document.querySelectorAll('.st-thumb video[data-src]'));
    if (!vids.length) return;
    function load(v) {
      if (!v.getAttribute('data-src')) return;
      v.preload = 'metadata';
      v.src = v.getAttribute('data-src');
      v.removeAttribute('data-src');
    }
    if (!('IntersectionObserver' in window)) { vids.forEach(load); return; }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting) { load(en.target); io.unobserve(en.target); }
      });
    }, { rootMargin: '200px 0px' });
    vids.forEach(function (v) { io.observe(v); });
  }());
</script>
</body></html>
