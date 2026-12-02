<?php
/**
 * The "Studio fixed costs" block on Studio finances (finance.php), and its saves.
 *
 * Kept out of finance.php so that page only gains two lines. ADMIN ONLY: the
 * page already calls require_admin(), and every reader here goes through
 * finance_db(), which is null for anybody else.
 *
 * What is shown: each cost line with its amount, how often, its dates and what
 * it adds in the month picked; the month's total; headcount × days a month; the
 * studio day rate. Never a person's cost: the members list is names only, and no
 * figure here is divided by a person (spec 7, David 2026-11-24).
 */

require_once __DIR__ . '/studiocost.php';

/** Handle a POST from the block. Returns true when it was one of ours (the caller redirects). */
function studio_costs_handle_post(string $who): bool {
    $act = (string)($_POST['studio_cost_action'] ?? '');
    if ($act === '') return false;
    try {
        switch ($act) {
            case 'add':     flash('ok', studio_cost_add($_POST, $who)); break;
            case 'change':  flash('ok', studio_cost_change((int)($_POST['id'] ?? 0), $_POST, $who)); break;
            case 'end':     flash('ok', studio_cost_end((int)($_POST['id'] ?? 0), (string)($_POST['effective_to'] ?? ''), $who)); break;
            case 'rename':  flash('ok', studio_cost_rename((int)($_POST['id'] ?? 0), $_POST, $who)); break;
            case 'delete':  flash('ok', studio_cost_delete((int)($_POST['id'] ?? 0), $who)); break;
            case 'pool':    flash('ok', studio_pool_save($_POST, $who)); break;
            case 'members': flash('ok', studio_members_save((array)($_POST['members'] ?? []))); break;
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    return true;
}

function studio_costs_render(PDO $pdo): void {
    ?>
    <section class="panel" id="studio-costs">
      <h2>Studio fixed costs</h2>
      <p class="muted small">
        Leadership payroll (one monthly figure from Jorik for David, Tim and Renata), rent, licences and
        any other fixed cost. Their sum ÷ (headcount × days a month) is the <strong>studio day rate</strong>,
        which prices the studio days each show books on Dates &amp; headcount. A change of amount is a new
        line from a date, so earlier months keep their rate and no approved budget moves.
      </p>
    <?php
    if (!finance_configured()) { echo '</section>'; return; }
    if (!studio_costs_available()) {
        ?>
        <div class="flash flash-warn">Studio costs need <strong>finance_install_20.sql</strong>.
          <a href="migrate.php">Open the database updates →</a> (Finance database updates). Until then every
          show's forecast is exactly what it was.</div>
      </section>
        <?php
        return;
    }

    $pool  = studio_pool();
    $items = studio_cost_items();
    $months = [];
    for ($i = -3; $i <= 6; $i++) $months[] = date('Y-m', strtotime(date('Y-m-01') . " {$i} month"));
    $ym = (string)($_GET['month'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) $ym = date('Y-m');
    if (!in_array($ym, $months, true)) $months[] = $ym;
    $monthCost = sc_monthly_cost($items, $ym, true);
    $rate = studio_day_rate($ym);
    $label = date('M Y', strtotime($ym . '-01'));
    $cats = studio_cost_categories();
    $periods = studio_cost_periods();
    ?>
      <form method="get" class="inline-form" style="margin:8px 0">
        <label class="small muted">Month shown
          <select name="month" onchange="this.form.submit()">
            <?php foreach ($months as $m): ?>
              <option value="<?= e($m) ?>"<?= $m === $ym ? ' selected' : '' ?>><?= e(date('M Y', strtotime($m . '-01'))) ?></option>
            <?php endforeach; ?>
          </select></label>
        <noscript><button type="submit" class="secondary">Show</button></noscript>
      </form>

      <div class="stat-row" style="display:flex;flex-wrap:wrap;gap:24px;margin:8px 0 12px">
        <div><div class="muted small">Fixed costs in <?= e($label) ?></div>
          <strong style="font-size:20px"><?= e(fmt_money_plain($monthCost['cost'], 'USD')) ?></strong>
          <?php if ($monthCost['unpriced']): ?><div class="warn-text small">left out, no rate: <?= e(implode(', ', $monthCost['unpriced'])) ?></div><?php endif; ?>
        </div>
        <div><div class="muted small">Headcount × days a month</div>
          <strong style="font-size:20px"><?= (int)$pool['headcount'] ?> × <?= e(fmt_num($pool['working_days_per_month'], 1)) ?></strong></div>
        <div><div class="muted small">Studio day rate, <?= e($label) ?></div>
          <strong style="font-size:20px"><?= $rate === null ? '<span class="warn-text small">add a cost first</span>' : e(fmt_money_plain($rate, 'USD')) . ' <span class="muted small">a day</span>' ?></strong></div>
      </div>

      <table class="review-table">
        <tr><th>Cost</th><th>Kind</th><th class="num">Amount</th><th>Every</th><th>From</th><th>To</th>
            <th class="num">In <?= e($label) ?></th><th></th></tr>
        <?php if (!$items): ?>
          <tr><td colspan="8" class="muted">No costs yet. Add leadership payroll, rent and licences below.</td></tr>
        <?php endif; ?>
        <?php foreach ($items as $it): $id = (int)$it['id'];
              $ended = $it['effective_to'] !== null && $it['effective_to'] < $ym . '-01';
              $inMonth = sc_item_month_cost($it, $ym, true); ?>
          <tr<?= $ended ? ' class="muted"' : '' ?>>
            <td><?= e($it['name']) ?><?php if ($it['notes']): ?> <small class="muted"><?= e($it['notes']) ?></small><?php endif; ?></td>
            <td class="muted"><?= e($cats[$it['category']] ?? $it['category']) ?></td>
            <td class="num"><?= e(studio_cost_amount_text($it)) ?></td>
            <td><?= e($periods[$it['period']] ?? $it['period']) ?></td>
            <td><?= e($it['effective_from']) ?></td>
            <td><?= $it['effective_to'] ? e($it['effective_to']) : '<span class="muted">open</span>' ?></td>
            <td class="num"><?= $inMonth === null ? '<span class="warn-text small">no rate</span>' : e(fmt_money_plain($inMonth, 'USD')) ?></td>
            <td>
              <details class="inline-actions"><summary class="small"><?= $it['effective_to'] === null ? 'Edit, change or end' : 'Edit or delete' ?></summary>
                <?php // The name, kind and note: never the amount or dates, which
                      // move past months' rate (David, 2026-11-30). ?>
                <form method="post" class="inline-form">
                  <input type="hidden" name="studio_cost_action" value="rename">
                  <input type="hidden" name="id" value="<?= $id ?>">
                  <label class="small">Name <input name="name" maxlength="120" required value="<?= e($it['name']) ?>"></label>
                  <label class="small">Kind <select name="category">
                    <?php foreach ($cats as $k => $v): ?><option value="<?= e($k) ?>"<?= $k === $it['category'] ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
                  </select></label>
                  <label class="small">Note <input name="notes" maxlength="255" value="<?= e((string)$it['notes']) ?>"></label>
                  <button type="submit" class="secondary">Save</button>
                </form>
              <?php if ($it['effective_to'] === null): ?>
                  <form method="post" class="inline-form">
                    <input type="hidden" name="studio_cost_action" value="change">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <label class="small">New amount <input name="amount" inputmode="decimal" value="<?= e(number_format((float)$it['amount'], 2, '.', '')) ?>" required style="width:110px"></label>
                    <?php if (strtoupper($it['currency']) !== 'USD'): ?>
                      <label class="small">USD per <?= e($it['currency']) ?> <input name="usd_per_unit" inputmode="decimal" value="<?= e((string)$it['usd_per_unit']) ?>" style="width:90px"></label>
                    <?php endif; ?>
                    <label class="small">From <input type="date" name="effective_from" required value="<?= e(date('Y-m-01', strtotime('first day of next month'))) ?>"></label>
                    <button type="submit" class="secondary">Change from this date</button>
                  </form>
                  <form method="post" class="inline-form">
                    <input type="hidden" name="studio_cost_action" value="end">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <label class="small">Last day it counts <input type="date" name="effective_to" required value="<?= e(date('Y-m-t')) ?>"></label>
                    <button type="submit" class="secondary">End</button>
                  </form>
              <?php else: ?>
                <form method="post" class="inline-form"
                      onsubmit="return confirm('Delete <?= e(addslashes($it['name'])) ?> (<?= e($it['effective_from']) ?> to <?= e($it['effective_to']) ?>)? The months it covered lose it and their studio day rate drops. This cannot be undone.');">
                  <input type="hidden" name="studio_cost_action" value="delete">
                  <input type="hidden" name="id" value="<?= $id ?>">
                  <button type="submit" class="danger">Delete</button>
                  <span class="muted small">removes it from <?= e($it['effective_from']) ?> to <?= e($it['effective_to']) ?> too; approved budgets do not move</span>
                </form>
              <?php endif; ?>
              </details>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>

      <form method="post" class="inline-form">
        <input type="hidden" name="studio_cost_action" value="add">
        <label class="small">New cost <input name="name" maxlength="120" required placeholder="e.g. Office rent"></label>
        <label class="small">Kind <select name="category">
          <?php foreach ($cats as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?>
        </select></label>
        <label class="small">Amount <input name="amount" inputmode="decimal" required style="width:110px"></label>
        <label class="small">Currency <input name="currency" value="USD" maxlength="3" style="width:60px"></label>
        <label class="small" title="Only for a currency other than USD: how many dollars one unit buys, fixed for this line.">USD per unit <input name="usd_per_unit" inputmode="decimal" style="width:90px" placeholder="if not USD"></label>
        <label class="small">Every <select name="period">
          <?php foreach ($periods as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?>
        </select></label>
        <label class="small">From <input type="date" name="effective_from" required value="<?= e(date('Y-m-01')) ?>"></label>
        <label class="small">Note <input name="notes" maxlength="255"></label>
        <button type="submit">Add cost</button>
      </form>

      <details>
        <summary class="small">Headcount, days a month, and whose logged time counts</summary>
        <form method="post" class="inline-form">
          <input type="hidden" name="studio_cost_action" value="pool">
          <label class="small">Headcount <input type="number" name="headcount" min="1" step="1" value="<?= (int)$pool['headcount'] ?>" style="width:70px"></label>
          <label class="small">Working days a month <input name="working_days_per_month" inputmode="decimal" value="<?= e(fmt_num($pool['working_days_per_month'], 1)) ?>" style="width:70px"></label>
          <label class="small">Hours in a day (for logged time) <input name="hours_per_day" inputmode="decimal" value="<?= e(fmt_num($pool['hours_per_day'], 1)) ?>" style="width:70px"></label>
          <button type="submit" class="secondary">Save</button>
        </form>
        <?php
        $members = array_flip(studio_member_ids());
        $people = $pdo->query('SELECT id, name FROM crew WHERE active = 1 AND is_placeholder = 0 ORDER BY name')->fetchAll();
        ?>
        <form method="post">
          <input type="hidden" name="studio_cost_action" value="members">
          <p class="muted small">Time these people log on a show, on any task (Desk time on the show, cards,
            departments), draws down that show's studio days. Names only: no salary or rate is kept for any of them.
            <?php if (!$members): $def = studio_member_names($pdo, studio_default_member_ids($pdo)); ?>
              <br><span class="warn-text">Nobody is ticked, so salaried administrators count:
              <?= e($def ? implode(', ', $def) : 'none found') ?>.</span>
            <?php endif; ?></p>
          <div style="display:flex;flex-wrap:wrap;gap:6px 16px;max-height:220px;overflow:auto">
            <?php foreach ($people as $p): ?>
              <label class="small"><input type="checkbox" name="members[]" value="<?= (int)$p['id'] ?>"<?= isset($members[(int)$p['id']]) ? ' checked' : '' ?>> <?= e($p['name']) ?></label>
            <?php endforeach; ?>
          </div>
          <button type="submit" class="secondary">Save who counts</button>
        </form>
      </details>
    </section>
    <?php
}
