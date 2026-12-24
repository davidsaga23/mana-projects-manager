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

/** The shows Franky offers: the running shows this account may see (visible_project_ids()), by code. */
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
 * May this account save and delete Frankies? Whoever has Reviews. Everybody else
 * only watches (David, 2026-12-24: Franky "for all the artists"), on franky.php.
 */
function franky_may_save(): bool {
    return review_stages() !== [] && review_tabs() !== [];
}

/**
 * What a Franky page shows, from its address: the same answer for the tab on
 * Reviews and for franky.php. ONE SHOW AT A TIME, and the last one picked comes
 * back (David, 2026-12-17: "they should be separated per project"): the show and
 * Department are also kept in the session.
 *
 * ⚠ THE SHOW IS CHECKED HERE, against franky_shows(). One this account may not
 * see is never loaded; 'fRefused' says it was asked for.
 *
 * @return array the variables includes/franky_view.php reads: fShows, fShow,
 *               fDept, fEp, franky, fSaves, fSaved; and fRefused
 */
function franky_page_state(PDO $pdo, array $get): array {
    $str = fn(string $k): ?string => isset($get[$k]) && is_scalar($get[$k]) ? trim((string)$get[$k]) : null;
    $fShows = franky_shows($pdo);
    $ids = array_map(fn($s) => (int)$s['id'], $fShows);
    $kept = (array)($_SESSION['franky'] ?? []);
    $fShow = (int)($str('show') ?? $kept['show'] ?? 0);
    $fRefused = (int)$str('show') > 0 && !in_array($fShow, $ids, true);
    if (!in_array($fShow, $ids, true)) $fShow = $ids[0] ?? 0;
    $fDept = $str('fdept') ?? (((int)($kept['show'] ?? 0) === $fShow) ? (string)($kept['dept'] ?? 'auto') : 'auto');
    if ($fDept !== 'auto' && !ctype_digit($fDept)) $fDept = 'auto';
    $fEp = $str('ep') ?? '';
    $franky = $fShow ? franky_playlist($pdo, $fShow, $fDept, $fEp) : null;
    // A Department or episode this show does not have falls back to all of them.
    if ($franky && $fDept !== 'auto' && !isset($franky['depts'][(int)$fDept])) {
        $fDept = 'auto';
        $franky = franky_playlist($pdo, $fShow, $fDept, $fEp);
    }
    if ($franky && $fEp !== '' && !in_array($fEp, $franky['episodes'], true)) {
        $fEp = '';
        $franky = franky_playlist($pdo, $fShow, $fDept, $fEp);
    }
    if ($fShow) $_SESSION['franky'] = ['show' => $fShow, 'dept' => $fDept];
    // A SAVED FRANKY (?save=), in place of the live one: the timeline as it was
    // saved, with its own versions and statuses. Only a save of the show picked,
    // so never one of a show that was refused.
    $fSaves = $fShow ? franky_saves_list($pdo, $fShow) : [];
    $fSaved = null;
    $saveId = $fRefused ? 0 : (int)$str('save');
    if ($fShow && $saveId) {
        $fSaved = franky_save_load($pdo, $fShow, $saveId);
        if ($fSaved) $franky = ['fps' => $fSaved['fps'], 'clips' => $fSaved['clips'],
                                'depts' => $franky['depts'] ?? [], 'episodes' => $franky['episodes'] ?? [], 'error' => ''];
        else flash('err', 'That saved Franky could not be found. Showing the timeline as it is now.');
    }
    return compact('fShows', 'fShow', 'fDept', 'fEp', 'franky', 'fSaves', 'fSaved', 'fRefused');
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

/*
 * SAVED FRANKIES (David, 2026-12-17: "let's build a save button, that will save a
 * copy of the timeline with those versions, status and so on through time ... we
 * could be able to take a look at previous frankies"). Migration 117.
 *
 * A save is the playlist exactly as franky_playlist() built it at that moment,
 * worked out again on the SERVER from the show, Department and episode posted,
 * never taken from the browser, so nobody can save a timeline of versions they
 * could not see. Opening one plays those same version ids through attachment.php,
 * which checks the show again; a version deleted since shows as "could not be
 * played" and the rest still plays.
 */

/** Has migration 117 run? */
function franky_saves_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->query('SELECT 1 FROM franky_saves LIMIT 1');
        return $ok = true;
    } catch (PDOException $e) {
        return $ok = false;
    }
}

/**
 * Save the show's timeline as it is now. Returns the new save's id.
 * The caller has checked the show is one this account sees on Reviews.
 */
function franky_save(PDO $pdo, int $projectId, string $dept, string $episode, string $title): int {
    if (!franky_may_save()) throw new RuntimeException('Your account can watch Franky, but not save one.');
    if (!franky_saves_available($pdo)) {
        throw new RuntimeException('Saving needs a database update: open migrate.php and run migration 117.');
    }
    $pl = franky_playlist($pdo, $projectId, $dept, $episode);
    if ($pl['error'] !== '') throw new RuntimeException($pl['error']);
    if (!$pl['clips']) throw new RuntimeException('This show has no shots to save.');
    $deptName = $dept === 'auto' ? 'Furthest along (auto)' : (string)($pl['depts'][(int)$dept]['name'] ?? '');
    $title = mb_substr(trim(preg_replace('/\s+/', ' ', $title)), 0, 150);

    $me = current_user();
    $pdo->prepare(
        'INSERT INTO franky_saves (project_id, title, dept_name, episode, shot_count, payload, saved_by, saved_by_name)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $projectId, $title, $deptName, mb_substr($episode, 0, 20), count($pl['clips']),
        json_encode(['fps' => $pl['fps'], 'clips' => $pl['clips']], JSON_UNESCAPED_UNICODE),
        $me ? (int)$me['id'] : null,
        $me ? (string)($me['display_name'] ?: $me['username']) : '',
    ]);
    return (int)$pdo->lastInsertId();
}

/** The show's saves, newest first, without their payloads. Never throws. */
function franky_saves_list(PDO $pdo, int $projectId): array {
    if (!franky_saves_available($pdo)) return [];
    try {
        $q = $pdo->prepare(
            'SELECT id, title, dept_name, episode, shot_count, saved_by, saved_by_name, created_at
               FROM franky_saves WHERE project_id = ? ORDER BY created_at DESC, id DESC LIMIT 200'
        );
        $q->execute([$projectId]);
        return $q->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** One save of this show, its playlist decoded, or null. Never throws. */
function franky_save_load(PDO $pdo, int $projectId, int $saveId): ?array {
    if (!franky_saves_available($pdo)) return null;
    try {
        $q = $pdo->prepare('SELECT * FROM franky_saves WHERE id = ? AND project_id = ?');
        $q->execute([$saveId, $projectId]);
        $r = $q->fetch();
    } catch (PDOException $e) {
        return null;
    }
    if (!$r) return null;
    $p = json_decode((string)$r['payload'], true);
    if (!is_array($p) || empty($p['clips']) || !is_array($p['clips'])) return null;
    $r['fps'] = max(1, (int)($p['fps'] ?? 24));
    $r['clips'] = array_values($p['clips']);
    unset($r['payload']);
    return $r;
}

/** A one-line name for a save, for the picker and the banner. */
function franky_save_label(array $s): string {
    $when = strtotime((string)$s['created_at']);
    $bits = [$when ? date('j M Y · H:i', $when) : ''];
    if ((string)$s['title'] !== '') $bits[] = (string)$s['title'];
    if ((string)$s['saved_by_name'] !== '') $bits[] = (string)$s['saved_by_name'];
    if ((string)$s['dept_name'] !== '') $bits[] = (string)$s['dept_name'];
    if ((string)$s['episode'] !== '') $bits[] = (string)$s['episode'];
    return implode(' · ', array_filter($bits, fn($b) => $b !== ''));
}

/**
 * Delete a save: whoever saved it, or an admin (the second lock; the first is
 * the allow-list in supervisor_may_post()).
 */
function franky_save_delete(PDO $pdo, int $projectId, int $saveId): void {
    if (!franky_may_save()) throw new RuntimeException('Your account can watch Franky, but not delete a saved one.');
    if (!franky_saves_available($pdo)) throw new RuntimeException('There are no saved Frankies yet.');
    $q = $pdo->prepare('SELECT saved_by FROM franky_saves WHERE id = ? AND project_id = ?');
    $q->execute([$saveId, $projectId]);
    $r = $q->fetch();
    if (!$r) throw new RuntimeException('That saved Franky is already gone.');
    $me = current_user();
    $mine = $me && $r['saved_by'] !== null && (int)$r['saved_by'] === (int)$me['id'];
    if (!$mine && !is_admin()) throw new RuntimeException('Only whoever saved it, or an admin, can delete a saved Franky.');
    $pdo->prepare('DELETE FROM franky_saves WHERE id = ?')->execute([$saveId]);
}
