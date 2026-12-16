<?php
// The DAYS OFF tab's body, drawn by bookings.php after includes/days_off/prepare.php
// has worked out every variable used here. See that file for the why.
?>
<link rel="stylesheet" href="assets/days_off.css<?= asset_ver('days_off.css') ?>">

<p class="do-lead"><strong><?= e($first->format('F Y')) ?>.</strong>
  <?php if ($mayEdit): ?>
    Every person's days away, a month at a time. <strong>Drag across a person's days</strong> to add
    days off, or <strong>click a day off</strong> to change or remove it. Public holidays belong on the
    studio <a href="calendar.php">Calendar</a>, which closes the day for everyone; they show here in grey.
    The scheduler plans around these days <strong>the next time the schedule is run</strong>, and a
    day off is never counted as a missing time log.
  <?php elseif ($seeAll): ?>
    Every person's days away, a month at a time. Production enters them; ask them if one is missing
    or wrong.
  <?php else: ?>
    Your days away, a month at a time. A day off is never counted as a missing time log. Production
    enters them; ask them to add or change one.
  <?php endif; ?>
</p>

<?php if (!$available): ?>
  <div class="empty-state">
    <h2>Not switched on yet</h2>
    <p>The database update for days off (migration 060) has not been applied yet.
      <?php if (is_admin()): ?><a href="migrate.php">Apply it on Migrations</a>.<?php endif; ?></p>
  </div>
<?php else: ?>

<?php // ---- REQUESTS waiting for an answer (David, 2026-11-16: "New requests
      // should be available in bookings"). At the top, whatever the filters,
      // so none waits unseen. Approve writes the day off; decline can say why. ?>
<?php if ($requestsOn && $seeAll): ?>
  <div class="person-panel do-requests" id="requests">
    <h3>Requests <span class="muted">· <?= count($pendingRequests) + count($pendingCarry) ?> waiting</span></h3>
    <?php if (!$pendingRequests && !$pendingCarry): ?>
      <p class="muted small">Nobody is waiting for an answer. Requests made on Home appear here, and Production
        and administrators are told in the bell and by email.</p>
    <?php endif; ?>
    <?php if ($pendingRequests): ?>
      <table class="review-table">
        <thead><tr><th>Person</th><th>Days</th><th class="num">Working days</th><th>Reason</th>
          <?php if ($ptoOn): ?><th>Balance</th><?php endif; ?><th>Asked</th>
          <?php if ($mayEdit): ?><th>Answer</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($pendingRequests as $r): ?>
          <tr id="req-<?= (int)$r['id'] ?>">
            <td><a href="person.php?id=<?= (int)$r['crew_id'] ?>#days-off"><?= e((string)$r['name']) ?></a></td>
            <td>
              <a href="<?= e($selfQuery(['m' => substr((string)$r['from_date'], 0, 7)])) ?>#doGrid"><?= e(day_off_range_phrase((string)$r['from_date'], (string)$r['to_date'])) ?></a>
            </td>
            <td class="num"><?= working_days_between((string)$r['from_date'], (string)$r['to_date']) ?></td>
            <td><span class="do-chip do-k-<?= days_off_kind((string)($r['reason'] ?? ''), $r['kind'] ?? null) ?>"><?= e((string)($r['reason'] ?? '') !== '' ? (string)$r['reason'] : 'Day off') ?></span></td>
            <?php if ($ptoOn):
                  // What it would use, and what is left (approved days only),
                  // for each year it touches. Warn, never block: the approver decides.
                  $rKind = ($r['kind'] ?? '') === 'sick' ? 'sick' : 'pto';
                  $rYears = pto_days_by_year($pdo, (string)$r['from_date'], (string)$r['to_date']); ?>
              <td class="small">
                <?php $shown = false;
                      foreach ($rYears as $y => $n): $b = pto_balance($pdo, (int)$r['crew_id'], $y); if (!$b) continue; $shown = true;
                        $left = $rKind === 'sick' ? $b['sick_left'] : $b['pto_left'];
                        $of = $rKind === 'sick' ? $b['sick_allowance'] : $b['pto_total']; ?>
                  <div><strong><?= e(pto_kind_label($rKind, 2)) ?></strong> <?= (int)$y ?>: <?= (int)$left ?> of <?= (int)$of ?> left<?php
                    if ($n > $left): ?> <span class="do-state do-state-declined" title="Approving is still allowed">over by <?= (int)($n - max(0, $left)) ?></span><?php endif; ?></div>
                <?php endforeach;
                      if (!$shown): ?><span class="muted"><?= pto_is_salaried($pdo, (int)$r['crew_id']) ? 'Not counted yet' : 'Not salaried' ?></span><?php endif; ?>
              </td>
            <?php endif; ?>
            <td class="muted small"><?= e(date('j M', strtotime((string)$r['requested_at']))) ?></td>
            <?php if ($mayEdit): ?>
              <td class="do-answer">
                <form method="post" style="display:inline">
                  <input type="hidden" name="action" value="approve">
                  <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                  <?= days_off_keep_fields($month, $show, $dept) ?>
                  <button type="submit" class="row-btn">Approve</button>
                </form>
                <details class="do-decline">
                  <summary class="row-btn row-btn-danger">Decline</summary>
                  <form method="post" class="stack">
                    <input type="hidden" name="action" value="decline">
                    <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                    <?= days_off_keep_fields($month, $show, $dept) ?>
                    <label>Why <span class="muted small">(optional, <?= e((string)$r['name']) ?> sees it)</span>
                      <input name="note" maxlength="255" placeholder="e.g. That's delivery week, can we move it?"></label>
                    <div class="actions"><button type="submit" class="row-btn row-btn-danger">Decline request</button></div>
                  </form>
                </details>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <?php // ---- Carrying unused PTO into next year (David, 2026-12-09). ?>
    <?php if ($pendingCarry): ?>
      <h4 class="do-subhead">Carry PTO into next year</h4>
      <table class="review-table">
        <thead><tr><th>Person</th><th class="num">Days</th><th>From → to</th><th>PTO left now</th><th>Asked</th>
          <?php if ($mayEdit): ?><th>Answer</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($pendingCarry as $c): $cb = pto_balance($pdo, (int)$c['crew_id'], (int)$c['from_year']); ?>
          <tr>
            <td><a href="person.php?id=<?= (int)$c['crew_id'] ?>#days-off"><?= e((string)$c['name']) ?></a></td>
            <td class="num"><?= (int)$c['days'] ?></td>
            <td><?= (int)$c['from_year'] ?> → <?= (int)$c['from_year'] + 1 ?></td>
            <td class="small"><?php if ($cb): ?><?= (int)$cb['pto_left'] ?> of <?= (int)$cb['pto_total'] ?><?php
                if ((int)$c['days'] > $cb['pto_left']): ?> <span class="do-state do-state-declined">more than is left</span><?php endif;
              else: ?><span class="muted">—</span><?php endif; ?></td>
            <td class="muted small"><?= e(date('j M', strtotime((string)$c['requested_at']))) ?></td>
            <?php if ($mayEdit): ?>
              <td class="do-answer">
                <form method="post" style="display:inline">
                  <input type="hidden" name="action" value="approve_carry">
                  <input type="hidden" name="carry_id" value="<?= (int)$c['id'] ?>">
                  <?= days_off_keep_fields($month, $show, $dept) ?>
                  <button type="submit" class="row-btn">Approve</button>
                </form>
                <details class="do-decline">
                  <summary class="row-btn row-btn-danger">Decline</summary>
                  <form method="post" class="stack">
                    <input type="hidden" name="action" value="decline_carry">
                    <input type="hidden" name="carry_id" value="<?= (int)$c['id'] ?>">
                    <?= days_off_keep_fields($month, $show, $dept) ?>
                    <label>Why <span class="muted small">(optional, <?= e((string)$c['name']) ?> sees it)</span>
                      <input name="note" maxlength="255"></label>
                    <div class="actions"><button type="submit" class="row-btn row-btn-danger">Decline request</button></div>
                  </form>
                </details>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <?php if ($ptoOn): ?>
      <p class="muted small">Salaried people have <?= (int)$ptoSet['pto'] ?> PTO days and <?= (int)$ptoSet['sick'] ?> sick days a
        year, counted in working days from <?= e(date('j M Y', strtotime($ptoSet['count_from']))) ?> and reset every
        1 January. A day off marked Sick is a sick day, Course counts as neither, anything else is PTO. Going over
        is allowed; the balance just shows it. PTO is asked at least <?= (int)$ptoSet['notice'] ?> days ahead; a sick
        day needs no approval and appears here at once, with its reason. Days you enter here yourself follow
        neither rule.</p>
      <?php if (is_admin()): ?>
        <details class="do-pto-settings">
          <summary class="small">Change the allowance</summary>
          <form method="post" class="row">
            <input type="hidden" name="action" value="pto_settings">
            <?= days_off_keep_fields($month, $show, $dept) ?>
            <label>PTO days a year <input type="number" name="pto_days_per_year" min="0" max="60" value="<?= (int)$ptoSet['pto'] ?>"></label>
            <label>Sick days a year <input type="number" name="sick_days_per_year" min="0" max="60" value="<?= (int)$ptoSet['sick'] ?>"></label>
            <label>PTO days that can be carried over <input type="number" name="pto_carry_max" min="0" max="30" value="<?= (int)$ptoSet['carry_max'] ?>"></label>
            <label>Days ahead PTO must be asked <input type="number" name="pto_min_notice_days" min="0" max="120" value="<?= (int)$ptoSet['notice'] ?>"></label>
            <button type="submit" class="secondary">Save</button>
          </form>
        </details>
      <?php endif; ?>
    <?php endif; ?>
  </div>
<?php endif; ?>

<form method="get" action="bookings.php" class="do-toolbar">
  <input type="hidden" name="tab" value="days-off">
  <span class="do-nav">
    <a class="button secondary zoom-btn" href="<?= e($selfQuery(['m' => $prevMonth])) ?>" title="Previous month">‹</a>
    <a class="button secondary" href="<?= e($selfQuery(['m' => date('Y-m')])) ?>">Today</a>
    <a class="button secondary zoom-btn" href="<?= e($selfQuery(['m' => $nextMonth])) ?>" title="Next month">›</a>
    <input type="month" name="m" value="<?= e($month) ?>" aria-label="Month" onchange="this.form.submit()">
  </span>
  <?php if ($seeAll): ?>
    <label class="inline">Show
      <select name="show" onchange="this.form.submit()">
        <option value="any"<?= $show === 'any' ? ' selected' : '' ?>>Everybody on a show</option>
        <?php foreach ($projects as $p): ?>
          <option value="<?= (int)$p['id'] ?>"<?= $show === (string)$p['id'] ? ' selected' : '' ?>><?= e($p['code'] . ' · ' . $p['name']) ?></option>
        <?php endforeach; ?>
        <option value="all"<?= $show === 'all' ? ' selected' : '' ?>>Everybody in Anima</option>
      </select></label>
    <?php if ($hasDept): ?>
      <label class="inline">Department
        <select name="dept" onchange="this.form.submit()"<?= filter_select_attrs($dept, '') ?>>
          <option value="">All</option>
          <?php foreach (crew_departments($pdo) as $dname): ?>
            <option value="<?= e($dname) ?>"<?= filter_sel($dept, $dname) ?>><?= e($dname) ?></option>
          <?php endforeach; ?>
        </select></label>
    <?php endif; ?>
  <?php endif; ?>
  <noscript><button type="submit" class="secondary">Show</button></noscript>
  <span class="do-legend">
    <span class="do-key do-k-holiday"></span>Holiday
    <span class="do-key do-k-sick"></span>Sick
    <span class="do-key do-k-personal"></span>Personal
    <span class="do-key do-k-course"></span>Course
    <span class="do-key do-k-other"></span>Other
    <span class="do-key do-k-closed"></span>Weekend
    <span class="do-key do-k-pubhol"></span>Public holiday
    <?php if ($requestsOn): ?><span class="do-key do-key-requested"></span>Asked for, not approved<?php endif; ?>
  </span>
</form>

<?php if (!$people): ?>
  <div class="empty-state">
    <?php if (!$seeAll): ?>
      <h2>No person linked to your login</h2>
      <p>Your login is not linked to a person in Anima yet, so there are no days off to show. Ask Production.</p>
    <?php else: ?>
      <h2>Nobody to show</h2>
      <p>Nobody matches these filters. Try <a href="<?= e($selfQuery(['show' => 'all', 'dept' => ''])) ?>">everybody in Anima</a>.</p>
    <?php endif; ?>
  </div>
<?php else: ?>

<div class="do-wrap">
  <table class="do-grid<?= $mayEdit ? ' is-editable' : '' ?>" id="doGrid">
    <thead>
      <tr>
        <th class="do-name">Person</th>
        <?php foreach ($days as $d): ?>
          <th class="do-day<?= $d['weekend'] || $d['holiday'] ? ' is-closed' : '' ?><?= $d['holiday'] && !$d['weekend'] ? ' is-holiday' : '' ?><?= $d['today'] ? ' is-today' : '' ?>"
              <?= $d['holiday'] ? 'title="' . e($d['holiday']) . '"' : '' ?>>
            <span class="do-dow"><?= e($d['dow']) ?></span><?= $d['num'] ?>
          </th>
        <?php endforeach; ?>
        <th class="do-total num" title="Working days off this month">Off</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($people as $p):
        $pid = (int)$p['id'];
        // date => the absence covering it (the latest-starting one, if two overlap)
        $byDay = [];
        foreach ($absences[$pid] ?? [] as $a) {
            for ($d = new DateTime(max($a['from'], $monthStart)), $i = 0;
                 $i < 40 && $d->format('Y-m-d') <= min($a['to'], $monthEnd); $d->modify('+1 day'), $i++) {
                $byDay[$d->format('Y-m-d')] = $a;
            }
        }
        $offCount = 0;
    ?>
      <tr data-crew="<?= $pid ?>" data-name="<?= e($p['name']) ?>">
        <th class="do-name" scope="row">
          <a href="person.php?id=<?= $pid ?>#days-off"><?= e($p['name']) ?></a>
          <?php $sub = trim(($hasDept ? (string)($p['department'] ?? '') : '') . (($p['role'] ?? '') !== '' ? ' · ' . $p['role'] : ''), ' ·'); ?>
          <?php if ($sub !== ''): ?><span class="do-sub"><?= e($sub) ?></span><?php endif; ?>
        </th>
        <?php foreach ($days as $d):
            $a = $byDay[$d['iso']] ?? null;
            $rq = $a ? null : ($requestsByDay[$pid][$d['iso']] ?? null);   // a request, not yet a day off
            $closed = $d['weekend'] || $d['holiday'];
            if ($a && !$closed) $offCount++;
            $cls = 'do-cell';
            if ($closed) $cls .= ' is-closed';
            if ($d['holiday'] && !$d['weekend']) $cls .= ' is-holiday';   // amber, not a weekend (2026-12-10)
            if ($d['today']) $cls .= ' is-today';
            $title = $d['iso'];
            if ($a) {
                $cls .= ' is-off do-k-' . days_off_kind($a['reason'], $a['kind'] ?? null);
                // Where a run starts and ends inside the month, so it reads as one block.
                if ($d['iso'] === max($a['from'], $monthStart)) $cls .= ' is-start';
                if ($d['iso'] === min($a['to'], $monthEnd))     $cls .= ' is-end';
                $title .= ' · ' . ($a['reason'] !== '' ? $a['reason'] : 'Day off')
                        . ' (' . $a['from'] . ($a['to'] !== $a['from'] ? ' to ' . $a['to'] : '') . ')';
            } elseif ($rq) {
                // Asked for on Home, not answered yet: outlined, never filled,
                // because it is not a day off until somebody approves it.
                $cls .= ' is-requested do-k-' . days_off_kind((string)($rq['reason'] ?? ''), $rq['kind'] ?? null);
                if ($d['iso'] === max((string)$rq['from_date'], $monthStart)) $cls .= ' is-start';
                if ($d['iso'] === min((string)$rq['to_date'], $monthEnd))     $cls .= ' is-end';
                $title .= ' · asked for, waiting for approval: ' . ((string)($rq['reason'] ?? '') !== '' ? $rq['reason'] : 'Day off')
                        . ' (' . $rq['from_date'] . ($rq['to_date'] !== $rq['from_date'] ? ' to ' . $rq['to_date'] : '') . ')';
            } elseif ($d['holiday']) {
                $title .= ' · ' . $d['holiday'];
            }
        ?>
          <td class="<?= $cls ?>" data-day="<?= $d['iso'] ?>" title="<?= e($title) ?>"<?php if ($a): ?>
              data-absence="<?= (int)$a['id'] ?>" data-from="<?= e($a['from']) ?>" data-to="<?= e($a['to']) ?>"
              data-reason="<?= e($a['reason']) ?>"<?php elseif ($rq): ?> data-request="<?= (int)$rq['id'] ?>"<?php endif; ?>></td>
        <?php endforeach; ?>
        <td class="do-total num"><?= $offCount ?: '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php // THE SAME DAYS AS A LIST, under the grid: readable without hovering,
      // and the way to change one without a mouse. ?>
<?php
  $list = [];
  foreach ($people as $p) {
      foreach ($absences[(int)$p['id']] ?? [] as $a) $list[] = $a + ['crew_id' => (int)$p['id'], 'name' => $p['name']];
  }
  usort($list, function ($x, $y) { return [$x['from'], $x['name']] <=> [$y['from'], $y['name']]; });
?>
<div class="person-panel do-list">
  <h3>This month</h3>
  <?php if (!$list): ?>
    <p class="muted small">No days off in <?= e($first->format('F')) ?>.</p>
  <?php else: ?>
    <table class="review-table">
      <thead><tr><?php if ($seeAll): ?><th>Person</th><?php endif; ?><th>From</th><th>To</th>
        <th class="num">Working days</th><th>Reason</th><?php if ($mayEdit): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($list as $a): ?>
        <tr>
          <?php if ($seeAll): ?><td><?= e($a['name']) ?></td><?php endif; ?>
          <td><?= e($a['from']) ?></td>
          <td><?= e($a['to']) ?></td>
          <td class="num"><?= working_days_between($a['from'], $a['to']) ?></td>
          <td><span class="do-chip do-k-<?= days_off_kind($a['reason'], $a['kind'] ?? null) ?>"><?= e($a['reason'] !== '' ? $a['reason'] : 'Day off') ?></span></td>
          <?php if ($mayEdit): ?>
            <td class="do-row-actions">
              <button type="button" class="linkish" data-edit="<?= (int)$a['id'] ?>" data-crew="<?= (int)$a['crew_id'] ?>"
                      data-name="<?= e($a['name']) ?>" data-from="<?= e($a['from']) ?>" data-to="<?= e($a['to']) ?>"
                      data-reason="<?= e($a['reason']) ?>">Change</button>
              <form method="post" style="display:inline" onsubmit="return confirm('Remove these days off?');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="crew_id" value="<?= (int)$a['crew_id'] ?>">
                <input type="hidden" name="absence_id" value="<?= (int)$a['id'] ?>">
                <?= days_off_keep_fields($month, $show, $dept) ?>
                <button type="submit" class="linkish">Remove</button>
              </form>
            </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <?php if ($mayEdit): ?>
    <?php // Without dragging: the same save as the grid, for somebody who would
          // rather type the dates, or a range longer than the month. ?>
    <form method="post" class="stack do-add">
      <input type="hidden" name="action" value="add">
      <?= days_off_keep_fields($month, $show, $dept) ?>
      <div class="row">
        <label>Person
          <select name="crew_id" required>
            <option value="">Choose…</option>
            <?php foreach ($people as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
          </select></label>
        <label>First day <input type="date" name="from_date" required></label>
        <label>Last day <input type="date" name="to_date"></label>
        <label>Reason <input name="reason" maxlength="120" list="doReasons" placeholder="e.g. Holiday"></label>
      </div>
      <p class="muted small">Leave the last day blank for a single day.</p>
      <div class="actions"><button type="submit">Add days off</button></div>
    </form>
  <?php endif; ?>
</div>

<?php if ($mayEdit): ?>
  <datalist id="doReasons">
    <option value="Holiday"><option value="Sick"><option value="Personal"><option value="Course">
  </datalist>

  <?php // The pop-up the grid opens: one form for add, change and remove. ?>
  <div class="do-pop" id="doPop" hidden role="dialog" aria-labelledby="doPopTitle">
    <form method="post" class="stack" id="doPopForm">
      <input type="hidden" name="action" value="add">
      <input type="hidden" name="crew_id" value="">
      <input type="hidden" name="absence_id" value="">
      <?= days_off_keep_fields($month, $show, $dept) ?>
      <h3 id="doPopTitle">Days off</h3>
      <div class="row">
        <label>First day <input type="date" name="from_date" required></label>
        <label>Last day <input type="date" name="to_date"></label>
      </div>
      <div class="do-reasons" role="group" aria-label="Reason">
        <button type="button" class="do-chip do-k-holiday" data-reason="Holiday">Holiday</button>
        <button type="button" class="do-chip do-k-sick" data-reason="Sick">Sick</button>
        <button type="button" class="do-chip do-k-personal" data-reason="Personal">Personal</button>
        <button type="button" class="do-chip do-k-course" data-reason="Course">Course</button>
      </div>
      <label>Reason <input name="reason" maxlength="120" list="doReasons" placeholder="e.g. Holiday"></label>
      <div class="actions">
        <button type="submit" id="doPopSave">Add days off</button>
        <button type="button" class="secondary" id="doPopCancel">Cancel</button>
        <button type="button" class="row-btn-danger linkish" id="doPopDelete" hidden>Remove</button>
      </div>
    </form>
  </div>
  <script src="assets/days_off.js<?= asset_ver('days_off.js') ?>"></script>
<?php endif; ?>

<?php endif; // people ?>
<?php endif; // available ?>
