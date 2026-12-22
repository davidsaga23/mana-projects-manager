<?php
// Commercial's background work: Claude grading, Apollo fill-ins and job checks,
// and the two-way sync with the leads Google Sheet. Run by the server every two
// minutes, never by a page. See includes/crm_jobs.php and includes/crm_sheet.php.
//
// David, 2026-12-21: Anima "will keep growing and growing so I don't things to
// get too slow or frozen as it has happened before". A grade is a minute or two
// of Claude searching the web; here it waits on Anthropic, not on a page.
//
// ⚠ RUN BY THE SERVER, NOT BY A PERSON. cPanel's Cron Jobs, set up once:
//
//     */2 * * * *   /usr/local/bin/php /home/ACCOUNT/public_html/cron_crm.php >/dev/null 2>&1
//
// Each run works through the queue for about 100 seconds (a job already
// started finishes), and syncs the sheet at most every 10 minutes. A run that
// finds the previous one still going steps aside (a MySQL named lock).
//
// ⚠ NOT A WEB PAGE. Opened in a browser it answers 403, unless config.php has a
// 'cron_key' and the address carries it (?key=...), the same rule as
// cron_digest.php.
//
// For testing, from a terminal (SSH) on the server:
//     php cron_crm.php --jobs-only        the queue, no sheet
//     php cron_crm.php --sheet-only       the sheet, now, whenever it last ran
//     php cron_crm.php --sheet-dry-run    what the sheet sync would change; writes nothing

$cli = PHP_SAPI === 'cli';
if ($cli) chdir(__DIR__);

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/crm_jobs.php';
require_once __DIR__ . '/includes/crm_sheet.php';

if (!$cli) {
    $key = (string)($config['cron_key'] ?? '');
    if ($key === '' || strlen($key) < 16 || !hash_equals($key, (string)($_GET['key'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "This runs from the server's cron job, not from a browser.\n";
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
}
$args = $cli ? array_slice($argv, 1) : [];
@set_time_limit(600);

// Before migration 118, nothing to do, and nothing to say (a cron job added
// early must not mail David every two minutes).
if (!crm_available($pdo) || !crm_facts_available($pdo)) exit(0);

$out = []; $ok = true;

if (!in_array('--sheet-only', $args, true) && !in_array('--sheet-dry-run', $args, true)) {
    try {
        foreach (crm_jobs_run($pdo, 100) as $l) $out[] = $l;
    } catch (Throwable $e) {
        $ok = false;
        $out[] = 'The lead queue failed: ' . $e->getMessage();
    }
}

if (!in_array('--jobs-only', $args, true) && crm_sheet_problem() === null) {
    $dry = in_array('--sheet-dry-run', $args, true);
    $last = crm_sheet_last($pdo)['at'];
    $due = $dry || in_array('--sheet-only', $args, true) || !$last || strtotime((string)$last) < time() - 600;
    if ($due) {
        $r = crm_sheet_sync($pdo, $dry);
        if (!$r['ok'] || $dry) { $out[] = $r['status']; foreach ($r['lines'] as $l) $out[] = '  ' . $l; }
        if (!$r['ok']) $ok = false;
    }
}

// Quiet when all went well; a failure is printed (a cron job that mails its
// output then sends David the reason) and logged.
if (!$ok || ($cli && $args)) foreach ($out as $l) echo $l . "\n";
if (!$ok) error_log('[Anima commercial] ' . implode(' | ', $out));
exit($ok ? 0 : 1);
