<?php
// Franky, to watch: a show's shots back to back, for everybody on the show.
//
// David, 2026-12-24: "let's also replicate or make available the access to the
// franky for all the artists, I'm thinking on including a big button at the top
// of the spell screen". Franky lives on Reviews (David, 2026-12-17), which artists
// must not reach, so this is its own small page around the SAME timeline and
// player: includes/franky.php, includes/franky_view.php, assets/franky.js.
//
// ⚠ WATCH ONLY. Play, scrub, the pickers and opening a saved Franky. No Save, no
// Delete, no review viewer and no Export video, on screen ($fWatch below) or on
// the server: this page takes no POST at all, and franky_save() and
// franky_save_delete() ask franky_may_save() whoever calls them.
//
// ⚠ WHICH SHOWS is franky_shows(), scoped by visible_project_ids() like Spell and
// attachment.php. ?show= is checked against it here, not trusted from the picker.
//
// Who may open it: the 'franky' switch (includes/features.php, Users → Access).

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/franky.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET');
    exit('This page is for watching: nothing is saved here.');
}

// Reviewers have the full Franky, with Save and Review this shot, on Reviews. The
// button on Spell is the same for everybody, so they are sent on to theirs.
if (franky_may_save()) {
    $keep = array_filter(array_intersect_key($_GET, array_flip(['show', 'fdept', 'ep', 'save'])), 'is_scalar');
    header('Location: review.php?' . http_build_query(['tab' => 'franky'] + $keep));
    exit;
}

['fShows' => $fShows, 'fShow' => $fShow, 'fDept' => $fDept, 'fEp' => $fEp, 'franky' => $franky,
 'fSaves' => $fSaves, 'fSaved' => $fSaved, 'fRefused' => $fRefused] = franky_page_state($pdo, $_GET);
if ($fRefused) {
    flash('err', 'That show is not one of yours. You can watch the shows you are on.');
}
$fWatch = true;

$pageTitle = 'Franky';
require __DIR__ . '/includes/header.php';
?>

<h2 class="wizard-title">Franky</h2>
<?php if (feature_on('spell')): ?>
  <p class="small"><a href="spell.php<?= $fShow ? '?project=' . (int)$fShow : '' ?>">← Back to Spell</a></p>
<?php endif; ?>

<?php require __DIR__ . '/includes/franky_view.php'; ?>
</div>
</body></html>
