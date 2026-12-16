<?php
// The expense projection as an Excel file, in the shape of David's own sheet.
//
// RTC_ExpenseProjection_v01.xlsx is the specification, opened and parsed rather
// than approximated — its fifteen columns, its orange palette, its number
// formats (negatives in brackets, a zero as a dash) and, since 2026-08-17, ITS
// FORMULAS.
//
// WHY LIVE FORMULAS RATHER THAN FLAT NUMBERS, which is the whole point of the
// rewrite: a budget spreadsheet is something a producer ARGUES WITH. Type a
// different day rate into E and the row, the department subtotal, the grand
// total and the margin all move — which is what his own sheet does and what a
// wall of frozen numbers cannot. The values this app computed are still written
// into the cache beside each formula, so anything without a formula engine
// (Google Sheets preview, Quick Look, a phone) shows the right figures too.
//
// ADMIN ONLY, and every figure goes through expense_projection() — the one
// calculation the screen, the hub and the person page all read — so a
// downloaded file can never disagree with the page it came from.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/pipeline.php';
require_once __DIR__ . '/includes/people.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/xlsx.php';
require_admin();

$projectId = (int)($_GET['project'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
$stmt->execute([$projectId]);
$project = $stmt->fetch();
if (!$project) {
    flash('err', 'That project no longer exists.');
    header('Location: index.php');
    exit;
}

$back = 'finance_project.php?project=' . $projectId . '&tab=projection';

// Reported, never a broken download (lesson 7).
if (!xlsx_available()) {
    flash('err', 'This server has no ZipArchive extension, so it cannot build an Excel file. '
               . 'Ask the host to enable php-zip. The CSV export on the project screen still works.');
    header('Location: ' . $back);
    exit;
}

try {
    $proj   = expense_projection($pdo, $projectId);
    $budget = project_budget($projectId);
} catch (Throwable $e) {
    flash('err', 'The projection could not be worked out, so nothing was exported: ' . $e->getMessage());
    header('Location: ' . $back);
    exit;
}

$cur       = $proj['currency'];
$retakePct = project_retake_pct($pdo, $projectId);
$hoursDay  = $proj['hours_per_day'];

/* The sheet's own column order. The letters are referenced by every formula
   below, so this list and those references have to move together. */
const COL_DEPT = 0, COL_ROLE = 1, COL_ARTIST = 2, COL_RATETYPE = 3, COL_RATE = 4,
      COL_DAYS = 5, COL_MONTHS = 6, COL_COST = 7, COL_UNITS = 8, COL_ARATE = 9,
      COL_ADAYS = 10, COL_ACOST = 11, COL_VS = 12, COL_MONTHLY = 13, COL_NOTES = 14;
const COL_COUNT = 15;

$header = [
    'Phase', 'Role / Position', 'Artist Name', 'Rate Type', 'Day Rate (' . $cur . ')',
    // "step total" spelt out on the header, because this is the only column on
    // the row that is NOT one person's share — and reading it as theirs is the
    // mistake the per-second formula used to make.
    'Total Days', 'Total Months', 'Projected Cost (' . $cur . ')', 'Units (department total)',
    'Actual day rate', 'Actual Days', 'Actual Cost (' . $cur . ')', 'Projection vs actuals',
    'Monthly cost (ref)', 'Notes',
];

$rows = [];
$r = 0;                       // the 1-based row number of the row just appended

/** Append a row and return the number it landed on. */
$put = function (array $cells) use (&$rows, &$r) {
    $rows[] = $cells;
    return ++$r;
};

/** A full-width band so the fill runs to the last column. */
$band = function (string $label, int $style) {
    $row = [['v' => $label, 's' => $style]];
    for ($i = 1; $i < COL_COUNT; $i++) $row[] = ['v' => '', 's' => $style];
    return $row;
};

// --- the title block --------------------------------------------------------
$put($band($project['code'] . ': ' . $project['name'] . ', Expense projection', XLSX_TITLE));
$put([['v' => 'Generated ' . date('Y-m-d H:i') . ' by ' . current_user_display()
            . ', computed live from the pipeline, not a stored copy. Blue cells are formulas: '
            . 'change a rate and the totals follow.', 's' => XLSX_NOTE]]);
$put([['v' => $retakePct > 0
        ? 'Retake allowance: +' . fmt_num($retakePct, 0) . '% applied to days per item.'
        : 'Retake allowance: NONE set on this project, so no uplift is applied. A hand-built '
          . 'sheet carrying "+10% RTK" reads about 10% higher on every day-rate line.',
       's' => XLSX_NOTE]]);
$put([]);
$put(array_map(function ($h) { return ['v' => $h, 's' => XLSX_HEAD]; }, $header));

$subtotalRows = [];
$firstDataRow = null; $lastDataRow = null;
$grandCost = 0.0; $grandDays = 0.0; $grandActual = 0.0; $people = [];

// --- one block per department ----------------------------------------------
foreach ($proj['by_department'] as $dept => $group) {
    $put($band($dept, XLSX_BAND));

    $blockFirst = null; $blockLast = null;
    $shade = false;

    foreach ($group['rows'] as $row) {
        $shade = !$shade;                       // alternate the row fill
        $rateUnit = $row['rate_unit'] ?: 'day';
        // ⚠ IN DOLLARS when the project's fixed exchange rate converted the row
        // (2026-10-28): the cost beside it is a live E*F in a USD column, so a
        // sterling rate here would recompute to a sterling cost on opening.
        // Unrounded, so E*F lands on the same cents as the screen; the
        // contract's own rate goes in the note.
        $rate     = $row['rate_usd'] ?? $row['rate'];

        // FULL PRECISION, because this cell is MULTIPLIED, not just read.
        //
        // The cost beside it is a live `=E*F` and the workbook carries
        // fullCalcOnLoad, so Excel recomputes rate x THIS VALUE the moment the
        // file opens — the cached cost is overwritten by whatever this holds.
        // Rounded to 2 decimals it was answering a different sum from the one
        // the platform did: 7.1775 days became 7.18, and 200 x 7.18 is 1,436.00
        // against a true 1,435.50. Small per row, and every row carries it the
        // same direction, so the sheet drifted about 10 against the screen it
        // was exported from — which is the "they're not matching 100% in the
        // amounts" this export was built to answer.
        //
        // Nothing is lost on screen: the column's number format (165, "0.00")
        // still SHOWS two decimals. Display rounding is what a number format is
        // for; rounding the stored value corrupts the arithmetic instead.
        $days     = round((float)$row['days'], 6);

        // The row number this will land on, needed by its own formulas.
        $rn = $r + 1;
        $E = 'E' . $rn; $F = 'F' . $rn; $H = 'H' . $rn; $L = 'L' . $rn;

        // Which rows get a LIVE formula, and why the others do not.
        //
        //   day     cost = rate x days      -> E*F
        //   second  cost = rate x seconds   -> E*I, because column I holds the
        //                                      units and on a footage step the
        //                                      units ARE the seconds
        //   hour    goes through the project's hours-per-day, which is not a
        //           column here
        //   flat    is not multiplied by anything — that is what flat means
        //
        // Writing E*F on an hourly or flat row would produce a confidently wrong
        // number the moment somebody edited the rate.
        //
        // ROUND(...,2) wraps both live formulas so that a sheet somebody edits
        // keeps adding up. expense_projection() rounds each cost to cents; if
        // the formula did not, Excel would recompute the raw product on open and
        // silently reintroduce the fractions of a cent the projection had just
        // removed — the rows would show one thing and the total another again,
        // which is the whole complaint. Type a new day rate into E and the row,
        // its subtotal and the grand total all move together, still in cents.
        $liveCost   = ($rate !== null && $rateUnit === 'day');
        $liveSecond = ($rate !== null && $rateUnit === 'second'
                       && (int)($row['tracks_seconds'] ?? 0) === 1);

        // HOW MANY PEOPLE SHARE THE STEP. Needed because the two columns the
        // per-second formula sits between are measured differently: COL_DAYS is
        // ONE LANE'S share of the work, COL_UNITS is the WHOLE STEP's footage.
        $laneCount = max(1, (int)($row['lane_count'] ?? 1));

        $cells = [];
        $cells[COL_DEPT]     = ['v' => $dept, 's' => xlsx_alt(XLSX_TEXT, $shade)];
        $cells[COL_ROLE]     = ['v' => $row['role'], 's' => xlsx_alt(XLSX_TEXT, $shade)];
        $cells[COL_ARTIST]   = ['v' => $row['artist'] !== null
                                    ? $row['artist'] . ($row['is_slot'] ? ' (slot)' : '') : '',
                                's' => xlsx_alt(XLSX_TEXT, $shade)];
        $cells[COL_RATETYPE] = ['v' => $rateUnit, 's' => xlsx_alt(XLSX_TEXT, $shade)];
        $cells[COL_RATE]     = ['v' => $rate !== null ? (float)$rate : '',
                                's' => xlsx_alt(XLSX_MONEY, $shade)];
        $cells[COL_DAYS]     = ['v' => $days, 's' => xlsx_alt(XLSX_NUM, $shade)];
        $cells[COL_MONTHS]   = ['f' => 'IFERROR(' . $F . '/' . (int)DAYS_PER_MONTH . ',0)',
                                'v' => round((float)$row['months'], 4),
                                's' => xlsx_alt(XLSX_NUM_CALC, $shade)];

        if ($liveCost) {
            $cells[COL_COST] = ['f' => 'IFERROR(ROUND(' . $E . '*' . $F . ',2),0)',
                                'v' => round((float)$row['cost'], 2),
                                's' => xlsx_alt(XLSX_MONEY_CALC, $shade)];
        } elseif ($liveSecond) {
            // Rate times FOOTAGE. Deliberately not times days: a retake allowance
            // lengthens the days and never the seconds, so a per-second cost is
            // flat while its duration grows (DECISIONS, 2026-08-17).
            //
            // ⚠ DIVIDED BY THE LANE COUNT, because column I holds the whole
            // step's footage and this row is one person's share of it. Without
            // the divisor every animator on a three-way split was charged all
            // 40.5 seconds: the sheet said 4,860 a row where the projection said
            // 1,620, and a 19,681.88 production stage totalled 51,919.88.
            //
            // It only ever showed up on OPENING the file. The cached 'v' below
            // was right all along; fullCalcOnLoad recomputed the formula over
            // the top of it, so nothing was visibly wrong until Excel had it.
            $mul = $E . '*I' . $rn;
            if ($laneCount > 1) $mul .= '/' . $laneCount;
            $cells[COL_COST] = ['f' => 'IFERROR(ROUND(' . $mul . ',2),0)',
                                'v' => round((float)$row['cost'], 2),
                                's' => xlsx_alt(XLSX_MONEY_CALC, $shade)];
        } else {
            $cells[COL_COST] = ['v' => $row['cost'] !== null ? round((float)$row['cost'], 2) : '',
                                's' => xlsx_alt(XLSX_MONEY, $shade)];
        }

        // FULL PRECISION for the same reason COL_DAYS carries it: on a
        // per-second row this cell is the I in `=E*I`, so Excel multiplies the
        // rate by whatever is stored here. Rounding it to 2 decimals made the
        // sheet answer a different sum from the projection, exactly as the days
        // column did. Harmless on a day-rate row, wrong on a footage one, and
        // there is no reason to keep the hazard for the sake of a display that
        // the number format already handles.
        $cells[COL_UNITS] = ['v' => $row['units'] > 0 ? round((float)$row['units'], 6) : '',
                             's' => xlsx_alt(XLSX_NUM, $shade)];
        $cells[COL_ARATE] = ['v' => '', 's' => xlsx_alt(XLSX_MONEY, $shade)];
        $cells[COL_ADAYS] = ['v' => $row['actual_days'] > 0 ? round((float)$row['actual_days'], 2) : '',
                             's' => xlsx_alt(XLSX_NUM, $shade)];
        $cells[COL_ACOST] = ['v' => $row['actual_cost'] !== null ? round((float)$row['actual_cost'], 2) : '',
                             's' => xlsx_alt(XLSX_MONEY, $shade)];
        $cells[COL_VS]    = ['f' => 'IFERROR(' . $H . '-' . $L . ',0)',
                             'v' => round((float)($row['cost'] ?? 0) - (float)($row['actual_cost'] ?? 0), 2),
                             's' => xlsx_alt(XLSX_MONEY_CALC, $shade)];
        $cells[COL_MONTHLY] = $liveCost
            ? ['f' => 'IFERROR(' . $E . '*' . (int)DAYS_PER_MONTH . ',0)', 'v' => round((float)$rate * DAYS_PER_MONTH, 2),
               's' => xlsx_alt(XLSX_MONEY_CALC, $shade)]
            : ['v' => '', 's' => xlsx_alt(XLSX_MONEY, $shade)];
        $note = '';
        if ($rate === null) {
            $note = 'No rate on file, unpriced, not free';
        } elseif ($rateUnit === 'hour') {
            $note = 'Hourly, converted at ' . fmt_num($hoursDay, 1) . ' h/day';
        } elseif ($rateUnit === 'flat') {
            $note = 'Flat fee, not rate x days';
        } elseif ($rateUnit === 'second') {
            // The split is SPELT OUT rather than left as a bare /3 in the
            // formula bar. A divisor nobody can account for is the kind of thing
            // that gets 'corrected' out of a sheet by the next person to open it.
            $note = $liveSecond
                ? ($laneCount > 1
                    ? 'Per second of footage, column I is the whole department, shared '
                      . $laneCount . ' ways, so this row is one share'
                    : 'Per second of footage, retakes lengthen the days, not the seconds')
                : (!empty($row['supervision'])
                    ? 'Per-second rate on a supervision position, cannot be priced'
                    : 'Per-second rate on a department not measured in seconds, cannot be priced');
        }
        if (!empty($row['fx']) && $row['rate'] !== null) {
            $fxNote = 'Contract ' . number_format((float)$row['rate'], 2) . ' ' . $row['currency']
                    . ' per ' . $rateUnit . ', in USD at the fixed rate: ' . fx_describe($row['fx']);
            $note = $note === '' ? $fxNote : $note . '. ' . $fxNote;
        }
        // Costed from its dates rather than a quota, and the sheet says which.
        if (!empty($row['supervision'])) {
            $span = $row['start_date'] && $row['end_date']
                ? 'Supervision, ' . $row['start_date'] . ' to ' . $row['end_date'] . ', working days'
                : 'Supervision, no dates set yet';
            $note = $note === '' ? $span : $span . '. ' . $note;
        }
        // Invoiced to the step with no position (2026-11-04): no projection of
        // its own, so its difference is minus what was invoiced, and the
        // department subtotal above it adds up with it.
        if (!empty($row['step_level'])) {
            $note = 'Invoiced to the department, not to a position: '
                  . implode(', ', array_map(fn($pp) => $pp['name'], $row['payees'] ?? []));
        }
        $cells[COL_NOTES] = ['v' => $note, 's' => xlsx_alt(XLSX_NOTE, $shade)];

        ksort($cells);
        $landed = $put($cells);
        if ($blockFirst === null) $blockFirst = $landed;
        $blockLast = $landed;
        if ($firstDataRow === null) $firstDataRow = $landed;
        $lastDataRow = $landed;

        // Keyed by crew id, so a person on three steps is one head, not three.
        if ($row['crew_id']) $people[(int)$row['crew_id']] = true;
        $grandDays += (float)$row['days'];
    }

    // --- the department subtotal, as a real SUM over the rows above it -------
    $sub = [];
    $sub[COL_DEPT]  = ['v' => $dept . ' subtotal', 's' => XLSX_SUB_LABEL];
    for ($i = 1; $i < COL_COUNT; $i++) $sub[$i] = ['v' => '', 's' => XLSX_SUB_LABEL];
    if ($blockFirst !== null) {
        $sub[COL_DAYS]  = ['f' => 'SUM(F' . $blockFirst . ':F' . $blockLast . ')',
                           'v' => round((float)$group['days'], 2), 's' => XLSX_SUB_NUM];
        $sub[COL_COST]  = ['f' => 'SUM(H' . $blockFirst . ':H' . $blockLast . ')',
                           'v' => round((float)$group['cost'], 2), 's' => XLSX_SUB_MONEY];
        $sub[COL_ACOST] = ['f' => 'SUM(L' . $blockFirst . ':L' . $blockLast . ')',
                           'v' => round((float)$group['actual'], 2), 's' => XLSX_SUB_MONEY];
        $sub[COL_VS]    = ['f' => 'SUM(M' . $blockFirst . ':M' . $blockLast . ')',
                           'v' => round((float)$group['cost'] - (float)$group['actual'], 2),
                           's' => XLSX_SUB_MONEY];
    }
    ksort($sub);
    $subtotalRows[] = $put($sub);

    $grandCost   += (float)$group['cost'];
    $grandActual += (float)$group['actual'];
}

// --- costs with no lane behind them ----------------------------------------
// Included so the file reconciles with the screen: leaving them out would make
// the exported grand total quietly smaller than the Projected cost it came from.
if (!empty($proj['other'])) {
    $put($band('Other expenses, not somebody\'s time', XLSX_BAND));
    $blockFirst = null; $blockLast = null; $shade = false;

    foreach ($proj['by_category'] as $cat => $g) {
        foreach ($g['rows'] as $ex) {
            $shade = !$shade;
            $rn = $r + 1;
            $cells = [];
            $cells[COL_DEPT]     = ['v' => 'Other expenses', 's' => xlsx_alt(XLSX_TEXT, $shade)];
            $cells[COL_ROLE]     = ['v' => $cat, 's' => xlsx_alt(XLSX_TEXT, $shade)];
            $cells[COL_ARTIST]   = ['v' => $ex['vendor'] ?: '', 's' => xlsx_alt(XLSX_TEXT, $shade)];
            $cells[COL_RATETYPE] = ['v' => $ex['status'], 's' => xlsx_alt(XLSX_TEXT, $shade)];
            // In dollars when the project's fixed rate converted it (2026-10-28).
            $exAmt = (float)($ex['amount_usd'] ?? $ex['amount']);
            $cells[COL_COST]     = ['v' => round($exAmt, 2),
                                    's' => xlsx_alt(XLSX_MONEY, $shade)];
            $cells[COL_ACOST]    = ['v' => !empty($ex['paid_date']) ? round($exAmt, 2) : '',
                                    's' => xlsx_alt(XLSX_MONEY, $shade)];
            $cells[COL_VS]       = ['f' => 'IFERROR(H' . $rn . '-L' . $rn . ',0)',
                                    'v' => round($exAmt - (!empty($ex['paid_date']) ? $exAmt : 0), 2),
                                    's' => xlsx_alt(XLSX_MONEY_CALC, $shade)];
            $cells[COL_NOTES]    = ['v' => trim($ex['description'] . ($ex['notes'] ? ', ' . $ex['notes'] : '')
                                           . (($ex['amount_own'] ?? null) !== null
                                               ? ' (' . number_format((float)$ex['amount'], 2) . ' ' . $ex['currency'] . ')' : '')),
                                    's' => xlsx_alt(XLSX_NOTE, $shade)];
            for ($i = 0; $i < COL_COUNT; $i++) {
                if (!isset($cells[$i])) $cells[$i] = ['v' => '', 's' => xlsx_alt(XLSX_TEXT, $shade)];
            }
            ksort($cells);
            $landed = $put($cells);
            if ($blockFirst === null) $blockFirst = $landed;
            $blockLast = $landed;
            if ($firstDataRow === null) $firstDataRow = $landed;
            $lastDataRow = $landed;
        }
    }

    $sub = [];
    $sub[COL_DEPT] = ['v' => 'Other expenses subtotal', 's' => XLSX_SUB_LABEL];
    for ($i = 1; $i < COL_COUNT; $i++) $sub[$i] = ['v' => '', 's' => XLSX_SUB_LABEL];
    if ($blockFirst !== null) {
        $sub[COL_COST]  = ['f' => 'SUM(H' . $blockFirst . ':H' . $blockLast . ')',
                           'v' => round((float)$proj['other_total'], 2), 's' => XLSX_SUB_MONEY];
        $sub[COL_ACOST] = ['f' => 'SUM(L' . $blockFirst . ':L' . $blockLast . ')',
                           'v' => round((float)$proj['other_paid'], 2), 's' => XLSX_SUB_MONEY];
    }
    ksort($sub);
    $subtotalRows[] = $put($sub);

    $grandCost   += (float)$proj['other_total'];
    $grandActual += (float)$proj['other_paid'];
}

// --- studio days (2026-11-24) ----------------------------------------------
// One line, so the file still reconciles with the screen. ⚠ ONLY THE LABEL
// "Studio day rate", the days and the cost: never the names or amounts of the
// fixed costs behind the rate (payroll, rent), which stay on Studio finances.
$sdx = $proj['studio'] ?? null;
if ($sdx && empty($sdx['error']) && $sdx['cost'] !== null) {
    $put($band('Studio days, leadership at the studio day rate', XLSX_BAND));
    $rn = $r + 1;
    $cells = [];
    $cells[COL_DEPT]     = ['v' => 'Studio days', 's' => XLSX_TEXT];
    $cells[COL_ROLE]     = ['v' => 'Leadership', 's' => XLSX_TEXT];
    $cells[COL_RATETYPE] = ['v' => 'Studio day rate', 's' => XLSX_TEXT];
    $cells[COL_RATE]     = ['v' => round((float)$sdx['rate'], 2), 's' => XLSX_MONEY];
    $cells[COL_DAYS]     = ['v' => round((float)$sdx['planned_days'], 2), 's' => XLSX_NUM];
    $cells[COL_COST]     = ['v' => round((float)$sdx['cost'], 2), 's' => XLSX_MONEY];
    $cells[COL_ADAYS]    = ['v' => round((float)$sdx['logged_days'], 2), 's' => XLSX_NUM];
    $cells[COL_NOTES]    = ['v' => $sdx['over_days'] > 0.05
                               ? 'Logged ' . number_format((float)$sdx['over_days'], 1) . ' days past the days booked; the cost counts them.'
                               : 'Days booked for the whole show, at each month\'s studio day rate.',
                            's' => XLSX_NOTE];
    for ($i = 0; $i < COL_COUNT; $i++) {
        if (!isset($cells[$i])) $cells[$i] = ['v' => '', 's' => XLSX_TEXT];
    }
    ksort($cells);
    $landed = $put($cells);
    $sub = [];
    $sub[COL_DEPT] = ['v' => 'Studio days subtotal', 's' => XLSX_SUB_LABEL];
    for ($i = 1; $i < COL_COUNT; $i++) $sub[$i] = ['v' => '', 's' => XLSX_SUB_LABEL];
    $sub[COL_COST] = ['f' => 'H' . $landed, 'v' => round((float)$sdx['cost'], 2), 's' => XLSX_SUB_MONEY];
    ksort($sub);
    $subtotalRows[] = $put($sub);
    $grandCost += (float)$sdx['cost'];
}

// --- the grand total, summing the SUBTOTAL CELLS ---------------------------
// H6+H22+H42+H49 in his sheet — the subtotals, not the data rows. Adding the
// rows again would double-count nothing today, but it would break the moment a
// subtotal were edited by hand, and it is not how the sheet reads.
$put([]);
$grand = [];
$grand[COL_DEPT] = ['v' => 'GRAND TOTAL, ' . $project['name'], 's' => XLSX_GRAND_LABEL];
for ($i = 1; $i < COL_COUNT; $i++) $grand[$i] = ['v' => '', 's' => XLSX_GRAND_LABEL];
if ($subtotalRows) {
    $sumOf = function (string $col) use ($subtotalRows) {
        $bits = [];
        foreach ($subtotalRows as $sr) $bits[] = $col . $sr;
        return implode('+', $bits);
    };
    $grand[COL_DAYS]  = ['f' => $sumOf('F'), 'v' => round($grandDays, 2),  's' => XLSX_GRAND_MONEY];
    $grand[COL_COST]  = ['f' => $sumOf('H'), 'v' => round($grandCost, 2),  's' => XLSX_GRAND_MONEY];
    $grand[COL_ACOST] = ['f' => $sumOf('L'), 'v' => round($grandActual, 2), 's' => XLSX_GRAND_MONEY];
    $grand[COL_VS]    = ['f' => $sumOf('M'), 'v' => round($grandCost - $grandActual, 2),
                         's' => XLSX_GRAND_MONEY];
}
ksort($grand);
$grandRow = $put($grand);

// --- the summary block his sheet ends with ---------------------------------
$put([]);
$put([['v' => 'Summary', 's' => XLSX_SUB_LABEL]]);

// ⚠ NEITHER FIGURE IS A RANGE OVER THE DATA ROWS (fixed 2026-11-02, found in
// an FCM export). SUM(F first:last) ran straight through the department
// subtotal rows sitting between the blocks, so every day was counted twice;
// the person-days now read the grand total's own days cell, which adds the
// subtotals once. COUNTA over the artist column counted ROWS: one person on
// three steps was three heads, and the vendors under Other expenses were
// heads too. Headcount is each person or slot once, by crew id, written as a
// number, because no formula over names can tell two rows of one person
// from two people.
if ($firstDataRow !== null) {
    $put([['v' => 'Total headcount (artists + slots, each once)', 's' => XLSX_TEXT],
          ['v' => count($people), 's' => XLSX_NUM]]);
    $put([['v' => 'Total projected person-days', 's' => XLSX_TEXT],
          ['f' => 'F' . $grandRow,
           'v' => round($grandDays, 2), 's' => XLSX_NUM_CALC]]);
    $put([['v' => 'Total projected person-months', 's' => XLSX_TEXT],
          ['f' => 'IFERROR(F' . $grandRow . '/' . (int)DAYS_PER_MONTH . ',0)',
           'v' => round($grandDays / DAYS_PER_MONTH, 2), 's' => XLSX_NUM_CALC]]);
}
$put([['v' => 'Expense projection', 's' => XLSX_TEXT],
      ['f' => 'H' . $grandRow, 'v' => round($grandCost, 2), 's' => XLSX_MONEY_CALC]]);

if ($budget && $budget['budget_amount'] !== null) {
    $budgetRow = $put([['v' => 'Approved production budget', 's' => XLSX_TEXT],
                       ['v' => round((float)$budget['budget_amount'], 2), 's' => XLSX_MONEY]]);
    // Same rename as the screen, so a spreadsheet mailed to somebody does not
    // call it profit when the page it came from does not.
    $put([['v' => 'Budget vs Expenses', 's' => XLSX_TEXT],
          ['f' => 'B' . $budgetRow . '-H' . $grandRow,
           'v' => round((float)$budget['budget_amount'] - $grandCost, 2), 's' => XLSX_MONEY_CALC]]);
}
if ($proj['unpriced_days'] > 0) {
    $put([['v' => 'Person-days with NO rate behind them', 's' => XLSX_WARN],
          ['v' => round((float)$proj['unpriced_days'], 2), 's' => XLSX_NUM],
          ['v' => 'The expense projection counts only what it could price. It is a floor, not a total.',
           's' => XLSX_NOTE]]);
}
if ($proj['mixed_currency']) {
    $put([['v' => '', 's' => XLSX_DEFAULT], ['v' => '', 's' => XLSX_DEFAULT],
          ['v' => 'People on this show are paid in more than one currency and these totals simply '
                . 'add the numbers. A currency is converted only at an exchange rate fixed for the '
                . 'project, and at least one has none yet.', 's' => XLSX_NOTE]]);
}
// The fixed rates the dollar figures rest on, dated and sourced (2026-10-28).
foreach ($proj['fx'] ?? [] as $fxRow) {
    $put([['v' => 'Exchange rate', 's' => XLSX_TEXT], ['v' => '', 's' => XLSX_DEFAULT],
          ['v' => fx_describe($fxRow) . ', fixed for this project', 's' => XLSX_NOTE]]);
}
$put([['v' => 'A day is', 's' => XLSX_TEXT],
      ['v' => round($hoursDay, 2), 's' => XLSX_NUM],
      ['v' => 'hours on this project. Months are days / ' . (int)DAYS_PER_MONTH
            . ', working days in a month (21 since 2026-11-02).', 's' => XLSX_NOTE]]);

$widths = [0 => 20, 1 => 26, 2 => 24, 3 => 10, 4 => 13, 5 => 11, 6 => 13, 7 => 17,
           8 => 16, 9 => 14, 10 => 12, 11 => 16, 12 => 20, 13 => 17, 14 => 46];

try {
    $bytes = xlsx_build('Expense projection', $rows, $widths);
} catch (Throwable $e) {
    flash('err', 'The Excel file could not be built, so nothing was downloaded: ' . $e->getMessage());
    header('Location: ' . $back);
    exit;
}

// date('Y-m-d'), not 'Ymd': every other export in this app writes the date
// with hyphens, and 20260831 is the one nobody can read at a glance.
xlsx_send($bytes, $project['code'] . '_ExpenseProjection_' . date('Y-m-d') . '.xlsx');
