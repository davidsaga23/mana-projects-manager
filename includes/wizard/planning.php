<?php
// Wizard step 6 — estimated dates and headcount per step.
//
// This is what the review screen turns into a quota, and what the scheduler
// will later use for its first pass. Two numbers matter most:
//
//   days per item  — how long ONE shot or asset takes one person
//   headcount      — how many people are on that step
//
// Headcount is an estimate of the team, never "how many things run at once".
// Conflating the two on STFC serialised 188 shots into nine months.

function wizard_save_planning(PDO $pdo, ?array $project): string {
    $projectId = (int)$project['id'];
    $action = $_POST['action'] ?? 'save';

    // The retake allowance, editable here as well as on Basics (David,
    // 2026-08-17). It is the one project-wide number that changes every figure
    // on this screen, and walking back to step 1 to try 5% instead of 10% is
    // enough friction that nobody does it.
    //
    // Saved before the action branches, so it lands whichever button was
    // pressed — including "spread", which posts the same form.
    //
    // ⚠ THE CAP IS THE SAME 200% BASICS APPLIES, deliberately duplicated rather
    // than trusted to one screen: a mistyped 1000 would silently multiply every
    // person-day on the project by eleven, and the two entry points must not
    // disagree about what is allowed (DECISIONS, 2026-08-12).
    if (isset($_POST['retake_pct'])) {
        $r = trim((string)$_POST['retake_pct']);
        set_project_setting($pdo, $projectId, 'retake_pct',
            (string)min(200, max(0, $r === '' ? 0 : (float)$r)));
    }

    if ($action === 'spread') {
        $start = $project['start_date'] ?: date('Y-m-d');
        $end   = $project['delivery_date'];
        if (!$end) {
            throw new RuntimeException('Set a delivery date on the Basics screen first, ' .
                                       'there is nothing to spread the departments across.');
        }
        if ($end < $start) throw new RuntimeException('The delivery date is before the start date.');

        $days = working_days_list($start, $end);
        if (!$days) throw new RuntimeException('There are no working days between those dates.');

        $steps   = pipeline_steps($pdo, $projectId);
        $depsMap = step_dependencies_map($pdo, $projectId);
        $upd = $pdo->prepare('UPDATE pipeline_steps SET start_date = ?, deadline = ? WHERE id = ? AND project_id = ?');

        // Group by how deep into the graph each step sits. Everything at the same
        // depth genuinely runs at the same time, so it shares a slot — and this
        // works across chains, which per-chain clustering could not.
        $levels = workflow_levels($steps, $depsMap);
        $byLevel = [];
        foreach ($steps as $s) $byLevel[$levels[(int)$s['id']] ?? 0][] = $s;
        ksort($byLevel);

        $touched = 0;
        $n = count($days);
        $c = max(1, count($byLevel));
        $i = 0;
        foreach ($byLevel as $group) {
            $startIdx = (int)floor($n * $i / $c);
            $endIdx   = max($startIdx, (int)floor($n * ($i + 1) / $c) - 1);
            foreach ($group as $step) {
                $upd->execute([$days[$startIdx], $days[$endIdx], $step['id'], $projectId]);
                $touched++;
            }
            $i++;
        }
        flash('ok', "Spread $touched departments across $c stage" . ($c === 1 ? '' : 's') .
                    " between $start and $end. Departments that run at the same time share dates. " .
                    'Adjust anything below.');
        return wizard_url($projectId, 6);
    }

    // Matching days per item to an approved expense projection: upload, preview,
    // apply. Here since the Ideal quotas tab was removed (David, 2026-10-16), the
    // tab having edited these same boxes. See includes/ideal_match.php.
    require_once __DIR__ . '/../ideal_match.php';
    if (in_array($action, IDEAL_MATCH_ACTIONS, true)) {
        return ideal_match_post($pdo, $projectId, $action, wizard_url($projectId, 6));
    }

    // Starting this project's ideal quotas from another project's (David,
    // 2026-09-17: "We can start copying another one"), from the screen where a
    // new project's numbers are first set.
    if ($action === 'copy_ideals') {
        require_once __DIR__ . '/../standards.php';
        if (!is_admin()) {
            throw new RuntimeException('Ideal quotas are set on the business side, so only an '
                                     . 'administrator can copy them.');
        }
        copy_ideals_flash(copy_project_ideals($pdo, $projectId, (int)($_POST['copy_from_project'] ?? 0),
                                              current_user_display()));
        return wizard_url($projectId, 6);
    }

    // SUPERVISION, its own form under the steps (David, 2026-10-26). A position
    // with dates and nothing else, so it posts on its own rather than riding the
    // steps' form: saving a supervisor must not re-save every step's dates.
    if ($action === 'supervision') {
        require_once __DIR__ . '/../supervision.php';
        $r = save_supervision($pdo, $project, $_POST, current_user_display());
        foreach ($r['ok'] as $m) flash('ok', $m);
        foreach ($r['warn'] as $m) flash('warn', $m);
        if (!$r['ok'] && !$r['warn']) flash('ok', 'Nothing to save, the supervision positions were already like that.');
        return wizard_url($projectId, 6) . '#supervision';
    }

    // STUDIO DAYS (David, 2026-11-24): the leadership days this show needs, for
    // the whole show, priced at the studio day rate. Days, not money, so the
    // same people who plan the departments type it; only admins see the cost.
    if ($action === 'studio_days') {
        require_once __DIR__ . '/../studiocost.php';
        if (!studio_days_available($pdo)) {
            throw new RuntimeException('Studio days need database update 110, which has not been applied yet. Nothing was saved.');
        }
        $raw = str_replace(',', '.', trim((string)($_POST['studio_days'] ?? '')));
        if ($raw !== '' && (!is_numeric($raw) || (float)$raw < 0)) {
            throw new RuntimeException('"' . $raw . '" is not a number of days. Nothing was saved.');
        }
        $val = $raw === '' ? null : round((float)$raw, 1);
        $pdo->prepare('UPDATE projects SET studio_days = ? WHERE id = ?')->execute([$val, $projectId]);
        flash('ok', $val === null ? 'This show books no studio days now.'
                                  : 'Studio days for the whole show: ' . fmt_num($val, 1) . '.');
        return wizard_url($projectId, 6) . '#studio-days';
    }

    // A deliberate re-plan. Never automatic: the value of a baseline is that it
    // says what was believed at a particular moment, and one that silently
    // followed every edit would say nothing at all.
    if ($action === 'rebaseline') {
        // A project that was already running when baselines arrived has no
        // original to revise, and its numbers have been edited since it started.
        // Labelling that first capture "re-planned" would imply an earlier
        // estimate existed; saying so plainly keeps it from ever being read as
        // what the project actually set out with.
        $isFirst = last_baseline($pdo, $projectId) === null;
        $reason  = trim($_POST['rebaseline_reason'] ?? '');
        if ($reason === '') $reason = $isFirst ? 'first record, already running' : 're-planned';

        $n = capture_baseline($pdo, $projectId, $reason);
        flash('ok', $isFirst
            ? "Recorded today's estimates for $n department" . ($n === 1 ? '' : 's') . '. This project ' .
              'was already running, so these are current numbers rather than what it started ' .
              'with, the record says so, and future projects get a true starting estimate.'
            : "Recorded today's estimates for $n department" . ($n === 1 ? '' : 's') .
              '. The previous baseline is kept, the history now shows both, so a revision ' .
              'reads as a revision rather than replacing what came before.');
        return wizard_url($projectId, 6);
    }

    $steps = pipeline_steps($pdo, $projectId);
    $upd = $pdo->prepare(
        'UPDATE pipeline_steps
            SET start_date = ?, deadline = ?, days_per_unit = ?, coverage_pct = ?, planned_headcount = ?
          WHERE id = ? AND project_id = ?'
    );
    require_once __DIR__ . '/../standards.php';
    $perProject = ideals_per_project($pdo);
    $noteUpd = $perProject
        ? $pdo->prepare('UPDATE pipeline_steps SET days_source = ? WHERE id = ? AND project_id = ?')
        : null;
    $dpuChanges = [];
    $saved = 0; $warnings = [];
    foreach ($steps as $s) {
        $id = (int)$s['id'];
        $start    = trim($_POST['start_date'][$id] ?? '') ?: null;
        $deadline = trim($_POST['deadline'][$id] ?? '') ?: null;

        // ⚠ DAYS PER ITEM IS THIS PROJECT'S IDEAL QUOTA (David, 2026-09-17), the
        // number its schedule and its budget run on, and it reaches no other
        // project. Edited here and nowhere else since the Ideal quotas tab, which
        // edited this same number, was removed (David, 2026-10-16).
        //
        // Only an administrator changes it, as with ideal quotas everywhere since
        // 2026-08-17: the budget is built on it. The box is not drawn for anybody
        // else, and a crafted post from an editor is ignored rather than trusted.
        //
        // Before database update 034 the plan still runs on the type sheets and
        // no box is drawn at all, so the stored number is simply kept.
        $dpu = (float)($s['days_per_unit'] ?: 1);
        $dpuChanged = null;
        if ($perProject && is_admin() && isset($_POST['days_per_unit'][$id])) {
            try {
                $new = ideal_days_from_input(step_display_name($s, $steps),
                                             (string)$_POST['days_per_unit'][$id], $dpu);
                if ($new !== null) {
                    $dpuChanged = sprintf('%s %s → %s', step_display_name($s, $steps),
                                          fmt_num($dpu, 3), fmt_num($new, 3));
                    $dpu = $new;
                }
            } catch (RuntimeException $e) {
                $warnings[] = $e->getMessage();
            }
        }
        // A whole-project step has no coverage input, so it keeps whatever it has.
        $coverage = isset($_POST['coverage_pct'][$id])
            ? min(100, max(0, (float)$_POST['coverage_pct'][$id]))
            : (float)($s['coverage_pct'] ?? 100);
        $headRaw  = trim($_POST['planned_headcount'][$id] ?? '');
        // Fractional on purpose: someone splitting a week across two shows is 0.5.
        $head     = $headRaw === '' ? null : max(0, (float)$headRaw);

        if ($dpu <= 0) $dpu = 1.0;
        // The same rules the step page applies, from the same function, so the
        // two places a deadline can be edited cannot disagree about which dates
        // are allowed. See step_deadline_check().
        $check = step_deadline_check((string)$s['name'], $start, $deadline,
                                     $project['delivery_date'] ?: null);
        if ($check['refuse']) {
            $warnings[] = $check['refuse'];
            continue;
        }
        if ($check['warn']) $warnings[] = $check['warn'];
        $upd->execute([$start, $deadline, $dpu, $coverage, $head, $id, $projectId]);
        $saved++;
        // Recorded only once the row is actually written: a step refused for
        // its dates above did not change, and must not be reported as changed.
        if ($dpuChanged !== null) {
            $dpuChanges[] = $dpuChanged;
            // "Copied from FC Mobile" under a number somebody has since changed
            // would claim a source it no longer has.
            $noteUpd->execute([ideal_set_by(current_user_display()), $id, $projectId]);
        }
    }

    flash('ok', "Saved dates and headcount for $saved department" . ($saved === 1 ? '' : 's') . '.');
    if ($dpuChanges) {
        flash('ok', 'Changed days per item for ' . ideal_list($dpuChanges) . '. On this project only, '
                  . 'no other project changed.');
    }
    foreach ($warnings as $w) flash('warn', $w);

    if ($action === 'continue') return wizard_next_url($projectId, 6);
    return wizard_url($projectId, 6);
}

function wizard_render_planning(PDO $pdo, ?array $project): void {
    // Days per item on this screen is THIS PROJECT'S IDEAL QUOTA, the number the
    // plan and the budget run on, stored on the step and shared with nothing.
    //
    // It has moved twice. Until 2026-09-16 the box showed the project's own
    // estimate while the plan ran on the type sheet's ideal, so a typed 2 produced
    // a duration computed from 0.5. On 2026-09-16 the box became the type sheet's
    // ideal, and a change here reached every project of the type. On 2026-09-17
    // David made ideal quotas per project, so the box, the plan and the budget are
    // one number again, and it belongs to this show alone.
    require_once __DIR__ . '/../standards.php';
    $perProject = ideals_per_project($pdo);
    $projectId = (int)$project['id'];
    $steps = pipeline_steps($pdo, $projectId);

    if (!$steps) {
        ?>
        <p class="lead">No departments yet.</p>
        <p><a href="<?= e(wizard_url($projectId, 2)) ?>">← Add the departments first</a></p>
        <?php
        return;
    }
    ?>
    <p class="lead">Rough estimates are fine, this seeds the first timeline and the quota on
       the next screen. Everything stays editable once the project is running.</p>

    <p class="summary-line">
      Project runs <strong><?= e($project['start_date'] ?: 'not set') ?></strong>
      to <strong><?= e($project['delivery_date'] ?: 'not set') ?></strong>
      <?php if ($project['start_date'] && $project['delivery_date']): ?>
        · <?= working_days_between($project['start_date'], $project['delivery_date']) ?> working days
      <?php endif; ?>
    </p>

    <form method="post" class="inline-form">
      <input type="hidden" name="action" value="spread">
      <button type="submit" class="secondary">Spread the departments evenly across those dates</button>
      <small>A starting point: each stage gets an equal slice, and parallel departments share dates.</small>
    </form>

    <?php // Where a new project's days per item are set, so where starting from
          // another project's, or from the approved expense projection, is
          // offered. The same administrators-only rule as the boxes below. ?>
    <?php if (is_admin() && $perProject): ?>
      <?php project_ideals_copy_form($pdo, $project); ?>
      <?php require_once __DIR__ . '/../ideal_match.php'; ideal_match_render($pdo, $project, $steps); ?>
    <?php elseif (is_admin()): ?>
      <div class="flash flash-warn">
        <strong>Days per item cannot be changed until database update 034 is applied.</strong> It makes
        ideal quotas belong to each project. Until then they still come from the
        <?= e((string)$project['type']) ?> sheet shared by every <?= e((string)$project['type']) ?>
        project, so the boxes below only show them.
        <a href="migrate.php">Open the database updates →</a>
      </div>
    <?php endif; ?>

    <?php
    // What this project committed to, and how far today's numbers have moved
    // from it. Drift is not an error — plans change — but it should be a thing
    // somebody decided, not something that happened.
    $baseline = last_baseline($pdo, $projectId);
    $drift    = $baseline ? baseline_drift($pdo, $projectId) : [];
    ?>
    <div class="inline-form toggle-form">
      <?php if ($baseline): ?>
        <span>
          Starting estimate recorded
          <strong><?= e(substr((string)$baseline['captured_at'], 0, 10)) ?></strong>
          <span class="muted">(<?= e($baseline['reason']) ?>, <?= (int)$baseline['steps'] ?> departments)</span>
        </span>
      <?php else: ?>
        <span class="warn-text">No starting estimate recorded for this project yet.</span>
      <?php endif; ?>

      <form method="post"
            onsubmit="return confirm('Record today\'s estimates as a new baseline? The previous one is kept.');">
        <input type="hidden" name="action" value="rebaseline">
        <input name="rebaseline_reason" placeholder="Why, e.g. scope change" size="22">
        <button type="submit" class="secondary"><?= $baseline ? 'Re-baseline' : 'Record the starting estimate' ?></button>
      </form>

      <small>
        Editing the numbers below never changes what was recorded, that is the point.
        Comparing the two is how next project's estimates get better
        <?php if ($drift): ?>
          · <strong><?= count($drift) ?></strong> department<?= count($drift) === 1 ? '' : 's' ?>
          now differ<?= count($drift) === 1 ? 's' : '' ?> from the baseline
        <?php endif; ?>
      </small>
    </div>

    <?php if ($drift): ?>
      <details class="inline-actions">
        <summary><?= count($drift) ?> department<?= count($drift) === 1 ? '' : 's' ?>
          changed since the estimate was recorded</summary>
        <table class="review-table">
          <tr><th>Department</th><th>What changed</th></tr>
          <?php foreach ($drift as $d): ?>
            <tr>
              <td class="wf-name">
                <span class="dot" style="background:<?= e($d['step']['color'] ?: '#ccc') ?>"></span>
                <?= e($d['step']['name']) ?>
              </td>
              <td class="muted small">
                <?php
                $labels = ['days_per_unit' => 'days per item', 'coverage_pct' => 'covers',
                           'planned_headcount' => 'people'];
                $bits = [];
                foreach ($labels as $key => $label) {
                    if (!isset($d[$key])) continue;
                    [$was, $now] = $d[$key];
                    $bits[] = $label . ': ' . ($was === null ? '—' : fmt_num($was))
                            . ' → ' . ($now === null ? '—' : fmt_num($now));
                }
                echo e(implode(' · ', $bits));
                ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </table>
        <p class="muted small">
          Nothing here is wrong, plans move. Re-baseline when the change is a decision you want
          recorded, and leave it when you are still adjusting.
        </p>
      </details>
    <?php endif; ?>

    <?php
    // A step scoped to an asset type that is ALSO spelled another way counts only
    // its own spelling. That is where this screen's "1.0 Environment assets"
    // against seven environments came from, and nothing here said so.
    $similar = similar_asset_types($pdo, $projectId);
    $scoped  = [];
    foreach ($steps as $s) {
        $t = $s['applies_to_asset_type'] ?? '';
        if ($t !== '') $scoped[mb_strtolower(trim($t))] = $t;
    }
    foreach ($similar as $spellings):
        // Only worth raising here if a step actually points at one of them.
        $hit = null;
        foreach (array_keys($spellings) as $name) {
            if (isset($scoped[mb_strtolower(trim((string)$name))])) { $hit = (string)$name; break; }
        }
        if ($hit === null) continue;
        $others = array_diff_key($spellings, [$hit => true]);
        $missed = array_sum($others);
    ?>
      <div class="flash flash-warn">
        A department is scoped to <strong>"<?= e($hit) ?>"</strong>, but
        <strong><?= $missed ?></strong> asset<?= $missed === 1 ? ' is' : 's are' ?> typed
        <?= e(implode(' or ', array_map(function ($n) { return '"' . $n . '"'; }, array_keys($others)))) ?>
        instead, so <?= $missed === 1 ? 'it is' : 'they are' ?> not counted in the work below,
        and every date and headcount here is short by that much.
        <a href="<?= e(wizard_url($projectId, 5)) ?>">Fix it on the Assets screen →</a>
      </div>
    <?php endforeach; ?>

    <?php $estimates = project_estimates($pdo, $projectId); ?>
    <form method="post">
      <button type="submit" name="action" value="save" hidden></button>
      <?php $retakePct = project_retake_pct($pdo, $projectId); ?>
      <?php
      // ⚠ THE HOLIDAYS HAVE TO REACH THE BROWSER, or this screen lies.
      //
      // working_days_between() on the server subtracts non_working_days; the
      // live check in wizard.js only skipped weekends. So every window spanning
      // a studio holiday showed MORE available days here than the scheduler
      // would use — "1 is enough" on a plan the server thinks is short. The
      // error was always in the OPTIMISTIC direction, which is exactly what the
      // 2026-08-12 calendar entry calls the worst one for a deadline.
      //
      // Passed as a plain comma-separated list rather than JSON: it is a set of
      // dates, and a script block would be a second thing to keep in step.
      $holidayList = implode(',', array_keys(non_working_days($pdo)));
      ?>
      <?php
      // Above the table because it applies to every row in it. Everything below
      // — the minimum, the duration, the crew a date needs — moves when this
      // moves, which is exactly why it belongs where the effect is visible.
      ?>
      <p class="retake-bar">
        <label for="retake-pct"><strong>Retake allowance</strong></label>
        <input type="number" id="retake-pct" name="retake_pct" min="0" max="200" step="any"
               value="<?= e(fmt_num($retakePct)) ?>"> %
        <span class="muted small">
          added to the time each item takes, never to the number of items, 22 assets are still
          22 assets after a revision, they just take longer. Every figure below includes it, and
          the <strong>Retakes</strong> column shows what it comes to in days.
        </span>
        <?php // Export (David, 2026-10-26). Built in the browser by wizard.js from
              // the table as it stands, because most of its figures are worked out
              // there as you type: a server-side export would miss them, or
              // disagree with the screen the moment a box was changed. ?>
        <button type="button" class="secondary planning-export"
                data-filename="<?= e(($project['code'] ?: 'project') . '_planning_' . date('Y-m-d') . '.csv') ?>">Export ↓</button>
      </p>

      <table class="planning-table" id="planning-table" data-today="<?= e(date('Y-m-d')) ?>"
             data-retake="<?= e(fmt_num($retakePct)) ?>"
             data-holidays="<?= e($holidayList) ?>">
        <?php
        // ⚠ WIDTHS ONLY BIND UNDER table-layout: fixed, which the stylesheet sets
        // for this table. With the default `auto` a browser reads `width` as a
        // suggestion and then ignores it in favour of the content — which is why
        // squeezing one column and widening another had no visible effect until
        // this colgroup existed.
        //
        // Twelve percentages, summing to 100. Tuned to David's reading of the
        // screen (2026-08-17): Step, Work and Days-per-item give space up;
        // Retakes, Duration and the verdict take it. Changing one means changing
        // another — that is the point of percentages, and the reason the sum is
        // written down here rather than discovered by trial.
        //
        //   Step 9 · Covers 6 · Work 6 · Dates 11 · Days 6 · Days/item 10 · People 5
        //   Minimum 8 · Retakes 9 · Duration 9 · Enough? 12 · Ideal 9
        //
        // Days (2026-10-21) took its 6 from "Is that enough?", the widest column.
        ?>
        <colgroup>
          <col style="width:9%">   <?php // Step ?>
          <col style="width:6%">   <?php // Covers ?>
          <col style="width:6%">   <?php // Work ?>
          <col style="width:11%">  <?php // Dates ?>
          <col style="width:6%">   <?php // Business days between the dates ?>
          <col style="width:10%">  <?php // Days per item: the number, and whose it is ?>
          <col style="width:5%">   <?php // People ?>
          <col style="width:8%">   <?php // Minimum ?>
          <col style="width:9%">   <?php // Retakes ?>
          <col style="width:9%">   <?php // Duration ?>
          <col style="width:12%">  <?php // Is that enough? ?>
          <col style="width:9%">   <?php // Ideal ?>
        </colgroup>
        <thead>
        <tr>
          <th>Department</th>
          <th title="How much of its scope this department actually touches. FX might only land on a third of the running time.">Covers</th>
          <th title="The amount of work the quota is calculated from, after the coverage percentage is applied.">Work</th>
          <?php // Two date columns became one, stacked. A native date input cannot
                // be made much narrower than the text it holds, so two of them side
                // by side were ~250px of the table's width for two values that are
                // always read together. Stacked they cost one column and a little
                // height — which is the trade this whole screen now makes. ?>
          <th>Dates<div class="muted small">start / deadline</div></th>
          <th title="The business days from the start date to the deadline, both days counted. Weekends and studio holidays are left out.">Business days<div class="muted small">start to deadline</div></th>
          <th title="This project's ideal quota: how long one shot or asset takes one person when the work is done properly. The schedule and the budget run on it, and it belongs to this project alone. Decimals are fine, 0.5 is half a day. On a department measured in seconds this is days per SECOND of footage.">Days per item<div class="muted small">this project's ideal</div></th>
          <th title="How many people are in this department. Decimals are fine, 2.5 means someone is half-time.">People</th>
          <?php // The header and its cells are two lists kept in step by hand, and
                // nothing warns when they drift: from 2026-08-17 until David spotted
                // it, two of these headings sat over each other's figures. ?>
          <?php // Minimum and Ideal are deliberately in the SAME unit and worded the
                // same way, because the whole point is reading one against the
                // other. Days per item gets its own column rather than being crammed
                // under the ideal in a second unit — two numbers in one cell is what
                // made "0.3 d" read as a duration. ?>
          <?php
          // WHAT THE DATES DEMAND first, then a rule, then WHAT THE WORK TAKES.
          //
          // Everything left of the separator is the plan as drawn: the dates, the
          // people, and whether they cover the work. Right of it is the ideal's
          // pace, the same number as the Days per item box turned into items per
          // person per day, so the two can be read against each other.
          ?>
          <th title="The arithmetic quota: what one person must finish each day for this department to hit its deadline. Derived from the work, the dates and the people, not editable.">Minimum<div class="muted small">per person / day</div></th>
          <?php // Retakes sits BEFORE Duration because it is one of the things the
                // duration is made of: work, plus the allowance, divided by people.
                // Reading it after the total it feeds is reading the sum before its
                // parts. ?>
          <th title="What the retake allowance adds to this department, in days. The percentage above, converted.">Retakes<div class="muted small">in days</div></th>
          <th title="How long the department takes at these settings: the work divided by the people on it, retakes included. The line under it compares that against the working days between this department's own start and deadline, this is a plan, so it is judged on the window you gave it, not on how much of that window has gone.">Duration<div class="muted small">at these settings</div></th>
          <th>Is that enough?</th>
          <th class="col-sep" title="The pace this project's ideal quota implies, in the same unit as the Minimum column, so the two can be compared directly. Red when it cannot keep up with the deadline.">Ideal<div class="muted small">per person / day</div></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($steps as $s): $id = (int)$s['id'];
              $work = step_work_units($pdo, $projectId, $s, $estimates); ?>
        <?php
        // data-units is the FULL scope; coverage is applied by the live check
        // from the input beside it, so the two never double up. Keep the closing
        // tag on its own line: a closing PHP tag written inside a one-line
        // comment still ends PHP mode (lesson 9 in START_HERE).
        ?>
        <?php
        // The number the plan runs on for this step, as a data attribute so the
        // live check can use it on rows that have no box to read: anybody who is
        // not an administrator, and everybody before update 034. Rendering the
        // verdict server-side would only be right until the first keystroke.
        $rowDays = effective_days_per_unit($pdo, $projectId, $s);
        $canEditDays = $perProject && is_admin();
        ?>
        <tr data-units="<?= e(fmt_num($work['units_raw'] ?? $work['units'], 3)) ?>"
            data-label="<?= e($work['label']) ?>"
            data-estimated="<?= !empty($work['estimated']) ? '1' : '0' ?>"
            data-ideal="<?= e(fmt_num($rowDays, 4)) ?>">
          <?php // The scope goes on its own line under the name rather than beside
                // it. "Concept Character assets" on one unbreakable line is what
                // made this column wide enough to push the table off the screen;
                // stacked, the column needs the width of the longer of the two. ?>
          <td class="wf-name">
            <span class="dot" style="background:<?= e($s['color'] ?: '#ccc') ?>"></span><?= e($s['name']) ?>
            <div class="muted small step-scope"><?= e(applies_to_phrase($s['applies_to'], $s['applies_to_asset_type'] ?? null)) ?><?= $s['tracks_seconds'] ? ' · seconds' : '' ?></div>
          </td>
          <td>
            <?php // Coverage is for shots and assets. Half an animatic is not a
                  // thing, for the whole show or for one episode (2026-12-14). ?>
            <?php if (in_array($s['applies_to'], DELIVERABLE_SCOPES, true)): ?>
              <span class="muted">—</span>
            <?php else: ?>
              <span class="pct-field">
                <input type="number" name="coverage_pct[<?= $id ?>]" min="0" max="100" step="any"
                       value="<?= e(fmt_num($s['coverage_pct'] ?? 100)) ?>">%
              </span>
            <?php endif; ?>
          </td>
          <?php
          /* What the quota is actually computed from. Recalculated live as the
             coverage beside it changes. */
          ?>
          <td class="work-cell">
            <strong><?= e(fmt_rate((float)$work['units'])) ?></strong>
            <span class="muted"><?= e($work['label']) ?></span>
            <?php if (($work['coverage'] ?? 1) < 1): ?>
              <div class="muted small">of <?= e(fmt_rate((float)($work['units_raw'] ?? 0))) ?></div>
            <?php endif; ?>
            <?php if (!empty($work['estimated'])): ?>
              <div><span class="est-tag">est.</span></div>
            <?php endif; ?>
          </td>
          <td class="date-pair">
            <input type="date" name="start_date[<?= $id ?>]" value="<?= e($s['start_date'] ?? '') ?>"
                   title="Starts">
            <input type="date" name="deadline[<?= $id ?>]" value="<?= e($s['deadline'] ?? '') ?>"
                   title="Deadline">
          </td>
          <?php // Filled by wizard.js from the two dates beside it, as they change. ?>
          <td class="span-days"><span class="muted">—</span></td>
          <?php /* step="any" rather than a fixed increment — real estimates land on
                   awkward numbers like 1.5 days or 2.5 people, and the browser
                   should not reject them. */ ?>
          <?php /* A step measured in seconds is measured in seconds here too: this
                    is days per SECOND of footage, not per shot. The quota has always
                    read it that way; the scheduler now turns it into dates, where
                    getting it backwards is the difference between a two-day task and
                    a twenty-day one. */ ?>
          <td class="dpu-cell">
            <?php
            // ⚠ RENDERED AT THE COLUMN'S FULL THREE DECIMALS. Shown rounded, 0.125
            // would post back as 0.13, and simply saving the page would rewrite a
            // number nobody touched. The server also ignores anything within a
            // thousandth, see ideal_days_from_input().
            $dpuVal = fmt_num($rowDays, 3);
            $note = ideal_source_note($s);
            if ($canEditDays): ?>
              <input type="number" name="days_per_unit[<?= $id ?>]" step="any" min="0.001"
                     value="<?= e($dpuVal) ?>">
            <?php else: ?>
              <strong class="ideal-readonly"><?= e($dpuVal) ?></strong>
            <?php endif; ?>
            <?php if (!$perProject): ?>
              <div class="dpu-source is-studio"><?= e((string)$project['type']) ?> sheet, until update 034</div>
            <?php elseif ($note !== ''): ?>
              <?php // Where the number came from: copied from another project, carried
                    // over from the type sheet when quotas became per project, or set
                    // by somebody on a date. ?>
              <div class="dpu-source"><?= e($note) ?></div>
            <?php elseif (!is_admin()): ?>
              <div class="dpu-source">set by an administrator</div>
            <?php endif; ?>
            <?php if ($s['tracks_seconds']): ?>
              <div class="muted small">per second</div>
            <?php endif; ?>
            <?php
            // ⚠ THIS FIELD IS DAYS PER ITEM, AND IT READS BACKWARDS TO PEOPLE.
            // 0.25 is a QUARTER OF A DAY each, not four days each — and it was
            // misread that way twice before this hint existed. The reciprocal is
            // filled in live by wizard.js, in the same words the Minimum and
            // Ideal columns use, so the two readings sit together.
            ?>
            <div class="muted small dpu-hint"></div>
          </td>
          <td><input type="number" name="planned_headcount[<?= $id ?>]" min="0" step="any"
                     value="<?= e(fmt_num($s['planned_headcount'])) ?>"
                     placeholder="—"></td>
          <?php // Filled by wizard.js, like the duration and the verdict beside
                // it — all three are recalculated as you type. ?>
          <td class="minimum"><span class="muted">—</span></td>
          <td class="retake-days"><span class="muted">—</span></td>
          <td class="duration"><span class="muted">—</span></td>
          <td class="verdict"><span class="muted">—</span></td>
          <?php // Filled by wizard.js in exactly the format the Minimum cell uses,
                // so the two read as the same kind of number rather than as two
                // different measurements. Rendering it server-side would only be
                // right until the first keystroke — the unit label follows the
                // Work column, which the coverage box can change. ?>
          <td class="ideal-cell col-sep"><span class="muted">&mdash;</span></td>

        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>

      <div class="actions">
        <button type="submit" name="action" value="save" class="secondary">Save and stay here</button>
        <span class="hint">keeps your changes, leaves you on this screen</span>
        <span class="spacer"></span>
        <button type="submit" name="action" value="continue">Save and continue →</button>
      </div>
    </form>

    <p class="muted small">
      The check updates as you type, nothing is saved until you press a button. The daily
      rate is what the <em>whole team</em> must finish to hit the date; it doesn't fall when
      you add people, only each person's share does.
    </p>

    <?php wizard_render_supervision($pdo, $project); ?>
    <?php wizard_render_studio_days($pdo, $project); ?>

    <script src="assets/wizard.js<?= asset_ver('wizard.js') ?>"></script>
    <?php
}

/**
 * The Supervision table under the steps: Anim Sup, CG Sup, anybody the show pays
 * for a stretch of dates with no quota (David, 2026-10-26). A title and two dates,
 * nothing else; Staffing says who, the Finance screen says what it costs.
 */
function wizard_render_supervision(PDO $pdo, array $project): void {
    require_once __DIR__ . '/../supervision.php';
    $projectId = (int)$project['id'];
    ?>
    <h3 id="supervision" class="crew-dept-head">Supervision</h3>
    <p class="muted small">
      Positions with no quota and no hands-on work: Art direction, an Anim Sup, a CG Sup. They are
      never scheduled. Each person becomes a position on
      <a href="crew.php?project=<?= $projectId ?>">Staffing</a>, a line on the expense projection
      and a card in the Budget pool, costed at their <strong>days</strong>; leave Days empty to count
      the working days between the two dates. David, Tim and Renata go in Studio days below.
    </p>
    <?php if (!supervision_available($pdo)): ?>
      <div class="flash flash-warn">
        Supervision positions need database update 068.
        <?= is_admin() ? '<a href="migrate.php">Open the database updates →</a>' : 'Ask an administrator to apply it.' ?>
      </div>
      <?php return; ?>
    <?php endif; ?>
    <?php $positions = supervision_positions($pdo, $projectId);
          $hasDays = column_exists($pdo, 'supervision_positions', 'days'); ?>
    <form method="post">
      <input type="hidden" name="action" value="supervision">
      <table class="review-table supervision-table">
        <tr>
          <th>Position</th><th>Start</th><th>End</th>
          <?php if ($hasDays): ?><th title="Days this person's work is counted for on this show. Empty: the working days between the dates.">Days</th><?php endif; ?>
          <th title="Weekends and studio holidays left out, both dates counted.">Counted</th>
          <th>Who</th><th></th>
        </tr>
        <?php foreach ($positions as $p): $id = (int)$p['id']; $days = supervision_days($p); ?>
          <tr>
            <td><input name="title[<?= $id ?>]" value="<?= e($p['title']) ?>" maxlength="120" required
                       aria-label="Position title"></td>
            <td><input type="date" name="start_date[<?= $id ?>]" value="<?= e($p['start_date'] ?? '') ?>"
                       aria-label="Start"></td>
            <td><input type="date" name="end_date[<?= $id ?>]" value="<?= e($p['end_date'] ?? '') ?>"
                       aria-label="End"></td>
            <?php if ($hasDays): ?>
              <td><input name="days[<?= $id ?>]" inputmode="decimal" style="width:70px" aria-label="Days"
                         value="<?= $p['days'] !== null ? e(fmt_num($p['days'], 1)) : '' ?>" placeholder="dates"></td>
            <?php endif; ?>
            <td class="num"><?= $days > 0 ? e(fmt_num($days, 1)) . ' days' : '<span class="warn-text small">set days or both dates</span>' ?></td>
            <td>
              <?php if ((int)$p['is_placeholder'] === 1): ?>
                <span class="slot-state slot-state-nobody">Nobody yet</span>
              <?php else: ?>
                <?= e($p['name']) ?>
              <?php endif; ?>
            </td>
            <td><label class="small"><input type="checkbox" name="remove[<?= $id ?>]" value="1"> remove</label></td>
          </tr>
        <?php endforeach; ?>
        <tr>
          <td><input name="new_title" maxlength="120" placeholder="e.g. Anim Sup" aria-label="New position title"></td>
          <td><input type="date" name="new_start" value="<?= e($project['start_date'] ?? '') ?>" aria-label="New position start"></td>
          <td><input type="date" name="new_end" value="<?= e($project['delivery_date'] ?? '') ?>" aria-label="New position end"></td>
          <?php if ($hasDays): ?>
            <td><input name="new_days" inputmode="decimal" style="width:70px" placeholder="dates" aria-label="New position days"></td>
          <?php endif; ?>
          <td class="small" colspan="3"><label>People <input type="number" name="new_people" min="1" max="20" value="1" style="width:60px"></label>
            <span class="muted">each one a position of its own</span></td>
        </tr>
      </table>
      <div class="actions">
        <button type="submit" class="secondary">Save supervision</button>
      </div>
    </form>
    <?php
}

/**
 * Studio days: the leadership time (David, Tim, Renata) this show needs, in days,
 * for the whole show (David, 2026-11-24). Their logged time draws it down on the
 * Budget pool and logging past it is over budget. Production sees and types the
 * days; the studio day rate and the cost are shown to administrators only.
 */
function wizard_render_studio_days(PDO $pdo, array $project): void {
    require_once __DIR__ . '/../studiocost.php';
    $projectId = (int)$project['id'];
    ?>
    <h3 id="studio-days" class="crew-dept-head">Studio days</h3>
    <p class="muted small">
      Leadership time this show needs (David, Tim and Renata), in days, for the whole show. Their logged
      time draws it down on the Budget pool; logging past it shows as over budget.
    </p>
    <?php if (!studio_days_available($pdo)): ?>
      <div class="flash flash-warn">
        Studio days need database update 110.
        <?= is_admin() ? '<a href="migrate.php">Open the database updates →</a>' : 'Ask an administrator to apply it.' ?>
      </div>
      <?php return; ?>
    <?php endif; ?>
    <?php
    $days = project_studio_days($pdo, $projectId);
    $line = (can_see_money() && $days) ? studio_projection_line($pdo, $project) : null;
    ?>
    <form method="post" class="inline-form">
      <input type="hidden" name="action" value="studio_days">
      <label>Studio days for the whole show
        <input name="studio_days" inputmode="decimal" style="width:90px"
               value="<?= $days !== null ? e(fmt_num($days, 1)) : '' ?>" placeholder="none"></label>
      <button type="submit" class="secondary">Save studio days</button>
      <?php if ($line && $line['priced']): ?>
        <span>× <strong><?= e(fmt_money_plain((float)$line['rate'], 'USD')) ?></strong> studio day rate
          = <strong><?= e(fmt_money_plain((float)$line['planned_cost'], 'USD')) ?></strong>
          <span class="admin-only-tag">administrators only</span></span>
      <?php elseif ($line && !$line['set_up']): ?>
        <span class="warn-text small">The studio day rate needs finance update 20.</span>
      <?php elseif ($line): ?>
        <span class="warn-text small">No studio costs yet: add them on <a href="finance.php#studio-costs">Studio finances</a>.</span>
      <?php endif; ?>
    </form>
    <?php if ($line && $line['priced'] && $line['unpriced_days'] > 0.05): ?>
      <p class="warn-text small"><?= e(fmt_num($line['unpriced_days'], 1)) ?> of these days fall in
        <?= e($line['unpriced_text']) ?>, when Studio finances has no fixed costs, so they are not priced and the
        cost above leaves them out. Check <a href="finance.php#studio-costs">Studio finances</a> for those months:
        a cost may have been ended.</p>
    <?php endif; ?>
    <?php if ($line && $line['priced'] && count($line['spread']) > 1): ?>
      <p class="muted small">Spread over the show's working days:
        <?php $bits = [];
              foreach ($line['spread'] as $ym => $d) $bits[] = date('M Y', strtotime($ym . '-01')) . ' ' . fmt_num($d, 1);
              echo e(implode(' · ', $bits)); ?>
      </p>
    <?php elseif ($line && !$line['dated']): ?>
      <p class="warn-text small">The show has no start or delivery date, so the days are priced at this month's rate.</p>
    <?php endif; ?>
    <?php
}
