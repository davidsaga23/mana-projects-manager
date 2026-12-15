<?php
// Logged time: what work actually took, against what it was estimated at.
//
// The importer has always written progress.time_spent_minutes — the Plaky
// column, converted with the unit declared on the upload screen. Nothing ever
// read it back, so the numbers went in and disappeared. This is the reading
// half.
//
// Stored in MINUTES, shown in HOURS, everywhere (docs/DECISIONS.md 2026-08-12):
// an integer count of minutes is exact, and hours as a decimal drift when summed
// against an invoice.

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/standards.php';   // effective_days_per_unit()

/** "16 h", "7.5 h", "—". Never a bare number: the unit is the whole point. */
function fmt_hours(?int $minutes): string {
    if ($minutes === null || $minutes <= 0) return '—';
    $h = $minutes / 60;
    if ($h >= 100) return number_format($h, 0) . ' h';
    if ($h >= 10)  return number_format($h, 1) . ' h';
    return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.') . ' h';
}

/**
 * How many working hours a day is, for turning estimated DAYS into hours.
 *
 * Estimates are in days; logged time is in minutes. Comparing them needs one
 * number that only a studio can supply, so it is a setting rather than a
 * constant — and every figure derived from it says it was derived from it.
 * Eight is the default because it is the one nobody has to explain.
 */
function hours_per_day(PDO $pdo, int $projectId): float {
    $v = (float)project_setting($pdo, $projectId, 'hours_per_day', '8');
    return $v > 0 ? $v : 8.0;
}

/**
 * Logged time per pipeline step, beside what that step was estimated to take.
 *
 * The estimate is person-days: work units × days-per-item × the retake
 * allowance — the same arithmetic the quota and the scheduler use, so a step
 * cannot show one number here and another there.
 *
 * 'coverage' is how much of the step has any time logged against it at all.
 * Without it a step with two of forty tasks filled in looks wildly under
 * budget, when really it is barely reported.
 */
function timelog_by_step(PDO $pdo, int $projectId, array $steps): array {
    $stmt = $pdo->prepare(
        'SELECT step_id,
                COALESCE(SUM(time_spent_minutes), 0) AS minutes,
                COUNT(*) AS tracked,
                COALESCE(SUM(time_spent_minutes IS NOT NULL AND time_spent_minutes > 0), 0) AS with_time
           FROM progress WHERE project_id = ? GROUP BY step_id'
    );
    $stmt->execute([$projectId]);
    $byStep = [];
    foreach ($stmt as $r) $byStep[(int)$r['step_id']] = $r;

    $estimates = project_estimates($pdo, $projectId);
    $retake    = retake_factor(project_retake_pct($pdo, $projectId));
    $hpd       = hours_per_day($pdo, $projectId);

    $out = [];
    foreach ($steps as $s) {
        $id  = (int)$s['id'];
        $row = $byStep[$id] ?? null;
        $minutes = (int)($row['minutes'] ?? 0);

        $work = step_work_units($pdo, $projectId, $s, $estimates);
        // Estimated days must be measured against the number the plan actually
        // ran on, or "estimated vs actual" compares actual work to a figure
        // nothing was planned from.
        $estDays  = $work['units'] * effective_days_per_unit($pdo, $projectId, $s) * $retake;
        $estHours = $estDays * $hpd;

        $out[] = [
            'step'      => $s,
            'minutes'   => $minutes,
            'hours'     => $minutes / 60,
            'tracked'   => (int)($row['tracked'] ?? 0),
            'with_time' => (int)($row['with_time'] ?? 0),
            'est_days'  => $estDays,
            'est_hours' => $estHours,
            // Only meaningful once most of the step is actually reported, so the
            // caller is handed the coverage rather than just a ratio it might
            // read as fact.
            'variance'  => ($estHours > 0 && $minutes > 0) ? (($minutes / 60) - $estHours) / $estHours : null,
            'coverage'  => ($row && (int)$row['tracked'] > 0)
                           ? (int)$row['with_time'] / (int)$row['tracked'] : 0.0,
        ];
    }
    return $out;
}

/**
 * Logged time per person.
 *
 * Reads progress_crew where it exists so a task with two names on it counts for
 * both, falling back to progress.crew_id. NOTE the double count: an hour on a
 * shared task appears against each person. That is right for "who worked on
 * this" and wrong for "how much did each deliver" — the open question in
 * DECISIONS.md, surfaced here rather than silently decided.
 */
function timelog_by_person(PDO $pdo, int $projectId): array {
    try {
        $stmt = $pdo->prepare(
            'SELECT c.id, c.name, c.is_placeholder,
                    COUNT(DISTINCT pr.id) AS tasks,
                    COALESCE(SUM(pr.time_spent_minutes), 0) AS minutes,
                    COALESCE(SUM(pr.is_approved), 0) AS approved
               FROM progress pr
               JOIN progress_crew pc ON pc.progress_id = pr.id
               JOIN crew c ON c.id = pc.crew_id
              WHERE pr.project_id = ?
              GROUP BY c.id, c.name, c.is_placeholder
              HAVING minutes > 0 OR tasks > 0
              ORDER BY minutes DESC, c.name'
        );
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll();
        if ($rows) return $rows;
    } catch (PDOException $e) { /* progress_crew is optional */ }

    $stmt = $pdo->prepare(
        'SELECT c.id, c.name, c.is_placeholder,
                COUNT(pr.id) AS tasks,
                COALESCE(SUM(pr.time_spent_minutes), 0) AS minutes,
                COALESCE(SUM(pr.is_approved), 0) AS approved
           FROM progress pr JOIN crew c ON c.id = pr.crew_id
          WHERE pr.project_id = ?
          GROUP BY c.id, c.name, c.is_placeholder
          ORDER BY minutes DESC, c.name'
    );
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}

/** Does this project have any logged time at all? Decides whether to draw any of it. */
function has_logged_time(PDO $pdo, int $projectId): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM progress
          WHERE project_id = ? AND time_spent_minutes IS NOT NULL AND time_spent_minutes > 0'
    );
    $stmt->execute([$projectId]);
    return (int)$stmt->fetchColumn() > 0;
}

// ---------------------------------------------------------------------------
// Per-day time entries (migration 022).
//
// Everything above this line reads progress.time_spent_minutes — the running
// total Plaky sends. Everything below reads `time_logs`, which is what people
// type here. Where both exist the entries win, and every figure says which it
// is showing: two sources for one number is only a trap when nothing tells you
// which one you are looking at.
// ---------------------------------------------------------------------------

/** Is per-day time logging switched on? */
function time_logs_available(PDO $pdo): bool {
    return column_exists($pdo, 'time_logs', 'id');
}

/**
 * Record one entry. Returns a sentence for the flash message.
 *
 * @throws RuntimeException on anything that would store a number nobody meant
 */
function log_time(PDO $pdo, array $in): string {
    if (!time_logs_available($pdo)) {
        throw new RuntimeException('Time logging needs migration 022, which has not been applied yet.');
    }

    $crewId = (int)($in['crew_id'] ?? 0);
    if ($crewId <= 0) throw new RuntimeException('Time has to be logged against a person.');

    // Typed in HOURS, stored in MINUTES. "1.5", "1,5" and "90m" are all things
    // people actually type; the first two mean the same thing and the third is
    // already minutes.
    $raw = trim((string)($in['hours'] ?? ''));
    if ($raw === '') throw new RuntimeException('How long? Enter a number of hours.');

    if (preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*m(?:in)?\s*$/i', $raw, $m)) {
        $minutes = (int)round((float)str_replace(',', '.', $m[1]));
    } else {
        $clean = str_replace(',', '.', preg_replace('/[^0-9.,]/', '', $raw));
        if ($clean === '' || !is_numeric($clean)) {
            throw new RuntimeException('"' . $raw . '" is not a number of hours, nothing was logged.');
        }
        $minutes = (int)round((float)$clean * 60);
    }

    if ($minutes <= 0) throw new RuntimeException('That works out as zero, nothing was logged.');
    // A day has 24 hours in it, and somebody typing 800 meant 8.00. Refusing is
    // better than storing a figure that quietly poisons every average built on it.
    if ($minutes > 24 * 60) {
        throw new RuntimeException('That is more than 24 hours in one entry, check the number.');
    }

    $day = trim((string)($in['log_date'] ?? ''));
    if ($day === '') $day = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        throw new RuntimeException('That date is not a real date, nothing was logged.');
    }
    if ($day > date('Y-m-d')) {
        throw new RuntimeException('That day is in the future, time cannot be logged before it is worked.');
    }

    $pdo->prepare(
        'INSERT INTO time_logs (project_id, progress_id, ticket_id, crew_id,
                                log_date, minutes, notes, entered_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int)$in['project_id'],
        !empty($in['progress_id']) ? (int)$in['progress_id'] : null,
        !empty($in['ticket_id'])   ? (int)$in['ticket_id']   : null,
        $crewId, $day, $minutes,
        trim((string)($in['notes'] ?? '')) ?: null,
        !empty($in['entered_by']) ? (int)$in['entered_by'] : null,
    ]);

    return 'Logged ' . fmt_hours($minutes) . ' on ' . date('j M', strtotime($day)) . '.';
}

/**
 * Remove one entry, if the person asking is allowed to.
 *
 * @param int|null $ownCrewId  Production only: the asker's own crew id. Any entry
 *                             filed under that person may go, whoever typed it.
 */
function delete_time_log(PDO $pdo, int $id, int $userId, bool $isAdmin, ?int $ownCrewId = null): string {
    if (!time_logs_available($pdo)) return 'Nothing to remove.';
    $q = $pdo->prepare('SELECT * FROM time_logs WHERE id = ?');
    $q->execute([$id]);
    $row = $q->fetch();
    if (!$row) return 'That entry is already gone.';

    // Whoever typed it, or an admin. An artist correcting their own slip should
    // not have to ask; somebody else's hours are not theirs to edit.
    //
    // PRODUCTION also removes any entry on their OWN list, including one somebody
    // else typed for them (David, 2026-10-21: "only on their own list"). Not other
    // people's hours: that stays an admin's.
    $onOwnList = $ownCrewId !== null && $ownCrewId > 0 && (int)$row['crew_id'] === $ownCrewId;
    if (!$isAdmin && !$onOwnList && (int)$row['entered_by'] !== $userId) {
        throw new RuntimeException('You can only remove entries you made yourself.');
    }
    $pdo->prepare('DELETE FROM time_logs WHERE id = ?')->execute([$id]);
    return 'Removed ' . fmt_hours((int)$row['minutes']) . '.';
}

/** Logged minutes per progress row, for a set of tasks. */
function logged_by_progress(PDO $pdo, array $progressIds): array {
    if (!$progressIds || !time_logs_available($pdo)) return [];
    $ids = implode(',', array_map('intval', $progressIds));
    $out = [];
    foreach ($pdo->query(
        "SELECT progress_id, SUM(minutes) AS m FROM time_logs
          WHERE progress_id IN ({$ids}) GROUP BY progress_id"
    ) as $r) {
        $out[(int)$r['progress_id']] = (int)$r['m'];
    }
    return $out;
}

/**
 * Total minutes logged on each card, by EVERYBODY, keyed by ticket id: the
 * counterpart to logged_by_progress() for tasks and tickets (David, 2026-12-15:
 * "add the total sum of time logged per task in my tasks and studio tasks").
 */
function logged_by_ticket(PDO $pdo, array $ticketIds): array {
    $ticketIds = array_values(array_filter(array_map('intval', $ticketIds)));
    if (!$ticketIds || !time_logs_available($pdo)) return [];
    $ids = implode(',', $ticketIds);
    $out = [];
    foreach ($pdo->query(
        "SELECT ticket_id, SUM(minutes) AS m FROM time_logs
          WHERE ticket_id IN ({$ids}) GROUP BY ticket_id"
    ) as $r) {
        $out[(int)$r['ticket_id']] = (int)$r['m'];
    }
    return $out;
}

/** One person's entries, newest first. */
function time_logs_for_crew(PDO $pdo, int $crewId, ?int $projectId = null, int $limit = 40): array {
    if (!time_logs_available($pdo)) return [];
    $limit = max(1, min(200, $limit));
    $sql = "SELECT tl.*, ps.name AS step_name, s.episode, s.shot_code, a.name AS asset_name,
                   pr.item_key AS progress_item_key,
                   t.seq AS ticket_seq, t.title AS ticket_title, p.code AS project_code
              FROM time_logs tl
              LEFT JOIN progress pr ON pr.id = tl.progress_id
              LEFT JOIN pipeline_steps ps ON ps.id = " . tl_step_expr($pdo) . "
              LEFT JOIN shots  s ON s.id = pr.shot_id
              LEFT JOIN assets a ON a.id = pr.asset_id
              LEFT JOIN tickets t ON t.id = tl.ticket_id
              LEFT JOIN projects p ON p.id = tl.project_id
             WHERE tl.crew_id = ?" . ($projectId ? ' AND tl.project_id = ?' : '') . "
             ORDER BY tl.log_date DESC, tl.id DESC LIMIT {$limit}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($projectId ? [$crewId, $projectId] : [$crewId]);
    return $stmt->fetchAll();
}

/** Total logged minutes for one person, optionally within a window. */
function logged_total_for_crew(PDO $pdo, int $crewId, ?int $projectId = null,
                               ?string $from = null, ?string $to = null): int {
    if (!time_logs_available($pdo)) return 0;
    $sql = 'SELECT COALESCE(SUM(minutes), 0) FROM time_logs WHERE crew_id = ?';
    $args = [$crewId];
    if ($projectId) { $sql .= ' AND project_id = ?'; $args[] = $projectId; }
    if ($from) { $sql .= ' AND log_date >= ?'; $args[] = $from; }
    if ($to)   { $sql .= ' AND log_date <= ?'; $args[] = $to; }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return (int)$stmt->fetchColumn();
}

/* --------------------------------------------------------------------------
 * TIME ON A STEP, NO TASK (migration 076, David 2026-11-05: "make this column
 * editable for admins so we can log their time manually if needed" — "On the
 * step, no task"). Typed by an admin in the Actual days cell of the Expense
 * projection. An entry with step_id set has no task and no card; every reader
 * that splits time by step takes its step from tl_step_expr().
 * ------------------------------------------------------------------------ */

/** Has migration 076 run? */
function time_logs_have_step(PDO $pdo): bool {
    return column_exists($pdo, 'time_logs', 'step_id');
}

/**
 * WHICH ENTRIES A DATED WINDOW KEEPS, as " AND (...)" for a query on
 * time_logs AS tl, with its values appended to $args. Empty when there is no
 * window.
 *
 * ⚠ DAYS TYPED FROM FINANCE ALWAYS COUNT (David, 2026-11-11: "I've already
 * logged 8 [days] in MSD for Dan, but it is not reflected in the artist
 * statement"). The window is there to catch an artist's own entry made on a
 * day outside their contract. A day typed on the Actual days cell is not that:
 * an admin typed it for that person on that position of that show, and its
 * date defaults to the day it was TYPED, which is usually after the contract
 * ended (Dan: 22 Oct – 5 Nov, typed 11 Nov). Leaving it out made the statement
 * say 0 days where the Expense projection said 8. So a typed entry counts
 * whatever its date, exactly as it does in Actual days, and the two agree on
 * it. An entry is "typed" when it carries its own step and no task: only
 * log_step_days() writes that shape (the same test the remove button uses).
 */
function tl_window_where(PDO $pdo, ?string $from, ?string $to, array &$args): string {
    $w = [];
    if ($from) { $w[] = 'tl.log_date >= ?'; $args[] = $from; }
    if ($to)   { $w[] = 'tl.log_date <= ?'; $args[] = $to; }
    if (!$w) return '';
    $in = implode(' AND ', $w);
    if (time_logs_have_step($pdo)) $in = "({$in}) OR (tl.step_id IS NOT NULL AND tl.progress_id IS NULL)";
    return " AND ({$in})";
}

/**
 * Minutes one person logged on one show inside a statement window, typed days
 * included whatever their date (tl_window_where()). The statements and Home's
 * show card read this, so they and the Expense projection agree on typed days.
 */
function logged_in_window(PDO $pdo, int $crewId, int $projectId, ?string $from, ?string $to): int {
    if (!time_logs_available($pdo)) return 0;
    $args = [$crewId, $projectId];
    $sql = 'SELECT COALESCE(SUM(tl.minutes), 0) FROM time_logs tl WHERE tl.crew_id = ? AND tl.project_id = ?'
         . tl_window_where($pdo, $from, $to, $args);
    try {
        $q = $pdo->prepare($sql);
        $q->execute($args);
        return (int)$q->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * The step an entry belongs to, for a query that LEFT JOINs progress AS pr onto
 * time_logs AS tl: the task's step, or the entry's own step (076).
 */
function tl_step_expr(PDO $pdo): string {
    return time_logs_have_step($pdo) ? 'COALESCE(pr.step_id, tl.step_id)' : 'pr.step_id';
}

/**
 * Log DAYS for a person on a step, with no task. Admin only (the caller checks).
 * Stored in minutes at the show's hours per day, on one date, as ONE entry: the
 * 24-hour cap in log_time() is for a day somebody typed, and this is a lump sum
 * typed from Finance, labelled as such in its note.
 */
function log_step_days(PDO $pdo, int $projectId, int $crewId, int $stepId, string $daysRaw,
                       string $day, float $hoursPerDay, int $userId): string {
    if (!time_logs_available($pdo) || !time_logs_have_step($pdo)) {
        throw new RuntimeException('Typing days on a department needs migration 076. Open migrate.php to run it; nothing was saved.');
    }
    if ($crewId <= 0 || $stepId <= 0) throw new RuntimeException('Days have to be logged against a person in a department.');
    $clean = str_replace(',', '.', trim($daysRaw));
    if ($clean === '' || !is_numeric($clean)) {
        throw new RuntimeException('"' . $daysRaw . '" is not a number of days, nothing was logged.');
    }
    if ($hoursPerDay <= 0) throw new RuntimeException('This show has no hours per day set, so days cannot be turned into hours.');
    $minutes = (int)round((float)$clean * $hoursPerDay * 60);
    if ($minutes <= 0) throw new RuntimeException('That works out as zero, nothing was logged.');
    if ($minutes > 366 * 24 * 60) throw new RuntimeException('That is more than a year of days, check the number.');
    $day = trim($day) ?: date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new RuntimeException('That date is not a real date, nothing was logged.');
    if ($day > date('Y-m-d')) throw new RuntimeException('That day is in the future, time cannot be logged before it is worked.');

    $pdo->prepare(
        'INSERT INTO time_logs (project_id, progress_id, ticket_id, step_id, crew_id, log_date, minutes, notes, entered_by)
         VALUES (?, NULL, NULL, ?, ?, ?, ?, ?, ?)'
    )->execute([$projectId, $stepId, $crewId, $day, $minutes, 'Entered from Finance (Actual days)', $userId ?: null]);
    return 'Logged ' . fmt_num((float)$clean, 2) . ' days (' . fmt_hours($minutes) . ') on the department, dated '
         . date('j M', strtotime($day)) . '.';
}

/** Step-level entries on one show, "crewId|stepId" => [rows], newest first. Empty before 076. */
function step_day_entries(PDO $pdo, int $projectId): array {
    if (!time_logs_available($pdo) || !time_logs_have_step($pdo)) return [];
    $q = $pdo->prepare(
        'SELECT tl.id, tl.crew_id, tl.step_id, tl.log_date, tl.minutes, u.display_name AS entered_name
           FROM time_logs tl LEFT JOIN users u ON u.id = tl.entered_by
          WHERE tl.project_id = ? AND tl.step_id IS NOT NULL
          ORDER BY tl.log_date DESC, tl.id DESC'
    );
    $q->execute([$projectId]);
    $out = [];
    foreach ($q as $r) $out[(int)$r['crew_id'] . '|' . (int)$r['step_id']][] = $r;
    return $out;
}

/** A readable label for what an entry was against. */
function time_log_target(array $row): string {
    if (!empty($row['ticket_seq'])) {
        return ($row['project_code'] ?? '') . '-' . (int)$row['ticket_seq']
             . ' · ' . ($row['ticket_title'] ?? '');
    }
    $item = shot_label($row['episode'] ?? '', $row['shot_code'] ?? '');
    if ($item === '') $item = (string)($row['asset_name'] ?? '');
    // One episode's task (2026-12-14) is named by its episode.
    if ($item === '' && function_exists('episode_task_label')) {
        $item = episode_task_label($row['progress_item_key'] ?? ($row['item_key'] ?? null));
    }
    $step = (string)($row['step_name'] ?? '');
    if ($item === '' && $step === '') return 'General';
    return trim($item . ($step !== '' ? ' · ' . $step : ''));
}


// ---------------------------------------------------------------------------
// THE RUNNING TIMER
//
// David, 2026-10-08: "add a pomodoro or track time option at the end of each
// task so the user can log time automatically."
//
// A STOPWATCH UNDERNEATH, POMODORO CYCLES ON TOP (David, 2026-10-16: "let's
// create pomodoro cycles instead of just letting the time run"). The stopwatch
// is still the primitive: a focus block measures real minutes against a card,
// and stopping one early logs what it actually ran, never a rounded 25. What
// the cycle adds is the rhythm — a focus block that ends itself, a break that
// is never logged, and a long break after every fourth block. Migration 048.
//
// ⚠ NOTHING IS LOGGED THAT NOBODY WORKED. A focus block left running while its
// owner is away logs its 25 minutes and no more, and the next block waits for a
// click rather than starting itself into an empty chair.
//
// ⚠ EVERY FUNCTION HERE DEGRADES TO "NO TIMERS" RATHER THAN FAILING. Migration
// 043 may not have been applied, exactly as time_logs_available() guards the
// migration-022 feature above it. The screen then shows the Log box it always
// showed and no timer column, instead of a fatal on a page people use daily.

/** Is the running-timer table there? Migration 043. */
function timers_available(PDO $pdo): bool {
    return column_exists($pdo, 'time_timers', 'crew_id');
}

/** Are pomodoro cycles there? Migration 048. Without it Start is the old stopwatch. */
function pomodoro_available(PDO $pdo): bool {
    return column_exists($pdo, 'time_timers', 'phase');
}

/**
 * The cycle, in minutes. The classic pomodoro numbers, and the ones David
 * agreed to by not asking for others: kept in one place so changing them, or
 * making them a setting later, is one edit.
 */
function pomodoro_minutes(string $phase): int {
    switch ($phase) {
        case 'focus':       return 25;
        case 'short_break': return 5;
        case 'long_break':  return 15;
    }
    return 0;
}

/** Focus blocks before the long break. */
const POMODORO_ROUNDS = 4;

/** "Focus", "Short break", "Long break" — for the button and the messages. */
function pomodoro_phase_label(?string $phase): string {
    switch ($phase) {
        case 'focus':       return 'Focus';
        case 'short_break': return 'Short break';
        case 'long_break':  return 'Long break';
    }
    return 'Timer';
}

/**
 * The timer this person has running, or null.
 *
 * ⚠ THE ELAPSED TIME IS COMPUTED BY MYSQL, not by PHP. started_at is written
 * with the database's NOW(), so measuring it against PHP's time() would subtract
 * two different clocks — and on a shared host those drift by seconds to minutes.
 * The difference would be invisible on a long timer and absurd on a short one.
 *
 * A pomodoro row also carries phase_seconds (how long this phase is) and
 * remaining_seconds (never below zero). A break whose time is up stays here,
 * reading 0, until its owner starts the next focus block or ends the cycle.
 */
function running_timer(PDO $pdo, int $crewId): ?array {
    if (!timers_available($pdo) || $crewId <= 0) return null;
    $q = $pdo->prepare(
        'SELECT t.*, TIMESTAMPDIFF(SECOND, t.started_at, NOW()) AS elapsed_seconds,
                p.code AS project_code
           FROM time_timers t
           LEFT JOIN projects p ON p.id = t.project_id
          WHERE t.crew_id = ?'
    );
    $q->execute([$crewId]);
    $row = $q->fetch();
    if (!$row) return null;
    // Never negative, however the clocks behave. A timer reading "-3 m" is the
    // kind of nonsense that makes people stop trusting the whole screen.
    $row['elapsed_seconds'] = max(0, (int)$row['elapsed_seconds']);
    $row['phase'] = isset($row['phase']) && $row['phase'] !== '' ? (string)$row['phase'] : null;
    if ($row['phase'] !== null) {
        $row['phase_seconds']     = pomodoro_minutes($row['phase']) * 60;
        $row['remaining_seconds'] = max(0, $row['phase_seconds'] - $row['elapsed_seconds']);
    }
    return $row;
}

/**
 * Close a focus block whose 25 minutes are up: log them and begin the break.
 *
 * Called when My tasks loads and before any timer action, so a block that ran
 * out while the tab was closed, or the laptop asleep, is settled the first time
 * anybody looks — the browser is only the alarm clock, never the record.
 *
 * ⚠ EXACTLY THE BLOCK'S LENGTH IS LOGGED, however long ago it ended. Somebody
 * who walked away at minute 20 and came back two hours later gets 25 minutes,
 * not two hours and twenty: the cycle told them to stop at 25, and an overrun
 * nobody was there for is the generous, remembered number the timer exists to
 * replace.
 *
 * ⚠ THE BREAK STARTS WHEN THE FOCUS BLOCK ENDED, not when somebody next looked,
 * so a break that has also run out reads as over rather than starting afresh.
 *
 * ⚠ THE UPDATE GOES FIRST AND ONLY THE CALLER THAT WON IT LOGS. Two tabs
 * reloading at the same second would otherwise both see an expired block and
 * log it twice. The WHERE names the exact phase and start time this call read,
 * so the second UPDATE matches no row and that tab logs nothing.
 *
 * Returns a sentence when something was logged, '' when there was nothing to do.
 */
function pomodoro_settle(PDO $pdo, int $crewId, int $userId = 0): string {
    if (!pomodoro_available($pdo)) return '';
    $open = running_timer($pdo, $crewId);
    if (!$open || $open['phase'] !== 'focus' || $open['remaining_seconds'] > 0) return '';

    $round = max(1, (int)$open['focus_round']);
    $next  = $round >= POMODORO_ROUNDS ? 'long_break' : 'short_break';
    $focus = pomodoro_minutes('focus');

    // One transaction, so the phase only moves on if the minutes were actually
    // written. If log_time() refuses them, the block stays a finished focus
    // block, its owner sees why, and Stop or drop is still theirs to choose,
    // instead of 25 minutes quietly vanishing into a break.
    $pdo->beginTransaction();
    try {
        $u = $pdo->prepare(
            "UPDATE time_timers
                SET phase = ?, started_at = DATE_ADD(started_at, INTERVAL {$focus} MINUTE)
              WHERE crew_id = ? AND phase = 'focus' AND started_at = ?"
        );
        $u->execute([$next, $crewId, $open['started_at']]);
        if ($u->rowCount() !== 1) { $pdo->rollBack(); return ''; }

        $logged = log_time($pdo, [
            'project_id'  => (int)$open['project_id'],
            'progress_id' => $open['progress_id'] !== null ? (int)$open['progress_id'] : null,
            'ticket_id'   => $open['ticket_id'] !== null ? (int)$open['ticket_id'] : null,
            'crew_id'     => $crewId,
            'hours'       => $focus . 'm',
            'log_date'    => date('Y-m-d', strtotime($open['started_at'])),
            'entered_by'  => $userId ?: null,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return 'Focus ' . $round . ' of ' . POMODORO_ROUNDS . ' done. ' . $logged . ' '
         . pomodoro_phase_label($next) . ', ' . pomodoro_minutes($next) . ' minutes.';
}

/** "1:04:09", for the live readout. Hours only once there are some. */
function fmt_elapsed(int $seconds): string {
    $seconds = max(0, $seconds);
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return $h > 0
        ? sprintf('%d:%02d:%02d', $h, $m, $s)
        : sprintf('%d:%02d', $m, $s);
}

/**
 * Start timing one card or one tracked row.
 *
 * ⚠ STARTING A SECOND TIMER STOPS AND LOGS THE FIRST. crew_id is the primary
 * key of time_timers, so the schema allows exactly one per person — which is the
 * honest model, because nobody works on two things in the same minute and two
 * concurrent timers would bill the same hour to two projects. The alternative,
 * refusing the second start, makes people leave the first one running while they
 * move on, which is the single worst outcome: hours attributed to the wrong job.
 *
 * What the previous timer did is REPORTED in the returned sentence rather than
 * done quietly, because it wrote a row to the ledger.
 *
 * @throws RuntimeException when the target is not this person's work
 */
function start_timer(PDO $pdo, array $in): string {
    if (!timers_available($pdo)) {
        throw new RuntimeException('Timers need migration 043, which has not been applied yet.');
    }
    $crewId = (int)($in['crew_id'] ?? 0);
    if ($crewId <= 0) throw new RuntimeException('A timer has to belong to a person.');

    $progressId = !empty($in['progress_id']) ? (int)$in['progress_id'] : null;
    $ticketId   = !empty($in['ticket_id'])   ? (int)$in['ticket_id']   : null;
    $projectId  = (int)($in['project_id'] ?? 0);

    // Exactly one target, the same rule log_time() follows. MySQL 5.7 has no
    // CHECK constraint to enforce it, so it is enforced here, where the error
    // can say something useful.
    if (($progressId === null) === ($ticketId === null)) {
        throw new RuntimeException('A timer runs against one task or one card, not both and not neither.');
    }
    if ($projectId <= 0) {
        throw new RuntimeException('Hours are costed to a show, so a timer needs one.');
    }

    $userId = (int)($in['entered_by'] ?? 0);
    $pomodoro = pomodoro_available($pdo);
    // A focus block that has just run out is logged before anything else
    // happens, so pressing a button never decides what those minutes were.
    $said = $pomodoro ? pomodoro_settle($pdo, $crewId, $userId) : '';
    $said = $said !== '' ? $said . ' ' : '';
    $round = 1;
    $open = running_timer($pdo, $crewId);
    if ($open) {
        $same = (int)$open['progress_id'] === (int)$progressId
             && (int)$open['ticket_id'] === (int)$ticketId;
        // Already timing this very thing: say so and change nothing, rather than
        // restarting the clock and throwing away the minutes already counted.
        if ($same && $open['phase'] !== 'short_break' && $open['phase'] !== 'long_break') {
            return $said . 'That timer is already running, since '
                 . date('H:i', strtotime($open['started_at'])) . '.';
        }
        if ($same) {
            // On a break for this card: Start is "next focus block", whether the
            // break is over or being cut short. The round carries on, and comes
            // back to 1 after the long break.
            $round = $open['phase'] === 'long_break' ? 1 : (int)$open['focus_round'] + 1;
            $pdo->prepare('DELETE FROM time_timers WHERE crew_id = ?')->execute([$crewId]);
        } else {
            $said .= stop_timer($pdo, $crewId, $userId) . ' ';
        }
    }

    // REPLACE rather than INSERT: stop_timer() has just deleted the old row, but
    // two tabs pressing start at the same moment would otherwise collide on the
    // primary key and show somebody a duplicate-key error for pressing a button.
    if ($pomodoro) {
        $pdo->prepare(
            "REPLACE INTO time_timers (crew_id, project_id, progress_id, ticket_id,
                                       phase, focus_round, started_at)
             VALUES (?, ?, ?, ?, 'focus', ?, NOW())"
        )->execute([$crewId, $projectId, $progressId, $ticketId, $round]);
        return $said . 'Focus ' . $round . ' of ' . POMODORO_ROUNDS . ' started, '
             . pomodoro_minutes('focus') . ' minutes.';
    }
    $pdo->prepare(
        'REPLACE INTO time_timers (crew_id, project_id, progress_id, ticket_id, started_at)
         VALUES (?, ?, ?, ?, NOW())'
    )->execute([$crewId, $projectId, $progressId, $ticketId]);

    return $said . 'Timer started.';
}

/**
 * Stop the running timer and write what it measured into the ledger.
 *
 * Returns a sentence. Nothing is thrown for "no timer was running" — two tabs,
 * or a double click, and the second press should be a no-op rather than an error.
 *
 * ⚠ THE HOURS ARE LOGGED AGAINST THE DAY THE TIMER STARTED, not today. A timer
 * started at 23:40 and stopped at 00:10 is work done on the earlier evening, and
 * filing it under the new date would move it into the wrong week on every report
 * that groups by day.
 */
function stop_timer(PDO $pdo, int $crewId, int $userId = 0, string $notes = ''): string {
    // A focus block that ran out before Stop was pressed is logged as its full
    // 25 minutes by the settle, and what is left to stop is the break after it.
    $said = pomodoro_settle($pdo, $crewId, $userId);
    $said = $said !== '' ? $said . ' ' : '';
    $open = running_timer($pdo, $crewId);
    if (!$open) return $said . 'No timer was running.';

    $pdo->prepare('DELETE FROM time_timers WHERE crew_id = ?')->execute([$crewId]);

    // Breaks are never logged, and the focus block before this one already was.
    if ($open['phase'] === 'short_break' || $open['phase'] === 'long_break') {
        return $said . 'Cycle ended on a break. Every focus block in it is already logged.';
    }

    $seconds = (int)$open['elapsed_seconds'];
    // A focus block stopped early logs what it actually ran. It can never log
    // more than its length: past that, the settle above has already closed it.
    if ($open['phase'] === 'focus') $seconds = min($seconds, (int)$open['phase_seconds']);
    $minutes = (int)round($seconds / 60);

    // Under a minute is not work, it is a mis-click. Logging "0 h" would clutter
    // the ledger with entries that mean nothing and still have to be deleted by
    // hand.
    if ($minutes < 1) {
        return $said . 'That timer ran for ' . $seconds . ' seconds, so nothing was logged.';
    }

    // ⚠ A TIMER LEFT RUNNING IS REFUSED, NOT TRUNCATED. log_time() already caps
    // an entry at 24 hours, but hitting that cap here would mean silently
    // deciding that a timer somebody forgot on Friday represents a 24-hour day.
    // It does not. The start time is named so the real hours can be typed in.
    if ($minutes > 24 * 60) {
        return $said . 'That timer had been running since '
             . date('j M, H:i', strtotime($open['started_at']))
             . ' — almost certainly left on by mistake, so nothing was logged. '
             . 'Enter the hours by hand instead.';
    }

    // Handed over in minutes, which log_time() accepts as "90m", so the measured
    // figure is never rounded to the nearest half hour on its way in.
    return $said . log_time($pdo, [
        'project_id'  => (int)$open['project_id'],
        'progress_id' => $open['progress_id'] !== null ? (int)$open['progress_id'] : null,
        'ticket_id'   => $open['ticket_id'] !== null ? (int)$open['ticket_id'] : null,
        'crew_id'     => $crewId,
        'hours'       => $minutes . 'm',
        'log_date'    => date('Y-m-d', strtotime($open['started_at'])),
        'notes'       => $notes,
        'entered_by'  => $userId ?: null,
    ]);
}

/**
 * Throw the running timer away without logging it.
 *
 * Needed because the alternative is worse: somebody who started a timer on the
 * wrong card has to either log hours they did not work and then delete the entry,
 * or leave it running. Discarding writes nothing to the ledger, so there is
 * nothing to undo afterwards.
 */
function discard_timer(PDO $pdo, int $crewId): string {
    $open = running_timer($pdo, $crewId);
    if (!$open) return 'No timer was running.';
    $pdo->prepare('DELETE FROM time_timers WHERE crew_id = ?')->execute([$crewId]);
    if ($open['phase'] === 'short_break' || $open['phase'] === 'long_break') {
        return 'Cycle ended on a break. Every focus block in it is already logged.';
    }
    return ($open['phase'] === 'focus' ? 'Focus block' : 'Timer') . ' discarded after ' . fmt_elapsed((int)$open['elapsed_seconds'])
         . '. Nothing was logged.';
}
