<?php
// The DAYS OFF tab on Bookings: one calendar for everybody's days away.
// bookings.php includes this file BEFORE its header (it saves and redirects)
// and includes/days_off/view.php where the tab is drawn.
//
// David, 2026-11-12, after a first version as its own page: "let's include it
// as a tab in the bookings page". Bookings is already where the studio looks
// at who is where; the timeline and calendar there already draw days off.
//
// David, 2026-11-12: "let's create a calendar for days off so anima can
// register those days". Days off already existed (crew_absences, migration 060,
// includes/absences.php) but were typed one person at a time on the person
// page, so the studio's month was never seen in one place. This is that place:
// a month, one row per person, a column per day. Drag across a person's days to
// add days off; click a day off to change or remove it.
//
// NOTHING NEW IS STORED. Every save goes through add_crew_absence(),
// replace_crew_absence() and delete_crew_absence(), so the scheduler, Home's
// missing-log-days panel, Bookings' stripes and the Realm streak (David,
// 2026-11-12: "the Realm streak will read from it") all read what is entered
// here without being told about this screen. crew_days_off_between() is the
// one question they should ask.
//
// WHO: Production and admins enter days off for anybody (Bookings' own Edit
// switch, bookings_edit, locked to them). Supervisors see everybody, read only,
// as on the rest of Bookings. An artist, if Bookings is ever switched on for
// one, sees ONLY THEIR OWN ROW: somebody else's sick day is not
// theirs to read. Artists asking for days off, for Production to approve, was
// offered and not chosen for the first version; it would need a state on
// crew_absences (a migration).

require_once __DIR__ . '/../absences.php';
require_once __DIR__ . '/../day_off_requests.php';   // asking for days off (migration 101)
require_once __DIR__ . '/../bookings.php';   // bookings_projects(): the shows still running
require_once __DIR__ . '/../people.php';     // crew_departments()

$mayEdit   = can_edit() && (!function_exists('feature_on') || feature_on('bookings_edit'));
$seeAll    = can_edit() || is_supervisor();
$myCrewId  = effective_crew_id($pdo);
$available = absences_available($pdo);
$hasDept   = column_exists($pdo, 'crew', 'department');

// --- which month, and which people ------------------------------------------
$month = (string)($_GET['m'] ?? $_POST['m'] ?? '');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
$first = new DateTime($month . '-01');
$monthStart = $first->format('Y-m-d');
$monthEnd   = $first->format('Y-m-t');
$prevMonth  = (clone $first)->modify('-1 month')->format('Y-m');
$nextMonth  = (clone $first)->modify('+1 month')->format('Y-m');

// Show filter. 'any' (the default) is everybody on a show still running, which
// keeps the long tail of the Artists pool, people who have not worked here in a
// year, off the grid. 'all' is everybody in Anima, for the rare case.
$show = (string)($_GET['show'] ?? $_POST['show'] ?? 'any');
if ($show !== 'any' && $show !== 'all' && !ctype_digit($show)) $show = 'any';
// Department: several, or all but some (David, 2026-11-20, pick-several
// filters). A filter_get() result; ?dept=Animation still means just Animation.
$dept = filter_get('dept', array_key_exists('dept', $_GET) ? $_GET : $_POST);

$selfQuery = function (array $over = []) use ($month, $show, $dept): string {
    $q = array_merge(['tab' => 'days-off', 'm' => $month, 'show' => $show], $over);
    // `'dept' => ''` in $over is "drop the department filter".
    $keepDept = !array_key_exists('dept', $over);
    unset($q['dept']);
    $q = array_filter($q, function ($v) { return $v !== '' && $v !== null; });
    if (($q['show'] ?? '') === 'any') unset($q['show']);
    $d = $keepDept ? filter_query('dept', $dept) : '';
    return 'bookings.php?' . http_build_query($q) . ($d !== '' ? '&' . $d : '');
};

// --- saving: add, change, remove ---------------------------------------------
// Production and admins only. The guard in auth.php already refuses a POST from
// anybody who is not an editor (this screen is not on artist_may_post()'s
// list), FEATURE_POSTS refuses it when bookings_edit is off, and this is the
// third lock. Whose absence it is, is checked by delete_crew_absence() itself
// (id AND crew_id), so a forged absence id cannot remove somebody else's row.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$mayEdit) {
        flash('err', 'Only Production can enter days off. Nothing was saved.');
    } elseif (in_array((string)($_POST['action'] ?? ''), ['approve_carry', 'decline_carry'], true)) {
        // Carrying unused PTO into next year (David, 2026-12-09; includes/pto.php).
        // Like a day-off answer: only the id is posted, the rest is the row's.
        try {
            flash('ok', pto_decide_carryover($pdo, (int)($_POST['carry_id'] ?? 0),
                $_POST['action'] === 'approve_carry', (string)($_POST['note'] ?? ''), current_user_display()));
        } catch (Throwable $e) {
            flash('err', $e->getMessage());
        }
    } elseif ((string)($_POST['action'] ?? '') === 'pto_settings') {
        // How many PTO and sick days a year, and how many may be carried over.
        // Admins only: it is a studio rule, not a booking.
        try {
            if (!is_admin()) throw new RuntimeException('Only an administrator can change the PTO and Sick days allowance. Nothing was saved.');
            flash('ok', pto_settings_save($pdo, $_POST, current_user_display()));
        } catch (Throwable $e) {
            flash('err', $e->getMessage());
        }
    } elseif (in_array((string)($_POST['action'] ?? ''), ['approve', 'decline'], true)) {
        // Answering a request somebody made on Home (David, 2026-11-16). The
        // request id is all that is posted: whose it is, and that it is still
        // pending, come from the row itself (decide_day_off_request()).
        try {
            flash('ok', decide_day_off_request($pdo, (int)($_POST['request_id'] ?? 0),
                $_POST['action'] === 'approve', (string)($_POST['note'] ?? ''), current_user_display()));
        } catch (Throwable $e) {
            flash('err', $e->getMessage());
        }
    } else {
        $crewId    = (int)($_POST['crew_id'] ?? 0);
        $absenceId = (int)($_POST['absence_id'] ?? 0);
        $action    = (string)($_POST['action'] ?? '');
        try {
            $stmt = $pdo->prepare('SELECT id FROM crew WHERE id = ?');
            $stmt->execute([$crewId]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('That person was not found, nothing was saved.');
            }
            $from   = (string)($_POST['from_date'] ?? '');
            $to     = (string)($_POST['to_date'] ?? '');
            $reason = (string)($_POST['reason'] ?? '');
            if ($action === 'delete') {
                flash('ok', delete_crew_absence($pdo, $crewId, $absenceId));
            } elseif ($action === 'edit' && $absenceId > 0) {
                flash('ok', replace_crew_absence($pdo, $crewId, $absenceId, $from, $to, $reason, current_user_display()));
            } elseif ($action === 'add') {
                flash('ok', add_crew_absence($pdo, $crewId, $from, $to, $reason, current_user_display()));
            }
        } catch (Throwable $e) {
            flash('err', $e->getMessage());
        }
    }
    header('Location: ' . $selfQuery());
    exit;
}

// --- the people on the grid --------------------------------------------------
$projects = $projects ?? bookings_projects($pdo);
$projectIds = array_map(function ($p) { return (int)$p['id']; }, $projects);
if (ctype_digit($show) && !in_array((int)$show, $projectIds, true)) $show = 'any';

$people = [];
if (!$seeAll) {
    // An artist: their own row and nothing else.
    if ($myCrewId) {
        $stmt = $pdo->prepare('SELECT id, name, role' . ($hasDept ? ', department' : '') . ' FROM crew WHERE id = ?');
        $stmt->execute([$myCrewId]);
        $people = $stmt->fetchAll();
    }
} else {
    $where = ['c.is_team = 0', 'c.is_placeholder = 0'];
    $args  = [];
    if ($show === 'all') {
        $where[] = 'c.active = 1';
    } else {
        // "On a show" is either a crew_projects row or a position on the
        // show's Staffing (crew_lanes); Bookings reads the second, the
        // engagement dates the first, and somebody can be in only one of them.
        $ids = $show === 'any' ? $projectIds : [(int)$show];
        if (!$ids) $ids = [0];
        $in = implode(',', array_map('intval', $ids));   // integers, cast here
        $where[] = "(c.id IN (SELECT crew_id FROM crew_projects WHERE project_id IN ($in))
                  OR c.id IN (SELECT crew_id FROM crew_lanes WHERE project_id IN ($in)))";
    }
    if ($hasDept && $dept['on']) {
        $where[] = 'c.department ' . ($dept['not'] ? 'NOT ' : '') . 'IN ('
                 . implode(',', array_fill(0, count($dept['in']), '?')) . ')';
        array_push($args, ...$dept['in']);
    }
    $stmt = $pdo->prepare(
        'SELECT c.id, c.name, c.role' . ($hasDept ? ', c.department' : '') . '
           FROM crew c WHERE ' . implode(' AND ', $where) . ' ORDER BY c.name'
    );
    $stmt->execute($args);
    $people = $stmt->fetchAll();
}
$personIds = array_map(function ($p) { return (int)$p['id']; }, $people);

// One query for the whole month, everybody on the grid.
$absences = $personIds ? absences_between($pdo, $personIds, $monthStart, $monthEnd) : [];

// Requests waiting for an answer (migration 101). All of them for the list at
// the top, whatever the filters, so none is missed; the ones on the grid's
// people this month are drawn on it, outlined, apart from approved days off.
// An artist sees only their own (they asked on Home), never the list.
$requestsOn = day_off_requests_available($pdo);
$pendingRequests = ($requestsOn && $seeAll) ? day_off_requests_pending($pdo) : [];
// PTO and Sick days (migration 112): the balance beside each request, so the
// approver sees it before answering, and carry-over requests in the same list.
$ptoOn = pto_available($pdo);
$pendingCarry = ($ptoOn && $seeAll) ? pto_carryovers_pending($pdo) : [];
$ptoSet = pto_settings($pdo);
$requestsByDay = [];
if ($requestsOn) {
    $mine = $seeAll ? $pendingRequests
        : array_values(array_filter(day_off_requests_for_crew($pdo, (int)$myCrewId, 50),
            function ($r) { return $r['state'] === 'pending'; }));
    foreach ($mine as $r) {
        $pid = (int)$r['crew_id'];
        if (!in_array($pid, $personIds, true) || $r['to_date'] < $monthStart || $r['from_date'] > $monthEnd) continue;
        for ($d = new DateTime(max((string)$r['from_date'], $monthStart)), $i = 0;
             $i < 40 && $d->format('Y-m-d') <= min((string)$r['to_date'], $monthEnd); $d->modify('+1 day'), $i++) {
            $requestsByDay[$pid][$d->format('Y-m-d')] = $r;
        }
    }
}

// The days of the month, each with what the studio thinks of it.
$holidays = non_working_days($pdo);
$days = [];
for ($d = clone $first; $d->format('Y-m-d') <= $monthEnd; $d->modify('+1 day')) {
    $iso = $d->format('Y-m-d');
    $days[] = [
        'iso'     => $iso,
        'num'     => (int)$d->format('j'),
        'dow'     => substr($d->format('D'), 0, 2),
        'weekend' => (int)$d->format('N') >= 6,
        'holiday' => $holidays[$iso] ?? null,
        'today'   => $iso === date('Y-m-d'),
    ];
}

/**
 * A colour family for a reason, by its first word. Anything else is grey.
 * $kind is what a request said (migration 112): a sick day is always red and
 * PTO violet whatever was typed as the reason (David, 2026-12-10).
 */
function days_off_kind(string $reason, ?string $kind = null): string {
    if ($kind === 'sick') return 'sick';
    $r = strtolower($reason);
    if ($kind === 'pto' && !preg_match('/\b(personal|family|moving|wedding|funeral)/', $r)) return 'holiday';
    if (preg_match('/\b(sick|ill|doctor|medical)/', $r)) return 'sick';
    if (preg_match('/\b(holiday|vacation|leave|pto|annual)/', $r)) return 'holiday';
    if (preg_match('/\b(personal|family|moving|wedding|funeral)/', $r)) return 'personal';
    if (preg_match('/\b(course|training|conference|festival)/', $r)) return 'course';
    return 'other';
}

/** The month and filters, carried through a save so the page comes back as it was. */
function days_off_keep_fields(string $month, string $show, array $dept): string {
    $out = '<input type="hidden" name="tab" value="days-off">'
         . '<input type="hidden" name="m" value="' . e($month) . '">'
         . '<input type="hidden" name="show" value="' . e($show) . '">';
    foreach ($dept['in'] ?? [] as $d) $out .= '<input type="hidden" name="dept[]" value="' . e($d) . '">';
    if (!empty($dept['not'])) $out .= '<input type="hidden" name="dept_not" value="1">';
    return $out;
}
