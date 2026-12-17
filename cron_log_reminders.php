<?php
// Sends the 8 am (Pacific) "you have not logged yesterday" emails. See
// includes/log_reminder_email.php for who gets one and why.
//
// David, 2026-12-16: "for any active artist let's send an email around 8 am PST
// to remind them to log any pending time logs from the previous day".
//
// ⚠ RUN BY THE SERVER, NOT BY A PERSON. cPanel's Cron Jobs starts it at the top
// of every hour. It works out Pacific time itself, so it does not matter which
// time zone the server's clock is in, and 8 am follows daylight saving. Outside
// 8 am to noon Pacific it stops at once. The 8 am run sends; the 9, 10 and 11
// o'clock runs only retry an email that failed (everybody already emailed is
// recorded and never emailed twice). The cPanel line, set up once:
//
//     0 * * * *   /usr/local/bin/php /home/ACCOUNT/public_html/cron_log_reminders.php >/dev/null 2>&1
//
// To pause the emails without touching cron: Users → Access by role, switch
// "Log reminder email" off for Artist.
//
// ⚠ NOT A WEB PAGE. Opened in a browser it answers 403, unless config.php has a
// 'cron_key' and the address carries it (?key=...), for a host whose cron can
// only fetch a URL — the same rule as cron_digest.php.
//
// For testing, from a terminal (SSH) on the server:
//     php cron_log_reminders.php --dry-run   who would be emailed and who is skipped, and why; nothing sent
//     php cron_log_reminders.php --now       really send now, whatever the hour

$cli = PHP_SAPI === 'cli';
if ($cli) chdir(__DIR__);

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/log_reminder_email.php';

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

// Run from cron there is no web address to read the site's own address from,
// so the link to My tasks would point nowhere. site_url in config.php says it.
if (trim((string)($config['site_url'] ?? '')) === '' && $cli) {
    fwrite(STDERR, "config.php has no 'site_url' (e.g. 'https://anima-mana.com'), so the link in the email would be broken. Nothing was sent.\n");
    exit(1);
}

$opt = [];
$args = $cli ? array_slice($argv, 1) : [];
if (!$cli && isset($_GET['dry'])) $args[] = '--dry-run';
foreach ($args as $a) {
    if ($a === '--dry-run') $opt['dry'] = true;
    elseif ($a === '--now') $opt['now'] = true;
}
@set_time_limit(300);

try {
    $res = log_email_run($pdo, $opt);
} catch (Throwable $e) {
    error_log('[Anima log email] cron: ' . $e->getMessage());
    echo 'The log reminder emails failed: ' . $e->getMessage() . "\n";
    exit(1);
}

// Quiet when there was nothing to do, so a cron job that mails its output does
// not send David a note every hour.
if ($res['sent'] || $res['failed'] || !empty($opt['dry']) || !empty($opt['now'])) {
    echo $res['status'] . "\n";
    foreach ($res['lines'] as $l) echo '  ' . $l . "\n";
}
exit($res['failed'] ? 1 : 0);
