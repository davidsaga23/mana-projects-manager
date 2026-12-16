<?php
// The timer capsule's task list: one GET, asked only when somebody presses
// "My tasks" on the capsule (assets/focus-capsule.js).
//
// David, 2026-12-16, on the live capsule: "when you hit my tasks let's display
// a pop up listing all the open tasks". So the button opens the list over the
// page they are on, rather than taking them away from it.
//
// ⚠ READ-ONLY, AND ONLY ON A CLICK. The live server has 10 PHP processes (PR
// #312, 2026-12-16), so nothing here is polled or preloaded with the page: one
// request per press of the button. Switching the timer from the list is NOT
// done here: the list's ▶ Focus posts to My tasks' own timer handler (the
// path the row's Focus button uses, with its ownership check and its place on
// the artist allow-list), so there is still exactly one way to start a clock.
//
// ⚠ ALWAYS THE ASKER'S OWN WORK. The person is effective_crew_id(), from the
// session, never from the request, which carries nothing at all. Viewing as
// somebody shows their list, as My tasks does.
//
// The list itself is realm_focus_tasks() (includes/realm_focus.php): the
// Realm's focus desk already lists "the same two lists My tasks shows, by the
// same rules", so the capsule and the Realm cannot disagree about what is open.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/statuses.php';
require_once __DIR__ . '/includes/tickets.php';
require_once __DIR__ . '/includes/timelog.php';
require_once __DIR__ . '/includes/realm_focus.php';
require_once __DIR__ . '/includes/episodes.php';   // one episode's task is named by its episode
require_login_json();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$answer = function (array $a, int $code = 200) {
    http_response_code($code);
    echo json_encode($a);
    exit;
};

$crewId = (int)(effective_crew_id($pdo) ?? 0);
if ($crewId <= 0) {
    $answer(['ok' => false, 'error' => 'Your login is not linked to a person yet, so there is no work to list.']);
}
if (function_exists('feature_on') && !feature_on('time_log')) {
    $answer(['ok' => false, 'error' => 'Timer and time logging is switched off for your account.']);
}

try {
    $tasks = realm_focus_tasks($pdo, $crewId);
    // Which row is being timed, so the list can mark it. The same key shape
    // realm_focus_tasks() uses: 'p:<progress id>' or 't:<ticket id>'.
    $timing = '';
    $t = running_timer($pdo, $crewId);
    if ($t) {
        $timing = !empty($t['progress_id']) ? 'p:' . (int)$t['progress_id'] : 't:' . (int)$t['ticket_id'];
    }
    // Only what the pop-up draws. The client escapes every value it shows.
    $out = [];
    foreach ($tasks as $r) {
        if (preg_match('/^([pt]):(\d+)$/', (string)$r['key'], $m) !== 1) continue;
        $out[] = [
            'key'   => (string)$r['key'],
            'kind'  => $m[1] === 'p' ? 'progress' : 'ticket',
            'id'    => (int)$m[2],
            'pid'   => (int)$r['pid'],
            'ref'   => (string)$r['ref'],
            'title' => (string)$r['title'],
            'show'  => (string)$r['show'],
            'due'   => (string)$r['due'],
            'late'  => (bool)$r['late'],
            'link'  => (string)$r['link'],
        ];
    }
    $answer(['ok' => true, 'tasks' => $out, 'timing' => $timing]);
} catch (Throwable $e) {
    error_log('[Anima focus_tasks] ' . $e->getMessage());
    $answer(['ok' => false, 'error' => 'Your tasks could not be loaded just now. Try again, or open My tasks.'], 500);
}
