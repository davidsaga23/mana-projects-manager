<?php
// The light half of reviews: who reviews what, and how many tasks wait on them.
//
// ⚠ KEPT APART FROM includes/review.php because the top bar loads it on EVERY
// page (the Reviews button and its count). That file pulls in Spell's whole
// library; this one only needs auth.php, which every page has already loaded,
// and studio.php, which is functions only.

require_once __DIR__ . '/studio.php';

// The two stages, by status NAME (David, 2026-10-27). See includes/review.php.
const REVIEW_STAGES = [
    'supervisor' => ['from' => 'pending review',   'to' => 'ready for review', 'label' => 'Supervisor review'],
    'final'      => ['from' => 'ready for review', 'to' => 'complete',         'label' => 'Final review'],
];

/**
 * Other spellings of a stage's status name (David, 2026-11-20 renamed Ready for
 * review to "Ready for approval" and Completed to "Approved"). Kept HERE, not
 * read from REQUIRED_STATUS_NAMES, because the top bar loads this file on every
 * page and statuses.php is not always loaded with it.
 */
const REVIEW_NAME_ALIASES = [
    'pending review'   => ['pending review'],
    'ready for review' => ['ready for review', 'ready for approval'],
    'complete'         => ['complete', 'completed', 'approved'],
];

/** Every spelling that counts as this stage status name. */
function review_name_spellings(string $name): array {
    return REVIEW_NAME_ALIASES[$name] ?? [$name];
}

/** A status name as compared here: lower case, single spaces. */
function review_norm(string $name): string {
    return strtolower(trim(preg_replace('/\s+/', ' ', $name)));
}

/**
 * Which queue is this account's? THE STUDIO'S RULES (David, 2026-10-29):
 *   1. a new version up       → Pending review     (board_version.php)
 *   2. Production or a supervisor approves → Ready for review
 *   3. Jorik / Tim approve    → Complete           (admins: the final stage)
 *   4. the client approves    → Final, set by hand for now
 * So admins review last, and Production (editors) review FIRST, beside the
 * supervisors. Anybody else reviews nothing, and gets no button.
 */
function review_stage(): ?string {
    if (is_admin()) return 'final';
    // "Reviews" switched off for this account (Users → Access, migration 077):
    // no button, no queue, and review.php refuses the page.
    if (function_exists('feature_on') && !feature_on('reviews')) return null;
    if (can_edit() || is_supervisor()) return 'supervisor';
    return null;
}

/**
 * Every stage this account reviews, in pipeline order. Admins see BOTH (David,
 * 2026-10-29, finding a Pending review version missing from his Reviews:
 * "let's do that and show both"), so work on a show with no supervisor is
 * never waiting on nobody. Production and supervisors have the first only.
 */
function review_stages(): array {
    $stage = review_stage();
    if ($stage === 'final') return ['supervisor', 'final'];
    return $stage ? [$stage] : [];
}

/**
 * THE THREE TABS OF REVIEWS (David, 2026-11-20):
 *   "1. Pending approvals: This is meant for Jorik or Tim and it should only include the
 *    Pending approval status (formerly Ready for review)
 *    2. Supervisor approvals: This one is meant for the supervisors with the Pending
 *    review status
 *    3. Approved: this will have all the versions with Approved or Final status."
 * and who sees which: "Supervisors can access only Supervisor approvals and approved.
 * Production can see them all. Admins can see them all. Artists and others can't see
 * the review button at all."
 *
 * ⚠ SEEING A TAB IS NOT APPROVING ON IT. Production sees Pending approvals but only
 * looks (David, same day, asked: "Look only"): the Approve and Retake buttons follow
 * review_stages(), which still gives Production the supervisor stage only, and
 * review_apply() refuses the rest. The keys of the first two are REVIEW_STAGES keys.
 */
const REVIEW_TABS = [
    'final'      => 'Pending approvals',
    'supervisor' => 'Supervisor approvals',
    'approved'   => 'Approved',
];

/** The statuses the Approved tab lists: Approved (once Complete/Completed) and Final. */
const REVIEW_APPROVED_NAMES = ['approved', 'complete', 'completed', 'final'];

/** Which tabs this account sees, in order. Empty: no Reviews at all. */
function review_tabs(): array {
    if (review_stage() === null) return [];
    if (is_admin() || can_edit()) return array_keys(REVIEW_TABS);
    return ['supervisor', 'approved'];
}

/** The status names (normalised) that put a task on tab $tab. */
function review_tab_names(string $tab): array {
    if ($tab === 'approved') return REVIEW_APPROVED_NAMES;
    return isset(REVIEW_STAGES[$tab]) ? review_name_spellings(REVIEW_STAGES[$tab]['from']) : [];
}

/** The statuses ("from") that put a task in this account's queue. */
function review_from_names(): array {
    $out = [];
    foreach (review_stages() as $k) {
        foreach (review_name_spellings(REVIEW_STAGES[$k]['from']) as $n) $out[] = $n;
    }
    return array_values(array_unique($out));
}

/**
 * The shows this account can review on: the same set Spell offers
 * (board_projects()), written here so the top bar need not load Spell.
 */
function review_project_ids(PDO $pdo): array {
    static $ids = null;
    if ($ids !== null) return $ids;
    try {
        $rows = $pdo->query(
            "SELECT id FROM projects WHERE status IN ('setup', 'signoff', 'active', 'on_hold')"
            . studio_exclude_sql($pdo, '')
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return $ids = [];
    }
    $rows = array_map('intval', $rows);
    $allowed = visible_project_ids($pdo);
    if ($allowed !== null) {
        $ok = array_flip(array_map('intval', $allowed));
        $rows = array_values(array_filter($rows, fn($id) => isset($ok[$id])));
    }
    return $ids = $rows;
}

/** How many tasks wait on this account. Never throws: chrome must not take a page down. */
function review_count(PDO $pdo): int {
    static $n = null;
    if ($n !== null) return $n;
    $from = review_from_names();
    $ids = $from ? review_project_ids($pdo) : [];
    if (!$ids) return $n = 0;
    try {
        $q = $pdo->prepare(
            'SELECT COUNT(*) FROM progress pr JOIN statuses st ON st.id = pr.status_id
              WHERE pr.project_id IN (' . implode(',', $ids) . ')
                AND LOWER(TRIM(st.name)) IN (' . implode(',', array_fill(0, count($from), '?')) . ')'
        );
        $q->execute($from);
        return $n = (int)$q->fetchColumn();
    } catch (PDOException $e) {
        return $n = 0;
    }
}
