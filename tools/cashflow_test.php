<?php
/**
 * Proves the Cashflow tab's arithmetic (cashflow_compute() in
 * includes/cashflow.php) with made-up figures, and that the tab draws from them
 * without an error. No database is read, but the includes load db.php, which
 * opens one: run it from a copy of the code whose includes/db.php is replaced by
 *   <?php $config = ['timezone' => 'UTC']; $pdo = null;
 *
 *   php tools/cashflow_test.php            the checks
 *   php tools/cashflow_test.php --html     also write the drawn tab to stdout
 *
 * Command line only: on the web server it does nothing, so deploying it is
 * harmless.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/cashflow_view.php';

$fails = 0; $passes = 0;
function check(string $what, $got, $want): void {
    global $fails, $passes;
    $ok = is_float($want) || is_int($want) ? abs((float)$got - (float)$want) <= 0.005 : $got === $want;
    if ($ok) { $passes++; echo "  ok    $what\n"; }
    else     { $fails++;  echo "  FAIL  $what: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n"; }
}

/** One paid or unpaid invoice, in payments_rows()'s shape. */
function inv(string $state, ?string $paid, ?float $usd, string $due = null, string $kind = 'single'): array {
    return ['kind' => $kind, 'id' => rand(1, 999), 'crew_id' => 1, 'name' => 'Ana Example',
            'invoice_ref' => 'INV-1', 'month' => $kind === 'monthly' ? '2026-10' : null,
            'period_start' => null, 'period_end' => null, 'issued_date' => null, 'due_date' => $due,
            'paid_date' => $paid, 'status' => $state === 'paid' ? 'paid' : 'pending',
            'document_url' => '', 'notes' => '', 'needs_review' => false, 'review_reason' => '',
            'usd' => $usd, 'own' => $usd === null ? ['GBP' => 400.0] : ['USD' => $usd],
            'lines' => [['project_id' => 7, 'project_code' => 'SHOW', 'position' => 'Animation',
                         'amount' => $usd ?? 400.0, 'currency' => $usd === null ? 'GBP' : 'USD']],
            'state' => $state];
}

$items = [   // studio fixed costs: 10,000 a month from Oct 2026, plus a 600 one-off in Nov
    ['name' => 'Payroll', 'amount' => 10000, 'currency' => 'USD', 'period' => 'monthly',
     'effective_from' => '2026-10-01', 'effective_to' => null, 'usd_per_unit' => null],
    ['name' => 'Overtime', 'amount' => 600, 'currency' => 'USD', 'period' => 'one_off',
     'effective_from' => '2026-11-15', 'effective_to' => null, 'usd_per_unit' => null],
];
$paid = [
    inv('paid', '2026-12-03', 2000.0),
    inv('paid', '2026-11-20', 1500.0, null, 'monthly'),
    inv('paid', '2026-11-02', 500.0),
    inv('paid', '2026-09-30', 900.0),          // before the starting balance: not counted
    inv('paid', '2026-11-05', null),            // no fixed rate: left out, counted
    inv('paid', null, 300.0),                   // paid with no date: left out, counted
];
$upcoming = [inv('waiting', null, 800.0, '2026-12-01'), inv('expected', null, 1200.0, '2026-12-20')];
$receipts = [['id' => 1, 'received_date' => '2026-11-10', 'amount' => 30000.0, 'source' => 'Client',
              'project_id' => 7, 'project_code' => 'SHOW', 'notes' => null, 'created_by' => 'David',
              'created_at' => '2026-11-10 10:00:00']];
$opening = ['as_of' => '2026-10-01', 'amount' => 50000.0, 'notes' => null,
            'created_by' => 'David', 'created_at' => '2026-12-09 10:00:00'];

echo "With a starting balance of 50,000 on 1 Oct 2026, today in Dec 2026\n";
$d = cashflow_compute($paid, $upcoming, $receipts, $opening, $items, true, '2026-12');
check('months shown Oct..Dec', array_keys($d['months']), ['2026-10', '2026-11', '2026-12']);
check('Oct out = fixed only', $d['months']['2026-10']['out'], 10000.0);
check('Oct balance', $d['months']['2026-10']['balance'], 40000.0);
check('Nov invoices (monthly + single)', $d['months']['2026-11']['invoices'], 2000.0);
check('Nov fixed with the one-off', $d['months']['2026-11']['fixed'], 10600.0);
check('Nov in', $d['months']['2026-11']['in'], 30000.0);
check('Nov net', $d['months']['2026-11']['net'], 30000 - 12600.0);
check('Nov balance', $d['months']['2026-11']['balance'], 40000 + 30000 - 12600.0);
check('Dec balance = cash now', $d['balance'], 57400 - 12000.0);
check('next month fixed costs', $d['next_fixed'], ['ym' => '2027-01', 'cost' => 10000.0]);
check('unconverted counted', $d['unconverted'], 1);
check('undated counted', $d['undated'], 1);
check('Nov opens to its 2 invoices', count($d['months']['2026-11']['invoice_rows']), 2);
check('Nov opens to 2 fixed costs', array_column($d['months']['2026-11']['fixed_rows'], 'cost'), [10000.0, 600.0]);
check('Nov has its 1 money-in entry', count($d['months']['2026-11']['receipt_rows']), 1);
check('Oct has no invoices to open', $d['months']['2026-10']['invoice_rows'], []);

echo "With no starting balance\n";
$d2 = cashflow_compute($paid, $upcoming, $receipts, null, $items, true, '2026-12');
check('starts at the earliest money (Sep payment)', array_key_first($d2['months']), '2026-09');
check('no balance', $d2['balance'], null);
check('Sep out', $d2['months']['2026-09']['out'], 900.0);

echo "Nothing at all\n";
$d3 = cashflow_compute([], [], [], null, [], false, '2026-12');
check('just this month', array_keys($d3['months']), ['2026-12']);

// Draw the tab from the first case; any PHP warning fails the run.
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException($msg, 0, $no, $file, $line); });
ob_start();
cashflow_render_data($d, [7 => ['name' => 'The Show', 'code' => 'SHOW']], [7 => ['name' => 'The Show', 'code' => 'SHOW']], true);
$html = ob_get_clean();
check('tab draws the balance', strpos($html, '45,400.00 USD') !== false, true);
check('tab draws "after paying those"', strpos($html, (string)number_format(45400 - 800 - 10000, 2)) !== false, true);
check('Nov total out opens', strpos($html, 'id="cf-out-2026-11"') !== false, true);
check('Nov paid invoices opens', strpos($html, 'id="cf-inv-2026-11"') !== false, true);
check('Oct paid invoices has nothing to open', strpos($html, 'id="cf-inv-2026-10"'), false);
check('a pencil per month', substr_count($html, 'class="cashflow-pencil"'), 3);
check('coming up total (waiting)', strpos($html, 'Total waiting to be paid') !== false && strpos($html, '800.00 USD') !== false, true);
check('coming up total (all)', strpos($html, '2,000.00 USD') !== false, true);
check('says invoice, never bill', preg_match('/\bbills?\b/i', strip_tags($html)), 0);
ob_start();
cashflow_render_data($d3, [], [], false);
ob_end_clean();
check('empty tab draws', true, true);
if (in_array('--html', $argv, true)) echo $html;

echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
