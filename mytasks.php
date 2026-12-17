<?php
// My tasks — one person's day, across every show.
//
// It began as a list of tickets. It is now the screen an artist actually opens:
// their PRODUCTION tasks (a step against a shot or an asset — the rows that
// carry an assignee) as well as their tickets, with the status changed and the
// time logged in place. Nobody should have to open five screens to say "I did
// four hours on SH050 comp and it's ready for review".
//
// `users` are logins and `crew` are people; the link is users.crew_id, asked for
// once. Everything here hangs off that.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/statuses.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/mailer.php';   // create_ticket() emails the assignee
require_once __DIR__ . '/includes/tickets.php';
require_once __DIR__ . '/includes/own_status.php';   // setting the status of your own work, shared with the Realm
require_once __DIR__ . '/includes/timelog.php';
require_once __DIR__ . '/includes/activity.php';
require_once __DIR__ . '/includes/crew.php';
require_once __DIR__ . '/includes/overhead.php';   // the standing time categories
require_once __DIR__ . '/includes/focus_capsule.php';   // where the capsule's Stop comes back to
require_login();

$userId = (int)($_SESSION['user_id'] ?? 0);
$ready  = column_exists($pdo, 'tickets', 'id') && column_exists($pdo, 'users', 'crew_id');
$canLog = time_logs_available($pdo);
// Separate from $canLog on purpose: migration 043 can be missing while 022 is
// applied, and the page should then show exactly the Log box it showed
// yesterday rather than a column of buttons that cannot work.
$canTimer = $canLog && timers_available($pdo);
// The overhead categories (migration 052) need the column, the Studio AND the
// timer, so a database behind on any one of them shows the page it showed
// yesterday. The panel only draws for a crew member logging their own time.
$overheadOn = $canTimer && overhead_available($pdo);

// --- claim a crew row -------------------------------------------------------
//
// ⚠ EDITORS AND ADMINS ONLY, and artist_may_post() leaves it out of the artist
// allow-list for the same reason: this accepts ANY crew id, so a self-link is a
// way to claim to be somebody else and then change their work. An admin links
// the account on the Users screen, which checks the choice against the crew list.
// The guard in require_login() already refuses the POST; this is the second lock,
// here so the reason sits next to the code it protects.
//
// Never while viewing as a person: it writes to the REAL login ($userId), so it
// would link the admin's own account rather than the person being viewed.
if ($ready && can_edit() && !in_user_preview() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_crew'])) {
    try {
        if ($_POST['set_crew'] === 'new') {
            $me = current_user();
            [, $msg] = link_login_to_crew($pdo, $userId, (string)($me['display_name'] ?: $me['username']));
            flash('ok', $msg);
        } else {
            $crewId = (int)$_POST['set_crew'] ?: null;
            $pdo->prepare('UPDATE users SET crew_id = ? WHERE id = ?')->execute([$crewId, $userId]);
            flash('ok', $crewId
                ? 'Linked. This list now shows what is assigned to you.'
                : 'Unlinked from a crew member.');
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

// WHO MAY MOVE A STATUS ON THIS SCREEN. An editor may, and so may an artist —
// on their own rows, which is what every query below already enforces. Written
// once and read by each control, so the buttons and the guard in
// require_login() cannot disagree about who is allowed.
$canSetStatus = can_edit() || is_artist() || is_supervisor();

$me = current_user();
// WHOSE tasks this list shows. Normally the logged-in account; when an admin is
// previewing AS a specific person (David, 2026-10-21) it is that person's crew
// link, so the admin sees exactly the cards that person sees. Since 2026-10-21 a
// person preview SAVES (preview_blocks_saving()): the handlers below act on this
// person's rows, and $userId stays the REAL admin, so entered_by and the thread
// name who actually did it.
$myCrewId = 0;
if ($ready) {
    $myCrewId = (int)(effective_crew_id($pdo) ?? 0);
}

// ⚠ "SOMEBODY LOOKED", stamped on opening the list (migration 054). This is what
// clears the NEW colour on the top-bar badge: a task counts as new until the
// owner has actually opened My tasks, at which point there is nothing left to
// flag. Written on a GET, like the mention seen_at (migration 040) and the daily
// snapshot before it — a fact with no form to submit. Only on a plain view, not
// on the POST handlers above, which have already redirected back here as a GET.
//
// NOT while previewing as someone (David, 2026-10-21): the admin is looking at
// that person's list, not clearing their own badge, and we must not clear the
// previewed person's "new" flag on their behalf either — so the stamp is skipped
// entirely during a preview and nobody's badge moves because an admin peeked.
if ($myCrewId && $_SERVER['REQUEST_METHOD'] === 'GET' && !in_preview()
    && column_exists($pdo, 'users', 'mytasks_seen_at')) {
    $pdo->prepare('UPDATE users SET mytasks_seen_at = NOW() WHERE id = ?')->execute([$userId]);
}

// Where a new card can be filed: every live show, the Studio first. The one list
// the create dialog below reads, the same one Studio Tasks and the per-row
// pickers use, so the shows offered cannot drift between screens. Only built for
// people who may create — the dialog is editors-and-admins only.
$fileTargets = can_edit() ? ticket_file_targets($pdo) : [];

// --- change the status of one production task -------------------------------
//
// ⚠ THE RULES ARE IN includes/own_status.php, lifted out of this file word for
// word on 2026-11-12 so the Realm's task list can change a status by exactly the
// same rules (David: "include status, editable in this context"). The function
// checks the row is one of THEIRS, that the status is that project's, and that
// it is one this account may choose; it writes the flags and the status log.
if ($myCrewId && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_status'])) {
    try {
        $progressId = (int)$_POST['progress_id'];
        $statusId   = !empty($_POST['status_id']) ? (int)$_POST['status_id'] : null;
        flash('ok', own_task_set_status($pdo, $myCrewId, $progressId, $statusId));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

// --- change the status of one TICKET ----------------------------------------
//
// Added 2026-09-28 with the artist role; why it is not the ticket screen's own
// `update` is said beside own_ticket_set_status() in includes/own_status.php,
// where the handler now lives for the same reason as the one above. $userId is
// the REAL login, so the card's thread names who actually did it.
if ($myCrewId && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_ticket_status'])) {
    try {
        $ticketId = (int)$_POST['ticket_id'];
        $statusId = !empty($_POST['status_id']) ? (int)$_POST['status_id'] : null;
        flash('ok', own_ticket_set_status($pdo, $myCrewId, $userId, $ticketId, $statusId));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

// --- snooze / un-snooze one of my cards -------------------------------------
//
// David, 2026-10-20: a snooze button so a card that only needs attention later
// drops off this list now and comes back on its own. Production + admins only,
// and only cards assigned to the person asking — the same ownership test
// set_ticket_status uses just above, so the hidden id cannot reach anybody
// else's work. The hiding itself lives in tickets_for_crew() (snooze_exclude_sql).
if ($myCrewId && can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['snooze'])) {
    try {
        $ticketId = (int)($_POST['ticket_id'] ?? 0);
        $q = $pdo->prepare('SELECT 1 FROM tickets WHERE id = ? AND assigned_crew_id = ?');
        $q->execute([$ticketId, $myCrewId]);
        if (!$q->fetchColumn()) throw new RuntimeException('That card is not assigned to you.');

        $date  = trim($_POST['snoozed_until'] ?? '');
        $clear = ($_POST['snooze'] === 'clear') || $date === '';
        if (!$clear && $date <= date('Y-m-d')) {
            throw new RuntimeException('Pick a date in the future to snooze to.');
        }
        flash('ok', snooze_ticket($pdo, $ticketId, $clear ? null : $date, $userId));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php' . (!empty($_POST['from_snoozed']) ? '?snoozed=1' : ''));
    exit;
}

// --- the due date, changed inline ---------------------------------------------
//
// David, 2026-12-15: "add the due date inline in my tasks". The Due cell is a
// date box now: pick a day and it saves, empty it and the due date is cleared.
// Production + admins only, the same gate the card page's Due date field and
// the Snooze box beside it carry (a due date is a commitment Production sets,
// not one the person doing the work moves), and only cards assigned to the
// person asking — the same ownership test as Snooze, so the hidden id cannot
// reach anybody else's card. set_ticket_due_date() writes the change into the
// card's thread.
if ($myCrewId && can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_due_date'])) {
    try {
        $t = load_ticket($pdo, (int)($_POST['ticket_id'] ?? 0));
        if (!$t || (int)($t['assigned_crew_id'] ?? 0) !== (int)$myCrewId) {
            throw new RuntimeException('That card is not assigned to you.');
        }
        flash('ok', set_ticket_due_date($pdo, $t, $_POST['due_date'] ?? '', $userId));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    // Back to the same list, Show finished and its dates included: the form posts
    // to the address it is on.
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    header('Location: mytasks.php' . ($qs !== '' ? '?' . $qs : ''));
    exit;
}

// --- file or move one card ----------------------------------------------------
//
// David, 2026-10-16, pointing at "#38 Explore method to quantify team
// workloads" reading "no project" as plain text on this screen: "for the tasks
// we need to always have a drop down menu available so we can classify the
// tasks to any project or studio wise." The same dropdown and handler Studio
// Tasks uses (includes/tickets.php). Filing is what gives a card its status
// picker, Log box and timer below, since all three need a show to cost against.
//
// ⚠ EDITORS ONLY, the same rule as the card's own Move box. Moving renumbers a
// card and clears its shot, asset and step, which is more than an artist's
// "where has my work got to" — artist_may_post() does not list it.
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_ticket_project'])) {
    refile_ticket_from_post($pdo, $userId);
    header('Location: mytasks.php');
    exit;
}

// --- create a card from here ------------------------------------------------
//
// David, 2026-10-19: "let's be able to create task from my tasks context for
// admins and editors." The same dialog Studio Tasks carries (alltasks.php),
// through the same shared create_ticket() the board uses, so the three screens
// cannot drift about what a new card is — the seq race, the status rules, the
// assignee notification all live in one place.
//
// ⚠ THE ONE DIFFERENCE FITS THE SCREEN: a card made here is OWNED BY YOU by
// default, because this is the list of your own work, so it lands in your
// Tickets below the moment it is saved. A different owner can still be picked,
// and then the card goes to their list instead.
//
// ⚠ EDITORS AND ADMINS ONLY, the same rule as the Move box above. require_login()
// already refuses the POST for an artist (artist_may_post() lists only the two
// status fields); this is the second lock, next to the reason.
if (can_edit() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    $newProject = !empty($_POST['project_id']) ? (int)$_POST['project_id'] : null;

    // ⚠ THE STATUS IS CHOSEN HERE, NOT ON THE FORM. Board columns are a project's
    // own vocabulary, so a status picker would have to be rebuilt every time the
    // project dropdown changed. A filed card starts in its first column, which is
    // what dragging it onto the board would have done; an unfiled card gets none.
    $startStatus = null;
    if ($newProject) {
        [$cols] = ticket_board_columns($pdo, $newProject);
        if ($cols) $startStatus = (int)$cols[0]['id'];
    }

    // Owner: whoever was picked, falling back to YOU. $myCrewId is 0 for an
    // editor who has not linked their login to a crew member yet, and a task may
    // legitimately have no owner, so the fallback is "nobody" rather than a
    // guess — the dialog only shows once $myCrewId is set, so in practice this is
    // the current user.
    $owner = !empty($_POST['assigned_crew_id']) ? (int)$_POST['assigned_crew_id'] : ($myCrewId ?: null);

    try {
        $made = create_ticket($pdo, $newProject, [
            'title'            => $_POST['title'] ?? '',
            'description'      => $_POST['description'] ?? '',
            // Task or ticket, chosen on the form. create_ticket() normalises
            // anything but 'ticket' to 'task', and refuses a ticket with no
            // owner — which is why the Owner field is required for a ticket.
            'type'             => (($_POST['type'] ?? 'task') === 'ticket') ? 'ticket' : 'task',
            'status_id'        => $startStatus,
            'priority'         => $_POST['priority'] ?? 'medium',
            'assigned_crew_id' => $owner,
            'due_date'         => $_POST['due_date'] ?? null,
        ], !empty($_FILES['attachments']) ? normalize_files_array($_FILES['attachments']) : [], $userId);
        flash('ok', ucfirst($made['type']) . ' ' . $made['ref'] . ' created. '
                  . trim(implode(' ', $made['notes'])));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

// --- the running timer ------------------------------------------------------
//
// David, 2026-10-08: "add a pomodoro or track time option at the end of each
// task so the user can log time automatically."
//
// ⚠ THE SAME OWNERSHIP CHECK AS LOGGING, because starting a timer IS logging,
// only later. Without it anybody could time somebody else's card and drop hours
// into a show they have nothing to do with. The check is repeated rather than
// shared because the two handlers take different inputs; see below.
if ($myCrewId && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['timer'])) {
    try {
        $what = (string)$_POST['timer'];
        if ($what === 'stop') {
            flash('ok', stop_timer($pdo, $myCrewId, $userId));
        } elseif ($what === 'discard') {
            flash('ok', discard_timer($pdo, $myCrewId));
        } else {
            $progressId = !empty($_POST['progress_id']) ? (int)$_POST['progress_id'] : null;
            $ticketId   = !empty($_POST['ticket_id'])   ? (int)$_POST['ticket_id']   : null;

            // Yours, or nothing happens. Identical to the rule the log handler
            // below applies — a timer that could be started on another person's
            // work would write that person's project into your ledger on stop.
            if ($progressId) {
                $q = $pdo->prepare(
                    'SELECT 1 FROM progress pr WHERE pr.id = ? AND (pr.crew_id = ?
                        OR EXISTS (SELECT 1 FROM progress_crew pc
                                    WHERE pc.progress_id = pr.id AND pc.crew_id = ?))'
                );
                $q->execute([$progressId, $myCrewId, $myCrewId]);
                if (!$q->fetchColumn()) throw new RuntimeException('That task is not assigned to you.');
            } elseif ($ticketId) {
                $q = $pdo->prepare('SELECT 1 FROM tickets WHERE id = ? AND assigned_crew_id = ?');
                $q->execute([$ticketId, $myCrewId]);
                if (!$q->fetchColumn()) throw new RuntimeException('That ticket is not assigned to you.');
            }

            flash('ok', start_timer($pdo, [
                'crew_id'     => $myCrewId,
                'project_id'  => (int)($_POST['project_id'] ?? 0),
                'progress_id' => $progressId,
                'ticket_id'   => $ticketId,
                'entered_by'  => $userId,
            ]));
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    // Stop on the floating capsule (David, 2026-12-16) is pressed from any page
    // and sends `back`, the page it was on, so stopping the clock does not yank
    // somebody out of what they were doing. Only a path on this site is
    // followed (focus_capsule_back()); anything else lands here, as before.
    $back = isset($_POST['back']) ? focus_capsule_back((string)$_POST['back']) : 'mytasks.php';
    header('Location: ' . $back);
    exit;
}

// --- log time ---------------------------------------------------------------
if ($myCrewId && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['log_time'])) {
    try {
        $progressId = !empty($_POST['progress_id']) ? (int)$_POST['progress_id'] : null;
        $ticketId   = !empty($_POST['ticket_id'])   ? (int)$_POST['ticket_id']   : null;
        $projectId  = (int)$_POST['project_id'];

        // Same rule as the status change: only against your own work.
        if ($progressId) {
            $q = $pdo->prepare(
                'SELECT 1 FROM progress pr WHERE pr.id = ? AND (pr.crew_id = ?
                    OR EXISTS (SELECT 1 FROM progress_crew pc
                                WHERE pc.progress_id = pr.id AND pc.crew_id = ?))'
            );
            $q->execute([$progressId, $myCrewId, $myCrewId]);
            if (!$q->fetchColumn()) throw new RuntimeException('That task is not assigned to you.');
        } elseif ($ticketId) {
            $q = $pdo->prepare('SELECT 1 FROM tickets WHERE id = ? AND assigned_crew_id = ?');
            $q->execute([$ticketId, $myCrewId]);
            if (!$q->fetchColumn()) throw new RuntimeException('That ticket is not assigned to you.');
        }

        flash('ok', log_time($pdo, [
            'project_id'  => $projectId,
            'progress_id' => $progressId,
            'ticket_id'   => $ticketId,
            'crew_id'     => $myCrewId,
            'hours'       => $_POST['hours'] ?? '',
            'log_date'    => $_POST['log_date'] ?? '',
            'notes'       => $_POST['notes'] ?? '',
            'entered_by'  => $userId,
        ]));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

// --- overhead time (the standing categories) --------------------------------
//
// David, 2026-10-19: standing buckets each role logs against (Meetings, Desk
// time, Reviews for an artist, up to the eight an admin sees). The same running
// timer and the same log entry, pointed at a hidden Studio card per category.
//
// ⚠ THE CATEGORY IS NAMED BY KEY, NEVER BY TICKET ID. The form sends a key
// ('meetings'), not the card's id, and this maps it to the card server-side —
// after checking the key is one THIS role is offered. So an artist can run an
// overhead timer (artist_may_post() lets the field through), but only on a
// category their role has, and never on an arbitrary card. The ownership rule
// the Log box above enforces per task is replaced here by the role rule, because
// an overhead category belongs to everyone the role list includes.
if ($myCrewId && overhead_available($pdo) && $_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['overhead_timer']) || isset($_POST['overhead_log']))) {
    try {
        $role     = user_role();
        $studioId = studio_project_id($pdo);
        $cards    = overhead_cards($pdo);

        // The card for a posted key, or a refusal. One place, so the timer and
        // the manual log agree on what a valid category is.
        $cardFor = function (?string $key) use ($cards, $role, $pdo, $myCrewId): array {
            $key = (string)$key;
            // Desk time on a show (David, 2026-11-30): 'desk:<project id>'. Only
            // for salaried staff, and only on a show the picker offers, checked
            // here again so a typed id cannot reach any other project.
            $deskPid = show_desk_project_of($key);
            if ($deskPid > 0) {
                if (!show_desk_offered($pdo, (int)$myCrewId)
                    || !isset(show_desk_projects($pdo)[$deskPid])) {
                    throw new RuntimeException('Desk time on that show is not open to you.');
                }
                $card = show_desk_card($pdo, $deskPid);
                if (!$card) throw new RuntimeException('Could not set up Desk time on that show, try again.');
                return $card;
            }
            if ($key === '' || !overhead_key_for_role($key, $role)) {
                throw new RuntimeException('That is not a time category you can log against.');
            }
            if (!isset($cards[$key])) {
                throw new RuntimeException('That category is not set up yet, reload and try again.');
            }
            return $cards[$key];
        };

        if (isset($_POST['overhead_timer'])) {
            $what = (string)$_POST['overhead_timer'];
            if ($what === 'stop') {
                flash('ok', stop_timer($pdo, $myCrewId, $userId));
            } elseif ($what === 'discard') {
                flash('ok', discard_timer($pdo, $myCrewId));
            } else {
                $card = $cardFor($_POST['overhead_cat'] ?? '');
                flash('ok', start_timer($pdo, [
                    'crew_id'    => $myCrewId,
                    // The card's own project: the Studio for a category, the
                    // show for Desk time on a show.
                    'project_id' => (int)$card['project_id'] ?: $studioId,
                    'ticket_id'  => (int)$card['id'],
                    'entered_by' => $userId,
                ]));
            }
        } else {
            $card = $cardFor($_POST['overhead_cat'] ?? '');
            flash('ok', log_time($pdo, [
                'project_id' => (int)$card['project_id'] ?: $studioId,
                'ticket_id'  => (int)$card['id'],
                'crew_id'    => $myCrewId,
                'hours'      => $_POST['hours'] ?? '',
                'log_date'   => $_POST['log_date'] ?? '',
                'entered_by' => $userId,
            ]));
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

if ($myCrewId && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_log'])) {
    try {
        flash('ok', delete_time_log($pdo, (int)$_POST['delete_log'], $userId, is_admin(),
                                    can_edit() ? (int)$myCrewId : null));
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: mytasks.php');
    exit;
}

// --- load -------------------------------------------------------------------
$tickets = []; $tasks = []; $candidates = []; $entries = []; $statusesByProject = [];
$mentions = []; $unseenMentions = 0;
$myCrewName = '';
$overheadCats = []; $overheadCards = []; $overheadTodayByCard = [];
$deskShows = []; $deskCards = [];
$snoozedTickets = [];
$showFinished = false; $finFrom = ''; $finTo = ''; $finishedTickets = [];

if ($ready && $myCrewId) {
    $n = $pdo->prepare('SELECT name FROM crew WHERE id = ?');
    $n->execute([$myCrewId]);
    $myCrewName = (string)$n->fetchColumn();

    $tickets = tickets_for_crew($pdo, $myCrewId);
    // FINISHED CARDS, OFF BY DEFAULT (David, 2026-12-09). Only when the switch
    // above the list is on, between the two dates if given. Read from the URL,
    // so a bookmark or the back button keeps the choice.
    $okDate = function ($v) {
        $v = trim((string)$v);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';
    };
    $showFinished = !empty($_GET['finished']);
    $finFrom = $okDate($_GET['fin_from'] ?? '');
    $finTo   = $okDate($_GET['fin_to'] ?? '');
    $finishedTickets = [];
    if ($showFinished) {
        try {
            $finishedTickets = finished_tickets_for_crew($pdo, $myCrewId, $finFrom, $finTo);
        } catch (Throwable $e) {
            error_log('[Anima my tasks] finished: ' . $e->getMessage());
        }
    }
    // The cards you snoozed, so they can be found and woken early. Editors only,
    // the same gate the snooze button carries.
    if (can_edit()) $snoozedTickets = snoozed_tickets_for_crew($pdo, $myCrewId);

    // Production tasks: unfinished steps assigned to them, on active projects.
    // Both the primary assignee and the join table, because real work has two
    // names on it and dropping the second is what progress_crew exists to stop.
    //
    // ⚠ 'postmortem' (migration 044) IS DELIBERATELY NOT ADDED HERE, decided
    // 2026-10-08. It is tempting — a show in postmortem may still have cards to
    // close — but the lifecycle makes it wrong: postmortem comes strictly AFTER
    // 'wrapped', and 'wrapped' already drops a show's production tasks off this
    // screen. Adding postmortem would make tasks that vanished at wrap-up
    // REAPPEAR a step later, which is stranger and harder to trust than them
    // staying gone. If unfinished work is the reason a show cannot be called
    // done, the honest move is to leave it 'active'.
    //
    // ⚠ And the cards are a separate thing: tickets_for_crew() above is NOT
    // filtered by project status at all, so a ticket raised out of a postmortem
    // meeting still lands on the assignee's My tasks. Only the production steps
    // are gated by the JOIN below.
    $t = $pdo->prepare(
        "SELECT pr.id AS progress_id, pr.project_id, pr.step_id, pr.item_key,
                pr.status_id,
                p.name AS project_name, p.code AS project_code,
                ps.name AS step_name, ps.color AS step_color, ps.deadline,
                s.episode, s.shot_code, a.name AS asset_name,
                st.name AS status_name, st.color AS status_color, st.is_blocked,
                sc.end_date
           FROM progress pr
           JOIN projects p ON p.id = pr.project_id AND p.status IN ('active','setup','signoff')
           JOIN pipeline_steps ps ON ps.id = pr.step_id
           LEFT JOIN shots  s ON s.id = pr.shot_id
           LEFT JOIN assets a ON a.id = pr.asset_id
           LEFT JOIN statuses st ON st.id = pr.status_id
           LEFT JOIN schedule sc ON sc.step_id = pr.step_id AND sc.item_key = pr.item_key
          WHERE (pr.crew_id = ?
                 OR EXISTS (SELECT 1 FROM progress_crew pc
                             WHERE pc.progress_id = pr.id AND pc.crew_id = ?))
            AND (st.maps_to IS NULL OR st.maps_to <> 'approved')
            AND COALESCE(st.is_excluded, 0) = 0
          ORDER BY sc.end_date IS NULL, sc.end_date, p.code, ps.step_order"
    );
    $t->execute([$myCrewId, $myCrewId]);
    $tasks = $t->fetchAll();

    // ⚠ TICKETS TOO, since 2026-09-28. This loop covered the production tasks
    // only, which was invisible while a ticket's status was a read-only chip:
    // give a ticket a picker and one on a project with no tasks assigned draws
    // an empty list.
    foreach (array_merge($tasks, $tickets) as $row) {
        $pid = (int)$row['project_id'];
        // 0 is an unfiled card (migration 041). There are no statuses to load for
        // it, and asking would be one query per such card for an empty answer.
        if ($pid && !isset($statusesByProject[$pid])) {
            $statusesByProject[$pid] = statuses_by_id($pdo, $pid);
        }
    }

    $logged = logged_by_progress($pdo, array_map(fn($r) => (int)$r['progress_id'], $tasks));
    foreach ($tasks as $i => $row) $tasks[$i]['logged'] = $logged[(int)$row['progress_id']] ?? 0;

    $entries = time_logs_for_crew($pdo, $myCrewId, null, 15);

    // The overhead categories this role may log against, and the hidden Studio
    // card behind each. overhead_cards() creates any missing ones on first load.
    $overheadCats  = $overheadOn ? overhead_categories_for_role(user_role()) : [];
    $overheadCards = ($overheadOn && $overheadCats) ? overhead_cards($pdo) : [];
    // How much this person has already put against each category today, so the
    // panel shows the day filling up rather than a row of bare buttons.
    $overheadTodayByCard = [];
    // Desk time on a show, for salaried staff (David, 2026-11-30). The cards are
    // only those already made; a show's card is created on its first Start or Log.
    $deskShows = ($overheadOn && show_desk_offered($pdo, (int)$myCrewId)) ? show_desk_projects($pdo) : [];
    $deskCards = [];
    if ($deskShows) {
        $keys = array_map(fn($pid) => SHOW_DESK_PREFIX . $pid, array_keys($deskShows));
        $in   = implode(',', array_fill(0, count($keys), '?'));
        $q = $pdo->prepare("SELECT * FROM tickets WHERE overhead_key IN ({$in})");
        $q->execute($keys);
        foreach ($q as $r) $deskCards[(int)$r['project_id']] = $r;
    }
    $todayCards = array_merge(array_values($overheadCards), array_values($deskCards));
    if ($todayCards) {
        $ids = implode(',', array_map(fn($c) => (int)$c['id'], $todayCards));
        $q = $pdo->prepare(
            "SELECT ticket_id, COALESCE(SUM(minutes),0) AS m FROM time_logs
              WHERE crew_id = ? AND log_date = ? AND ticket_id IN ({$ids})
              GROUP BY ticket_id"
        );
        $q->execute([$myCrewId, date('Y-m-d')]);
        foreach ($q as $r) $overheadTodayByCard[(int)$r['ticket_id']] = (int)$r['m'];
    }

    // Who has named me, newest first, unread at the top. Capped: this is a
    // prompt to go and look, not an archive.
    if (ticket_mentions_available($pdo) && column_exists($pdo, 'ticket_mentions', 'seen_at')) {
        // ⚠ EVERY JOIN TO `tickets` HERE IS LEFT, AND BOTH TIMES FOR THE SAME
        // REASON. Migration 041 let a card have no project, so joining
        // `projects` had to become LEFT or a mention on an unfiled card was
        // named, emailed, and then missing from the screen the email pointed
        // at. Migration 059 does the same thing one level up: a comment can now
        // hang off a BOARD TASK instead of a ticket, so joining `tickets` has
        // to become LEFT or every mention typed on the board vanishes exactly
        // the same way. This is the one query in the codebase that joins
        // through ticket_comments; a new one has to make the same choice.
        $onBoard = column_exists($pdo, 'ticket_comments', 'progress_id');
        $mq = $pdo->prepare(
            'SELECT m.comment_id, m.seen_at, c.body, c.created_at, c.ticket_id,
                    t.seq, t.title, t.type,
                    u.display_name AS said_by, '
             . ($onBoard
                 ? 'COALESCE(p.code, bp.code) AS project_code,
                    pr.project_id AS board_project, pr.step_id AS board_step,
                    pr.item_key AS board_item, ps.name AS board_step_name,
                    COALESCE(sh.shot_code, ba.name, bp.name) AS board_item_name'
                 : 'p.code AS project_code') . '
               FROM ticket_mentions m
               JOIN ticket_comments c ON c.id = m.comment_id
               LEFT JOIN tickets t    ON t.id = c.ticket_id
               LEFT JOIN projects p   ON p.id = t.project_id
               LEFT JOIN users u      ON u.id = c.user_id'
             . ($onBoard
                 ? ' LEFT JOIN progress pr       ON pr.id = c.progress_id
                     LEFT JOIN pipeline_steps ps ON ps.id = pr.step_id
                     LEFT JOIN shots sh          ON sh.id = pr.shot_id
                     LEFT JOIN assets ba         ON ba.id = pr.asset_id
                     LEFT JOIN projects bp       ON bp.id = pr.project_id'
                 : '') . '
              WHERE m.crew_id = ? AND COALESCE(t.archived, 0) = 0
              ORDER BY m.seen_at IS NULL DESC, c.created_at DESC
              LIMIT 15'
        );
        $mq->execute([$myCrewId]);
        $mentions = $mq->fetchAll();
        foreach ($mentions as $m) if ($m['seen_at'] === null) $unseenMentions++;
    }
} elseif ($ready) {
    $candidates = $pdo->query(
        'SELECT id, name, role FROM crew
          WHERE active = 1 AND is_team = 0 AND COALESCE(is_placeholder, 0) = 0
          ORDER BY name'
    )->fetchAll();
}

$today = date('Y-m-d');
// Read once for the whole page. Every row asks "is it me?" against this, so a
// query per row would be forty round trips to answer one question.
// A focus block that ran out while nobody was looking is logged here, before
// the cell is drawn, so the page always opens on the phase that is really
// current. The message says what was logged, because it wrote to the ledger.
if ($canTimer && $myCrewId) {
    try {
        $settled = pomodoro_settle($pdo, $myCrewId, $userId);
        if ($settled !== '') flash('ok', $settled);
    } catch (Throwable $e) {
        flash('err', 'The focus block that just ended could not be logged: ' . $e->getMessage());
    }
}
$timer = $canTimer ? running_timer($pdo, $myCrewId) : null;

/**
 * The Timer cell, drawn the same way in both tables below.
 *
 * ⚠ THE STOP BUTTON ONLY EXISTS ON THE ROW BEING TIMED. A stop control on
 * every row would invite somebody to stop a timer from the wrong line and watch
 * half an hour land on a card they were not working on — and they would have no
 * way of knowing, because the hours would simply appear somewhere else.
 *
 * Every other row keeps its Start button rather than being disabled while a
 * timer runs. start_timer() stops and logs the running one first and SAYS so, so
 * switching tasks is one click; disabling them would make people leave the old
 * timer going, which is the one outcome that actually corrupts the figures.
 *
 * A card with no project gets a dash, matching the Log cell beside it: hours are
 * costed to a show, so there is nothing to time against yet.
 */
function timer_cell(?array $timer, string $kind, int $id, int $projectId): string {
    if ($projectId <= 0) {
        return '<span class="muted small" title="Hours are costed to a show, '
             . 'so the card needs one first">—</span>';
    }
    $field  = $kind === 'ticket' ? 'ticket_id' : 'progress_id';
    $mine   = $timer && (int)($timer[$field] ?? 0) === $id;
    $off    = can_log_own_time() ? '' : ' disabled';

    if ($mine && ($timer['phase'] ?? null) !== null) return pomodoro_cell($timer, $field, $id, $projectId, $off);

    if ($mine) {
        // data-since carries the seconds already elapsed, counted by MySQL at
        // page load; the script at the foot of the page ticks it from there.
        // Rendering the final string alone would freeze the moment the page did.
        // ⚠ BOTH BUTTONS CARRY name="timer", and neither value is in a hidden
        // field. The first version put <input type="hidden" name="timer" value="stop">
        // in the form AND name="timer" value="discard" on the drop button, which
        // works only because PHP keeps the LAST of two same-named fields — so
        // "drop" throwing the timer away rather than logging it depended on the
        // order the markup happened to be written in. On a button that decides
        // whether somebody's hours are kept, that is not a thing to leave to
        // chance.
        return '<form method="post" class="inline-form timer-form" style="margin:0;">'
             . '<button type="submit" name="timer" value="stop" class="timer-btn running"' . $off
             . ' title="Stop and log what this timer measured">■ Stop '
             . '<span class="timer-elapsed" data-since="' . (int)$timer['elapsed_seconds'] . '">'
             . e(fmt_elapsed((int)$timer['elapsed_seconds'])) . '</span></button>'
             . '<button type="submit" name="timer" value="discard" class="timer-drop"' . $off
             . ' title="Throw this timer away without logging it">drop</button>'
             . '</form>';
    }

    $note = $timer ? ' This stops and logs the one already running.' : '';
    global $pdo;
    $what = pomodoro_available($pdo)
          ? 'Start a ' . pomodoro_minutes('focus') . '-minute focus block on this. '
            . 'Focus time is logged here; breaks are not.'
          : 'Start timing this, and log the minutes when you stop.';
    return '<form method="post" class="inline-form timer-form" style="margin:0;">'
         . '<input type="hidden" name="timer" value="start">'
         . '<input type="hidden" name="' . $field . '" value="' . $id . '">'
         . '<input type="hidden" name="project_id" value="' . $projectId . '">'
         . '<button type="submit" class="timer-btn"' . $off
         . ' title="' . e($what . $note) . '">'
         . '▶ Start</button></form>';
}

/**
 * The Timer cell on the row a pomodoro cycle is running on.
 *
 * Three states, and each one says plainly what pressing its button does to the
 * hours, because that is the thing people will want to know:
 *   focus       ■ Stop logs the minutes so far; drop throws this block away.
 *   break       ▶ Focus cuts the break short; end finishes the cycle.
 *   break over  ▶ Focus n/4 starts the next block; end finishes the cycle.
 *
 * data-left is the remaining seconds as MySQL counted them at page load, the
 * same rule as the stopwatch's data-since: the script below counts down from it
 * and never compares against the browser's own clock.
 */
function pomodoro_cell(array $timer, string $field, int $id, int $projectId, string $off): string {
    $phase = (string)$timer['phase'];
    $round = max(1, (int)$timer['focus_round']);
    $left  = (int)$timer['remaining_seconds'];
    $of    = ' ' . $round . '/' . POMODORO_ROUNDS;

    $clock = '<span class="timer-countdown" data-left="' . $left . '" data-phase="' . e($phase) . '">'
           . e(fmt_elapsed($left)) . '</span>';

    if ($phase === 'focus') {
        // Both buttons carry name="timer" for the reason timer_cell() gives.
        return '<form method="post" class="inline-form timer-form" style="margin:0;">'
             . '<span class="pomo-tag pomo-focus" title="Focus block' . $of . '">Focus' . $of . '</span>'
             . '<button type="submit" name="timer" value="stop" class="timer-btn running"' . $off
             . ' title="Stop now and log the minutes this block has run">■ ' . $clock . '</button>'
             . '<button type="submit" name="timer" value="discard" class="timer-drop"' . $off
             . ' title="Throw this focus block away without logging it">drop</button>'
             . '</form>';
    }

    // A break. Start on this same card is "next focus block" (start_timer()),
    // so the form carries the card exactly as a Start button would.
    $next  = $phase === 'long_break' ? 1 : $round + 1;
    $label = $left > 0
        ? '<span class="pomo-tag pomo-break">' . e(pomodoro_phase_label($phase)) . ' ' . $clock . '</span>'
        : '<span class="pomo-tag pomo-break pomo-over">Break over</span>';
    return '<form method="post" class="inline-form timer-form" style="margin:0;">'
         . '<input type="hidden" name="' . $field . '" value="' . $id . '">'
         . '<input type="hidden" name="project_id" value="' . $projectId . '">'
         . $label
         . '<button type="submit" name="timer" value="start" class="timer-btn' . ($left > 0 ? '' : ' running') . '"' . $off
         . ' title="Start focus block ' . $next . ' of ' . POMODORO_ROUNDS . ' on this'
         . ($left > 0 ? ', cutting the break short' : '') . '">▶ Focus ' . $next . '/' . POMODORO_ROUNDS . '</button>'
         . '<button type="submit" name="timer" value="stop" class="timer-drop"' . $off
         . ' title="Finish the cycle here. Every focus block in it is already logged.">end</button>'
         . '</form>';
}
/**
 * The Start/Stop control for one overhead category, on the Studio time panel.
 *
 * ⚠ A SIBLING OF timer_cell()/pomodoro_cell(), NOT A REUSE OF THEM. Those post
 * name="timer", which require_login() only lets an editor or admin through; the
 * whole point of the overhead panel is that an artist or a supervisor can log
 * their own meetings too, so it posts name="overhead_timer" (on
 * artist_may_post()'s allow-list) and names the category by KEY, never by the
 * card's id. The markup is otherwise the same — same classes, same data-since /
 * data-left — so the one clock script at the foot of the page ticks it with no
 * second copy.
 *
 * There is only ever one running timer per person, so at most one category here
 * shows a countdown; every other shows Start.
 */
function overhead_timer_control(?array $timer, array $card, int $studioId, bool $pomodoroOn): string {
    $cardId = (int)$card['id'];
    $key    = (string)$card['overhead_key'];
    $mine   = $timer && (int)($timer['ticket_id'] ?? 0) === $cardId;

    $startForm = function (string $label, string $title, string $extraClass = '') use ($key): string {
        return '<form method="post" class="inline-form timer-form" style="margin:0;">'
             . '<input type="hidden" name="overhead_cat" value="' . e($key) . '">'
             . '<button type="submit" name="overhead_timer" value="start" class="timer-btn' . $extraClass . '"'
             . ' title="' . e($title) . '">' . $label . '</button></form>';
    };

    if (!$mine) {
        $note = $timer ? ' This stops and logs the one already running.' : '';
        if ($pomodoroOn) {
            return $startForm('▶ Focus',
                'Start a ' . pomodoro_minutes('focus') . '-minute focus block on ' . $card['title'] . '.' . $note);
        }
        return $startForm('▶ Start', 'Start timing ' . $card['title'] . '.' . $note);
    }

    // A plain stopwatch (a timer started before pomodoro, or with it off).
    $phase = ($timer['phase'] ?? null) !== '' ? ($timer['phase'] ?? null) : null;
    if ($phase === null) {
        return '<form method="post" class="inline-form timer-form" style="margin:0;">'
             . '<button type="submit" name="overhead_timer" value="stop" class="timer-btn running"'
             . ' title="Stop and log what this timer measured">■ Stop '
             . '<span class="timer-elapsed" data-since="' . (int)$timer['elapsed_seconds'] . '">'
             . e(fmt_elapsed((int)$timer['elapsed_seconds'])) . '</span></button>'
             . '<button type="submit" name="overhead_timer" value="discard" class="timer-drop"'
             . ' title="Throw this timer away without logging it">drop</button></form>';
    }

    $round = max(1, (int)$timer['focus_round']);
    $left  = (int)$timer['remaining_seconds'];
    $of    = ' ' . $round . '/' . POMODORO_ROUNDS;
    $clock = '<span class="timer-countdown" data-left="' . $left . '" data-phase="' . e($phase) . '">'
           . e(fmt_elapsed($left)) . '</span>';

    if ($phase === 'focus') {
        return '<form method="post" class="inline-form timer-form" style="margin:0;">'
             . '<span class="pomo-tag pomo-focus" title="Focus block' . $of . '">Focus' . $of . '</span>'
             . '<button type="submit" name="overhead_timer" value="stop" class="timer-btn running"'
             . ' title="Stop now and log the minutes this block has run">■ ' . $clock . '</button>'
             . '<button type="submit" name="overhead_timer" value="discard" class="timer-drop"'
             . ' title="Throw this focus block away without logging it">drop</button></form>';
    }

    // A break on this category. Start is the next focus block, so it carries the
    // key exactly as a plain Start would.
    $next  = $phase === 'long_break' ? 1 : $round + 1;
    $label = $left > 0
        ? '<span class="pomo-tag pomo-break">' . e(pomodoro_phase_label($phase)) . ' ' . $clock . '</span>'
        : '<span class="pomo-tag pomo-break pomo-over">Break over</span>';
    return '<form method="post" class="inline-form timer-form" style="margin:0;">'
         . '<input type="hidden" name="overhead_cat" value="' . e($key) . '">'
         . $label
         . '<button type="submit" name="overhead_timer" value="start" class="timer-btn' . ($left > 0 ? '' : ' running') . '"'
         . ' title="Start focus block ' . $next . ' of ' . POMODORO_ROUNDS . ' on this'
         . ($left > 0 ? ', cutting the break short' : '') . '">▶ Focus ' . $next . '/' . POMODORO_ROUNDS . '</button>'
         . '<button type="submit" name="overhead_timer" value="stop" class="timer-drop"'
         . ' title="Finish the cycle here. Every focus block in it is already logged.">end</button></form>';
}
$weekAgo = date('Y-m-d', strtotime('-6 days'));
$loggedWeek = $myCrewId ? logged_total_for_crew($pdo, $myCrewId, null, $weekAgo, $today) : 0;
$loggedToday = $myCrewId ? logged_total_for_crew($pdo, $myCrewId, null, $today, $today) : 0;

$overdue = 0;
foreach ($tasks as $t2) if (!empty($t2['end_date']) && $t2['end_date'] < $today) $overdue++;
foreach ($tickets as $t2) if (!empty($t2['due_date']) && $t2['due_date'] < $today) $overdue++;

$pageTitle = 'My tasks';
require __DIR__ . '/includes/header.php';
?>

<p class="crumb"><a href="index.php">← All projects</a></p>
<h2 class="wizard-title">My tasks
  <?php // YOUR STATEMENT (David, 2026-10-26: "Artists see it"): what Anima says
        // you should invoice on each show, from your logged time and approved
        // seconds. Only ever your own — statement.php forces it. ?>
  <?php if ((int)(effective_crew_id($pdo) ?? 0) > 0): ?>
    <a class="button secondary statement-link" href="statement.php">My statement</a>
  <?php endif; ?>
</h2>

<?php if (!$ready): ?>
  <div class="empty-state">
    <p><strong>This screen needs a database update that hasn't been applied yet.</strong></p>
    <p class="muted">Migration <code>017_tickets.sql</code> creates the tasks tables and the link
       between a login and a person.</p>
    <?php if (is_admin()): ?><p><a class="button" href="migrate.php">Review and apply it →</a></p><?php endif; ?>
  </div>

<?php elseif (!$myCrewId && !can_edit()): ?>
  <?php // ⚠ NOT A FORM FOR AN ARTIST. The claim below accepts any crew id, so
        // offering it here would be offering a way to be somebody else. An admin
        // makes the link on the Users screen, which checks the choice. Saying who
        // to ask beats a control that would be refused. ?>
  <div class="empty-state">
    <p><strong>This account is not linked to anyone in the crew yet.</strong></p>
    <p class="muted">Work is assigned to crew members and logins are separate from people, so
       until the two are joined up there is nothing to show here. An administrator does it on
       the Users screen — ask for <strong><?= e($me['display_name'] ?: $me['username']) ?></strong>
       to be linked to your crew record.</p>
  </div>

<?php elseif (!$myCrewId): ?>
  <p class="lead">Work is assigned to <strong>crew members</strong>, and logins are separate from
     people, so this screen needs to know which of the crew you are. It is asked once.</p>

  <?php if (!$candidates): ?>
    <div class="empty-state">
      <p><strong>Nobody is in the crew list yet, but you can add yourself.</strong></p>
      <form method="post">
        <button type="submit" name="set_crew" value="new">
          Add <?= e($me['display_name'] ?: $me['username']) ?> to the crew
        </button>
      </form>
    </div>
  <?php else: ?>
    <?php $guess = 0;
      foreach ($candidates as $c) {
          if (strcasecmp(trim($c['name']), trim((string)($me['display_name'] ?? ''))) === 0) {
              $guess = (int)$c['id']; break;
          }
      } ?>
    <form method="post" class="inline-form">
      <label>Which of the crew are you?
        <select name="set_crew" required>
          <option value="">choose</option>
          <?php foreach ($candidates as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= $guess === (int)$c['id'] ? 'selected' : '' ?>>
              <?= e($c['name']) ?><?= $c['role'] ? ' · ' . e($c['role']) : '' ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit">Save</button>
    </form>
    <?php if (!$guess): ?>
      <p class="muted small">Not in that list? Add yourself:</p>
      <form method="post">
        <button type="submit" name="set_crew" value="new" class="secondary">
          Add <?= e($me['display_name'] ?: $me['username']) ?> to the crew
        </button>
      </form>
    <?php endif; ?>
  <?php endif; ?>

<?php else: ?>
  <p class="lead">
    Everything assigned to <strong><?= e($myCrewName) ?></strong>, across every project.
    <?php if ($overdue): ?><span class="err"><?= $overdue ?> past its date.</span><?php endif; ?>
  </p>

  <div class="dash-strip">
    <div><span class="muted small">Production tasks</span><strong><?= count($tasks) ?></strong></div>
    <div><span class="muted small">Tickets</span><strong><?= count($tickets) ?></strong></div>
    <?php if ($unseenMentions): ?>
      <div><span class="muted small">New mentions</span><strong class="warn-text"><?= $unseenMentions ?></strong></div>
    <?php endif; ?>
    <?php if ($canLog): ?>
      <div><span class="muted small">Logged today</span><strong><?= e(fmt_hours($loggedToday)) ?></strong></div>
      <div><span class="muted small">Logged last 7 days</span><strong><?= e(fmt_hours($loggedWeek)) ?></strong></div>
    <?php endif; ?>
  </div>

  <?php // David, 2026-10-19: create a card without leaving My tasks. Editors and
        // admins only; it opens the dialog at the foot of the page. A new card is
        // assigned to you by default, so it drops into Tickets below. ?>
  <?php if (can_edit()): ?>
    <p class="row-actions">
      <button type="button" class="primary" onclick="openMyTaskCreate('task')">+ New task</button>
      <button type="button" class="secondary" onclick="openMyTaskCreate('ticket')">+ New ticket</button>
    </p>
  <?php endif; ?>

  <?php if (!$canLog): ?>
    <p class="flash flash-warn">
      Time logging needs migration <code>022</code>, which hasn't been applied yet. Everything
      else on this page works.
      <?php if (is_admin()): ?><a href="migrate.php">Review and apply it →</a><?php endif; ?>
    </p>
  <?php endif; ?>

  <?php // THE ORDER (David, 2026-12-01: "this should be the top section, then desk time on a show,
        // then studio time, recently logged and finally mentioned"): Tasks/Tickets and its
        // Snoozed list, Production tasks, Desk time on a show, Studio time, Recently logged,
        // Mentioned. ?>
  <h3>Tasks/Tickets <span class="muted">· <?= count($tickets) ?><?php if ($showFinished): ?> open, <?= count($finishedTickets) ?> finished<?php endif; ?></span></h3>
  <?php // SHOW FINISHED (David, 2026-12-09): off by default; on, the cards you
        // finished join the list, greyed, with the date you finished each, and
        // the two dates narrow them to a stretch. A plain GET form, so it works
        // with no script and the URL keeps the choice. ?>
  <form method="get" class="mytasks-finished-form">
    <label><input type="checkbox" name="finished" value="1" <?= $showFinished ? 'checked' : '' ?>
                  onchange="this.form.submit()"> Show finished</label>
    <?php if ($showFinished): ?>
      <label>finished from <input type="date" name="fin_from" value="<?= e($finFrom) ?>" class="day-input"></label>
      <label>to <input type="date" name="fin_to" value="<?= e($finTo) ?>" class="day-input"></label>
      <button type="submit" class="secondary">Apply</button>
      <?php if ($finFrom !== '' || $finTo !== ''): ?>
        <a href="?finished=1" class="small">any date</a>
      <?php endif; ?>
      <?php if (count($finishedTickets) >= 300): ?>
        <span class="muted small">showing the latest 300; pick dates to see older ones</span>
      <?php endif; ?>
    <?php endif; ?>
  </form>
  <?php $finishedIds = [];
        foreach ($finishedTickets as $ft) $finishedIds[(int)$ft['id']] = $ft['finished_at'];
        $listed = array_merge($tickets, $finishedTickets);
        // LOGGED, the card's total by everybody (David, 2026-12-15), the same
        // figure the Production tasks list below already shows for its rows.
        $ticketLogged = $canLog ? logged_by_ticket($pdo, array_map(fn($x) => (int)$x['id'], $listed)) : []; ?>
  <?php if (!$listed): ?>
    <p class="muted"><?= $showFinished ? 'Nothing open, and nothing finished in those dates.' : 'No open tasks or tickets are assigned to you.' ?></p>
  <?php else: ?>
    <?php // mytickets-table: the one list here with column filters, see the script at the foot. ?>
    <?php // SNOOZE IS ITS OWN COLUMN, with lines either side (David, 2026-12-17,
          // drawing them on a screenshot: "let's better differienciate with vertical
          // lines these sections because they are all dates and it gets confussing").
          // It sat unlabelled inside Due, so two date boxes read as one column. ?>
    <?php $snoozeCol = can_edit() && column_exists($pdo, 'tickets', 'snoozed_until'); ?>
    <table class="mywork-table mytickets-table">
      <thead>
        <tr><th>Ref</th><th>Title</th><th>Project</th><th>Type</th><th>Status</th><th>Priority</th><th>Due</th>
            <?php if ($snoozeCol): ?><th class="col-split">Snooze until</th><?php endif; ?>
            <?php if ($showFinished): ?><th class="col-split">Finished</th><?php endif; ?>
            <?php if ($canLog): ?><th class="num col-split">Logged</th><th>Log time</th><?php endif; ?>
            <?php if ($canTimer): ?><th>Timer</th><?php endif; ?></tr>
      </thead>
      <tbody>
      <?php foreach ($listed as $t3):
        $isDone = isset($finishedIds[(int)$t3['id']]);
        // A finished card is never "late": the red is for work still to do.
        $late = !$isDone && $t3['due_date'] && $t3['due_date'] < $today;
        $c = $t3['status_color'] ?: '#8a97a3';
      ?>
        <tr class="<?= $late ? 'row-overdue' : '' ?><?= $isDone ? ' row-finished' : '' ?>">
          <td><a href="ticket.php?id=<?= (int)$t3['id'] ?>" class="<?= $t3['type'] === 'ticket' ? 'ref-ticket' : 'ref-task' ?>"><?= e(ticket_ref($t3)) ?></a></td>
          <td><a href="ticket.php?id=<?= (int)$t3['id'] ?>"><?= e($t3['title']) ?></a></td>
          <td class="muted small"><?php if (can_edit()): ?>
                <?= ticket_project_picker($t3, ticket_file_targets($pdo)) ?>
              <?php elseif (($t3['project_code'] ?? '') !== ''): ?>
                <?= e($t3['project_code']) ?>
              <?php else: ?>
                <span class="warn-text">no project</span>
              <?php endif; ?></td>
          <td class="muted small"><?= $t3['type'] === 'ticket' ? 'Ticket' : 'Task' ?></td>
          <?php // The same control the production tasks below carry, for the same
                // reason: this is the screen an artist opens to say where their
                // work has got to, and a ticket is half of what is on it. Still
                // a coloured chip when it cannot be changed — a disabled select
                // reads as broken, not as read-only. ?>
          <td>
            <?php // ⚠ NO PICKER WITHOUT A PROJECT. Statuses are a show's own, so an
                  // unfiled card has none to offer — an empty dropdown would read as
                  // broken. Said in words, with the way out. ?>
            <?php if (!$t3['project_id']): ?>
              <?php if (can_edit()): ?>
                <span class="muted small"
                      title="Statuses belong to a show, so they appear once it has one">pick a project first</span>
              <?php else: ?>
                <a class="muted small" href="ticket.php?id=<?= (int)$t3['id'] ?>"
                   title="Open the card and file it on a show">no project yet</a>
              <?php endif; ?>
            <?php elseif ($canSetStatus): ?>
              <form method="post" class="inline-form" style="margin:0;">
                <input type="hidden" name="set_ticket_status" value="1">
                <input type="hidden" name="ticket_id" value="<?= (int)$t3['id'] ?>">
                <select name="status_id" onchange="this.form.submit()"
                        style="border-color:<?= e($c) ?>44;color:<?= e($c) ?>;">
                  <?php // Same limit as the production tasks below. ?>
                  <?php if (can_edit() || $t3['status_id'] === null): ?>
                    <option value="" <?= can_edit() ? '' : 'disabled' ?>>no status</option>
                  <?php endif; ?>
                  <?php foreach (($statusesByProject[(int)$t3['project_id']] ?? []) as $sid => $st): ?>
                    <?php if ((int)($st['is_excluded'] ?? 0) === 1) continue; ?>
                    <?php $isNow = (int)$t3['status_id'] === (int)$sid;
                          $open  = status_self_serve($st);
                          if (!$open && !$isNow) continue; ?>
                    <option value="<?= (int)$sid ?>" <?= $isNow ? 'selected' : '' ?> <?= $open ? '' : 'disabled' ?>>
                      <?= e($st['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </form>
            <?php else: ?>
              <span class="status-chip" style="background:<?= e($c) ?>1a;color:<?= e($c) ?>;border:1px solid <?= e($c) ?>44;">
                <?= e($t3['status_name'] ?? 'no status') ?></span>
            <?php endif; ?>
          </td>
          <td style="white-space:nowrap;"><span class="prio-dot priority-<?= e($t3['priority']) ?>"></span> <?= ucfirst($t3['priority']) ?></td>
          <td class="muted small <?= $late ? 'err' : '' ?>">
            <span class="due-cell">
              <?php if (!$isDone && can_edit()): ?>
                <?php // The due date, editable where it is shown (2026-12-15); see the
                      // set_due_date handler. Saves on change; emptying it clears it. ?>
                <form method="post" class="due-form" title="Due date: pick a day to change it, empty it to clear it">
                  <input type="hidden" name="set_due_date" value="1">
                  <input type="hidden" name="ticket_id" value="<?= (int)$t3['id'] ?>">
                  <input type="date" name="due_date" value="<?= e($t3['due_date'] ?? '') ?>"
                         class="day-input due-input <?= $late ? 'is-late' : '' ?>"
                         aria-label="Due date for <?= e(ticket_ref($t3)) ?>" onchange="this.form.submit()">
                </form>
              <?php else: ?>
                <span class="due-date"><?= e($t3['due_date'] ?: '—') ?></span>
              <?php endif; ?>
            </span>
          </td>
          <?php if ($snoozeCol): ?>
          <td class="col-split">
              <?php if (!$isDone): ?>
                <form method="post" class="snooze-form"
                      title="Hide until a date; comes back on its own. Due date unchanged.">
                  <input type="hidden" name="snooze" value="set">
                  <input type="hidden" name="ticket_id" value="<?= (int)$t3['id'] ?>">
                  <input type="date" name="snoozed_until" min="<?= date('Y-m-d', strtotime('+1 day')) ?>"
                         class="day-input" aria-label="Snooze until" required>
                  <button type="submit" class="secondary">Snooze</button>
                </form>
              <?php endif; ?>
          </td>
          <?php endif; ?>
          <?php if ($showFinished): ?>
            <td class="muted small finished-cell col-split"><?= $isDone ? e(date('Y-m-d', strtotime((string)$finishedIds[(int)$t3['id']]))) : '—' ?></td>
          <?php endif; ?>
          <?php if ($canLog): ?>
            <?php $tMin = $ticketLogged[(int)$t3['id']] ?? 0; ?>
            <td class="num muted col-split"><?= $tMin ? e(fmt_hours($tMin)) : '—' ?></td>
            <td>
              <?php // ⚠ NO TIME AGAINST AN UNFILED CARD. Hours are costed to a show
                    // and read by Finance; a row with project_id 0 would be hours
                    // belonging to nothing, quietly missing from every total. ?>
              <?php if (!$t3['project_id']): ?>
                <span class="muted small" title="Hours are costed to a show, so the card needs one first">—</span>
              <?php else: ?>
              <form method="post" class="log-form">
                <input type="hidden" name="log_time" value="1">
                <input type="hidden" name="ticket_id" value="<?= (int)$t3['id'] ?>">
                <input type="hidden" name="project_id" value="<?= (int)$t3['project_id'] ?>">
                <input name="hours" placeholder="1.5" class="hrs-input" inputmode="decimal" <?= can_log_own_time() ? '' : 'disabled' ?>>
                <input type="date" name="log_date" value="<?= $today ?>" max="<?= $today ?>"
                       class="day-input" <?= can_log_own_time() ? '' : 'disabled' ?>>
                <button type="submit" class="secondary" <?= can_log_own_time() ? '' : 'disabled' ?>>Log</button>
              </form>
              <?php endif; ?>
            </td>
          <?php endif; ?>
          <?php if ($canTimer): ?>
            <td><?= timer_cell($timer, 'ticket', (int)$t3['id'], (int)$t3['project_id']) ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php // SNOOZED — the cards you hid to a future date (migration 054). Listed so
        // they are never lost: each shows when it comes back and can be woken now. ?>
  <?php if (can_edit() && $snoozedTickets): ?>
    <h3>Snoozed <span class="muted">· <?= count($snoozedTickets) ?></span></h3>
    <table class="mywork-table">
      <thead><tr><th>Ref</th><th>Title</th><th>Project</th><th>Comes back</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($snoozedTickets as $sz): ?>
        <tr>
          <td><a href="ticket.php?id=<?= (int)$sz['id'] ?>" class="<?= $sz['type'] === 'ticket' ? 'ref-ticket' : 'ref-task' ?>"><?= e(ticket_ref($sz)) ?></a></td>
          <td><a href="ticket.php?id=<?= (int)$sz['id'] ?>"><?= e($sz['title']) ?></a></td>
          <td class="muted small"><?= e($sz['project_code'] ?? '—') ?></td>
          <td class="muted small"><?= date('M j, Y', strtotime($sz['snoozed_until'])) ?></td>
          <td>
            <form method="post" class="inline-form" style="margin:0;">
              <input type="hidden" name="snooze" value="clear">
              <input type="hidden" name="ticket_id" value="<?= (int)$sz['id'] ?>">
              <button type="submit" class="secondary">Un-snooze</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php // PRODUCTION TASKS ONLY WHEN THERE ARE SOME (David, 2026-12-01, pointing at the empty
        // "Production tasks · 0" heading: "let's delete the production tasks here"). An artist
        // with work assigned still gets the list; nobody gets an empty heading and its paragraph. ?>
  <?php if ($tasks): ?>
  <?php // A STATUS FILTER (David, 2026-12-03: "can you add a filter for the status there in
        // My tasks?"). Each row carries the NAME of its status, because status rows are per
        // show and "Retake" on FCM is not the same id as "Retake" on MSF; the list offers
        // each name once. The shared pick-several control (assets/multi-filter.js, loaded
        // by the header), so Exclude works too ("everything but Ready for approval"). It
        // runs in the browser over the rows already here; the choice is remembered on this
        // computer only. A task with no status reads as Waiting to start, as its dropdown does.
        $taskStatusName = function (array $row) use ($statusesByProject): string {
            $all = $statusesByProject[(int)$row['project_id']] ?? [];
            if ($row['status_id'] !== null && isset($all[(int)$row['status_id']])) {
                return (string)$all[(int)$row['status_id']]['name'];
            }
            $w = status_waiting(array_values($all));
            return $w ? (string)$w['name'] : 'Waiting to start';
        };
        $statusNames = [];
        foreach ($tasks as $tr) {
            $n = $taskStatusName($tr);
            $statusNames[mb_strtolower(trim($n))] = $statusNames[mb_strtolower(trim($n))] ?? $n;
        }
        ksort($statusNames); ?>
  <div class="mytasks-head">
    <h3>Production tasks <span class="muted" id="mytasks-count">· <?= count($tasks) ?></span></h3>
    <select id="mytasks-status" data-multi data-multi-label="Status" aria-label="Filter production tasks by status">
      <option value="">Any status</option>
      <?php foreach ($statusNames as $key => $label): ?>
        <option value="<?= e($key) ?>"><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
    <table class="mywork-table" id="mytasks-production">
      <thead>
        <tr><th>What</th><th>Project</th><th>Status</th><th>Due</th>
            <?php if ($canLog): ?><th>Logged</th><th>Log time</th><?php endif; ?>
            <?php if ($canTimer): ?><th>Timer</th><?php endif; ?></tr>
      </thead>
      <tbody>
      <?php foreach ($tasks as $row):
        $item = shot_label($row['episode'] ?? '', $row['shot_code'] ?? '');
        if ($item === '') $item = (string)($row['asset_name'] ?? '');
        // One episode's task (2026-12-14) is named by its episode.
        if ($item === '') $item = episode_task_label($row['item_key'] ?? null);
        if ($item === '') $item = 'Whole show';
        $late = !empty($row['end_date']) && $row['end_date'] < $today;
        $pid  = (int)$row['project_id'];
      ?>
        <tr class="<?= $late ? 'row-overdue' : '' ?>" data-status="<?= e(mb_strtolower(trim($taskStatusName($row)))) ?>">
          <td>
            <?php // OPENS SPELL'S TASK PANEL, here (David, 2026-10-29): "the side
                  // panel should open, the same way it opens in spell, so they can
                  // upload their versions and see notes". The same button class
                  // and three data attributes Spell's rows carry, so
                  // assets/board-screen.js opens it through board_task.php, which
                  // applies Spell's own rules. The item page it used to go to is
                  // "Show details" beside it. ?>
            <button type="button" class="board-open-task mytask-open"
                    data-project="<?= $pid ?>" data-step="<?= (int)$row['step_id'] ?>"
                    data-item="<?= e($row['item_key']) ?>"
                    aria-label="Open <?= e($row['step_name']) ?> on <?= e($item) ?>"><?= e($item) ?></button>
            <a class="row-btn mytask-details" href="item.php?project=<?= $pid ?>&amp;item=<?= e(urlencode($row['item_key'])) ?>">Show details</a>
            <small class="muted"><span class="dot" style="background:<?= e($row['step_color'] ?: '#ccc') ?>"></span><?= e($row['step_name']) ?></small>
          </td>
          <td class="muted small"><?= e($row['project_code']) ?></td>
          <td>
            <?php // A dropdown of the project's own statuses rather than two fixed
                  // buttons: status names are per-project DATA, so hardcoding
                  // "Pending review" would break on a show that calls it something
                  // else — the mistake the whole statuses table exists to avoid. ?>
            <form method="post" class="inline-form" style="margin:0;">
              <input type="hidden" name="set_status" value="1">
              <input type="hidden" name="progress_id" value="<?= (int)$row['progress_id'] ?>">
              <?php // Outside Production only In progress and Pending review are
                    // offered (status_self_serve()); the current status still
                    // shows, greyed, so the box says where the work stands. ?>
              <select name="status_id" onchange="this.form.submit()" <?= $canSetStatus ? '' : 'disabled' ?>>
                <?php // No blank "not started" any more (David, 2026-11-20): a task with no
                      // status reads as the show's Waiting to start, selected. A show
                      // without that status keeps the blank, so the box still says something.
                      $waitRow = $row['status_id'] === null
                          ? status_waiting(array_values($statusesByProject[$pid] ?? [])) : null;
                      if ($waitRow) $row['status_id'] = (int)$waitRow['id']; ?>
                <?php if ($row['status_id'] === null): ?>
                  <option value="" selected <?= can_edit() ? '' : 'disabled' ?>>waiting to start</option>
                <?php endif; ?>
                <?php foreach (($statusesByProject[$pid] ?? []) as $sid => $s): ?>
                  <?php if ((int)($s['is_excluded'] ?? 0) === 1) continue; ?>
                  <?php $isNow = (int)$row['status_id'] === (int)$sid;
                        $open  = status_self_serve($s);
                        if (!$open && !$isNow) continue; ?>
                  <option value="<?= (int)$sid ?>" <?= $isNow ? 'selected' : '' ?> <?= $open ? '' : 'disabled' ?>>
                    <?= e($s['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </form>
            <?php if ((int)($row['is_blocked'] ?? 0) === 1): ?><small class="warn-text">blocked</small><?php endif; ?>
          </td>
          <td class="muted small <?= $late ? 'err' : '' ?>"><?= e($row['end_date'] ?: '—') ?></td>
          <?php if ($canLog): ?>
            <td class="num muted">
              <?= $row['logged'] ? e(fmt_hours((int)$row['logged'])) : '—' ?>
            </td>
            <td>
              <form method="post" class="log-form">
                <input type="hidden" name="log_time" value="1">
                <input type="hidden" name="progress_id" value="<?= (int)$row['progress_id'] ?>">
                <input type="hidden" name="project_id" value="<?= $pid ?>">
                <input name="hours" placeholder="1.5" class="hrs-input" inputmode="decimal"
                       title="Hours. 90m works too." <?= can_log_own_time() ? '' : 'disabled' ?>>
                <input type="date" name="log_date" value="<?= $today ?>" max="<?= $today ?>"
                       class="day-input" <?= can_log_own_time() ? '' : 'disabled' ?>>
                <button type="submit" class="secondary" <?= can_log_own_time() ? '' : 'disabled' ?>>Log</button>
              </form>
            </td>
          <?php endif; ?>
          <?php if ($canTimer): ?>
            <td><?= timer_cell($timer, 'progress', (int)$row['progress_id'], $pid) ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php // --- Desk time on a show (David, 2026-11-30) ---------------------
        // Salaried staff only. Time logged here goes on the show with no
        // Department, so for David, Tim and Renata it draws down the show's
        // Studio days on the Budget pool. The Studio's own Desk time below
        // stays separate: that is time for the studio, this is time for a show.
        if ($deskShows): ?>
    <h3 id="desk-time">Desk time on a show</h3>
    <p class="muted small">
      Emails, planning, calls and other desk work for one show. It is logged on that show, not on the
      Studio, so it counts against the show's studio days. The Studio's own Desk time, under Studio time below, is for work
      that is not for any one show.
    </p>
    <table class="mywork-table">
      <thead>
        <tr><th>Show</th><th>Today</th><th>Timer</th><th>Log time</th></tr>
      </thead>
      <tbody>
      <?php foreach ($deskShows as $pid => $showLabel):
        $dCard    = $deskCards[$pid] ?? null;
        $dKey     = SHOW_DESK_PREFIX . $pid;
        $todayMin = $dCard ? ($overheadTodayByCard[(int)$dCard['id']] ?? 0) : 0;
        // Before its first use the card does not exist yet: the timer control is
        // drawn for a stand-in with the key, so Start creates it server-side.
        $ctlCard  = $dCard ?: ['id' => 0, 'overhead_key' => $dKey, 'title' => 'Desk time on ' . $showLabel];
        if ($dCard) $ctlCard['title'] = 'Desk time on ' . $showLabel;
      ?>
        <tr>
          <td><strong><?= e($showLabel) ?></strong></td>
          <td class="<?= $todayMin > 0 ? '' : 'muted' ?>"><?= e(fmt_hours($todayMin)) ?></td>
          <td><?= overhead_timer_control($timer, $ctlCard, (int)$pid, pomodoro_available($pdo)) ?></td>
          <td>
            <form method="post" class="log-form">
              <input type="hidden" name="overhead_log" value="1">
              <input type="hidden" name="overhead_cat" value="<?= e($dKey) ?>">
              <input type="text" name="hours" size="4" placeholder="e.g. 1.5"
                     aria-label="Desk time hours on <?= e($showLabel) ?>">
              <input type="date" name="log_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"
                     aria-label="Date for desk time on <?= e($showLabel) ?>">
              <button type="submit" class="secondary">Log</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php // --- Studio time: the standing overhead categories (migration 052) ---
        // David, 2026-10-19. The categories a role may log against are
        // overhead_categories_for_role(); the hidden Studio card behind each is
        // in $overheadCards. The timer and the log here cost their hours to the
        // Studio, so "where did the week go" totals them beside everything else.
        if ($overheadOn && $overheadCats && $overheadCards): ?>
    <h3>Studio time <span class="muted">· overhead</span></h3>
    <p class="muted small">
      Log time that is not a shot, an asset or a card, meetings, desk time and the rest.
      Start a timer, or type the hours straight in. It all goes to the Studio, so it adds up
      beside your show hours.
    </p>
    <table class="mywork-table">
      <thead>
        <tr><th>Category</th><th>Today</th>
            <th>Timer</th><th>Log time</th></tr>
      </thead>
      <tbody>
      <?php foreach ($overheadCats as $key => $label):
        $card = $overheadCards[$key] ?? null;
        if (!$card) continue;   // not created yet, nothing to log against
        $cardId   = (int)$card['id'];
        $todayMin = $overheadTodayByCard[$cardId] ?? 0;
      ?>
        <tr>
          <td><strong><?= e($label) ?></strong></td>
          <td class="<?= $todayMin > 0 ? '' : 'muted' ?>"><?= e(fmt_hours($todayMin)) ?></td>
          <td><?= overhead_timer_control($timer, $card, (int)$card['project_id'], pomodoro_available($pdo)) ?></td>
          <td>
            <?php // A quick manual entry, for the meeting you forgot to time. The
                  // date defaults to today; hours accept "1.5", "1,5" or "90m". ?>
            <form method="post" class="log-form">
              <input type="hidden" name="overhead_log" value="1">
              <input type="hidden" name="overhead_cat" value="<?= e($key) ?>">
              <input type="text" name="hours" size="4" placeholder="e.g. 1.5"
                     aria-label="Hours on <?= e($label) ?>">
              <input type="date" name="log_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"
                     aria-label="Date for <?= e($label) ?>">
              <button type="submit" class="secondary">Log</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php if ($canLog && $entries): ?>
    <h3>Recently logged</h3>
    <table class="review-table">
      <thead><tr><th>Day</th><th>Against</th><th class="num">Hours</th><th>Note</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($entries as $en): ?>
        <tr>
          <td class="muted small"><?= e(date('D j M', strtotime($en['log_date']))) ?></td>
          <td><?= e(time_log_target($en)) ?></td>
          <td class="num"><?= e(fmt_hours((int)$en['minutes'])) ?></td>
          <td class="muted small"><?= e($en['notes'] ?: '') ?></td>
          <td class="row-actions">
            <?php // This list is the viewer's own hours, so can_edit() is the
                  // whole Production rule here (see delete_time_log()). ?>
            <?php if (can_log_own_time() && (can_edit() || (int)$en['entered_by'] === $userId)): ?>
              <form method="post" onsubmit="return confirm('Remove this entry?');">
                <button type="submit" name="delete_log" value="<?= (int)$en['id'] ?>" class="link-danger">remove</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small">
      Hours are what you type; minutes are what is stored, so nothing drifts when a column of
      these is summed. <strong>The date is the day the work happened</strong>, not the day you
      typed it, logging Friday on Monday is normal and the default is simply today.
      <em>Imported</em> next to a figure means it came from Plaky as one running total rather
      than being logged here.
    </p>
  <?php endif; ?>

  <?php // MENTIONED, last since 2026-12-01 (it used to sit before the lists, as the only thing on this page
        // somebody else put there — the rest is work already assigned. Unread
        // first and drawn only when there is something to read; a permanent
        // "0 mentions" heading is furniture. ?>
  <?php if ($mentions): ?>
    <h3>Mentioned <span class="muted">· <?= count($mentions) ?><?php
      if ($unseenMentions): ?>, <strong class="warn-text"><?= $unseenMentions ?> new</strong><?php endif; ?></span></h3>
    <table class="mywork-table">
      <thead><tr><th>Ref</th><th>What</th><th>Project</th><th>Said by</th><th>What</th><th>When</th></tr></thead>
      <tbody>
      <?php foreach ($mentions as $m): ?>
        <?php
        // Where this was said, and so where the link goes. A mention lives on a
        // ticket or on a board task (migration 059); the row is otherwise
        // identical, because to the person reading it the two are one list.
        $onTask = empty($m['ticket_id']) && !empty($m['board_step']);
        $where = $onTask
            ? 'spell.php?project=' . (int)$m['board_project']
              . '&open=' . rawurlencode($m['board_step'] . ':' . $m['board_item'])
            : 'ticket.php?id=' . (int)$m['ticket_id'] . '#c' . (int)$m['comment_id'];
        $what = $onTask
            ? trim((string)$m['board_step_name']) . ' · ' . trim((string)$m['board_item_name'])
            : (string)$m['title'];
        ?>
        <tr class="<?= $m['seen_at'] === null ? 'mention-new' : '' ?>">
          <td><a href="<?= e($where) ?>"
                 class="<?= $onTask ? 'ref-task' : ($m['type'] === 'ticket' ? 'ref-ticket' : 'ref-task') ?>"><?=
                 e($onTask ? 'Spell' : ticket_ref($m)) ?></a></td>
          <td><a href="<?= e($where) ?>"><?= e($what) ?></a></td>
          <td class="muted small"><?= e($m['project_code']) ?></td>
          <td class="muted small"><?= e($m['said_by'] ?: 'Someone') ?></td>
          <td class="muted small"><?= e(mb_substr(trim((string)$m['body']), 0, 90))
                ?><?= mb_strlen(trim((string)$m['body'])) > 90 ? '…' : '' ?></td>
          <td class="muted small"><?= e(date('M j', strtotime($m['created_at']))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <form method="post" class="inline-form" style="margin-top:22px;">
    <input type="hidden" name="set_crew" value="0">
    <small>Showing work for <strong><?= e($myCrewName) ?></strong>.</small>
    <button type="submit" class="secondary">That isn't me, unlink</button>
  </form>

  <?php // THE CREATE DIALOG (David, 2026-10-19). Started as "create task from my
        // tasks"; he then asked for tickets too, here and on Studio Tasks. So the
        // Type picker chooses task or ticket, both saved through the same shared
        // create_ticket(). The Owner starts as YOU, because this is the list of
        // your own work. A TICKET NEEDS AN OWNER — create_ticket() refuses one
        // without, so the Owner field is made required when Ticket is picked.
        //
        // ⚠ NO SHOT / ASSET / STEP PICKER HERE, on purpose. Those are a show's
        // own rows and need a project chosen first — that is the board. A ticket
        // made here can be tied to one afterwards on the card itself; the help
        // line says so. ?>
  <?php if (can_edit()): ?>
  <div id="myTaskCreate" class="modal" style="display:none;">
    <div class="modal-box">
      <h3 id="myTaskCreateHeading">New task</h3>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="create" value="1">

        <label>Title
          <input name="title" id="myTaskCreateTitle" required placeholder="What needs doing?">
        </label>
        <label>Description
          <textarea name="description" rows="3" placeholder="Details, links, notes…"></textarea>
        </label>

        <div class="modal-row">
          <label>Type
            <select name="type" id="myTaskCreateType" onchange="myTaskSyncType()">
              <option value="task">Task</option>
              <option value="ticket">Ticket</option>
            </select>
          </label>
          <?php // The same list the per-row Project pickers read. "No project yet"
                // is a real choice: capture-first (migration 041) lets a card exist
                // before anybody decides which show it is for. ?>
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
          <?php // ⚠ OWNER STARTS AS YOU, because this is My tasks: a card made here
                // should land in the list it was made from. Pick somebody else and
                // it goes to their list instead. Everybody active, the same list
                // ticket.php falls back to for an unfiled card. ?>
          <label>Owner
            <select name="assigned_crew_id" id="myTaskCreateOwner">
              <option value="">nobody</option>
              <?php foreach (new_ticket_owners($pdo, $pdo->query('SELECT id, name, role, email, is_team, is_placeholder
                                            FROM crew WHERE active = 1 ORDER BY name'), $myCrewId) as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $myCrewId ? 'selected' : '' ?>>
                  <?= e(assignee_label($c)) ?>
                </option>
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

        <p class="muted small" id="myTaskCreateHint">
          A task starts in the first column of whichever show you picked, assigned to you unless you
          change the owner, and with no status if you leave it unfiled.
        </p>

        <div class="modal-actions">
          <button type="button" class="secondary"
                  onclick="document.getElementById('myTaskCreate').style.display='none';">Cancel</button>
          <button type="submit" id="myTaskCreateSubmit">Create task</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    // Small and local, like Studio Tasks' own: assets/board.js owns the board's
    // modals and is not loaded here, and pulling it in for one dialog would bring
    // the drag and drop with it.

    // Task vs ticket: the only real difference on this form is that a ticket MUST
    // have an owner (create_ticket() refuses one without, and would flash an error
    // after the fact). So the Owner field is made required, and the wording and
    // button follow, so the form says what it will do before it is sent.
    function myTaskSyncType() {
      var type = (document.getElementById('myTaskCreateType') || {}).value || 'task';
      var owner = document.getElementById('myTaskCreateOwner');
      var head  = document.getElementById('myTaskCreateHeading');
      var hint  = document.getElementById('myTaskCreateHint');
      var go    = document.getElementById('myTaskCreateSubmit');
      var isTicket = type === 'ticket';
      if (owner) owner.required = isTicket;
      if (head) head.textContent = isTicket ? 'New ticket' : 'New task';
      if (go)   go.textContent   = isTicket ? 'Create ticket' : 'Create task';
      if (hint) hint.textContent = isTicket
        ? 'A ticket needs an owner. It starts in the first column of whichever show you '
          + 'picked. To tie it to a specific shot, asset or department, open the card '
          + 'after creating it, or raise it on the show’s own board.'
        : 'A task starts in the first column of whichever show you picked, assigned to you '
          + 'unless you change the owner, and with no status if you leave it unfiled.';
    }

    function openMyTaskCreate(kind) {
      var m = document.getElementById('myTaskCreate');
      if (!m) return;
      var ty = document.getElementById('myTaskCreateType');
      if (ty && (kind === 'task' || kind === 'ticket')) ty.value = kind;
      myTaskSyncType();
      m.style.display = 'flex';
      var t = document.getElementById('myTaskCreateTitle');
      if (t) t.focus();
    }
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { var m = document.getElementById('myTaskCreate'); if (m) m.style.display = 'none'; }
    });
    (function () {
      var m = document.getElementById('myTaskCreate');
      if (m) m.addEventListener('mousedown', function (e) { if (e.target === this) this.style.display = 'none'; });
    }());
  </script>
  <?php endif; ?>
<?php endif; ?>

</div>
<?php // SORTABLE HEADINGS (David, 2026-10-05: "sort by the header in this
      // section"). Sort only — no filter boxes and no count row: these two lists
      // are one person's own work, short enough to read, and the heading was the
      // whole request. assets/gridtools.js is the same machinery the Artists and
      // Shots grids use, so clicking a heading behaves identically everywhere. ?>
<script src="assets/gridtools.js<?= asset_ver('gridtools.js') ?>"></script>
<script>
  // The running timer's readout, ticked once a second.
  //
  // ⚠ COUNTED FROM THE SERVER'S OWN ELAPSED SECONDS, not from a start time
  // compared against the browser's clock. data-since is what MySQL measured when
  // the page was built, so a laptop whose clock is twenty minutes out still
  // shows the right figure — and the number on screen can never disagree with
  // the number that gets logged.
  //
  // Cosmetic only. If this script never runs, the cell still shows the elapsed
  // time as it was at page load and Stop still logs the correct minutes, because
  // the real measurement happens in MySQL on stop.
  (function () {
    var spans = document.querySelectorAll('.timer-elapsed[data-since]');
    if (!spans.length) return;

    var base = [];
    for (var i = 0; i < spans.length; i++) base.push(parseInt(spans[i].getAttribute('data-since'), 10) || 0);
    // Measured as a DURATION since the page loaded rather than by incrementing a
    // counter: a background tab throttles setInterval to once a minute or less,
    // and a counter would simply lose that time and show the wrong total on the
    // way back.
    var t0 = Date.now();

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function fmt(s) {
      var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
      return h > 0 ? h + ':' + pad(m) + ':' + pad(s % 60) : m + ':' + pad(s % 60);
    }
    function tick() {
      var on = Math.floor((Date.now() - t0) / 1000);
      for (var i = 0; i < spans.length; i++) spans[i].textContent = fmt(base[i] + on);
    }
    tick();
    setInterval(tick, 1000);
  }());

  // The pomodoro countdown, and the alarm when a phase runs out.
  //
  // ⚠ THE BROWSER IS THE ALARM CLOCK, NOT THE RECORD. When a phase ends this
  // reloads the page, and the server (pomodoro_settle) logs the focus block and
  // starts the break. If the tab was closed, nothing is lost: the next time
  // My tasks opens, the server settles it the same way. So this script can fail
  // or be throttled and the hours still come out right; only the chime is late.
  //
  // Counted down from data-left, the seconds MySQL said were left at page load,
  // as a duration since the page loaded, for the reason the stopwatch above
  // gives. The alarm is ONE setTimeout aimed at the end, rather than a check
  // inside the once-a-second tick, because a background tab may run that tick
  // only once a minute, and the alarm is exactly what has to fire in the
  // background.
  (function () {
    var el = document.querySelector('.timer-countdown[data-left]');
    var t0 = Date.now();
    var baseTitle = document.title;
    var audio = null;

    // A browser only lets a page make a sound after somebody has clicked or
    // typed on it, so the audio is switched on at the first interaction and
    // kept. On a page nobody has touched since it loaded the chime may be
    // silent; the desktop notification, with the system's own sound, is the
    // alarm that does not depend on it.
    function unlock() {
      try {
        if (!audio) audio = new (window.AudioContext || window.webkitAudioContext)();
        if (audio.state === 'suspended') audio.resume();
      } catch (e) { /* no Web Audio: the notification still fires */ }
    }
    document.addEventListener('click', unlock, true);
    document.addEventListener('keydown', unlock, true);

    // Asking for notification permission needs a click, and the Start click
    // navigates away, so the ask happens on that click before the form is sent.
    // Whatever the answer, the form is then sent exactly as it would have been.
    Array.prototype.forEach.call(document.querySelectorAll('.timer-form'), function (f) {
      f.addEventListener('submit', function (ev) {
        if (f.getAttribute('data-asked') || !('Notification' in window)
            || Notification.permission !== 'default') return;
        var by = ev.submitter;
        if (by && by.value !== 'start' && !f.querySelector('input[name="timer"][value="start"]')) return;
        ev.preventDefault();
        f.setAttribute('data-asked', '1');
        var send = function () {
          if (f.requestSubmit) f.requestSubmit(by || undefined);
          else f.submit();
        };
        try { Notification.requestPermission().then(send, send); } catch (e) { send(); }
      });
    });

    if (!el) return;
    var base = parseInt(el.getAttribute('data-left'), 10) || 0;
    var phase = el.getAttribute('data-phase');
    var name = phase === 'focus' ? 'Focus' : 'Break';
    if (base <= 0) return;   // a break that is already over: nothing to count

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function left() { return Math.max(0, base - Math.floor((Date.now() - t0) / 1000)); }
    function fmt(s) {
      var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
      return h > 0 ? h + ':' + pad(m) + ':' + pad(s % 60) : m + ':' + pad(s % 60);
    }
    // The tab title carries the countdown too, so it can be read from any
    // other tab without coming back here.
    function tick() {
      var s = left();
      el.textContent = fmt(s);
      document.title = fmt(s) + ' ' + name + ' · ' + baseTitle;
    }
    tick();
    var iv = setInterval(tick, 1000);

    function chime() {
      try {
        if (!audio) audio = new (window.AudioContext || window.webkitAudioContext)();
        [0, 0.35, 0.7].forEach(function (at, i) {
          var o = audio.createOscillator(), g = audio.createGain();
          o.frequency.value = i === 2 ? 1046 : 784;
          g.gain.setValueAtTime(0.0001, audio.currentTime + at);
          g.gain.exponentialRampToValueAtTime(0.25, audio.currentTime + at + 0.02);
          g.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + at + 0.3);
          o.connect(g); g.connect(audio.destination);
          o.start(audio.currentTime + at); o.stop(audio.currentTime + at + 0.32);
        });
      } catch (e) { /* silent is acceptable; the notification still shows */ }
    }

    // Reloading under somebody typing hours into a Log box would throw their
    // typing away, so it waits until nothing on the page has the cursor.
    function reloadWhenIdle() {
      var a = document.activeElement;
      if (a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName)) { setTimeout(reloadWhenIdle, 2000); return; }
      location.reload();
    }

    setTimeout(function () {
      clearInterval(iv);
      tick();
      chime();
      var text = phase === 'focus'
        ? 'Focus block done and logged. Take a break.'
        : 'Break over. Start the next focus block when you are ready.';
      document.title = (phase === 'focus' ? 'Break time' : 'Break over') + ' · ' + baseTitle;
      try {
        if ('Notification' in window && Notification.permission === 'granted') {
          var n = new Notification('Anima · My tasks', { body: text, tag: 'anima-pomodoro' });
          n.onclick = function () { window.focus(); n.close(); };
        }
      } catch (e) { /* some browsers only notify from a service worker */ }
      // A beat after the chime, so the sound is not cut off by the reload.
      setTimeout(reloadWhenIdle, 1500);
    }, base * 1000);
  }());

  (function () {
    if (!window.GridTools) return;
    // ⚠ PRIORITY SORTS BY URGENCY, not by the alphabet, which would read
    // High, Low, Medium, Urgent. The order is ticket_priorities()' own.
    var RANK = { urgent: 0, high: 1, medium: 2, low: 3 };
    function sortKey(td, text) {
      var dot = td ? td.querySelector('.prio-dot') : null;
      if (dot) {
        var m = /priority-(\w+)/.exec(dot.className || '');
        var r = m ? RANK[m[1]] : undefined;
        if (r !== undefined) return [0, r];
      }
      return window.GridTools.sortKey(td, text);
    }
    // Nothing to sort a form by.
    function skip(th) {
      var t = th.textContent.trim();
      return t === 'Log time' || t === 'Timer' || t === 'Snooze until';
    }
    Array.prototype.forEach.call(document.querySelectorAll('.mywork-table:not(.mytickets-table)'), function (t) {
      window.GridTools.attach(t, { sortOnly: true, sortKey: sortKey, skip: skip });
    });

    // TASKS/TICKETS GETS FILTERS (David, 2026-10-21: "make sure this section is
    // converted in filters so we can filter"), on the five columns he marked:
    // Project, Type, Status, Priority and Due. Every one is a DROPDOWN of the
    // values actually on the list, like Studio Tasks, because each is a short
    // closed set. Ref and Title keep their sort and get no filter.
    var tickets = document.querySelector('.mytickets-table');
    if (!tickets) return;
    var FILTERED = { 'Project': 1, 'Type': 1, 'Status': 1, 'Priority': 1, 'Due': 1, 'Finished': 1 };
    var cols = {};
    Array.prototype.forEach.call(tickets.tHead.rows[0].cells, function (th) {
      var label = th.textContent.trim();
      if (FILTERED[label]) cols[th.cellIndex] = label;
    });
    // ⚠ THE DUE CELL ALSO HOLDS THE SNOOZE DATE BOX, and the default reader takes
    // the first input it finds, which is that empty box. So Due is read from its
    // own span, and its dash means "no due date" (the filter's "(nothing)").
    function cellText(td) {
      var due = td ? td.querySelector('.due-date') : null;
      if (due) {
        var v = due.textContent.trim();
        return v === '—' ? '' : v;
      }
      return window.GridTools.cellText(td);
    }
    window.GridTools.attach(tickets, {
      noun: ['card', 'cards'],
      cellText: cellText,
      sortKey: sortKey,
      skip: skip,
      noFilter: function (th, col) { return !cols[col]; },
      // Built from what is on the list, so nothing is offered that finds nothing.
      // Priority in urgency order and Due by date; the rest alphabetically.
      options: function (col) {
        if (!cols[col]) return null;
        var seen = {}, out = [];
        Array.prototype.forEach.call(tickets.tBodies[0].rows, function (tr) {
          var v = cellText(tr.cells[col]);
          if (v === '' || seen[v]) return;
          seen[v] = true;
          out.push(v);
        });
        if (cols[col] === 'Priority') {
          out.sort(function (a, b) {
            var ra = RANK[a.toLowerCase()], rb = RANK[b.toLowerCase()];
            return (ra === undefined ? 9 : ra) - (rb === undefined ? 9 : rb);
          });
        } else if (cols[col] === 'Due') {
          out.sort();
        } else if (cols[col] === 'Finished') {
          out.sort().reverse();   // the latest first
        } else {
          out.sort(function (a, b) { return a.localeCompare(b); });
        }
        return out.length ? out.map(function (v) { return { value: v, label: v }; }) : null;
      }
    });
  }());
</script>
<?php // SPELL'S TASK PANEL, borrowed (David, 2026-10-29). The same markup spell.php
      // draws and the same scripts, so versions, review notes and comments work
      // here exactly as they do there. Only when there are tasks to open. ?>
<?php if ($tasks): ?>
<div class="board-panel-veil" id="boardVeil" hidden></div>
<aside class="board-panel" id="boardPanel" role="dialog" aria-modal="true"
       aria-label="Task details" hidden>
  <button type="button" class="board-panel-close" id="boardPanelClose" aria-label="Close">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"
         stroke-width="2.1" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
  </button>
  <div class="board-panel-inner" id="boardPanelInner"></div>
</aside>
<script src="assets/mentions.js<?= asset_ver('mentions.js') ?>"></script>
<?php endif; ?>
<script src="assets/dropzone.js<?= asset_ver('dropzone.js') ?>"></script>
<script>if (window.animaDropzone) window.animaDropzone.attachAll(document);</script>
<?php if ($tasks): ?>
<?php // tickets.js for its lightbox (version thumbnails); its uploader only wakes
      // for form[data-ticket-form], which this page does not have. ?>
<script src="assets/tickets.js<?= asset_ver('tickets.js') ?>"></script>
<script src="assets/board-screen.js<?= asset_ver('board-screen.js') ?>"></script>
<script src="assets/review-files.js<?= asset_ver('review-files.js') ?>"></script>
<script src="assets/review-viewer.js<?= asset_ver('review-viewer.js') ?>"></script>
<script>
  // A status changed or a version put up in the panel is not on this list's own
  // row (its status picker is My tasks' form, not Spell's), so the list is
  // reloaded when the panel closes after anything was saved in it.
  (function () {
    var panel = document.getElementById('boardPanel');
    if (!panel || !window.MutationObserver) return;
    var touched = false;
    ['change', 'submit'].forEach(function (ev) {
      panel.addEventListener(ev, function () { touched = true; }, true);
    });
    new MutationObserver(function () {
      if (panel.hidden && touched) location.reload();
    }).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  }());
</script>
<?php endif; ?>
<script>
// The status filter over Production tasks (David, 2026-12-03). See the comment above
// the table. Remembered per computer; a private window simply starts with everything.
(function () {
  var sel = document.getElementById('mytasks-status');
  var table = document.getElementById('mytasks-production');
  var count = document.getElementById('mytasks-count');
  if (!sel || !table) return;
  var KEY = 'anima.mytasks.status';
  var rows = Array.prototype.slice.call(table.querySelectorAll('tbody > tr[data-status]'));
  function apply() {
    var shown = 0;
    rows.forEach(function (tr) {
      var ok = window.MultiFilter ? window.MultiFilter.matches(sel, tr.getAttribute('data-status')) : true;
      tr.hidden = !ok;
      if (ok) shown++;
    });
    if (count) count.textContent = '· ' + (shown === rows.length ? rows.length : shown + ' of ' + rows.length);
    try {
      var st = window.MultiFilter ? window.MultiFilter.state(sel) : { values: [], exclude: false };
      localStorage.setItem(KEY, JSON.stringify(st));
    } catch (e) {}
  }
  try {
    var saved = JSON.parse(localStorage.getItem(KEY) || 'null');
    if (saved && window.MultiFilter && Array.isArray(saved.values)) {
      var known = saved.values.filter(function (v) {
        return Array.prototype.some.call(sel.options, function (o) { return o.value === v; });
      });
      window.MultiFilter.set(sel, known, !!saved.exclude);
    }
  } catch (e) {}
  sel.addEventListener('input', apply);
  sel.addEventListener('change', apply);
  apply();
})();
</script>
</body></html>
