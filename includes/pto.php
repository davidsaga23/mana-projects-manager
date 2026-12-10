<?php
// PTO and Sick days: the yearly allowance of salaried people (migration 112).
//
// David, 2026-12-09: "we also need to establish as a rule that all the salaried
// people have: 10 sick days (include that in the home tab below the request days
// off), 15 days off (I believe it is called PTO?). All these are yearly and reset
// on january 1. If the people have days left they should be notified 1st day of
// december and they can request to pass up to 3 days to the next year after
// being notified."
// And the same day, about days off already taken: "let's leave the ones that are
// as they are, and starting Jan 1st start counting again." So nothing before
// 1 January 2027 counts (the pto_count_from setting), and the first December
// notice goes out on 1 December 2027.
//
// THE RULES, in one place:
//   * Who: SALARIED people only, the "Salaried" tick on the Users page
//     (users.is_salaried, migration 072), the same tick Home reads. Freelancers
//     are paid for the days they work, so an allowance means nothing for them.
//   * How much: studio_settings, not code: pto_days_per_year (15),
//     sick_days_per_year (10), pto_carry_max (3), pto_count_from (2027-01-01).
//   * What uses it up: EVERY approved day off of theirs on Bookings
//     (crew_absences), however it got there: a request approved, or Production
//     dragging across days. Its kind is crew_absences.kind when set (a request
//     says PTO or Sick day), otherwise read from the reason: "Sick" is a sick day,
//     "Course" (training) is neither, everything else is PTO.
//   * Counted in WORKING days (working_days_between()), so weekends and the
//     studio Calendar's public holidays (non_working_days, the 14 US holidays of
//     migration 014 and whatever is added there) NEVER use PTO.
//   * Going over is a WARNING, never a block: the person is told when asking,
//     the approver sees the balance and is told again on approving.
//   * Carry-over: after the 1 December notice and before 1 January, a person
//     may ask to carry 1 to pto_carry_max unused PTO days. Production or an admin
//     approves it on Bookings → Days off; approved days add to NEXT year's PTO.
//     PTO only: sick days always reset (David did not ask for sick carry-over).
//
// Everything here degrades before migration 112: pto_available() is false, the
// balances are not drawn and requests carry no kind.

require_once __DIR__ . '/absences.php';
require_once __DIR__ . '/notify.php';

const PTO_DEFAULTS = [
    'pto_days_per_year'  => '15',
    'sick_days_per_year' => '10',
    'pto_carry_max'      => '3',
    'pto_count_from'     => '2027-01-01',
    // David, 2026-12-10: "when requesting PTO, the requester needs to do it at
    // the very least 3 weeks previous to those dates". No migration needed: a
    // missing row is this default, and saving the allowance form writes it.
    'pto_min_notice_days' => '21',
];

/** Has migration 112 run? */
function pto_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok === null) {
        $ok = absences_available($pdo)
           && column_exists($pdo, 'studio_settings', 'name')
           && column_exists($pdo, 'crew_absences', 'kind')
           && column_exists($pdo, 'day_off_requests', 'kind')
           && column_exists($pdo, 'pto_carryovers', 'state')
           && column_exists($pdo, 'pto_notices', 'crew_id');
    }
    return $ok;
}

/** All the allowance settings, with the defaults filling any gap. Never throws. */
function pto_settings(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $s = PTO_DEFAULTS;
    try {
        if (column_exists($pdo, 'studio_settings', 'name')) {
            foreach ($pdo->query('SELECT name, value FROM studio_settings')->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
                if (array_key_exists($k, $s)) $s[$k] = (string)$v;
            }
        }
    } catch (Throwable $e) {
        error_log('[Anima PTO] settings: ' . $e->getMessage());
    }
    return $cache = [
        'pto'        => max(0, (int)$s['pto_days_per_year']),
        'sick'       => max(0, (int)$s['sick_days_per_year']),
        'carry_max'  => max(0, (int)$s['pto_carry_max']),
        'notice'     => max(0, (int)$s['pto_min_notice_days']),
        'count_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s['pto_count_from']) ? $s['pto_count_from'] : PTO_DEFAULTS['pto_count_from'],
    ];
}

/** Save the settings (an admin, on Bookings → Days off). Returns the flash. */
function pto_settings_save(PDO $pdo, array $in, string $by): string {
    if (!pto_available($pdo)) throw new RuntimeException('The PTO allowance needs a database update (migration 112) that has not been applied yet.');
    $vals = [];
    foreach (['pto_days_per_year' => [0, 60], 'sick_days_per_year' => [0, 60], 'pto_carry_max' => [0, 30],
              'pto_min_notice_days' => [0, 120]] as $k => [$lo, $hi]) {
        $v = trim((string)($in[$k] ?? ''));
        if (!ctype_digit($v) || (int)$v < $lo || (int)$v > $hi) {
            throw new RuntimeException('Each number of days must be a whole number from ' . $lo . ' to ' . $hi . '. Nothing was saved.');
        }
        $vals[$k] = (string)(int)$v;
    }
    $up = $pdo->prepare('INSERT INTO studio_settings (name, value, updated_by, updated_at) VALUES (?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()');
    foreach ($vals as $k => $v) $up->execute([$k, $v, $by]);
    return sprintf('Saved: %d PTO days and %d sick days a year, up to %d PTO days carried over, PTO asked %d days ahead.',
        $vals['pto_days_per_year'], $vals['sick_days_per_year'], $vals['pto_carry_max'], $vals['pto_min_notice_days']);
}

/**
 * The first day a PTO request asked today may start on (today + the notice
 * days). David, 2026-12-10: at least 3 weeks ahead. A rule, not a warning: the
 * request is refused. Production can still enter days off directly on
 * Bookings for a real exception.
 */
function pto_earliest_start(PDO $pdo, ?string $today = null): string {
    $today = $today ?? date('Y-m-d');
    return (new DateTime($today))->modify('+' . pto_settings($pdo)['notice'] . ' days')->format('Y-m-d');
}

/** The first year anything is counted (2027: David, 2026-12-09). */
function pto_first_year(PDO $pdo): int {
    return (int)substr(pto_settings($pdo)['count_from'], 0, 4);
}

/**
 * Crew ids of the salaried people: any ACTIVE login linked to them has the
 * Salaried tick. Before migration 072 nobody has the tick, so nobody gets an
 * allowance (unlike Home's fallback, which only hides invoice screens: an
 * allowance nobody was given is safer than one given to the wrong people).
 */
function pto_salaried_ids(PDO $pdo): array {
    static $ids = null;
    if ($ids !== null) return $ids;
    $ids = [];
    try {
        if (column_exists($pdo, 'users', 'is_salaried')) {
            $ids = array_map('intval', $pdo->query(
                'SELECT DISTINCT u.crew_id FROM users u JOIN crew c ON c.id = u.crew_id
                  WHERE u.is_salaried = 1 AND u.active = 1 AND c.active = 1'
            )->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (Throwable $e) {
        error_log('[Anima PTO] salaried: ' . $e->getMessage());
    }
    return $ids;
}

function pto_is_salaried(PDO $pdo, int $crewId): bool {
    return $crewId > 0 && in_array($crewId, pto_salaried_ids($pdo), true);
}

/** 'pto', 'sick' or 'other' for a day off: its kind if set, else read from the reason. */
function pto_absence_kind(?string $kind, string $reason): string {
    if (in_array($kind, ['pto', 'sick', 'other'], true)) return $kind;
    $r = strtolower($reason);
    if (preg_match('/\b(sick|ill|doctor|medical)/', $r)) return 'sick';
    if (preg_match('/\b(course|training|conference|festival)/', $r)) return 'other';
    return 'pto';
}

/** "PTO", "Sick day", for the screen (David: say "PTO" and "Sick days"). */
function pto_kind_label(string $kind, int $n = 1): string {
    if ($kind === 'sick') return $n === 1 ? 'Sick day' : 'Sick days';
    if ($kind === 'other') return 'Not counted';
    return 'PTO';
}

/**
 * The working days of a date range that count, per year: clipped to the
 * counting start, holidays and weekends left out. [2027 => 3, 2028 => 2].
 */
function pto_days_by_year(PDO $pdo, string $from, string $to): array {
    $start = pto_settings($pdo)['count_from'];
    if ($from < $start) $from = $start;
    $out = [];
    for ($y = (int)substr($from, 0, 4); $y <= (int)substr($to, 0, 4); $y++) {
        $f = max($from, $y . '-01-01');
        $t = min($to, $y . '-12-31');
        if ($f > $t) continue;
        $n = working_days_between($f, $t);
        if ($n > 0) $out[$y] = $n;
    }
    return $out;
}

/**
 * One salaried person's year: allowance, carried over, used, left, waiting.
 * Null when they are not salaried, the year is before counting starts, or
 * migration 112 has not run.
 */
function pto_balance(PDO $pdo, int $crewId, int $year): ?array {
    if (!pto_available($pdo) || !pto_is_salaried($pdo, $crewId) || $year < pto_first_year($pdo)) return null;
    $set = pto_settings($pdo);
    $b = ['year' => $year, 'pto_allowance' => $set['pto'], 'carried' => 0, 'pto_used' => 0,
          'sick_allowance' => $set['sick'], 'sick_used' => 0, 'pto_waiting' => 0, 'sick_waiting' => 0,
          'days' => []];
    try {
        $q = $pdo->prepare("SELECT COALESCE(SUM(days), 0) FROM pto_carryovers WHERE crew_id = ? AND from_year = ? AND state = 'approved'");
        $q->execute([$crewId, $year - 1]);
        $b['carried'] = (int)$q->fetchColumn();

        $q = $pdo->prepare('SELECT id, from_date, to_date, reason, kind FROM crew_absences
                             WHERE crew_id = ? AND from_date <= ? AND to_date >= ? ORDER BY from_date, id');
        $q->execute([$crewId, $year . '-12-31', $year . '-01-01']);
        foreach ($q->fetchAll() as $a) {
            $kind = pto_absence_kind($a['kind'] ?? null, (string)($a['reason'] ?? ''));
            $n = pto_days_by_year($pdo, (string)$a['from_date'], (string)$a['to_date'])[$year] ?? 0;
            if ($kind === 'pto') $b['pto_used'] += $n;
            if ($kind === 'sick') $b['sick_used'] += $n;
            $b['days'][] = ['from' => (string)$a['from_date'], 'to' => (string)$a['to_date'],
                            'reason' => (string)($a['reason'] ?? ''), 'kind' => $kind, 'n' => $n];
        }

        $q = $pdo->prepare("SELECT from_date, to_date, kind FROM day_off_requests
                             WHERE crew_id = ? AND state = 'pending' AND from_date <= ? AND to_date >= ?");
        $q->execute([$crewId, $year . '-12-31', $year . '-01-01']);
        foreach ($q->fetchAll() as $r) {
            $n = pto_days_by_year($pdo, (string)$r['from_date'], (string)$r['to_date'])[$year] ?? 0;
            $b[$r['kind'] === 'sick' ? 'sick_waiting' : 'pto_waiting'] += $n;
        }
    } catch (Throwable $e) {
        error_log('[Anima PTO] balance: ' . $e->getMessage());
        return null;
    }
    $b['pto_total'] = $b['pto_allowance'] + $b['carried'];
    $b['pto_left']  = $b['pto_total'] - $b['pto_used'];
    $b['sick_left'] = $b['sick_allowance'] - $b['sick_used'];
    return $b;
}

/**
 * The warning for a day off of this kind and these dates, or '' when it fits
 * (or does not count). $who is '' for the asker ("you have") or a name for the
 * approver ("David has"). Pending requests are not in "used", so this compares
 * the request with what is left after the approved days off only.
 */
function pto_over_warning(PDO $pdo, int $crewId, string $kind, string $from, string $to, string $who = ''): string {
    if ($kind !== 'pto' && $kind !== 'sick') return '';
    $out = [];
    foreach (pto_days_by_year($pdo, $from, $to) as $year => $n) {
        $b = pto_balance($pdo, $crewId, $year);
        if (!$b) continue;
        $left = $kind === 'sick' ? $b['sick_left'] : $b['pto_left'];
        if ($n > $left) {
            $out[] = sprintf('%d %s, more than the %d %s left in %d', $n, $kind === 'sick' ? 'sick days' : 'PTO days',
                             max(0, $left), $who === '' ? 'you have' : $who . ' has', $year);
        }
    }
    return $out ? 'That is ' . implode('; and ', $out) . '.' : '';
}

// --- carry-over -------------------------------------------------------------

/**
 * May this person ask to carry PTO into next year, today? Returns
 * ['year', 'max', 'left'] or null. Only in December of a counted year, only
 * after their notice went out, only with PTO left, and not if a request for
 * this year is already waiting or approved.
 */
function pto_carry_window(PDO $pdo, int $crewId, ?string $today = null): ?array {
    $today = $today ?? date('Y-m-d');
    if (!pto_available($pdo) || substr($today, 5, 2) !== '12') return null;
    $year = (int)substr($today, 0, 4);
    $b = pto_balance($pdo, $crewId, $year);
    if (!$b || $b['pto_left'] <= 0) return null;
    try {
        $q = $pdo->prepare('SELECT 1 FROM pto_notices WHERE crew_id = ? AND year = ?');
        $q->execute([$crewId, $year]);
        if (!$q->fetchColumn()) return null;
        $q = $pdo->prepare("SELECT 1 FROM pto_carryovers WHERE crew_id = ? AND from_year = ? AND state IN ('pending', 'approved')");
        $q->execute([$crewId, $year]);
        if ($q->fetchColumn()) return null;
    } catch (Throwable $e) {
        return null;
    }
    $max = min(pto_settings($pdo)['carry_max'], $b['pto_left']);
    return $max > 0 ? ['year' => $year, 'max' => $max, 'left' => $b['pto_left']] : null;
}

/** This person's carry-over requests, newest first (Home). */
function pto_carryovers_for_crew(PDO $pdo, int $crewId): array {
    if (!pto_available($pdo) || $crewId <= 0) return [];
    $q = $pdo->prepare('SELECT * FROM pto_carryovers WHERE crew_id = ? ORDER BY from_year DESC, id DESC LIMIT 6');
    $q->execute([$crewId]);
    return $q->fetchAll();
}

/** Ask to carry PTO days. The crew id is the asker's own (home.php). Returns the flash. */
function pto_request_carryover(PDO $pdo, int $crewId, int $days, string $by): string {
    $w = pto_carry_window($pdo, $crewId);
    if (!$w) throw new RuntimeException('Carrying PTO over can be asked in December, after the reminder, by salaried people with PTO left, once a year. Nothing was sent.');
    if ($days < 1 || $days > $w['max']) throw new RuntimeException('You can ask to carry from 1 to ' . $w['max'] . ' PTO day' . ($w['max'] === 1 ? '' : 's') . '. Nothing was sent.');

    $pdo->prepare('INSERT INTO pto_carryovers (crew_id, from_year, days, requested_by) VALUES (?, ?, ?, ?)')
        ->execute([$crewId, $w['year'], $days, $by]);

    require_once __DIR__ . '/day_off_requests.php';
    $name = day_off_person_name($pdo, $crewId);
    $what = sprintf('%d PTO day%s from %d into %d', $days, $days === 1 ? '' : 's', $w['year'], $w['year'] + 1);
    notify_add($pdo, array_keys(day_off_approvers($pdo)), [
        'kind' => 'dayoff', 'actor' => $name, 'item_key' => 'approve', 'summary' => 'asked to carry ' . $what,
    ], $crewId);
    $to = [];
    foreach (day_off_approvers($pdo) as $key => $a) {
        if ($key === $crewId || $a['email'] === '') continue;
        $to[$a['email']] = ['email' => $a['email'], 'name' => $a['name']];
    }
    $mail = $to ? day_off_send(array_values($to), $name . ' asked to carry ' . $what,
        '<p><strong>' . day_off_h($name) . '</strong> asked to carry <strong>' . day_off_h($what) . '</strong>.</p>'
          . '<p>Approve or decline it on Bookings, in the Days off tab.</p>',
        $name . ' asked to carry ' . $what . ".\nApprove or decline it on Bookings, in the Days off tab.\n",
        site_url('bookings.php?tab=days-off#requests'), 'Open the requests', 'Production was emailed.') : '';
    return 'Asked to carry ' . $what . '. Production will approve or decline it, and you will be told.'
         . ($mail !== '' ? ' ' . $mail : '');
}

/** Take back a carry-over request nobody has answered. Only the asker's own. */
function pto_withdraw_carryover(PDO $pdo, int $crewId, int $id): string {
    if (!pto_available($pdo)) return 'Nothing to withdraw.';
    $q = $pdo->prepare("DELETE FROM pto_carryovers WHERE id = ? AND crew_id = ? AND state = 'pending'");
    $q->execute([$id, $crewId]);
    return $q->rowCount() ? 'Request withdrawn.' : 'That request was already answered or withdrawn, so nothing changed.';
}

/** Every carry-over waiting for an answer, with the name (Bookings). */
function pto_carryovers_pending(PDO $pdo): array {
    if (!pto_available($pdo)) return [];
    return $pdo->query("SELECT p.*, c.name FROM pto_carryovers p JOIN crew c ON c.id = p.crew_id
                         WHERE p.state = 'pending' ORDER BY p.requested_at, c.name")->fetchAll();
}

/**
 * Approve or decline a carry-over. Production and admins only: the same locks
 * as a day-off answer (auth.php, bookings_edit, can_edit() in prepare.php).
 */
function pto_decide_carryover(PDO $pdo, int $id, bool $approve, string $note, string $by): string {
    if (!pto_available($pdo)) throw new RuntimeException('The PTO allowance needs a database update (migration 112) that has not been applied yet.');
    $note = mb_substr(trim($note), 0, 255);
    $q = $pdo->prepare("SELECT * FROM pto_carryovers WHERE id = ? AND state = 'pending'");
    $q->execute([$id]);
    $r = $q->fetch();
    if (!$r) throw new RuntimeException('That request was already answered or withdrawn, so nothing changed.');
    $u = $pdo->prepare("UPDATE pto_carryovers SET state = ?, decided_by = ?, decided_at = NOW(), note = ?
                         WHERE id = ? AND state = 'pending'");
    $u->execute([$approve ? 'approved' : 'declined', $by, $note !== '' ? $note : null, $id]);
    if ($u->rowCount() !== 1) throw new RuntimeException('That request was already answered, so nothing changed.');

    require_once __DIR__ . '/day_off_requests.php';
    $crewId = (int)$r['crew_id'];
    $days = (int)$r['days'];
    $name = day_off_person_name($pdo, $crewId);
    $what = sprintf('%d PTO day%s from %d into %d', $days, $days === 1 ? '' : 's', (int)$r['from_year'], (int)$r['from_year'] + 1);
    $summary = ($approve ? 'approved carrying ' : 'declined carrying ') . $what . (!$approve && $note !== '' ? ': ' . $note : '');
    notify_add($pdo, [$crewId], ['kind' => 'dayoff', 'actor' => $by, 'item_key' => 'mine', 'summary' => $summary],
               (int)(function_exists('effective_crew_id') ? (effective_crew_id($pdo) ?? 0) : 0));
    $mail = '';
    $e = $pdo->prepare("SELECT NULLIF(TRIM(COALESCE(email, '')), '') FROM crew WHERE id = ?");
    $e->execute([$crewId]);
    if ($email = $e->fetchColumn()) {
        $verb = $approve ? 'approved' : 'declined';
        $mail = day_off_send([['email' => $email, 'name' => $name]], 'Carrying PTO over was ' . $verb,
            '<p><strong>' . day_off_h($by) . '</strong> ' . $verb . ' carrying <strong>' . day_off_h($what) . '</strong>.</p>'
              . ($note !== '' ? '<p>' . nl2br(day_off_h($note)) . '</p>' : ''),
            $by . ' ' . $verb . ' carrying ' . $what . ".\n" . ($note !== '' ? "\n" . $note . "\n" : ''),
            site_url('home.php?tab=general#days-off'), 'Open Home', $name . ' was emailed.');
    }
    return ($approve ? 'Approved: ' . $name . ' carries ' : 'Declined ' . $name . "'s request to carry ") . $what . '.'
         . ($mail !== '' ? ' ' . $mail : '');
}

// --- the 1 December notice --------------------------------------------------

/**
 * On 1 December (or the first run after it, until the 31st), tell every
 * salaried person with PTO left how many days they have and that they can ask
 * to carry some over. Called from digest_run(), which the server's cron job
 * starts every 15 minutes (cron_digest.php) and the web fallback starts too.
 *
 * ⚠ ONCE A YEAR, HOWEVER OFTEN IT RUNS: the claim is the INSERT IGNORE into
 * pto_notices (PRIMARY KEY crew_id + year). Only the run that inserts the row
 * rings the bell and sends the email; every later run finds it and moves on.
 * Never throws. Returns a line per person told, for the cron's output.
 */
function pto_december_notice_run(PDO $pdo, ?DateTimeImmutable $now = null, bool $dry = false): array {
    $lines = [];
    try {
        $now = $now ?? new DateTimeImmutable('now');
        if ($now->format('m') !== '12' || (int)$now->format('G') < 9) return [];   // from 9 am on the 1st
        if (!pto_available($pdo)) return [];
        $year = (int)$now->format('Y');
        if ($year < pto_first_year($pdo)) return [];
        $carryMax = pto_settings($pdo)['carry_max'];

        require_once __DIR__ . '/day_off_requests.php';
        $claim = $pdo->prepare('INSERT IGNORE INTO pto_notices (crew_id, year, days_left, sent_at) VALUES (?, ?, ?, NOW())');
        foreach (pto_salaried_ids($pdo) as $crewId) {
            $b = pto_balance($pdo, $crewId, $year);
            if (!$b || $b['pto_left'] <= 0) continue;
            $left = $b['pto_left'];
            if ($dry) { $lines[] = day_off_person_name($pdo, $crewId) . ': ' . $left . ' PTO days left (dry run)'; continue; }
            $claim->execute([$crewId, $year, $left]);
            if ($claim->rowCount() !== 1) continue;          // told already this year

            $canCarry = min($carryMax, $left);
            $carryText = $canCarry > 0
                ? sprintf(' You can ask to carry up to %d of them into %d, on Home, until 31 December.', $canCarry, $year + 1)
                : '';
            notify_add($pdo, [$crewId], [
                'kind' => 'dayoff', 'actor' => 'Anima', 'item_key' => 'mine',
                // The bell reads "<actor> <summary>": "Anima reminds you: 4 PTO days left in 2027. ..."
                'summary' => sprintf('reminds you: %d PTO day%s left in %d.%s', $left, $left === 1 ? '' : 's', $year,
                                     $canCarry > 0 ? ' You can ask to carry up to ' . $canCarry . ' into ' . ($year + 1) . '.' : ''),
            ]);
            $e = $pdo->prepare("SELECT name, NULLIF(TRIM(COALESCE(email, '')), '') AS email FROM crew WHERE id = ?");
            $e->execute([$crewId]);
            $p = $e->fetch();
            if ($p && $p['email']) {
                $msg = sprintf('You have %d PTO day%s left in %d. PTO resets on 1 January.', $left, $left === 1 ? '' : 's', $year) . $carryText;
                day_off_send([['email' => $p['email'], 'name' => $p['name']]],
                    sprintf('You have %d PTO day%s left this year', $left, $left === 1 ? '' : 's'),
                    '<p>' . day_off_h($msg) . '</p>', $msg . "\n",
                    site_url('home.php?tab=general#days-off'), 'Open Home', '');
            }
            $lines[] = (string)($p['name'] ?? $crewId) . ': told about ' . $left . ' PTO days left';
        }
    } catch (Throwable $e) {
        error_log('[Anima PTO] December notice: ' . $e->getMessage());
        $lines[] = 'PTO notice failed: ' . $e->getMessage();
    }
    return $lines;
}
