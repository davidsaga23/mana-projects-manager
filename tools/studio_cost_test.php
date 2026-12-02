<?php
/**
 * Proves includes/studiocost_calc.php against the spec's worked example (4.7)
 * and its acceptance checks (section 10). No database needed.
 *
 *   php tools/studio_cost_test.php
 *
 * Command line only: on the web server it does nothing, so deploying it is
 * harmless.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../includes/studiocost_calc.php';

$fails = 0; $passes = 0;
function check(string $what, $got, $want, float $tol = 0.005): void {
    global $fails, $passes;
    $ok = is_float($want) || is_int($want) ? abs((float)$got - (float)$want) <= $tol : $got === $want;
    if ($ok) { $passes++; echo "  ok    $what = " . (is_float($got) ? number_format($got, 4, '.', '') : var_export($got, true)) . "\n"; }
    else     { $fails++;  echo "  FAIL  $what: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n"; }
}

// ---- the worked example: illustrative figures, not real ----------------------
$items = [
    ['name' => 'Leadership payroll', 'amount' => 12000, 'currency' => 'USD', 'period' => 'monthly',
     'effective_from' => '2026-01-01', 'effective_to' => null],
    ['name' => 'Office rent', 'amount' => 1500, 'currency' => 'USD', 'period' => 'monthly',
     'effective_from' => '2026-01-01', 'effective_to' => null],
    ['name' => 'Licences', 'amount' => 6000, 'currency' => 'USD', 'period' => 'annual',
     'effective_from' => '2026-01-01', 'effective_to' => null],
];
$rate = fn($ym) => sc_day_rate($items, 3, 21, $ym);

echo "Worked example (spec 4.7), Monday to Friday only\n";
check('monthly cost Dec 2026', sc_monthly_cost($items, '2026-12')['cost'], 14000.0);
check('day rate (shown 222.22)', round($rate('2026-12'), 2), 222.22);
$wd = sc_working_days_by_month('2026-11-13', '2027-01-19');
check('working days Nov', $wd['2026-11'], 12);
check('working days Dec', $wd['2026-12'], 23);
check('working days Jan', $wd['2027-01'], 13);
$perWeek = sc_spread_per_week(9, $wd);
check('lead days Nov', $perWeek['2026-11'], 21.6);
check('lead days Dec', $perWeek['2026-12'], 41.4);
check('lead days Jan', $perWeek['2027-01'], 23.4);
$c = sc_cost($perWeek, $rate);
check('total lead days', $c['days'], 86.4);
check('total cost 19,200.00', round($c['cost'], 2), 19200.00);
check('Nov cost 4,800.00 (rate unrounded)', round($perWeek['2026-11'] * $rate('2026-11'), 2), 4800.00);

echo "Total days mode: 86.4 days spread over the same range gives the same cost\n";
$tot = sc_cost(sc_spread_total(86.4, $wd), $rate);
check('total-mode cost', round($tot['cost'], 2), 19200.00);

echo "December for the pool (capacity 69, booked 41.4, collected 9,200, unrecovered 4,800)\n";
$dec = sc_month_recovery(3, 23, 41.4, 41.4 * $rate('2026-12'), sc_monthly_cost($items, '2026-12', true)['cost']);
check('capacity', $dec['capacity'], 69);
check('collected', round($dec['collected'], 2), 9200.00);
check('unrecovered', round($dec['unrecovered'], 2), 4800.00);
check('not over capacity', $dec['over'], false);
check('booking 70 days is over capacity', sc_month_recovery(3, 23, 70, 0, 0)['over'], true);

echo "Delivery slips a week: +9 lead days, +2,000.00\n";
$slip = sc_cost(sc_spread_per_week(9, sc_working_days_by_month('2026-11-13', '2027-01-26')), $rate);
check('days after slip', $slip['days'], 95.4);
check('extra cost', round($slip['cost'] - $c['cost'], 2), 2000.00);

echo "On Anima's studio calendar (US holidays: Thanksgiving, Christmas, New Year)\n";
$us = ['2026-11-26' => 1, '2026-11-27' => 1, '2026-12-25' => 1, '2027-01-01' => 1];
$wdUs = sc_working_days_by_month('2026-11-13', '2027-01-19', $us);
check('working days', array_sum($wdUs), 44);
$cu = sc_cost(sc_spread_per_week(9, $wdUs), $rate);
check('lead days', $cu['days'], 79.2);
check('cost', round($cu['cost'], 2), 17600.00);

echo "Acceptance checks (spec 10)\n";
check('annual licence = one twelfth a month', sc_item_month_cost($items[2], '2026-05'), 500.0);
$withOT = array_merge($items, [['name' => 'Overtime', 'amount' => 900, 'currency' => 'USD', 'period' => 'one_off',
                                'effective_from' => '2026-12-15', 'effective_to' => null]]);
check('one-off overtime leaves the rate alone', sc_day_rate($withOT, 3, 21, '2026-12'), $rate('2026-12'), 1e-9);
check('one-off overtime is in pool cost for its month', sc_monthly_cost($withOT, '2026-12', true)['cost'], 14900.0);
check('one-off overtime not in another month', sc_monthly_cost($withOT, '2027-01', true)['cost'], 14000.0);
// A raise from 2027-01-01: the old row closes, a new one opens.
$raised = $items;
$raised[0]['effective_to'] = '2026-12-31';
$raised[] = ['name' => 'Leadership payroll', 'amount' => 15000, 'currency' => 'USD', 'period' => 'monthly',
             'effective_from' => '2027-01-01', 'effective_to' => null];
check('change from a date: earlier month unchanged', sc_day_rate($raised, 3, 21, '2026-12'), $rate('2026-12'), 1e-9);
check('change from a date: later month moves', round(sc_day_rate($raised, 3, 21, '2027-01'), 2), round(17000 / 63, 2));
// Proration: rent starting on the 16th of a 30-day month counts 15/30.
$half = ['amount' => 1500, 'currency' => 'USD', 'period' => 'monthly', 'effective_from' => '2026-11-16', 'effective_to' => null];
check('mid-month start prorated', sc_item_month_cost($half, '2026-11'), 750.0);
// Another currency at the item's own fixed rate.
$mxn = ['amount' => 20000, 'currency' => 'MXN', 'usd_per_unit' => 0.05, 'period' => 'monthly',
        'effective_from' => '2026-01-01', 'effective_to' => null];
check('pesos at the fixed rate', sc_item_month_cost($mxn, '2026-11'), 1000.0);
check('a currency with no rate is not priced', sc_item_month_cost(array_merge($mxn, ['usd_per_unit' => null]), '2026-11'), null);

echo "A show's studio days: logged time drains the total; past it is over budget\n";
$show = sc_show_studio_days(86.4, $wd, ['2026-11' => 20, '2026-12' => 30], $rate, '2026-12');
check('forecast = plan while under', round($show['forecast_cost'], 2), 19200.00);
check('days left', $show['left_days'], 36.4);
$overShow = sc_show_studio_days(86.4, $wd, ['2026-11' => 40, '2026-12' => 56.4], $rate, '2026-12');
check('10 days over', $overShow['over_days'], 10.0);
check('forecast = plan + 10 days', round($overShow['forecast_cost'], 2), round(19200 + 10 * 14000 / 63, 2));
check('a second show changes nothing on the first',
      round(sc_show_studio_days(86.4, $wd, [], $rate, '2026-12')['forecast_cost'], 2), 19200.00);

echo "Every logged day is priced at the show's one rate, whatever the month\n";
$gap = fn($ym) => $ym === '2027-02' ? null : $rate($ym);
$gapShow = sc_show_studio_days(86.4, $wd, ['2026-12' => 0.6, '2027-02' => 1.7], $gap, '2026-12');
check('2.3 days at the show rate', round($gapShow['logged_cost'], 2), round(2.3 * $gapShow['rate'], 2));
$flat = fn($ym) => 168.25;
$flatShow = sc_show_studio_days(10, ['2026-11' => 21], ['2026-11' => 0.6, '2026-12' => 1.7], $flat, '2026-12');
check('2.3 × 168.25 = 386.98', round($flatShow['logged_cost'], 2), 386.98);

echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
