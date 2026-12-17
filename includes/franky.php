<?php
/**
 * FRANKY — a show's shots back to back, in shot order, like an editing timeline.
 *
 * David, 2026-12-17: "In the review screen I'd like to add a new tab that says
 * 'Franky', that one I'd like to have a 'timeline' like in an editorial software
 * where we can see one shot after the other in chronological order. That order
 * is usually SH010, SH020, SH030, etc.. The system will 'create a playlist' and
 * play one video after the other so we can see shots in context and they should
 * be separated per project."
 *
 * This file only READS: one show at a time, worked out once per page load and
 * handed to assets/franky.js as JSON in the page, so watching a show costs the
 * server no requests beyond the films themselves (each streamed by
 * attachment.php, which checks the show again). No polling.
 *
 * WHICH VERSION PLAYS FOR A SHOT
 *   auto (the default) — the furthest Department along the pipeline that has a
 *       FILM on that shot, its newest version: the breakdown's picture rule
 *       (item_thumbs_where() in includes/breakdown.php), except that a film
 *       beats a still, because this is for watching. A shot with only stills
 *       gets the furthest still, held for the shot's length.
 *   one Department — that Department's newest version on each shot, film or still.
 * A shot with neither is a gap of its planned length: "no version yet".
 *
 * SHOT ORDER. The shots table has no order column of its own, so the order is
 * the shot codes' natural order within each episode (SH010, SH020 … SH100, not
 * SH010, SH100, SH020), the order the breakdown reads them in.
 *
 * LENGTH. The breakdown's own number, frames ÷ the show's fps, as the Shots tab
 * shows it (breakdown_rows()). A shot with no frame count yet falls back to the
 * setup seconds, then to the film's own length once the browser has read it,
 * then to three seconds for a still or a gap.
 */

require_once __DIR__ . '/uploads.php';        // version_label()
require_once __DIR__ . '/review_badge.php';   // review_project_ids(): the shows Reviews offers

/** The shows Franky offers: the ones this account sees on Reviews, by code. */
function franky_shows(PDO $pdo): array {
    $ids = review_project_ids($pdo);
    if (!$ids) return [];
    try {
        $rows = $pdo->query(
            'SELECT id, code, name FROM projects WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')'
        )->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
    usort($rows, fn($a, $b) => strnatcasecmp((string)$a['code'], (string)$b['code']));
    return $rows;
}

/**
 * One show's playlist.
 *
 * @param string $dept    'auto', or a pipeline step id on this show
 * @param string $episode '' for every episode
 * @return array ['fps', 'clips' => [...], 'depts' => [id => [name, n]], 'episodes' => [...]]
 *               Never throws: a database error gives an empty playlist and a note.
 */
function franky_playlist(PDO $pdo, int $projectId, string $dept = 'auto', string $episode = ''): array {
    $out = ['fps' => 24, 'clips' => [], 'depts' => [], 'episodes' => [], 'error' => ''];
    try {
        $q = $pdo->prepare('SELECT fps FROM projects WHERE id = ?');
        $q->execute([$projectId]);
        $fps = (int)$q->fetchColumn();
        $out['fps'] = $fps > 0 ? $fps : 24;

        $q = $pdo->prepare('SELECT id, episode, shot_code, frames, placeholder_seconds FROM shots WHERE project_id = ?');
        $q->execute([$projectId]);
        $shots = $q->fetchAll();

        $eps = [];
        foreach ($shots as $s) $eps[trim((string)$s['episode'])] = true;
        $eps = array_keys($eps);
        usort($eps, 'strnatcasecmp');
        $out['episodes'] = array_map('strval', $eps);
        if ($episode !== '') {
            $shots = array_values(array_filter($shots, fn($s) => trim((string)$s['episode']) === $episode));
        }
        usort($shots, fn($a, $b) => strnatcasecmp(trim((string)$a['episode']), trim((string)$b['episode']))
                                   ?: strnatcasecmp((string)$a['shot_code'], (string)$b['shot_code'])
                                   ?: ((int)$a['id'] <=> (int)$b['id']));

        // Every film or still put up on this show's shots, with its Department's
        // place in the pipeline. One query; the choosing is done here in PHP.
        $best = [];          // shot id => ['rank' => [...], 'row' => ...]
        $deptCount = [];     // step id => shots it has something on
        $deptInfo = [];      // step id => [name, order]
        if (column_exists($pdo, 'progress_versions', 'version_no')) {
            $q = $pdo->prepare(
                "SELECT pr.shot_id, pr.item_key, ps.id AS step_id, ps.name AS step_name, ps.step_order,
                        v.id, v.version_no, v.mime_type
                   FROM progress pr
                   JOIN pipeline_steps ps    ON ps.id = pr.step_id
                   JOIN progress_versions v  ON v.progress_id = pr.id
                  WHERE pr.project_id = ? AND pr.shot_id IS NOT NULL
                    AND (v.mime_type LIKE 'image/%' OR v.mime_type LIKE 'video/%')"
            );
            $q->execute([$projectId]);
            $seen = [];
            foreach ($q as $r) {
                $sid = (int)$r['shot_id'];
                $stp = (int)$r['step_id'];
                $deptInfo[$stp] = [(string)$r['step_name'], (int)$r['step_order']];
                if (!isset($seen[$stp][$sid])) { $seen[$stp][$sid] = true; $deptCount[$stp] = ($deptCount[$stp] ?? 0) + 1; }
                $isVideo = strncmp((string)$r['mime_type'], 'video/', 6) === 0;
                if ($dept === 'auto') {
                    // A film beats a still; then pipeline order (id breaks a tie,
                    // as pipeline_steps() orders them); then the newest version.
                    $rank = [$isVideo ? 1 : 0, (int)$r['step_order'], $stp, (int)$r['version_no']];
                } else {
                    if ((string)$stp !== $dept) continue;
                    $rank = [(int)$r['version_no']];
                }
                if (isset($best[$sid]) && $best[$sid]['rank'] >= $rank) continue;
                $best[$sid] = ['rank' => $rank, 'row' => $r];
            }
        }
        uksort($deptInfo, fn($a, $b) => ($deptInfo[$a][1] <=> $deptInfo[$b][1]) ?: ($a <=> $b));
        foreach ($deptInfo as $stp => [$name]) $out['depts'][$stp] = ['name' => $name, 'n' => $deptCount[$stp] ?? 0];

        $status = franky_statuses($pdo, $projectId);

        foreach ($shots as $s) {
            $sid = (int)$s['id'];
            $ep = trim((string)$s['episode']);
            $sec = null;
            if ($s['frames'] !== null && (int)$s['frames'] > 0) $sec = round((int)$s['frames'] / $out['fps'], 3);
            elseif ($s['placeholder_seconds'] !== null && (float)$s['placeholder_seconds'] > 0) $sec = (float)$s['placeholder_seconds'];
            $clip = [
                'code'   => ($ep !== '' && $episode === '' && count($eps) > 1 ? $ep . ' ' : '') . (string)$s['shot_code'],
                'sec'    => $sec,
                'kind'   => 'gap',
                'item'   => 's' . $sid,
            ];
            if (isset($best[$sid])) {
                $r = $best[$sid]['row'];
                $clip['kind']  = strncmp((string)$r['mime_type'], 'video/', 6) === 0 ? 'video' : 'image';
                $clip['vid']   = (int)$r['id'];
                $clip['url']   = 'attachment.php?kind=version&id=' . (int)$r['id'];
                $clip['step']  = (int)$r['step_id'];
                $clip['label'] = $r['step_name'] . ' ' . version_label((int)$r['version_no']);
                // The way back to the task in Spell, should the viewer not open.
                if (function_exists('board_task_path')) {
                    $clip['spell'] = board_task_path($projectId, (int)$r['step_id'], 's' . $sid, 'versions', 'v' . (int)$r['id']);
                }
            }
            // The status of the task whose version plays (or, for a gap with one
            // Department picked, that Department's task on the shot).
            $stStep = isset($clip['step']) ? $clip['step'] : ($dept !== 'auto' ? (int)$dept : 0);
            if ($stStep && isset($status[$stStep . ':' . $sid])) $clip['status'] = $status[$stStep . ':' . $sid];
            $out['clips'][] = $clip;
        }
    } catch (Throwable $e) {
        error_log('[Anima franky] ' . $e->getMessage());
        $out['clips'] = [];
        $out['error'] = 'The timeline could not be read just now. Try again in a moment.';
    }
    return $out;
}

/**
 * Each shot task's status and when it last changed, keyed "step id:shot id",
 * for Franky's overlay (David, 2026-12-17: "can we add as an overlay the Shot,
 * the frame counter, status and last status change date?").
 *
 * The date is the newest entry in progress_log (migration 021), which records
 * every status change. A task with no entry there (changed before that log
 * existed, or the log is missing) falls back to the task's last update and
 * says so ('logged' false), because an update is not always a status change.
 * Two queries for the whole show. Never throws: on any error, no statuses,
 * and the timeline still plays.
 *
 * @return array "step:shot" => ['name', 'color', 'date' (j M Y or ''), 'logged' (bool)]
 */
function franky_statuses(PDO $pdo, int $projectId): array {
    $out = [];
    try {
        $q = $pdo->prepare(
            'SELECT pr.shot_id, pr.step_id, pr.updated_at, st.name, st.color
               FROM progress pr LEFT JOIN statuses st ON st.id = pr.status_id
              WHERE pr.project_id = ? AND pr.shot_id IS NOT NULL'
        );
        $q->execute([$projectId]);
        foreach ($q as $r) {
            if ($r['name'] === null) continue;
            $when = $r['updated_at'] ? strtotime((string)$r['updated_at']) : false;
            $out[(int)$r['step_id'] . ':' . (int)$r['shot_id']] = [
                'name'   => (string)$r['name'],
                'color'  => (string)($r['color'] ?? ''),
                'date'   => $when ? date('j M Y', $when) : '',
                'logged' => false,
            ];
        }
    } catch (Throwable $e) {
        error_log('[Anima franky] statuses: ' . $e->getMessage());
        return [];
    }
    if (!$out) return [];
    try {
        $q = $pdo->prepare(
            'SELECT step_id, shot_id, MAX(created_at) AS at FROM progress_log
              WHERE project_id = ? AND shot_id IS NOT NULL AND step_id IS NOT NULL
              GROUP BY step_id, shot_id'
        );
        $q->execute([$projectId]);
        foreach ($q as $r) {
            $k = (int)$r['step_id'] . ':' . (int)$r['shot_id'];
            if (!isset($out[$k]) || !$r['at']) continue;
            $out[$k]['date'] = date('j M Y', strtotime((string)$r['at']));
            $out[$k]['logged'] = true;
        }
    } catch (Throwable $e) {
        // No log table yet: the last-update dates above stand, marked as such.
    }
    return $out;
}
