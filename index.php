<?php
// Project list — the platform's front door.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/studio.php';  // the Studio is filtered out below
require_once __DIR__ . '/includes/kickoff.php'; // setup -> active goes through a sign-off
require_login();

// realm.anima-mana.com is pointed at this same folder (David, 2026-11-12), so
// the logins, the people and the database are shared with no copy of anything.
// On that address the front door is the Realm, not the project list.
//
// ⚠ ONLY WHILE THE SWITCH IS ON for this account. realm.php sends anybody
// without it back here, and without this check the two would hand the browser
// back and forth for ever. ?anima=1 is the way to the project list from there.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['anima'])
    && stripos((string)($_SERVER['HTTP_HOST'] ?? ''), 'realm.') === 0
    && function_exists('feature_on') && feature_on('realm')) {
    header('Location: realm.php');
    exit;
}

// The values the `projects.status` ENUM allows. Listed once and used by both the
// form and the check that reads it back, because a dropdown offering a value the
// column would reject is a save that fails for no visible reason.
//
// 'archived' arrives with migration 027 and is offered only once that has run —
// the screen keeps working on an un-migrated database instead of writing a value
// the column would refuse.
//
// 'postmortem' arrives with migration 044 and is gated the same way, for the
// same reason (David, 2026-10-08): a dropdown offering it on a database that
// has not been migrated yet would be a save that fails for no visible reason.
//
// ORDER MATTERS IN THIS ARRAY — it is the order of the dropdown, and the
// dropdown is where the lifecycle is explained to whoever is reading it:
// setup → active → on hold → wrapped → postmortem → archived. Appending
// 'postmortem' after 'archived' would put the official wrap-up before the
// meeting it is supposed to follow.
$canArchive    = enum_has_value($pdo, 'projects', 'status', 'archived');
$canPostmortem = enum_has_value($pdo, 'projects', 'status', 'postmortem');
//
// 'signoff' arrives with migration 111 (David, 2026-12-01), between setup and
// active because that is where it happens: frozen and waiting for the first
// kick-off sign-off. Choosing it opens the sign-off pop-up; it is never a
// plain save. Gated like the two above.
$canSignoff    = kickoff_signoff_status_ready($pdo);
$statuses      = $canSignoff ? ['setup', 'signoff', 'active', 'on_hold', 'wrapped']
                             : ['setup', 'signoff', 'active', 'on_hold', 'wrapped'];
if ($canPostmortem) $statuses[] = 'postmortem';
if ($canArchive)    $statuses[] = 'archived';

// Archived projects are OUT of the list rather than greyed in it — the point of
// archiving is that the front door stops showing them. ?archived=1 brings them
// back, and the count below is always drawn so nothing is hidden silently.
//
// ⚠ POSTMORTEM IS NOT HIDDEN, and that is the whole point of it (David,
// 2026-10-08). A show waiting on its postmortem meeting is a show somebody
// still owes something on, so it stays on the front door where it can be
// chased. Only archiving — the official wrap-up — takes a show off this list.
// Hiding postmortem here would drop it off every list in the app at once,
// which is exactly the quietly-empty screen this codebase keeps paying for.
$showArchived = isset($_GET['archived']);

// ---------------------------------------------------------------------------
// EDITING A PROJECT FROM THE LIST — status, name, and deletion.
//
// Here rather than on a settings screen because these are the three things you
// want when looking at all the shows at once: this one has wrapped, that one is
// misspelt, that one was a test (David, 2026-08-31).
//
// No read-only check in this block: require_login() refuses a POST from a
// view-only account for every page, so by the time this runs the caller can
// write. See includes/auth.php.
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['project_id'] ?? 0);
    try {
        $stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
        $stmt->execute([$id]);
        $project = $stmt->fetch();
        if (!$project) throw new RuntimeException('That project no longer exists.');

        if ($action === 'set_status') {
            $status = (string)($_POST['status'] ?? '');
            if (!in_array($status, $statuses, true)) {
                throw new RuntimeException('That is not a status this app recognises.');
            }
            // ONCE SIGNED OFF, NO GOING BACK TO SETUP (David, 2026-10-19). Setup is
            // where the kick-off data is set; the approved snapshot and the
            // starting estimate are the record of "how it started". Letting a
            // signed-off project return to setup would put that original record
            // back within reach of being changed, so it is refused — pause it with
            // On hold instead. The dropdown also drops the setup option for these.
            if ($status === 'setup' && $project['status'] !== 'setup'
                && kickoff_ready($pdo) && kickoff_approved($pdo, $id) !== null) {
                throw new RuntimeException('"' . $project['name'] . '" has already been signed off, so it cannot '
                    . 'go back to setup: that is where its starting data was frozen, and the kick-off is what the '
                    . 'postmortem compares the finished show against. Put it on hold instead if you need to pause it.');
            }
            // MOVING A PROJECT TO ACTIVE IS NOT A PLAIN DROPDOWN CHANGE the first
            // time (David, 2026-10-16; broadened to any prior status 2026-10-19).
            // It opens the kick-off sign-off: the project is put in setup if it
            // was not already, frozen, and the people who sign off are asked; it
            // turns active once they have all approved. kickoff_should_prompt()
            // keeps this to the first activation, so a show that is already signed
            // off and comes back from On hold is a plain change. &send=1 opens the
            // signer pop-up straight away. Before migration 049 the old one-click
            // change stands.
            //
            // SIGN-OFF (David, 2026-12-01). Choosing Sign-off is how a project is
            // sent for its first sign-off: it opens the same pop-up, and the
            // status only changes when the pop-up is sent (Cancel leaves it in
            // Setup). Leaving Sign-off for Setup withdraws the request and tells
            // the people asked; it can't be made Active by hand while it waits,
            // since it turns active by itself once everybody has approved.
            $kickOpen = kickoff_ready($pdo) ? kickoff_current($pdo, $id) : null;
            if ($kickOpen && !in_array($kickOpen['state'], ['pending', 'changes_requested'], true)) $kickOpen = null;
            if ($project['status'] === 'signoff' && $status === 'setup') {
                if ($kickOpen) {
                    foreach (kickoff_reopen($pdo, $project, $kickOpen) as $m) flash('ok', $m);
                }
                $pdo->prepare("UPDATE projects SET status = 'setup' WHERE id = ?")->execute([$id]);
                flash('ok', '"' . $project['name'] . '" is back in setup and can be edited again.');
                header('Location: index.php');
                exit;
            }
            if ($project['status'] === 'signoff' && $status === 'active' && kickoff_approved($pdo, $id) === null) {
                throw new RuntimeException('"' . $project['name'] . '" is waiting for sign-off. It turns active by '
                    . 'itself once everybody asked has approved; see where it stands on its Kick-off page.');
            }
            if ($status === 'signoff' && $project['status'] !== 'signoff') {
                if (kickoff_approved($pdo, $id) !== null) {
                    throw new RuntimeException('"' . $project['name'] . '" has already been signed off. To have a '
                        . 're-plan approved, send it from its Kick-off page; the project keeps its status meanwhile.');
                }
                // Already frozen and waiting (sent before Sign-off existed):
                // the status just catches up with it.
                if ($kickOpen && $kickOpen['state'] === 'pending' && kickoff_kind($kickOpen) !== 'replan') {
                    $pdo->prepare("UPDATE projects SET status = 'signoff' WHERE id = ?")->execute([$id]);
                    flash('ok', '"' . $project['name'] . '" is waiting for sign-off.');
                    header('Location: index.php');
                    exit;
                }
                if (!kickoff_should_prompt($pdo, $project, $status)) {
                    throw new RuntimeException('Only a project in setup or on hold can be sent for sign-off.');
                }
            }
            if (kickoff_should_prompt($pdo, $project, $status)) {
                if ($project['status'] !== 'setup') {
                    $pdo->prepare("UPDATE projects SET status = 'setup' WHERE id = ?")->execute([$id]);
                }
                header('Location: kickoff.php?project=' . $id . '&send=1');
                exit;
            }
            $pdo->prepare('UPDATE projects SET status = ? WHERE id = ?')->execute([$status, $id]);
            flash('ok', sprintf('"%s" is now %s.',
                                $project['name'], project_status_label($status)));

        } elseif ($action === 'rename') {
            // The name is part of what a kick-off freezes (David, 2026-10-16).
            if (kickoff_ready($pdo) && ($k = kickoff_current($pdo, $id)) && $k['state'] === 'pending') {
                throw new RuntimeException('This project is frozen while its kick-off waits for sign-off, '
                    . 'so it cannot be renamed. Withdraw the request on the Kick-off page first.');
            }
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') throw new RuntimeException('A project needs a name.');
            if (mb_strlen($name) > 255) {
                throw new RuntimeException('That name is longer than the 255 characters the column holds.');
            }
            // The CODE is deliberately not editable here. It is stamped into
            // exported filenames and spreadsheets that are already out with
            // people, so changing it renames the show's history rather than the
            // show. Rare enough to be worth doing deliberately elsewhere.
            $pdo->prepare('UPDATE projects SET name = ? WHERE id = ?')->execute([$name, $id]);
            flash('ok', sprintf('Renamed to "%s".', $name));

        } elseif ($action === 'delete') {
            // ---- THE DESTRUCTIVE ONE -------------------------------------
            //
            // Admin only, and not merely as a matter of seniority: the finance
            // check below runs through can_see_money(), which IS is_admin(). An
            // editor could not verify what they were about to orphan, and a
            // delete that cannot check is a delete that must not happen.
            if (!is_admin()) {
                throw new RuntimeException('Deleting a project is an administrator action.');
            }

            // Typing the code, not clicking OK. A confirm dialog is dismissed by
            // reflex; a code has to be read off the row you meant.
            $typed = trim((string)($_POST['confirm_code'] ?? ''));
            if ($typed === '' || strcasecmp($typed, (string)$project['code']) !== 0) {
                throw new RuntimeException(sprintf(
                    'Nothing was deleted. To delete "%s", type its code, %s, in the box.',
                    $project['name'], $project['code']));
            }

            // Loaded here rather than at the top of the file: finance.php pulls
            // in five more modules, and the front door should not pay for that
            // on every page view to support one rare action.
            require_once __DIR__ . '/includes/finance.php';
            $fin = project_finance_footprint($id);

            if (!$fin['reachable']) {
                throw new RuntimeException(
                    'The finance database is configured but would not open, so there is no way to '
                  . 'tell whether this project has a budget or invoices on that side. Nothing was '
                  . 'deleted, that is the safe answer to a question that could not be asked.');
            }

            if ($fin['total'] > 0) {
                $bits = [];
                if ($fin['budget'])   $bits[] = 'an agreed budget';
                if ($fin['invoices']) $bits[] = $fin['invoices'] . ' invoice'
                                              . ($fin['invoices'] === 1 ? '' : 's');
                if ($fin['expenses']) $bits[] = $fin['expenses'] . ' recorded expense'
                                              . ($fin['expenses'] === 1 ? '' : 's');
                if ($fin['quotes'])   $bits[] = $fin['quotes'] . ' hiring quote'
                                              . ($fin['quotes'] === 1 ? '' : 's');
                throw new RuntimeException(sprintf(
                    '"%s" still has %s in the finance database, which lives on a separate '
                  . 'connection this delete cannot reach. Those rows would outlive the project '
                  . 'and nothing left would explain them. Clear them under Finance management '
                  . 'first, or set the project to archived and keep the record.',
                    $project['name'], implode(', ', $bits)));
            }

            // Everything in the production database goes with it: all twenty
            // tables carrying project_id are ON DELETE CASCADE, so shots,
            // assets, steps, schedule, crew slots, tickets and time logs are
            // removed by the database rather than by a list here that could
            // fall behind the schema.
            $pdo->prepare('DELETE FROM projects WHERE id = ?')->execute([$id]);
            flash('ok', sprintf('Deleted "%s" (%s) and everything recorded against it.',
                                $project['name'], $project['code']));

        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: index.php');
    exit;
}

// A literal built from a boolean, never from input.
// ⚠ TWO CONDITIONS, BUILT AS A LIST. This was a single ternary producing
// either "WHERE ..." or "", and bolting the Studio filter onto either end would
// have been a syntax error in one of the two branches - the one nobody opens
// while testing. Built as a list, neither branch can be the broken one.
//
// The Studio is a project row that is not a show (migration 045). It is kept off
// this page because an entry with no delivery date and 0% progress sitting among
// the shows is precisely what the 2026-10-07 decision predicted a pseudo-project
// would do. See includes/studio.php for every screen that filters it.
$projWhere = [];
if ($canArchive && !$showArchived) $projWhere[] = "p.status <> 'archived'";
if (studio_available($pdo))        $projWhere[] = 'p.is_studio = 0';
// PER-USER VISIBILITY (David, 2026-10-21): a scoped role (artist / supervisor)
// sees only the shows it is staffed on; admin and Production see everything and
// this adds nothing. Empty for a see-all role, so the list is unchanged for them.
$visSql = visible_projects_sql($pdo, 'p.id');
if ($visSql !== '') $projWhere[] = $visSql;
$whereArchived = $projWhere ? 'WHERE ' . implode(' AND ', $projWhere) : '';

$projects = $pdo->query(
    "SELECT p.*,
            (SELECT COUNT(*) FROM shots s WHERE s.project_id = p.id)  AS shot_count,
            (SELECT COUNT(*) FROM assets a WHERE a.project_id = p.id) AS asset_count,
            (SELECT COUNT(*) FROM pipeline_steps ps WHERE ps.project_id = p.id) AS step_count,
            (SELECT setting_value FROM project_settings st
              WHERE st.project_id = p.id AND st.setting_key = 'wizard_step') AS wizard_step
     FROM projects p
     {$whereArchived}
     ORDER BY FIELD(p.status, 'active','setup','signoff','on_hold','wrapped','postmortem','archived'),
              p.created_at DESC"
)->fetchAll();

// HEAD COUNT (David, 2026-11-17: "let's add here another column with the head
// count for each project"). The CREW column beside it was removed the same day
// (David: "let's delete the crew then"): it counted every crew_projects row,
// placeholders and teams included, and read as a second, larger head count.
//
// Not the same number as CREW, on purpose. CREW counts every crew_projects row,
// and those rows include the placeholder slots ("Animation 02", migration 012)
// that exist so a show can be planned before anyone is hired, plus team rows
// (is_team) that stand for a group rather than a person. On a show still being
// staffed most of CREW is empty slots. HEAD COUNT is the people: real, distinct
// persons (not a slot, not a team), still active in the studio, whose
// engagement on this show has not ended. Somebody booked to start later counts:
// they are on the show, just not yet in. Somebody whose end date has passed
// does not: they were on it.
//
// ONE grouped query for the whole list, like the progress figures below, not a
// subquery per row. The end-date test is only added when migration 024's
// column exists, so the page works (counting without dates) on a database that
// never ran it. Any failure leaves the column blank rather than breaking the
// list: a missing number is better than a missing projects page.
//
// ⚠ THE RULE IS head_count_where_sql() (includes/project_lists.php, 2026-11-17),
// the same WHERE the list a click on the number opens is read with, so the list
// is always as long as the number.
require_once __DIR__ . '/includes/project_lists.php';
$headCounts = [];
try {
    $hcRows = $pdo->query(
        'SELECT cp.project_id, COUNT(DISTINCT c.id) AS n
           FROM crew_projects cp
           JOIN crew c ON c.id = cp.crew_id
          WHERE ' . head_count_where_sql($pdo) . '
          GROUP BY cp.project_id'
    )->fetchAll();
    foreach ($hcRows as $r) $headCounts[(int)$r['project_id']] = (int)$r['n'];
} catch (Throwable $e) {
    $headCounts = null;
}

// Drawn whether it is zero or not, so "there are none" and "they are hidden" are
// never the same picture.
// The count respects the same per-user scope as the list, so a scoped user is
// not told "Show archived (7)" about shows they could never open.
$visArchived = visible_projects_sql($pdo, 'id');
$archivedCount = $canArchive
    ? (int)$pdo->query("SELECT COUNT(*) FROM projects WHERE status = 'archived'"
                     . studio_exclude_sql($pdo, '')
                     . ($visArchived !== '' ? ' AND ' . $visArchived : ''))->fetchColumn()
    : 0;

// The progress figure on every row. THREE queries for the whole list, not
// dashboard_steps() once per project - see projects_overall_pct() for why that
// distinction matters and why the two cannot disagree.
//
// Loaded here rather than at the top of the file for the same reason finance.php
// is loaded inside the delete branch: dashboard.php pulls in pipeline.php and
// quota.php, and that is worth paying for a number on every row but would not be
// worth paying for a POST that redirects.
require_once __DIR__ . '/includes/dashboard.php';
$progressPct = projects_overall_pct($pdo, $projects);

// Which setup projects are waiting on a kick-off sign-off, for the line under
// their status. Empty before migration 049.
$kickoffReady     = kickoff_ready($pdo);
$kickoffOpen      = $kickoffReady ? kickoff_open_states($pdo) : [];
// Signed-off projects can't go back to setup (David, 2026-10-19), so the setup
// option is dropped from their status dropdown below.
$kickoffSignedOff = $kickoffReady ? kickoff_approved_ids($pdo) : [];

$pageTitle = 'Projects';
require __DIR__ . '/includes/header.php';
?>

<?php // THE one front door (David, 2026-08-17). Finance used to have a rival
      // list of these same projects reached from the top bar, so the first
      // choice the app asked for was one you could not answer yet. Both
      // managements now live INSIDE a project, on the switcher project_nav()
      // and finance_nav() share; what is left here is the portfolio-wide money
      // report, which is a report and not a second home. ?>
<?php // ONE PRIMARY, THREE SECONDARIES (David, 2026-09-02: buttons, not links).
      // Starting a show is the thing this screen is for; the other three are
      // ways of looking at what is already here. Four solid blue buttons would
      // say all four are equally the point, which is how a row of buttons stops
      // meaning anything.
      //
      // ORDER IS THE GROUPING (David, 2026-09-02). The first two are about THIS
      // list - add to it, and see what has left it. The last two lead away from
      // it. Nothing draws the divide; the order carries it. ?>
<div class="page-actions button-row">
  <a class="button" href="wizard.php">+ New project</a>
  <?php // Always drawn once there is anything archived, so a project that has
        // left the list can always be found again. A hidden thing with no way
        // back is indistinguishable from a deleted one. ?>
  <?php if ($archivedCount > 0 || $showArchived): ?>
    <a class="button secondary" href="index.php<?= $showArchived ? '' : '?archived=1' ?>"><?=
      $showArchived
        ? 'Hide archived'
        : 'Show archived (' . (int)$archivedCount . ')' ?></a>
  <?php endif; ?>
  <?php // No "My tasks" button here (David, 2026-11-06): it repeated the
        // My tasks link in the top bar, which every page already has. ?>
  <?php if (is_admin()): ?>
    <a class="button secondary" href="finance.php">Studio finances</a>
  <?php endif; ?>
</div>

<?php if (!$projects): ?>
  <div class="empty-state">
    <?php // "None" and "all of them are archived" are different sentences, and
          // saying the first when the second is true reads as data loss. ?>
    <?php if ($archivedCount > 0 && !$showArchived): ?>
      <h2>Nothing active</h2>
      <p>Every project is archived. Nothing has been deleted, they are just out of the way.</p>
      <p><a class="button" href="index.php?archived=1">Show the <?= (int)$archivedCount ?> archived</a></p>
    <?php else: ?>
      <h2>No projects yet</h2>
      <p>Set up your first one, it takes about five minutes and drives the schedule,
         the quotas and the reporting from there on.</p>
      <p><a class="button" href="wizard.php">Start a new project</a></p>
    <?php endif; ?>
  </div>
<?php else: ?>
  <table class="project-list">
    <tr>
      <th>Project code</th><th>Name</th><th>Type</th><th>Status</th>
      <th>Departments</th><th>Shots</th><th>Assets</th>
      <th title="Real people on the show: each counted once, no empty slots or teams, active, and not past their end date.">Head count</th><th>Delivery</th><th></th>
    </tr>
    <?php
    $countCell = function (int $pid, int $n, string $what): string {
        if ($n <= 0) return (string)$n;
        $src = 'project_count_list.php?project=' . $pid . '&what=' . $what;
        return '<button type="button" class="psi-count" data-src="' . e($src) . '" aria-expanded="false"'
             . ' title="See the ' . $n . ' ' . e($what) . '">' . $n . '</button>';
    };
    foreach ($projects as $p): $pid = (int)$p['id']; $pc = project_color($pdo, $pid); ?>
    <tr>
      <?php // The show's colour on its code (David, 2026-11-17), the same tag its pages carry. ?>
      <td><code class="proj-chip"<?= $pc !== '' ? ' style="--proj:' . e($pc) . '"' : '' ?>><?= e($p['code']) ?></code></td>
      <td><a href="project.php?id=<?= $pid ?>"><?= e($p['name']) ?></a></td>
      <td><?= e($p['type']) ?></td>
      <td>
        <?php // The dropdown KEEPS the badge's colour rather than becoming a
              // plain grey control: the list is read down the status column at a
              // glance, and turning four coloured pills into four identical
              // boxes would cost more than the click it saves. Same
              // submit-on-change pattern as the role picker on users.php. ?>
        <?php if (can_edit()): ?>
          <form method="post" class="status-form">
            <input type="hidden" name="action" value="set_status">
            <input type="hidden" name="project_id" value="<?= $pid ?>">
            <select name="status" onchange="this.form.submit()"
                    class="status-select status-<?= e($p['status']) ?>"
                    title="Change the status of <?= e($p['name']) ?>">
              <?php foreach ($statuses as $s):
                  // A signed-off project can't return to setup: the option is
                  // shown GREYED OUT rather than removed, so the rule is visible
                  // (David, 2026-10-19). Its own current status stays selectable.
                  $lockSetup = $s === 'setup' && $p['status'] !== 'setup' && isset($kickoffSignedOff[$pid]);
                  // Sign-off is only for a project not signed off yet, from setup or on
                  // hold (David, 2026-12-01); elsewhere it is greyed out the same way.
                  $lockSignoff = $s === 'signoff' && $p['status'] !== 'signoff'
                      && (isset($kickoffSignedOff[$pid]) || !in_array($p['status'], ['setup', 'on_hold'], true));
                  $lock = $lockSetup || $lockSignoff; ?>
                <option value="<?= e($s) ?>" <?= $p['status'] === $s ? 'selected' : '' ?> <?= $lock ? 'disabled' : '' ?>>
                  <?= e(project_status_label($s)) ?><?= $lock && isset($kickoffSignedOff[$pid]) ? ' (signed off)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </form>
        <?php else: ?>
          <span class="status status-<?= e($p['status']) ?>"><?= e(project_status_label($p['status'])) ?></span>
        <?php endif; ?>
        <?php if (isset($kickoffOpen[$pid]) && project_prelaunch($p)): ?>
          <a class="muted small status-note" href="kickoff.php?project=<?= $pid ?>"><?=
            $kickoffOpen[$pid] === 'pending' ? 'waiting for sign-off' : 'changes asked for' ?></a>
        <?php endif; ?>
      </td>
      <?php // Each count opens the list behind it (David, 2026-11-17: "can we make
            // these clickable to show the list of that count?"), from
            // project_count_list.php. A 0 stays plain text. ?>
      <td><?= $countCell($pid, (int)$p['step_count'], 'departments') ?></td>
      <td><?= $countCell($pid, (int)$p['shot_count'], 'shots') ?></td>
      <td><?= $countCell($pid, (int)$p['asset_count'], 'assets') ?></td>
      <td><?= $headCounts === null ? '&mdash;' : $countCell($pid, (int)($headCounts[$pid] ?? 0), 'people') ?></td>
      <td class="delivery"><?= e($p['delivery_date'] ?? '—') ?></td>
      <td class="row-actions">
        <?php // A FLEX ROW, not three inline links with a space between them.
              // Buttons touching each other read as one segmented control, and
              // the gap is what says they are three separate decisions. ?>
        <div class="cell-btns">
        <?php
        // THE PROGRESS CAPSULE. Every shot and asset through every step, as one
        // figure - the same headline the project's Overview leads with, out of
        // the same dashboard_overall().
        //
        // FIRST in the row and a FIXED WIDTH, both on purpose: the buttons after
        // it then start at the same x on every row, so a list can be clicked
        // down without the target moving. Right-aligned inside that width so the
        // digits line up as a column.
        //
        // ⚠ NOT COLOUR-CODED, and that is a decision rather than an omission. A
        // percentage on its own says nothing about health: 30% is fine in week
        // two and a catastrophe in the last week, and the app cannot tell which
        // from this number alone. Painting it green or red here would be a claim
        // the figure does not support. The fill shows the shape; the title says
        // the arithmetic; the Overview says whether it is a problem.
        $pr = $progressPct[$pid] ?? null;
        $pct = $pr['pct'] ?? null;
        ?>
        <?php if ($pct === null): ?>
          <span class="pct-cap pct-none" title="Nothing to count yet - this project has no departments, shots or assets.">&mdash;</span>
        <?php else: ?>
          <?php // The fill is a gradient on the pill itself rather than a second
                // element: one box, so it cannot drift out of line with the row
                // of buttons beside it at any font size. ?>
          <span class="pct-cap" style="--fill: <?= (float)$pct ?>%"
                title="<?= (int)$pr['approved'] ?> of <?= (int)$pr['applicable'] ?> tasks approved - every shot and asset through every department"><?= (int)$pct ?>%</span>
        <?php endif; ?>

        <?php if ($p['status'] === 'setup'): ?>
          <a class="row-btn row-btn-go" href="wizard.php?project=<?= $pid ?>&step=<?= max(1, (int)($p['wizard_step'] ?: 1)) ?>">Resume setup</a>
        <?php else: ?>
          <a class="row-btn row-btn-go" href="project.php?id=<?= $pid ?>">Open</a>
          <?php // Straight to the money side of the same show, for the admin who
                // came here to look at a budget. Opening the project first and
                // then switching works too — this saves the hop, it does not
                // replace the switcher. ?>
          <?php if (is_admin()): ?>
            <a class="row-btn" href="finance_project.php?project=<?= $pid ?>&tab=overview">Finance</a>
          <?php endif; ?>
          <?php // The postmortem's other half: how the show started, beside how
                // it ended (David, 2026-10-16). ?>
          <?php if ($p['status'] === 'postmortem' && $kickoffReady): ?>
            <a class="row-btn" href="kickoff.php?project=<?= $pid ?>&view=compare">Kick-off vs now</a>
          <?php endif; ?>
        <?php endif; ?>

        <?php // Renaming and deleting sit behind a disclosure, not out on the
              // row. They are occasional, and one of them is irreversible —
              // putting a delete control next to "Open" is how a row gets
              // removed by a misplaced click. ?>
        <?php if (can_edit()): ?>
          <details class="inline-actions project-edit">
            <summary class="row-btn">Edit</summary>

            <form method="post" class="inline-form">
              <input type="hidden" name="action" value="rename">
              <input type="hidden" name="project_id" value="<?= $pid ?>">
              <input name="name" value="<?= e($p['name']) ?>" size="26" required
                     aria-label="Project name">
              <button type="submit" class="secondary">Rename</button>
            </form>

            <?php if (is_admin()): ?>
              <form method="post" class="inline-form danger-form"
                    onsubmit="return confirm('Delete <?= e(addslashes($p['name'])) ?> and everything recorded against it? This cannot be undone.');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="project_id" value="<?= $pid ?>">
                <input name="confirm_code" size="10" placeholder="<?= e($p['code']) ?>"
                       autocomplete="off" aria-label="Type the project code to confirm deletion">
                <button type="submit" class="danger">Delete this project</button>
                <small class="muted">
                  Type <code><?= e($p['code']) ?></code> to confirm. Removes
                  <?= (int)$p['shot_count'] ?> shots, <?= (int)$p['asset_count'] ?> assets,
                  <?= (int)$p['step_count'] ?> departments and everything tracked against them.
                  Refused while the project still has anything in the finance database,
                  <strong>set the status to archived instead</strong> to take it off this list
                  without destroying anything.
                </small>
              </form>
            <?php endif; ?>
          </details>
        <?php endif; ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <script src="assets/progress-lists.js<?= asset_ver('progress-lists.js') ?>"></script>
<?php endif; ?>

</div>
</body></html>
