<?php
// FOLLOWING UP REVIEW NOTES (David, 2026-12-23; migration 119).
//
// "We're also having the issue of following up with the notes and making sure
// those have been addressed." The pipeline David described, and what does it here:
//
//   1. A reviewer writes a note on a version      → note_checks_track(), from board_comment_add()
//   2. The artist presses Send for review         → the upload form lists every open note
//      (note_checks_checklist_html()); each must be ticked Done, or nothing is
//      uploaded — checked again on the server (note_checks_missing()), then
//      recorded with their initials (note_checks_artist_done()).
//   3. The supervisor, in the viewer or the Versions tab, sees every open note
//      from any version, tagged v01 / v02, with the artist's ✓ and initials
//      (note_checks_html()), and Confirms each one or Reopens it (which clears
//      the artist's tick, so it is on the next upload's list again).
//   4. Approve at Pending review confirms whatever is still unconfirmed, after a
//      warning in the browser (David: "if you click continue (approve) all of
//      those notes will be marked as done") — note_checks_confirm_all().
//   5. The director sees both ticks at Pending approval; approving there closes
//      every note (note_checks_close_all()), and a closed note is on no later
//      version (David: "they won't show anymore in any new version").
//   Retake: notes the supervisor has not confirmed go back to the artist
//   (note_checks_retake()), so they are on the next upload's list.
//
// ⚠ ONLY NOTES WRITTEN AFTER MIGRATION 119 ARE FOLLOWED (David: "Only new
// notes"). An older note has no row here, so it never blocks anyone.
//
// ⚠ EVERY CALL DEGRADES TO "NOTHING TO FOLLOW" before the migration runs, or if
// a query fails: the upload and the review must never break because of this.

require_once __DIR__ . '/review_badge.php';   // review_norm(), REVIEW_STAGES: which stage a task is in

/** Has migration 119 run? Asked of the table itself, so it costs one cheap query once. */
function note_checks_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->query('SELECT comment_id FROM review_note_checks LIMIT 0');
        $ok = true;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

/** Start following a review note the moment it is written. Never throws. */
function note_checks_track(PDO $pdo, int $commentId, int $progressId): void {
    if ($commentId <= 0 || $progressId <= 0 || !note_checks_available($pdo)) return;
    try {
        $pdo->prepare('INSERT INTO review_note_checks (comment_id, progress_id) VALUES (?, ?)')
            ->execute([$commentId, $progressId]);
    } catch (Throwable $e) {
        // already followed (a retry) or the table went away: the note itself is saved
    }
}

/**
 * The task's notes still being followed (not closed), oldest version first, each
 * with its version label, its frame, its text and where it stands. A note whose
 * comment was deleted has nothing to show and is left out.
 *
 * @return array<int, array> keyed by comment id
 */
function note_checks_open(PDO $pdo, int $progressId): array {
    if ($progressId <= 0 || !note_checks_available($pdo)) return [];
    try {
        $q = $pdo->prepare(
            'SELECT k.comment_id, k.artist_by, k.artist_name, k.artist_at, k.sup_by, k.sup_name, k.sup_at,
                    c.body, c.created_at, c.version_id, u.display_name AS author, v.version_no'
            . (column_exists($pdo, 'ticket_comments', 'review_frame') ? ', c.review_frame' : ', NULL AS review_frame') . '
               FROM review_note_checks k
               JOIN ticket_comments c ON c.id = k.comment_id
               LEFT JOIN users u ON u.id = c.user_id
               LEFT JOIN progress_versions v ON v.id = c.version_id
              WHERE k.progress_id = ? AND k.closed_at IS NULL
              ORDER BY v.version_no, c.created_at, c.id'
        );
        $q->execute([$progressId]);
        $out = [];
        foreach ($q as $r) $out[(int)$r['comment_id']] = $r;
        return $out;
    } catch (Throwable $e) {
        error_log('[Anima notes] open: ' . $e->getMessage());
        return [];
    }
}

/** The notes the uploader still has to tick: open, not confirmed, not already ticked. */
function note_checks_to_tick(array $open): array {
    return array_filter($open, fn($r) => $r['sup_at'] === null && $r['artist_at'] === null);
}

/**
 * Which notes this upload has NOT ticked, as their numbers in the list ("#2,
 * #5"), or [] when every one is. The lock behind the form's checkboxes: a
 * browser that skips the pop-up, or a script, cannot send a version past them.
 */
function note_checks_missing(PDO $pdo, int $progressId, array $ticked): array {
    $ticked = array_map('intval', $ticked);
    $missing = [];
    $n = 0;
    foreach (note_checks_open($pdo, $progressId) as $id => $r) {
        $n++;
        if (isset(note_checks_to_tick([$id => $r])[$id]) && !in_array($id, $ticked, true)) $missing[] = '#' . $n;
    }
    return $missing;
}

/** Record the uploader's ✓ on the notes they ticked (only notes still waiting for one). */
function note_checks_artist_done(PDO $pdo, int $progressId, array $ticked, int $userId, string $name): void {
    $ids = array_values(array_filter(array_map('intval', $ticked), fn($i) => $i > 0));
    if (!$ids || !note_checks_available($pdo)) return;
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare('UPDATE review_note_checks SET artist_by = ?, artist_name = ?, artist_at = NOW()
                        WHERE progress_id = ? AND closed_at IS NULL AND artist_at IS NULL AND sup_at IS NULL
                          AND comment_id IN (' . $in . ')')
            ->execute(array_merge([$userId ?: null, mb_substr($name, 0, 100), $progressId], $ids));
    } catch (Throwable $e) {
        error_log('[Anima notes] artist done: ' . $e->getMessage());
    }
}

/** A reviewer confirms one note was addressed. */
function note_checks_confirm(PDO $pdo, int $progressId, int $commentId, int $userId, string $name): bool {
    if (!note_checks_available($pdo)) return false;
    $q = $pdo->prepare('UPDATE review_note_checks SET sup_by = ?, sup_name = ?, sup_at = NOW()
                         WHERE comment_id = ? AND progress_id = ? AND closed_at IS NULL');
    $q->execute([$userId ?: null, mb_substr($name, 0, 100), $commentId, $progressId]);
    return $q->rowCount() > 0;
}

/** A reviewer reopens a note: both ticks go, and it is on the artist's next upload again. */
function note_checks_reopen(PDO $pdo, int $progressId, int $commentId): bool {
    if (!note_checks_available($pdo)) return false;
    $q = $pdo->prepare("UPDATE review_note_checks
                           SET artist_by = NULL, artist_name = '', artist_at = NULL,
                               sup_by = NULL, sup_name = '', sup_at = NULL
                         WHERE comment_id = ? AND progress_id = ? AND closed_at IS NULL");
    $q->execute([$commentId, $progressId]);
    return $q->rowCount() > 0;
}

/** Approve at Pending review: every note not confirmed yet is confirmed by this reviewer. */
function note_checks_confirm_all(PDO $pdo, int $progressId, int $userId, string $name): void {
    if (!note_checks_available($pdo)) return;
    try {
        $pdo->prepare('UPDATE review_note_checks SET sup_by = ?, sup_name = ?, sup_at = NOW()
                        WHERE progress_id = ? AND closed_at IS NULL AND sup_at IS NULL')
            ->execute([$userId ?: null, mb_substr($name, 0, 100), $progressId]);
    } catch (Throwable $e) {
        error_log('[Anima notes] confirm all: ' . $e->getMessage());
    }
}

/** The final approval: every note is closed and shows on no later version. */
function note_checks_close_all(PDO $pdo, int $progressId, string $name): void {
    if (!note_checks_available($pdo)) return;
    try {
        $pdo->prepare('UPDATE review_note_checks SET closed_at = NOW(), closed_by_name = ?
                        WHERE progress_id = ? AND closed_at IS NULL')
            ->execute([mb_substr($name, 0, 100), $progressId]);
    } catch (Throwable $e) {
        error_log('[Anima notes] close all: ' . $e->getMessage());
    }
}

/** Retake: the notes nobody confirmed go back to the artist, ticks cleared. */
function note_checks_retake(PDO $pdo, int $progressId): void {
    if (!note_checks_available($pdo)) return;
    try {
        $pdo->prepare("UPDATE review_note_checks SET artist_by = NULL, artist_name = '', artist_at = NULL
                        WHERE progress_id = ? AND closed_at IS NULL AND sup_at IS NULL")
            ->execute([$progressId]);
    } catch (Throwable $e) {
        error_log('[Anima notes] retake: ' . $e->getMessage());
    }
}

/** Is the task waiting on its supervisor (Pending review)? Then Approve warns first. */
function note_checks_at_supervisor(PDO $pdo, int $progressId): bool {
    try {
        $q = $pdo->prepare('SELECT st.name FROM progress pr JOIN statuses st ON st.id = pr.status_id WHERE pr.id = ?');
        $q->execute([$progressId]);
        $name = review_norm((string)$q->fetchColumn());
        return in_array($name, review_name_spellings(REVIEW_STAGES['supervisor']['from']), true);
    } catch (Throwable $e) {
        return false;
    }
}

/** "SH260 · v01 · Frame 12 — push the pose": a note, short, for a list. */
function note_checks_text(array $r): string {
    $body = trim(preg_replace('/\s+/', ' ', (string)$r['body']));
    if ($body === '(attachment)') $body = 'A picture, no text';
    return mb_strimwidth($body, 0, 180, '…');
}

function note_checks_tick_html(string $who, string $name, ?string $at, string $title): string {
    if ($at === null) return '';
    return '<span class="nf-tick nf-tick-' . $who . '" title="' . e($title . ' ' . $name
         . ($at ? ', ' . date('j M Y', strtotime($at)) : '')) . '">✓ ' . e(board_initials($name) ?: '?') . '</span>';
}

/**
 * THE LIST OF OPEN NOTES, for the Versions tab and the review viewer (which
 * copies it beside the picture). Every note still followed, from every version,
 * each tagged with its version, the artist's ✓ and the supervisor's ✓ with
 * initials. Reviewers get Confirm and Reopen on each.
 *
 * data-warn: how many notes are not confirmed yet while the task is at Pending
 * review — the viewer warns before an Approve that would confirm them all.
 */
function note_checks_html(PDO $pdo, int $projectId, int $stepId, string $itemKey,
                          int $progressId, bool $reviewer): string {
    $open = note_checks_open($pdo, $progressId);
    if (!$open) return '';
    $unconfirmed = count(array_filter($open, fn($r) => $r['sup_at'] === null));
    $warn = $unconfirmed && note_checks_at_supervisor($pdo, $progressId) ? $unconfirmed : 0;
    $ticked = count(array_filter($open, fn($r) => $r['artist_at'] !== null));

    $out = '<div class="note-follow" data-project="' . $projectId . '" data-step="' . $stepId
         . '" data-item="' . e($itemKey) . '" data-warn="' . $warn . '">'
         . '<div class="nf-head"><strong>Open notes</strong> <span class="muted small">'
         . count($open) . ' to follow · ' . $ticked . ' done by the artist · '
         . (count($open) - $unconfirmed) . ' confirmed</span></div><ol class="nf-list">';
    $n = 0;
    foreach ($open as $id => $r) {
        $n++;
        $confirmed = $r['sup_at'] !== null;
        $frame = $r['review_frame'] !== null ? 'Frame ' . ((int)$r['review_frame'] + 1) : '';
        $out .= '<li class="nf-note' . ($confirmed ? ' is-confirmed' : '') . '" data-note="' . $id
              . '" data-version="' . (int)$r['version_id'] . '"'
              . ($r['review_frame'] !== null ? ' data-frame="' . (int)$r['review_frame'] . '"' : '') . '>'
              . '<span class="nf-no">#' . $n . '</span>'
              . '<span class="nf-ver">' . e($r['version_no'] !== null ? version_label((int)$r['version_no']) : '—') . '</span>'
              . '<span class="nf-text">' . ($frame !== '' ? '<span class="muted">' . e($frame) . ' · </span>' : '')
              . e(note_checks_text($r))
              . ' <span class="muted small">— ' . e((string)($r['author'] ?? 'Someone')) . '</span></span>'
              . '<span class="nf-ticks">'
              . note_checks_tick_html('artist', (string)$r['artist_name'], $r['artist_at'], 'Done, said')
              . note_checks_tick_html('sup', (string)$r['sup_name'], $r['sup_at'], 'Confirmed by')
              . '</span>';
        if ($reviewer) {
            $out .= '<span class="nf-actions">'
                  . ($confirmed ? '' : '<button type="button" class="nf-btn nf-confirm" data-nf="confirm" data-note="' . $id
                      . '" title="It was addressed: confirm it">Confirm</button>')
                  . '<button type="button" class="nf-btn nf-reopen" data-nf="reopen" data-note="' . $id
                  . '" title="Not addressed: back to the artist, ticks cleared">Reopen</button>'
                  . '</span>';
        }
        $out .= '</li>';
    }
    return $out . '</ol></div>';
}

/**
 * THE UPLOAD'S CHECKLIST (David: "when he hit Send for review, a pop up ... showing
 * all the current open notes. The artist/animator needs to read and click on one
 * for each one of those notes. If even one of the notes is not selected as done,
 * he can't upload"). A <dialog> inside the upload form, so its checkboxes go with
 * the form; assets/board-screen.js opens it on Send for review and keeps the
 * button off until every box is ticked. Empty when there is nothing to tick.
 */
function note_checks_checklist_html(PDO $pdo, int $progressId): string {
    $open = note_checks_open($pdo, $progressId);
    $need = note_checks_to_tick($open);
    if (!$need) return '';
    $out = '<dialog class="nf-dialog" aria-labelledby="nfTitle' . $progressId . '">'
         . '<h3 id="nfTitle' . $progressId . '">Before you send it: the open notes</h3>'
         . '<p class="muted small">Tick each note you addressed in this version. Every one must be ticked to send it; '
         . 'your supervisor then checks them.</p><ol class="nf-check-list">';
    $n = 0;
    foreach ($open as $id => $r) {
        $n++;
        if (!isset($need[$id])) continue;
        $frame = $r['review_frame'] !== null ? 'Frame ' . ((int)$r['review_frame'] + 1) . ' · ' : '';
        $out .= '<li><label class="nf-check"><input type="checkbox" name="notes_done[]" value="' . $id . '">'
              . '<span class="nf-no">#' . $n . '</span>'
              . '<span class="nf-ver">' . e($r['version_no'] !== null ? version_label((int)$r['version_no']) : '—') . '</span>'
              . '<span class="nf-text"><span class="muted">' . e($frame) . '</span>' . e(note_checks_text($r))
              . ' <span class="muted small">— ' . e((string)($r['author'] ?? 'Someone')) . '</span></span>'
              . '<span class="nf-done-word">Done</span></label></li>';
    }
    return $out . '</ol><div class="nf-dialog-actions">'
         . '<button type="button" class="secondary nf-cancel">Not yet</button>'
         . '<button type="submit" class="primary nf-send" disabled>Send for review</button>'
         . '<span class="nf-left muted small"></span></div></dialog>';
}

/**
 * For the Reviews cards: how many followed notes each task has that are not
 * confirmed yet, in one query for the whole queue. The card's Approve warns
 * with it at Pending review, as the viewer does.
 *
 * @return array<int, int> progress id => count
 */
function note_checks_unconfirmed_counts(PDO $pdo, array $progressIds): array {
    $ids = array_values(array_filter(array_map('intval', $progressIds), fn($i) => $i > 0));
    if (!$ids || !note_checks_available($pdo)) return [];
    try {
        $q = $pdo->query('SELECT k.progress_id, COUNT(*) AS n FROM review_note_checks k
                            JOIN ticket_comments c ON c.id = k.comment_id
                           WHERE k.closed_at IS NULL AND k.sup_at IS NULL
                             AND k.progress_id IN (' . implode(',', $ids) . ')
                           GROUP BY k.progress_id');
        $out = [];
        foreach ($q as $r) $out[(int)$r['progress_id']] = (int)$r['n'];
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}
