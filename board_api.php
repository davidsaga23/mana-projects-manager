<?php
// Saving one cell of the Board, in place, without a page reload.
//
// The board is the screen that replaces Plaky, so the thing it has to be good
// at is the thing everybody does all day: moving a status. The MSD export says
// so plainly — Status is filled on all 147 task rows, Assignee on 71, Due on
// 69, Link on 6 and Notes on 2. Everything here is built around that ranking.
//
// ⚠ THE ACTION IS A FIELD NAME, not a value, and that is deliberate: it is the
// shape artist_may_post() in includes/auth.php reads. An artist may post
// `set_status` here and nothing else, which is enforced in ONE place rather
// than re-argued per branch below.
//
// ⚠ A WRITE TO `progress` MUST ALSO RECOMPUTE is_delivered / is_approved, the
// flags every dashboard figure counts. production_api.php learned this: writing
// status_id alone moves the colour and leaves every number unchanged, which is
// worse than not writing at all because it looks like it worked.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/statuses.php';
require_once __DIR__ . '/includes/pipeline.php';
require_once __DIR__ . '/includes/grid.php';
require_once __DIR__ . '/includes/calendar.php';
require_once __DIR__ . '/includes/activity.php';
require_once __DIR__ . '/includes/notify.php';   // the bell beside your name (migration 060)
require_once __DIR__ . '/includes/task_events.php';   // the task's Timeline (migration 066)
require_once __DIR__ . '/includes/task_follow.php';   // subscribing to tasks (migration 108)
require_login_json();

header('Content-Type: application/json');
// Nothing below writes to the session, and holding it would queue this person's
// other tabs (and the bell) behind every save on the Board (KnownHost, 2026-11-19).
session_release();

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new RuntimeException('This endpoint only accepts POST.');
    }

    $projectId = (int)($_POST['project_id'] ?? 0);
    $stepId    = (int)($_POST['step_id'] ?? 0);
    $itemKey   = trim((string)($_POST['item_key'] ?? ''));

    // ---- a shot's or an asset's OWN note -----------------------------------
    //
    // ⚠ HANDLED BEFORE THE STEP IS READ, because it has none. `shots.notes` and
    // `assets.notes` describe the THING ("the client hates this angle") while
    // `progress.notes` describes one step's work on it, and the absence of a
    // step id is exactly what tells the two apart. Production only: an artist
    // may set the status of their own work and nothing else.
    if (isset($_POST['set_item_note'])) {
        if (!can_edit()) throw new RuntimeException('Your account cannot change this.');
        if (!$projectId || $itemKey === '') {
            throw new RuntimeException('A project and an item are both required.');
        }
        $kind = substr($itemKey, 0, 1);
        $itemId = (int)substr($itemKey, 1);
        if (!in_array($kind, ['s', 'a'], true) || $itemId <= 0) {
            // A whole-show deliverable IS a task, so its note is the task's.
            throw new RuntimeException('That item has no note of its own.');
        }
        $table = $kind === 's' ? 'shots' : 'assets';
        $own = $pdo->prepare("SELECT id FROM {$table} WHERE id = ? AND project_id = ?");
        $own->execute([$itemId, $projectId]);
        if (!$own->fetchColumn()) throw new RuntimeException('That item is not part of this project.');

        $value = trim((string)($_POST['value'] ?? ''));
        if (mb_strlen($value) > 2000) {
            throw new RuntimeException('That is longer than this field holds (2000 characters).');
        }
        $pdo->prepare("UPDATE {$table} SET notes = ? WHERE id = ? AND project_id = ?")
            ->execute([$value === '' ? null : $value, $itemId, $projectId]);
        echo json_encode(['ok' => true, 'value' => $value, 'message' => 'Saved.']);
        exit;
    }

    // ---- subscribing to tasks, one or many ---------------------------------
    //
    // David, 2026-11-20: "a way to select all or by and the tasks and add a
    // subscription button ... whoever is subscribed to a task, will get
    // notifications on all the tasks they're subscribed to". The ticked rows on
    // Spell, or the bell in a task's panel, arrive here as one request.
    //
    // ⚠ ALWAYS THE ASKER, NEVER AN ID FROM THE FORM. The person subscribed is
    // effective_crew_id(), so nobody can sign somebody else up, and so an artist
    // may post this (artist_may_post() lists it). The second lock is the show:
    // it must be one board_projects() gives THIS account, the same door Spell,
    // the task panel and comments use. task_follow_set() then checks every task
    // is that show's own Department on that show's own shot or asset.
    if (isset($_POST['follow_tasks'])) {
        // board_projects() lives with the rest of Spell; loaded here only, so a
        // status change does not pay for parsing it.
        require_once __DIR__ . '/includes/board.php';
        $allowed = false;
        foreach (board_projects($pdo) as $p) if ((int)$p['id'] === $projectId) $allowed = true;
        if (!$allowed) throw new RuntimeException('That show is not one you can see.');

        $raw = json_decode((string)($_POST['tasks'] ?? '[]'), true);
        if (!is_array($raw) || !$raw) throw new RuntimeException('No tasks were selected.');
        // A show the size of MSD is ~1,500 tasks; this is a ceiling on a bad
        // request, not on anything a person would select.
        if (count($raw) > 5000) throw new RuntimeException('That is more tasks than one request can take.');
        $tasks = [];
        foreach ($raw as $k) {
            $parts = explode(':', (string)$k, 2);
            if (count($parts) === 2) $tasks[] = [(int)$parts[0], trim($parts[1])];
        }

        $on = (string)($_POST['on'] ?? '1') === '1';
        $res = task_follow_set($pdo, (int)(effective_crew_id($pdo) ?? 0), $projectId, $tasks, $on);
        $n = $res['changed'];
        $msg = $on
            ? ('Subscribed to ' . $n . ' task' . ($n === 1 ? '' : 's') . '. You will hear about every change.')
            : ('Unsubscribed from ' . $n . ' task' . ($n === 1 ? '' : 's') . '.');
        if ($res['skipped']) $msg .= ' ' . $res['skipped'] . ' could not be found on this show and were left alone.';
        echo json_encode(['ok' => true, 'on' => $on, 'changed' => $n, 'skipped' => $res['skipped'], 'message' => $msg]);
        exit;
    }

    // ---- Assign / Change status on many tasks at once -----------------------
    //
    // David, 2026-11-20: "let's also add 'Assign' and 'Change status' so we can
    // do bulk actions with those tasks". The ticked rows on Spell, one request.
    // ⚠ PRODUCTION ONLY: neither field is on artist_may_post()'s list, and this
    // is the second lock. includes/board_bulk.php saves each task exactly as
    // set_status / set_crew below would.
    if (isset($_POST['bulk_status']) || isset($_POST['bulk_crew'])) {
        if (!can_edit()) throw new RuntimeException('Your account cannot change this.');
        require_once __DIR__ . '/includes/board.php';
        require_once __DIR__ . '/includes/board_bulk.php';
        $allowed = false;
        foreach (board_projects($pdo) as $p) if ((int)$p['id'] === $projectId) $allowed = true;
        if (!$allowed) throw new RuntimeException('That show is not one you can see.');

        $raw = json_decode((string)($_POST['tasks'] ?? '[]'), true);
        if (!is_array($raw) || !$raw) throw new RuntimeException('No tasks were selected.');
        if (count($raw) > 5000) throw new RuntimeException('That is more tasks than one request can take.');
        $tasks = [];
        foreach ($raw as $k) {
            $parts = explode(':', (string)$k, 2);
            if (count($parts) === 2) $tasks[] = [(int)$parts[0], trim($parts[1])];
        }

        $v = trim((string)($_POST['value'] ?? ''));
        $value = $v === '' ? null : (int)$v;
        $plural = fn(int $n) => $n . ' task' . ($n === 1 ? '' : 's');
        if (isset($_POST['bulk_status'])) {
            $res = board_bulk_status($pdo, $projectId, $tasks, $value);
            $msg = $plural($res['changed']) . ' set to ' . ($res['name'] ?? 'no status') . '.';
        } else {
            $res = board_bulk_crew($pdo, $projectId, $tasks, $value);
            $msg = $plural($res['changed']) . ($res['person'] !== null ? ' given to ' . $res['person'] . '.' : ' now with nobody on them.');
        }
        if ($res['same'])    $msg .= ' ' . $plural($res['same']) . ' already had it.';
        if ($res['skipped']) $msg .= ' ' . $plural($res['skipped']) . ' could not be found on this show and were left alone.';
        echo json_encode($res + ['ok' => true, 'message' => $msg]);
        exit;
    }

    if (!$projectId || !$stepId || $itemKey === '') {
        throw new RuntimeException('A project, a department and an item are all required.');
    }

    // ---- the row named must really be this project's -----------------------
    //
    // Every id below arrives from the browser. The board greys out what does
    // not apply, but the screen is a convenience and this is the guard.
    $chk = $pdo->prepare('SELECT * FROM pipeline_steps WHERE id = ? AND project_id = ?');
    $chk->execute([$stepId, $projectId]);
    $step = $chk->fetch();
    if (!$step) throw new RuntimeException('That department is not part of this project.');

    $kind   = substr($itemKey, 0, 1);
    $itemId = (int)substr($itemKey, 1);
    // 'e' is one episode's task (includes/episodes.php, 2026-12-14). Its key
    // leads with the project id, so it takes the 'p' check, then the episode
    // must be one of this show's.
    if (!in_array($kind, ['s', 'a', 'p', 'e'], true) || $itemId <= 0) {
        throw new RuntimeException('That item reference is not one this screen can set.');
    }
    $scope   = ['s' => 'shot', 'a' => 'asset', 'p' => 'project', 'e' => 'episode'][$kind];
    $itemRow = ['asset_type' => null];

    if ($kind === 'p' || $kind === 'e') {
        if ($itemId !== $projectId) {
            throw new RuntimeException('That deliverable belongs to a different project.');
        }
        if ($kind === 'e' && episode_by_key($pdo, $projectId, $itemKey) === null) {
            throw new RuntimeException('That episode is not part of this project.');
        }
    } else {
        $table = $kind === 's' ? 'shots' : 'assets';
        $own = $pdo->prepare("SELECT id FROM {$table} WHERE id = ? AND project_id = ?");
        $own->execute([$itemId, $projectId]);
        if (!$own->fetchColumn()) throw new RuntimeException('That item is not part of this project.');
        if ($kind === 'a') {
            $t = $pdo->prepare('SELECT asset_type FROM assets WHERE id = ?');
            $t->execute([$itemId]);
            $itemRow['asset_type'] = $t->fetchColumn() ?: null;
        }
    }

    if (!step_covers_item($step, $itemRow, $scope)) {
        throw new RuntimeException('"' . $step['name'] . '" does not apply to that item.');
    }

    // The cell as it stands. Read once, before anything is written: a log that
    // cannot say what a thing changed FROM is half a log.
    $cur = $pdo->prepare('SELECT * FROM progress WHERE step_id = ? AND item_key = ?');
    $cur->execute([$stepId, $itemKey]);
    $cell = $cur->fetch() ?: null;

    /**
     * Is this task the asker's own? The second lock, beside artist_may_post():
     * that says which action is allowed, this says whose row it may touch.
     * Production and admins pass; everybody else must be named on the row.
     */
    $isMine = function () use ($pdo, $cell): bool {
        if (can_edit()) return true;
        $mine = effective_crew_id($pdo);
        if (!$mine || !$cell) return false;
        if ((int)$cell['crew_id'] === (int)$mine) return true;
        $q = $pdo->prepare('SELECT 1 FROM progress_crew WHERE progress_id = ? AND crew_id = ?');
        $q->execute([(int)$cell['id'], (int)$mine]);
        return (bool)$q->fetchColumn();
    };

    /**
     * What this task is called, for the sentence in somebody's bell.
     *
     * ⚠ READ ONCE AND STORED IN THE NOTIFICATION, never re-derived later — the
     * same choice migration 021 made for progress_log, and migration 060
     * repeats: a notification is a record of a moment, and a step renamed next
     * week must not rewrite what it said today.
     */
    $taskName = function () use ($pdo, $step, $kind, $itemId, $itemKey): string {
        $name = '';
        if ($kind === 's') {
            $q = $pdo->prepare('SELECT shot_code FROM shots WHERE id = ?');
            $q->execute([$itemId]);
            $name = (string)$q->fetchColumn();
        } elseif ($kind === 'a') {
            $q = $pdo->prepare('SELECT name FROM assets WHERE id = ?');
            $q->execute([$itemId]);
            $name = (string)$q->fetchColumn();
        } elseif ($kind === 'e') {
            // "Animatic on EP01": which episode is the whole point of the task.
            $ep = episode_by_key($pdo, (int)$step['project_id'], $itemKey);
            $name = $ep !== null && $ep['label'] !== '' ? $ep['label'] : '';
        }
        return $name !== '' ? ($step['name'] . ' on ' . $name) : (string)$step['name'];
    };

    /** The row's id after a write, which an upsert does not hand back. */
    $progressIdNow = function () use ($pdo, $stepId, $itemKey): int {
        $q = $pdo->prepare('SELECT id FROM progress WHERE step_id = ? AND item_key = ?');
        $q->execute([$stepId, $itemKey]);
        return (int)$q->fetchColumn();
    };

    /** Write the cell, creating it when the importer never made one. */
    $upsert = function (array $set) use ($pdo, $projectId, $stepId, $itemKey, $kind, $itemId) {
        $cols = array_keys($set);
        $place = implode(', ', array_fill(0, count($cols), '?'));
        $dupes = implode(', ', array_map(fn($c) => "{$c} = VALUES({$c})", $cols));
        $sql = 'INSERT INTO progress (project_id, step_id, shot_id, asset_id, item_key, '
             . implode(', ', $cols) . ') VALUES (?, ?, ?, ?, ?, ' . $place . ')'
             . ' ON DUPLICATE KEY UPDATE ' . $dupes;
        $pdo->prepare($sql)->execute(array_merge([
            $projectId, $stepId,
            $kind === 's' ? $itemId : null,
            $kind === 'a' ? $itemId : null,
            $itemKey,
        ], array_values($set)));
    };

    // ---- the status, the one everybody uses --------------------------------
    if (isset($_POST['set_status'])) {
        $raw = $_POST['status_id'] ?? '';
        $statusId = ($raw === '' || $raw === null) ? null : (int)$raw;

        $map = statuses_by_id($pdo, $projectId);
        if ($statusId !== null && !isset($map[$statusId])) {
            throw new RuntimeException('That status is not part of this project.');
        }
        $status = $statusId !== null ? $map[$statusId] : null;

        // ⚠ THE SAME TWO-STATUS LIMIT MY TASKS KEEPS (David, 2026-10-21).
        // Written once in includes/statuses.php so an artist gets one answer
        // wherever they are, and a hand-made POST cannot get round the greyed
        // options the board draws.
        if (!status_self_serve($status)) throw new RuntimeException(status_self_serve_refusal());
        if (!$isMine()) throw new RuntimeException('That task is not assigned to you.');

        $was = $cell && $cell['status_id'] !== null ? (int)$cell['status_id'] : null;
        $flags = status_flags($status);
        $upsert([
            'status_id'    => $statusId,
            'is_delivered' => $flags['is_delivered'],
            'is_approved'  => $flags['is_approved'],
        ]);

        // Everybody following this task, which is nobody to tick and nobody to
        // forget to tick — see notify_subscribers(). The person who moved it is
        // dropped inside notify_add(), so this cannot ring your own bell.
        $pid = $progressIdNow();
        notify_add($pdo, notify_subscribers($pdo, $pid), [
            'kind'        => 'status',
            'actor'       => current_user_display(),
            'summary'     => $taskName() . ' → ' . ($status['name'] ?? 'Waiting to start'),
            'project_id'  => $projectId,
            'step_id'     => $stepId,
            'item_key'    => $itemKey,
            'progress_id' => $pid,
        ], (int)(effective_crew_id($pdo) ?? 0));

        log_status_change_by_id($pdo, $projectId, $step, $itemKey, $was, $statusId, [
            'item_name'  => null,
            'shot_id'    => $kind === 's' ? $itemId : null,
            'asset_id'   => $kind === 'a' ? $itemId : null,
            'source'     => 'board',
            'changed_by' => current_user_display(),
        ]);

        echo json_encode([
            'ok'       => true,
            'name'     => $status['name'] ?? null,
            'color'    => $status ? ($status['color'] ?: '') : '',
            'approved' => $flags['is_approved'] === 1,
            'excluded' => $status !== null && (int)($status['is_excluded'] ?? 0) === 1,
            'message'  => $status ? ('Set to ' . $status['name'] . '.') : 'Status cleared.',
        ]);
        exit;
    }

    // Everything past here is Production's. require_login_json() has already
    // refused the POST for anybody else; this is the second lock, so the reason
    // sits beside the code it protects.
    //
    // ONE EXCEPTION: THE LINK, ON YOUR OWN TASK (David, 2026-12-02: "let's allow artists to edit the link column in both context").
    // The artist is the one holding the file, so pointing the task at where it
    // lives is theirs to do. Only `field=link`, and only on a task they are on
    // ($isMine(), the same lock their status uses); a note, a date or an
    // assignee is still Production's.
    $artistLink = isset($_POST['set_text']) && (string)($_POST['field'] ?? '') === 'link';
    if (!can_edit()) {
        if (!$artistLink) throw new RuntimeException('Your account cannot change this.');
        if (!$isMine()) throw new RuntimeException('That task is not assigned to you.');
    }

    // ---- who it belongs to -------------------------------------------------
    if (isset($_POST['set_crew'])) {
        $raw = trim((string)($_POST['crew_id'] ?? ''));
        $crewId = $raw === '' ? null : (int)$raw;
        if ($crewId !== null) {
            // A real person, never a slot: "Animation 02" is a position, and a
            // task cannot be told it belongs to one.
            $q = $pdo->prepare(
                'SELECT name FROM crew
                  WHERE id = ? AND COALESCE(is_placeholder, 0) = 0 AND COALESCE(is_team, 0) = 0'
            );
            $q->execute([$crewId]);
            $name = $q->fetchColumn();
            if (!$name) throw new RuntimeException('That is not somebody a task can be given to.');
        }
        $upsert(['crew_id' => $crewId]);

        // On the task's Timeline: from whom to whom, in names, read now.
        $wasName = null;
        if ($cell && $cell['crew_id']) {
            $w = $pdo->prepare('SELECT name FROM crew WHERE id = ?');
            $w->execute([(int)$cell['crew_id']]);
            $wasName = $w->fetchColumn() ?: null;
        }
        task_event_log($pdo, $progressIdNow(), 'assignee', $wasName, $crewId !== null ? $name : null);

        // ⚠ ONLY THE NEW OWNER, and only when there is one. Clearing an
        // assignee tells nobody: "you no longer have this" is not news anybody
        // needs at the top of their screen, and the person who DID have it
        // finds out the moment they look at the board.
        if ($crewId !== null) {
            notify_add($pdo, [$crewId], [
                'kind'        => 'assigned',
                'actor'       => current_user_display(),
                'summary'     => $taskName(),
                'project_id'  => $projectId,
                'step_id'     => $stepId,
                'item_key'    => $itemKey,
                'progress_id' => $progressIdNow(),
            ], (int)(effective_crew_id($pdo) ?? 0));
        }

        // And whoever subscribed to it on Spell (migration 108), minus the new
        // owner, who has just had their own "assigned you" above.
        task_follow_ring($pdo, $projectId, $stepId, $itemKey, $progressIdNow(), $taskName(),
            $crewId !== null ? ('given to ' . $name) : 'nobody on it now',
            $crewId !== null ? [$crewId] : []);

        echo json_encode([
            'ok'      => true,
            'crew_id' => $crewId,
            'person'  => $crewId !== null ? $name : null,
            'message' => $crewId !== null ? ('Assigned to ' . $name . '.') : 'Nobody on it now.',
        ]);
        exit;
    }

    // ---- the due date, which is the timeline's own -------------------------
    //
    // ⚠ ONE DATE, NOT TWO (David, 2026-10-22: "let's use the built in one").
    // This writes schedule.end_date, the date the Gantt draws, and marks the
    // row hand-planned exactly as dragging its bar does — so Regenerate will
    // not quietly overwrite what somebody typed here. Plaky's due date agrees
    // with nothing; this one moves the plan.
    if (isset($_POST['set_due'])) {
        $due = trim((string)($_POST['due'] ?? ''));
        if ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            throw new RuntimeException('That is not a date this screen can read.');
        }

        $q = $pdo->prepare('SELECT * FROM schedule WHERE step_id = ? AND item_key = ?');
        $q->execute([$stepId, $itemKey]);
        $row = $q->fetch() ?: null;

        // On the task's Timeline. The progress row is made if the importer never
        // did, so the change has something to hang on.
        if ($cell === null) $upsert(['notes' => null]);
        task_event_log($pdo, $progressIdNow(), 'due', $row['end_date'] ?? null, $due !== '' ? $due : null);
        // Whoever subscribed to it on Spell (migration 108).
        task_follow_ring($pdo, $projectId, $stepId, $itemKey, $progressIdNow(), $taskName(),
            $due !== '' ? ('due ' . date('j M', strtotime($due))) : 'due date cleared');

        if ($due === '') {
            // Clearing a date removes the hand-planned row rather than storing
            // an empty one: schedule.end_date is NOT NULL, and a task with no
            // dates is a task the scheduler may plan again.
            if ($row) $pdo->prepare('DELETE FROM schedule WHERE id = ?')->execute([(int)$row['id']]);
            echo json_encode(['ok' => true, 'due' => null, 'message' => 'Date cleared.']);
            exit;
        }

        // A start date is required by the table. Keep the one the plan already
        // had; failing that the step's own start; failing that the due date, a
        // one-day task. Never after the end — that would draw backwards.
        $start = $row['start_date'] ?? ($step['start_date'] ?: null);
        if ($start === null || $start > $due) $start = $due;

        if ($row) {
            $pdo->prepare(
                "UPDATE schedule SET start_date = ?, end_date = ?, is_manual = 1, source = 'manual'
                  WHERE id = ?"
            )->execute([$start, $due, (int)$row['id']]);
        } else {
            $pdo->prepare(
                "INSERT INTO schedule (project_id, step_id, shot_id, asset_id, item_key,
                                       start_date, end_date, is_manual, source)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, 'manual')"
            )->execute([
                $projectId, $stepId,
                $kind === 's' ? $itemId : null,
                $kind === 'a' ? $itemId : null,
                $itemKey, $start, $due,
            ]);
        }

        echo json_encode([
            'ok'      => true,
            'due'     => $due,
            'late'    => $due < date('Y-m-d'),
            'message' => 'Due ' . date('j M', strtotime($due)) . ', and the timeline moved with it.',
        ]);
        exit;
    }

    // ---- the free text: a link, a note, a version label --------------------
    if (isset($_POST['set_text'])) {
        $field = (string)($_POST['field'] ?? '');
        // ⚠ 'version' IS NOT IN HERE ANY MORE (2026-10-22). David: "Version
        // should not be typed in but got from the number of files uploaded".
        // save_task_versions() writes progress.version from the rows that
        // exist, and a field that is derived must not also be settable — the
        // two would disagree the first time somebody typed over it. The panel
        // shows it as text; this refuses it as a post.
        $limits = ['link' => 500, 'notes' => 2000];
        if (!isset($limits[$field])) throw new RuntimeException('That is not a field this screen sets.');
        if (!column_exists($pdo, 'progress', $field)) {
            throw new RuntimeException($field === 'link'
                ? 'Links need database update 057, which has not been applied yet.'
                : 'That field is not in this database yet.');
        }

        $value = trim((string)($_POST['value'] ?? ''));
        if ($value !== '' && mb_strlen($value) > $limits[$field]) {
            throw new RuntimeException('That is longer than this field holds ('
                . $limits[$field] . ' characters).');
        }
        // A link is followed by people, so only the two schemes a browser should
        // open are stored. "javascript:" in an href is the reason this check is
        // here and not merely on the way out.
        if ($field === 'link' && $value !== '' && !preg_match('#^https?://#i', $value)) {
            throw new RuntimeException('A link has to start with http:// or https://.');
        }

        $upsert([$field => $value === '' ? null : $value]);
        task_event_log($pdo, $progressIdNow(), $field, $cell[$field] ?? null, $value);
        echo json_encode(['ok' => true, 'value' => $value, 'message' => 'Saved.']);
        exit;
    }

    throw new RuntimeException('Nothing to save.');
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
