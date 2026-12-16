<?php
/**
 * The studio's fixed costs and the studio day rate: reading and saving.
 *
 * David, 2026-11-24 (docs/DECISIONS.md, "The studio day rate"): "sum payroll +
 * rent + licenses or any other fixed cost, get a daily cost as Studio cost and
 * then I'll add the total days for that in the headcount and dates." Leadership
 * payroll comes from Jorik as ONE monthly figure for David, Tim and Renata; no
 * personal salary is kept for them anywhere. A show books studio days on Dates &
 * headcount (projects.studio_days, migration 110); their logged time draws that
 * down, and logging past it is over budget.
 *
 * ⚠ ADMIN ONLY. The costs, the rate and anything priced with them live in the
 * finance database and go through finance_db(), which is null for everybody
 * else. The DAYS are in the main database on purpose: Production plans them.
 *
 * ⚠ GUARDED. Until finance_install_20.sql is applied every reader returns
 * "nothing set up", and every show's forecast is exactly what it was.
 *
 * The arithmetic is in studiocost_calc.php, pure and tested
 * (tools/studio_cost_test.php).
 */

require_once __DIR__ . '/money.php';
require_once __DIR__ . '/timelog.php';      // tl_step_expr(), time_logs_available()
require_once __DIR__ . '/studiocost_calc.php';
// fmt_money_plain() lives in finance.php, which itself loads this file lazily
// from expense_projection(); require_once makes the circle harmless.
require_once __DIR__ . '/finance.php';

/** Has finance_install_20 been applied? */
function studio_costs_available(): bool {
    return finance_configured() && can_see_money()
        && finance_column_exists('studio_fixed_costs', 'id')
        && finance_column_exists('studio_cost_members', 'crew_id');
}

/** Has migration 110 (the days) been applied? */
function studio_days_available(PDO $pdo): bool {
    return column_exists($pdo, 'projects', 'studio_days');
}

/**
 * The Studio cost group: its id, headcount, days a month and hours a day.
 * Defaults (3, 21, 8) when the table is not there or has no row.
 */
function studio_pool(): array {
    static $pool = null;
    if ($pool !== null) return $pool;
    $pool = ['id' => 0, 'name' => 'Studio', 'headcount' => 3,
             'working_days_per_month' => (float)STUDIO_DAYS_PER_MONTH_DEFAULT, 'hours_per_day' => 8.0];
    if (!studio_costs_available()) return $pool;
    try {
        $r = finance_db()->query('SELECT * FROM studio_cost_pools WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch();
        if ($r) {
            $pool = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'headcount' => (int)$r['headcount'],
                     'working_days_per_month' => (float)$r['working_days_per_month'],
                     'hours_per_day' => (float)$r['hours_per_day']];
        }
    } catch (Throwable $e) {
        error_log('[Anima studio costs] ' . $e->getMessage());
    }
    return $pool;
}

/** Every cost line of the Studio group, oldest first, shaped for studiocost_calc.php. */
function studio_cost_items(): array {
    static $items = null;
    if ($items !== null) return $items;
    $items = [];
    if (!studio_costs_available()) return $items;
    $pool = studio_pool();
    try {
        $q = finance_db()->prepare(
            'SELECT * FROM studio_fixed_costs WHERE pool_id = ? ORDER BY effective_from, id'
        );
        $q->execute([$pool['id']]);
        foreach ($q as $r) {
            $r['amount'] = (float)$r['amount'];
            $r['usd_per_unit'] = $r['usd_per_unit'] !== null ? (float)$r['usd_per_unit'] : null;
            $items[] = $r;
        }
    } catch (Throwable $e) {
        error_log('[Anima studio costs] ' . $e->getMessage());
    }
    return $items;
}

/** The studio day rate in month 'Y-m', or null when nothing is set up. */
function studio_day_rate(string $ym): ?float {
    $p = studio_pool();
    return sc_day_rate(studio_cost_items(), (int)$p['headcount'], (float)$p['working_days_per_month'], $ym);
}

/**
 * crew ids whose logged time draws a show's studio days down: EVERY salaried
 * person (the Salaried tick on Users) except Junior (David, 2026-12-02: "it is
 * important it has all the time from all the salaried people except for
 * Junior"). This replaced the tick list on Studio finances, which had left
 * time out when the wrong people, or nobody, were ticked.
 *
 * Junior is told apart by his own monthly salary on his person page
 * (crew_terms.monthly_salary, finance_install_17): a salaried person with a
 * salary of their own is priced on the department rows they work, at salary
 * ÷ 21, so counting them here as well would cost them twice. Leadership keeps
 * no salary of its own (it is the payroll line on Studio finances).
 */
function studio_counting_ids(PDO $pdo): array {
    if (!column_exists($pdo, 'users', 'is_salaried')) return [];
    try {
        $ids = array_map('intval', $pdo->query(
            "SELECT DISTINCT crew_id FROM users WHERE is_salaried = 1 AND crew_id IS NOT NULL"
        )->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];
    }
    if (!$ids) return [];
    $own = studio_own_salary_ids($ids);
    return array_values(array_diff($ids, $own));
}

/** Of these crew ids, the ones with their own monthly salary (Junior). */
function studio_own_salary_ids(array $ids): array {
    if (!$ids || !function_exists('salary_available')) return [];
    try {
        if (!salary_available()) return [];
        $in = implode(',', array_map('intval', $ids));
        return array_map('intval', finance_db()->query(
            "SELECT crew_id FROM crew_terms WHERE crew_id IN ({$in}) AND monthly_salary > 0"
        )->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}

/** Names for a list of crew ids, in name order. */
function studio_member_names(PDO $pdo, array $ids): array {
    if (!$ids) return [];
    $in = implode(',', array_map('intval', $ids));
    try {
        return $pdo->query("SELECT name FROM crew WHERE id IN ({$in}) ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return [];
    }
}

/** crew ids ticked on Studio finances (may be empty). */
function studio_member_ids(): array {
    if (!studio_costs_available()) return [];
    try {
        $q = finance_db()->prepare('SELECT crew_id FROM studio_cost_members WHERE pool_id = ?');
        $q->execute([studio_pool()['id']]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}

/** A project's studio days, or null when none are booked (or 110 is pending). */
function project_studio_days(PDO $pdo, int $projectId): ?float {
    if (!studio_days_available($pdo)) return null;
    $q = $pdo->prepare('SELECT studio_days FROM projects WHERE id = ?');
    $q->execute([$projectId]);
    $v = $q->fetchColumn();
    return ($v === null || $v === false) ? null : (float)$v;
}

/**
 * Leadership's logged days on a show, per month: ['Y-m' => days].
 *
 * EVERY task on the show counts: Desk time on the show, cards, and department
 * tasks (David, 2026-12-01: "that should include default tasks and any other
 * task related to that project"). Leadership is never priced on a department
 * row, so their time is costed here and only here. Hours become days at the
 * Studio group's hours per day.
 */
function studio_logged_by_month(PDO $pdo, int $projectId, array $memberIds): array {
    if (!$memberIds || !function_exists('time_logs_available') || !time_logs_available($pdo)) return [];
    $hpd = (float)studio_pool()['hours_per_day'] ?: 8.0;
    $in = implode(',', array_map('intval', $memberIds));
    try {
        $q = $pdo->prepare(
            "SELECT DATE_FORMAT(tl.log_date, '%Y-%m') AS ym, COALESCE(SUM(tl.minutes), 0) AS mins
               FROM time_logs tl
              WHERE tl.project_id = ? AND tl.crew_id IN ({$in})
              GROUP BY ym"
        );
        $q->execute([$projectId]);
    } catch (PDOException $e) {
        return [];
    }
    $out = [];
    foreach ($q as $r) {
        $d = (float)$r['mins'] / 60 / $hpd;
        if ($d > 0) $out[(string)$r['ym']] = $d;
    }
    return $out;
}

/**
 * The studio line of one show's projection, or null when it books no days.
 *
 * The planned days are spread over the show's working days (the studio calendar,
 * the same count Dates & headcount uses) and priced at each month's rate, so a
 * change of payroll from a date moves only the months after it. Logged days are
 * all priced at the show's one rate. See sc_show_studio_days().
 */
function studio_projection_line(PDO $pdo, array $project): ?array {
    $days = project_studio_days($pdo, (int)$project['id']);
    if ($days === null || $days <= 0) return null;

    $holidays = function_exists('non_working_days') ? non_working_days($pdo) : [];
    $start = (string)($project['start_date'] ?? '');
    $end   = (string)($project['delivery_date'] ?? '');
    $wd = ($start !== '' && $end !== '') ? sc_working_days_by_month($start, $end, $holidays) : [];

    $available = studio_costs_available();
    $members = $available ? studio_counting_ids($pdo) : [];
    $logged = studio_logged_by_month($pdo, (int)$project['id'], $members);
    $rates = [];
    $rateFor = function (string $ym) use (&$rates, $available) {
        if (!$available) return null;
        return $rates[$ym] ??= studio_day_rate($ym);
    };
    $s = sc_show_studio_days($days, $wd, $logged, $rateFor, date('Y-m'));
    $priced = $available && $s['unpriced_days'] < $days;

    return $s + [
        'set_up'        => $available,
        'priced'        => $priced,
        'members'       => count($members),
        'member_names'  => studio_member_names($pdo, $members),
        'dated'         => (bool)$wd,
        'cost'          => $priced ? round($s['forecast_cost'], 2) : null,
        'planned_cost'  => $priced ? round($s['planned_cost'], 2) : null,
        'logged_value'  => $priced ? round($s['logged_cost'], 2) : null,
        'spread'        => sc_spread_total($days, $wd),
        // "Dec 2026, Jan 2027" for the warning, or ''.
        'unpriced_text' => implode(', ', array_map(fn($m) => date('M Y', strtotime($m . '-01')),
                                                   $s['unpriced_months'] ?? [])),
    ];
}

// ---- saving (Studio finances, admins only) ----------------------------------

/** The kinds a cost line can be, as stored and as shown. */
function studio_cost_categories(): array {
    return ['payroll' => 'Payroll', 'rent' => 'Rent', 'license' => 'Licences', 'service' => 'Service',
            'overtime' => 'Overtime', 'other' => 'Other'];
}

function studio_cost_periods(): array {
    return ['monthly' => 'a month', 'annual' => 'a year (÷ 12 a month)', 'one_off' => 'once (not in the rate)'];
}

/** Validate a typed cost line. Returns the clean row or throws with what to fix. */
function studio_cost_input(array $in): array {
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '') throw new RuntimeException('Give the cost a name, e.g. "Office rent".');
    $cat = (string)($in['category'] ?? 'other');
    if (!isset(studio_cost_categories()[$cat])) $cat = 'other';
    $period = (string)($in['period'] ?? 'monthly');
    if (!isset(studio_cost_periods()[$period])) $period = 'monthly';
    $raw = str_replace([',', ' '], ['', ''], trim((string)($in['amount'] ?? '')));
    if ($raw === '' || !is_numeric($raw) || (float)$raw < 0) {
        throw new RuntimeException('"' . $raw . '" is not an amount. Type a number, e.g. 1500.');
    }
    $from = trim((string)($in['effective_from'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) throw new RuntimeException('Choose the date the cost starts.');
    $cur = strtoupper(trim((string)($in['currency'] ?? 'USD'))) ?: 'USD';
    if (!preg_match('/^[A-Z]{3}$/', $cur)) throw new RuntimeException('A currency is three letters, e.g. USD or MXN.');
    $fx = null;
    if ($cur !== 'USD') {
        $fxRaw = str_replace(',', '.', trim((string)($in['usd_per_unit'] ?? '')));
        if ($fxRaw === '' || !is_numeric($fxRaw) || (float)$fxRaw <= 0) {
            throw new RuntimeException('A cost in ' . $cur . ' needs its one fixed rate: how many dollars one ' . $cur . ' buys.');
        }
        $fx = (float)$fxRaw;
    }
    return ['name' => mb_substr($name, 0, 120), 'category' => $cat, 'amount' => round((float)$raw, 2),
            'currency' => $cur, 'usd_per_unit' => $fx, 'period' => $period, 'effective_from' => $from,
            'notes' => mb_substr(trim((string)($in['notes'] ?? '')), 0, 255) ?: null];
}

function studio_cost_add(array $in, string $who): string {
    if (!studio_costs_available()) throw new RuntimeException('Studio costs need finance update 20 first.');
    $r = studio_cost_input($in);
    finance_db()->prepare(
        'INSERT INTO studio_fixed_costs (pool_id, name, category, amount, currency, usd_per_unit, period,
                                         effective_from, notes, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([studio_pool()['id'], $r['name'], $r['category'], $r['amount'], $r['currency'],
                $r['usd_per_unit'], $r['period'], $r['effective_from'], $r['notes'], $who ?: null]);
    return 'Added "' . $r['name'] . '".';
}

/** One line by id, or null. */
function studio_cost_get(int $id): ?array {
    if (!studio_costs_available()) return null;
    $q = finance_db()->prepare('SELECT * FROM studio_fixed_costs WHERE id = ? AND pool_id = ?');
    $q->execute([$id, studio_pool()['id']]);
    return $q->fetch() ?: null;
}

/**
 * A new amount (or rate) from a date: the old line ends the day before, a new
 * one opens. The old line is never overwritten, so earlier months keep their
 * rate (spec 5; acceptance check "changes no earlier month").
 */
function studio_cost_change(int $id, array $in, string $who): string {
    $old = studio_cost_get($id);
    if (!$old) throw new RuntimeException('That cost is no longer there. Reload the page.');
    if ($old['effective_to'] !== null) throw new RuntimeException('That cost has already ended.');
    $r = studio_cost_input(array_merge($old, ['usd_per_unit' => $old['usd_per_unit']], $in));
    if ($r['effective_from'] <= $old['effective_from']) {
        throw new RuntimeException('The change must start after ' . $old['effective_from']
            . ', when this cost started. To correct a typo instead, end it and add it again.');
    }
    $endOld = (new DateTime($r['effective_from']))->modify('-1 day')->format('Y-m-d');
    $db = finance_db();
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE studio_fixed_costs SET effective_to = ? WHERE id = ?')->execute([$endOld, $id]);
        $db->prepare(
            'INSERT INTO studio_fixed_costs (pool_id, name, category, amount, currency, usd_per_unit, period,
                                             effective_from, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$old['pool_id'], $r['name'], $r['category'], $r['amount'], $r['currency'],
                    $r['usd_per_unit'], $r['period'], $r['effective_from'], $r['notes'], $who ?: null]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return '"' . $r['name'] . '" is ' . fmt_money_plain($r['amount'], $r['currency']) . ' from ' . $r['effective_from']
         . '; the old amount stays on every month before it.';
}

/** End a line on a date (the last day it counts). */
function studio_cost_end(int $id, string $on, string $who): string {
    $old = studio_cost_get($id);
    if (!$old) throw new RuntimeException('That cost is no longer there. Reload the page.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) throw new RuntimeException('Choose the last day the cost counts.');
    if ($on < $old['effective_from']) throw new RuntimeException('A cost cannot end before it starts (' . $old['effective_from'] . ').');
    finance_db()->prepare('UPDATE studio_fixed_costs SET effective_to = ? WHERE id = ?')->execute([$on, $id]);
    return '"' . $old['name'] . '" ends on ' . $on . '.';
}

/**
 * Rename a cost line, or change its kind or note (David, 2026-11-30: "a way to
 * edit the concept"). The amount, currency and dates are NOT edited here: those
 * change the rate of past months, so they go through "Change from this date".
 */
function studio_cost_rename(int $id, array $in, string $who): string {
    $old = studio_cost_get($id);
    if (!$old) throw new RuntimeException('That cost is no longer there. Reload the page.');
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 120);
    if ($name === '') throw new RuntimeException('Give the cost a name, e.g. "Office rent".');
    $cat = (string)($in['category'] ?? $old['category']);
    if (!isset(studio_cost_categories()[$cat])) $cat = (string)$old['category'];
    $notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 255) ?: null;
    finance_db()->prepare('UPDATE studio_fixed_costs SET name = ?, category = ?, notes = ? WHERE id = ?')
        ->execute([$name, $cat, $notes, $id]);
    return $name === $old['name'] ? 'Saved "' . $name . '".' : 'Renamed "' . $old['name'] . '" to "' . $name . '".';
}

/**
 * Delete a cost line that has ENDED (David, 2026-11-30: "delete finished fixed
 * costs"). A running cost must be ended first, so nothing is deleted by a slip
 * of the mouse. ⚠ The months it covered lose it: their rate drops, and so does
 * any forecast priced at it. What Jorik approved at sign-off is kept in the
 * kick-off snapshot and does not move.
 */
function studio_cost_delete(int $id, string $who): string {
    $old = studio_cost_get($id);
    if (!$old) throw new RuntimeException('That cost is no longer there. Reload the page.');
    if ($old['effective_to'] === null) {
        throw new RuntimeException('"' . $old['name'] . '" is still running. End it first, then it can be deleted.');
    }
    finance_db()->prepare('DELETE FROM studio_fixed_costs WHERE id = ? AND effective_to IS NOT NULL')->execute([$id]);
    error_log('[Anima studio costs] ' . $who . ' deleted "' . $old['name'] . '" ' . $old['amount'] . ' '
              . $old['currency'] . ' ' . $old['effective_from'] . '..' . $old['effective_to']);
    return 'Deleted "' . $old['name'] . '" (' . $old['effective_from'] . ' to ' . $old['effective_to'] . ').';
}

/** Headcount, days a month, hours a day. */
function studio_pool_save(array $in, string $who): string {
    if (!studio_costs_available()) throw new RuntimeException('Studio costs need finance update 20 first.');
    $hc = (int)($in['headcount'] ?? 0);
    $wd = (float)str_replace(',', '.', (string)($in['working_days_per_month'] ?? ''));
    $hpd = (float)str_replace(',', '.', (string)($in['hours_per_day'] ?? ''));
    if ($hc < 1 || $wd <= 0 || $wd > 31 || $hpd <= 0 || $hpd > 24) {
        throw new RuntimeException('Headcount must be at least 1, days a month between 1 and 31, hours a day between 1 and 24.');
    }
    finance_db()->prepare(
        'UPDATE studio_cost_pools SET headcount = ?, working_days_per_month = ?, hours_per_day = ?, updated_by = ? WHERE id = ?'
    )->execute([$hc, $wd, $hpd, $who ?: null, studio_pool()['id']]);
    return 'Saved: ' . $hc . ' people × ' . fmt_num($wd, 1) . ' days a month.';
}

/** Whose logged time counts. Replaces the list. */
function studio_members_save(array $crewIds): string {
    if (!studio_costs_available()) throw new RuntimeException('Studio costs need finance update 20 first.');
    $pid = studio_pool()['id'];
    $db = finance_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM studio_cost_members WHERE pool_id = ?')->execute([$pid]);
        $ins = $db->prepare('INSERT IGNORE INTO studio_cost_members (pool_id, crew_id) VALUES (?, ?)');
        foreach (array_unique(array_map('intval', $crewIds)) as $c) if ($c > 0) $ins->execute([$pid, $c]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return 'Saved whose logged time counts against studio days.';
}

/** "$1,000.00 (MXN 20,000.00)" for a line in another currency; plain dollars otherwise. */
function studio_cost_amount_text(array $it): string {
    $usd = sc_item_usd($it);
    if (strtoupper((string)$it['currency']) === 'USD') return fmt_money_plain((float)$it['amount'], 'USD');
    return ($usd === null ? '—' : fmt_money_plain($usd, 'USD')) . ' (' . $it['currency'] . ' '
         . number_format((float)$it['amount'], 2) . ')';
}
