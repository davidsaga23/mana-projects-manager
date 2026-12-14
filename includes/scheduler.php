<?php
// The forward pass: turn a pipeline graph, a breakdown and a set of estimates
// into dated tasks.
//
// The reverse direction (work + deadline + headcount -> quota per artist per day)
// already lives in quota.php and is what the wizard's review screen shows. This
// is the other half: the same inputs, walked forward, producing actual dates.
//
// Four things it must never do, all of them lessons paid for on STFC:
//
//   * Never assume one thing at a time. Headcount is the size of a TEAM, not
//     "tasks in flight". Treating them as the same serialised 188 shots into
//     nine months. Where headcount is unknown, the number of parallel lanes is
//     derived from the deadline instead — never defaulted to 1.
//   * Never silently schedule past a deadline. Landing in February is a fact to
//     report, not a plan to draw quietly.
//   * Never invent per-item detail it doesn't have. A step covering "about 30%
//     of the show" is drawn as one band, not as 56 named shots picked at random.
//   * Never touch a hand-planned row. is_manual = 1 is somebody's decision.
//
// build_schedule() computes and returns; commit_schedule() writes. They are
// separate so the screen can show a full preview of what WOULD happen, which is
// the same dry-run-first convention the importer and the migration runner use.

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/calendar.php';
require_once __DIR__ . '/standards.php';   // effective_days_per_unit()
require_once __DIR__ . '/pipeline.php';
require_once __DIR__ . '/quota.php';
require_once __DIR__ . '/absences.php';   // person_unavailability()

/**
 * How a lane is named.
 *
 * Falls back to deriving a name from the step when no crew slot exists for that
 * lane yet. Once the setup has generated slots (includes/crew.php) the lane
 * carries a real crew row instead — a placeholder like "Animation 02" at first,
 * and the actual person's name the day that slot is filled, with no change here.
 */
function lane_label(string $stepName, int $lane, int $laneCount): string {
    if ($laneCount <= 1) return $stepName;
    return $stepName . ' ' . str_pad((string)$lane, 2, '0', STR_PAD_LEFT);
}

/**
 * Work out the whole schedule without writing anything.
 *
 * Returns:
 *   'tasks'    => the rows that would be written, in date order
 *   'steps'    => per-step summary: lanes, span, lateness, what was skipped
 *   'problems' => things that make the plan unworkable or unknowable
 *   'notes'    => assumptions it had to make, in plain language
 *   'kept'     => hand-planned rows left exactly as they are
 */
function build_schedule(PDO $pdo, array $project, ?string $today = null): array {
    $projectId = (int)$project['id'];
    $today     = $today ?: date('Y-m-d');
    $holidays  = non_working_days($pdo);

    $out = ['tasks' => [], 'steps' => [], 'problems' => [], 'notes' => [],
            'kept' => [], 'anchor' => null, 'end' => null];

    $steps = pipeline_steps($pdo, $projectId);
    if (!$steps) {
        $out['problems'][] = 'This project has no departments, so there is nothing to schedule.';
        return $out;
    }

    $depsMap = step_dependencies_map($pdo, $projectId);
    if (pipeline_has_cycle($depsMap)) {
        $out['problems'][] = 'The workflow has departments waiting for each other in a loop. ' .
                             'Fix it on the Workflow screen, nothing can be scheduled until then.';
        return $out;
    }

    // Work can't be done in the past, and a project that hasn't started yet
    // shouldn't be planned from today either.
    $anchor = $today;
    if (!empty($project['start_date']) && $project['start_date'] > $today) {
        $anchor = $project['start_date'];
    }
    $anchor = next_working_day($anchor, $holidays);
    $axis   = working_day_axis($anchor, $holidays);
    $out['anchor'] = $anchor;

    // The date every step falls back to when it has no deadline of its own.
    $projectDeadline = $project['delivery_date'] ?: null;

    $items      = scheduler_item_pool($pdo, $projectId);
    $progress   = scheduler_progress_map($pdo, $projectId);
    $manual     = scheduler_manual_rows($pdo, $projectId);
    $shotAssets = scheduler_shot_assets($pdo, $projectId);
    // Cells a producer has marked "nothing of this kind in this shot", and the
    // scope of every step, so a dependency on an asset step can be skipped for a
    // shot that needs none of its assets. See scheduler_item_earliest().
    $shotNa     = scheduler_shot_na($pdo, $projectId);
    $stepScope  = [];
    foreach ($steps as $s) {
        $stepScope[(int)$s['id']] = [
            'applies_to' => (string)$s['applies_to'],
            'type'       => (string)($s['applies_to_asset_type'] ?? ''),
        ];
    }
    // Who fills each lane. A placeholder slot ("Animation 02") counts as filled:
    // the whole point is being able to plan before anyone is hired.
    $laneCrew   = scheduler_lane_crew($pdo, $projectId);
    // When each of those people cannot work: their days off, and anything
    // outside their engagement on this show (includes/absences.php). A slot
    // nobody has dates for is simply absent from this map.
    $laneIds = [];
    foreach ($laneCrew as $slots) foreach ($slots as $slot) $laneIds[] = $slot['id'];
    $unavail = person_unavailability($pdo, $projectId, $laneIds);

    // Steps in dependency order. A step's level is one past everything it waits
    // for, so ordering by level is a valid topological order and the graph never
    // needs sorting twice.
    $levels = workflow_levels($steps, $depsMap);
    usort($steps, function ($a, $b) use ($levels) {
        $la = $levels[(int)$a['id']] ?? 0;
        $lb = $levels[(int)$b['id']] ?? 0;
        if ($la !== $lb) return $la <=> $lb;
        return ((int)$a['step_order'] <=> (int)$b['step_order']) ?: ((int)$a['id'] <=> (int)$b['id']);
    });

    $stepEnd  = [];   // step id => last working-day index anything in it finishes
    $itemEnd  = [];   // step id => [item_key => last working-day index]
    $estimates = project_estimates($pdo, $projectId);
    // Read once, not per step — and applied the same way step_quota() applies it,
    // so the dates below can never drift from the figures on the review screen.
    $retakePct = project_retake_pct($pdo, $projectId);
    if ($retakePct > 0) {
        $out['notes'][] = sprintf(
            'Every task is %s%% longer than its base estimate, for the retake allowance set on ' .
            'the Basics screen.', fmt_num($retakePct)
        );
    }

    foreach ($steps as $step) {
        $stepId  = (int)$step['id'];
        $summary = scheduler_schedule_step(
            $pdo, $project, $step, $axis, $anchor, $projectDeadline,
            $items, $progress, $manual, $shotAssets, $shotNa, $stepScope, $depsMap,
            $stepEnd, $itemEnd, $estimates, $laneCrew, $retakePct, $unavail
        );

        $out['steps'][$stepId] = $summary;
        foreach ($summary['tasks'] as $t) $out['tasks'][] = $t;
        foreach ($summary['kept']  as $k) $out['kept'][]  = $k;

        $itemEnd[$stepId] = $summary['item_end'];
        $stepEnd[$stepId] = $summary['end_index'];
    }

    if (!empty($axis['exhausted'])) {
        $out['problems'][] = 'The plan ran past the end of the calendar this tool will build ' .
                             '(about twelve years). That normally means a department has far more work ' .
                             'than one lane can absorb, check the headcount and days-per-item on ' .
                             'the Dates & headcount screen.';
    }

    // Order the whole thing by date so the preview reads as a timeline rather
    // than as pipeline order.
    usort($out['tasks'], function ($a, $b) {
        return [$a['start_date'], $a['end_date'], $a['step_id'], $a['sort']]
           <=> [$b['start_date'], $b['end_date'], $b['step_id'], $b['sort']];
    });

    $ends = array_column($out['tasks'], 'end_date');
    $out['end'] = $ends ? max($ends) : null;

    if ($out['end'] && $projectDeadline && $out['end'] > $projectDeadline) {
        $over = working_days_after($projectDeadline, $out['end']);
        $out['problems'][] = sprintf(
            'The plan finishes on %s, which is %d working day%s past the delivery date of %s.',
            $out['end'], $over, $over === 1 ? '' : 's', $projectDeadline
        );
    }
    if (!$projectDeadline) {
        $out['notes'][] = 'This project has no delivery date, so departments without a deadline of ' .
                          'their own were sized from their own workload rather than from a date.';
    }
    if (!$holidays) {
        $out['notes'][] = 'No non-working days are recorded, so every weekday counts as workable, ' .
                          'including public holidays.';
    }

    return $out;
}

/** Every shot and asset in the project, once, in a stable order. */
function scheduler_item_pool(PDO $pdo, int $projectId): array {
    $stmt = $pdo->prepare(
        'SELECT id, episode, shot_code, placeholder_seconds
           FROM shots WHERE project_id = ? ORDER BY episode, shot_code, id'
    );
    $stmt->execute([$projectId]);
    $shots = [];
    foreach ($stmt as $r) {
        $shots[] = [
            'kind' => 'shot', 'id' => (int)$r['id'],
            'key'  => 's' . (int)$r['id'],
            'name' => trim(($r['episode'] ? $r['episode'] . ' ' : '') . $r['shot_code']),
            'seconds' => (float)$r['placeholder_seconds'],
            'type' => null,
            // Which episode's task this shot waits on, when a department it
            // follows is done once per episode (2026-12-14). See rule 1b in
            // scheduler_item_earliest().
            'episode_key' => episode_item_key($projectId, (string)($r['episode'] ?? '')),
        ];
    }

    $stmt = $pdo->prepare(
        'SELECT id, name, asset_type FROM assets WHERE project_id = ? ORDER BY asset_type, name, id'
    );
    $stmt->execute([$projectId]);
    $assets = [];
    foreach ($stmt as $r) {
        $assets[] = [
            'kind' => 'asset', 'id' => (int)$r['id'],
            'key'  => 'a' . (int)$r['id'],
            'name' => $r['name'],
            'seconds' => 0.0,
            'type' => $r['asset_type'],
        ];
    }
    return ['shots' => $shots, 'assets' => $assets];
}

/**
 * What is already known about each (step, item): finished, not applicable, or
 * blocked. Keyed 'step_id|item_key'.
 *
 * is_excluded is the one that changes what gets scheduled at all — it is the
 * board's 'N/A', meaning this item does not pass through this step. Blocked work
 * IS scheduled: it still has to happen, and hiding it would make a plan look
 * achievable when it isn't. It is counted separately so it reads as the
 * escalation it is.
 */
function scheduler_progress_map(PDO $pdo, int $projectId): array {
    try {
        $stmt = $pdo->prepare(
            'SELECT pr.step_id, pr.item_key, pr.is_approved,
                    COALESCE(s.is_blocked, 0)  AS is_blocked,
                    COALESCE(s.is_excluded, 0) AS is_excluded
               FROM progress pr
               LEFT JOIN statuses s ON s.id = pr.status_id
              WHERE pr.project_id = ?'
        );
        $stmt->execute([$projectId]);
    } catch (PDOException $e) {
        // is_excluded arrives in migration 010. Without it, fall back to the
        // flags that do exist rather than failing to schedule at all.
        $stmt = $pdo->prepare(
            'SELECT pr.step_id, pr.item_key, pr.is_approved,
                    COALESCE(s.is_blocked, 0) AS is_blocked, 0 AS is_excluded
               FROM progress pr
               LEFT JOIN statuses s ON s.id = pr.status_id
              WHERE pr.project_id = ?'
        );
        $stmt->execute([$projectId]);
    }

    $map = [];
    foreach ($stmt as $r) {
        $map[$r['step_id'] . '|' . $r['item_key']] = [
            'approved' => (int)$r['is_approved'] === 1,
            'blocked'  => (int)$r['is_blocked'] === 1,
            'excluded' => (int)$r['is_excluded'] === 1,
        ];
    }
    return $map;
}

/** Hand-planned rows, which the pass reads but never rewrites. */
function scheduler_manual_rows(PDO $pdo, int $projectId): array {
    $stmt = $pdo->prepare(
        'SELECT * FROM schedule WHERE project_id = ? AND is_manual = 1'
    );
    $stmt->execute([$projectId]);
    $map = [];
    foreach ($stmt as $r) $map[$r['step_id'] . '|' . $r['item_key']] = $r;
    return $map;
}

/**
 * step_id => [lane_no => ['id' => crew id, 'name' => …, 'placeholder' => bool]].
 *
 * Read through a guard because crew_lanes arrives in migration 012: an install
 * that hasn't run it yet still schedules perfectly well, it just falls back to
 * derived lane names.
 */
function scheduler_lane_crew(PDO $pdo, int $projectId): array {
    try {
        $stmt = $pdo->prepare(
            'SELECT cl.step_id, cl.lane_no, c.id, c.name, c.is_placeholder
               FROM crew_lanes cl JOIN crew c ON c.id = cl.crew_id
              WHERE cl.project_id = ?'
        );
        $stmt->execute([$projectId]);
    } catch (PDOException $e) {
        return [];
    }
    $map = [];
    foreach ($stmt as $r) {
        $map[(int)$r['step_id']][(int)$r['lane_no']] = [
            'id'          => (int)$r['id'],
            'name'        => $r['name'],
            'placeholder' => (int)$r['is_placeholder'] === 1,
        ];
    }
    return $map;
}

/**
 * An asset type that is one spelling away from what this step is scoped to.
 *
 * Returns ['type' => …, 'count' => int] or null. Used only to explain a step
 * that matched nothing — the fix itself lives on the Assets screen, because
 * merging types is a decision, not something a scheduler should do behind
 * somebody's back.
 */
function scheduler_near_miss_type(PDO $pdo, int $projectId, array $step): ?array {
    $want = trim((string)($step['applies_to_asset_type'] ?? ''));
    if ($want === '' || !in_array($step['applies_to'], ['asset', 'both'], true)) return null;

    $norm = function (string $s): string {
        return preg_replace('/s$/', '', preg_replace('/\s+/', ' ', mb_strtolower(trim($s))));
    };
    $target = $norm($want);

    $stmt = $pdo->prepare(
        "SELECT asset_type, COUNT(*) AS n FROM assets
          WHERE project_id = ? AND asset_type IS NOT NULL AND asset_type <> ''
          GROUP BY asset_type"
    );
    $stmt->execute([$projectId]);
    foreach ($stmt as $r) {
        if ($r['asset_type'] !== $want && $norm($r['asset_type']) === $target) {
            return ['type' => $r['asset_type'], 'count' => (int)$r['n']];
        }
    }
    return null;
}

/**
 * shot id => [asset type => true], for the cells marked "nothing of this kind
 * in this shot" on the breakdown screen.
 *
 * Queried here rather than through includes/breakdown.php, exactly as
 * scheduler_shot_assets() reads shot_assets directly: the scheduler stays
 * self-contained and does not pull a screen's helper in behind it.
 *
 * Empty when migration 042 has not been applied, which lands the scheduler back
 * on its pre-042 behaviour rather than failing.
 */
function scheduler_shot_na(PDO $pdo, int $projectId): array {
    if (!column_exists($pdo, 'shot_type_na', 'shot_id')) return [];
    $stmt = $pdo->prepare(
        'SELECT n.shot_id, n.asset_type
           FROM shot_type_na n JOIN shots s ON s.id = n.shot_id
          WHERE s.project_id = ?'
    );
    $stmt->execute([$projectId]);
    $map = [];
    foreach ($stmt as $r) $map[(int)$r['shot_id']][(string)$r['asset_type']] = true;
    return $map;
}

/**
 * Does this shot's N/A list cover everything the dependency step produces?
 *
 * Only true when the step is scoped to ONE NAMED ASSET TYPE and the shot has
 * been marked as needing none of it.
 *
 * ⚠ A STEP WITH NO TYPE FILTER COVERS EVERY ASSET TYPE, so a single N/A mark
 * proves nothing about it: "no Character" says nothing about whether the shot
 * still waits for its Environment in a step that builds both. Answering true
 * there would start shots before the assets they genuinely need were finished,
 * which is the one direction this scheduler must never be wrong in — a plan
 * that is pessimistic is annoying, a plan that is optimistic is a missed
 * delivery.
 *
 * 'both' counts alongside 'asset': such a step usually matches the shot itself
 * under rule 1, and this is only reached when it did not.
 */
function scheduler_na_covers(?array $scope, array $na): bool {
    if (!$scope || !$na) return false;
    if (!in_array($scope['applies_to'], ['asset', 'both'], true)) return false;
    $type = trim((string)($scope['type'] ?? ''));
    if ($type === '') return false;
    return !empty($na[$type]);
}

/** shot id => [asset ids], for dependencies that cross from assets to shots. */
function scheduler_shot_assets(PDO $pdo, int $projectId): array {
    $stmt = $pdo->prepare(
        'SELECT sa.shot_id, sa.asset_id
           FROM shot_assets sa JOIN shots s ON s.id = sa.shot_id
          WHERE s.project_id = ?'
    );
    $stmt->execute([$projectId]);
    $map = [];
    foreach ($stmt as $r) $map[(int)$r['shot_id']][] = (int)$r['asset_id'];
    return $map;
}

/**
 * Schedule one step. Called in dependency order, so everything it waits for has
 * already been placed.
 */
function scheduler_schedule_step(
    PDO $pdo, array $project, array $step, array &$axis, string $anchor, ?string $projectDeadline,
    array $items, array $progress, array $manual, array $shotAssets,
    array $shotNa, array $stepScope, array $depsMap,
    array $stepEnd, array $itemEnd, array $estimates, array $laneCrew = [],
    float $retakePct = 0.0, array $unavail = []
): array {
    $stepId    = (int)$step['id'];
    $stepName  = $step['name'];
    $projectId = (int)$project['id'];
    // Dates run on the same number the budget and the quota do (2026-08-17).
    // Before this the scheduler used the typed estimate while the projection used
    // the ideal, so the calendar and the money described different plans.
    $dpu       = effective_days_per_unit($pdo, $projectId, $step);
    if ($dpu <= 0) $dpu = 1.0;
    // Retakes lengthen each item, so they scale days-per-item — NOT the item
    // count. Exactly what step_quota() does. Without this the schedule ran
    // shorter than the quota screen said it would, and two numbers derived from
    // the same inputs disagreeing is the failure this codebase keeps paying for
    // (STFC lesson 4: two layers each applying their own adjustment).
    $dpu *= retake_factor($retakePct);
    $coverage  = max(0.0, min(100.0, (float)($step['coverage_pct'] ?? 100))) / 100;

    $s = [
        'step' => $step, 'tasks' => [], 'kept' => [], 'item_end' => [],
        'mode' => 'items', 'lanes' => 1, 'lane_source' => '',
        'items_total' => 0, 'scheduled' => 0,
        'done' => 0, 'excluded' => 0, 'blocked' => 0, 'manual' => 0,
        // null, not 0: a step that placed nothing must impose no wait on what
        // follows it. Zero would read as "finished on day one" and push every
        // downstream item back a day for no reason.
        'start_date' => null, 'end_date' => null, 'end_index' => null,
        'deadline' => $step['deadline'] ?: $projectDeadline,
        'deadline_own' => !empty($step['deadline']),
        'late_days' => 0, 'notes' => [], 'work_days' => 0.0,
    ];

    // --- which items pass through this step ---------------------------------
    $pool = [];
    if ($step['applies_to'] === 'project') {
        $s['mode'] = 'project';
        $pool = [['kind' => 'project', 'id' => null, 'key' => 'p' . $projectId,
                  'name' => $stepName, 'seconds' => 0.0, 'type' => null]];
    } elseif ($step['applies_to'] === 'episode') {
        // One item per episode (David, 2026-12-14: "one animatic per episode"),
        // keyed as includes/episodes.php explains, in natural episode order.
        // Never per shot or per second: an episode's animatic is one job
        // however long the episode runs. Its own mode, so neither the
        // estimate band nor the coverage band below is drawn over it, the
        // same exemption a whole-project deliverable has.
        $s['mode'] = 'episode';
        foreach (project_episodes($pdo, $projectId) as $ep) {
            $pool[] = ['kind' => 'episode', 'id' => null, 'key' => $ep['key'],
                       'name' => $stepName . ' ' . episode_display($ep), 'seconds' => 0.0, 'type' => null];
        }
    } else {
        if (in_array($step['applies_to'], ['shot', 'both'], true)) {
            $pool = array_merge($pool, $items['shots']);
        }
        if (in_array($step['applies_to'], ['asset', 'both'], true)) {
            $type = $step['applies_to_asset_type'] ?? '';
            foreach ($items['assets'] as $a) {
                if ($type !== '' && $a['type'] !== $type) continue;
                $pool[] = $a;
            }
        }
    }
    $s['items_total'] = count($pool);

    // --- drop what shouldn't be planned -------------------------------------
    $todo = [];
    foreach ($pool as $item) {
        $p = $progress[$stepId . '|' . $item['key']] ?? null;
        if ($p && $p['excluded']) { $s['excluded']++; continue; }
        if ($p && $p['approved']) { $s['done']++;     continue; }
        if (isset($manual[$stepId . '|' . $item['key']])) {
            $row = $manual[$stepId . '|' . $item['key']];
            $s['manual']++;
            $s['kept'][] = ['step' => $stepName, 'item' => $item['name'],
                            'start_date' => $row['start_date'], 'end_date' => $row['end_date']];
            // A hand-planned row still gates what comes after it.
            $idx = axis_index($axis, $row['end_date']);
            if ($idx !== null) $s['item_end'][$item['key']] = $idx;
            continue;
        }
        $item['blocked'] = $p ? $p['blocked'] : false;
        if (!empty($item['blocked'])) $s['blocked']++;
        $todo[] = $item;
    }

    // --- nothing broken down yet? plan from the estimate ---------------------
    // A project in setup has a contracted runtime and no shot list — that is the
    // normal state at the point when planning matters most. step_work_units()
    // already knows how to fall back to project_settings.estimated_*, and says
    // so; a band built from it is the honest shape of that knowledge. It can
    // never be mistaken for a breakdown because it has no item names in it.
    //
    // The `!$items['shots'] && !$items['assets']` guard is load-bearing and was
    // missing. Without it, a step that merely matched NOTHING — scoped to an
    // asset type nothing is typed as, or to shots on a project that has none —
    // quietly fell back to the project-wide estimate and drew one plausible
    // band. On a project with a real breakdown that is a fabrication: it looks
    // like a scheduled step, it is the right shape and roughly the right length,
    // and it silently replaces the dozens of per-item bars that should be there.
    // The estimate is only ever a stand-in for a breakdown that does not exist
    // YET — never for one that exists and didn't match.
    $fromEstimate = false;
    if (!$todo && $s['items_total'] === 0 && !in_array($s['mode'], ['project', 'episode'], true)
        && !$items['shots'] && !$items['assets']) {
        $work = step_work_units($pdo, $projectId, $step, $estimates);
        if (!empty($work['estimated']) && $work['units'] > 0) {
            $fromEstimate = true;
            $s['mode'] = 'band';
            $s['estimated'] = true;
            $s['estimate_units'] = $work['units'];
            $s['estimate_label'] = $work['label'];
        }
    }

    if (!$todo && !$fromEstimate) {
        // Nothing left to plan is a fine outcome, not a failure — but the summary
        // has to say which of the reasons it was.
        if ($s['item_end']) $s['end_index'] = max($s['item_end']);
        if ($s['items_total'] === 0) {
            // A step scoped to "Environment" against assets typed "Environments"
            // matches nothing and vanishes from the plan without explanation.
            // That is the single most confusing way for tasks to go missing, so
            // it gets named rather than left as "nothing to place".
            $nearMiss = scheduler_near_miss_type($pdo, $projectId, $step);
            if ($nearMiss !== null) {
                $s['notes'][] = sprintf(
                    'Scoped to "%s", but nothing is typed that way, %d asset%s typed "%s". ' .
                    'Nothing is planned for this department until the two spellings are merged on ' .
                    'the Assets screen.',
                    $step['applies_to_asset_type'], $nearMiss['count'],
                    $nearMiss['count'] === 1 ? ' is' : 's are', $nearMiss['type']
                );
            } else {
                $s['notes'][] = 'No ' . applies_to_phrase($step['applies_to'], $step['applies_to_asset_type'] ?? null)
                              . ' exist yet and no estimate is set, so there is nothing to place.';
            }
        } elseif ($s['done'] === $s['items_total']) {
            $s['notes'][] = 'Everything here is already approved.';
        } elseif ($s['excluded'] === $s['items_total']) {
            $s['notes'][] = 'Every item here is marked as not applicable.';
        }
        return $s;
    }

    // --- one band, or one row per item? -------------------------------------
    // Coverage is an estimate made before anyone knows WHICH items are involved.
    // Once some are marked N/A that guess has been replaced by facts, and the
    // remaining list is the truth — the same rule that makes a real shot count
    // beat project_settings.estimated_shots.
    $useBand = $fromEstimate;
    if (!$fromEstimate && !in_array($s['mode'], ['project', 'episode'], true) && $coverage < 1.0) {
        if ($s['excluded'] > 0) {
            $s['notes'][] = sprintf(
                'Covers %s%% by estimate, but %d item%s already marked as not applicable, ' .
                'the real list is used and the percentage ignored.',
                fmt_num($coverage * 100), $s['excluded'], $s['excluded'] === 1 ? ' is' : 's are'
            );
        } else {
            $useBand = true;
            $s['mode'] = 'band';
        }
    }

    // --- how long each item takes -------------------------------------------
    // A step tracked in seconds measures footage, so a twelve-second shot is six
    // times the work of a two-second one. Everything else is one item, one job.
    $duration = function (array $item) use ($step, $dpu): float {
        if ($step['tracks_seconds'] && $item['kind'] === 'shot' && $item['seconds'] > 0) {
            return max(0.05, $item['seconds'] * $dpu);
        }
        return max(0.05, $dpu);
    };

    $totalWork = 0.0;
    if ($fromEstimate) {
        // step_work_units() has already applied coverage to the estimate, so
        // applying it again here would shrink the work twice.
        $totalWork = $s['estimate_units'] * $dpu;
    } else {
        foreach ($todo as $item) $totalWork += $duration($item);
        if ($useBand) $totalWork *= $coverage;
    }
    $s['work_days'] = $totalWork;

    // --- when can this step start? ------------------------------------------
    $earliestStep = 0;
    if (!empty($step['start_date'])) {
        $idx = axis_index($axis, $step['start_date']);
        if ($idx !== null) $earliestStep = $idx;
    }

    // --- how many lanes? -----------------------------------------------------
    [$lanes, $laneSource, $laneNotes] = scheduler_lane_count(
        $step, $totalWork, $earliestStep, $s['deadline'], $axis,
        $fromEstimate ? (int)ceil($s['estimate_units']) : count($todo), $anchor
    );
    $s['lanes'] = $lanes;
    $s['lane_source'] = $laneSource;
    foreach ($laneNotes as $n) $s['notes'][] = $n;

    // --- place the work ------------------------------------------------------
    // Each item's earliest start comes from its dependencies; then it takes the
    // lane that frees up soonest. Sorting by that earliest start first is what
    // stops one late-arriving item from pushing everything behind it.
    $entries = [];
    foreach ($todo as $i => $item) {
        $entries[] = [
            'item'     => $item,
            'earliest' => scheduler_item_earliest(
                $item, $step, $depsMap, $stepEnd, $itemEnd, $shotAssets,
                $shotNa, $stepScope, $earliestStep
            ),
            'order'    => $i,
        ];
    }
    usort($entries, function ($a, $b) {
        return [$a['earliest'], $a['order']] <=> [$b['earliest'], $b['order']];
    });

    if ($useBand) {
        // A band can be dragged like any other bar, and dragging one locks it.
        // The per-item path checks for that before generating; this one didn't,
        // so a locked band survived the delete AND got regenerated, colliding on
        // UNIQUE (step_id, item_key) and killing the whole run.
        //
        // Checked FIRST, before any of the work below, because a locked band
        // means the answer is already decided.
        if (isset($manual[$stepId . '|band'])) {
            $row = $manual[$stepId . '|band'];
            $s['manual']++;
            $s['scheduled'] = 0;
            $s['kept'][] = ['step' => $stepName, 'item' => $stepName . ' (whole department)',
                            'start_date' => $row['start_date'], 'end_date' => $row['end_date']];
            $s['start_date'] = $row['start_date'];
            $s['end_date']   = $row['end_date'];
            $idx = axis_index($axis, $row['end_date']);
            if ($idx !== null) $s['end_index'] = $idx;
            if ($s['deadline'] && $s['end_date'] > $s['deadline']) {
                $s['late_days'] = working_days_after($s['deadline'], $s['end_date']);
            }
            $s['notes'][] = 'This department is drawn as one band and that band has been placed by ' .
                            'hand, so the scheduler left it exactly where it is.';
            return $s;
        }

        // One bar for the whole step. Its length is the work spread across the
        // lanes, starting as soon as everything it waits for is done.
        $earliest = $entries
            ? min(array_column($entries, 'earliest'))
            : scheduler_item_earliest(
                ['kind' => 'band', 'id' => null, 'key' => 'band'],
                $step, $depsMap, $stepEnd, $itemEnd, $shotAssets,
                $shotNa, $stepScope, $earliestStep
              );
        $span  = $totalWork / max(1, $lanes);
        $scope = applies_to_phrase($step['applies_to'], $step['applies_to_asset_type'] ?? null);

        $label = $fromEstimate
            ? sprintf('%s, %s estimated %s', $stepName,
                      fmt_rate((float)$s['estimate_units']), $s['estimate_label'])
            : sprintf('%s, %s%% of %d %s', $stepName,
                      fmt_num($coverage * 100), count($todo), $scope);

        $task = scheduler_make_task(
            $axis, $projectId, $step, null, 'band', $label,
            $earliest, $span, 1, $lanes, false, 0, $laneCrew[$stepId] ?? []
        );
        if ($task) {
            $s['tasks'][] = $task;
            $s['scheduled'] = 1;
            $s['end_index'] = $task['end_index'];
        }
        $s['notes'][] = $fromEstimate
            ? 'Drawn as one band from the project estimate, because no ' . $scope .
              ' have been added yet. It becomes real per-item dates as soon as a breakdown exists.'
            : sprintf(
                'Drawn as one band: %s%% coverage says how MUCH of this department there is, not which %s. ' .
                'Mark the ones it doesn\'t touch as not applicable, or set coverage to 100%%, and this ' .
                'splits into real per-item dates.',
                fmt_num($coverage * 100),
                $step['applies_to'] === 'asset' ? 'assets' : 'shots'
              );
    } else {
        // Who cannot work when, per lane (lanes are 1-based in $laneCrew).
        $laneUnavail = [];
        for ($i = 0; $i < $lanes; $i++) {
            $cid = $laneCrew[$stepId][$i + 1]['id'] ?? null;
            $laneUnavail[$i] = $cid !== null ? ($unavail[$cid] ?? null) : null;
        }
        $pastEnd = [];   // lane => tasks that had to run past that person's last day

        $laneFree = array_fill(0, $lanes, 0.0);
        foreach ($entries as $n => $entry) {
            $item = $entry['item'];
            $len  = $duration($item);

            // The lane that FINISHES this item soonest. With nobody away that is
            // the lane that frees up soonest, as it always was; with somebody
            // away it is whoever can actually do it first, so an item never
            // waits for a person to come back while a colleague is free.
            $pick = scheduler_pick_lane($axis, $laneFree, $laneUnavail,
                                        (float)$entry['earliest'], (float)$earliestStep, $len, true);
            if ($pick === null) {
                // Everyone on the step has finished on the show by then. Plan it
                // on the lane that finishes first anyway and say so: dropping the
                // item would hide it.
                $pick = scheduler_pick_lane($axis, $laneFree, $laneUnavail,
                                            (float)$entry['earliest'], (float)$earliestStep, $len, false);
                if ($pick !== null) $pastEnd[$pick[0]] = ($pastEnd[$pick[0]] ?? 0) + 1;
            }
            if ($pick === null) break;   // ran off the end of the calendar
            [$lane, $start, $end] = $pick;

            $task = scheduler_make_task(
                $axis, $projectId, $step, $item, $item['key'], $item['name'],
                $start, $end - $start, $lane + 1, $lanes, !empty($item['blocked']), $n,
                $laneCrew[$stepId] ?? []
            );
            if ($task === null) break;   // ran off the end of the calendar

            $laneFree[$lane] = $end;
            $s['tasks'][] = $task;
            $s['item_end'][$item['key']] = $task['end_index'];
            $s['end_index'] = $s['end_index'] === null
                ? $task['end_index'] : max($s['end_index'], $task['end_index']);
        }
        $s['scheduled'] = count($s['tasks']);

        $around = [];
        foreach ($laneUnavail as $i => $u) {
            if ($u !== null) $around[] = $laneCrew[$stepId][$i + 1]['name'];
        }
        if ($around) {
            $s['notes'][] = 'Planned around the days off and show dates of ' . implode(', ', $around) .
                            ': their tasks skip the days they are away, and each item goes to ' .
                            'whoever on this department can finish it first.';
        }
        foreach ($pastEnd as $i => $count) {
            $s['notes'][] = sprintf(
                '%d task%s run%s past the last day on the show of %s (%s), because nobody else ' .
                'on this department was still on it. Extend their dates on their person page, or add someone.',
                $count, $count === 1 ? '' : 's', $count === 1 ? 's' : '',
                $laneCrew[$stepId][$i + 1]['name'], $laneUnavail[$i]['end'] ?? '?'
            );
        }
    }

    // --- did it land on time? ------------------------------------------------
    if ($s['tasks']) {
        $starts = array_column($s['tasks'], 'start_date');
        $ends   = array_column($s['tasks'], 'end_date');
        $s['start_date'] = min($starts);
        $s['end_date']   = max($ends);

        if ($s['deadline'] && $s['end_date'] > $s['deadline']) {
            $s['late_days'] = working_days_after($s['deadline'], $s['end_date']);
        }
    }
    if (!$s['deadline']) {
        $s['notes'][] = 'No deadline on this department and none on the project, so there is nothing ' .
                        'to check the finish date against.';
    }

    return $s;
}

/**
 * Which lane does an item soonest, and when, around the people's days off.
 *
 * Returns [lane index, start, end] on the fractional working-day axis, or null
 * when no lane can take it (everyone finished on the show, with $honourEnd, or
 * the calendar ran out). Ties go to the lane free earliest, then the lowest
 * number, which with nobody away is exactly the old "lane that frees up
 * soonest" rule, so a plan with no absences comes out unchanged.
 */
function scheduler_pick_lane(
    array &$axis, array $laneFree, array $laneUnavail, float $earliest, float $earliestStep,
    float $len, bool $honourEnd
): ?array {
    $best = null;
    foreach ($laneFree as $i => $free) {
        $from  = max($free, $earliest, $earliestStep);
        $place = scheduler_place_in_lane($axis, $laneUnavail[$i] ?? null, $from, $len, $honourEnd);
        if ($place === null) continue;
        $key = [$place[1], $free, $i];
        if ($best === null || $key < $best['key']) {
            $best = ['key' => $key, 'pick' => [$i, $place[0], $place[1]]];
        }
    }
    return $best['pick'] ?? null;
}

/**
 * Lay $len days of work from $start on one person's lane, skipping the days
 * they cannot work. Returns [start, end] on the axis, where end - start is the
 * span on the CALENDAR (the skipped days included), or null.
 *
 * Fractional like the rest of the axis: half a day on the Friday before a week
 * away finishes on the Friday; a day and a half finishes on the Monday back. A
 * start inside an absence slides to the first day back. The days come from the
 * axis, so weekends and studio holidays are already gone from it.
 */
function scheduler_place_in_lane(array &$axis, ?array $u, float $start, float $len, bool $honourEnd): ?array {
    if ($u === null) return [$start, $start + $len];

    // 'ok', 'skip' (cannot work that day) or 'stop' (past their last day on the
    // show, or past the end of the calendar).
    $state = function (int $idx) use (&$axis, $u, $honourEnd): string {
        $date = axis_date($axis, $idx);
        if ($date === null) return 'stop';
        if ($u['start'] !== null && $date < $u['start']) return 'skip';
        if ($u['end'] !== null && $date > $u['end'] && $honourEnd) return 'stop';
        return isset($u['days'][$date]) ? 'skip' : 'ok';
    };

    $pos   = $start;
    $begun = null;
    $left  = $len;
    // The calendar's own cap ends this through 'stop'; the guard is for safety.
    for ($guard = 0; $guard < 20000; $guard++) {
        $day = (int)floor($pos);
        $st  = $state($day);
        if ($st === 'stop') return null;
        if ($st === 'skip') { $pos = $day + 1; continue; }
        if ($begun === null) $begun = $pos;
        $take  = min($left, $day + 1 - $pos);
        $pos  += $take;
        $left -= $take;
        if ($left <= 1e-9) return [$begun, $pos];
    }
    return null;
}

/**
 * How many lanes run side by side.
 *
 * Headcount is used AS PLANNED when it is set, even when it isn't enough. The
 * alternative — quietly adding lanes until the date is met — draws a schedule
 * for a team that doesn't exist, and hides the one fact the producer needs.
 * Falling short shows up as a late finish and is reported as such.
 *
 * With no headcount, the number is derived from the deadline. It is NEVER
 * defaulted to 1: that assumption is what turned a three-week schedule into nine
 * months on STFC.
 */
function scheduler_lane_count(
    array $step, float $totalWork, int $earliestStep, ?string $deadline,
    array &$axis, int $itemCount, string $anchor
): array {
    $notes = [];
    $planned = $step['planned_headcount'] !== null ? (float)$step['planned_headcount'] : null;

    if ($planned !== null && $planned > 0) {
        $lanes = max(1, (int)ceil($planned));
        if (abs($lanes - $planned) > 0.001) {
            $notes[] = sprintf(
                '%s people planned, drawn as %d lanes, a part-time person still occupies a lane, ' .
                'they just fill it more slowly.',
                fmt_num($planned), $lanes
            );
        }
        return [$lanes, 'planned', $notes];
    }

    // More lanes than there are items is meaningless, and it is also the guard
    // that stops an impossible date asking for four thousand compositors.
    $cap = max(1, $itemCount);

    if ($deadline && $deadline >= $anchor) {
        $endIdx = axis_index($axis, $deadline);
        if ($endIdx !== null) {
            $available = max(1, $endIdx - $earliestStep + 1);
            $lanes = max(1, (int)ceil($totalWork / $available));
            if ($lanes > $cap) {
                $notes[] = sprintf(
                    'Hitting %s would take more than %d people working in parallel, which is more ' .
                    'than there are items to work on. Capped at %d, the finish date below is the ' .
                    'earliest this department can manage, not the deadline.',
                    $deadline, $cap, $cap
                );
                return [$cap, 'capped', $notes];
            }
            $notes[] = sprintf(
                'No headcount set, so %d %s assumed, the number needed to finish %s days of work ' .
                'in the %d working day%s before %s.',
                $lanes, $lanes === 1 ? 'person is' : 'people are',
                fmt_rate($totalWork), $available, $available === 1 ? '' : 's', $deadline
            );
            return [$lanes, 'deadline', $notes];
        }
    }

    if ($deadline && $deadline < $anchor) {
        $notes[] = 'The deadline (' . $deadline . ') has already passed, so it can\'t say how many ' .
                   'people are needed. One person is assumed, set a headcount to get real dates.';
        return [1, 'fallback', $notes];
    }

    $notes[] = 'No headcount and no deadline, so one person is assumed. That is almost ' .
               'certainly wrong, set either on the Dates & headcount screen.';
    return [1, 'fallback', $notes];
}

/**
 * The earliest working-day index an item can start: the day after everything it
 * waits for has finished.
 *
 * Dependencies are resolved as specifically as the data allows:
 *   1. the same item in the step it waits for — a shot's comp waits for that
 *      shot's lighting, not for all lighting;
 *  1b. for a shot waiting on a department done once per episode, ITS episode's
 *      task — EP02's layout waits for EP02's animatic, not for EP09's
 *      (David, 2026-12-14);
 *   2. failing that, for a shot waiting on an asset step, the assets that shot
 *      actually uses — assembly waits for ITS characters to be rigged;
 *  2b. failing that, NOTHING, if the shot has been marked as needing none of
 *      what that step makes — a shot with no characters in it does not wait for
 *      the character step at all;
 *   3. failing that, the whole step — which is right for a band, for a
 *      whole-project deliverable, and whenever nothing finer is known.
 */
function scheduler_item_earliest(
    array $item, array $step, array $depsMap, array $stepEnd, array $itemEnd,
    array $shotAssets, array $shotNa, array $stepScope, int $earliestStep
): float {
    $earliest = (float)$earliestStep;

    foreach ($depsMap[(int)$step['id']] ?? [] as $depId) {
        $depId = (int)$depId;
        $end = null;

        if (isset($itemEnd[$depId][$item['key']])) {
            $end = $itemEnd[$depId][$item['key']];                       // 1
        } elseif ($item['kind'] === 'shot' && isset($item['episode_key'])
                  && isset($itemEnd[$depId][$item['episode_key']])) {
            $end = $itemEnd[$depId][$item['episode_key']];               // 1b
        } elseif ($item['kind'] === 'shot' && !empty($shotAssets[$item['id']])) {
            foreach ($shotAssets[$item['id']] as $assetId) {             // 2
                $k = 'a' . $assetId;
                if (isset($itemEnd[$depId][$k])) {
                    $end = $end === null ? $itemEnd[$depId][$k] : max($end, $itemEnd[$depId][$k]);
                }
            }
        }
        // ⚠ 2b. NOTHING OF THAT KIND IN THIS SHOT, so there is nothing to wait
        // for — and crucially this must be decided BEFORE the fallback below,
        // because the fallback is what the mark exists to prevent.
        //
        // A shot with no characters linked used to land on rule 3 and wait for
        // the LAST CHARACTER IN THE SHOW to be finished before it could start.
        // Rule 2 cannot help: it only fires when the shot has assets, and even
        // then it finds none belonging to this step. The producer had no way to
        // say "there are none" — an empty cell and an unfilled cell were the
        // same thing. Migration 042 is what separated them, and this is the line
        // that spends the difference.
        //
        // Deliberately narrow: see scheduler_na_covers(). Only a step scoped to
        // one named asset type can be skipped this way.
        if ($end === null && $item['kind'] === 'shot'
            && scheduler_na_covers($stepScope[$depId] ?? null, $shotNa[$item['id']] ?? [])) {
            continue;
        }

        if ($end === null && isset($stepEnd[$depId])) {
            $end = $stepEnd[$depId];                                     // 3
        }
        // A step that produced nothing at all (everything approved, everything
        // N/A) imposes no wait, which is correct: there is nothing to wait for.
        if ($end === null) continue;

        // "The day after it finishes" — handover happens between days, not
        // mid-afternoon, even when a task itself is half a day long.
        $earliest = max($earliest, floor($end) + 1);
    }

    return $earliest;
}

/**
 * Turn a fractional span on the working-day axis into a row with real dates.
 *
 * The internal maths is fractional on purpose: half-day tasks are something the
 * planning screen explicitly invites ("0.5 is half a day"). Rounding each one up
 * to a whole day would double the length of any step made of them. Two half-day
 * tasks share a date here, which is what actually happens.
 *
 * Both dates are INCLUSIVE, matching the rule everywhere else in the platform.
 * Returns null if the span runs past the end of the calendar.
 */
function scheduler_make_task(
    array &$axis, int $projectId, array $step, ?array $item, string $itemKey, string $label,
    float $start, float $length, int $lane, int $laneCount, bool $blocked, int $sort,
    array $stepLaneCrew = []
): ?array {
    $startIdx = (int)floor($start);
    // Exclusive end, so a task of length 1 starting at 0 covers day 0 only.
    $endIdx   = max($startIdx, (int)ceil($start + $length) - 1);

    $startDate = axis_date($axis, $startIdx);
    $endDate   = axis_date($axis, $endIdx);
    if ($startDate === null || $endDate === null) return null;

    // Whoever holds this slot — a placeholder until somebody is hired into it,
    // then the real person, with nothing here needing to change.
    $slot = $stepLaneCrew[$lane] ?? null;

    return [
        'project_id' => $projectId,
        'step_id'    => (int)$step['id'],
        'step_name'  => $step['name'],
        'color'      => $step['color'],
        'shot_id'    => ($item && $item['kind'] === 'shot')  ? $item['id'] : null,
        'asset_id'   => ($item && $item['kind'] === 'asset') ? $item['id'] : null,
        'item_key'   => $itemKey,
        'label'      => $label,
        'start_date' => $startDate,
        'end_date'   => $endDate,
        'lane'        => $lane,
        'crew_id'     => $slot['id'] ?? null,
        'lane_label'  => $slot['name'] ?? lane_label($step['name'], $lane, $laneCount),
        'placeholder' => $slot === null ? true : $slot['placeholder'],
        'has_slot'    => $slot !== null,
        'blocked'     => $blocked,
        'end_index'  => $endIdx,
        'sort'       => $sort,
    ];
}

/**
 * Write a computed plan.
 *
 * Replaces only what a previous run wrote (source = 'auto', is_manual = 0).
 * Hand-planned and .gan-imported rows are never in that set, so they survive
 * untouched — and because the pass skips any (step, item) that already has a
 * manual row, nothing it writes can collide with one.
 *
 * Returns ['deleted' => int, 'written' => int].
 */
function commit_schedule(PDO $pdo, int $projectId, array $plan): array {
    $pdo->beginTransaction();
    try {
        // Keyed on is_manual ALONE, not on source as well.
        //
        // Requiring source = 'auto' here left a gap: unticking "lock this task"
        // sets is_manual = 0 but the row still carried source = 'manual', so the
        // delete skipped it AND the pass — which looks for is_manual = 1 —
        // didn't see it either. It then generated a fresh row for the same step
        // and item, hit UNIQUE (step_id, item_key), and rolled the entire
        // regenerate back. Unlocking one task stopped the scheduler dead.
        //
        // is_manual is the only thing that should decide this: a row nobody has
        // claimed by hand is the auto pass's to replace. `source` stays as a
        // record of what wrote a row, not as a condition for removing it.
        $del = $pdo->prepare(
            'DELETE FROM schedule WHERE project_id = ? AND is_manual = 0'
        );
        $del->execute([$projectId]);
        $deleted = $del->rowCount();

        $ins = $pdo->prepare(
            "INSERT INTO schedule
                (project_id, step_id, shot_id, asset_id, item_key, start_date, end_date,
                 crew_id, lane, is_manual, source)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'auto')"
        );
        // Belt and braces. Everything the pass generates SHOULD already skip
        // any (step, item) that has a hand-locked row — but this is the second
        // time a path forgot to, and the failure mode is brutal: one duplicate
        // key aborts the transaction and nothing at all gets rescheduled, with
        // an SQL error where a plan should be. Skipping the collision instead
        // means a future oversight costs one task, visibly, not the whole run.
        $lockedKeys = [];
        $lockStmt = $pdo->prepare(
            'SELECT step_id, item_key FROM schedule WHERE project_id = ? AND is_manual = 1'
        );
        $lockStmt->execute([$projectId]);
        foreach ($lockStmt as $l) $lockedKeys[$l['step_id'] . '|' . $l['item_key']] = true;

        $written = 0;
        $skipped = 0;
        foreach ($plan['tasks'] as $t) {
            if (isset($lockedKeys[$t['step_id'] . '|' . $t['item_key']])) { $skipped++; continue; }
            // crew_id points at whoever holds this lane's slot — a placeholder
            // ("Animation 02") until a real person is hired into it. Storing it
            // now is what makes the promotion cheap later: renaming the slot
            // turns every one of these rows into that person's work without a
            // single assignment being moved.
            //
            // NULL only when a project has no slots generated yet, in which case
            // the lane number still records which track the task is on.
            $ins->execute([
                $projectId, $t['step_id'], $t['shot_id'], $t['asset_id'], $t['item_key'],
                $t['start_date'], $t['end_date'], $t['crew_id'] ?? null, $t['lane'],
            ]);
            $written++;
        }
        $pdo->commit();
        return ['deleted' => $deleted, 'written' => $written, 'skipped_locked' => $skipped];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** The schedule as stored, for the "what's saved" view. */
function stored_schedule(PDO $pdo, int $projectId): array {
    $stmt = $pdo->prepare(
        'SELECT sc.*, ps.name AS step_name, ps.color, ps.applies_to,
                sh.shot_code, sh.episode, a.name AS asset_name,
                c.name AS crew_name
           FROM schedule sc
           JOIN pipeline_steps ps ON ps.id = sc.step_id
           LEFT JOIN shots  sh ON sh.id = sc.shot_id
           LEFT JOIN assets a  ON a.id  = sc.asset_id
           LEFT JOIN crew   c  ON c.id  = sc.crew_id
          WHERE sc.project_id = ?
          ORDER BY sc.start_date, sc.end_date, ps.step_order, sc.id'
    );
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}
