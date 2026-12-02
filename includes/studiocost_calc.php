<?php
/**
 * The studio day rate: the arithmetic, and nothing else.
 *
 * David, 2026-11-24: "The idea is that we can sum payroll + rent + licenses or
 * any other fixed cost, get a daily cost as Studio cost and then I'll add the
 * total days for that in the headcount and dates." The studio's fixed costs
 * (leadership payroll as ONE monthly figure from Jorik, rent, licences) are
 * summed per month and divided by headcount × 21 working days; a show books a
 * number of studio days, and costs those days at that rate.
 *
 * ⚠ PURE FUNCTIONS ONLY. No database, no session, no require. Everything comes
 * in as arguments (the cost items, the holiday list) and goes out as numbers,
 * so tools/studio_cost_test.php can prove them against the worked example in
 * the spec (rate 222.22, 86.4 days, 19,200.00) on any machine with PHP and no
 * database. includes/studiocost.php reads the data and calls these.
 *
 * ⚠ THE RATE IS NEVER ROUNDED INSIDE A SUM. 14,000 / 63 is 222.2222…; the
 * screen shows 222.22, but 21.6 days × 222.22 is 4,799.95 where the true figure
 * is 4,800.00. Costs are summed at full precision and rounded to cents once, at
 * the end, the same rule expense_projection() follows for a row's cost.
 *
 * An item is an array with: amount, currency ('USD' or another code),
 * usd_per_unit (the item's own fixed exchange rate, null for USD), period
 * ('monthly' | 'annual' | 'one_off'), effective_from ('Y-m-d'), effective_to
 * ('Y-m-d' or null for open-ended).
 */

/** Standard working days in a month, the divisor of every day rate (DECISIONS 2026-11-02). */
const STUDIO_DAYS_PER_MONTH_DEFAULT = 21;

/** The item's amount in dollars: as typed when it is USD, else at its own fixed rate. */
function sc_item_usd(array $item): ?float {
    $amt = (float)($item['amount'] ?? 0);
    $cur = strtoupper(trim((string)($item['currency'] ?? 'USD'))) ?: 'USD';
    if ($cur === 'USD') return $amt;
    $r = $item['usd_per_unit'] ?? null;
    if ($r === null || (float)$r <= 0) return null;   // no fixed rate: cannot be priced
    return $amt * (float)$r;
}

/** 'Y-m' for every month a date range touches, in order. */
function sc_months(string $from, string $to): array {
    if ($to < $from) return [];
    $out = [];
    $d = new DateTime(substr($from, 0, 7) . '-01');
    $end = substr($to, 0, 7);
    for ($i = 0; $i < 600; $i++) {
        $ym = $d->format('Y-m');
        if ($ym > $end) break;
        $out[] = $ym;
        $d->modify('+1 month');
    }
    return $out;
}

/** First and last day of a 'Y-m' month. */
function sc_month_bounds(string $ym): array {
    $first = $ym . '-01';
    return [$first, (new DateTime($first))->format('Y-m-t')];
}

/**
 * What one item costs the studio in month $ym, in dollars (spec 4.1).
 *
 * Monthly: its amount. Annual: amount ÷ 12 for each month it covers. Starting
 * or ending mid-month: prorated by the calendar days it is in effect. One-off
 * items count only when $withOneOffs is true and they are dated in the month:
 * they are spent money (overtime paid), never part of the rate.
 * Returns null when the item is in a currency with no fixed rate.
 */
function sc_item_month_cost(array $item, string $ym, bool $withOneOffs = false): ?float {
    [$mFirst, $mLast] = sc_month_bounds($ym);
    $from = (string)($item['effective_from'] ?? '');
    $to   = (string)($item['effective_to'] ?? '');
    $period = (string)($item['period'] ?? 'monthly');

    if ($period === 'one_off') {
        if (!$withOneOffs) return 0.0;
        return ($from >= $mFirst && $from <= $mLast) ? sc_item_usd($item) : 0.0;
    }

    $start = ($from !== '' && $from > $mFirst) ? $from : $mFirst;
    $end   = ($to !== '' && $to < $mLast) ? $to : $mLast;
    if ($end < $start) return 0.0;

    $usd = sc_item_usd($item);
    if ($usd === null) return null;
    $perMonth = $period === 'annual' ? $usd / 12 : $usd;

    $daysInMonth = (int)(new DateTime($mLast))->format('j');
    $inEffect = (int)(new DateTime($start))->diff(new DateTime($end))->days + 1;
    return $perMonth * $inEffect / $daysInMonth;
}

/**
 * The studio's cost in month $ym (spec 4.1): every item in effect that month.
 * 'unpriced' lists the items left out because their currency has no rate.
 */
function sc_monthly_cost(array $items, string $ym, bool $withOneOffs = false): array {
    $sum = 0.0; $unpriced = [];
    foreach ($items as $it) {
        $c = sc_item_month_cost($it, $ym, $withOneOffs);
        if ($c === null) { $unpriced[] = (string)($it['name'] ?? 'item'); continue; }
        $sum += $c;
    }
    return ['cost' => $sum, 'unpriced' => $unpriced];
}

/**
 * The studio day rate in month $ym (spec 4.2):
 *   monthly cost ÷ (headcount × standard working days per month).
 * A FIXED standard (21), on purpose, so the rate does not move between a short
 * month and a long one. Null when there is nothing to divide by or nothing in it.
 */
function sc_day_rate(array $items, int $headcount, float $daysPerMonth, string $ym): ?float {
    if ($headcount <= 0 || $daysPerMonth <= 0) return null;
    $cost = sc_monthly_cost($items, $ym)['cost'];
    if ($cost <= 0) return null;
    return $cost / ($headcount * $daysPerMonth);
}

/** Mon–Fri and not in $holidays (keyed 'Y-m-d'), the rule includes/calendar.php uses. */
function sc_is_working_day(string $date, array $holidays): bool {
    if (isset($holidays[$date])) return false;
    return (int)(new DateTime($date))->format('N') < 6;
}

/** Working days per month across a range, both ends counted: ['2026-11' => 12, ...]. */
function sc_working_days_by_month(string $from, string $to, array $holidays = []): array {
    $out = [];
    if ($from === '' || $to === '' || $to < $from) return $out;
    foreach (sc_months($from, $to) as $ym) $out[$ym] = 0;
    $d = new DateTime($from);
    $end = new DateTime($to);
    for ($i = 0; $i < 5000 && $d <= $end; $i++) {
        $s = $d->format('Y-m-d');
        if (sc_is_working_day($s, $holidays)) $out[substr($s, 0, 7)]++;
        $d->modify('+1 day');
    }
    return $out;
}

/**
 * A TOTAL of days spread over the range in proportion to its working days (spec
 * 4.3, "Total" mode; David chose total days, 2026-11-24). Only matters when the
 * rate differs between months; the sum is always the total typed.
 */
function sc_spread_total(float $totalDays, array $wdByMonth): array {
    $sum = array_sum($wdByMonth);
    $out = [];
    foreach ($wdByMonth as $ym => $wd) $out[$ym] = $sum > 0 ? $totalDays * $wd / $sum : 0.0;
    return $out;
}

/** Days per week over the range (spec 4.3, "Per week"): days_per_week ÷ 5 × working days. */
function sc_spread_per_week(float $daysPerWeek, array $wdByMonth): array {
    $out = [];
    foreach ($wdByMonth as $ym => $wd) $out[$ym] = $daysPerWeek / 5 * $wd;
    return $out;
}

/**
 * Days × that month's rate, summed (spec 4.4). $rateFor is a callable ym => ?rate.
 * Unrounded; round the result for display. 'unpriced_days' are days in a month
 * with no rate, never priced at zero.
 */
function sc_cost(array $daysByMonth, callable $rateFor): array {
    $cost = 0.0; $days = 0.0; $unpriced = 0.0; $unpricedMonths = [];
    foreach ($daysByMonth as $ym => $d) {
        $d = (float)$d;
        $days += $d;
        $r = $rateFor($ym);
        if ($r === null) {
            $unpriced += $d;
            if ($d > 0) $unpricedMonths[] = (string)$ym;
            continue;
        }
        $cost += $d * $r;
    }
    return ['days' => $days, 'cost' => $cost, 'unpriced_days' => $unpriced, 'unpriced_months' => $unpricedMonths,
            'rate' => $days - $unpriced > 0 ? $cost / ($days - $unpriced) : null];
}

/**
 * A show's studio days: the plan, what has been logged, and the forecast.
 *
 * David, 2026-11-24: "days allocated for the whole project ... and if the logged
 * days drained the pool days, then we start registering overbudget for that",
 * and "What should be charged is the time logged".
 *   planned  = the total typed, spread over the show's working days, at each
 *              month's rate;
 *   logged   = leadership's logged days, at the rate of the month they were in;
 *   forecast = the plan until the logged days pass it, then the plan plus the
 *              days beyond it at the latest rate. It never falls below the plan:
 *              an unused day is not a saving until the show is over.
 *
 * $loggedByMonth is ['Y-m' => days]. $latestYm is the month whose rate prices
 * the overrun (normally this month).
 */
function sc_show_studio_days(float $plannedDays, array $wdByMonth, array $loggedByMonth,
                             callable $rateFor, string $latestYm): array {
    $plan = sc_cost(sc_spread_total($plannedDays, $wdByMonth), $rateFor);
    // A show with no dates still has a plan: price it at the latest rate.
    if (!$wdByMonth && $plannedDays > 0) {
        $r = $rateFor($latestYm);
        $plan = ['days' => $plannedDays, 'cost' => $r === null ? 0.0 : $plannedDays * $r,
                 'unpriced_days' => $r === null ? $plannedDays : 0.0,
                 'unpriced_months' => $r === null ? [$latestYm] : [], 'rate' => $r];
    }
    $log = sc_cost($loggedByMonth, $rateFor);
    $latest = $rateFor($latestYm);
    // Logged days in a month with no fixed costs are priced at the show's rate,
    // never at zero (David, 2026-12-02: 2.3 days × 168.25 read 99.55, because
    // most of the days fell in a month Studio finances had no costs for). The
    // screen says which months, so the costs can be added for them.
    $fallback = $plan['rate'] ?? $latest;
    $logUnpriced = $log['unpriced_days'];
    if ($logUnpriced > 0 && $fallback !== null) {
        $log['cost'] += $logUnpriced * $fallback;
    }
    $over = max(0.0, $log['days'] - $plannedDays);
    $overRate = $latest ?? $fallback;
    $forecast = $plan['cost'] + ($overRate === null ? 0.0 : $over * $overRate);
    return [
        'planned_days'  => $plannedDays,
        'planned_cost'  => $plan['cost'],
        'logged_days'   => $log['days'],
        'logged_cost'   => $log['cost'],
        'over_days'     => $over,
        'left_days'     => $plannedDays - $log['days'],
        'forecast_cost' => $forecast,
        'rate'          => $plan['rate'] ?? $latest,
        // Days in months with no fixed costs, so no rate (David, 2026-11-30: 21
        // days read 2,409.09 because December and January had no costs). Never
        // priced at zero quietly: every screen that shows the cost says so.
        'unpriced_days' => $plan['unpriced_days'],
        'unpriced_months' => $plan['unpriced_months'],
        // Logged days priced at the show's rate because their month had no costs.
        'logged_unpriced_days'   => $fallback !== null ? $logUnpriced : 0.0,
        'logged_unpriced_months' => $fallback !== null ? $log['unpriced_months'] : [],
    ];
}

/**
 * Capacity and recovery for one month (spec 4.6), for the follow-up view.
 * $booked and $collected are the sums across every show for that month.
 */
function sc_month_recovery(int $headcount, int $workingDays, float $booked, float $collected,
                           float $poolCost): array {
    $capacity = $headcount * $workingDays;
    return [
        'capacity'    => $capacity,
        'booked'      => $booked,
        'over'        => $booked > $capacity + 1e-9,
        'collected'   => $collected,
        'pool_cost'   => $poolCost,
        'unrecovered' => $poolCost - $collected,
    ];
}
