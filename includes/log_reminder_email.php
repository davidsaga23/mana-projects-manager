<?php
// THE 8 AM EMAIL: "you have not logged yesterday" (cron_log_reminders.php).
//
// David, 2026-12-16: "for any active artist let's send an email around 8 am PST
// to remind them to log any pending time logs from the previous day".
//
// The in-app reminders (includes/log_reminders.php, 2026-11-11) only reach
// somebody with Anima open. This one goes to their inbox the next morning, so a
// day nobody logged is caught while it is still fresh.
//
// THE RULES, the same ones the 5 pm pop-up and the Realm streak use:
//   * WHO: an active login with the "Log reminder email" switch on (Users →
//     Access). It starts on for Artists only, the people who must log daily.
//     Admins are never emailed: a switch can never be off for an admin, so
//     "on" would mean every admin, which nobody asked for.
//   * WHICH DAY: the previous WORKING day in Pacific time (weekends and the
//     studio Calendar's holidays skipped), so Monday morning checks Friday and
//     the day after a holiday checks the day before it.
//   * SKIPPED: anybody who logged any time that day; anybody off that day (a
//     day off, PTO or sick day on Bookings: crew_days_off_between(), the one
//     place that decides what "off" means); anybody not on a show that day
//     (log_reminder_on_show(), Home's reading of a person's dates).
//   * ONCE: one email per person per morning. log_reminder_emails is claimed
//     BEFORE sending (its key is person + date), so two runs at once, or a run
//     repeated by hand, can never send it twice. A send that fails gives its
//     claim back, so the next run in the morning window tries again.
//
// ⚠ PAUSING IT: switch "Log reminder email" off for the Artist role on Users →
// Access by role. Every run then finds nobody to email. The cron job can stay.

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/log_reminders.php';   // log_reminder_logged(), log_reminder_on_show(); pulls in home.php
require_once __DIR__ . '/absences.php';        // crew_days_off_between()
require_once __DIR__ . '/mailer.php';          // SmtpMailer, site_url()

/** Pacific, so 8 am follows daylight saving whatever the server's own clock says. */
const LOG_EMAIL_TZ = 'America/Los_Angeles';
/** The morning window, Pacific hours [from, until). The first run inside it sends; later ones retry failures. */
const LOG_EMAIL_FROM = 8;
const LOG_EMAIL_UNTIL = 12;

/** Has migration 116 run (the record of who was emailed)? */
function log_email_available(PDO $pdo): bool {
    return column_exists($pdo, 'log_reminder_emails', 'crew_id');
}

/** The working day before $today (Y-m-d): weekends and studio holidays skipped. */
function log_email_previous_working_day(string $today): string {
    $holidays = non_working_days();
    $d = new DateTime($today);
    for ($i = 0; $i < 30; $i++) {
        $d->modify('-1 day');
        if (is_working_day($d->format('Y-m-d'), $holidays)) return $d->format('Y-m-d');
    }
    return $d->format('Y-m-d');
}

/**
 * Who should get the email for $day, and why everybody else does not.
 *
 * @return array{send: array, skipped: array} send: rows [crew_id, name, email];
 *         skipped: name => reason, for --dry-run
 */
function log_email_candidates(PDO $pdo, string $day): array {
    $out = ['send' => [], 'skipped' => []];
    if (!column_exists($pdo, 'users', 'crew_id')) return $out;
    $rows = $pdo->query(
        "SELECT u.id AS user_id, u.role, u.crew_id, c.name, c.email
           FROM users u JOIN crew c ON c.id = u.crew_id
          WHERE u.active = 1 AND c.active = 1 AND c.is_team = 0
          ORDER BY c.name, u.id"
    )->fetchAll();

    // Who has the switch on, per person (a person with two logins: either one).
    $people = [];
    foreach ($rows as $r) {
        $role = $r['role'] === 'viewer' ? 'artist' : (string)$r['role'];
        $on = $role !== 'admin' && feature_for_user('log_reminder_email', (int)$r['user_id'], $role);
        $cid = (int)$r['crew_id'];
        if (!isset($people[$cid])) $people[$cid] = ['crew_id' => $cid, 'name' => (string)$r['name'],
                                                    'email' => trim((string)($r['email'] ?? '')), 'on' => false];
        $people[$cid]['on'] = $people[$cid]['on'] || $on;
    }
    $people = array_filter($people, fn($p) => $p['on']);
    if (!$people) return $out;

    $off = crew_days_off_between($pdo, array_keys($people), $day, $day);
    foreach ($people as $cid => $p) {
        $why = null;
        if (isset($off[$cid][$day]))                         $why = 'off that day (' . $off[$cid][$day] . ')';
        elseif (log_reminder_logged($pdo, $cid, $day) > 0)   $why = 'already logged';
        elseif (!log_reminder_on_show($pdo, $cid, $day))     $why = 'not on a show that day';
        elseif ($p['email'] === '')                          $why = 'no email address on file';
        if ($why !== null) { $out['skipped'][$p['name']] = $why; continue; }
        $out['send'][] = $p;
    }
    return $out;
}

/** The email itself: short and friendly, the day by name, one link. */
function log_email_render(string $name, string $day): array {
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $first = trim(explode(' ', trim($name))[0] ?? '') ?: $name;
    $dayWords = date('l j F', strtotime($day));
    $link = site_url('mytasks.php');
    $subject = '[Anima] Your time for ' . date('l j M', strtotime($day)) . ' is not logged yet';
    $html = '<div style="font-family:system-ui,Segoe UI,Arial,sans-serif;font-size:14px;color:#1c2733;">'
          . '<p>Good morning ' . $esc($first) . ',</p>'
          . '<p>Anima has no time logged for you on <strong>' . $esc($dayWords) . '</strong>. '
          . 'Could you add it while the day is still fresh? It only takes a minute.</p>'
          . '<p><a href="' . $esc($link) . '" style="display:inline-block;background:#5fb2ff;color:#101010;'
          . 'padding:9px 16px;border-radius:8px;text-decoration:none;font-weight:600;">Log my time on My tasks</a></p>'
          . '<p style="color:#5a6a7a;">Set the date on the log to ' . $esc(date('j M', strtotime($day))) . '. '
          . 'If you were off that day, request it as a day off on your Home page and this will stop.</p>'
          . '<p style="color:#8a97a3;font-size:12px;margin-top:18px;">Thank you! Anima | Project manager</p>'
          . '</div>';
    $text = "Good morning {$first},\n\nAnima has no time logged for you on {$dayWords}. "
          . "Could you add it while the day is still fresh? It only takes a minute.\n\n"
          . "Log my time on My tasks: {$link}\n\n"
          . 'Set the date on the log to ' . date('j M', strtotime($day)) . ". If you were off that day, "
          . "request it as a day off on your Home page and this will stop.\n\nThank you! Anima | Project manager\n";
    return [$subject, $html, $text];
}

/**
 * One run. Never throws for one person's failure; returns what happened.
 *
 * @param array $opt dry (send nothing, record nothing), now (ignore the time window),
 *                   at (a DateTimeImmutable to act as "now", for testing)
 * @return array{status:string, lines:string[], sent:int, failed:int}
 */
function log_email_run(PDO $pdo, array $opt = []): array {
    global $config;
    $out = ['status' => '', 'lines' => [], 'sent' => 0, 'failed' => 0];
    $dry = !empty($opt['dry']);
    $now = ($opt['at'] ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(LOG_EMAIL_TZ));
    $today = $now->format('Y-m-d');
    $hour = (int)$now->format('G');

    if (!$dry && empty($opt['now']) && ($hour < LOG_EMAIL_FROM || $hour >= LOG_EMAIL_UNTIL)) {
        $out['status'] = 'Not the morning window (' . $now->format('g:i a') . ' Pacific).';
        return $out;
    }
    // Weekends and studio holidays: nobody is at a desk to read it. The next
    // working morning checks the working day before it, so Monday checks Friday.
    if (!is_working_day($today)) {
        $out['status'] = 'Today (' . $today . ') is not a working day, so no emails.';
        return $out;
    }
    if (!log_email_available($pdo)) {
        $out['status'] = 'The 8 am log reminder needs migration 116, which has not been applied yet. Nothing was sent.';
        return $out;
    }
    if (!$dry && !SmtpMailer::isConfigured($config)) {
        $out['status'] = 'Email is not set up on this server (smtp_* in config.php), so nothing was sent.';
        return $out;
    }

    $day = log_email_previous_working_day($today);
    $c = log_email_candidates($pdo, $day);
    $claim = $pdo->prepare('INSERT IGNORE INTO log_reminder_emails (crew_id, sent_on, for_day, sent_at) VALUES (?, ?, ?, NOW())');
    $release = $pdo->prepare('DELETE FROM log_reminder_emails WHERE crew_id = ? AND sent_on = ?');
    $already = $pdo->prepare('SELECT 1 FROM log_reminder_emails WHERE crew_id = ? AND sent_on = ?');

    foreach ($c['send'] as $p) {
        if ($dry) {
            $already->execute([$p['crew_id'], $today]);
            $out['lines'][] = $p['name'] . ': ' . ($already->fetchColumn() ? 'already emailed today' : 'would be emailed');
            continue;
        }
        $claim->execute([$p['crew_id'], $today, $day]);
        if ($claim->rowCount() === 0) continue;   // emailed earlier this morning
        [$subject, $html, $text] = log_email_render($p['name'], $day);
        try {
            (new SmtpMailer($config))->send([['email' => $p['email'], 'name' => $p['name']]], $subject, $html, $text);
            $out['sent']++;
            $out['lines'][] = 'Emailed ' . $p['name'] . '.';
        } catch (Throwable $e) {
            $release->execute([$p['crew_id'], $today]);
            $out['failed']++;
            $out['lines'][] = 'The email to ' . $p['name'] . ' failed: ' . $e->getMessage();
            error_log('[Anima log email] ' . $p['name'] . ': ' . $e->getMessage());
        }
    }
    if ($dry) foreach ($c['skipped'] as $name => $why) $out['lines'][] = $name . ': skipped, ' . $why;

    $out['status'] = ($dry ? 'Dry run for ' : 'Reminders for ') . date('l j M', strtotime($day)) . ': '
                   . ($dry ? count($c['send']) . ' would be emailed' : $out['sent'] . ' emailed')
                   . ($out['failed'] ? ', ' . $out['failed'] . ' failed' : '') . '.';
    return $out;
}
