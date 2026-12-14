<?php
// Recording where each project stood, once a day.
//
// Everything else in this app answers "what is true now". A snapshot is the only
// thing that lets it answer "and is that better or worse than last week" — which
// is the question a dashboard exists for.
//
// It runs on page load rather than from a cron: nothing to configure in cPanel,
// and it starts working the moment the code is deployed. The trade-off is
// honest and worth stating — on a day nobody opens the app, no snapshot is
// taken. That gap is REPORTED rather than hidden (snapshot_gaps() below), so a
// hole in the history can never be mistaken for a flat week.

// No require of functions.php here, deliberately: this file is loaded FROM
// functions.php, and requiring it back would be circular. snapshot_gaps() uses
// working_days_list() from there, which is always loaded by the time anything
// calls it.

/**
 * Projects that still need today's snapshot.
 *
 * One query, and the reason migration 011 adds an index on snapshot_date: this
 * runs on every page view.
 *
 * Only 'active' and 'on_hold' projects. A project still in setup has nothing
 * meaningful to record, and a wrapped one has stopped moving — recording either
 * every day would bury the real shows in noise.
 *
 * ⚠ 'postmortem' (migration 044) IS DELIBERATELY NOT SNAPSHOTTED, decided
 * 2026-10-08. A snapshot answers "where did this show stand on this day" so a
 * chart can show the work advancing. A show in postmortem has, by definition,
 * finished its production work — it got there THROUGH 'wrapped' — so every
 * further snapshot would write the same numbers again and flatten the end of
 * the chart with a tail of identical days. The postmortem is a meeting, not
 * production, and nothing it produces is a step percentage.
 *
 * Nothing is lost by this: the snapshots taken while the show was active are
 * the history, and they stay. See snapshot_gaps(), which reports missing days
 * rather than inventing them.
 */

require_once __DIR__ . '/studio.php';        // the Studio is filtered out below

function projects_needing_snapshot(PDO $pdo, string $today): array {
    $stmt = $pdo->prepare(
        "SELECT p.id
           FROM projects p
           LEFT JOIN (
                SELECT project_id, MAX(snapshot_date) AS last_date
                  FROM daily_snapshots GROUP BY project_id
           ) d ON d.project_id = p.id
          WHERE p.status IN ('active', 'on_hold')
            AND (d.last_date IS NULL OR d.last_date < ?)"
        // ⚠ The Studio has no shots, assets or steps, so a nightly progress
        // snapshot of it would record 0 of 0 for ever. See includes/studio.php.
        . studio_exclude_sql($pdo, 'p')
    );
    $stmt->execute([$today]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Write one project's position for one day.
 *
 * A row is written for EVERY pipeline step, including steps with nothing
 * recorded against them yet — zeroes are data. Without them a chart would show
 * a line that simply begins partway through, which reads as "work started here"
 * rather than "nothing had been logged yet".
 *
 * Idempotent: running twice in a day overwrites rather than duplicating, so a
 * re-run after fixing an import corrects the day instead of doubling it.
 *
 * Returns how many step rows were written.
 */
function take_snapshot(PDO $pdo, int $projectId, ?string $today = null): int {
    $today = $today ?: date('Y-m-d');

    $stmt = $pdo->prepare('SELECT id FROM pipeline_steps WHERE project_id = ?');
    $stmt->execute([$projectId]);
    $stepIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$stepIds) return 0;

    // ⚠ COUNTED BY THE SAME RULE AS "OVERALL PROGRESS". David's Numbers review,
    // 2026-12-07: the chart and the headline disagreed even on a quiet day,
    // because this used to count EVERY progress row (rows a Department no longer
    // covers, assets of another type, more approvals than the Department has
    // tasks), while dashboard_steps() counts only the rows in scope
    // (progress_measure_sql()) and caps each Department at its task count
    // (step_applicable_count()). Both rules are read from includes/dashboard.php,
    // loaded here at call time: this file is itself loaded from functions.php,
    // which dashboard.php needs first. Counts already stored are left as they were.
    require_once __DIR__ . '/dashboard.php';

    $shotCount  = (int)$pdo->query("SELECT COUNT(*) FROM shots WHERE project_id = " . (int)$projectId)->fetchColumn();
    $typeCounts = [];
    $assetCount = 0;
    $tc = $pdo->prepare("SELECT COALESCE(asset_type,'') t, COUNT(*) n FROM assets WHERE project_id = ? GROUP BY asset_type");
    $tc->execute([$projectId]);
    foreach ($tc as $r) { $typeCounts[$r['t']] = (int)$r['n']; $assetCount += (int)$r['n']; }

    $inScope = progress_in_scope_sql();
    $del = progress_measure_sql('delivered');
    $app = progress_measure_sql('approved');
    $stmt = $pdo->prepare(
        "SELECT ps.*, ps.id AS step_id,
                COALESCE(SUM({$del}), 0) AS items_delivered,
                COALESCE(SUM({$app}), 0) AS items_approved,
                COALESCE(SUM({$del} AND pr.shot_id IS NOT NULL), 0) AS shots_delivered,
                COALESCE(SUM({$app} AND pr.shot_id IS NOT NULL), 0) AS shots_approved,
                COALESCE(SUM(CASE WHEN {$del} THEN COALESCE(sh.placeholder_seconds, 0) ELSE 0 END), 0) AS seconds_delivered,
                COALESCE(SUM(CASE WHEN {$app} THEN COALESCE(sh.placeholder_seconds, 0) ELSE 0 END), 0) AS seconds_approved,
                COALESCE(SUM({$inScope} AND st.is_blocked = 1), 0)  AS blocked_count,
                COALESCE(SUM({$inScope} AND st.is_excluded = 1), 0) AS excluded
           FROM pipeline_steps ps
           LEFT JOIN progress pr ON pr.step_id = ps.id
           LEFT JOIN shots    sh ON sh.id = pr.shot_id
           LEFT JOIN statuses st ON st.id = pr.status_id
           LEFT JOIN assets   a  ON a.id = pr.asset_id
          WHERE ps.project_id = ?
          GROUP BY ps.id"
    );
    $stmt->execute([$projectId]);
    $byStep = [];
    $applicable = [];
    foreach ($stmt as $r) {
        $id = (int)$r['step_id'];
        $byStep[$id] = $r;
        $applicable[$id] = step_applicable_count($r, $shotCount, $typeCounts, $assetCount,
                                                 step_episode_units($pdo, $r, $projectId));
    }

    // ⚠ A DAY'S COUNT IS WHERE THE SHOW STOOD AT MIDNIGHT PACIFIC, the moment
    // that day began. David, 2026-12-07: "the today should start at 12:01 am PST
    // not when the first person opens Anima". The count still RUNS on the first
    // page load of the day (no cron to configure), but anything already changed
    // since midnight is wound back out of it, from the status-change log, so it
    // no longer matters whether the first visit was at 7 am or 4 pm.
    snapshot_unwind_today($pdo, $projectId, $today, $byStep);

    // The cap, after the unwind: the same min(approved, tasks) dashboard_overall()
    // applies, so a Department can never add more approvals than it has tasks.
    foreach ($byStep as $id => $r) {
        $n = $applicable[$id] ?? 0;
        $byStep[$id]['items_total']     = $n;
        $byStep[$id]['items_approved']  = min((int)($r['items_approved']  ?? 0), $n);
        $byStep[$id]['items_delivered'] = min((int)($r['items_delivered'] ?? 0), $n);
    }

    $ins = $pdo->prepare(
        'INSERT INTO daily_snapshots
            (project_id, step_id, snapshot_date,
             items_delivered_cum, items_approved_cum, items_total, blocked_count,
             shots_delivered_cum, shots_approved_cum,
             seconds_delivered_cum, seconds_approved_cum)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            items_delivered_cum   = VALUES(items_delivered_cum),
            items_approved_cum    = VALUES(items_approved_cum),
            items_total           = VALUES(items_total),
            blocked_count         = VALUES(blocked_count),
            shots_delivered_cum   = VALUES(shots_delivered_cum),
            shots_approved_cum    = VALUES(shots_approved_cum),
            seconds_delivered_cum = VALUES(seconds_delivered_cum),
            seconds_approved_cum  = VALUES(seconds_approved_cum)'
    );

    $written = 0;
    foreach ($stepIds as $stepId) {
        $r = $byStep[(int)$stepId] ?? null;
        $ins->execute([
            $projectId, (int)$stepId, $today,
            (int)($r['items_delivered'] ?? 0), (int)($r['items_approved'] ?? 0),
            (int)($r['items_total'] ?? 0),     (int)($r['blocked_count'] ?? 0),
            (int)($r['shots_delivered'] ?? 0), (int)($r['shots_approved'] ?? 0),
            (float)($r['seconds_delivered'] ?? 0), (float)($r['seconds_approved'] ?? 0),
        ]);
        $written++;
    }
    return $written;
}

/**
 * Wind today's status changes back out of the current counts, leaving where each
 * Department stood at midnight. See take_snapshot().
 *
 * Per task, the status it started the day on (the first change's "was") is put
 * back in place of the one it is on now (the last change's "now"). Approved
 * counts as delivered too, as is_delivered does. Statuses are read in SQL rather
 * than through statuses_by_id(): this file is loaded from functions.php and must
 * not pull statuses.php in. Without the log (migration 021) it leaves the counts
 * as they are, which is how every count was taken before.
 */
function snapshot_unwind_today(PDO $pdo, int $projectId, string $today, array &$byStep): void {
    try {
        $stmt = $pdo->prepare(
            // Only tasks the count itself includes (progress_in_scope_sql(), the
            // same rule as take_snapshot()), so winding back never takes out a
            // change that was never counted in.
            "SELECT pl.step_id, pl.item_key, pl.shot_id,
                    COALESCE(so.maps_to, 'none') AS old_maps,
                    COALESCE(sn.maps_to, 'none') AS new_maps,
                    COALESCE(sh.placeholder_seconds, 0) AS secs
               FROM progress_log pl
               JOIN progress pr       ON pr.step_id = pl.step_id AND pr.item_key = pl.item_key
               JOIN pipeline_steps ps ON ps.id = pl.step_id
               LEFT JOIN assets   a  ON a.id = pr.asset_id
               LEFT JOIN statuses so ON so.id = pl.old_status_id
               LEFT JOIN statuses sn ON sn.id = pl.new_status_id
               LEFT JOIN shots    sh ON sh.id = pl.shot_id
              WHERE pl.project_id = ? AND pl.log_date = ?
                AND " . progress_in_scope_sql() . "
              ORDER BY pl.created_at, pl.id"
        );
        $stmt->execute([$projectId, $today]);
        $rows = $stmt->fetchAll();
    } catch (PDOException $e) {
        return;
    }
    $lvl = fn(string $m): int => $m === 'approved' ? 2 : ($m === 'delivered' ? 1 : 0);

    $first = []; $last = []; $meta = [];
    foreach ($rows as $r) {
        if ($r['step_id'] === null) continue;
        $k = (int)$r['step_id'] . '|' . $r['item_key'];
        if (!isset($first[$k])) {
            $first[$k] = $lvl($r['old_maps']);
            $meta[$k]  = [(int)$r['step_id'], $r['shot_id'] !== null, (float)$r['secs']];
        }
        $last[$k] = $lvl($r['new_maps']);
    }
    foreach ($first as $k => $from) {
        [$stepId, $isShot, $secs] = $meta[$k];
        $to = $last[$k];
        $dA = ($from === 2 ? 1 : 0) - ($to === 2 ? 1 : 0);
        $dD = ($from >= 1 ? 1 : 0) - ($to >= 1 ? 1 : 0);
        if (!$dA && !$dD) continue;
        $r = $byStep[$stepId] ?? [];
        $r['items_approved']  = max(0, (int)($r['items_approved']  ?? 0) + $dA);
        $r['items_delivered'] = max(0, (int)($r['items_delivered'] ?? 0) + $dD);
        if ($isShot) {
            $r['shots_approved']    = max(0, (int)($r['shots_approved']  ?? 0) + $dA);
            $r['shots_delivered']   = max(0, (int)($r['shots_delivered'] ?? 0) + $dD);
            $r['seconds_approved']  = max(0, (float)($r['seconds_approved']  ?? 0) + $dA * $secs);
            $r['seconds_delivered'] = max(0, (float)($r['seconds_delivered'] ?? 0) + $dD * $secs);
        }
        $byStep[$stepId] = $r;
    }
}

/**
 * Take any snapshots today still needs. Called once per request from
 * require_login(), on GET only.
 *
 * Never throws: a failure here must not stop somebody using the app. It does
 * NOT fail silently either — the reason is stashed for the caller to surface,
 * because a feature that switches itself off on a swallowed exception is
 * indistinguishable from one that was never built (START_HERE, lesson 11).
 *
 * Returns null when there was nothing to do or it worked, or a message when it
 * didn't.
 */
function maybe_take_snapshots(PDO $pdo, ?string $today = null): ?string {
    static $ran = false;
    if ($ran) return null;
    $ran = true;

    $today = $today ?: date('Y-m-d');
    try {
        foreach (projects_needing_snapshot($pdo, $today) as $projectId) {
            take_snapshot($pdo, (int)$projectId, $today);
        }
        return null;
    } catch (PDOException $e) {
        // Migration 011 pending is the ordinary case and not worth alarming
        // anyone about — the header already says there are updates waiting.
        if (stripos($e->getMessage(), 'daily_snapshots') !== false
            || stripos($e->getMessage(), 'Unknown column') !== false) {
            return null;
        }
        return 'The daily progress snapshot could not be recorded: ' . $e->getMessage();
    }
}

/**
 * Days between the first and last snapshot with nothing recorded.
 *
 * The cost of running this on page load rather than from a cron: a day when
 * nobody opened the app has no row. Left unsaid, a gap looks like a week where
 * nothing moved. Reported, it is just a gap.
 *
 * Weekends are excluded — nobody expects Saturday in the history.
 */
function snapshot_gaps(PDO $pdo, int $projectId, int $limit = 60): array {
    $stmt = $pdo->prepare(
        'SELECT DISTINCT snapshot_date FROM daily_snapshots
          WHERE project_id = ? ORDER BY snapshot_date'
    );
    $stmt->execute([$projectId]);
    $have = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
    if (count($have) < 2) return [];

    $dates = array_keys($have);
    $gaps = [];
    foreach (working_days_list($dates[0], end($dates)) as $day) {
        if (!isset($have[$day])) $gaps[] = $day;
        if (count($gaps) >= $limit) break;
    }
    return $gaps;
}

/** A project's recorded history, oldest first, for charting. */
function snapshot_history(PDO $pdo, int $projectId, ?int $stepId = null): array {
    $sql = 'SELECT ds.*, ps.name AS step_name, ps.color
              FROM daily_snapshots ds
              JOIN pipeline_steps ps ON ps.id = ds.step_id
             WHERE ds.project_id = ?';
    $args = [$projectId];
    if ($stepId !== null) { $sql .= ' AND ds.step_id = ?'; $args[] = $stepId; }
    $sql .= ' ORDER BY ds.snapshot_date, ps.step_order, ps.id';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}
