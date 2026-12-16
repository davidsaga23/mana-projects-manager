<?php
// Saying something about one task on the Board.
//
// David, 2026-10-22: "let's also add a comments section tab between details and
// activity" — then, when this was about to grow its own comment table, "those
// comments are the ones that currently live under my tasks, they're the exact
// same just displayed in this context too", and "remember to have the option to
// create threads".
//
// ⚠ IT RETURNS MARKUP, NOT JSON, for the same reason board_task.php does: the
// answer to a post is the comments pane, re-rendered by the very function that
// drew it a moment ago. A reply's indent, a highlighted mention and the empty
// state are written once, in board_comments_html(), and this endpoint is forty
// lines of plumbing rather than a second renderer in JavaScript.
//
// ⚠ ANYBODY WHO CAN LOG IN MAY POST HERE. Every other write on the board is
// Production's; this one is not, and that is deliberate — see board_task.php.
// What is still enforced: the show has to be one this account can see, and the
// step and item have to be that show's, both of which board_task_detail()
// settles before a word is stored.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/board.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/digest.php';   // digest_told_sentence(): who will hear of an @
require_once __DIR__ . '/includes/uploads.php';  // files on a comment (migration 061)
require_login();

header('Content-Type: text/html; charset=utf-8');

$projectId = (int)($_POST['project_id'] ?? 0);
$stepId    = (int)($_POST['step_id'] ?? 0);
$itemKey   = trim((string)($_POST['item_key'] ?? ''));
$body      = (string)($_POST['body'] ?? '');
$parentId  = (int)($_POST['parent_id'] ?? 0) ?: null;

/** A line of red, on its own, when there is nothing to re-render. */
function board_comment_fail(string $why): void {
    echo '<p class="err">' . e($why) . '</p>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') board_comment_fail('This endpoint only accepts POST.');

// Scoped like the board itself: a show this account cannot see is a show it
// cannot comment on either.
$allowed = false;
foreach (board_projects($pdo) as $p) if ((int)$p['id'] === $projectId) $allowed = true;

// Does this step really apply to this item on this show? board_task_detail()
// asks every one of those questions and returns null on the first no.
$detail = $allowed ? board_task_detail($pdo, $projectId, $stepId, $itemKey) : null;
if (!$detail) board_comment_fail('That task is not one this screen can comment on.');

$crew = board_mentionable($pdo, $projectId);   // who a comment can name
$mayPost = !preview_blocks_saving();
if (!$mayPost) board_comment_fail('Nothing saves while you are previewing a role.');

$pq = $pdo->prepare('SELECT code, name FROM projects WHERE id = ?');
$pq->execute([$projectId]);
$project = $pq->fetch() ?: ['code' => '', 'name' => ''];

$userId = (int)($_SESSION['user_id'] ?? 0);
$said = '';
$bad  = '';

// --- edit a comment -----------------------------------------------------------
//
// David, 2026-12-02: "let's also include an edit button for the comments for
// the people that send that comment". Only the author: an admin may delete a
// comment but never put words in somebody else's mouth. Scoped like delete:
// the comment must hang on THIS task. The @names are read again from the new
// text, and anybody named for the FIRST time gets their bell, as they would
// have if the comment had said it from the start; people already named are
// not rung twice.
if (isset($_POST['edit_comment'])) {
    $cid = (int)$_POST['edit_comment'];
    $pid = board_task_progress_id($pdo, $projectId, $stepId, $itemKey);
    $com = null;
    try {
        $q = $pdo->prepare('SELECT c.id, c.user_id, c.body,
                                   (SELECT COUNT(*) FROM ticket_attachments a WHERE a.comment_id = c.id) AS files
                              FROM ticket_comments c WHERE c.id = ? AND c.progress_id = ?');
        $q->execute([$cid, (int)$pid]);
        $com = $q->fetch();
    } catch (PDOException $e) {
        // Before migration 061 there is no attachments table to count.
        $q = $pdo->prepare('SELECT id, user_id, body, 0 AS files FROM ticket_comments WHERE id = ? AND progress_id = ?');
        $q->execute([$cid, (int)$pid]);
        $com = $q->fetch();
    }
    $new = trim(str_replace("\r\n", "\n", $body));
    if (!$com || !$pid) {
        $bad = 'That comment is already gone.';
    } elseif ((int)$com['user_id'] !== $userId || $userId <= 0) {
        $bad = 'You can only edit comments you wrote yourself.';
    } elseif ($new === '' && (int)$com['files'] === 0) {
        $bad = 'A comment cannot be empty. Delete it instead if it is no longer needed.';
    } elseif (mb_strlen($new) > 10000) {
        $bad = 'That is too long for one comment.';
    } else {
        // A comment that is only a file keeps the placeholder the bell reads.
        $save = $new === '' ? '(attachment)' : $new;
        $pdo->prepare('UPDATE ticket_comments SET body = ? WHERE id = ?')->execute([$save, $cid]);

        $before = [];
        if (ticket_mentions_available($pdo)) {
            $mq = $pdo->prepare('SELECT crew_id FROM ticket_mentions WHERE comment_id = ?');
            $mq->execute([$cid]);
            $before = array_map('intval', $mq->fetchAll(PDO::FETCH_COLUMN));
        }
        $mentions = ticket_parse_mentions($save, $crew);
        ticket_save_mentions($pdo, $cid, $mentions);

        $me = (int)(effective_crew_id($pdo) ?? 0);
        $fresh = array_values(array_diff(array_map('intval', array_keys($mentions)), $before, [$me]));
        if ($fresh) {
            try {
                notify_add($pdo, $fresh, [
                    'kind'        => 'mention',
                    'actor'       => current_user_display(),
                    'summary'     => trim(trim((string)$detail['step']['name']) . ' on '
                                        . trim((string)$detail['item']['name']), ' on '),
                    'project_id'  => $projectId,
                    'step_id'     => $stepId,
                    'item_key'    => $itemKey,
                    'progress_id' => (int)$pid,
                    'comment_id'  => $cid,
                ], $me);
            } catch (Throwable $e) {
                error_log('[Anima bell] edited comment: ' . $e->getMessage());
            }
        }
        $said = 'Comment updated.' . ($fresh ? ' Anybody newly named has been told (bell).' : '');
    }
    ?>
    <?php if ($bad !== ''): ?><p class="err"><?= e($bad) ?></p><?php endif; ?>
    <?php if ($said !== ''): ?><p class="ok small"><?= e($said) ?></p><?php endif; ?>
    <?= board_comments_html($pdo, $projectId, $stepId, $itemKey, $mayPost, $crew) ?>
    <?php
    exit;
}

// --- delete a comment ---------------------------------------------------------
//
// David, 2026-10-29: "let's add a delete button for comments, only who posted
// and admin can delete those". Scoped exactly like a file below: the comment
// must hang on THIS task, which the request already proved is on a show you
// can see.
//
// ⚠ REPLIES GO WITH IT, by the foreign key (migration 039: "orphaned replies to
// a question nobody can read are worse than losing both"). So a reply written
// by SOMEBODY ELSE stops the author: deleting your own question must not take
// their answer. An admin may, and is told how many replies go with it. Its
// files are removed from the server first, while their stored names are still
// readable; the rows, mentions and bell entries go by cascade.
if (isset($_POST['delete_comment'])) {
    $cid = (int)$_POST['delete_comment'];
    $pid = board_task_progress_id($pdo, $projectId, $stepId, $itemKey);
    $q = $pdo->prepare('SELECT id, user_id FROM ticket_comments WHERE id = ? AND progress_id = ?');
    $q->execute([$cid, (int)$pid]);
    $com = $q->fetch();
    if (!$com || !$pid) {
        $bad = 'That comment is already gone.';
    } elseif (!is_admin() && ((int)$com['user_id'] !== $userId || $userId <= 0)) {
        $bad = 'You can only delete comments you wrote yourself.';
    } else {
        $rq = $pdo->prepare('SELECT id, user_id FROM ticket_comments WHERE parent_id = ?');
        $rq->execute([$cid]);
        $replies = $rq->fetchAll();
        $others = array_filter($replies, fn($r) => (int)$r['user_id'] !== $userId);
        if ($others && !is_admin()) {
            $bad = 'Somebody has replied to this, so it can only be deleted by an administrator.';
        } else {
            $ids = array_merge([$cid], array_map(fn($r) => (int)$r['id'], $replies));
            $fq = $pdo->prepare('SELECT stored_name FROM ticket_attachments WHERE comment_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $fq->execute($ids);
            foreach ($fq->fetchAll(PDO::FETCH_COLUMN) as $stored) {
                @unlink(upload_dir_path() . '/' . basename((string)$stored));
            }
            $pdo->prepare('DELETE FROM ticket_comments WHERE id = ?')->execute([$cid]);
            $said = $replies
                ? 'Comment deleted, with ' . count($replies) . ' repl' . (count($replies) === 1 ? 'y' : 'ies') . '.'
                : 'Comment deleted.';
        }
    }
    ?>
    <?php if ($bad !== ''): ?><p class="err"><?= e($bad) ?></p><?php endif; ?>
    <?php if ($said !== ''): ?><p class="ok small"><?= e($said) ?></p><?php endif; ?>
    <?= board_comments_html($pdo, $projectId, $stepId, $itemKey, $mayPost, $crew) ?>
    <?php
    exit;
}

// --- take one file off a comment -------------------------------------------
//
// Scoped by the COMMENT it hangs on, and that comment by the task this request
// already proved belongs to a show you can see — so an attachment id from
// another show matches nothing. Yours to remove, or an admin's, the same rule
// the ticket screen keeps.
if (isset($_POST['delete_attachment'])) {
    $aid = (int)$_POST['delete_attachment'];
    $pid = board_task_progress_id($pdo, $projectId, $stepId, $itemKey);
    $q = $pdo->prepare(
        'SELECT a.id, a.stored_name, a.uploaded_by
           FROM ticket_attachments a
           JOIN ticket_comments c ON c.id = a.comment_id
          WHERE a.id = ? AND c.progress_id = ?'
    );
    $q->execute([$aid, (int)$pid]);
    $att = $q->fetch();
    if (!$att) {
        $bad = 'That file is already gone.';
    } elseif (!is_admin() && (int)$att['uploaded_by'] !== $userId) {
        $bad = 'You can only remove files you attached yourself.';
    } else {
        // The file first, while its stored name is still readable, then the row.
        @unlink(upload_dir_path() . '/' . basename((string)$att['stored_name']));
        $pdo->prepare('DELETE FROM ticket_attachments WHERE id = ?')->execute([$aid]);
        $said = 'File removed.';
    }
    ?>
    <?php if ($bad !== ''): ?><p class="err"><?= e($bad) ?></p><?php endif; ?>
    <?php if ($said !== ''): ?><p class="ok small"><?= e($said) ?></p><?php endif; ?>
    <?= board_comments_html($pdo, $projectId, $stepId, $itemKey, $mayPost, $crew) ?>
    <?php
    exit;
}

$files = isset($_FILES['attachments']) ? normalize_files_array($_FILES['attachments']) : [];
$hasFiles = (bool)array_filter($files, fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);

try {
    [$commentId, $said] = board_comment_add(
        $pdo, $projectId, $stepId, $itemKey, $body, $parentId, $userId,
        [
            'step_name'    => (string)$detail['step']['name'],
            'item_name'    => (string)$detail['item']['name'],
            'project_code' => (string)$project['code'],
            'project_name' => (string)$project['name'],
        ],
        $hasFiles
    );

    // ⚠ AFTER THE COMMENT, because the file hangs off it — and with no ticket,
    // which migration 061 made legal. save_ticket_attachments() reports every
    // file it refused and why: a 40 MB video that silently vanishes looks
    // exactly like one that worked.
    if ($hasFiles) {
        $res = save_ticket_attachments($pdo, $files, 0, $commentId, $userId);
        if ($res['saved'])  $said .= ' ' . $res['saved'] . ' file(s) attached.';
        if ($res['errors']) $said .= ' ' . implode(' ', $res['errors']);
    }
} catch (Throwable $e) {
    $bad = $e->getMessage();
}
?>
<?php if ($bad !== ''): ?><p class="err"><?= e($bad) ?></p><?php endif; ?>
<?php if ($said !== ''): ?><p class="ok small"><?= e($said) ?></p><?php endif; ?>
<?= board_comments_html($pdo, $projectId, $stepId, $itemKey, $mayPost, $crew) ?>
