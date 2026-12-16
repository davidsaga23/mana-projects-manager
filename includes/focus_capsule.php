<?php
// The floating timer capsule: the running timer, on every Anima page.
//
// David, 2026-12-16: "once you hit focus time on any task, let's have a floating
// capsule you can move around where you can see how much time has passed, add
// the option to leave the clock running and include a button to take you back
// to my tasks".
//
// Until now the running timer was only visible on My tasks, so leaving the page
// hid it, and a timer you cannot see is a timer people forget, which is exactly
// how hours end up on the wrong card.
//
// ⚠ NO NEW POLL. The live server allows 10 PHP processes and PR #312 (2026-12-16)
// cut background requests to fit. The capsule is drawn by the header from ONE
// query when the page is built, and after that it only ticks in the browser from
// the seconds MySQL measured, the same way the My tasks readout does. It asks
// the server nothing until somebody presses Stop.
//
// ⚠ NO SECOND CLOCK. The state comes from time_timers through the same
// functions My tasks uses (includes/timelog.php), and Stop posts to My tasks'
// own handler, so the capsule can never log a different number from the row.
//
// ⚠ NEVER THROWS. This runs inside includes/header.php on every page: any
// trouble (migration 043 missing, a join on a table that is not there yet)
// answers "no capsule" and the page draws exactly as it did before.

/**
 * What the capsule shows, or null when no timer is running (or anything fails).
 *
 * Keys: label (what it is on), elapsed (seconds in this phase so far, measured
 * by MySQL), phase (null for a plain stopwatch, else focus / short_break /
 * long_break), left (seconds left in the phase, pomodoro only), round, rounds,
 * phase_label, settled (a sentence when a finished focus block was just logged).
 */
function focus_capsule_state(PDO $pdo, int $crewId, int $userId): ?array {
    if ($crewId <= 0) return null;
    try {
        require_once __DIR__ . '/timelog.php';
        $row = focus_capsule_row($pdo, $crewId);
        if (!$row) return null;

        // A focus block that ran out while its owner was on another page is
        // logged here, the first time any Anima page is opened, as My tasks
        // does on load. Only when this very row says it is over, so a normal
        // page load costs the one SELECT above and nothing more. The UPDATE in
        // pomodoro_settle() names the exact block it read, so two tabs loading
        // together still log it once.
        $settled = '';
        $phase = isset($row['phase']) && $row['phase'] !== '' ? (string)$row['phase'] : null;
        if ($phase === 'focus'
            && (int)$row['elapsed_seconds'] >= pomodoro_minutes('focus') * 60
            && !(function_exists('in_preview') && in_preview() && !in_user_preview())) {
            $settled = pomodoro_settle($pdo, $crewId, $userId);
            if ($settled !== '') {
                $row = focus_capsule_row($pdo, $crewId);
                if (!$row) return null;
                $phase = isset($row['phase']) && $row['phase'] !== '' ? (string)$row['phase'] : null;
            }
        }

        $elapsed = max(0, (int)$row['elapsed_seconds']);
        $left = null;
        if ($phase !== null) $left = max(0, pomodoro_minutes($phase) * 60 - $elapsed);

        return [
            'label'       => focus_capsule_label($row),
            'elapsed'     => $elapsed,
            'phase'       => $phase,
            'left'        => $left,
            'round'       => max(1, (int)($row['focus_round'] ?? 1)),
            'rounds'      => POMODORO_ROUNDS,
            'phase_label' => pomodoro_phase_label($phase),
            'settled'     => $settled,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * The running timer and everything its label needs, in one query.
 *
 * ⚠ TRIED WITH tickets.overhead_key FIRST, then without. That column is
 * migration 052; a database behind it must still get a capsule (just without
 * the overhead wording), not lose it. The second query only ever runs on such a
 * database, or when the first failed for another reason, and then it fails the
 * same way and the caller answers "no capsule".
 */
function focus_capsule_row(PDO $pdo, int $crewId): ?array {
    $sql = "SELECT tm.*, TIMESTAMPDIFF(SECOND, tm.started_at, NOW()) AS elapsed_seconds,
                   p.code AS project_code, p.name AS project_name,
                   tk.seq AS ticket_seq, tk.title AS ticket_title%s,
                   pr.item_key AS progress_item_key, ps.name AS step_name,
                   s.episode, s.shot_code, a.name AS asset_name
              FROM time_timers tm
              LEFT JOIN projects p ON p.id = tm.project_id
              LEFT JOIN tickets tk ON tk.id = tm.ticket_id
              LEFT JOIN progress pr ON pr.id = tm.progress_id
              LEFT JOIN pipeline_steps ps ON ps.id = pr.step_id
              LEFT JOIN shots s ON s.id = pr.shot_id
              LEFT JOIN assets a ON a.id = pr.asset_id
             WHERE tm.crew_id = ?";
    try {
        $q = $pdo->prepare(sprintf($sql, ', tk.overhead_key'));
        $q->execute([$crewId]);
    } catch (PDOException $e) {
        $q = $pdo->prepare(sprintf($sql, ''));
        $q->execute([$crewId]);
    }
    $row = $q->fetch();
    return $row ?: null;
}

/**
 * "FCM-56 · Test full pipeline", "FCM · SH050 · Comp", "Meetings",
 * "FCM · Desk time". The words My tasks uses for the same row.
 */
function focus_capsule_label(array $row): string {
    $code = (string)($row['project_code'] ?? '');
    // Studio time (Meetings, Recruiting…) is a hidden Studio card per category:
    // its title IS the category, and "STUDIO-12" in front would be noise.
    // Desk time on a show is the same kind of card on the show, so the show's
    // code is what says which one.
    if (!empty($row['overhead_key'])) {
        $title = (string)($row['ticket_title'] ?? 'Studio time');
        return strpos((string)$row['overhead_key'], 'desk:') === 0 && $code !== ''
            ? $code . ' · ' . $title : $title;
    }
    $label = time_log_target($row);
    // A task (not a card) does not carry its show in time_log_target(), and the
    // capsule is read away from My tasks, where the row's show is not beside it.
    if (empty($row['ticket_seq']) && $code !== '') $label = $code . ' · ' . $label;
    return $label;
}

/**
 * Where Stop on the capsule comes back to: the page it was pressed on, if that
 * is a path on this site, else My tasks. Checked the way preview.php checks its
 * own `back`: it must start with one "/", never "//" or "/\" (another site).
 */
function focus_capsule_back(string $back): string {
    $second = $back[1] ?? '';
    if ($back === '' || $back[0] !== '/' || $second === '/' || $second === chr(92)
        || preg_match('/[\r\n]/', $back)) {
        return 'mytasks.php';
    }
    return $back;
}

/** The capsule's HTML. Everything echoed goes through e(). */
function render_focus_capsule(array $s): void {
    $phase = $s['phase'];
    $isBreak = $phase === 'short_break' || $phase === 'long_break';
    $onMyTasks = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'mytasks.php';
    $here = (string)($_SERVER['REQUEST_URI'] ?? '');
    // The sub-line: which pomodoro phase, and what is left of it. A plain
    // stopwatch has no phase to show, so it just says it is running.
    if ($phase === null) {
        $sub = 'Timer running';
    } elseif ($isBreak) {
        $sub = $s['phase_label'];
    } else {
        $sub = 'Focus ' . (int)$s['round'] . ' of ' . (int)$s['rounds'];
    }
    $stopTitle = $isBreak
        ? 'End the cycle. Every focus block in it is already logged.'
        : 'Stop and log what this timer measured, exactly like Stop on My tasks';
    ?>
<div class="fcap<?= $isBreak ? ' fcap-break' : '' ?>" id="focusCapsule" role="region" aria-label="Running timer"
     data-elapsed="<?= (int)$s['elapsed'] ?>"
     data-left="<?= $s['left'] === null ? '' : (int)$s['left'] ?>"
     data-phase="<?= e((string)$phase) ?>"
     data-mytasks="<?= $onMyTasks ? '1' : '0' ?>">
  <button type="button" class="fcap-dot" data-fcap-toggle title="Hide the capsule. The clock keeps running."
          aria-label="Hide or show the timer capsule"><span aria-hidden="true"></span></button>
  <div class="fcap-text" data-fcap-grip title="Drag to move">
    <div class="fcap-what" title="<?= e($s['label']) ?>"><?= e($s['label']) ?></div>
    <div class="fcap-clock">
      <span class="fcap-elapsed"><?= e(fmt_elapsed((int)$s['elapsed'])) ?></span>
      <span class="fcap-sub"><?= e($sub) ?><?php if ($s['left'] !== null): ?> · <span class="fcap-left"><?= e(fmt_elapsed((int)$s['left'])) ?></span> left<?php endif; ?></span>
    </div>
  </div>
  <div class="fcap-actions">
    <form method="post" action="mytasks.php" class="fcap-stop">
      <input type="hidden" name="back" value="<?= e($here) ?>">
      <button type="submit" name="timer" value="stop" class="fcap-act fcap-stopbtn" title="<?= e($stopTitle) ?>"><?= $isBreak ? 'End' : '■ Stop' ?></button>
    </form>
    <?php // A link, so it still goes to My tasks with no script. With the script it
          // opens the list of open tasks over this page instead (David, 2026-12-16:
          // "when you hit my tasks let's display a pop up listing all the open
          // tasks"); see assets/focus-capsule.js and focus_tasks.php. ?>
    <a class="fcap-act fcap-back" href="mytasks.php#timer-running" title="Your open tasks"
       aria-haspopup="dialog" aria-label="My tasks: your open tasks"><span class="fcap-long">My tasks</span><span class="fcap-short" aria-hidden="true">☰</span></a>
    <button type="button" class="fcap-act fcap-hide" data-fcap-toggle title="Hide the capsule. The clock keeps running."
            aria-label="Hide the timer capsule">–</button>
  </div>
</div>
<?php
}
