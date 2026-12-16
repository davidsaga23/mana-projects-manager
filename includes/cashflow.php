<?php
/**
 * The studio's cashflow: what was paid out each month, what came in, and the
 * running balance. Read by the Cashflow tab on Studio finances
 * (finance.php?tab=cashflow, drawn by cashflow_view.php).
 *
 * David, 2026-12-09: "a new tab in the studio finances with a basic cashflow to
 * see what was paid per month, when a new payment was made and how are we
 * looking with the cash flow". Asked how, he chose:
 *   - money IN is typed by hand (cash_receipts): Anima records no client
 *     payment anywhere else, and stays budget-against-cost on every other page;
 *   - money OUT is paid freelancer invoices AND the studio fixed costs (payroll
 *     as Jorik's one monthly figure, rent, licences), not the shows' other
 *     expenses and not Junior's salary;
 *   - a RUNNING BALANCE from a starting figure he types (cash_opening_balance),
 *     cash on the 1st of a month.
 *
 * ⚠ MONEY OUT IS READ, NEVER STORED. Paid invoices come from payments_rows()
 * (one row per invoice as Jorik pays it, a monthly invoice once), the fixed
 * costs from sc_monthly_cost(). Nothing is copied, so the cashflow cannot drift
 * from the Invoices list or the Studio fixed costs block.
 *
 * ⚠ FIXED COSTS COUNT IN FULL IN THE MONTH THEY ARE FOR, the current month
 * included: payroll and rent are certain, and the day they leave the account is
 * not recorded anywhere. One-off lines count in the month they are dated.
 *
 * ⚠ USD. An invoice in a currency with no fixed rate on its show cannot be
 * added up; it is left out of the totals and counted in 'unconverted', never
 * guessed. Cash in is typed in dollars.
 *
 * ADMIN ONLY: everything goes through finance_db(), which is null for anybody
 * else, and finance.php calls require_admin().
 */

require_once __DIR__ . '/money.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/studiocost.php';     // studio_cost_items(), sc_monthly_cost(), sc_months()

/** How far back the months go when there is no starting balance to begin from. */
const CASHFLOW_MAX_MONTHS = 24;

/** Has finance_install_21 been applied? */
function cashflow_inputs_available(): bool {
    return finance_configured() && can_see_money()
        && finance_column_exists('cash_receipts', 'id')
        && finance_column_exists('cash_opening_balance', 'id');
}

/** The starting balance in use: ['as_of' => 'Y-m-01', 'amount', 'notes', 'created_by', 'created_at'] or null. */
function cashflow_opening(): ?array {
    if (!cashflow_inputs_available()) return null;
    $r = finance_db()->query('SELECT * FROM cash_opening_balance ORDER BY id DESC LIMIT 1')->fetch();
    if (!$r) return null;
    $r['amount'] = (float)$r['amount'];
    $r['as_of'] = substr((string)$r['as_of'], 0, 7) . '-01';
    return $r;
}

/** Every receipt, newest first. */
function cashflow_receipts(): array {
    if (!cashflow_inputs_available()) return [];
    $out = [];
    foreach (finance_db()->query('SELECT * FROM cash_receipts ORDER BY received_date DESC, id DESC') as $r) {
        $r['amount'] = (float)$r['amount'];
        $out[] = $r;
    }
    return $out;
}

/** A typed amount: digits with an optional point, commas and $ ignored. */
function cashflow_amount($v, bool $allowNegative = false): float {
    $s = str_replace([',', '$', ' '], '', trim((string)$v));
    if ($s === '' || !preg_match('/^-?\d+(\.\d{1,2})?$/', $s)) {
        throw new RuntimeException('Type the amount as a number, like 12500 or 12500.50.');
    }
    $n = (float)$s;
    if (!$allowNegative && $n <= 0) throw new RuntimeException('The amount must be more than zero.');
    return round($n, 2);
}

function cashflow_guard_save(): PDO {
    if (!can_see_money()) throw new RuntimeException('Only an administrator can do that.');
    if (preview_blocks_saving()) throw new RuntimeException('Nothing saves while you are previewing a role.');
    if (!cashflow_inputs_available()) {
        throw new RuntimeException('Cash in and the starting balance need finance_install_21.sql (Database updates).');
    }
    return finance_db();
}

/** Record money received. $projects is [id => ['code' => ...]] to check the show against. */
function cashflow_receipt_add(array $in, array $projects, string $who): string {
    $db = cashflow_guard_save();
    $date = trim((string)($in['received_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
        throw new RuntimeException('Pick the date the money arrived.');
    }
    if ($date > date('Y-m-d')) throw new RuntimeException('Money received cannot be dated in the future.');
    $amount = cashflow_amount($in['amount'] ?? '');
    $source = mb_substr(trim((string)($in['source'] ?? '')), 0, 160);
    $pid = (int)($in['project_id'] ?? 0);
    $code = null;
    if ($pid > 0) {
        if (!isset($projects[$pid])) throw new RuntimeException('That show was not found.');
        $code = (string)$projects[$pid]['code'];
    } else {
        $pid = null;
    }
    $notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 500);
    $db->prepare('INSERT INTO cash_receipts (received_date, amount, source, project_id, project_code, notes, created_by)
                  VALUES (?, ?, ?, ?, ?, ?, ?)')
       ->execute([$date, $amount, $source, $pid, $code, $notes !== '' ? $notes : null, $who]);
    return 'Recorded ' . fmt_money_plain($amount, 'USD') . ' received on ' . date('j M Y', strtotime($date)) . '.';
}

/** Remove a receipt typed by mistake. */
function cashflow_receipt_delete(int $id): string {
    $db = cashflow_guard_save();
    $q = $db->prepare('DELETE FROM cash_receipts WHERE id = ?');
    $q->execute([$id]);
    if ($q->rowCount() === 0) throw new RuntimeException('That entry was already gone.');
    return 'Money-in entry removed.';
}

/**
 * Set a month's money in from the Month by month table (David, 2026-12-10: "let's
 * make these editable with a pencil on a side or with a textbox that only
 * receives numbers"). The typed figure is the month's TOTAL:
 *   no entry yet   one is recorded, dated the 1st of the month;
 *   one entry      its amount is changed (0 removes it);
 *   several        refused: which of them would change is not a guess to make,
 *                  so they are edited one by one in the Money in list.
 */
function cashflow_month_in_set(string $ym, $amount, string $who): string {
    $db = cashflow_guard_save();
    if (!preg_match('/^\d{4}-\d{2}$/', $ym) || $ym > date('Y-m')) {
        throw new RuntimeException('That month cannot take money in.');
    }
    $amount = trim((string)$amount) === '' ? 0.0 : cashflow_amount($amount, true);
    if ($amount < 0) throw new RuntimeException('Money in cannot be less than zero.');
    [$from, $to] = [$ym . '-01', date('Y-m-t', strtotime($ym . '-01'))];
    $q = $db->prepare('SELECT id FROM cash_receipts WHERE received_date BETWEEN ? AND ?');
    $q->execute([$from, $to]);
    $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    $label = date('M Y', strtotime($from));
    if (count($ids) > 1) {
        throw new RuntimeException($label . ' has ' . count($ids) . ' money-in entries: change them one by one in the Money in list.');
    }
    if (!$ids) {
        if ($amount == 0.0) return 'Nothing to change.';
        $db->prepare('INSERT INTO cash_receipts (received_date, amount, source, notes, created_by) VALUES (?, ?, ?, ?, ?)')
           ->execute([$from, $amount, '', "Typed as the month's total", $who]);
        return 'Money in for ' . $label . ' set to ' . fmt_money_plain($amount, 'USD') . '.';
    }
    if ($amount == 0.0) {
        $db->prepare('DELETE FROM cash_receipts WHERE id = ?')->execute([$ids[0]]);
        return 'Money in for ' . $label . ' removed.';
    }
    $db->prepare('UPDATE cash_receipts SET amount = ? WHERE id = ?')->execute([$amount, $ids[0]]);
    return 'Money in for ' . $label . ' changed to ' . fmt_money_plain($amount, 'USD') . '.';
}

/** Set the starting balance: cash on the 1st of a month. A new row each time; the old ones are kept. */
function cashflow_opening_save(array $in, string $who): string {
    $db = cashflow_guard_save();
    $ym = trim((string)($in['as_of'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) throw new RuntimeException('Pick the month the balance is for.');
    if ($ym > date('Y-m')) throw new RuntimeException('The starting balance cannot be in a future month.');
    $amount = cashflow_amount($in['amount'] ?? '', true);
    $notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 500);
    $db->prepare('INSERT INTO cash_opening_balance (as_of, amount, notes, created_by) VALUES (?, ?, ?, ?)')
       ->execute([$ym . '-01', $amount, $notes !== '' ? $notes : null, $who]);
    return 'Starting balance set: ' . fmt_money_plain($amount, 'USD') . ' on 1 '
         . date('M Y', strtotime($ym . '-01')) . '.';
}

/**
 * Everything the tab draws, in one array:
 *   months      oldest first, 'Y-m' => ['invoices', 'fixed', 'out', 'in', 'net', 'balance' (null without a start)]
 *   paid        paid invoices, newest payment first (payments_rows() shape)
 *   receipts    money in, newest first
 *   upcoming    invoices not paid yet, soonest due first (waiting, then expected)
 *   next_fixed  ['ym', 'cost'] next month's studio fixed costs
 *   opening     the starting balance in use, or null
 *   balance     the balance now (end of this month's counted money), or null
 *   unconverted how many invoices could not be put in dollars
 *   undated     how many paid invoices have no paid date
 *   fixed_unpriced  names of fixed-cost lines with no rate
 */
function cashflow_data(): array {
    $fixedAvailable = studio_costs_available();
    return cashflow_compute(
        payments_rows('paid', 0),
        array_merge(payments_rows('waiting'), payments_rows('expected')),
        cashflow_receipts(), cashflow_opening(),
        $fixedAvailable ? studio_cost_items() : [], $fixedAvailable, date('Y-m')
    );
}

/** The arithmetic of cashflow_data(), with no database: tools/cashflow_test.php tries it. */
function cashflow_compute(array $paid, array $upcoming, array $receipts, ?array $opening,
                          array $items, bool $fixedAvailable, string $thisYm): array {
    $unconverted = 0; $undated = 0;
    $invoicesBy = []; $invRowsBy = []; $inRowsBy = [];
    $earliest = $thisYm;
    foreach ($paid as $r) {
        if (!$r['paid_date']) { $undated++; continue; }
        if ($r['usd'] === null) { $unconverted++; continue; }
        $ym = substr((string)$r['paid_date'], 0, 7);
        $invoicesBy[$ym] = ($invoicesBy[$ym] ?? 0) + $r['usd'];
        $invRowsBy[$ym][] = $r;
        if ($ym < $earliest) $earliest = $ym;
    }
    $inBy = [];
    foreach ($receipts as $r) {
        $ym = substr((string)$r['received_date'], 0, 7);
        $inBy[$ym] = ($inBy[$ym] ?? 0) + $r['amount'];
        $inRowsBy[$ym][] = $r;
        if ($ym < $earliest) $earliest = $ym;
    }
    foreach ($items as $it) {
        $from = substr((string)($it['effective_from'] ?? ''), 0, 7);
        if ($from !== '' && $from < $earliest) $earliest = $from;
    }

    // Where the months start: the starting balance's month when there is one
    // (nothing before it can change the balance), else the earliest money, at
    // most two years back so a long-ago one-off does not draw fifty empty rows.
    $floor = date('Y-m', strtotime($thisYm . '-01 -' . (CASHFLOW_MAX_MONTHS - 1) . ' month'));
    $start = $opening ? substr($opening['as_of'], 0, 7) : max($earliest, $floor);

    $months = []; $fixedUnpriced = [];
    $bal = $opening ? $opening['amount'] : null;
    foreach (sc_months($start . '-01', $thisYm . '-01') as $ym) {
        $fc = $items ? sc_monthly_cost($items, $ym, true) : ['cost' => 0.0, 'unpriced' => []];
        foreach ($fc['unpriced'] as $n) $fixedUnpriced[$n] = true;
        $inv = round($invoicesBy[$ym] ?? 0, 2);
        $fixed = round($fc['cost'], 2);
        $in = round($inBy[$ym] ?? 0, 2);
        $out = $inv + $fixed;
        if ($bal !== null) $bal = round($bal + $in - $out, 2);
        // What makes up the month, for the rows that open under it (David,
        // 2026-12-10: "make it clickable to display the invoices and fixed
        // costs that are summing the whole amount").
        $fixedRows = [];
        foreach ($items as $it) {
            $c = sc_item_month_cost($it, $ym, true);
            if ($c !== null && round($c, 2) != 0.0) {
                $fixedRows[] = ['name' => (string)($it['name'] ?? ''), 'category' => (string)($it['category'] ?? ''),
                                'period' => (string)($it['period'] ?? ''), 'cost' => round($c, 2)];
            }
        }
        $months[$ym] = ['invoices' => $inv, 'fixed' => $fixed, 'out' => $out, 'in' => $in,
                        'net' => round($in - $out, 2), 'balance' => $bal,
                        'invoice_rows' => $invRowsBy[$ym] ?? [], 'fixed_rows' => $fixedRows,
                        'receipt_rows' => $inRowsBy[$ym] ?? []];
    }

    $nextYm = date('Y-m', strtotime($thisYm . '-01 +1 month'));
    $next = $items ? sc_monthly_cost($items, $nextYm, true) : ['cost' => 0.0];

    return [
        'months' => $months, 'paid' => $paid, 'receipts' => $receipts, 'upcoming' => $upcoming,
        'next_fixed' => ['ym' => $nextYm, 'cost' => round($next['cost'], 2)],
        'opening' => $opening, 'balance' => $bal,
        'unconverted' => $unconverted, 'undated' => $undated,
        'fixed_unpriced' => array_keys($fixedUnpriced),
        'fixed_available' => $fixedAvailable,
    ];
}
