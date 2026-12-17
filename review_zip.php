<?php
// Download the ticked cards on Reviews as ONE zip.
//
// David, 2026-12-17, on the Approved tab filtered to CH Layout: "can we add a
// selection box and a download all button so it downloads automatically all
// images selected in their last versions?"
//
// ⚠ ONE FILE, NOT ONE DOWNLOAD PER CARD. A browser asks, or quietly blocks,
// when a page starts forty downloads at once, so the files are put in a zip
// here and sent as one. Stored, not compressed: pictures and videos are
// compressed already, and squeezing them again only costs time against the
// host's 30-second limit for nothing smaller. Each file is added from disk
// (ZipArchive::addFile), never read into memory.
//
// ⚠ ONLY WHAT THE ASKER MAY SEE. The ids come from the browser, so each one is
// checked here: a version of a task on a show this account reviews
// (review_project_ids(), the shows the Reviews page lists), and only for
// somebody who has Reviews at all. attachment.php serves one version to anyone
// signed in; a zip of two hundred is held to the stricter rule.
//
// A supervisor may post here through SUPERVISOR_ACTIONS ('zip') in
// includes/auth.php; Production and admins post like on any screen.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/review.php';
require_once __DIR__ . '/includes/uploads.php';   // upload_dir_path(), version_label()
require_login();

// The most files and bytes one zip may hold. Two hundred is the whole Approved tab
// of a department on a long show. The bytes are the tighter rule: the zip is
// written to the server's disk and then sent, both inside the host's 30-second
// limit where set_time_limit() is refused, so half a gigabyte is the most that
// can be trusted to arrive. A few long videos reach it long before 200 pictures do.
const REVIEW_ZIP_MAX_FILES = 200;
const REVIEW_ZIP_MAX_BYTES = 500 * 1024 * 1024;

/** Back to Reviews, as the person left it, with a sentence saying why nothing came. */
function review_zip_fail(string $why): void {
    flash('err', $why);
    // Only an address on Reviews itself; anything else goes to its first tab.
    $back = (string)($_POST['back'] ?? '');
    if (!preg_match('/^review\.php(\?[^\r\n]*)?$/', $back)) $back = 'review.php';
    header('Location: ' . $back);
    exit;
}

/** A piece of a file name: letters, digits, dots and dashes; a space becomes a dash. */
function review_zip_part(string $s): string {
    $s = preg_replace('/\s+/', '-', trim($s));
    $s = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$s);
    return trim((string)$s, '.-') ?: 'x';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'zip') {
    header('Location: review.php');
    exit;
}
if (!review_tabs()) review_zip_fail('Reviews are for supervisors, Production and admins.');

$ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['version'] ?? [])))));
if (!$ids) review_zip_fail('Tick the cards to download first.');
if (count($ids) > REVIEW_ZIP_MAX_FILES) {
    review_zip_fail('That is ' . count($ids) . ' files; one download takes ' . REVIEW_ZIP_MAX_FILES
        . ' at most. Pick a department or a show to make the list shorter, then download it in parts.');
}
if (!class_exists('ZipArchive')) {
    review_zip_fail('This server cannot make zip files (PHP\'s zip extension is off), so the files cannot go '
        . 'as one download. Each card\'s picture opens the viewer, which has its own Download button. '
        . 'Ask the host to enable php-zip.');
}
$shows = review_project_ids($pdo);
if (!$shows) review_zip_fail('There are no shows you review.');

$q = $pdo->prepare(
    'SELECT v.id, v.stored_name, v.original_name, v.version_no,
            p.code AS project_code, ps.name AS step_name,
            sh.shot_code, sh.episode, a.name AS asset_name
       FROM progress_versions v
       JOIN progress pr       ON pr.id = v.progress_id
       JOIN projects p        ON p.id  = pr.project_id
       JOIN pipeline_steps ps ON ps.id = pr.step_id
       LEFT JOIN shots sh     ON sh.id = pr.shot_id
       LEFT JOIN assets a     ON a.id  = pr.asset_id
      WHERE v.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
        AND pr.project_id IN (' . implode(',', array_fill(0, count($shows), '?')) . ')'
);
$q->execute(array_merge($ids, $shows));
$rows = $q->fetchAll();
if (!$rows) review_zip_fail('None of those versions are on a show you review.');

// FCM_SH100_CH-Layout_v05.png: the show, the shot or asset, the step and the
// version, so two hundred files from one zip still say what each one is.
$dir = upload_dir_path();
$files = [];      // name in the zip => path on disk
$missing = [];
$total = 0;
$codes = [];
$steps = [];
foreach ($rows as $r) {
    $path = $dir . '/' . $r['stored_name'];
    $item = $r['shot_code'] !== null
        ? (trim((string)$r['episode']) !== '' ? $r['episode'] . ' ' : '') . $r['shot_code']
        : ($r['asset_name'] !== null ? (string)$r['asset_name'] : 'Project');
    $ext = strtolower(pathinfo((string)$r['original_name'], PATHINFO_EXTENSION));
    $name = review_zip_part((string)$r['project_code']) . '_' . review_zip_part($item) . '_'
          . review_zip_part((string)$r['step_name']) . '_' . version_label((int)$r['version_no'])
          . ($ext !== '' ? '.' . review_zip_part($ext) : '');
    // basename(): the same guard as attachment.php against a path in stored_name.
    if (basename((string)$r['stored_name']) !== (string)$r['stored_name'] || !is_file($path)) {
        $missing[] = $name;
        continue;
    }
    // Two cards can come out with one name (the same shot code on two episodes
    // without an episode set): the second gets _2, never overwrites the first.
    $base = $name;
    for ($n = 2; isset($files[$name]); $n++) {
        $dot = strrpos($base, '.');
        $name = $dot === false ? $base . '_' . $n : substr($base, 0, $dot) . '_' . $n . substr($base, $dot);
    }
    $files[$name] = $path;
    $total += (int)filesize($path);
    $codes[(string)$r['project_code']] = true;
    $steps[(string)$r['step_name']] = true;
}
if (!$files) review_zip_fail('Those files are missing from the server.');
if ($total > REVIEW_ZIP_MAX_BYTES) {
    review_zip_fail('Those files come to ' . round($total / 1048576) . ' MB; one download takes '
        . round(REVIEW_ZIP_MAX_BYTES / 1048576) . ' MB at most. Download them in smaller groups.');
}

// The zip's own name: FCM_CH-Layout_2026-12-17.zip, or Anima / Reviews when the
// files come from several shows or departments.
$zipName = (count($codes) === 1 ? review_zip_part((string)array_key_first($codes)) : 'Anima') . '_'
         . (count($steps) === 1 ? review_zip_part((string)array_key_first($steps)) : 'Reviews') . '_'
         . date('Y-m-d') . '.zip';

@set_time_limit(120);   // where the host allows it; a host that does not keeps its own limit
$tmp = tempnam(sys_get_temp_dir(), 'anima_zip_');
if ($tmp === false) review_zip_fail('The server could not make a temporary file for the zip. Try again in a moment.');
$zip = new ZipArchive();
if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
    @unlink($tmp);
    review_zip_fail('The server could not start the zip. Try again in a moment.');
}
foreach ($files as $name => $path) {
    $zip->addFile($path, $name);
    if (method_exists($zip, 'setCompressionName')) $zip->setCompressionName($name, ZipArchive::CM_STORE);
}
// Anything that was ticked but is not on the server says so inside the zip,
// rather than the zip quietly holding fewer files than were picked.
if ($missing) {
    $zip->addFromString('_missing.txt', "These versions are missing from the server and are not in this zip:\r\n"
        . implode("\r\n", $missing) . "\r\n");
}
if (!$zip->close() || !is_file($tmp)) {
    @unlink($tmp);
    review_zip_fail('The zip could not be finished, most likely the host ran out of time or space. '
        . 'Try fewer files at once.');
}

// Out it goes, from disk, and the temporary copy is removed.
while (ob_get_level() > 0) ob_end_clean();
header_remove('Pragma');
header('Cache-Control: private, no-store');
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $zipName . '"');
header('Content-Length: ' . filesize($tmp));
header('X-Content-Type-Options: nosniff');
readfile($tmp);
@unlink($tmp);
exit;
