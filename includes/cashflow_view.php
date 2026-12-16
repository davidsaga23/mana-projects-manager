<?php
/**
 * The Cashflow tab on Studio finances (finance.php?tab=cashflow), and its saves.
 * Data and rules: includes/cashflow.php. ADMIN ONLY: finance.php calls
 * require_admin(), and every reader goes through finance_db().
 *
 * Read top to bottom the way David asked the question (2026-12-09):
 *   "how are we looking"            the four figures at the top
 *   "what was paid per month"       one row per month, newest first
 *   "when a new payment was made"   every payment, newest first
 * plus what is still to be paid ("coming up"), the money that came in, and the
 * starting balance the running balance counts from.
 */

require_once __DIR__ . '/cashflow.php';

/** Handle a POST from the tab. Returns true when it was one of ours (the caller redirects). */
function cashflow_handle_post(PDO $pdo, string $who): bool {
    $act = (string)($_POST['cashflow_action'] ?? '');
    if ($act === '') return false;
    try {
        switch ($act) {
            case 'receipt_add':    flash('ok', cashflow_receipt_add($_POST, cashflow_project_list($pdo), $who)); break;
            case 'receipt_delete': flash('ok', cashflow_receipt_delete((int)($_POST['id'] ?? 0))); break;
            case 'opening':        flash('ok', cashflow_opening_save($_POST, $who)); break;
            case 'month_in':       flash('ok', cashflow_month_in_set((string)($_POST['month'] ?? ''), $_POST['amount'] ?? '', $who)); break;
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    return true;
}

/** Every show, for the "which show" picker: [id => ['name', 'code']]. The Studio included: a fee may be for it. */
function cashflow_project_list(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, name, code FROM projects ORDER BY name') as $p) {
        $out[(int)$p['id']] = ['name' => (string)$p['name'], 'code' => (string)$p['code']];
    }
    return $out;
}

/** "12,500.00 USD", with a minus sign kept. */
function cashflow_usd(?float $v): string {
    return fmt_money_plain($v, 'USD');
}

function cashflow_render(PDO $pdo): void {
    try {
        $d = cashflow_data();
        $projects = cashflow_project_list($pdo);
        $inputs = cashflow_inputs_available();
        $names = payments_project_names($pdo, array_merge($d['paid'], $d['upcoming']));
    } catch (Throwable $e) {
        echo '<div class="flash flash-err">The cashflow could not be worked out: ' . e($e->getMessage()) . '</div>';
        return;
    }
    cashflow_render_data($d, $projects, $names, $inputs);
}

/** Draw the tab from cashflow_data()'s array. Apart from the reading so it can be tried with sample figures. */
function cashflow_render_data(array $d, array $projects, array $names, bool $inputs): void {
    $day = fn($v) => $v ? date('j M Y', strtotime((string)$v)) : '—';
    $today = date('Y-m-d');

    // What is still to pay, in dollars: arrived and waiting (and, apart, expected).
    $waiting = 0.0; $expected = 0.0; $upUnconverted = 0;
    foreach ($d['upcoming'] as $r) {
        if ($r['usd'] === null) { $upUnconverted++; continue; }
        if ($r['state'] === 'waiting') $waiting += $r['usd']; else $expected += $r['usd'];
    }
    $bal = $d['balance'];
    $months = array_reverse($d['months'], true);     // newest first
    $maxBar = 0.0;
    foreach ($months as $m) $maxBar = max($maxBar, $m['out'], $m['in']);
    $firstYm = array_key_first($d['months']);
    ?>
    <p class="lead">
      Money that has actually left the studio, month by month, and what came in. Going out is every
      <strong>paid invoice</strong> (by the day it was paid) and the <strong>studio fixed costs</strong>
      (payroll, rent, licences, counted in full in the month they are for). Coming in is what you record
      below. Everything in USD.
    </p>

    <?php if (!$inputs): ?>
      <div class="flash flash-warn">Recording money in and a starting balance needs
        <strong>finance_install_21.sql</strong>. <a href="migrate.php">Open the database updates →</a>
        (Finance database updates). Until then this tab shows the money going out only.</div>
    <?php endif; ?>
    <?php if (!$d['fixed_available']): ?>
      <div class="flash flash-warn">The studio fixed costs are not set up yet (finance_install_20.sql), so
        only paid invoices are counted as money out.</div>
    <?php endif; ?>

    <?php // ---- how are we looking ---------------------------------------- ?>
    <div class="kpi-grid cashflow-kpis">
      <div><div class="kpi-label">Cash now</div>
        <?php if ($bal !== null): ?>
          <div class="kpi-value <?= $bal < 0 ? 'err' : '' ?>"><?= e(cashflow_usd($bal)) ?></div>
          <div class="muted small">from <?= e(cashflow_usd($d['opening']['amount'])) ?> on
            <?= e($day($d['opening']['as_of'])) ?>, this month's fixed costs taken off</div>
        <?php else: ?>
          <div class="kpi-value muted">—</div>
          <div class="muted small"><?= $inputs ? 'Set a starting balance below to see this.' : 'Needs finance_install_21.sql.' ?></div>
        <?php endif; ?>
      </div>
      <div><div class="kpi-label">Invoices waiting to be paid</div>
        <div class="kpi-value <?= $waiting > 0 ? 'warn' : '' ?>"><?= e(cashflow_usd($waiting)) ?></div>
        <div class="muted small"><a href="payments.php">Pay them on Invoices →</a></div>
      </div>
      <div><div class="kpi-label">Fixed costs, <?= e(date('M Y', strtotime($d['next_fixed']['ym'] . '-01'))) ?></div>
        <div class="kpi-value"><?= e(cashflow_usd($d['next_fixed']['cost'])) ?></div>
        <div class="muted small">next month's payroll, rent and licences</div>
      </div>
      <div><div class="kpi-label">After paying those</div>
        <?php if ($bal !== null): $after = round($bal - $waiting - $d['next_fixed']['cost'], 2); ?>
          <div class="kpi-value <?= $after < 0 ? 'err' : 'ok' ?>"><?= e(cashflow_usd($after)) ?></div>
          <div class="muted small">cash now − invoices waiting − next month's fixed costs<?= $expected > 0
            ? ', before ' . e(cashflow_usd($expected)) . ' of invoices expected' : '' ?></div>
        <?php else: ?>
          <div class="kpi-value muted">—</div>
          <div class="muted small">needs a starting balance</div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($d['unconverted'] || $upUnconverted || $d['undated'] || $d['fixed_unpriced']): ?>
      <p class="warn-text small">
        <?php if ($d['unconverted'] || $upUnconverted): ?>
          <?= (int)($d['unconverted'] + $upUnconverted) ?> invoice(s) are in a currency their show has no fixed
          exchange rate for, so they are left out of the totals.
        <?php endif; ?>
        <?php if ($d['undated']): ?>
          <?= (int)$d['undated'] ?> paid invoice(s) have no paid date, so no month to count them in.
        <?php endif; ?>
        <?php if ($d['fixed_unpriced']): ?>
          Fixed costs with no exchange rate, left out: <?= e(implode(', ', $d['fixed_unpriced'])) ?>.
        <?php endif; ?>
      </p>
    <?php endif; ?>

    <?php // ---- what was paid per month -------------------------------------- ?>
    <section class="panel" id="cashflow-months">
      <h2>Month by month</h2>
      <?php if (!$months): ?>
        <div class="empty-state"><p>Nothing paid or received yet.</p></div>
      <?php else: ?>
      <div class="table-scroll">
      <table class="cashflow-table">
        <thead><tr><th>Month</th>
          <th class="num">Paid invoices</th><th class="num">Studio fixed costs</th>
          <th class="num">Total out</th><th class="num">Money in</th><th class="num">Net</th>
          <?php if ($bal !== null): ?><th class="num" title="Cash at the end of the month: the starting balance, plus every month's money in, minus its money out">Balance</th><?php endif; ?>
          <th class="cashflow-bar-col" aria-hidden="true"></th></tr></thead>
        <tbody>
        <?php foreach ($months as $ym => $m):
          $cols = 7 + ($bal !== null ? 1 : 0);
          $nIn = count($m['receipt_rows']); ?>
          <tr<?= $ym === date('Y-m') ? ' class="cashflow-current"' : '' ?>>
            <td><?= e(date('M Y', strtotime($ym . '-01'))) ?><?= $ym === date('Y-m') ? ' <span class="muted small">so far</span>' : '' ?></td>
            <?php // CLICK TO SEE WHAT ADDS UP (David, 2026-12-10): the paid
                  // invoices and the total out each open a row underneath. ?>
            <td class="num"><?php if ($m['invoice_rows']): ?>
                <button type="button" class="cashflow-open" data-open="cf-inv-<?= e($ym) ?>"
                        aria-expanded="false" title="Show the invoices paid this month"><?= e(cashflow_usd($m['invoices'])) ?></button>
              <?php else: ?><span class="muted">—</span><?php endif; ?></td>
            <td class="num"><?= $m['fixed'] ? e(cashflow_usd($m['fixed'])) : '<span class="muted">—</span>' ?></td>
            <td class="num"><?php if ($m['invoice_rows'] || $m['fixed_rows']): ?>
                <button type="button" class="cashflow-open" data-open="cf-out-<?= e($ym) ?>"
                        aria-expanded="false" title="Show the invoices and fixed costs this adds up"><strong><?= e(cashflow_usd($m['out'])) ?></strong></button>
              <?php else: ?><strong><?= e(cashflow_usd($m['out'])) ?></strong><?php endif; ?></td>
            <td class="num cashflow-in-cell">
              <?php // EDITABLE WITH A PENCIL (David, 2026-12-10), numbers only.
                    // The figure is the month's total; a month with several
                    // entries is changed in the Money in list instead. ?>
              <span class="cashflow-in-show <?= $m['in'] ? 'ok' : '' ?>"><?= $m['in'] ? e(cashflow_usd($m['in'])) : '<span class="muted">—</span>' ?>
                <?php if ($inputs && $nIn <= 1): ?>
                  <button type="button" class="cashflow-pencil" title="Change <?= e(date('M Y', strtotime($ym . '-01'))) ?>'s money in" aria-label="Edit money in">✎</button>
                <?php elseif ($inputs): ?>
                  <a class="small muted" href="#cashflow-in" title="Several entries: change them one by one in the Money in list"><?= $nIn ?> entries</a>
                <?php endif; ?></span>
              <?php if ($inputs && $nIn <= 1): ?>
                <form method="post" action="finance.php?tab=cashflow" class="cashflow-in-form" hidden>
                  <input type="hidden" name="cashflow_action" value="month_in">
                  <input type="hidden" name="month" value="<?= e($ym) ?>">
                  <input type="number" name="amount" class="cashflow-number" min="0" step="0.01" inputmode="decimal"
                         value="<?= $m['in'] ? e(number_format($m['in'], 2, '.', '')) : '' ?>" placeholder="0.00" aria-label="Money in, USD">
                  <button type="submit" class="row-btn row-btn-go">Save</button>
                  <button type="button" class="linkish small cashflow-cancel">Cancel</button>
                </form>
              <?php endif; ?>
            </td>
            <td class="num <?= $m['net'] < 0 ? 'err' : 'ok' ?>"><?= e(cashflow_usd($m['net'])) ?></td>
            <?php if ($bal !== null): ?>
              <td class="num <?= $m['balance'] < 0 ? 'err' : '' ?>"><strong><?= e(cashflow_usd($m['balance'])) ?></strong></td>
            <?php endif; ?>
            <td class="cashflow-bar-col" aria-hidden="true">
              <?php if ($maxBar > 0): ?>
                <span class="cashflow-bar cashflow-bar-out" style="width:<?= round($m['out'] / $maxBar * 100, 1) ?>%"></span>
                <span class="cashflow-bar cashflow-bar-in" style="width:<?= round($m['in'] / $maxBar * 100, 1) ?>%"></span>
              <?php endif; ?>
            </td>
          </tr>
          <?php foreach (['inv' => false, 'out' => true] as $key => $withFixed):
            if (!$m['invoice_rows'] && !($withFixed && $m['fixed_rows'])) continue; ?>
            <tr class="cashflow-detail" id="cf-<?= $key ?>-<?= e($ym) ?>" hidden>
              <td colspan="<?= $cols ?>">
                <table class="cashflow-detail-table">
                  <thead><tr><th>What</th><th>Show</th><th>Invoice</th><th>Paid on</th><th class="num">Amount</th></tr></thead>
                  <tbody>
                  <?php foreach ($m['invoice_rows'] as $r): ?>
                    <tr><td><?= e($r['name'] ?: '(no name)') ?></td>
                      <td class="small"><?php cashflow_shows($r, $names); ?></td>
                      <td class="small"><?php cashflow_invoice_link($r); ?></td>
                      <td class="small"><?= e($day($r['paid_date'])) ?></td>
                      <td class="num"><?php cashflow_row_amount($r); ?></td></tr>
                  <?php endforeach; ?>
                  <?php if ($withFixed): foreach ($m['fixed_rows'] as $f): ?>
                    <tr><td><?= e($f['name']) ?> <span class="muted small">· studio fixed cost<?= $f['category'] !== '' ? ', ' . e($f['category']) : '' ?></span></td>
                      <td class="muted small">Studio</td><td class="muted small">—</td>
                      <td class="muted small"><?= $f['period'] === 'one_off' ? 'one-off' : ($f['period'] === 'annual' ? 'annual ÷ 12' : 'monthly') ?></td>
                      <td class="num"><?= e(cashflow_usd($f['cost'])) ?></td></tr>
                  <?php endforeach; endif; ?>
                  </tbody>
                  <tfoot><tr><td colspan="4"><strong><?= $withFixed ? 'Total out' : 'Paid invoices' ?>, <?= e(date('M Y', strtotime($ym . '-01'))) ?></strong></td>
                    <td class="num"><strong><?= e(cashflow_usd($withFixed ? $m['out'] : $m['invoices'])) ?></strong></td></tr></tfoot>
                </table>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <p class="muted small">Bars: <span class="cashflow-key cashflow-bar-out"></span> out,
        <span class="cashflow-key cashflow-bar-in"></span> in. The current month counts its fixed costs in full.</p>
      <?php endif; ?>
    </section>

    <?php // ---- coming up --------------------------------------------------- ?>
    <section class="panel" id="cashflow-upcoming">
      <h2>Coming up <span class="muted small">invoices not paid yet, soonest due first</span></h2>
      <?php if (!$d['upcoming']): ?>
        <p class="muted">Nothing waiting to be paid.</p>
      <?php else: ?>
        <div class="table-scroll">
        <table>
          <thead><tr><th>Due</th><th>Who</th><th>Show</th><th>Invoice</th><th class="num">Amount</th><th>State</th></tr></thead>
          <tbody>
          <?php foreach ($d['upcoming'] as $r): $late = $r['state'] === 'waiting' && $r['due_date'] && $r['due_date'] < $today; ?>
            <tr class="<?= $late ? 'row-overdue' : '' ?>">
              <td class="small <?= $late ? 'err' : '' ?>"><?= e($day($r['due_date'])) ?><?= $late ? ' · late' : '' ?></td>
              <td><?= e($r['name'] ?: '(no name)') ?></td>
              <td class="small"><?php cashflow_shows($r, $names); ?></td>
              <td class="small"><?php cashflow_invoice_link($r); ?></td>
              <td class="num"><?php cashflow_row_amount($r); ?></td>
              <td class="small"><?= $r['state'] === 'expected' ? '<span class="muted">Expected, not arrived</span>'
                                    : '<span class="warn-text">Waiting to be paid</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <?php // A TOTAL AT THE BOTTOM (David, 2026-12-10). Waiting and expected
                // apart, because only what has arrived is owed today. ?>
          <tfoot>
            <tr><td colspan="4"><strong>Total waiting to be paid</strong></td>
              <td class="num"><strong><?= e(cashflow_usd($waiting)) ?></strong></td><td></td></tr>
            <?php if ($expected > 0): ?>
              <tr><td colspan="4" class="muted">Expected, not arrived yet</td>
                <td class="num muted"><?= e(cashflow_usd($expected)) ?></td><td></td></tr>
              <tr><td colspan="4"><strong>All coming up</strong></td>
                <td class="num"><strong><?= e(cashflow_usd($waiting + $expected)) ?></strong></td><td></td></tr>
            <?php endif; ?>
            <?php if ($upUnconverted): ?>
              <tr><td colspan="6" class="warn-text small"><?= (int)$upUnconverted ?> invoice(s) with no fixed exchange rate are not in these totals.</td></tr>
            <?php endif; ?>
          </tfoot>
        </table>
        </div>
      <?php endif; ?>
    </section>

    <?php // ---- when a payment was made ------------------------------------- ?>
    <section class="panel" id="cashflow-paid">
      <h2>Payments made <span class="muted small">newest first</span></h2>
      <?php
      $shown = array_values(array_filter($d['paid'], fn($r) => $r['paid_date'] && substr((string)$r['paid_date'], 0, 7) >= (string)$firstYm));
      $cap = 300;
      ?>
      <?php if (!$shown): ?>
        <p class="muted">No invoice paid in these months.</p>
      <?php else: ?>
        <div class="table-scroll">
        <table>
          <thead><tr><th>Paid on</th><th>Who</th><th>Show</th><th>Invoice</th><th class="num">Amount</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($shown, 0, $cap) as $r): ?>
            <tr>
              <td class="small"><?= e($day($r['paid_date'])) ?></td>
              <td><?= e($r['name'] ?: '(no name)') ?></td>
              <td class="small"><?php cashflow_shows($r, $names); ?></td>
              <td class="small"><?php cashflow_invoice_link($r); ?></td>
              <td class="num"><?php cashflow_row_amount($r); ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php if (count($shown) > $cap): ?>
          <p class="muted small">The <?= $cap ?> most recent payments are listed; the month totals count all of them.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <?php // ---- money in ---------------------------------------------------- ?>
    <section class="panel" id="cashflow-in">
      <h2>Money in</h2>
      <p class="muted small">A client payment, a fee, anything that came into the account, in USD. Only
        recorded here: no other page in Anima reads it, so every show stays budget against cost.</p>
      <?php if ($inputs): ?>
        <form method="post" action="finance.php?tab=cashflow" class="inline-form">
          <input type="hidden" name="cashflow_action" value="receipt_add">
          <label class="small">Received on <input type="date" name="received_date" value="<?= e($today) ?>" max="<?= e($today) ?>" required></label>
          <label class="small">Amount (USD) <input type="number" name="amount" class="cashflow-number" min="0.01" step="0.01" inputmode="decimal" required placeholder="12500.00"></label>
          <label class="small">From <input type="text" name="source" maxlength="160" placeholder="Client"></label>
          <label class="small">Show
            <select name="project_id"><option value="0">— not for one show —</option>
              <?php foreach ($projects as $pid => $p): ?>
                <option value="<?= (int)$pid ?>"><?= e($p['name']) ?><?= $p['code'] !== '' ? ' (' . e($p['code']) . ')' : '' ?></option>
              <?php endforeach; ?>
            </select></label>
          <label class="small">Note <input type="text" name="notes" maxlength="500"></label>
          <button type="submit">Record money in</button>
        </form>
      <?php endif; ?>
      <?php if ($d['receipts']): ?>
        <div class="table-scroll">
        <table>
          <thead><tr><th>Received</th><th>From</th><th>Show</th><th class="num">Amount</th><th>Note</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($d['receipts'] as $r): $pid = (int)($r['project_id'] ?? 0); ?>
            <tr>
              <td class="small"><?= e($day($r['received_date'])) ?></td>
              <td><?= e($r['source'] !== '' ? $r['source'] : '—') ?></td>
              <td class="small"><?php if ($pid): ?><a href="finance_project.php?project=<?= $pid ?>"
                     title="<?= e($projects[$pid]['name'] ?? '') ?>"><?= e($r['project_code'] ?: ($projects[$pid]['code'] ?? 'Project ' . $pid)) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
              <td class="num ok"><?= e(cashflow_usd($r['amount'])) ?></td>
              <td class="muted small"><?= e((string)($r['notes'] ?? '')) ?>
                <span class="muted" title="Recorded <?= e((string)$r['created_at']) ?>"><?= $r['created_by'] ? ' · by ' . e($r['created_by']) : '' ?></span></td>
              <td class="row-actions">
                <form method="post" action="finance.php?tab=cashflow"
                      onsubmit="return confirm('Remove this money-in entry? It cannot be undone.');">
                  <input type="hidden" name="cashflow_action" value="receipt_delete">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button type="submit" class="linkish small">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php elseif ($inputs): ?>
        <p class="muted">Nothing recorded yet.</p>
      <?php endif; ?>
    </section>

    <?php // ---- starting balance -------------------------------------------- ?>
    <?php if ($inputs): $o = $d['opening']; ?>
    <section class="panel" id="cashflow-opening">
      <h2>Starting balance</h2>
      <p class="muted small">The cash the studio had on the 1st of a month. The running balance counts from
        there; months before it are not shown. Changing it keeps the old figure on record.</p>
      <?php if ($o): ?>
        <p>Now: <strong><?= e(cashflow_usd($o['amount'])) ?></strong> on <?= e($day($o['as_of'])) ?>
          <span class="muted small">· set by <?= e((string)($o['created_by'] ?: 'someone')) ?> on <?= e($day($o['created_at'])) ?><?= $o['notes'] ? ' · ' . e($o['notes']) : '' ?></span></p>
      <?php endif; ?>
      <form method="post" action="finance.php?tab=cashflow" class="inline-form">
        <input type="hidden" name="cashflow_action" value="opening">
        <label class="small">Cash on the 1st of <input type="month" name="as_of" max="<?= e(date('Y-m')) ?>"
               value="<?= e($o ? substr($o['as_of'], 0, 7) : date('Y-m')) ?>" required></label>
        <label class="small">Amount (USD) <input type="number" name="amount" class="cashflow-number" data-negative="1" step="0.01" inputmode="decimal" required
               value="<?= $o ? e(number_format($o['amount'], 2, '.', '')) : '' ?>"></label>
        <label class="small">Note <input type="text" name="notes" maxlength="500" placeholder="e.g. bank statement"></label>
        <button type="submit"><?= $o ? 'Change starting balance' : 'Set starting balance' ?></button>
      </form>
    </section>
    <?php endif; ?>
    <script>
    // The Cashflow tab's two small behaviours (2026-12-10). No library.
    (function () {
      // Numbers only: a number box still lets e, E and + through, and a minus
      // everywhere but the starting balance (which can be overdrawn).
      document.querySelectorAll('input.cashflow-number').forEach(function (inp) {
        inp.addEventListener('keydown', function (ev) {
          var bad = ['e', 'E', '+', '$', ','];
          if (!inp.dataset.negative) bad.push('-');
          if (bad.indexOf(ev.key) !== -1) ev.preventDefault();
        });
        inp.addEventListener('paste', function (ev) {
          var t = (ev.clipboardData || window.clipboardData).getData('text');
          var clean = t.replace(inp.dataset.negative ? /[^0-9.\-]/g : /[^0-9.]/g, '');
          if (clean !== t) { ev.preventDefault(); inp.value = clean; }
        });
      });
      // The pencil swaps the month's money in for a box; Cancel or Esc puts it back.
      document.querySelectorAll('.cashflow-in-cell').forEach(function (cell) {
        var show = cell.querySelector('.cashflow-in-show'), form = cell.querySelector('.cashflow-in-form');
        var pen = cell.querySelector('.cashflow-pencil');
        if (!form || !pen) return;
        var close = function () { form.hidden = true; show.hidden = false; };
        pen.addEventListener('click', function () {
          show.hidden = true; form.hidden = false;
          var inp = form.querySelector('input[name=amount]'); inp.focus(); inp.select();
        });
        form.querySelector('.cashflow-cancel').addEventListener('click', close);
        form.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') close(); });
      });
      // A figure that opens the row of what it adds up.
      document.querySelectorAll('.cashflow-open').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var row = document.getElementById(btn.dataset.open);
          if (!row) return;
          var opening = row.hidden;
          // One list open per month: the other figure's closes.
          var tr = btn.closest('tr');
          tr.querySelectorAll('.cashflow-open').forEach(function (b) {
            var r = document.getElementById(b.dataset.open);
            if (r) r.hidden = true;
            b.setAttribute('aria-expanded', 'false');
          });
          row.hidden = !opening;
          btn.setAttribute('aria-expanded', opening ? 'true' : 'false');
        });
      });
    })();
    </script>
    <?php
}

/** The show codes on one invoice row, each linking to that show's Invoices tab. */
function cashflow_shows(array $r, array $names): void {
    if (!$r['lines']) { echo '<span class="muted">no lines yet</span>'; return; }
    $out = [];
    foreach ($r['lines'] as $l) {
        $pid = (int)$l['project_id'];
        $pn = $names[$pid] ?? null;
        $code = $l['project_code'] ?: ($pn['code'] ?? 'Project ' . $pid);
        $out[$pid] = '<a href="finance_project.php?project=' . $pid . '&amp;tab=invoices" title="'
                   . e($pn['name'] ?? '') . '">' . e($code) . '</a>';
    }
    echo implode(', ', $out);
}

/** The invoice number, linking to where it is kept (the monthly invoice, or the show's Invoices tab). */
function cashflow_invoice_link(array $r): void {
    $url = $r['kind'] === 'monthly'
        ? 'finance_invoice.php?id=' . (int)$r['id']
        : 'finance_project.php?project=' . (int)($r['lines'][0]['project_id'] ?? 0) . '&tab=invoices';
    echo '<a href="' . e($url) . '">' . e($r['invoice_ref'] !== '' ? $r['invoice_ref'] : 'Open invoice') . '</a>';
    if ($r['kind'] === 'monthly' && $r['month']) {
        echo ' <span class="muted">· ' . e(date('M Y', strtotime($r['month'] . '-01'))) . '</span>';
    }
}

/** Dollars, and a non-USD contract's own money beside it, as "$520/day (£400)" reads elsewhere. */
function cashflow_row_amount(array $r): void {
    if ($r['usd'] === null) {
        echo e(implode(' + ', array_map(fn($c, $a) => fmt_money_plain($a, $c), array_keys($r['own']), $r['own'])))
           . '<br><span class="warn-text small">no fixed rate</span>';
        return;
    }
    echo e(cashflow_usd($r['usd']));
    foreach ($r['own'] as $c => $a) {
        if ($c !== 'USD') echo ' <span class="muted small">(' . e(fmt_money_plain($a, $c)) . ')</span>';
    }
}
