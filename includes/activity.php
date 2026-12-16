<?php
/**
 * The status-change log: writing it, and reading it back as "what moved today".
 *
 * There is ONE writer, called from the three places a status can change:
 *   includes/plaky_import.php  — the import, which is most of the traffic
 *   production_api.php         — a cell clicked on the tracking grid
 *   item.php                   — the item page's Save
 *
 * One function rather than three copies because they must agree about what a
 * change MEANS. `change_type` is worked out from the project's own status
 * vocabulary — `maps_to` and `is_blocked` — never from the words in a status
 * name, so a show that calls its retake state "Kickback" is still understood.
 *
 * History cannot be backfilled (migration 021). Nothing before that migration
 * ran exists, and the screens say so rather than showing a convincing blank.
 */

require_once __DIR__ . '/statuses.php';
require_once __DIR__ . '/episodes.php';   // naming an episode's task (2026-12-14)

/**
 * What a move from one status to another means.
 *
 * The interesting case is `retake`, and it is a STRUCTURAL test: work that had
 * reached delivered or approved and is now neither has gone backwards, whatever
 * the new status is called. STFC matched on the word "Retake"; this catches the
 * same event on a project that never uses that word, and does not misfire on a
 * status that merely has it in the name.
 */
function change_type_for(?array $old, ?array $new): string {
    $oldMaps = $old['maps_to'] ?? 'none';
    $newMaps = $new['maps_to'] ?? 'none';

    if ($newMaps === 'approved')  return 'approved';
    if ($newMaps === 'delivered') return 'delivered';
    if (in_array($oldMaps, ['delivered', 'approved'], true)) return 'retake';
    if ($new !== null && (int)($new['is_blocked'] ?? 0) === 1) return 'blocked';
    return 'other';
}

/**
 * Record one status change. Silent no-op when nothing actually changed, or when
 * migration 021 hasn't run.
 *
 * Never throws: a logging failure must not stop an import or a save. It is the
 * one place in this codebase where swallowing is right — the thing being
 * protected is the user's actual work, and the log is a record of it, not the
 * point of it. A failure still reaches the error log.
 */
function log_status_change(PDO $pdo, array $in): void {
    if ((int)($in['old_status_id'] ?? 0) === (int)($in['new_status_id'] ?? 0)) return;

    static $available = null;
    if ($available === null) $available = column_exists($pdo, 'progress_log', 'id');
    if (!$available) return;

    try {
        $pdo->prepare(
            'INSERT INTO progress_log
               (project_id, step_id, step_name, item_key, item_name, shot_id, asset_id,
                old_status_id, old_status_name, new_status_id, new_status_name,
                change_type, crew_id, crew_name, source, changed_by, log_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE())'
        )->execute([
            (int)$in['project_id'],
            $in['step_id'] ?? null,
            $in['step_name'] ?? null,
            (string)$in['item_key'],
            $in['item_name'] ?? null,
            $in['shot_id'] ?? null,
            $in['asset_id'] ?? null,
            $in['old_status_id'] ?? null,
            $in['old_status_name'] ?? null,
            $in['new_status_id'] ?? null,
            $in['new_status_name'] ?? null,
            change_type_for($in['old_status'] ?? null, $in['new_status'] ?? null),
            $in['crew_id'] ?? null,
            $in['crew_name'] ?? null,
            $in['source'] ?? 'import',
            $in['changed_by'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('[Anima progress_log] ' . $e->getMessage());
    }
}

/** Convenience: look the two statuses up, then log. */
function log_status_change_by_id(PDO $pdo, int $projectId, array $step, string $itemKey,
                                 ?int $oldId, ?int $newId, array $extra = []): void {
    if ((int)$oldId === (int)$newId) return;
    $map = statuses_by_id($pdo, $projectId);
    $old = $oldId ? ($map[$oldId] ?? null) : null;
    $new = $newId ? ($map[$newId] ?? null) : null;

    log_status_change($pdo, $extra + [
        'project_id'      => $projectId,
        'step_id'         => (int)$step['id'],
        'step_name'       => $step['name'] ?? null,
        'item_key'        => $itemKey,
        'old_status_id'   => $oldId,
        'old_status_name' => $old['name'] ?? null,
        'new_status_id'   => $newId,
        'new_status_name' => $new['name'] ?? null,
        'old_status'      => $old,
        'new_status'      => $new,
    ]);
}

/** Is the log switched on? For telling "nothing changed" from "nothing is recorded". */
function activity_available(PDO $pdo): bool {
    return column_exists($pdo, 'progress_log', 'id');
}

/**
 * Everything that changed on one day, grouped into the three phases.
 *
 * The phases are the same ones Production tracking uses, and derived the same
 * way — from the step's scope, not from a label. Assets are pre-production,
 * shots are production, whole-show deliverables are post.
 *
 * Returns ['asset' => rows, 'shot' => rows, 'project' => rows].
 */
function activity_for_day(PDO $pdo, int $projectId, string $day): array {
    $out = ['asset' => [], 'shot' => [], 'project' => []];
    if (!activity_available($pdo)) return $out;

    $stmt = $pdo->prepare(
        // `current_status_*`: the task's status TODAY, beside the one it was moved
        // to that day. David, 2026-12-07: "include to the right of the Type column
        // the actual status so we can easily see what status is counted as
        // approved". Read live from progress, so a task moved again since shows
        // where it is now.
        "SELECT pl.*, ps.applies_to, ps.color AS step_color,
                s.episode, s.shot_code, s.placeholder_seconds,
                a.name AS asset_name, a.asset_type,
                cs.name AS current_status_name, cs.maps_to AS current_maps_to
           FROM progress_log pl
           LEFT JOIN pipeline_steps ps ON ps.id = pl.step_id
           LEFT JOIN shots  s ON s.id = pl.shot_id
           LEFT JOIN assets a ON a.id = pl.asset_id
           LEFT JOIN progress pr ON pr.step_id = pl.step_id AND pr.item_key = pl.item_key
           LEFT JOIN statuses cs ON cs.id = pr.status_id
          WHERE pl.project_id = ? AND pl.log_date = ?
          ORDER BY ps.step_order, s.episode, s.shot_code, a.name, pl.created_at"
    );
    $stmt->execute([$projectId, $day]);

    foreach ($stmt->fetchAll() as $r) {
        // The item's name is read live where the row still exists, and falls back
        // to the copy taken at the time — which is the whole reason it is copied.
        $shot = shot_label($r['episode'] ?? '', $r['shot_code'] ?? '');
        $r['display_name'] = $shot !== '' ? $shot : ($r['asset_name'] ?: ($r['item_name'] ?: $r['item_key']));

        $kind = substr((string)$r['item_key'], 0, 1);
        // One episode's deliverable (2026-12-14) sits with the whole-show ones,
        // named by its episode rather than by its raw key ('e12-EP01').
        if ($kind === 'e' && is_episode_key((string)$r['item_key']) && !$r['item_name']) {
            $r['display_name'] = episode_label_from_key((string)$r['item_key']);
        }
        $bucket = $kind === 'a' ? 'asset' : (($kind === 'p' || $kind === 'e') ? 'project' : 'shot');
        $out[$bucket][] = $r;
    }
    return $out;
}

/**
 * What a day's status changes added up to: how many tasks became approved, how
 * many became delivered, how many were sent back.
 *
 * David, 2026-12-07: "the today should start at 12:01 am PST not when the first
 * person opens Anima". The old "since" cards compared two daily counts, and a
 * daily count was taken whenever somebody first opened Anima that day, so a
 * change made after that waited for tomorrow's count, and a show that stopped
 * being counted (wrapped) froze on its last date. This reads the status-change
 * log instead: log_date is written by MySQL in the app's time zone (Pacific,
 * config.php; includes/db.php sets the session to match), so a day runs from
 * midnight to midnight Pacific, and it agrees row for row with the Status
 * changes list on the same screen.
 *
 * Counted per TASK (one item through one Department), from where it stood at
 * the start of the day to where it ended it: a task moved Pending review →
 * Retake → Approved in one day is one approval; Approved → Final is none,
 * because it was approved already (both count as approved). Approved counts as
 * delivered too, as it does everywhere else (is_delivered), so a task going
 * Pending review → Approved adds an approval and no delivery.
 *
 * Returns null when the log is not available (migration 021).
 */
function activity_movement(PDO $pdo, int $projectId, string $day): ?array {
    if (!activity_available($pdo)) return null;
    $out = ['approved' => 0, 'delivered' => 0, 'sent_back' => 0];
    try {
        $stmt = $pdo->prepare(
            'SELECT step_id, item_key, old_status_id, new_status_id
               FROM progress_log
              WHERE project_id = ? AND log_date = ?
              ORDER BY created_at, id'
        );
        $stmt->execute([$projectId, $day]);
        $rows = $stmt->fetchAll();
    } catch (PDOException $e) {
        return null;
    }
    if (!$rows) return $out;

    $map = statuses_by_id($pdo, $projectId);
    $level = function ($id) use ($map): int {
        // 0 nothing yet, 1 delivered, 2 approved. A status since deleted reads as 0.
        $m = $id ? ($map[(int)$id]['maps_to'] ?? 'none') : 'none';
        return $m === 'approved' ? 2 : ($m === 'delivered' ? 1 : 0);
    };

    $first = []; $last = [];
    foreach ($rows as $r) {
        $k = (int)$r['step_id'] . '|' . $r['item_key'];
        if (!isset($first[$k])) $first[$k] = $level($r['old_status_id']);
        $last[$k] = $level($r['new_status_id']);
    }
    foreach ($first as $k => $from) {
        $to = $last[$k];
        if ($from < 2 && $to === 2) $out['approved']++;
        if ($from < 1 && $to >= 1)  $out['delivered']++;
        if ($from >= 1 && $to < $from) $out['sent_back']++;
    }
    return $out;
}

/** Which days have anything recorded, newest first — for the day picker. */
function activity_days(PDO $pdo, int $projectId, int $limit = 30): array {
    if (!activity_available($pdo)) return [];
    $limit = max(1, min(120, $limit));
    $stmt = $pdo->prepare(
        "SELECT log_date, COUNT(*) AS n FROM progress_log
          WHERE project_id = ? GROUP BY log_date ORDER BY log_date DESC LIMIT {$limit}"
    );
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}

/** The colour a change type reads in. */
function change_type_class(string $type): string {
    return [
        'approved'  => 'ok',
        'delivered' => 'warn-text',
        'retake'    => 'err',
        'blocked'   => 'warn-text',
    ][$type] ?? 'muted';
}
