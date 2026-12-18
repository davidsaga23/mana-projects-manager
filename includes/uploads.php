<?php
/**
 * Ticket attachment handling. Ported from STFC's includes/uploads.php.
 *
 * Security notes — these matter because an upload directory on shared hosting is
 * otherwise a straightforward path to running code on the server:
 *   - extension AND detected MIME type are both whitelisted
 *   - stored filenames are random; the user's name is kept only in the database
 *   - the directory gets an .htaccess that disables PHP execution and denies
 *     direct web access
 *   - files are served through attachment.php (login-gated), never linked to
 *
 * uploads/ is excluded from git AND from the FTP deploy
 * (.github/workflows/deploy.yml). If that exclusion is ever removed, a deploy
 * deletes every attachment on the server.
 */

const UPLOAD_SUBDIR = 'uploads/tickets';

/** Allowed extension => the MIME types its contents may actually be. */
function allowed_upload_types(): array {
    return [
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        // ⚠ .MP4 IS THE ONLY VIDEO (David, 2026-12-14: "they should be in .mp4
        // extension, if they're not a warning should trigger and no video should
        // be able to be uploaded"). 'mov' and 'webm' were here; a .mov is usually
        // ProRes, which no browser plays, so it went up and then could not be
        // reviewed. Files already stored keep working: this list only decides
        // what may come IN. See also assets/upload-guard.js, the warning.
        'mp4'  => ['video/mp4'],
        'pdf'  => ['application/pdf'],
    ];
}

/**
 * The sentence for a video that is not a .mp4, or null when the file is fine.
 * By name or by what the browser said it is, so a renamed clip is caught too;
 * the contents are checked again against the extension further on.
 */
function upload_video_refusal(array $f): ?string {
    $name = (string)($f['name'] ?? '');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'mp4') return null;
    $videoExt = ['mov', 'qt', 'avi', 'mkv', 'webm', 'm4v', 'wmv', 'flv', 'mxf', 'mpg', 'mpeg', '3gp', 'ogv', 'mts', 'm2ts'];
    $saysVideo = str_starts_with(strtolower((string)($f['type'] ?? '')), 'video/');
    if (!in_array($ext, $videoExt, true) && !$saysVideo) return null;
    return $name . ': videos must be .mp4. Export it as an H.264 .mp4 and upload that; '
         . 'nothing was uploaded for this file.';
}

/**
 * How long the picture in an .mp4 runs, in seconds, read from the file itself.
 * Null when it cannot tell (not an MP4, damaged, no video track).
 *
 * David, 2026-12-18: "when uploading a new version (video), the system needs to
 * take a look at the frame count in the shot breakdown and don't allow the new
 * video to be uploaded if it's longer". The host has no ffmpeg, so this reads
 * the MP4 boxes directly: moov > trak > mdia, where hdlr says which track is the
 * picture and mdhd holds its timescale and duration. The VIDEO track's own length,
 * not the whole file's (mvhd), because a sound track a few frames longer than the
 * picture would otherwise make a correct film look too long. Reads a few hundred
 * bytes of headers at most, wherever moov sits (start or end of the file).
 */
function mp4_video_seconds(string $path): ?float {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $size = (int)@filesize($path);
    try {
        $moov = mp4_find_box($fh, 0, $size, 'moov');
        if (!$moov) return null;
        // The picture's track: its id, its timescale and the length its header gives.
        $track = null;
        $at = $moov[0];
        while (!$track && ($trak = mp4_find_box($fh, $at, $moov[1], 'trak'))) {
            $at = $trak[1];
            $mdia = mp4_find_box($fh, $trak[0], $trak[1], 'mdia');
            $hdlr = $mdia ? mp4_find_box($fh, $mdia[0], $mdia[1], 'hdlr') : null;
            if (!$hdlr) continue;
            fseek($fh, $hdlr[0] + 8);   // version + flags (4), pre_defined (4)
            if (fread($fh, 4) !== 'vide') continue;
            $mdhd = mp4_find_box($fh, $mdia[0], $mdia[1], 'mdhd');
            $tkhd = mp4_find_box($fh, $trak[0], $trak[1], 'tkhd');
            if (!$mdhd || !$tkhd) return null;
            fseek($fh, $mdhd[0]);
            $ver = ord((string)fread($fh, 4));                  // version, then flags
            fread($fh, $ver === 1 ? 16 : 8);                    // creation, modification
            $ts = mp4_uint($fh, 4);
            $d = mp4_uint($fh, $ver === 1 ? 8 : 4);
            fseek($fh, $tkhd[0]);
            $tv = ord((string)fread($fh, 4));
            fread($fh, $tv === 1 ? 16 : 8);
            $track = ['id' => mp4_uint($fh, 4), 'ts' => $ts, 'dur' => $d];
        }
        if (!$track || $track['ts'] <= 0) return null;

        // A FRAGMENTED MP4 (Chrome's own recordings, some phones and screen
        // recorders) keeps its length in the fragments, not the header: add up
        // the picture's samples, fragment by fragment.
        $mvex = mp4_find_box($fh, $moov[0], $moov[1], 'mvex');
        if (!$mvex) return $track['dur'] > 0 ? $track['dur'] / $track['ts'] : null;
        $defDur = 0;
        $at = $mvex[0];
        while ($trex = mp4_find_box($fh, $at, $mvex[1], 'trex')) {
            $at = $trex[1];
            fseek($fh, $trex[0] + 4);
            if (mp4_uint($fh, 4) !== $track['id']) continue;
            fread($fh, 4);                                      // sample description index
            $defDur = mp4_uint($fh, 4);
        }
        $end = 0;
        $at = 0;
        while ($moof = mp4_find_box($fh, $at, $size, 'moof')) {
            $at = $moof[1];
            $t2 = $moof[0];
            while ($traf = mp4_find_box($fh, $t2, $moof[1], 'traf')) {
                $t2 = $traf[1];
                $tfhd = mp4_find_box($fh, $traf[0], $traf[1], 'tfhd');
                if (!$tfhd) continue;
                fseek($fh, $tfhd[0]);
                $fl = mp4_uint($fh, 4) & 0xFFFFFF;
                if (mp4_uint($fh, 4) !== $track['id']) continue;
                if ($fl & 0x01) fread($fh, 8);                  // base data offset
                if ($fl & 0x02) fread($fh, 4);                  // sample description index
                $dur = ($fl & 0x08) ? mp4_uint($fh, 4) : $defDur;
                $base = null;
                if ($tfdt = mp4_find_box($fh, $traf[0], $traf[1], 'tfdt')) {
                    fseek($fh, $tfdt[0]);
                    $base = mp4_uint($fh, ord((string)fread($fh, 4)) === 1 ? 8 : 4);
                }
                $sum = 0;
                $t3 = $traf[0];
                while ($trun = mp4_find_box($fh, $t3, $traf[1], 'trun')) {
                    $t3 = $trun[1];
                    fseek($fh, $trun[0]);
                    $rf = mp4_uint($fh, 4) & 0xFFFFFF;
                    $n = mp4_uint($fh, 4);
                    if ($rf & 0x01) fread($fh, 4);              // data offset
                    if ($rf & 0x04) fread($fh, 4);              // first sample flags
                    if (!($rf & 0x100)) { $sum += $n * $dur; continue; }
                    $per = 4 * (1 + (($rf & 0x200) ? 1 : 0) + (($rf & 0x400) ? 1 : 0) + (($rf & 0x800) ? 1 : 0));
                    $raw = (string)fread($fh, min($n, 1000000) * $per);
                    for ($k = 0; $k + 4 <= strlen($raw); $k += $per) $sum += unpack('N', substr($raw, $k, 4))[1];
                }
                $end = $base !== null ? max($end, $base + $sum) : $end + $sum;
            }
        }
        $end = $end ?: $track['dur'];
        return $end > 0 ? $end / $track['ts'] : null;
    } catch (Throwable $e) {
        return null;
    } finally {
        fclose($fh);
    }
}

/** An unsigned big-endian number of 4 or 8 bytes from where the file is. */
function mp4_uint($fh, int $bytes): int {
    $b = fread($fh, $bytes);
    if ($b === false || strlen($b) < $bytes) throw new RuntimeException('short MP4 box');
    return $bytes === 8 ? unpack('J', $b)[1] : unpack('N', $b)[1];
}

/**
 * The first box of a type between two offsets of an MP4: [payload start, box end],
 * or null. Boxes are a 4-byte size and a 4-byte type; size 1 means a 64-bit size
 * follows, size 0 means "to the end".
 */
function mp4_find_box($fh, int $from, int $to, string $type): ?array {
    $at = $from;
    $guard = 0;
    while ($at + 8 <= $to && $guard++ < 10000) {
        fseek($fh, $at);
        $h = fread($fh, 8);
        if ($h === false || strlen($h) < 8) return null;
        $len = unpack('N', substr($h, 0, 4))[1];
        $kind = substr($h, 4, 4);
        $head = 8;
        if ($len === 1) {
            $big = fread($fh, 8);
            if ($big === false || strlen($big) < 8) return null;
            $len = unpack('J', $big)[1];
            $head = 16;
        } elseif ($len === 0) {
            $len = $to - $at;
        }
        if ($len < $head) return null;   // damaged: stop rather than loop
        if ($kind === $type) return [$at + $head, min($to, $at + $len)];
        $at += $len;
    }
    return null;
}

/**
 * Is this film longer than the shot's frame count on the breakdown? A sentence
 * saying so, or null when it fits, is not an MP4, or its length cannot be read
 * (the browser has checked it too; an unreadable file is not refused for that).
 * Shorter is fine: Franky flags it with a thick frame (David, 2026-12-18).
 */
function upload_too_long(array $f, ?int $frames, int $fps): ?string {
    if (!$frames || $frames <= 0 || $fps <= 0) return null;
    if (strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION)) !== 'mp4') return null;
    $sec = mp4_video_seconds((string)($f['tmp_name'] ?? ''));
    if ($sec === null) return null;
    $got = (int)round($sec * $fps);
    if ($got <= $frames) return null;
    return (string)$f['name'] . ' is ' . $got . ' frames, but this shot is ' . $frames
         . ' on the breakdown (' . ($got - $frames) . ' too many). Trim it to ' . $frames
         . ' frames, or ask Production to lengthen the shot on the Shots tab first.';
}

function upload_dir_path(): string {
    return dirname(__DIR__) . '/' . UPLOAD_SUBDIR;
}

/**
 * Create the upload directory and drop in the hardening .htaccess.
 * Called before the first write, so a fresh install needs no manual setup.
 */
function ensure_upload_dir(): string {
    $dir = upload_dir_path();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, implode("\n", [
            '# Never execute anything in here, these are user uploads.',
            'php_flag engine off',
            'RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .phps',
            'RemoveType .php .phtml .php3 .php4 .php5 .php7 .phps',
            '<IfModule mod_rewrite.c>',
            '  RewriteEngine Off',
            '</IfModule>',
            '# Deny direct access; files are served via attachment.php instead.',
            '<IfModule mod_authz_core.c>',
            '  Require all denied',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            '  Order allow,deny',
            '  Deny from all',
            '</IfModule>',
            '',
        ]));
    }
    return $dir;
}

function human_size(int $bytes): string {
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024) return round($bytes / 1024) . ' KB';
    return $bytes . ' B';
}

/**
 * Persist uploaded files against a ticket.
 *
 * Reports every file it refused and why. A file silently missing from a ticket
 * is the "nothing happened" failure this codebase keeps paying for — an upload
 * that drops a 40 MB video without a word looks exactly like a working one.
 *
 * @param array $files  re-shaped $_FILES entry (see normalize_files_array)
 * @return array{saved:int, errors:string[]}
 */
function save_ticket_attachments(PDO $pdo, array $files, int $ticketId, ?int $commentId, int $userId): array {
    return save_attachments($pdo, $files, 'ticket_attachments', 'ticket_id', $ticketId, $commentId, $userId);
}

/**
 * Save files against ANY owner — a ticket or a project.
 *
 * Generalised when the project brief needed attachments (migration 023). One
 * implementation on purpose: the validation below is the whole defence, and a
 * second copy of it is a second place for someone to leave out the MIME check.
 * Only the destination table and its foreign key differ.
 *
 * @param string $table    'ticket_attachments', 'project_attachments' or 'bug_attachments'
 * @param string $fkColumn the owning column in that table
 */
function save_attachments(PDO $pdo, array $files, string $table, string $fkColumn,
                          int $ownerId, ?int $commentId, int $userId): array {
    global $config;

    // Whitelisted, never interpolated from anything a request controls.
    if (!in_array($table, ['ticket_attachments', 'project_attachments', 'bug_attachments'], true)) {
        return ['saved' => 0, 'errors' => ['Unknown attachment type, nothing was saved.']];
    }
    $hasComment = $table === 'ticket_attachments';

    // ⚠ AN OWNERLESS ATTACHMENT IS LEGAL ON A COMMENT, SINCE MIGRATION 061, and
    // only there. A comment on a Board task has no ticket (migration 059), but
    // it does have an id, and comment_id is the link that matters — the file
    // belongs to what somebody said, not to a card. Without a comment there is
    // nothing for the row to hang off at all, which is a bug, not a file.
    if ($ownerId <= 0 && !($hasComment && $commentId !== null)) {
        return ['saved' => 0, 'errors' => ['Nothing to attach that file to, so it was not saved.']];
    }
    $maxBytes = (int)($config['upload_max_bytes'] ?? 25 * 1024 * 1024);
    $maxFiles = (int)($config['upload_max_files'] ?? 5);
    $allowed = allowed_upload_types();

    $dir = ensure_upload_dir();
    $errors = [];
    $saved = 0;

    // Count what is already attached at this level, so the cap covers the whole
    // ticket rather than each submission.
    $existing = 0;
    if ($commentId === null) {
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$fkColumn} = ?"
             . ($hasComment ? ' AND comment_id IS NULL' : '');
        $c = $pdo->prepare($sql);
        $c->execute([$ownerId]);
        $existing = (int)$c->fetchColumn();
    }

    $ins = $pdo->prepare($hasComment
        ? "INSERT INTO {$table}
             ({$fkColumn}, comment_id, stored_name, original_name, mime_type, file_size, uploaded_by)
           VALUES (?, ?, ?, ?, ?, ?, ?)"
        : "INSERT INTO {$table}
             ({$fkColumn}, stored_name, original_name, mime_type, file_size, uploaded_by)
           VALUES (?, ?, ?, ?, ?, ?)");

    foreach ($files as $f) {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;

        if ($saved + $existing >= $maxFiles) {
            $errors[] = "Only {$maxFiles} files allowed, the rest were skipped.";
            break;
        }
        $ok = accept_upload($f, $dir, $errors);
        if ($ok === null) continue;

        $owner = $ownerId > 0 ? $ownerId : null;      // NULL on a board comment
        $args = $hasComment
            ? [$owner, $commentId, $ok['stored'], $ok['name'], $ok['mime'], $ok['size'], $userId]
            : [$owner, $ok['stored'], $ok['name'], $ok['mime'], $ok['size'], $userId];
        $ins->execute($args);
        $saved++;
    }

    return ['saved' => $saved, 'errors' => $errors];
}

/**
 * Check ONE uploaded file and move it into the uploads folder.
 *
 * ⚠ THIS IS THE WHOLE DEFENCE, and it is why there is one copy of it. It was
 * inline in save_attachments() until versions needed the same checks
 * (migration 063); a second copy is a second place for somebody to leave out
 * the MIME test, which is the one that stops a .jpg that is really a .php.
 *
 * The size and type rules come from config, so a studio can widen them in one
 * place. The stored name is random — never the name the uploader chose, which
 * is a path, a duplicate and a collision all at once.
 *
 * @param array $errors appended to with a sentence per refusal, by reference
 * @return array|null ['stored','name','mime','size'] or null if refused
 */
function accept_upload(array $f, string $dir, array &$errors): ?array {
    global $config;
    $maxBytes = (int)($config['upload_max_bytes'] ?? 25 * 1024 * 1024);
    $allowed = allowed_upload_types();

    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = $f['name'] . ': upload failed (' . upload_error_text((int)$f['error']) . ').';
        return null;
    }
    if ($f['size'] > $maxBytes) {
        $errors[] = $f['name'] . ': too large (' . human_size((int)$f['size'])
                  . ', max ' . human_size($maxBytes) . ').';
        return null;
    }

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    // Said plainly rather than "that file type is not allowed": the fix for a
    // .mov is an export, and the sentence should say so.
    $videoNo = upload_video_refusal($f);
    if ($videoNo !== null) {
        $errors[] = $videoNo;
        return null;
    }
    if (!isset($allowed[$ext])) {
        $errors[] = $f['name'] . ': that file type is not allowed.';
        return null;
    }
    // Trust the file's contents, not the name someone gave it.
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($f['tmp_name']) ?: '';
    if (!in_array($mime, $allowed[$ext], true)) {
        $errors[] = $f['name'] . ": the contents don't match the file type ({$mime}).";
        return null;
    }

    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $stored)) {
        $errors[] = $f['name'] . ': could not be saved to disk.';
        return null;
    }

    return [
        'stored' => $stored,
        'name'   => mb_substr($f['name'], 0, 255),
        'mime'   => $mime,
        'size'   => (int)$f['size'],
    ];
}

/** "v01". The number is the record; the padding is presentation. */
function version_label(int $n): string {
    return 'v' . str_pad((string)max(1, $n), 2, '0', STR_PAD_LEFT);
}

/**
 * Put one or more new versions up against a task (migration 063).
 *
 * David, 2026-10-22: "versions will start at v01 and increment by 1 every time
 * a new version is up". So the caller never picks a number — this does, from
 * what is already there.
 *
 * ⚠ THE NUMBER IS READ AND WRITTEN INSIDE ONE TRANSACTION, and the table
 * carries UNIQUE (progress_id, version_no). Two people uploading in the same
 * second therefore collide loudly instead of quietly sharing v04, which is the
 * bargain next_ticket_seq() makes for a ticket's reference.
 *
 * Several files in one go become several versions, in the order they were
 * picked: six takes of a shot are six versions, not one version with six files.
 *
 * @return array{saved:int, errors:string[], latest:int}
 */
function save_task_versions(PDO $pdo, array $files, int $progressId, int $userId,
                            string $note = ''): array {
    global $config;
    if ($progressId <= 0) {
        return ['saved' => 0, 'errors' => ['There is no task to put that against.'], 'latest' => 0];
    }
    $maxFiles = (int)($config['upload_max_files'] ?? 5);
    $dir = ensure_upload_dir();
    $errors = [];
    $saved = 0;

    $q = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) FROM progress_versions WHERE progress_id = ?');
    $q->execute([$progressId]);
    $latest = (int)$q->fetchColumn();

    $ins = $pdo->prepare(
        'INSERT INTO progress_versions
           (progress_id, version_no, stored_name, original_name, mime_type, file_size, note, uploaded_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $cleanNote = trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;

    foreach ($files as $f) {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if ($saved >= $maxFiles) {
            $errors[] = "Only {$maxFiles} files at a time, the rest were skipped.";
            break;
        }
        $ok = accept_upload($f, $dir, $errors);
        if ($ok === null) continue;

        try {
            $pdo->beginTransaction();
            $n = $pdo->prepare(
                'SELECT COALESCE(MAX(version_no), 0) + 1 FROM progress_versions WHERE progress_id = ?'
            );
            $n->execute([$progressId]);
            $no = (int)$n->fetchColumn();
            $ins->execute([$progressId, $no, $ok['stored'], $ok['name'], $ok['mime'],
                           $ok['size'], $cleanNote, $userId ?: null]);
            $pdo->commit();
            $latest = max($latest, $no);
            $saved++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // The row failed, so the file on disk belongs to nothing. Remove it
            // rather than leave a megabyte nobody can ever reach.
            @unlink($dir . '/' . $ok['stored']);
            $errors[] = $ok['name'] . ': that version could not be recorded.';
        }
    }

    // The label everything else reads. Derived now, never typed.
    if ($saved > 0) {
        $pdo->prepare('UPDATE progress SET version = ? WHERE id = ?')
            ->execute([version_label($latest), $progressId]);
    }

    return ['saved' => $saved, 'errors' => $errors, 'latest' => $latest];
}

function upload_error_text(int $code): string {
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'exceeds the server size limit',
        UPLOAD_ERR_PARTIAL    => 'only partially uploaded',
        UPLOAD_ERR_NO_TMP_DIR => 'the server has no temp directory',
        UPLOAD_ERR_CANT_WRITE => 'the server could not write the file',
        UPLOAD_ERR_EXTENSION  => 'blocked by a server extension',
        default               => 'error code ' . $code,
    };
}

/**
 * PHP gives multi-file inputs as parallel arrays; flip that into a list of
 * per-file arrays so callers can just foreach it.
 */
function normalize_files_array(array $entry): array {
    if (!isset($entry['name'])) return [];
    if (!is_array($entry['name'])) return [$entry];
    $out = [];
    foreach (array_keys($entry['name']) as $i) {
        $out[] = [
            'name'     => $entry['name'][$i],
            'type'     => $entry['type'][$i] ?? '',
            'tmp_name' => $entry['tmp_name'][$i] ?? '',
            'error'    => $entry['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size'     => $entry['size'][$i] ?? 0,
        ];
    }
    return $out;
}

/** True when this attachment can be shown inline as an image. */
function attachment_is_image(?string $mime): bool {
    return $mime !== null && str_starts_with($mime, 'image/');
}

function attachment_is_video(?string $mime): bool {
    return $mime !== null && str_starts_with($mime, 'video/');
}

/**
 * One attachment, as a thumbnail, a player or a file link.
 *
 * ⚠ MOVED HERE FROM ticket.php ON 2026-10-22, when David asked for files on
 * Board comments too ("allow comments to attach files"). It was page-scoped
 * while one page drew attachments; two screens later it is shared, and the
 * alternative was a second copy that would have drifted the first time one of
 * them learned a new media type.
 *
 * $deleteControl is the markup for removing it, because removing one is the
 * only part each screen does differently: the ticket posts a form to itself,
 * the board sends a button to its own endpoint. An empty string draws none.
 */
function render_attachment(array $a, bool $canDelete, string $deleteControl = ''): void {
    $url  = 'attachment.php?id=' . (int)$a['id'];
    $name = e($a['original_name']);
    echo '<div class="attachment">';
    if (attachment_is_image($a['mime_type'])) {
        // The href is real and still works — ctrl-click, middle-click and a
        // browser with JavaScript off all open the file directly. The click
        // handler in tickets.js intercepts an ordinary click and shows the image
        // full size over this page instead, so looking at a reference does not
        // cost you the ticket you were reading.
        echo '<a href="' . $url . '" class="att-zoom" data-name="' . $name . '"'
           . ' target="_blank" rel="noopener"><img src="' . $url . '" alt="' . $name . '"></a>';
    } elseif (attachment_is_video($a['mime_type'])) {
        echo '<video src="' . $url . '" controls preload="metadata"></video>';
    } else {
        echo '<a href="' . $url . '" class="file-link" target="_blank" rel="noopener">📄 ' . $name . '</a>';
    }
    echo '<div class="attachment-meta"><span title="' . $name . '">' . $name . '</span>';
    echo '<span class="muted small">' . human_size((int)$a['file_size']) . '</span>';
    if ($canDelete) {
        echo $deleteControl !== '' ? $deleteControl
           : '<form method="post" style="display:inline;" onsubmit="return confirm(\'Remove this attachment?\');">'
             . '<button type="submit" name="delete_attachment" value="' . (int)$a['id'] . '" class="link-danger">×</button>'
             . '</form>';
    }
    echo '</div></div>';
}
