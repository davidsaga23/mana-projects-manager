<?php
/**
 * Serves an uploaded file (a task's version, a card's attachment, a brief's
 * file, a shot's picture, a bug's screenshot) to the people who may see it.
 *
 * The uploads directory denies direct web access (see includes/uploads.php), so
 * this is the only route to the files — which keeps attachments behind the same
 * login as everything else instead of sitting on a guessable public URL.
 *
 * ⚠ SIGNED IN IS NOT ENOUGH (2026-12-17). Until then this served any file to
 * anyone signed in, so a freelancer on one show could fetch another show's
 * versions by counting ids. Each file is now checked against the SAME rule the
 * screen that shows it uses, so nobody loses a file they can see on a page:
 *
 *   version, shot, project file — the person is staffed on that show
 *       (crew_projects, as visible_project_ids() scopes every page), or it is
 *       their own task, or the Studio. Admins and Production see everything.
 *   card attachment — the person can open the card, which is ticket.php's door
 *       in feature_request_project(): their show, an unfiled card, a card
 *       assigned to them, or the Studio. A file on a Spell task's comment
 *       follows that task, like a version.
 *   bug screenshot — the admins and the person who filed it, as bugs.php.
 *
 * Whoever put a file up may always fetch it back.
 *
 * ⚠ CHEAP ON PURPOSE. A page of thumbnails asks this file dozens of times at
 * once on a host with ten PHP processes. Admins and Production cost the one
 * lookup by id they always did; anybody else one more, by primary key, and the
 * Studio is only looked up on the rare refusal path.
 */
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/studio.php';   // studio_project_id(): the Studio is everybody's
require_login();

/** Refuse plainly: a 403 and one sentence, never a fatal or an HTML page. */
function attachment_refuse(): void {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('You can only open files from the shows you are on.');
}

/**
 * May the person looking (the previewed one during a preview, as every page
 * scopes) see a file on show $a['project_id']?
 *
 * $openIfNoProject: a card filed under no show yet is open to everyone, as
 * ticket.php opens it; a version whose task is gone is not.
 */
function attachment_may_see(PDO $pdo, array $a, bool $openIfNoProject): bool {
    if (sees_all_projects()) return true;
    $me = effective_user_id();
    if ($me > 0 && $a['uploaded_by'] !== null && (int)$a['uploaded_by'] === $me) return true;

    $pid = (int)($a['project_id'] ?? 0);
    if ($pid <= 0) return $openIfNoProject;

    // The person's crew link and whether it is staffed on this show, in one
    // lookup (users by id, crew_projects by its primary key).
    try {
        $q = $pdo->prepare(
            'SELECT u.crew_id,
                    (SELECT COUNT(*) FROM crew_projects cp
                      WHERE cp.crew_id = u.crew_id AND cp.project_id = ?) AS staffed
               FROM users u WHERE u.id = ?'
        );
        $q->execute([$pid, $me]);
        $r = $q->fetch() ?: ['crew_id' => null, 'staffed' => 0];
    } catch (PDOException $e) {
        // crew_projects or users.crew_id missing: visible_project_ids() does not
        // scope a half-built database, so neither does this.
        return true;
    }
    $crew = (int)($r['crew_id'] ?? 0);
    if ((int)$r['staffed'] > 0) return true;
    // Their own task (or a card assigned to them) on a show they are not
    // staffed on: My tasks lists it, so its pictures must open.
    if ($crew > 0 && (int)($a['task_crew_id'] ?? 0) === $crew) return true;
    // The Studio is not a show: nobody is staffed on it and everybody's
    // overhead cards live there (feature_request_project() says the same).
    return $pid === studio_project_id($pdo);
}

$id = (int)($_GET['id'] ?? 0);
if (!$id) { http_response_code(400); exit('Bad request'); }

// Five kinds of owner, one serving route. ?kind=project reads the brief's
// table, ?kind=bug a bug report's (migration 062), ?kind=version a task's
// uploaded version (migration 063), ?kind=shot a shot's hand-added picture on
// the breakdown (migration 110); anything else reads a card's. Each kind has its
// own fixed query below — the table name comes from this file, never from the
// request — so each can also fetch the show and the task the file belongs to.
$kind = (string)($_GET['kind'] ?? '');
$sql = [
    'version' => 'SELECT v.stored_name, v.original_name, v.mime_type, v.uploaded_by,
                         pr.project_id, pr.crew_id AS task_crew_id
                    FROM progress_versions v LEFT JOIN progress pr ON pr.id = v.progress_id
                   WHERE v.id = ?',
    'shot'    => 'SELECT stored_name, original_name, mime_type, uploaded_by,
                         project_id, NULL AS task_crew_id
                    FROM shot_thumbnails WHERE id = ?',
    'project' => 'SELECT stored_name, original_name, mime_type, uploaded_by,
                         project_id, NULL AS task_crew_id
                    FROM project_attachments WHERE id = ?',
    'bug'     => 'SELECT stored_name, original_name, mime_type, uploaded_by
                    FROM bug_attachments WHERE id = ?',
    // A card's file (ticket_id set), or a file on a Spell task's comment
    // (ticket_id NULL, the comment's progress_id set: migrations 059 and 061).
    // The card's show and assignee when there is a card, else the task's.
    'ticket'  => 'SELECT a.stored_name, a.original_name, a.mime_type, a.uploaded_by, a.ticket_id,
                         IF(a.ticket_id IS NULL, pr.project_id, tk.project_id) AS project_id,
                         IF(a.ticket_id IS NULL, pr.crew_id, tk.assigned_crew_id) AS task_crew_id
                    FROM ticket_attachments a
               LEFT JOIN tickets tk         ON tk.id = a.ticket_id
               LEFT JOIN ticket_comments c  ON c.id = a.comment_id AND a.ticket_id IS NULL
               LEFT JOIN progress pr        ON pr.id = c.progress_id
                   WHERE a.id = ?',
];
if (!isset($sql[$kind])) $kind = 'ticket';

try {
    $q = $pdo->prepare($sql[$kind]);
    $q->execute([$id]);
    $a = $q->fetch();
} catch (PDOException $e) {
    http_response_code(500);
    exit('That file could not be looked up just now. Try again in a moment.');
}
if (!$a) { http_response_code(404); exit('Not found'); }

if ($kind === 'bug') {
    // A bug's screenshot may show anything on the reporter's screen, a rate
    // included, so it is for the person who filed it and the admins who read
    // the reports — the same people bugs.php shows the report to.
    if (!is_admin() && (int)$a['uploaded_by'] !== (int)($_SESSION['user_id'] ?? 0)) attachment_refuse();
} else {
    // An unfiled card (a ticket with no show yet) is open to all, as on ticket.php.
    $unfiledCard = $kind === 'ticket' && !empty($a['ticket_id']) && empty($a['project_id']);
    if (!attachment_may_see($pdo, $a, $unfiledCard)) attachment_refuse();
}

// ⚠ LET GO OF THE SESSION BEFORE SENDING (2026-12-17, for Franky on Reviews,
// which plays one film while the next one loads). PHP locks a person's session
// file for the whole of a request, and sending a film can take minutes: until
// now a second film, a thumbnail or the bell from the same person waited for
// the first to finish, each wait holding one of the host's ten PHP processes.
// Everything that needs the session (who is asking, may they see it) is done
// above; nothing below writes to it. See session_release() in includes/auth.php.
session_release();

$path = upload_dir_path() . '/' . $a['stored_name'];
// basename() guards against any path traversal sneaking in through stored_name.
if (basename($a['stored_name']) !== $a['stored_name'] || !is_file($path)) {
    http_response_code(404);
    exit('That file is missing from the server.');
}

$mime = $a['mime_type'] ?: 'application/octet-stream';
// Shown in the page for media the browser can render; downloaded otherwise.
$disposition = (attachment_is_image($mime) || attachment_is_video($mime)) ? 'inline' : 'attachment';
// ?download=1 saves it instead, even a picture or a video: the review viewer's
// Download button (David, 2026-11-18: "let's add a download button to this view").
if (!empty($_GET['download'])) $disposition = 'attachment';
$safeName = str_replace(['"', "\r", "\n"], '', $a['original_name']);
$size = filesize($path);

// auth.php sends no-store for HTML pages. An attachment is immutable — its
// stored name is random and never reused — so it is safe and much faster to let
// the browser keep it, which matters for video.
header_remove('Pragma');
header('Cache-Control: private, max-age=86400');
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
header('X-Content-Type-Options: nosniff');

// Range support, so a video can be scrubbed instead of downloaded whole.
// Checked 2026-12-17 for Franky, and two cases put right: "bytes=-500" means the
// LAST 500 bytes (a browser asks for that to find an .mp4's index at the end of
// the file), not the first 500; and an end past the file is cut to the file's
// end, as the HTTP rules say, rather than refused.
header('Accept-Ranges: bytes');
if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)
        && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') {                       // a suffix: the last N bytes
        $start = max(0, $size - (int)$m[2]);
        $end   = $size - 1;
    } else {
        $start = (int)$m[1];
        $end   = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
    }
    if ($size === 0 || $start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */{$size}");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
    header('Content-Length: ' . ($end - $start + 1));
    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($fp)) {
        $chunk = fread($fp, min(8192, $remaining));
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
    }
    fclose($fp);
    exit;
}

header('Content-Length: ' . $size);
readfile($path);
