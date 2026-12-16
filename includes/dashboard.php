<?php
// The numbers a dashboard is for.
//
// Everything else in this app answers "what is true". These answer "is that a
// problem" — which needs a comparison, and the comparisons are the whole value:
//
//   * what is finished, against what has to be
//   * when the plan lands, against when it is due
//   * what was finished per day, against what has to be finished per day
//
// The third is the one that needs history, which is why daily_snapshots had to
// start recording before this screen could be worth building.

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/pipeline.php';
require_once __DIR__ . '/quota.php';

/**
 * Per-step progress: how many items exist, how many are tracked, delivered,
 * approved and blocked, plus what the saved schedule says about the dates.
 *
 * "Applicable" is counted the same way project.php counts it — a whole-project
 * step is one deliverable, a type-scoped step counts only its own type. If the
 * two screens disagreed about the denominator, every percentage on this page
 * would be quietly wrong.
 */
/**
 * HOW MANY TASKS A STEP IS, given what the project contains.
 *
 * A whole-project step is one deliverable however big the show is; a step that
 * applies to shots is one task per shot; a type-scoped asset step counts only
 * its own type. Items somebody marked not-applicable leave the denominator, or
 * the step could never reach 100%.
 *
 * ONE IMPLEMENTATION, two callers: dashboard_steps() below, which does it for a
 * single project in full, and projects_overall_pct(), which does it for a whole
 * list at once. This is the denominator under every percentage in the app, and
 * two copies of it would drift the first time one was corrected.
 */
function step_applicable_count(array $step, int $shotCount, array $typeCounts, int $assetCount,
                               int $episodeCount = 1): int {
    if (($step['applies_to'] ?? '') === 'project') {
        $n = 1;
    } elseif (($step['applies_to'] ?? '') === 'episode') {
        // One task per episode (David, 2026-12-14), never per shot: an
        // episode's animatic is one piece of work however many shots it holds.
        // step_episode_units() gives the count; a show with none is one.
        $n = max(1, $episodeCount);
    } else {
        $n = 0;
        if (in_array($step['applies_to'] ?? '', ['shot', 'both'], true))  $n += $shotCount;
        if (in_array($step['applies_to'] ?? '', ['asset', 'both'], true)) {
            $type = (string)($step['applies_to_asset_type'] ?? '');
            $n += $type !== '' ? ($typeCounts[$type] ?? 0) : $assetCount;
        }
    }
    return max(0, $n - (int)($step['excluded'] ?? 0));
}

/**
 * The $episodeCount step_applicable_count() wants: the show's episodes for an
 * Episodes department, 1 otherwise. Asks the database only for an Episodes
 * department, and project_episodes() remembers the answer for the request.
 */
function step_episode_units(PDO $pdo, array $step, int $projectId): int {
    return ($step['applies_to'] ?? '') === 'episode' ? project_episode_count($pdo, $projectId) : 1;
}

/**
 * The SQL test for "this progress row is one the step still covers", over the
 * aliases pr (progress), ps (pipeline_steps) and a (assets, LEFT JOINed). Why it
 * exists is written in dashboard_steps() below. One copy, because the Budget
 * pool's status pie (2026-10-21) has to count exactly the rows the cards count.
 *
 * Every THEN is parenthesised. MySQL accepts a bare boolean expression there,
 * but AND/OR precedence inside a CASE arm is exactly the kind of thing that is
 * read wrong once and then quietly returns the wrong rows forever.
 */
function progress_in_scope_sql(): string {
    $typeOk = "(ps.applies_to_asset_type IS NULL OR ps.applies_to_asset_type = ''"
            . " OR a.asset_type = ps.applies_to_asset_type)";
    return "(pr.id IS NOT NULL AND (CASE ps.applies_to
                   WHEN 'project' THEN (pr.shot_id IS NULL AND pr.asset_id IS NULL)
                   WHEN 'episode' THEN (pr.shot_id IS NULL AND pr.asset_id IS NULL
                                        AND pr.item_key LIKE 'e%')
                   WHEN 'shot'    THEN (pr.shot_id IS NOT NULL)
                   WHEN 'asset'   THEN (pr.asset_id IS NOT NULL AND {$typeOk})
                   WHEN 'both'    THEN (pr.shot_id IS NOT NULL
                                        OR (pr.asset_id IS NOT NULL AND {$typeOk}))
                   ELSE 1
                 END))";
}

/**
 * The SQL test behind ONE of the Overview's three counts: 'tracked', 'delivered'
 * or 'approved', over the same aliases as progress_in_scope_sql().
 *
 * ⚠ ONE DEFINITION FOR THE NUMBER AND FOR THE LIST BEHIND IT (David, 2026-11-16,
 * circling Delivered and Approved: "when the cursor clicks those numbers we can
 * see the list of shots or assets that that number is counting"). The count in
 * dashboard_steps() and the list in step_progress_items() both build their WHERE
 * from here, so a list can never be one longer or shorter than the number that
 * was clicked. Anything not one of the three is treated as 'tracked'.
 */
function progress_measure_sql(string $which): string {
    $inScope = progress_in_scope_sql();
    if ($which === 'delivered') return "({$inScope} AND pr.is_delivered = 1)";
    if ($which === 'approved')  return "({$inScope} AND pr.is_approved = 1)";
    return $inScope;
}

/**
 * The shots, assets or whole-project deliverable behind one count in the
 * Overview's progress table: one row per progress row, with what it is, its
 * status on that step and who has it.
 *
 * Filtered by progress_measure_sql(), the same test dashboard_steps() sums, so
 * count($rows) is the number on the screen. Shots first in episode/shot order,
 * then assets by name. The co-assignees (progress_crew) come as one string, so
 * a task with two people still lists once.
 *
 * @return array[] keys: progress_id, step_id, item_key, item, kind
 *                 ('shot' | 'asset' | 'project'), status_name, status_color,
 *                 is_blocked, assignee, assignee_raw, others
 */
function step_progress_items(PDO $pdo, int $projectId, int $stepId, string $which): array {
    $stmt = $pdo->prepare(
        'SELECT pr.id AS progress_id, pr.step_id, pr.item_key, pr.shot_id, pr.asset_id,
                pr.assignee_raw,
                sh.episode, sh.shot_code, a.name AS asset_name,
                st.name AS status_name, st.color AS status_color, st.is_blocked,
                c.name AS assignee,
                (SELECT GROUP_CONCAT(c2.name ORDER BY c2.name SEPARATOR \', \')
                   FROM progress_crew pc JOIN crew c2 ON c2.id = pc.crew_id
                  WHERE pc.progress_id = pr.id
                    AND (pr.crew_id IS NULL OR pc.crew_id <> pr.crew_id)) AS others
           FROM pipeline_steps ps
           JOIN progress pr ON pr.step_id = ps.id
           LEFT JOIN statuses st ON st.id = pr.status_id
           LEFT JOIN assets   a  ON a.id = pr.asset_id
           LEFT JOIN shots    sh ON sh.id = pr.shot_id
           LEFT JOIN crew     c  ON c.id = pr.crew_id
          WHERE ps.id = ? AND ps.project_id = ?
            AND ' . progress_measure_sql($which) . '
          ORDER BY pr.shot_id IS NULL, sh.episode, sh.shot_code, a.name, pr.item_key'
    );
    $stmt->execute([$stepId, $projectId]);
    $out = [];
    foreach ($stmt as $r) {
        if ($r['shot_id'] !== null) {
            $kind = 'shot';
            $item = shot_label($r['episode'] ?? '', $r['shot_code'] ?? '');
        } elseif ($r['asset_id'] !== null) {
            $kind = 'asset';
            $item = (string)($r['asset_name'] ?? '');
        } elseif (is_episode_key((string)$r['item_key'])) {
            // One episode's deliverable (2026-12-14), named by its episode.
            $kind = 'episode';
            $item = episode_task_label((string)$r['item_key']);
        } else {
            $kind = 'project';
            $item = 'Whole project';
        }
        if ($item === '') $item = (string)$r['item_key'];
        $r['kind'] = $kind;
        $r['item'] = $item;
        $out[] = $r;
    }
    return $out;
}

function dashboard_steps(PDO $pdo, int $projectId, ?string $deliveryDate = null): array {
    $shotCount  = (int)$pdo->query("SELECT COUNT(*) FROM shots  WHERE project_id = $projectId")->fetchColumn();

    $typeCounts = [];
    $stmt = $pdo->prepare("SELECT COALESCE(asset_type,'') t, COUNT(*) n FROM assets WHERE project_id = ? GROUP BY asset_type");
    $stmt->execute([$projectId]);
    $assetCount = 0;
    foreach ($stmt as $r) { $typeCounts[$r['t']] = (int)$r['n']; $assetCount += (int)$r['n']; }

    // ⚠ ONLY ROWS THE STEP STILL COVERS. A step's progress rows OUTLIVE a change
    // to its scope: re-scoping "Color Script" from shots to the whole project
    // leaves its 21 shot rows in `progress` and adds one project row beside them.
    //
    // Counting all of them was a real bug, found by David on 2026-10-07. The
    // worst of it was the exclusion subtraction in step_applicable_count():
    // a whole-project step is 1 item, three of the leftover SHOT rows were marked
    // N/A, and 1 - 3 clamped to a target of ZERO. The card then read
    // "0.00 of 0.00" with a required pace of 0.00 and "100% under" — a step that
    // looked finished and weightless while 21 shots sat waiting on it. Lesson 11
    // again: not an empty screen, a confidently wrong one.
    //
    // So every aggregate below is filtered to the CURRENT scope. `pr.id IS NOT
    // NULL` leads each test because this is a LEFT JOIN: without it a step with
    // no progress at all matches the 'project' branch on two NULL ids and counts
    // itself one tracked row.
    $inScope = progress_in_scope_sql();

    $stmt = $pdo->prepare(
        'SELECT ps.*,
                COALESCE(SUM(' . progress_measure_sql('tracked') . '), 0)   AS tracked,
                COALESCE(SUM(' . progress_measure_sql('delivered') . '), 0) AS delivered,
                COALESCE(SUM(' . progress_measure_sql('approved') . '), 0)  AS approved,
                COALESCE(SUM(' . $inScope . ' AND st.is_blocked = 1), 0)   AS blocked,
                COALESCE(SUM(' . $inScope . ' AND st.is_excluded = 1), 0)  AS excluded,
                COUNT(pr.id) AS tracked_any
           FROM pipeline_steps ps
           LEFT JOIN progress pr ON pr.step_id = ps.id
           LEFT JOIN statuses st ON st.id = pr.status_id
           LEFT JOIN assets   a  ON a.id = pr.asset_id
          WHERE ps.project_id = ?
          GROUP BY ps.id
          ORDER BY ps.step_order, ps.id'
    );
    $stmt->execute([$projectId]);
    $steps = $stmt->fetchAll();

    $sched = $pdo->prepare(
        'SELECT MIN(start_date) s, MAX(end_date) e, COUNT(*) n FROM schedule WHERE step_id = ?'
    );

    // Footage, for steps measured in seconds. Computed live rather than read
    // from the snapshots so the figures are right on day one, before any
    // history exists — the snapshots are for the TREND, not for the total.
    $totalSeconds = (float)$pdo->query(
        "SELECT COALESCE(SUM(placeholder_seconds), 0) FROM shots WHERE project_id = $projectId"
    )->fetchColumn();
    $secApproved = $pdo->prepare(
        'SELECT COALESCE(SUM(sh.placeholder_seconds), 0) AS ap,
                COALESCE(SUM(CASE WHEN pr.is_delivered = 1 THEN sh.placeholder_seconds ELSE 0 END), 0) AS de
           FROM progress pr JOIN shots sh ON sh.id = pr.shot_id
          WHERE pr.step_id = ? AND pr.is_approved = 1'
    );
    $secDelivered = $pdo->prepare(
        'SELECT COALESCE(SUM(sh.placeholder_seconds), 0)
           FROM progress pr JOIN shots sh ON sh.id = pr.shot_id
          WHERE pr.step_id = ? AND pr.is_delivered = 1'
    );

    $out = [];
    foreach ($steps as $s) {
        $applicable = step_applicable_count($s, $shotCount, $typeCounts, $assetCount,
                                            step_episode_units($pdo, $s, $projectId));

        $sched->execute([(int)$s['id']]);
        $sp = $sched->fetch();
        $deadline = $s['deadline'] ?: $deliveryDate;
        $tracksSeconds = (int)$s['tracks_seconds'] === 1;
        // A step set to track seconds is only MEASURABLE in seconds once shots
        // carry durations. Without them every figure comes out 0:00.00 / 0:00.00
        // — a row of zeros that looks like no progress rather than like a
        // missing input. Fall back to counting items, and say so on the card.
        $secondsMissing = $tracksSeconds && $totalSeconds <= 0;
        if ($secondsMissing) $tracksSeconds = false;

        // A step measured in footage is measured in footage everywhere: its
        // total, its progress and its quota are all seconds, not item counts.
        if ($tracksSeconds) {
            $secApproved->execute([(int)$s['id']]);
            $secDelivered->execute([(int)$s['id']]);
            // ⚠ ONLY THE SHARE OF THE FOOTAGE THIS STEP COVERS. David, 2026-11-05: MSD's
            // FX card read 0:26.17 of 0:55.50 when FX is set to 30% of the show, "It's
            // supposed to be only 17 seconds". quota.php (step_units()) and the
            // scheduler have always multiplied by coverage_pct; this card took the whole
            // running time, so its total, its "to go" and the pace it demanded were all
            // inflated by the same factor. Same rule as quota.php now, not a second one.
            $coverage  = max(0.0, min(100.0, (float)($s['coverage_pct'] ?? 100))) / 100;
            $target    = $totalSeconds * $coverage;
            $approved  = (float)$secApproved->fetchColumn();
            $delivered = (float)$secDelivered->fetchColumn();
            $unit = 'sec';
        } else {
            $target    = (float)$applicable;
            $approved  = (float)min((int)$s['approved'], $applicable);
            $delivered = (float)min((int)$s['delivered'], $applicable);
            $unit = 'items';
        }
        $remaining = max(0.0, $target - $approved);

        $req    = step_required_pace($remaining, $deadline);
        $actual = step_actual_pace($pdo, (int)$s['id'], $tracksSeconds);
        $delta  = step_last_deltas($pdo, (int)$s['id'], $tracksSeconds);

        // The quota split across the people actually on the step — the number a
        // producer repeats in a stand-up. Headcount, not lanes: half a person is
        // a real answer here.
        $head = $s['planned_headcount'] !== null ? (float)$s['planned_headcount'] : null;
        $perArtist = ($req['pace'] !== null && !is_infinite($req['pace']) && $head > 0)
                   ? $req['pace'] / $head : null;

        $out[] = [
            'step'       => $s,
            'unit'       => $unit,
            'tracks_seconds' => $tracksSeconds,
            'seconds_missing' => $secondsMissing,
            'applicable' => $applicable,
            'tracked'    => (int)$s['tracked'],
            // Rows left behind by an earlier scope: tracked against this step but
            // not covered by it any more. Reported so a screen can say why its
            // item list is longer than its total, instead of looking broken.
            'stale_rows' => max(0, (int)$s['tracked_any'] - (int)$s['tracked']),
            'delivered'  => (int)$s['delivered'],
            'approved'   => (int)$s['approved'],
            'blocked'    => (int)$s['blocked'],
            'target'     => $target,
            'approved_v' => $approved,
            'delivered_v'=> $delivered,
            'remaining'  => $remaining,
            'pct'        => $target > 0 ? min(100, round($approved / $target * 100)) : null,
            'pct_delivered' => $target > 0 ? min(100, round($delivered / $target * 100)) : null,
            'required_pace' => $req['pace'],
            'days_left'  => $req['days'],
            'overdue'    => $req['overdue'],
            'actual_pace'=> $actual,
            'per_artist' => $perArtist,
            'headcount'  => $head,
            'status'     => pace_status($actual, $req['pace']),
            'delta'      => $delta,
            'sched_start'=> $sp['s'] ?: null,
            'sched_end'  => $sp['e'] ?: null,
            'sched_n'    => (int)$sp['n'],
            'deadline'   => $deadline,
            'late_days'  => ($deadline && $sp['e'] && $sp['e'] > $deadline)
                            ? working_days_after($deadline, $sp['e']) : 0,
        ];
    }
    return $out;
}

/** Format a value in a step's own unit. */
function fmt_unit(float $v, string $unit): string {
    return $unit === 'sec' ? fmt_secs($v) : fmt_rate($v);
}

/**
 * A COUNT in a step's own unit: how many are approved, how many in total, how
 * many to go. David's Wording review, 2026-12-07 (W12): "don't show decimals on
 * whole counts": "18 of 18, 0 to go", not "18/18, 0.00 to go". fmt_unit() goes
 * through fmt_rate(), which is right for a pace ("6.5/day") but printed a count
 * of 1 as "1.0" and 0 as "0.00". Seconds keep their running time ("0:41.79"),
 * and a count that really is fractional still shows its decimals.
 */
function fmt_count(float $v, string $unit): string {
    if ($unit === 'sec') return fmt_secs($v);
    if (abs($v - round($v)) < 0.0001) return number_format(round($v), 0);
    return fmt_rate($v);
}

/**
 * A required pace, or the plain truth when there isn't one.
 *
 * INF is printed as "overdue", never as a number: a pace of infinity is not a
 * target somebody should see on a screen and try to plan against.
 */
function pace_text($v, string $unit): string {
    if ($v === null) return '—';
    if (is_infinite($v)) return 'overdue';
    return fmt_unit((float)$v, $unit);
}

/**
 * The breakdown grid: groups down the side, steps across the top.
 *
 * TWO grids, not one. STFC could put episodes down the side because everything
 * it tracked was a shot. Here a step applies to shots or to assets, and a single
 * grid would have to leave most of itself blank — so shots group by episode and
 * assets group by type, each against only the steps that actually touch them.
 *
 * Returns a list of ['title', 'unit_label', 'steps', 'groups'].
 */
function dashboard_breakdown(PDO $pdo, int $projectId, array $steps, bool $episodic): array {
    $tables = [];

    // --- shots, by episode ---------------------------------------------------
    $shotSteps = array_values(array_filter($steps, function ($s) {
        return in_array($s['step']['applies_to'], ['shot', 'both'], true);
    }));
    if ($shotSteps) {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(NULLIF(episode, ''), 'No episode') AS grp,
                    COUNT(*) AS n, COALESCE(SUM(placeholder_seconds), 0) AS secs
               FROM shots WHERE project_id = ? GROUP BY grp ORDER BY grp"
        );
        $stmt->execute([$projectId]);
        $groups = [];
        foreach ($stmt as $r) {
            $groups[$r['grp']] = ['name' => $r['grp'], 'count' => (int)$r['n'],
                                  'secs' => (float)$r['secs'], 'cells' => []];
        }
        if ($groups) {
            $cell = $pdo->prepare(
                "SELECT COALESCE(NULLIF(sh.episode, ''), 'No episode') AS grp,
                        COALESCE(SUM(pr.is_approved), 0) AS ap,
                        COALESCE(SUM(CASE WHEN pr.is_approved = 1 THEN sh.placeholder_seconds ELSE 0 END), 0) AS ap_secs
                   FROM progress pr JOIN shots sh ON sh.id = pr.shot_id
                  WHERE pr.step_id = ? GROUP BY grp"
            );
            foreach ($shotSteps as $st) {
                $cell->execute([(int)$st['step']['id']]);
                foreach ($cell as $r) {
                    if (!isset($groups[$r['grp']])) continue;
                    $groups[$r['grp']]['cells'][(int)$st['step']['id']] =
                        $st['tracks_seconds'] ? (float)$r['ap_secs'] : (float)$r['ap'];
                }
            }
            // W14 (David, 2026-12-07): a show without episodes has one row, and
            // "No episode" read like something missing; it is the whole project.
            // With several episodes, a Total row under them. Only the label and
            // the sum: the 'No episode' grouping key above stays as it is.
            if (count($groups) === 1 && isset($groups['No episode'])) {
                $groups['No episode']['name'] = 'Whole project';
            } elseif (count($groups) > 1) {
                $sum = ['name' => 'Total', 'count' => 0, 'secs' => 0.0, 'cells' => [], 'is_total' => true];
                foreach ($groups as $g) {
                    $sum['count'] += $g['count'];
                    $sum['secs']  += $g['secs'];
                    foreach ($g['cells'] as $sid => $v) $sum['cells'][$sid] = ($sum['cells'][$sid] ?? 0) + $v;
                }
                $groups['__total'] = $sum;
            }
            $tables[] = ['title' => $episodic ? 'Shots by episode' : 'Shots',
                         'unit_label' => 'Shots', 'steps' => $shotSteps,
                         'groups' => array_values($groups), 'kind' => 'shot'];
        }
    }

    // --- assets, by type -----------------------------------------------------
    $assetSteps = array_values(array_filter($steps, function ($s) {
        return in_array($s['step']['applies_to'], ['asset', 'both'], true);
    }));
    if ($assetSteps) {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(NULLIF(asset_type, ''), 'No type') AS grp, COUNT(*) AS n
               FROM assets WHERE project_id = ? GROUP BY grp ORDER BY grp"
        );
        $stmt->execute([$projectId]);
        $groups = [];
        foreach ($stmt as $r) {
            $groups[$r['grp']] = ['name' => $r['grp'], 'count' => (int)$r['n'],
                                  'secs' => 0.0, 'cells' => []];
        }
        if ($groups) {
            $cell = $pdo->prepare(
                "SELECT COALESCE(NULLIF(a.asset_type, ''), 'No type') AS grp,
                        COALESCE(SUM(pr.is_approved), 0) AS ap
                   FROM progress pr JOIN assets a ON a.id = pr.asset_id
                  WHERE pr.step_id = ? GROUP BY grp"
            );
            foreach ($assetSteps as $st) {
                $cell->execute([(int)$st['step']['id']]);
                foreach ($cell as $r) {
                    if (!isset($groups[$r['grp']])) continue;
                    $groups[$r['grp']]['cells'][(int)$st['step']['id']] = (float)$r['ap'];
                }
            }
            $tables[] = ['title' => 'Assets by type', 'unit_label' => 'Assets',
                         'steps' => $assetSteps, 'groups' => array_values($groups),
                         'kind' => 'asset'];
        }
    }

    return $tables;
}

/**
 * How many of a group's items a step actually covers.
 *
 * A step scoped to "Character" covers none of the environments, so its cell in
 * the environment row is not 0-of-6 — it is not applicable at all, and colouring
 * it red would invent a problem.
 */
function breakdown_cell_total(array $st, array $group, string $kind): ?float {
    $step = $st['step'];
    if ($kind === 'asset') {
        $type = $step['applies_to_asset_type'] ?? '';
        if ($type !== '' && $type !== $group['name']) return null;
        return (float)$group['count'];
    }
    if ($st['tracks_seconds']) return (float)$group['secs'];
    return (float)$group['count'];
}

// fmt_secs() lived here until 2026-09-22 and now sits in functions.php, which
// every page loads: the shot breakdown's footage totals needed it, and pulling
// the whole dashboard into that screen to reach one formatter was the wrong way
// round. Callers are unchanged.

/**
 * The working day $n working days before $date (weekends and studio holidays
 * skipped). The window the "Actual pace" figures measure over.
 */
function working_days_back(string $date, int $n): string {
    $holidays = non_working_days();
    $d = new DateTime($date);
    $counted = 0;
    // Capped like next_working_day(): a calendar of nothing but holidays must not spin.
    for ($i = 0; $counted < $n && $i < 400; $i++) {
        $d->modify('-1 day');
        $day = $d->format('Y-m-d');
        if ((int)$d->format('N') < 6 && !isset($holidays[$day])) $counted++;
    }
    return $d->format('Y-m-d');
}

/**
 * What a step has actually been finishing per working day, from the snapshots.
 *
 * Reads the last five working days (David, 2026-12-07: "5 working days (past
 * week)") where possible and falls back to the whole recorded
 * history when there isn't that much yet. Returns null rather than 0 when there
 * is nothing to measure — zero means "nothing got done", which is a completely
 * different statement from "we don't know yet", and showing one as the other is
 * how a dashboard starts lying.
 */
function step_actual_pace(PDO $pdo, int $stepId, bool $tracksSeconds, int $windowWorkingDays = 5): ?float {
    $col = $tracksSeconds ? 'seconds_approved_cum' : 'items_approved_cum';
    try {
        $s = $pdo->prepare("SELECT snapshot_date, $col AS v FROM daily_snapshots
                             WHERE step_id = ? ORDER BY snapshot_date DESC LIMIT 1");
        $s->execute([$stepId]);
        $latest = $s->fetch();
        if (!$latest) return null;

        $s2 = $pdo->prepare("SELECT snapshot_date, $col AS v FROM daily_snapshots
                              WHERE step_id = ? AND snapshot_date <= ?
                              ORDER BY snapshot_date DESC LIMIT 1");
        $s2->execute([$stepId, working_days_back($latest['snapshot_date'], $windowWorkingDays)]);
        $prior = $s2->fetch();

        if (!$prior) {
            $s3 = $pdo->prepare("SELECT snapshot_date, $col AS v FROM daily_snapshots
                                  WHERE step_id = ? ORDER BY snapshot_date ASC LIMIT 1");
            $s3->execute([$stepId]);
            $prior = $s3->fetch();
        }
        if (!$prior || $prior['snapshot_date'] === $latest['snapshot_date']) return null;

        $wd = max(1, working_days_between($prior['snapshot_date'], $latest['snapshot_date']) - 1);
        return ((float)$latest['v'] - (float)$prior['v']) / $wd;
    } catch (PDOException $e) {
        return null;
    }
}

/** The change since the previous snapshot, for the "today" tiles. */
function step_last_deltas(PDO $pdo, int $stepId, bool $tracksSeconds): array {
    $a = $tracksSeconds ? 'seconds_approved_cum'  : 'items_approved_cum';
    $d = $tracksSeconds ? 'seconds_delivered_cum' : 'items_delivered_cum';
    $out = ['approved' => null, 'delivered' => null, 'date' => null];
    try {
        $s = $pdo->prepare("SELECT snapshot_date, $a AS ap, $d AS de FROM daily_snapshots
                             WHERE step_id = ? ORDER BY snapshot_date DESC LIMIT 2");
        $s->execute([$stepId]);
        $rows = $s->fetchAll();
    } catch (PDOException $e) { return $out; }

    if (!$rows) return $out;
    $out['date'] = $rows[0]['snapshot_date'];
    if (count($rows) < 2) return $out;
    $out['approved']  = max(0, (float)$rows[0]['ap'] - (float)$rows[1]['ap']);
    $out['delivered'] = max(0, (float)$rows[0]['de'] - (float)$rows[1]['de']);
    return $out;
}

/**
 * The quota, per step: what has to be finished each day from here to hit the
 * deadline, and what that means for each person on it.
 *
 * This is the reverse-quota maths the wizard shows before a project starts,
 * re-measured against what is actually left. INF when the deadline has passed
 * with work outstanding — which the screen must print as "overdue", never as a
 * very large number somebody might try to plan against.
 */
function step_required_pace(float $remaining, ?string $deadline, ?string $today = null): array {
    $today = $today ?: date('Y-m-d');
    if (!$deadline)          return ['pace' => null, 'days' => null, 'overdue' => false];
    if ($deadline < $today)  return ['pace' => $remaining > 0 ? INF : 0.0, 'days' => 0,
                                     'overdue' => $remaining > 0];
    $wd = working_days_between($today, $deadline);
    if ($wd <= 0)            return ['pace' => $remaining > 0 ? INF : 0.0, 'days' => 0,
                                     'overdue' => $remaining > 0];
    return ['pace' => $remaining / $wd, 'days' => $wd, 'overdue' => false];
}

/** ontrack / behind / critical, comparing what is happening to what is needed. */
function pace_status(?float $actual, $required): string {
    if ($actual === null || $required === null) return 'unknown';
    if (is_infinite($required)) return 'critical';
    if ($required <= 0) return 'ontrack';
    if ($actual >= $required) return 'ontrack';
    return $actual >= $required * 0.6 ? 'behind' : 'critical';
}

/**
 * The colour of a cell in the breakdown grid.
 *
 * Compares how much is done against how much SHOULD be done by now, judged on
 * elapsed time between the step's start and its deadline. A step that is 40%
 * done is fine in week one and critical in the last week, and a flat percentage
 * threshold cannot tell those apart.
 */
function cell_health(float $approved, float $total, ?string $start, ?string $deadline, ?string $today = null): string {
    if ($total <= 0 || !$deadline) return 'neutral';
    $today = $today ?: date('Y-m-d');
    $start = $start ?: $today;
    if ($start > $deadline) return 'neutral';

    $totalWd   = max(1, working_days_between($start, $deadline));
    $elapsedWd = min($totalWd, max(0, working_days_between($start, $today)));
    $expected  = $elapsedWd / $totalWd;
    if ($expected <= 0.01) return 'neutral';       // too early to judge

    $ratio = ($approved / $total) / $expected;
    if ($ratio >= 1.0) return 'green';
    return $ratio >= 0.6 ? 'amber' : 'red';
}

/**
 * The whole project as one figure.
 *
 * Counted in TASKS — one item passing through one step — because that is the
 * only unit every step shares. Seconds and item counts cannot be added
 * together, so a project total measured in either would be nonsense the moment
 * a show mixes them, which every show does.
 */
function dashboard_overall(array $steps, ?string $delivery, ?array $pace, ?string $today = null): array {
    $today = $today ?: date('Y-m-d');
    $applicable = 0; $approved = 0; $delivered = 0; $blocked = 0;
    foreach ($steps as $s) {
        $applicable += $s['applicable'];
        // Capped: a step can carry progress rows for items that have since been
        // removed, and an uncapped sum could show 103% complete.
        $approved   += min($s['approved'],  $s['applicable']);
        $delivered  += min($s['delivered'], $s['applicable']);
        $blocked    += $s['blocked'];
    }
    $remaining = max(0, $applicable - $approved);
    $req = step_required_pace((float)$remaining, $delivery, $today);
    $actual = $pace['actual_per_day'] ?? null;

    return [
        'applicable' => $applicable, 'approved' => $approved,
        'delivered' => $delivered, 'blocked' => $blocked, 'remaining' => $remaining,
        'pct'           => $applicable > 0 ? min(100, round($approved / $applicable * 100)) : null,
        'pct_delivered' => $applicable > 0 ? min(100, round($delivered / $applicable * 100)) : null,
        'required_pace' => $req['pace'], 'days_left' => $req['days'], 'overdue' => $req['overdue'],
        'actual_pace'   => $actual,
        'status'        => pace_status($actual, $req['pace']),
        'delta_approved'  => $pace['delta_approved']  ?? null,
        'delta_delivered' => $pace['delta_delivered'] ?? null,
        'last_reading'  => $pace['to'] ?? null,
        // The day the movement is counted from: the previous daily count.
        'prev_reading'  => $pace['prev'] ?? null,
        // For the wording only: "Due today" on the delivery day (W4).
        'delivery'      => $delivery, 'today' => $today,
    ];
}

/**
 * THE SAME HEADLINE PERCENTAGE, for a whole list of projects at once.
 *
 * David, 2026-09-02: a progress capsule on every row of the front door.
 *
 * WHY THIS EXISTS RATHER THAN A LOOP OVER dashboard_steps(). That function is
 * built for one project opened on purpose: per step it runs a schedule query, a
 * pace query and a deltas query, so a seventeen-step show costs upwards of
 * fifty round trips. Called once per row, the project list would run hundreds
 * of queries to print a dozen numbers. This runs THREE, whatever the list.
 *
 * WHY IT CANNOT DISAGREE WITH THE OVERVIEW. It does not re-implement the
 * arithmetic — it collects the same four columns set-wise, applies the shared
 * step_applicable_count() rule, and then hands the rows to dashboard_overall(),
 * which is the one place a project is turned into a percentage. The pieces this
 * cheap path does not gather (pace, deltas, the saved schedule) are exactly the
 * pieces dashboard_overall() does not read for `pct`; delivery is passed so the
 * rest of its answer stays honest if anything ever reads it.
 *
 * Returns [project_id => ['pct' => int|null, 'approved' => int, 'applicable' => int]].
 * A null pct means the project has nothing to count yet, which is a different
 * fact from 0% and has to stay different on the screen.
 */
function projects_overall_pct(PDO $pdo, array $projects): array {
    $ids = [];
    foreach ($projects as $p) $ids[] = (int)$p['id'];
    $ids = array_values(array_filter(array_unique($ids), fn($i) => $i > 0));
    if (!$ids) return [];

    // A list built from integers that were cast on the way in, so there is
    // nothing here for a placeholder to protect.
    $in = implode(',', $ids);

    // ---- what each project contains ---------------------------------------
    $shots = [];
    foreach ($pdo->query("SELECT project_id, COUNT(*) n FROM shots
                           WHERE project_id IN ($in) GROUP BY project_id") as $r) {
        $shots[(int)$r['project_id']] = (int)$r['n'];
    }

    // Per TYPE as well as in total: a step scoped to Characters counts only the
    // characters, and that distinction is the whole reason type-scoped steps
    // exist.
    $types = []; $assets = [];
    foreach ($pdo->query("SELECT project_id, COALESCE(asset_type,'') t, COUNT(*) n FROM assets
                           WHERE project_id IN ($in) GROUP BY project_id, asset_type") as $r) {
        $pid = (int)$r['project_id'];
        $types[$pid][(string)$r['t']] = (int)$r['n'];
        $assets[$pid] = ($assets[$pid] ?? 0) + (int)$r['n'];
    }

    // ---- every step of every project, with its counts ----------------------
    // The same joins dashboard_steps() makes, without the per-step follow-ups.
    // progress carries no project_id; it is reached through the step, which is
    // how the single-project version reaches it too.
    $rows = $pdo->query(
        "SELECT ps.project_id, ps.applies_to, ps.applies_to_asset_type,
                COALESCE(SUM(pr.is_delivered), 0) AS delivered,
                COALESCE(SUM(pr.is_approved), 0)  AS approved,
                COALESCE(SUM(st.is_blocked = 1), 0) AS blocked,
                COALESCE(SUM(st.is_excluded = 1), 0) AS excluded
           FROM pipeline_steps ps
           LEFT JOIN progress pr ON pr.step_id = ps.id
           LEFT JOIN statuses st ON st.id = pr.status_id
          WHERE ps.project_id IN ($in)
          GROUP BY ps.id"
    )->fetchAll();

    $byProject = [];
    foreach ($rows as $r) {
        $pid = (int)$r['project_id'];
        $byProject[$pid][] = [
            'applicable' => step_applicable_count(
                $r, $shots[$pid] ?? 0, $types[$pid] ?? [], $assets[$pid] ?? 0,
                step_episode_units($pdo, $r, $pid)),
            'approved'   => (int)$r['approved'],
            'delivered'  => (int)$r['delivered'],
            'blocked'    => (int)$r['blocked'],
        ];
    }

    $out = [];
    foreach ($projects as $p) {
        $pid = (int)$p['id'];
        $steps = $byProject[$pid] ?? [];
        if (!$steps) { $out[$pid] = ['pct' => null, 'approved' => 0, 'applicable' => 0]; continue; }
        $o = dashboard_overall($steps, $p['delivery_date'] ?: null, null);
        $out[$pid] = ['pct' => $o['pct'], 'approved' => $o['approved'],
                      'applicable' => $o['applicable']];
    }
    return $out;
}

/**
 * The overall-progress block, rendered from one place.
 *
 * Drawn on both the dashboard and the project overview. Written as a function
 * rather than copied because two copies of a block this arithmetic-heavy drift
 * the first time one of them is corrected — and a headline figure that differs
 * between two screens of the same project is worse than not showing it twice.
 */
function render_overall_progress(array $overall, bool $compact = false): void {
    ?>
    <section class="dash-primary">
      <div class="dash-primary-head">
        <div>
          <h3>Overall progress</h3>
          <?php // Wording review, David 2026-12-07 (W4): the count first, what it
                // counts in brackets, then the days in plain words: "Due today",
                // "1 working day left", "3 working days left". ?>
          <p class="muted small">
            <strong><?= (int)$overall['applicable'] ?></strong> tasks in total
            (every shot and asset, in every department).
            <?php if (($overall['delivery'] ?? null) && $overall['delivery'] === ($overall['today'] ?? null)): ?>
              <strong class="err">Due today.</strong>
            <?php elseif ($overall['days_left'] !== null): ?>
              <span class="<?= $overall['days_left'] <= 5 ? 'warn-text' : '' ?>">
                <?= (int)$overall['days_left'] ?> working day<?= (int)$overall['days_left'] === 1 ? '' : 's' ?> left</span>
            <?php elseif ($overall['overdue']): ?>
              <span class="warn-text">the delivery date has passed</span>
            <?php else: ?>
              <span class="muted">no delivery date set</span>
            <?php endif; ?>
          </p>
        </div>
        <div class="dash-big">
          <div class="big-pct"><?= $overall['pct'] === null ? '—' : $overall['pct'] . '%' ?></div>
          <div class="muted small">of tasks approved</div>
        </div>
      </div>

      <div class="stacked-progress">
        <span class="band-approved" style="width:<?= (float)($overall['pct'] ?? 0) ?>%"></span>
        <span class="band-delivered" style="left:<?= (float)($overall['pct'] ?? 0) ?>%;width:<?= max(0, (float)($overall['pct_delivered'] ?? 0) - (float)($overall['pct'] ?? 0)) ?>%"></span>
      </div>
      <div class="dash-legend">
        <span><i class="sw sw-approved"></i>Approved <?= (int)$overall['approved'] ?></span>
        <?php // W6 (David, 2026-12-07): "Delivered pending" and "Remaining" became
              // "Waiting for approval" and "Not delivered yet". The second one now
              // counts what has not been DELIVERED (total less delivered), so the
              // three numbers add up to the total and the label stays true; the
              // old "Remaining" also counted the work waiting for approval. ?>
        <span><i class="sw sw-delivered"></i>Waiting for approval <?= (int)max(0, $overall['delivered'] - $overall['approved']) ?></span>
        <span class="muted">Not delivered yet <?= (int)max(0, $overall['applicable'] - max($overall['delivered'], $overall['approved'])) ?></span>
        <?php if ($overall['blocked']): ?>
          <span class="warn-text"><?= (int)$overall['blocked'] ?> blocked</span>
        <?php endif; ?>
      </div>

      <?php // The overview shows the shape; the dashboard shows the arithmetic. ?>
      <?php if (!$compact): ?>
      <div class="kpi-grid">
        <?php
          // Today's movement, from the status-change log: a day runs midnight to
          // midnight Pacific (David, 2026-12-07; activity_movement() in
          // includes/activity.php), not from whenever somebody first opened Anima.
          // "Since last reading" before that dated from the Plaky days.
          // The old comparison of two daily counts stays as the fallback for a
          // database without the log (migration 021).
          $mt = $overall['moved_today'] ?? null;
          $mp = $overall['moved_prev']  ?? null;
          $pd = $overall['prev_day']    ?? null;
          $pdLabel = $pd ? date('D, M j', strtotime($pd)) : '';
          // W7 (David, 2026-12-07): "Newly approved" / "Newly delivered", with
          // the real window written out, "since Mon, Dec 7, 12:00 AM Pacific".
          $sinceLabel = 'since ' . date('D, M j', strtotime($overall['today'] ?? date('Y-m-d'))) . ', 12:00 AM Pacific';
        ?>
        <?php if ($mt !== null): ?>
        <div><div class="kpi-label">Newly approved</div>
          <div class="kpi-value ok">+<?= (int)$mt['approved'] ?></div>
          <div class="muted small"><?= e($sinceLabel) ?><?php if ($mp !== null): ?> · <?= e($pdLabel) ?>: +<?= (int)$mp['approved'] ?><?php endif; ?>
            <?php if ($mt['sent_back']): ?><br><span class="err"><?= (int)$mt['sent_back'] ?> sent back today</span><?php endif; ?></div></div>
        <div><div class="kpi-label">Newly delivered</div>
          <div class="kpi-value info">+<?= (int)$mt['delivered'] ?></div>
          <div class="muted small"><?= e($sinceLabel) ?><?php if ($mp !== null): ?> · <?= e($pdLabel) ?>: +<?= (int)$mp['delivered'] ?><?php endif; ?></div></div>
        <?php else: ?>
        <?php $since = $overall['prev_reading'] ? 'since ' . date('D, M j', strtotime($overall['prev_reading'])) : 'since the previous day'; ?>
        <div><div class="kpi-label">Newly approved</div>
          <div class="kpi-value ok"><?= $overall['delta_approved'] === null ? '—'
                : '+' . (int)$overall['delta_approved'] ?></div>
          <div class="muted small"><?= $overall['last_reading'] ? e($since) : 'not enough days counted yet' ?></div></div>
        <div><div class="kpi-label">Newly delivered</div>
          <div class="kpi-value info"><?= $overall['delta_delivered'] === null ? '—'
                : '+' . (int)$overall['delta_delivered'] ?></div>
          <div class="muted small"><?= $overall['last_reading'] ? e($since) : '' ?></div></div>
        <?php endif; ?>
        <div><div class="kpi-label">Pace needed to finish on time</div>
          <div class="kpi-value warn"><?= e(pace_text($overall['required_pace'], 'items')) ?>
            <span class="unit">tasks/day</span></div>
          <div class="muted small">across the whole team</div></div>
        <div><div class="kpi-label">Actual pace, last 5 working days</div>
          <div class="kpi-value status-<?= e($overall['status']) ?>">
            <?= $overall['actual_pace'] === null ? '—' : e(fmt_rate((float)$overall['actual_pace'])) ?>
            <span class="unit">tasks/day</span>
            <?php if ($overall['status'] === 'ontrack'): ?><span class="trend up">▲ on track</span>
            <?php elseif ($overall['status'] === 'behind'): ?><span class="trend down">▼ at risk</span>
            <?php elseif ($overall['status'] === 'critical'): ?><span class="trend down">▼ behind</span>
            <?php else: ?><span class="muted small">no history yet</span><?php endif; ?>
          </div></div>
      </div>
      <?php // The "Counted in tasks…" note under these cards is gone (David, 2026-11-16:
            // "let's delete this text"); the cards' own "tasks/day" units say it. ?>
      <?php endif; ?>
    </section>
    <?php
}

/**
 * Are we keeping up?
 *
 * Compares what has actually been approved per working day against what the
 * remaining work and the remaining days demand. This is the reverse-quota
 * number from the wizard, measured rather than planned — and it is the one
 * figure that says whether a plan is being met, as opposed to whether it was
 * ever achievable.
 *
 * Returns null when there is not enough history to say anything. Two data
 * points is not a rate, and a confident number drawn from one day would be
 * worse than none: people plan against it.
 */
function dashboard_pace(PDO $pdo, int $projectId, ?string $deliveryDate, ?string $today = null): ?array {
    $today = $today ?: date('Y-m-d');
    try {
        $stmt = $pdo->prepare(
            'SELECT snapshot_date,
                    SUM(items_approved_cum)  AS approved,
                    SUM(items_delivered_cum) AS delivered,
                    SUM(items_total) AS total
               FROM daily_snapshots WHERE project_id = ?
              GROUP BY snapshot_date ORDER BY snapshot_date'
        );
        $stmt->execute([$projectId]);
        $days = $stmt->fetchAll();
    } catch (PDOException $e) {
        return null;                       // migration 011 not applied
    }
    if (count($days) < 2) return null;

    $first = $days[0];
    $last  = $days[count($days) - 1];

    // ⚠ "ACTUAL PACE, LAST 5 WORKING DAYS" MEANS EXACTLY THAT. David, 2026-12-07:
    // "let's change to 5 working days (past week)"; it was 7 calendar days, which
    // the label could not honestly call working days. Before that:
    // "REAL PACE, LAST 7 DAYS" MEANS THE LAST 7 DAYS. Until 2026-12-07 this
    // measured from the show's FIRST count, so on MSD it averaged back to
    // mid-September under a label promising a week (found in David's Numbers
    // review). Same window as step_actual_pace(), which the Department cards and
    // pages use: the latest count against the last one at least 5 working days older,
    // falling back to the first count when the show is younger than that.
    $windowStart = working_days_back($last['snapshot_date'], 5);
    $from = $first;
    foreach ($days as $d) {
        if ($d['snapshot_date'] <= $windowStart) $from = $d; else break;
    }
    $span      = max(1, working_days_between($from['snapshot_date'], $last['snapshot_date']) - 1);
    $doneSoFar = (int)$last['approved'] - (int)$from['approved'];
    $actual    = $doneSoFar / $span;

    $remaining = max(0, (int)$last['total'] - (int)$last['approved']);
    $needed    = null;
    $daysLeft  = null;
    if ($deliveryDate && $deliveryDate >= $today) {
        $daysLeft = max(1, working_days_between($today, $deliveryDate));
        $needed   = $remaining / $daysLeft;
    }

    // Movement since the previous reading — the "what happened today" figures.
    $prev = $days[count($days) - 2];

    return [
        'from' => $first['snapshot_date'], 'to' => $last['snapshot_date'],
        'prev' => $prev['snapshot_date'],
        'delta_approved'  => max(0, (int)$last['approved']  - (int)$prev['approved']),
        'delta_delivered' => max(0, (int)$last['delivered'] - (int)$prev['delivered']),
        'span_days' => $span, 'done_in_span' => $doneSoFar,
        'actual_per_day' => $actual, 'needed_per_day' => $needed,
        'remaining' => $remaining, 'days_left' => $daysLeft,
        'points' => $days,
        // Deliberately conservative: below three readings this is arithmetic,
        // not a trend, and the screen says so rather than drawing a line.
        'confident' => count($days) >= 3,
    ];
}

/**
 * The SQL test for "still to do" in Who is carrying what, over the alias sc
 * (schedule): a scheduled task that is NOT FINISHED, whatever its dates. It
 * takes no parameter.
 *
 * ⚠ FINISHED IS THE STATUS, NOT THE CALENDAR (David, 2026-11-17, with Dan's list
 * showing eight tasks all marked Final: "why is still showing 8 tasks to go for
 * Dan when in the list they're all final?"). This used to be "the task's last
 * scheduled day is today or later", so approved work still counted until its
 * date went by, and work that ran late and was still open dropped OUT of the
 * count the day after its date. Now a task is done when its progress row on that
 * department is approved (`progress.is_approved`, set from the status's maps_to,
 * the same flag every approved count in Anima uses, never the word "Final",
 * which each show names its own way) or its status is excluded (N/A). Late and
 * still open = still to do. A task with no progress row yet is still to do.
 *
 * ⚠ ONE DEFINITION FOR THE NUMBER AND THE LIST (David, 2026-11-16: "if you click
 * the number you can see the list of those tasks missing"). dashboard_workload()
 * sums it and crew_workload_items() filters by it, so the list a click opens is
 * always as long as the number clicked.
 */
function workload_remaining_sql(): string {
    return '(NOT EXISTS (SELECT 1 FROM progress pd
                           LEFT JOIN statuses sd ON sd.id = pd.status_id
                          WHERE pd.step_id = sc.step_id AND pd.item_key = sc.item_key
                            AND (pd.is_approved = 1 OR COALESCE(sd.is_excluded, 0) = 1)))';
}

/** Who is carrying what: tasks, days and the next thing due, per crew slot. */
function dashboard_workload(PDO $pdo, int $projectId, ?string $today = null): array {
    $today = $today ?: date('Y-m-d');
    $stmt = $pdo->prepare(
        'SELECT c.id, c.name, c.is_placeholder,
                COUNT(sc.id) AS tasks,
                MIN(sc.start_date) AS first_start,
                MAX(sc.end_date)   AS last_end,
                COALESCE(SUM(' . workload_remaining_sql() . '), 0) AS remaining,
                -- W22 (David, 2026-12-07): Overdue = still open AND its last
                -- scheduled day is before today. Same open test as the column beside it.
                COALESCE(SUM(' . workload_remaining_sql() . ' AND sc.end_date < ?), 0) AS overdue
           FROM schedule sc
           JOIN crew c ON c.id = sc.crew_id
          WHERE sc.project_id = ?
          GROUP BY c.id, c.name, c.is_placeholder
          ORDER BY remaining DESC, c.name'
    );
    $stmt->execute([$today, $projectId]);
    return $stmt->fetchAll();
}

/**
 * The scheduled tasks behind one number in Who is carrying what: every task of
 * this person on this show ('tasks'), or only those still to do ('remaining',
 * workload_remaining_sql(), the test dashboard_workload() sums). Soonest due
 * first, so the list reads as what has to happen next.
 *
 * The status comes from the task's progress row (same department and item), and
 * the item from the schedule row's own shot or asset.
 *
 * @return array[] keys: step_id, item_key, item, kind ('shot'|'asset'|'project'),
 *                 step_name, step_color, start_date, end_date, status_name,
 *                 status_color, is_blocked
 */
function crew_workload_items(PDO $pdo, int $projectId, int $crewId, string $which, ?string $today = null): array {
    $today  = $today ?: date('Y-m-d');
    // 'done' and 'overdue' added with the Artist workload columns (W22, 2026-12-07):
    // each list is exactly the rows its number counts.
    $params = [$projectId, $crewId];
    if ($which === 'remaining')    $filter = ' AND ' . workload_remaining_sql();
    elseif ($which === 'done')     $filter = ' AND NOT ' . workload_remaining_sql();
    elseif ($which === 'overdue') { $filter = ' AND ' . workload_remaining_sql() . ' AND sc.end_date < ?'; $params[] = $today; }
    else                           $filter = '';
    $stmt = $pdo->prepare(
        'SELECT sc.step_id, sc.item_key, sc.shot_id, sc.asset_id, sc.start_date, sc.end_date,
                ps.name AS step_name, ps.color AS step_color,
                sh.episode, sh.shot_code, a.name AS asset_name,
                st.name AS status_name, st.color AS status_color, st.is_blocked
           FROM schedule sc
           JOIN pipeline_steps ps ON ps.id = sc.step_id
           LEFT JOIN shots    sh ON sh.id = sc.shot_id
           LEFT JOIN assets   a  ON a.id = sc.asset_id
           LEFT JOIN progress pr ON pr.step_id = sc.step_id AND pr.item_key = sc.item_key
           LEFT JOIN statuses st ON st.id = pr.status_id
          WHERE sc.project_id = ? AND sc.crew_id = ?' . $filter . '
          ORDER BY sc.end_date, ps.step_order, sh.episode, sh.shot_code, a.name'
    );
    $stmt->execute($params);
    $out = [];
    foreach ($stmt as $r) {
        if ($r['shot_id'] !== null) {
            $kind = 'shot';
            $item = shot_label($r['episode'] ?? '', $r['shot_code'] ?? '');
        } elseif ($r['asset_id'] !== null) {
            $kind = 'asset';
            $item = (string)($r['asset_name'] ?? '');
        } elseif (is_episode_key((string)$r['item_key'])) {
            // One episode's deliverable (2026-12-14), named by its episode.
            $kind = 'episode';
            $item = episode_task_label((string)$r['item_key']);
        } else {
            $kind = 'project';
            $item = 'Whole project';
        }
        if ($item === '') $item = (string)$r['item_key'];
        $r['kind'] = $kind;
        $r['item'] = $item;
        $out[] = $r;
    }
    return $out;
}

/**
 * A burn-up: approved over time against the total that has to be reached.
 *
 * Plain SVG, like the workflow diagram, no library. Returns '' when there is too
 * little history to draw anything honest.
 *
 * David, 2026-11-16: "let's make this graph wider and interactive with a dotted
 * horizontal line to mark the total amount of tasks".
 *
 * ⚠ WHAT THE OLD CEILING WAS. Until that day the dashed line at the top was the
 * largest SUM(items_total) any snapshot had recorded: every progress row on file,
 * including rows for items that have since been removed, excluded, or sit outside
 * a type-scoped department. On MSD that read 191 while Overall progress said 145
 * tasks, two "totals" on one screen. The line now takes $total from the caller,
 * which is dashboard_overall()'s `applicable`, the same 145 the headline uses.
 * The snapshot sum is only a fallback for a caller that passes nothing.
 *
 * LAYOUT. The chart fills the content width, which a server-drawn SVG can only
 * do by stretching (preserveAspectRatio="none"). Stretching is right for lines
 * and wrong for letters (see step_trend_svg() for the day that was learned), so
 * the lines are one stretched SVG and every label is HTML laid over it at a
 * percentage of the width: crisp at any size, phone included. The plot's
 * viewBox is 1000 wide and exactly as tall as the plot in pixels, so x/10 is a
 * percentage and y is a pixel in both layers.
 *
 * INTERACTIVE. The points ride along as JSON in data-chart; assets/chart-hover.js
 * draws the guide line, the dot and the tooltip, and handles the arrow keys.
 * Without JS the chart is still complete, and each dot keeps its <title>.
 *
 * @param array       $points  dashboard_pace()['points']: snapshot_date, approved, delivered, total
 * @param int|null    $total   tasks in the project, dashboard_overall()['applicable']
 */
function dashboard_burnup_svg(array $points, ?string $deliveryDate = null, ?int $total = null,
                              ?string $today = null, int $height = 240): string {
    if (count($points) < 2) return '';
    $today = $today ?: date('Y-m-d');

    if ($total === null || $total <= 0) {
        $total = 0;
        foreach ($points as $p) $total = max($total, (int)$p['total']);
    }
    $top = $total;
    foreach ($points as $p) $top = max($top, (int)$p['approved']);
    if ($top <= 0) return '';
    $max = $top * 1.1;          // air above the total line for its label

    $W = 1000;                                  // viewBox width, so x/10 = %
    $plotH = $height - 12 - 28;                 // matches .bu-area's top/bottom in CSS

    $first = $points[0]['snapshot_date'];
    $lastSnap = $points[count($points) - 1]['snapshot_date'];
    // The x axis runs to the delivery date when it is still ahead, so the gap
    // between the line and the total is visible rather than cropped out.
    $last = $deliveryDate && $deliveryDate > $lastSnap ? $deliveryDate : $lastSnap;
    $span = max(1, (int)(new DateTime($first))->diff(new DateTime($last))->format('%a'));

    $x = function (string $date) use ($first, $span, $W): float {
        $d = (int)(new DateTime($first))->diff(new DateTime($date))->format('%r%a');
        return $d / $span * $W;
    };
    $y = fn(float $v): float => $plotH - ($v / $max) * $plotH;
    $f = fn(float $v): string => sprintf('%.1f', $v);
    $pct = fn(float $xu): string => sprintf('%.2f%%', $xu / $W * 100);

    $svg = '<svg class="bu-plot" viewBox="0 0 ' . $W . ' ' . $plotH . '" preserveAspectRatio="none" '
         . 'xmlns="http://www.w3.org/2000/svg" aria-hidden="true">';
    $html = '';

    // Guides at a quarter, half and three quarters of the total: on this chart
    // a quarter of the show is a more useful reading than a round number.
    foreach ([0, .25, .5, .75] as $q) {
        $v = $total * $q;
        $svg .= '<line class="bu-grid" x1="0" x2="' . $W . '" y1="' . $f($y($v)) . '" y2="' . $f($y($v)) . '"/>';
        $html .= '<span class="bu-y" style="top:' . $f($y($v)) . 'px">' . (int)round($v) . '</span>';
    }

    // The total: every task in the project, dotted, labelled at the right.
    if ($total > 0) {
        $ty = $f($y($total));
        $svg .= '<line class="bu-total" x1="0" x2="' . $W . '" y1="' . $ty . '" y2="' . $ty . '"/>';
        $html .= '<span class="bu-y" style="top:' . $ty . 'px">' . $total . '</span>'
               . '<span class="bu-total-label" style="top:' . $ty . 'px">Total · '
               . $total . ' task' . ($total === 1 ? '' : 's') . '</span>';
    }

    // Delivery and today, as dotted verticals, when they fall inside the range.
    // Delivery labelled near the top, today at the bottom, so they never collide
    // when they are close.
    if ($deliveryDate && $deliveryDate >= $first && $deliveryDate <= $last) {
        $dx = $f($x($deliveryDate));
        $svg .= '<line class="bu-delivery" x1="' . $dx . '" x2="' . $dx . '" y1="0" y2="' . $plotH . '"/>';
        // Just under the total line: above it is where "Total · N tasks" sits,
        // and the two collided whenever delivery was near the right edge.
        $html .= '<span class="bu-vlabel bu-vlabel-top' . ($x($deliveryDate) > $W * .85 ? ' is-end' : '')
               . '" style="left:' . $pct($x($deliveryDate)) . ';top:' . $f($y($total) + 5) . 'px">Delivery</span>';
    }
    if ($today >= $first && $today <= $last) {
        $tx = $f($x($today));
        $svg .= '<line class="bu-today" x1="' . $tx . '" x2="' . $tx . '" y1="0" y2="' . $plotH . '"/>';
        $html .= '<span class="bu-vlabel bu-vlabel-bottom' . ($x($today) > $W * .85 ? ' is-end' : '')
               . '" style="left:' . $pct($x($today)) . '">Today</span>';
    }

    $d = '';
    $data = [];
    foreach ($points as $i => $p) {
        $px = $x($p['snapshot_date']);
        $ap = (int)$p['approved'];
        $d .= ($i ? ' L' : 'M') . $f($px) . ',' . $f($y($ap));

        $lines = [$ap . ' approved' . ($total > 0 ? ' · ' . min(100, (int)round($ap / $total * 100)) . '% of ' . $total : '')];
        if (isset($p['delivered'])) $lines[] = (int)$p['delivered'] . ' delivered';
        $data[] = [
            'x' => round($px / $W * 100, 3),
            'ys' => [round($y($ap), 1)],
            'title' => date('D j M Y', strtotime($p['snapshot_date'])),
            'lines' => $lines,
        ];
    }
    $svg .= '<path d="' . $d . '" class="bu-line" fill="none"/>';
    // Dots as near-zero-length round-capped paths, not circles: a circle in a
    // stretched SVG becomes an ellipse, a non-scaling stroke stays round.
    foreach ($points as $i => $p) {
        $px = $f($x($p['snapshot_date']));
        $py = $f($y((int)$p['approved']));
        $svg .= '<path class="bu-dot" d="M' . $px . ',' . $py . 'h0.01">'
              . '<title>' . e($p['snapshot_date'] . ': ' . $data[$i]['lines'][0]) . '</title></path>';
    }
    $svg .= '</svg>';

    // Date labels: first and last always, three between on a wide screen.
    $dates = [[$first, 'start', ''], [$last, 'end', '']];
    for ($k = 1; $k <= 3; $k++) {
        $dates[] = [date('Y-m-d', strtotime($first . ' +' . (int)round($span * $k / 4) . ' days')), 'middle', ' bu-x-mid'];
    }
    foreach ($dates as [$dt, $anchor, $cls]) {
        $html .= '<span class="bu-x bu-x-' . $anchor . $cls . '" style="left:' . $pct($x($dt)) . '">'
               . e(date('M j', strtotime($dt))) . '</span>';
    }

    $label = 'Approved tasks over time, ' . date('M j', strtotime($first)) . ' to ' . date('M j', strtotime($last))
           . ($total > 0 ? ', out of ' . $total . ' tasks' : '') . '. Use the arrow keys to step through the days.';

    return '<div class="burnup chart-hover" style="height:' . $height . 'px" tabindex="0" role="group"'
         . ' aria-label="' . e($label) . '" data-chart="' . e(json_encode($data)) . '">'
         . '<div class="bu-area ch-area">' . $svg . $html . '</div></div>';
}

/**
 * The trend chart: cumulative approved and delivered against the target.
 *
 * Ported in shape from STFC's step page, which drew it with a charting library.
 * This is hand-rolled SVG, matching workflow_diagram_svg() and grid_donut_svg()
 * — no external dependency has been added to this codebase yet, and three lines
 * on a grid do not justify the first one.
 *
 * The target is a flat dashed line rather than a sloped "burn-up ideal". A
 * sloped line implies work should accrue evenly from day one, which is not how
 * any step here behaves: nothing lands for weeks while a department ramps, then
 * a lot does. A flat ceiling says the only thing that is actually true — this is
 * how much there is, and here is how close you are.
 *
 * @param array $rows  oldest first: ['date' => 'Y-m-d', 'approved' => f, 'delivered' => f]
 */
function step_trend_svg(array $rows, float $target, ?string $deadline = null,
                        string $unitLabel = '', int $w = 900, int $h = 300): string {
    if (count($rows) < 2) return '';

    $padL = 54; $padR = 16; $padT = 14; $padB = 46;
    $plotW = $w - $padL - $padR;
    $plotH = $h - $padT - $padB;

    $max = $target;
    foreach ($rows as $r) {
        $max = max($max, (float)$r['approved'], (float)$r['delivered']);
    }
    if ($max <= 0) $max = 1.0;
    $max *= 1.05;   // a little air, so a line at the target isn't drawn on the frame

    $n = count($rows);
    $x = fn($i) => $padL + ($n === 1 ? 0 : ($i / ($n - 1)) * $plotW);
    $y = fn($v) => $padT + $plotH - (max(0.0, (float)$v) / $max) * $plotH;

    $path = function (string $key) use ($rows, $x, $y) {
        $d = '';
        foreach ($rows as $i => $r) {
            $d .= ($i === 0 ? 'M ' : ' L ') . sprintf('%.1f %.1f', $x($i), $y($r[$key]));
        }
        return $d;
    };

    // ⚠ TWO LAYERS, because one could not be both things it needed to be
    // (David, 2026-09-14: "the text in the graph seems to be stretched
    // horizontally").
    //
    // The PLOT has to fill whatever width the page gives it, and the only way an
    // SVG drawn server-side can do that without knowing the width is
    // preserveAspectRatio="none" - stretch the drawing horizontally to fit. That
    // is right for lines. It is wrong for letters: "Sep 15" was being stretched
    // to the same factor as the axis it labels, on a wide monitor more than
    // double, which is what the screenshot showed.
    //
    // So the plot keeps stretching, and every piece of TEXT moves into a second
    // SVG laid over it with no viewBox at all, where one unit is one pixel and
    // horizontal positions are written as percentages of the width. A label at
    // 50% lands exactly on the point at 50% of the stretched plot below it, and
    // its letters are drawn at their real size.
    //
    // Height is not a problem in either layer: the viewBox height and the
    // element height are the same number, so vertically the plot is never
    // scaled, and y is in pixels in both.
    $pct = fn(float $xu) => sprintf('%.3f%%', $xu / $w * 100);

    $plot = '<svg class="trend" viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" height="' . $h
          . '" preserveAspectRatio="none" role="img" aria-hidden="true">';
    $text = '<svg class="trend-text" width="100%" height="' . $h . '" role="img" '
          . 'aria-label="' . e('Cumulative ' . ($unitLabel !== '' ? $unitLabel : 'work')
                              . ', approved against delivered against the target') . '">';

    // Horizontal guides, labelled. Four is enough to read a value off without
    // turning the chart into graph paper.
    for ($g = 0; $g <= 4; $g++) {
        $val = $max * $g / 4;
        $gy  = $y($val);
        $plot .= '<line class="trend-grid" x1="' . $padL . '" y1="' . sprintf('%.1f', $gy)
               . '" x2="' . ($w - $padR) . '" y2="' . sprintf('%.1f', $gy) . '"></line>';
        $text .= '<text class="trend-axis" x="' . $pct($padL - 8) . '" y="' . sprintf('%.1f', $gy + 4)
               . '" text-anchor="end">' . e(fmt_num($val, $val >= 100 ? 0 : 1)) . '</text>';
    }

    // Target ceiling.
    $plot .= '<line class="trend-target" x1="' . $padL . '" y1="' . sprintf('%.1f', $y($target))
           . '" x2="' . ($w - $padR) . '" y2="' . sprintf('%.1f', $y($target)) . '"></line>';

    // Delivered under, approved over — approved is the number that matters, so it
    // is never the one hidden behind the other line.
    $plot .= '<path class="trend-delivered" d="' . $path('delivered') . '"></path>';
    $plot .= '<path class="trend-approved" d="' . $path('approved') . '"></path>';

    // Date labels: first, last, and a few between, so they never collide.
    //
    // The FIRST is anchored at its start and the LAST at its end. Centred on
    // the plot's edges, as they were, half of each label hung outside the chart
    // - which the stretching used to hide by happening to push them inward.
    $every = max(1, (int)ceil($n / 8));
    foreach ($rows as $i => $r) {
        if ($i !== 0 && $i !== $n - 1 && $i % $every !== 0) continue;
        $anchor = $i === 0 ? 'start' : ($i === $n - 1 ? 'end' : 'middle');
        $text .= '<text class="trend-axis" x="' . $pct($x($i)) . '" y="' . ($h - 26)
               . '" text-anchor="' . $anchor . '">' . e(date('M j', strtotime($r['date']))) . '</text>';
    }

    $text .= '<text class="trend-cap" x="' . $pct($padL) . '" y="' . ($h - 8) . '">'
           . e('Cumulative ' . ($unitLabel !== '' ? $unitLabel : 'work')
               . ' · approved vs delivered vs target'
               . ($deadline ? ' · deadline ' . $deadline : ''))
           . '</text>';

    $plot .= '</svg>';
    $text .= '</svg>';

    // Hover and keyboard read-out, the same assets/chart-hover.js the Dashboard's
    // "Approved over time" uses (2026-11-16), so the two charts behave alike.
    // Here the whole stack is the hover area: x is a share of the full width,
    // y is already pixels because the viewBox height is the element height.
    $data = [];
    foreach ($rows as $i => $r) {
        $ap = (float)$r['approved'];
        $data[] = [
            'x' => round($x($i) / $w * 100, 3),
            'ys' => [round($y($ap), 1), round($y($r['delivered']), 1)],
            'title' => date('D j M Y', strtotime($r['date'])),
            'lines' => [
                fmt_unit($ap, $unitLabel) . ' approved'
                    . ($target > 0 ? ' · ' . min(100, (int)round($ap / $target * 100)) . '% of target' : ''),
                fmt_unit((float)$r['delivered'], $unitLabel) . ' delivered',
            ],
        ];
    }
    return '<div class="trend-stack chart-hover" style="height:' . $h . 'px" tabindex="0" role="group"'
         . ' aria-label="' . e('Trend by day. Use the arrow keys to step through the days.') . '"'
         . ' data-chart="' . e(json_encode($data)) . '"><div class="ch-area ch-area-full">'
         . $plot . $text . '</div></div>';
}
