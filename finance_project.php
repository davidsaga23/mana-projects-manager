<?php
// One project's money: the agreed budget, what the plan will cost, and what has
// actually been invoiced. ADMIN ONLY.
//
// The three numbers this screen exists to put side by side are the four steps of
// the production cycle that had no home (ROADMAP): budget, project expense,
// invoices, and the report that is simply those three next to each other.

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/pipeline.php';
require_once __DIR__ . '/includes/people.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/finance_nav.php';
require_once __DIR__ . '/includes/standards.php';
require_once __DIR__ . '/includes/dashboard.php';
require_once __DIR__ . '/includes/stopcost.php';
require_once __DIR__ . '/includes/budgetpool.php';
require_once __DIR__ . '/includes/budget_lock.php';
require_once __DIR__ . '/includes/step_variance.php';
require_once __DIR__ . '/includes/invoice_move.php';
require_admin();

$projectId = (int)($_GET['project'] ?? $_GET['id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
$stmt->execute([$projectId]);
$project = $stmt->fetch();
if (!$project) {
    flash('err', 'That project no longer exists.');
    // The one home, not the finance report — a project that is gone is gone from
    // both sides of the app, and the list of the ones that remain is here.
    header('Location: index.php');
    exit;
}

// Back to the SAME TAB after a save. The form has no action, so it posts to the
// current URL and ?tab= is still in it — which is how a redirect can know where
// the reader was. Without this every save landed on Overview, and the inline
// rate boxes would have thrown you out of the table on every single one.
$selfUrl = 'finance_project.php?project=' . $projectId;
$fromTab = (string)($_GET['tab'] ?? '');
if (in_array($fromTab, finance_tabs(), true)) $selfUrl .= '&tab=' . $fromTab;

$who = current_user_display();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['set_fx']) || isset($_POST['fetch_fx'])) {
            // THE PROJECT'S EXCHANGE RATE for one foreign currency (Tim and
            // Jorik, 2026-10-28; includes/fx.php). "Fetch" asks the ECB's rate
            // for today; "Save" takes one typed by hand, for when the fetch
            // fails or the contract names its own. Replacing a fixed rate
            // needs a reason, and the old one is kept in the log.
            $c = fx_code($_POST['currency'] ?? '');
            if ($c === null || $c === 'USD') throw new RuntimeException('Choose a three-letter currency other than USD.');
            $reason = (string)($_POST['reason'] ?? '');
            if (isset($_POST['fetch_fx'])) {
                $got = fx_fetch($c);
                if ($got === null) {
                    throw new RuntimeException('The exchange-rate service did not answer for ' . $c
                        . '. Type the rate by hand instead; nothing was saved.');
                }
                flash('ok', fx_save($projectId, $c, $got['usd_per_unit'], $got['rate_date'], $got['source'], $who, $reason));
            } else {
                $raw = str_replace(',', '.', trim((string)($_POST['usd_per_unit'] ?? '')));
                if ($raw === '' || !is_numeric($raw)) {
                    throw new RuntimeException('"' . $raw . '" is not a rate. Type how many dollars one ' . $c . ' buys.');
                }
                $date = (string)($_POST['rate_date'] ?? '') ?: date('Y-m-d');
                flash('ok', fx_save($projectId, $c, (float)$raw, $date, 'manual', $who, $reason));
            }
        } elseif (isset($_POST['add_step_days'])) {
            // DAYS TYPED IN THE ACTUAL DAYS CELL (David, 2026-11-05: "make this
            // column editable for admins so we can log their time manually",
            // "On the step, no task"). Saved as logged time for that person on
            // that step, no task (migration 076), so it counts wherever their
            // own logged time does. Admin-only page; the position is checked
            // against this show's own lanes, never trusted from the browser.
            $crewId = (int)($_POST['crew_id'] ?? 0);
            $stepId = (int)($_POST['step_id'] ?? 0);
            $ok = false;
            foreach (project_positions($pdo, $projectId) as $l) {
                if ($l['crew_id'] === $crewId && $l['step_id'] === $stepId && $stepId > 0) $ok = true;
            }
            if (!$ok) throw new RuntimeException('That position is not on this show, so nothing was logged.');
            flash('ok', log_step_days($pdo, $projectId, $crewId, $stepId, (string)($_POST['days'] ?? ''),
                (string)($_POST['log_date'] ?? ''), hours_per_day($pdo, $projectId), (int)($_SESSION['user_id'] ?? 0)));
        } elseif (isset($_POST['remove_step_days'])) {
            // Only a step-level entry on THIS show: an artist's own task time is
            // removed where they logged it, not from here.
            $id = (int)$_POST['remove_step_days'];
            $q = $pdo->prepare('SELECT id FROM time_logs WHERE id = ? AND project_id = ? AND step_id IS NOT NULL AND progress_id IS NULL');
            $q->execute([$id, $projectId]);
            if (!$q->fetchColumn()) throw new RuntimeException('That entry is not a day typed from Finance on this show, so nothing was removed.');
            flash('ok', delete_time_log($pdo, $id, (int)($_SESSION['user_id'] ?? 0), true));
        } elseif (isset($_POST['set_done'])) {
            // FINISHED tick on the Expense projection (finance_install_14). The
            // position is checked against project_positions(), like set_rate, so
            // only a row that is on screen can be ticked.
            $crewId = (int)($_POST['crew_id'] ?? 0);
            $stepId = (int)($_POST['step_id'] ?? 0);
            $hit = null;
            foreach (project_positions($pdo, $projectId) as $l) {
                if ($l['crew_id'] === $crewId && $l['step_id'] === $stepId) { $hit = $l; break; }
            }
            if (!$hit) throw new RuntimeException('That position is not on this project, so nothing was saved.');
            flash('ok', set_position_done($crewId, $hit['crew_name'], $projectId, $stepId, $hit['step_name'],
                ($_POST['done'] ?? '') === '1', $who));
        } elseif (isset($_POST['set_rate'])) {
            // A DAY RATE, SET FROM THE PROJECTION. Previously this meant leaving
            // for person.php and coming back for each one — a dozen round trips
            // to fill in a dozen slots.
            //
            // ⚠ MERGED OVER WHAT IS ALREADY STORED, never sent alone.
            // save_crew_terms() writes every column through ON DUPLICATE KEY
            // UPDATE ... = VALUES(...), so a payload carrying only day_rate
            // would blank contract_url and reset contract_status to 'none' —
            // silently deleting the record that somebody signed.

            // WHO, checked against the lanes on this show rather than trusted.
            // crew_id arrives from the browser and crew_terms has no foreign key
            // to reach it with — the two live in different databases — so a
            // mistyped or tampered id would otherwise write a pay rate against
            // somebody who does not exist, in a table nothing would ever clean up.
            //
            // project_positions() is the same source the table itself is drawn
            // from, slots and supervision positions both, so every row on screen
            // passes by construction and nothing else can.
            $crewId = (int)($_POST['crew_id'] ?? 0);
            $name = '';
            foreach (project_positions($pdo, $projectId) as $l) {
                if ($l['crew_id'] === $crewId) { $name = $l['crew_name']; break; }
            }
            if ($crewId <= 0 || $name === '') {
                throw new RuntimeException('That person is not on this project, so no rate was saved.');
            }

            // SELECT * from crew_terms, so the keys here are the column names
            // save_crew_terms() reads — contract_url, contract_status and the two
            // contract dates come back out exactly as they went in. Only the rate
            // is overwritten, plus the unit when its picker posts one (2026-12-14,
            // below). The currency is NOT posted: a hidden field carrying it would
            // be a second copy, free to drift.
            // A ROW ON A POSITION'S OWN CONTRACT (finance_install_13, David
            // 2026-10-29) saves to that contract, not to the person's default:
            // the box shows the position's rate, so that is what it edits. The
            // step must be one this person holds here, same check as the crew.
            // A BOX SHOWN IN DOLLARS (in_usd, David 2026-11-02: "USD first and
            // then a secondary conversion in the other currency"). The contract
            // stays in its own currency, so the typed dollars go back into it at
            // the project's fixed rate before saving: 535.96 USD at 1 GBP =
            // 1.3399 USD saves 400.00 GBP. Which currency the contract is in
            // comes from the stored terms, never the browser.
            $stepId = (int)($_POST['step_id'] ?? 0);
            // THE UNIT, NOW CHOSEN HERE TOO (David, 2026-12-14: "these departments
            // are supposed to be by the second, why isn't it reflected like that in
            // the expense projection?" then "let's implement both, automatic from
            // the pipeline and a switcher between days and seconds"). The picker
            // beside the box posts it; it starts on "second" for a row with no rate
            // yet on a Department measured in seconds, so typing the first rate on
            // a Rough Animation slot saves it per second without a second click.
            // Only day and second are offered; an hourly or flat contract keeps its
            // unit, because only day and second are taken from the picker.
            $unitIn = (string)($_POST['rate_unit'] ?? '');
            $unitPick = in_array($unitIn, ['day', 'second'], true) ? ['rate_unit' => $unitIn] : [];
            if (($_POST['in_usd'] ?? '') === '1') {
                $termsNow = $stepId !== 0
                    ? (position_terms_for([$crewId], $projectId)[$crewId . '|' . $stepId] ?? null)
                    : crew_term($crewId);
                $_POST['day_rate'] = rate_from_usd_box((string)($_POST['day_rate'] ?? ''),
                    $termsNow['rate_currency'] ?? 'USD', project_fx_rates($projectId));
            }
            if ($stepId !== 0) {
                $posName = '';
                foreach (project_positions($pdo, $projectId) as $l) {
                    if ($l['crew_id'] === $crewId && $l['step_id'] === $stepId) { $posName = $l['step_name']; break; }
                }
                $own = position_terms_for([$crewId], $projectId)[$crewId . '|' . $stepId] ?? null;
                if ($posName === '' || !$own) {
                    throw new RuntimeException('That position has no contract of its own on this project, so no rate was saved.');
                }
                flash('ok', save_position_terms($crewId, $name, $projectId, $stepId, $posName,
                    array_merge($own, ['day_rate' => $_POST['day_rate'] ?? ''], $unitPick), $who));
            } else {
                $existing = crew_term($crewId) ?? [];
                // A day rate worked out from a monthly salary (2026-11-11) is not
                // typed here; save_crew_terms() would ignore the number anyway.
                if (!empty($existing['from_salary'])) {
                    throw new RuntimeException($name . "'s day rate is worked out from their monthly salary. "
                        . 'Change the salary on their person page. Nothing was saved.');
                }
                $merged = array_merge($existing, ['day_rate' => $_POST['day_rate'] ?? ''], $unitPick);
                flash('ok', save_crew_terms($crewId, $name, $merged, $who));
            }

        } elseif (isset($_POST['bulk_rates'])) {
            // ONE RATE, MANY ROWS. Ticked in the projection table, applied here
            // one person at a time through the same merge-and-save the single
            // box above uses, so contracts, unit and currency survive exactly
            // as they do there.
            //
            // Everybody is checked against this project's lanes, same as the
            // single box: an id the table did not draw cannot be written to.
            $onShow = []; $posNames = [];
            foreach (project_positions($pdo, $projectId) as $l) {
                $onShow[$l['crew_id']] = ['name' => $l['crew_name'], 'slot' => $l['is_placeholder']];
                $posNames[$l['crew_id'] . '|' . $l['step_id']] = $l['step_name'];
            }
            // A ticked row on a POSITION'S OWN CONTRACT posts "crewId:stepId"
            // and is set on that contract; every other row posts the crew id and
            // sets the person's default, as before (finance_install_13).
            $ids = []; $posPicks = [];
            foreach ((array)($_POST['crew_ids'] ?? []) as $v) {
                $parts = explode(':', (string)$v);
                $cid = (int)$parts[0];
                if (!isset($onShow[$cid])) continue;
                if (isset($parts[1]) && (int)$parts[1] !== 0) {
                    $sid = (int)$parts[1];
                    if (isset($posNames[$cid . '|' . $sid])) $posPicks[$cid . '|' . $sid] = [$cid, $sid];
                } else {
                    $ids[$cid] = $cid;
                }
            }
            $ids = array_values($ids);
            if (!$ids && !$posPicks) {
                throw new RuntimeException('No ticked row is on this project, so no rate was saved.');
            }

            // A blank here would WIPE every ticked rate, which is never what a
            // bulk action is for. Clearing stays a one-row-at-a-time job.
            $rate = trim((string)($_POST['day_rate'] ?? ''));
            if ($rate === '') {
                throw new RuntimeException('Type a rate before applying it, nothing was saved.');
            }
            $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $rate));
            if ($clean === '' || !is_numeric($clean) || (float)$clean < 0) {
                throw new RuntimeException('"' . $rate . '" is not a rate, nothing was saved.');
            }

            // REAL PEOPLE need a second yes. Their rate is theirs on every show,
            // so a tick here rewrites what other projects are costed at too.
            // The browser asks; this refuses if it did not, so a page with
            // scripts off cannot do it silently.
            $people = [];
            foreach ($ids as $id) {
                if (!$onShow[$id]['slot']) $people[] = $onShow[$id]['name'];
            }
            if ($people && ($_POST['confirm_people'] ?? '') !== '1') {
                throw new RuntimeException('The selection includes real people ('
                    . implode(', ', $people) . '), whose rate changes on every show. '
                    . 'Nothing was saved; apply again and confirm.');
            }

            // THE RATE IS IN DOLLARS (2026-11-02). A ticked row whose contract
            // is in another currency with a fixed rate gets the dollars converted
            // into its own currency; one with no fixed rate keeps the number as
            // typed, in its own currency, as before.
            $fxNow = project_fx_rates($projectId);
            $inOwn = fn(?array $t) => rate_from_usd_box($clean, $t['rate_currency'] ?? 'USD', $fxNow, true);

            // THE UNIT (David, 2026-12-14). "auto" follows the pipeline: per
            // second where the Department is measured in seconds, per day where
            // it is not. A person's default rate covers every Department they
            // hold here, so it goes per second only when ALL of them are in
            // seconds, per day when none is, and keeps its unit when mixed.
            // "day" / "second" set it outright.
            $bulkUnit = (string)($_POST['rate_unit'] ?? 'auto');
            if (!in_array($bulkUnit, ['auto', 'day', 'second'], true)) $bulkUnit = 'auto';
            $secondsStep = [];
            foreach (pipeline_steps($pdo, $projectId) as $ps) $secondsStep[(int)$ps['id']] = !empty($ps['tracks_seconds']);
            $crewSteps = [];
            foreach (project_positions($pdo, $projectId) as $l) $crewSteps[$l['crew_id']][] = $l['step_id'];
            $unitFor = function (array $stepIds) use ($bulkUnit, $secondsStep): array {
                if ($bulkUnit !== 'auto') return ['rate_unit' => $bulkUnit];
                $secs = 0;
                foreach ($stepIds as $sid) if (!empty($secondsStep[$sid])) $secs++;
                if ($secs === 0) return ['rate_unit' => 'day'];
                if ($secs === count($stepIds)) return ['rate_unit' => 'second'];
                return [];
            };
            $salaried = [];
            foreach ($ids as $id) {
                $existing = crew_term($id) ?? [];
                // A rate from a monthly salary (2026-11-11) is left as it is.
                if (!empty($existing['from_salary'])) { $salaried[] = $onShow[$id]['name']; continue; }
                save_crew_terms($id, $onShow[$id]['name'],
                    array_merge($existing, ['day_rate' => $inOwn($existing)], $unitFor($crewSteps[$id] ?? [])), $who);
            }
            if ($posPicks) {
                $ownAll = position_terms_for(array_values(array_unique(array_map(fn($p) => $p[0], $posPicks))), $projectId);
                foreach ($posPicks as $key => [$cid, $sid]) {
                    if (!isset($ownAll[$key])) continue;
                    save_position_terms($cid, $onShow[$cid]['name'], $projectId, $sid, $posNames[$key],
                        array_merge($ownAll[$key], ['day_rate' => $inOwn($ownAll[$key])], $unitFor([$sid])), $who);
                }
            }
            $n = count($ids) - count($salaried) + count($posPicks);
            $said = sprintf('Rate %s applied to %d row%s.', $clean, $n, $n === 1 ? '' : 's');
            if ($salaried) {
                $said .= ' Left alone, their rate comes from a monthly salary: ' . implode(', ', $salaried) . '.';
            }
            if ($people) {
                $said .= ' Changed on every show for: ' . implode(', ', $people) . '.';
            }
            flash('ok', $said);

        } elseif (isset($_POST['save_budget'])) {
            // Fixed once the kick-off is signed off (David, 2026-10-28); see
            // includes/budget_lock.php for who may still change it, and how.
            $lockBefore = budget_lock($pdo, $projectId);
            flash('ok', save_project_budget($projectId, $project, $_POST, $who, $lockBefore));
            // A NEW KICK-OFF VERSION when a signed-off amount moved (David,
            // 2026-11-06); see kickoff_budget_version(). Separate from the save
            // on purpose: the budget and its history are already committed, and
            // a failure here must say so rather than undo a change Jorik made.
            if ($lockBefore !== null) {
                require_once __DIR__ . '/includes/kickoff.php';
                try {
                    if ($v = kickoff_budget_version($pdo, $project, (int)$lockBefore['kickoff_id'])) flash('ok', $v);
                } catch (Throwable $e) {
                    flash('warn', 'The budget change is saved and recorded, but it could not be saved as a new '
                        . 'kick-off version, so Kick-off vs now still compares with the previous one: ' . $e->getMessage());
                }
            }
        } elseif (isset($_POST['budget_request'])) {
            // BUDGET REQUESTS (David, 2026-11-06): ask, approve, decline or
            // withdraw. The work is in includes/budget_requests.php.
            require_once __DIR__ . '/includes/budget_requests.php';
            $act = (string)$_POST['budget_request'];
            $rid = (int)($_POST['request_id'] ?? 0);
            if ($act === 'ask') {
                $said = budget_request_create($pdo, $project, $_POST, budget_lock($pdo, $projectId));
            } elseif ($act === 'approved' || $act === 'declined') {
                $said = budget_request_decide($pdo, $project, $rid, $act, (string)($_POST['decision_note'] ?? ''),
                                              budget_lock($pdo, $projectId), $who);
            } elseif ($act === 'withdraw') {
                budget_request_withdraw($projectId, $rid);
                $said = ['Budget request withdrawn.'];
            } else {
                throw new RuntimeException('That is not something this form does.');
            }
            foreach ($said as $m) flash('ok', $m);
        } elseif (isset($_POST['save_departments'])) {
            // Writes pipeline_steps.department on the ORDINARY production
            // connection. It is a production fact, not a financial one — see
            // save_step_departments().
            $wanted = is_array($_POST['department'] ?? null) ? $_POST['department'] : [];
            $r = save_step_departments($pdo, $projectId, $wanted);
            if ($r['changed']) {
                flash('ok', sprintf('Moved %d department%s: %s. Every figure below regroups immediately, '
                                  . 'and the answer is remembered for future projects.',
                      $r['changed'], $r['changed'] === 1 ? '' : 's', implode('; ', $r['moved'])));
            } else {
                flash('warn', 'Nothing changed, every department is already in the phase shown.');
            }

        } elseif (isset($_POST['save_expenses'])) {
            $rows = is_array($_POST['rows'] ?? null) ? $_POST['rows'] : [];
            $r = save_expenses_bulk($rows, $project, $who);
            if ($r['added']) {
                flash('ok', sprintf('Recorded %d expense%s.', $r['added'], $r['added'] === 1 ? '' : 's'));
            }
            foreach ($r['errors'] as $e) flash('err', $e);
            if (!$r['added'] && !$r['errors']) {
                flash('warn', 'No row had anything in it, so nothing was recorded.');
            }

        } elseif (isset($_POST['delete_expense'])) {
            flash('ok', delete_expense((int)$_POST['delete_expense']));

        } elseif (isset($_POST['save_invoices'])) {
            // The picker sends "crewId:stepId"; the map turns that back into the
            // four fields an invoice stores. Rebuilt here rather than trusted
            // from the browser — see save_invoices_bulk().
            //
            // Since 2026-11-04 each row has two pickers, what it pays for and
            // who sent it, resolved here by resolve_invoice_target(). A row it
            // refuses is left without a position and reported, never guessed.
            $ivPositions = project_positions($pdo, $projectId);
            $ivSteps = pipeline_steps($pdo, $projectId);
            $ivPeople = project_people($pdo, $projectId);
            $rows = is_array($_POST['rows'] ?? null) ? $_POST['rows'] : [];
            $posMap = [];
            foreach ($rows as $i => $row) {
                if (trim((string)($row['amount'] ?? '')) === '') continue;
                try {
                    $t = resolve_invoice_target(trim((string)($row['position'] ?? '')), trim((string)($row['payee'] ?? '')),
                                                $ivPositions, $ivSteps, $ivPeople);
                } catch (Throwable $e) {
                    flash('err', sprintf('Row %d was not recorded: %s', $i + 1, $e->getMessage()));
                    unset($rows[$i]);
                    continue;
                }
                // A typed name wins, as it always did; the picker fills an empty one.
                if (trim((string)($row['crew_name'] ?? '')) !== '') unset($t['crew_name']);
                $rows[$i] = array_merge($row, $t);
                unset($rows[$i]['position']);   // resolved; nothing left for the map to do
            }
            $r = save_invoices_bulk($rows, $project, $posMap, $who);
            if ($r['added']) {
                flash('ok', sprintf('Recorded %d invoice%s.', $r['added'], $r['added'] === 1 ? '' : 's'));
            }
            foreach ($r['errors'] as $e) flash('err', $e);
            if (!$r['added'] && !$r['errors']) {
                flash('warn', 'No row had an amount in it, so nothing was recorded.');
            }

        } elseif (isset($_POST['update_invoice'])) {
            // EDITING A RECORDED INVOICE IN PLACE (David, 2026-10-26: "make sure
            // we can edit again these entries from the same in line"). Every
            // field, through save_invoice()'s update path, which rewrites every
            // column — so the form carries every column.
            //
            // ⚠ THE INVOICE MUST BE THIS SHOW'S. save_invoice() sets project_id
            // from the page, so an id posted from another show would be MOVED
            // here rather than refused.
            $id = (int)$_POST['update_invoice'];
            $mine = null;
            foreach (project_invoices($projectId) as $iv) if ((int)$iv['id'] === $id) $mine = $iv;
            if (!$mine) throw new RuntimeException('That invoice is not on this show, so nothing was changed.');

            $in = $_POST;
            $in['invoice_id'] = $id;
            // ⚠ TAKING AN INVOICE BACK OUT OF PAID. The edit form shows its paid
            // date, and save_invoice() reads any paid date as "paid", so picking
            // Pending on a paid invoice was silently turned back into Paid (David,
            // 2026-10-29: "I can't change the status of this invoice to pending
            // anymore"). When the status is moved off Paid and the date is the
            // one it already had, the status is the change somebody meant, so the
            // date goes. Typing a NEW paid date still marks it paid.
            if (!empty($mine['paid_date']) && (string)($in['status'] ?? '') !== 'paid'
                && trim((string)($in['paid_date'] ?? '')) === (string)$mine['paid_date']) {
                $in['paid_date'] = '';
            }
            // The position picker sends "crewId:stepId"; resolved from this
            // show's own lanes, never trusted from the browser.
            // Since 2026-11-04 also "0:stepId" (the step, no position), and a
            // second picker for who sent it; see resolve_invoice_target().
            $t = resolve_invoice_target(trim((string)($_POST['position'] ?? '')), trim((string)($_POST['payee'] ?? '')),
                                        project_positions($pdo, $projectId), pipeline_steps($pdo, $projectId),
                                        project_people($pdo, $projectId));
            // The name box keeps what it says unless emptied, so an edit to
            // something else never renames the invoice; a new SENDER does.
            $sameSender = (int)($t['crew_id'] ?? 0) === (int)($mine['crew_id'] ?? 0);
            if (trim((string)($in['crew_name'] ?? '')) !== '' && $sameSender) unset($t['crew_name']);
            $in = array_merge($in, $t);
            flash('ok', save_invoice($in, $project, $who));
        } elseif (isset($_POST['move_invoice'])) {
            // MOVE TO ANOTHER PROJECT (David, 2026-11-13), confirmed on the
            // panel above the list. The invoice is updated in place and must be
            // this show's; the target position is checked against the target
            // show's own lanes. See includes/invoice_move.php.
            $toId = (int)($_POST['to_project'] ?? 0);
            $to = null;
            foreach (invoice_move_projects($pdo, $projectId) as $s) if ((int)$s['id'] === $toId) $to = $s;
            if (!$to) throw new RuntimeException('That project is not one an invoice can move to, so nothing was moved.');
            $r = move_invoice((int)$_POST['move_invoice'], $project, $to,
                              invoice_move_target($pdo, $toId, trim((string)($_POST['position'] ?? ''))), $who);
            flash('ok', $r['message']);
            if ($r['warn']) flash('warn', $r['warn']);
            $selfUrl = 'finance_project.php?project=' . $projectId . '&tab=invoices';
        } elseif (isset($_POST['save_invoice'])) {
            flash('ok', save_invoice($_POST, $project, $who));
        } elseif (isset($_POST['save_invoice_notes'])) {
            flash('ok', save_invoice_notes((int)$_POST['save_invoice_notes'], (string)($_POST['notes'] ?? ''), $who));
        } elseif (isset($_POST['delete_invoice'])) {
            flash('ok', delete_invoice((int)$_POST['delete_invoice']));
        }
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    header('Location: ' . $selfUrl);
    exit;
}

$configured = finance_configured();
$dbError = null;
$budget = null; $invoices = []; $budgetChanges = [];
$budgetLock = budget_lock($pdo, $projectId);
if ($configured) {
    try {
        $budget   = project_budget($projectId);
        $invoices = project_invoices($projectId);
        $budgetChanges = project_budget_changes($projectId);
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$proj    = expense_projection($pdo, $projectId);
// Which positions are marked finished (finance_install_14), "crewId|stepId".
$doneMap = position_done_for($projectId);
$doneReady = position_done_available();
// Days typed on a step from the Actual days cell (migration 076), "crewId|stepId".
$stepDays = step_day_entries($pdo, $projectId);
$stepDaysReady = time_logs_available($pdo) && time_logs_have_step($pdo);

// ⚠ THE RATE IS FIXED AT SET-UP: the first time this page meets a foreign
// currency with no rate for this project, it fetches the day's rate and saves
// it, and that one rate holds for the whole show (Tim and Jorik, 2026-10-28).
// Sign-off fetches any that are still missing (includes/kickoff.php). Only on
// a GET, at most once per currency per ten minutes when the service is down,
// and never fatal: includes/fx.php.
$fxNotes = [];
if ($configured && $dbError === null && $_SERVER['REQUEST_METHOD'] === 'GET' && fx_available()) {
    $fxMissing = array_values(array_diff(fx_project_currencies($proj, $invoices), array_keys($proj['fx'] ?? [])));
    if ($fxMissing) {
        $fxNotes = fx_fix_missing($projectId, $fxMissing, $who);
        if ($fxNotes) $proj = expense_projection($pdo, $projectId);
    }
}

// The positions an invoice can be attached to: every lane on the show, which is
// exactly the set of rows the projection draws. Built from the same
// project_lanes() the projection uses, so the picker and the table can never
// offer different things.
// Slots and supervision positions (project_positions()). is_placeholder is
// carried for the Final balance test below: a PLACEHOLDER is a position nobody
// filled, and nobody can invoice for work that was never done.
$positions = project_positions($pdo, $projectId);
// Each position's dates on the timeline, "crewId|stepId" => [start, end]. An
// invoice with no period of its own shows these (David, 2026-11-04: "can we get
// these dates from the timeline, with the option to override manually"). Only
// SHOWN, never written: a period typed on the invoice always wins, and moving a
// step on the timeline moves what an untyped invoice shows with it.
$posDates = [];
foreach ($positions as $ps) {
    $posDates[(int)$ps['crew_id'] . '|' . (int)$ps['step_id']] = [$ps['start'] ?? null, $ps['end'] ?? null];
}
$people  = project_people($pdo, $projectId);
// For the invoice pickers (David, 2026-11-04): every step, so an invoice can
// name a step with no position, and the real people on the show, so an invoice
// can be from somebody other than the position's holder. Whose position an
// invoice is on is "holderId|stepId" ($ivPosLabel), 0 for the step itself.
$ivSteps = pipeline_steps($pdo, $projectId);
$ivPayees = array_values(array_filter($people, fn($pp) => (int)($pp['is_placeholder'] ?? 0) !== 1));
$ivHolderReady = invoice_holder_available();
$ivPosLabel = [];
foreach ($positions as $ps) $ivPosLabel[(int)$ps['crew_id'] . '|' . (int)$ps['step_id']] = $ps['crew_name'];
// A whole-step invoice's period defaults to the step's dates on the timeline.
foreach ($ivSteps as $st) {
    $posDates['0|' . (int)$st['id']] = [($st['start_date'] ?? '') ?: null, ($st['deadline'] ?? '') ?: null];
}
$cur     = $budget['currency'] ?? 'USD';
$budgetAmount = $budget && $budget['budget_amount'] !== null ? (float)$budget['budget_amount'] : null;

// An invoice in another currency counts in dollars at the project's fixed rate
// (2026-10-28). One with no fixed rate is added as it is, as it always was.
$fxRates = project_fx_rates($projectId);
$billed = 0.0; $paid = 0.0; $unpaid = 0.0; $overdue = 0;
$todayStr = date('Y-m-d');
foreach ($invoices as $iv) {
    $ivUsd = fx_usd_or_own((float)$iv['amount'], $iv['currency'] ?? 'USD', $fxRates)[0];
    $billed += $ivUsd;
    if ($iv['paid_date']) $paid += $ivUsd;
    else {
        $unpaid += $ivUsd;
        if ($iv['due_date'] && $iv['due_date'] < $todayStr) $overdue++;
    }
}
// Budget minus what the show ACTUALLY COSTS — labour plus everything else.
//
// This used to be budget minus $proj['total'], which is labour alone, and it was
// read as headroom because that is what a figure called Margin means. On Return
// to Club it showed 1,720.65 against a 35,000 budget while nothing non-labour
// could be recorded at all. (2026-08-17.) The name itself went on 2026-10-06 —
// see below — for the same reason the bug was possible: it read as profit.
$grandTotal = $proj['grand_total'] ?? $proj['total'];

// BUDGET VARIANCE: approved production budget minus what the show is now
// forecast to cost. Positive is under, negative is over.
//
// ⚠ REVENUE IS DELIBERATELY ABSENT FROM THIS LINE. David, 2026-10-06: "this
// should only compare the production budget against the current forecast. Do
// not add client revenue or profit here." The two numbers answer different
// questions — "are we inside what Jorik approved" and "did the show make money"
// — and one figure that quietly mixed them would answer neither.
//
// The arithmetic is unchanged from the old Margin; only its name and how it
// reads on screen are new. It was renamed because "Margin" means profit to
// everybody who reads it, and this has never been profit.
$variance = ($budgetAmount !== null && $grandTotal > 0) ? $budgetAmount - $grandTotal : null;
// ⚠ WHY there is no variance, since the two reasons are not the same thing and
// "no approved budget yet" under a screen that plainly shows one would be a lie.
$varianceWhy = $budgetAmount === null
    ? 'no approved budget yet'
    : ($grandTotal > 0 ? '' : 'nothing is costed yet, so there is nothing to compare');
// FINAL BALANCE — the approved production budget against money that has really
// changed hands. David, 2026-10-12: "let's do it against the approved budget and
// let's call it final balance", and, asked which side to subtract, "show both".
//
// So there are two, and they answer the same question at different distances
// from the bank:
//   — vs invoiced: approved less everything billed, settled or not. The
//     conservative one; it counts money committed even before it leaves.
//   — vs paid:     approved less money that has actually gone. The optimistic
//     one mid-show, and the true one at the end.
// They converge the moment the last invoice is settled, which is the point at
// which the figure stops moving and deserves the word "final".
//
// ⚠ AGAINST THE APPROVED BUDGET, NOT THE FORECAST. This replaces the "Left to
// spend" tile built earlier the same day, which compared invoices against the
// current forecast cost. David overruled that, and he is right for the audience:
// Jorik approved a number, and the question a client takes away is how much of
// THAT number was spent. Budget variance above still carries the forward-looking
// comparison (approved against forecast), so nothing was lost — the strip now
// reads plan-versus-approval at the left and actual-versus-approval at the right.
//
// Null when no budget has been approved: there is nothing to be a balance of,
// and 0 would read as "spent exactly to the penny".
$finalVsInvoiced = $budgetAmount !== null ? $budgetAmount - $billed : null;
$finalVsPaid     = $budgetAmount !== null ? $budgetAmount - $paid   : null;

// ⚠ WHAT MAKES IT "FINAL", AND WHY IT IS NOT JUST "NOTHING UNPAID". MSD today
// has no invoices at all, so $unpaid is 0.00 — and a green "final" panel on a
// show where nobody has billed anything yet would be the most confident kind of
// wrong this codebase keeps paying for. David's own words carried the answer:
// "green once the last invoice has been paid (LINKED TO EACH SLOT)".
//
// So three conditions, all of which have to hold:
//   1. something has actually been invoiced;
//   2. nothing is outstanding;
//   3. every staffing slot with a REAL PERSON in it has an invoice against it.
//
// Placeholder slots are skipped on purpose. An unfilled slot is work nobody did,
// so no invoice will ever arrive for it, and requiring one would put "final" out
// of reach for ever on any show that was planned more generously than it was
// staffed.
$invoicedSlots = [];
foreach ($invoices as $iv) {
    // On whoever's position it counts against, not who sent it (2026-11-04).
    $h = invoice_holder($iv);
    if ($h) $invoicedSlots[$h . '|' . (int)$iv['step_id']] = true;
}
$slotsAwaiting = 0;
foreach ($positions as $pos) {
    if ($pos['is_placeholder']) continue;
    if (!isset($invoicedSlots[$pos['crew_id'] . '|' . $pos['step_id']])) $slotsAwaiting++;
}
// Money is rounded to cents everywhere in this codebase, so "nothing left" is a
// comparison against half a cent rather than against exact zero — a float sum of
// a dozen invoices does not reliably land on 0.0.
$isFinal = $billed > 0 && $unpaid < 0.005 && $slotsAwaiting === 0;

// ⚠ AND IT SAYS WHAT IS STILL MISSING. "Not final" with no reason is a dead end
// on a screen somebody is using to answer a question from the boss; naming the
// blocker turns it into the next thing to do. Most-blocking first.
$finalWhy = '';
if (!$isFinal) {
    if ($billed <= 0) {
        $finalWhy = 'nothing invoiced yet';
    } elseif ($slotsAwaiting > 0) {
        $finalWhy = $slotsAwaiting . ' position'
                  . ($slotsAwaiting === 1 ? '' : 's') . ' not invoiced yet';
    } else {
        $finalWhy = 'waiting on the last payment';
    }
}

// WHAT THIS SHOW HAS COST SO FAR, and what the plan still has booked. Worked
// out here with the rest of the money rather than inside the Overview block,
// for the reason stated at the tab switch below: the tabs choose what renders,
// never what is computed.
$stop = project_stop_cost($pdo, $projectId, $invoices);

// Invoices naming no position still count against the budget, but cannot appear
// on a projection row. Reported rather than quietly dropped.
$unattached = 0.0;
foreach ($invoices as $iv) {
    // A step with no position is a line on the projection now (2026-11-04);
    // only an invoice with no step at all is on no row.
    if (empty($iv['step_id'])) {
        $unattached += fx_usd_or_own((float)$iv['amount'], $iv['currency'] ?? 'USD', $fxRates)[0];
    }
}

// Which tab. One file rather than four, because every tab needs the same
// expense_projection() and the same POST handlers, and four files would each
// have to rebuild that context — three more places for the money to come out
// slightly differently. The tabs choose what RENDERS, never what is computed.
$tab = (string)($_GET['tab'] ?? 'overview');
if (!in_array($tab, finance_tabs(), true)) $tab = 'overview';

// Needed by two tabs — Overview draws the phase breakdown, Projection edits the
// phases — so it is worked out once here rather than inside whichever block
// happens to run.
$hasDeptCol = column_exists($pdo, 'pipeline_steps', 'department');

$pageTitle = 'Finance · ' . $project['name'];
require __DIR__ . '/includes/header.php';
?>

<?php finance_nav($project, $tab); ?>

<?php if (function_exists('invoices_need_upgrade') && invoices_need_upgrade()): ?>
  <div class="flash flash-warn">
    <strong>The finance database needs <code>finance_install_03.sql</code>.</strong>
    Until it is imported, an invoice cannot say which position it pays for, so actual costs
    cannot appear on the expense projection. Everything else works. Import it into the finance
    database via phpMyAdmin.
  </div>
<?php endif; ?>

<?php if ($dbError !== null): ?>
  <div class="flash flash-err"><?= e($dbError) ?></div>
<?php elseif (!$configured): ?>
  <div class="empty-state">
    <p><strong>The finance database isn't set up yet.</strong></p>
    <p class="muted">Import <code>finance_install.sql</code> and
       <code>finance_install_02.sql</code>, then add the <code>finance_db</code> block to
       <code>config.php</code>.</p>
  </div>
  </div></body></html>
  <?php exit; ?>
<?php endif; ?>

<?php // ---- OVERVIEW ------------------------------------------------------ ?>
<?php if ($tab === 'overview'): ?>

<?php
// How the SHOW is going, on the money screen. The same figures the production
// dashboard draws, out of the same dashboard_overall() — not a second count of
// anything. A budget read without knowing whether the work is half done is a
// budget read blind, and walking to another tab to find out is how nobody
// checks.
$progress = null; $dashSteps = [];
try {
    $dashSteps = dashboard_steps($pdo, $projectId, $project['delivery_date'] ?? null);
    $progress  = dashboard_overall($dashSteps, $project['delivery_date'] ?? null, null);
} catch (Throwable $e) {
    // A progress panel that cannot be worked out must not take the budget down
    // with it — the same rule the Finance hub learned when one project's
    // projection stopped the whole table drawing.
    $progress = null;
}

// IS THE MONEY ON TRACK, step by step, never netted (David, 2026-10-29: "I might
// be overbudget from the animatic (like with FCM) but I'm technically
// underbudget overall"). See includes/step_variance.php. Never fatal: a block
// that cannot be worked out must not take the rest of the Overview with it.
$stepVar = null;
if ($configured && $dbError === null) {
    try {
        $stepVar = step_variance($pdo, $project, $proj, $budgetAmount, $dashSteps);
    } catch (Throwable $e) {
        $stepVar = null;
    }
}
?>

<?php // IS THE MONEY ON TRACK LEADS THE TAB (David, 2026-12-09: "let's move this bar to
      // the top", an arrow from the section's heading to just under the tabs). Its
      // verdict is the one-sentence answer, so it is read first; The money below
      // shows the figures behind it. Only its heading and verdict card lead now:
      // The money goes between the card and the department table (David,
      // 2026-12-09: "this section should be in between the card and the
      // department bars"), and the rest of the section follows it below. ?>
<?php if ($stepVar) render_step_variance_head($stepVar); ?>

<?php // THE MONEY FIRST (David, 2026-11-02, of this strip: "let's add this at the top
      // of the screen"). Budget, forecast, invoiced, paid and the two final
      // balances are what an admin opens this tab for. Since 2026-12-09 the
      // step-by-step check sits above it (see there). Moved, not copied — one
      // strip, so the figures can only ever come out one way. ?>
<?php // "Financial summary" (David, 2026-12-15, as agreed: renamed from "The money"). ?>
<h3>Financial summary</h3>
<?php // DRAWN AS BARS, ONE SCALE FOR ALL OF THEM (David, 2026-12-08: shown three
      // mock-ups of this strip drawn like the department table below, "let's go
      // with option C"). What we may spend, what we now expect to spend, what has
      // actually been invoiced and what the work is heading for, one under the
      // other on the SAME scale, so which is longer is read before any number is.
      // A white mark at the approved budget runs down all of them; anything past
      // it is hatched red.
      //
      // ⚠ NO FIGURE WENT. Every number the old row of seven tiles carried is
      // still here, as text beside its bar: Budget vs Expenses under the
      // projection, Paid and Unpaid under Invoiced, the two final balances as
      // the tiles underneath.
      //
      // EVERY BAR EXPLAINS ITSELF (David, 2026-12-08: "if you hover it shows you
      // details, if you click in more, then a list with those expenses, invoices
      // or departments show to see where the total is coming from"). Hovering a
      // piece of a bar says what it is; each row is a <details>, so a click (or a
      // tap, or Enter) opens the list its total is the sum of. No script: the
      // browser does the opening, and the hover box is CSS.
      //
      // Revenue stays off it, for the reason it was taken off the tiles in
      // October: a client figure on a panel of costs gets read as profit.
      $mbFc       = $stepVar !== null ? (float)$stepVar['forecast'] : null;
      $mbCommit   = $stepVar !== null ? (float)$stepVar['spent'] : null;
      // The scale is the longest bar, so nothing overflows; zero or negative
      // parts draw as nothing rather than as a bar going backwards.
      $mbScale = max((float)($budgetAmount ?? 0), (float)$grandTotal, (float)$billed, (float)($mbFc ?? 0));
      $mbPct = function ($v) use ($mbScale) {
          return $mbScale > 0 ? round(max(0.0, (float)$v) / $mbScale * 100, 2) : 0;
      };
      $mbPlan = $budgetAmount !== null ? $mbPct($budgetAmount) : null;
      // The red hatch from the approved budget to the end of a bar, or nothing.
      $mbOver = function ($v) use ($mbPct, $mbPlan, $budgetAmount) {
          if ($mbPlan === null || (float)$v <= $budgetAmount) return null;
          return [$mbPlan, max(0, $mbPct($v) - $mbPlan)];
      };
      $mbM = fn($v) => fmt_money_plain((float)$v, $cur);
      // A share of something, for the hover boxes: "90% of the projection".
      $mbShare = fn($part, $whole) => (float)$whole > 0 ? fmt_num((float)$part / (float)$whole * 100, 0) . '%' : '';
      $mbPastBudget = fn($v) => $budgetAmount !== null && (float)$v > $budgetAmount
          ? "Past the approved budget\n" . $mbM((float)$v - $budgetAmount) : '';

      // ---- what the projection is made of: one line per department ---------
      $mbDepts = [];
      foreach ($proj['rows'] as $r) {
          $sid = (int)$r['step']['id'];
          if (!isset($mbDepts[$sid])) $mbDepts[$sid] = ['name' => (string)$r['step']['name'], 'cost' => 0.0, 'people' => 0, 'unpriced' => false];
          if ($r['cost'] === null) $mbDepts[$sid]['unpriced'] = true;
          else $mbDepts[$sid]['cost'] += (float)$r['cost'];
          if (!empty($r['crew_id']) && empty($r['is_slot'])) $mbDepts[$sid]['people']++;
      }
      $mbPeopleCount = 0;
      foreach ($mbDepts as $d) $mbPeopleCount += $d['people'];
      $mbOtherItems = $proj['other'] ?? [];

      // ---- the invoices, in dollars at the project's fixed rate --------------
      $mbInv = [];
      foreach ($invoices as $iv) {
          $usd = fx_usd_or_own((float)$iv['amount'], $iv['currency'] ?? 'USD', $fxRates)[0];
          if (!empty($iv['paid_date']))                                    $st = ['ok', 'paid ' . $iv['paid_date']];
          elseif (!empty($iv['due_date']) && $iv['due_date'] < $todayStr) $st = ['err', 'overdue since ' . $iv['due_date']];
          elseif (!empty($iv['due_date']))                                 $st = ['muted', 'due ' . $iv['due_date']];
          else                                                             $st = ['muted', 'not paid yet'];
          $mbInv[] = ['who' => trim((string)($iv['crew_name'] ?? '')) ?: '—',
                      'dept' => trim((string)($iv['step_name'] ?? '')) ?: '—',
                      'ref' => (string)($iv['invoice_ref'] ?? ''), 'issued' => (string)($iv['issued_date'] ?? ''),
                      'usd' => $usd, 'paid' => !empty($iv['paid_date']), 'status' => $st];
      }
      $mbPaidN = count(array_filter($mbInv, fn($x) => $x['paid']));
      $mbUnpaidN = count($mbInv) - $mbPaidN;

      // ---- the forecast, department by department ---------------------------
      $mbFcRows = [];
      if ($stepVar !== null) {
          $mbStateLbl = ['finished' => 'Finished', 'running' => 'Running', 'not_started' => 'Not started'];
          foreach (['finished', 'running', 'not_started'] as $g) {
              foreach ($stepVar['groups'][$g] as $k => $r) {
                  if ($k === 'other') continue;   // left out of the forecast, see step_variance.php
                  $mbFcRows[] = ['name' => $r['name'], 'state' => $mbStateLbl[$g], 'done' => $r['done'],
                                 'done_text' => $r['done_text'], 'spent' => (float)$r['spent'],
                                 'forecast' => (float)$r['forecast'], 'plan' => $r['plan']];
              }
          }
      }
      $mbProjOver = $mbOver($grandTotal);
      $mbBillOver = $mbOver($billed);
      $mbFcOver   = $mbFc !== null ? $mbOver($mbFc) : null; ?>
<div class="money-bars">
  <?php // ---- Approved production budget ---- ?>
  <details class="mb-wrap">
  <summary class="mb-row">
    <div class="mb-name"><strong>Approved budget</strong>
      <span class="muted small"><?= $budgetChanges ? count($budgetChanges) . ' change' . (count($budgetChanges) === 1 ? '' : 's') . ' since sign-off' : 'what we may spend' ?></span></div>
    <div class="mb-track">
      <?php if ($mbPlan !== null): ?>
        <i class="mb-budget" style="width:<?= $mbPlan ?>%" data-tip="<?= e("Approved production budget\n" . $mbM($budgetAmount) . ($budgetChanges ? "\nchanged " . count($budgetChanges) . ' time' . (count($budgetChanges) === 1 ? '' : 's') . ' since sign-off' : '')) ?>"></i>
        <i class="mb-plan" style="left:<?= $mbPlan ?>%"><span>approved budget</span></i>
      <?php endif; ?>
    </div>
    <div class="mb-figs">
      <strong><?= $budgetAmount === null ? '—' : e($mbM($budgetAmount)) ?></strong>
      <?php if ($budgetAmount === null): ?><span class="muted small">no approved budget yet</span><?php endif; ?>
    </div>
  </summary>
  <div class="mb-list">
    <?php if ($budgetChanges): ?>
      <table>
        <thead><tr><th>When</th><th>Who</th><th class="num">Was</th><th class="num">Now</th><th>Why</th></tr></thead>
        <tbody><?php foreach ($budgetChanges as $bc): ?>
          <tr><td><?= e(substr((string)$bc['changed_at'], 0, 16)) ?></td><td><?= e($bc['changed_by']) ?></td>
            <td class="num"><?= $bc['old_amount'] === null ? '—' : e(fmt_money_plain((float)$bc['old_amount'], (string)($bc['old_currency'] ?: 'USD'))) ?></td>
            <td class="num"><?= $bc['new_amount'] === null ? '—' : e(fmt_money_plain((float)$bc['new_amount'], (string)($bc['new_currency'] ?: 'USD'))) ?></td>
            <td><?= e($bc['reason']) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table>
    <?php else: ?>
      <p class="muted small">No change since it was set.</p>
    <?php endif; ?>
    <?php // TYPED IN, and the box is far down the page: a figure you can set
          // should say where it is set. ?>
    <p class="small"><a href="#budget-form">Set or change it in the box further down ↓</a></p>
  </div>
  </details>

  <?php // ---- Expense projection (renamed from Current forecast cost 2026-12-08),
        //      split into what it is made of ---- ?>
  <details class="mb-wrap">
  <summary class="mb-row">
    <div class="mb-name"><strong>Expense projection</strong>
      <span class="muted small">people<?= !empty($proj['other_total']) ? ' + other' : '' ?><?= !empty($proj['studio_total']) ? ' + studio' : '' ?></span></div>
    <div class="mb-track">
      <span class="mb-fill">
        <i class="mb-people" style="width:<?= $mbPct($proj['total']) ?>%" data-tip="<?= e("People\n" . $mbM($proj['total']) . ' · ' . $mbShare($proj['total'], $grandTotal) . " of the projection\n" . count($mbDepts) . ' departments, ' . $mbPeopleCount . ' people') ?>"></i>
        <i class="mb-other" style="width:<?= $mbPct($proj['other_total'] ?? 0) ?>%" data-tip="<?= e("Other expenses\n" . $mbM($proj['other_total'] ?? 0) . ' · ' . count($mbOtherItems) . ' item' . (count($mbOtherItems) === 1 ? '' : 's')) ?>"></i>
        <i class="mb-studio" style="width:<?= $mbPct($proj['studio_total'] ?? 0) ?>%" data-tip="<?= e("Studio fixed cost\n" . $mbM($proj['studio_total'] ?? 0)) ?>"></i>
      </span>
      <?php if ($mbProjOver): ?><i class="mb-over" style="left:<?= $mbProjOver[0] ?>%;width:<?= $mbProjOver[1] ?>%" data-tip="<?= e($mbPastBudget($grandTotal)) ?>"></i><?php endif; ?>
      <?php if ($mbPlan !== null): ?><i class="mb-plan" style="left:<?= $mbPlan ?>%"></i><?php endif; ?>
    </div>
    <div class="mb-figs">
      <strong><?= $grandTotal > 0 ? e(fmt_money_plain($grandTotal, $proj['currency'])) : '—' ?></strong>
      <?php // ⚠ THE SIGN IS SPELLED OUT, NOT LEFT TO A MINUS. "-2,000.00 USD"
            // against a budget is read at a glance as "2,000 left". Dead level is
            // its own answer: "0.00 UNDER BUDGET" reads as a near miss. ?>
      <?php if ($variance !== null): ?>
        <span class="<?= $variance < 0 ? 'err' : 'ok' ?> small">
          <?= $variance == 0 ? 'ON BUDGET'
              : e($mbM(abs($variance))) . ($variance < 0 ? ' OVER BUDGET' : ' UNDER BUDGET') ?></span>
      <?php else: ?>
        <span class="muted small"><?= e($varianceWhy) ?></span>
      <?php endif; ?>
      <?php if ($proj['unpriced_days'] > 0): ?>
        <span class="warn-text small"><?= e(fmt_num($proj['unpriced_days'], 1)) ?> days unpriced</span>
      <?php endif; ?>
    </div>
  </summary>
  <div class="mb-list">
    <table>
      <thead><tr><th>Department</th><th class="num">People</th><th class="num">Cost</th><th class="num">Share</th></tr></thead>
      <tbody>
      <?php foreach ($mbDepts as $d): ?>
        <tr><td><i class="mb-key mb-people"></i><?= e($d['name']) ?><?php if ($d['unpriced']): ?> <span class="warn-text small">has unpriced days</span><?php endif; ?></td>
          <td class="num"><?= (int)$d['people'] ?></td><td class="num"><?= e($mbM($d['cost'])) ?></td>
          <td class="num muted"><?= e($mbShare($d['cost'], $grandTotal)) ?></td></tr>
      <?php endforeach; ?>
      <?php foreach ($mbOtherItems as $x): $xa = (float)($x['amount_usd'] ?? $x['amount']); ?>
        <tr><td><i class="mb-key mb-other"></i><?= e(trim((string)$x['category']) ?: 'Other') ?> · <?= e($x['description']) ?><?php
            if (!empty($x['vendor'])): ?> <span class="muted small"><?= e($x['vendor']) ?></span><?php endif; ?></td>
          <td class="num muted"><?= !empty($x['paid_date']) ? 'paid' : '' ?></td><td class="num"><?= e($mbM($xa)) ?></td>
          <td class="num muted"><?= e($mbShare($xa, $grandTotal)) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!empty($proj['studio_total'])): ?>
        <tr><td><i class="mb-key mb-studio"></i>Studio fixed cost<?php if (!empty($proj['studio']['planned_days'])): ?>
            <span class="muted small"><?= e(fmt_num((float)$proj['studio']['planned_days'], 1)) ?> studio days</span><?php endif; ?></td>
          <td class="num"></td><td class="num"><?= e($mbM($proj['studio_total'])) ?></td>
          <td class="num muted"><?= e($mbShare($proj['studio_total'], $grandTotal)) ?></td></tr>
      <?php endif; ?>
      </tbody>
      <tfoot><tr><th>Total</th><th class="num"><?= (int)$mbPeopleCount ?></th><th class="num"><?= e($mbM($grandTotal)) ?></th><th></th></tr></tfoot>
    </table>
  </div>
  </details>

  <?php // ---- Invoiced, split into paid and unpaid ---- ?>
  <details class="mb-wrap">
  <summary class="mb-row">
    <div class="mb-name"><strong>Invoiced</strong>
      <span class="muted small"><?= count($invoices) ?> invoice<?= count($invoices) === 1 ? '' : 's' ?> · paid + unpaid</span></div>
    <div class="mb-track">
      <span class="mb-fill">
        <i class="mb-paid" style="width:<?= $mbPct($paid) ?>%" data-tip="<?= e("Paid\n" . $mbM($paid) . ' · ' . $mbPaidN . ' invoice' . ($mbPaidN === 1 ? '' : 's') . "\nmoney that has left") ?>"></i>
        <i class="mb-unpaid" style="width:<?= $mbPct($unpaid) ?>%" data-tip="<?= e("Unpaid\n" . $mbM($unpaid) . ' · ' . $mbUnpaidN . ' invoice' . ($mbUnpaidN === 1 ? '' : 's') . ($overdue ? "\n" . $overdue . ' overdue' : '')) ?>"></i>
      </span>
      <?php if ($mbBillOver): ?><i class="mb-over" style="left:<?= $mbBillOver[0] ?>%;width:<?= $mbBillOver[1] ?>%" data-tip="<?= e($mbPastBudget($billed)) ?>"></i><?php endif; ?>
      <?php if ($mbPlan !== null): ?><i class="mb-plan" style="left:<?= $mbPlan ?>%"></i><?php endif; ?>
    </div>
    <div class="mb-figs">
      <strong><?= e($mbM($billed)) ?></strong>
      <span class="muted small"><?= e(number_format($paid, 2)) ?> paid · <?= e(number_format($unpaid, 2)) ?> unpaid</span>
      <?php if ($overdue): ?><span class="err small"><?= $overdue ?> overdue</span><?php endif; ?>
    </div>
  </summary>
  <div class="mb-list">
    <?php if ($mbInv): ?>
    <table>
      <thead><tr><th>Who</th><th>Department</th><th>Reference</th><th>Issued</th><th class="num">Amount</th><th>Status</th></tr></thead>
      <tbody><?php foreach ($mbInv as $x): ?>
        <tr><td><i class="mb-key <?= $x['paid'] ? 'mb-paid' : 'mb-unpaid' ?>"></i><?= e($x['who']) ?></td><td><?= e($x['dept']) ?></td>
          <td class="muted"><?= e($x['ref']) ?></td><td class="muted"><?= e($x['issued']) ?></td>
          <td class="num"><?= e($mbM($x['usd'])) ?></td><td class="<?= e($x['status'][0]) ?> small"><?= e($x['status'][1]) ?></td></tr>
      <?php endforeach; ?></tbody>
      <tfoot><tr><th colspan="4">Total</th><th class="num"><?= e($mbM($billed)) ?></th><th></th></tr></tfoot>
    </table>
    <?php else: ?><p class="muted small">Nothing invoiced yet.</p><?php endif; ?>
    <p class="small"><a href="?project=<?= $projectId ?>&amp;tab=invoices">Open the Invoices tab</a></p>
  </div>
  </details>

  <?php // ---- Forecast at the actual pace (David, 2026-12-08: "let's add the
        //      forecast at the actual pace as a bar below the invoiced bar"). The
        //      same figure "Is the money on track" works out, department by
        //      department: committed ÷ work done, or the department's cost once
        //      it has finished. Other expenses are left out of it (David, the same
        //      day), so a cost entered as an expense and later invoiced is not
        //      counted twice. Solid is what is committed so far, the lighter part
        //      is what the pace says is still to come. ---- ?>
  <?php if ($mbFc !== null): ?>
  <details class="mb-wrap">
  <summary class="mb-row">
    <div class="mb-name"><strong>Forecast at the actual pace</strong>
      <span class="muted small"><?= $stepVar['pct_done'] !== null ? e(fmt_num($stepVar['pct_done'] * 100, 0)) . '% of the work done' : 'departments' ?></span></div>
    <div class="mb-track">
      <span class="mb-fill">
        <i class="mb-commit" style="width:<?= $mbPct(min($mbCommit, $mbFc)) ?>%" data-tip="<?= e("Committed so far\n" . $mbM($mbCommit) . "\ninvoiced, plus logged days not invoiced yet") ?>"></i>
        <i class="mb-tocome" style="width:<?= $mbPct($mbFc - $mbCommit) ?>%" data-tip="<?= e("Still to come at the current pace\n" . $mbM(max(0, $mbFc - $mbCommit))) ?>"></i>
      </span>
      <?php if ($mbFcOver): ?><i class="mb-over" style="left:<?= $mbFcOver[0] ?>%;width:<?= $mbFcOver[1] ?>%" data-tip="<?= e($mbPastBudget($mbFc)) ?>"></i><?php endif; ?>
      <?php if ($mbPlan !== null): ?><i class="mb-plan" style="left:<?= $mbPlan ?>%"></i><?php endif; ?>
    </div>
    <div class="mb-figs">
      <strong class="<?= $budgetAmount !== null && $mbFc > $budgetAmount + 0.005 ? 'err' : '' ?>"><?= e($mbM($mbFc)) ?></strong>
      <?php if ($budgetAmount !== null): $fcGap = $budgetAmount - $mbFc; ?>
        <span class="<?= $fcGap < 0 ? 'err' : 'ok' ?> small"><?= abs($fcGap) < 0.005 ? 'ON BUDGET'
            : e($mbM(abs($fcGap))) . ($fcGap < 0 ? ' OVER BUDGET' : ' UNDER BUDGET') ?></span>
      <?php endif; ?>
      <span class="muted small"><?= e($mbM($mbCommit)) ?> committed so far</span>
    </div>
  </summary>
  <div class="mb-list">
    <table>
      <thead><tr><th>Department</th><th>Status</th><th>Work done</th><th class="num">Committed</th><th class="num">Forecast at the end</th><th class="num">Against its plan</th></tr></thead>
      <tbody><?php foreach ($mbFcRows as $x): $dPlan = $x['plan'] !== null ? $x['forecast'] - (float)$x['plan'] : null; ?>
        <tr><td><i class="mb-key mb-commit"></i><?= e($x['name']) ?></td><td class="muted"><?= e($x['state']) ?></td>
          <td class="muted"><?= e($x['done_text']) ?></td>
          <td class="num"><?= e($mbM($x['spent'])) ?></td><td class="num"><?= e($mbM($x['forecast'])) ?></td>
          <td class="num <?= $dPlan !== null && $dPlan > 0.005 ? 'err' : ($dPlan !== null && $dPlan < -0.005 ? 'ok' : 'muted') ?>"><?=
            $dPlan === null ? '—' : (abs($dPlan) < 0.005 ? 'on plan' : ($dPlan > 0 ? '+' : '−') . e($mbM(abs($dPlan)))) ?></td></tr>
      <?php endforeach; ?>
      <?php foreach ($stepVar['unmatched'] as $role => $amt): ?>
        <tr><td><i class="mb-key mb-tocome"></i><?= e($role) ?></td><td class="muted" colspan="2">signed off, no longer on a department</td>
          <td class="num">—</td><td class="num"><?= e($mbM($amt)) ?></td><td class="num muted">—</td></tr>
      <?php endforeach; ?></tbody>
      <tfoot><tr><th colspan="3">Total</th><th class="num"><?= e($mbM($mbCommit)) ?></th><th class="num"><?= e($mbM($mbFc)) ?></th><th></th></tr></tfoot>
    </table>
    <?php if (!empty($proj['other_total'])): ?>
      <p class="muted small">Other expenses (<?= e($mbM($proj['other_total'])) ?>) are not in this forecast, so a cost that is
        entered as an expense and later invoiced is not counted twice.</p>
    <?php endif; ?>
  </div>
  </details>
  <?php endif; ?>

  <div class="mb-legend small">
    <span><i class="mb-people"></i>people</span>
    <?php if (!empty($proj['other_total'])): ?><span><i class="mb-other"></i>other</span><?php endif; ?>
    <?php if (!empty($proj['studio_total'])): ?><span><i class="mb-studio"></i>studio fixed cost</span><?php endif; ?>
    <span><i class="mb-paid"></i>paid</span>
    <span><i class="mb-unpaid"></i>unpaid</span>
    <?php if ($mbFc !== null): ?><span><i class="mb-commit"></i>committed so far</span><span><i class="mb-tocome"></i>still to come</span><?php endif; ?>
    <span><i class="mb-over"></i>past the approved budget</span>
    <span><i class="mb-key-plan"></i>the approved budget</span>
    <span class="muted">· hover a bar for details, click a row for the list behind it</span>
  </div>

  <?php // THE TWO FINAL BALANCES, as tiles under the bars. The sign is spelled
        // out, as on Budget vs Expenses. The TINT is on these two and nowhere
        // else (David, 2026-10-12: the colour goes on "just the final balance
        // number"): amber while not settled, green once it really is over.
        // $finalClass is computed once so the two can never disagree. ?>
  <?php $finalClass = $isFinal ? 'tile-final' : 'tile-pending'; ?>
  <div class="mb-finals">
    <div class="<?= $finalClass ?>">
      <div><span class="muted small">Final balance — invoiced</span>
        <?php if ($finalVsInvoiced === null): ?>
          <span class="muted small">no approved budget yet</span>
        <?php elseif ($finalVsInvoiced < 0): ?>
          <span class="err small">OVER BUDGET</span>
        <?php else: ?>
          <span class="muted small">approved less everything invoiced</span>
        <?php endif; ?></div>
      <strong class="<?= $finalVsInvoiced !== null && $finalVsInvoiced < 0 ? 'err' : '' ?>">
        <?= $finalVsInvoiced === null ? '—' : e(fmt_money_plain(abs($finalVsInvoiced), $cur)) ?></strong>
    </div>
    <div class="<?= $finalClass ?>">
      <div><span class="muted small">Final balance — paid</span>
        <?php if ($finalVsPaid === null): ?>
          <span class="muted small">no approved budget yet</span>
        <?php elseif ($finalVsPaid < 0): ?>
          <span class="err small">OVER BUDGET</span>
        <?php else: ?>
          <span class="<?= $isFinal ? 'ok' : 'muted' ?> small"><?= $isFinal ? 'FINAL' : e($finalWhy) ?></span>
        <?php endif; ?></div>
      <strong class="<?= $finalVsPaid !== null && $finalVsPaid < 0 ? 'err' : '' ?>">
        <?= $finalVsPaid === null ? '—' : e(fmt_money_plain(abs($finalVsPaid), $cur)) ?></strong>
    </div>
    <?php // PAID INVOICES (David, 2026-12-15: "include a card stating all the paid
          // invoices and the amount"). The same $paid the Invoiced bar shows as
          // paid, and the count of the same invoices, so the two always agree.
          // Opens the Invoices tab: it has no paid-only filter to land on. ?>
    <a class="mb-paid-card" href="?project=<?= $projectId ?>&amp;tab=invoices">
      <div><span class="muted small">Paid invoices</span>
        <span class="muted small"><?= (int)$mbPaidN ?> invoice<?= (int)$mbPaidN === 1 ? '' : 's' ?> paid</span></div>
      <strong><?= e(fmt_money_plain($paid, 'USD')) ?></strong>
    </a>
  </div>
</div>

<?php // Said once, under the strip, because the pair invites exactly this
      // question and David asked it himself: the figure is not final until the
      // last invoice is in AND settled. ?>
<p class="muted small">
  <strong>Final balance</strong> is the approved production budget less what the show has
  actually cost — against everything <em>invoiced</em>, and against what has actually been
  <em>paid</em>. The two meet when the last invoice is settled. Both tiles stay
  <span class="tile-pending" style="padding:1px 5px;border-radius:3px;">amber</span> until every
  staffed position has been invoiced and nothing is outstanding, then turn
  <span class="tile-final" style="padding:1px 5px;border-radius:3px;">green</span>.
  <?php if (!$isFinal && $billed > 0 && $slotsAwaiting > 0): ?>
    Right now <?= (int)$slotsAwaiting ?> staffed position<?= $slotsAwaiting === 1 ? ' has' : 's have' ?>
    no invoice against <?= $slotsAwaiting === 1 ? 'it' : 'them' ?> — the
    <a href="?project=<?= $projectId ?>&amp;tab=invoices">Invoices tab</a> is where they go.
  <?php endif; ?>
</p>

<?php foreach ($fxNotes as $n): ?>
  <div class="flash <?= strpos($n, 'Could not') === 0 || strpos($n, 'could not') !== false ? 'flash-warn' : 'flash-ok' ?>"><?= e($n) ?></div>
<?php endforeach; ?>

<?php if ($proj['mixed_currency']): ?>
  <div class="flash flash-warn">
    People on this show are paid in more than one currency<?php
      $fxUnfixed = array_values(array_diff(fx_project_currencies($proj, $invoices), array_keys($fxRates)));
      if ($fxUnfixed): ?>, and <strong><?= e(implode(', ', $fxUnfixed)) ?></strong> has no exchange rate
      fixed for this project yet<?php endif; ?>, so these totals simply add the numbers together.
    <strong>Treat the expense projection as indicative until that is resolved</strong>:
    <?= fx_available() ? 'fix a rate under Exchange rates below.'
                       : 'import <code>finance_install_11.sql</code> into the finance database to fix one.' ?>
  </div>
<?php endif; ?>

<?php // The rest of "Is the money on track": the sign-off note and the department
      // table, under The money (see the heading and card at the top of the tab). ?>
<?php if ($stepVar) render_step_variance($stepVar); ?>

<?php // "Where the show is", "Cost to date" (with its notes on contracts, missing rates
      // and flat fees, and the person-by-person arithmetic) and "Cost by phase" were here.
      // Removed from the Overview (David, 2026-11-17: "let's remove all this from the
      // finance overview"): "Is the money on track" is the Overview now. ?>


<h3 id="budget-form">Approved production budget</h3>
<p class="muted small">
  Typed in here and nowhere else — it is the one figure on this screen that does not come out
  of Anima. Everything beside it on the strip above is computed: the forecast from the pipeline,
  the staffing and the rates, and the invoice figures from the Invoices tab.
</p>
<?php
// LOCKED ONCE THE KICK-OFF IS SIGNED OFF. David, 2026-10-28: "Only Jorik can
// raise a budget. I can make the budget static after the project sign off but
// he'll need to change it manually." The boxes stay on screen, read-only, so
// the figure is still read in the same place; the save refuses as well
// (save_project_budget()), since a disabled box is no protection on its own.
$budgetFixed = $budgetLock !== null && !$budgetLock['may_change'];
$ro = $budgetFixed ? ' readonly' : '';
if ($budgetLock !== null): ?>
  <p class="<?= $budgetFixed && ($budgetLock['problem'] || !$budgetLock['changers']) ? 'flash flash-warn' : '' ?>">
    🔒 <strong>Fixed at kick-off sign-off</strong><?php if (!empty($budgetLock['signed_at'])): ?>
      on <?= e(substr((string)$budgetLock['signed_at'], 0, 10)) ?><?php endif; ?>.
    <?php if ($budgetLock['problem']): ?>
      <?= e($budgetLock['problem']) ?>
    <?php elseif ($budgetLock['changers']): ?>
      Only <?= e(implode(' or ', $budgetLock['changers'])) ?> can change it<?= $budgetLock['may_change'] ? ' (you can)' : '' ?>,
      and every change is recorded below with a reason.
    <?php else: ?>
      Nobody is ticked to change it yet. An administrator ticks <em>Changes budget</em> on the
      <a href="kickoff.php?project=<?= (int)$projectId ?>&amp;view=people">Kick-off page, under Who signs off</a>.
    <?php endif; ?>
  </p>
<?php endif; ?>
<form method="post" class="money-form">
  <input type="hidden" name="save_budget" value="1">
  <div class="row">
    <?php // Named exactly as the strip names it, because two names for one box
          // is how the client fee came to be typed into it in the first place. ?>
    <label>Approved production budget
      <input name="budget_amount" inputmode="decimal" placeholder="e.g. 85000"<?= $ro ?>
             value="<?= e($budgetAmount !== null ? fmt_num($budgetAmount, 2) : '') ?>">
    </label>
    <label style="flex:0 1 90px;">Currency
      <input name="currency" maxlength="3" style="text-transform:uppercase" value="<?= e($cur) ?>"<?= $ro ?>>
    </label>
    <label>Terms
      <input name="terms" placeholder="e.g. fixed fee, 50% on start" value="<?= e($budget['terms'] ?? '') ?>"<?= $ro ?>>
    </label>
    <?php // Still a textarea, not an input: notes here can run to a paragraph
          // about how a deal is structured, and switching to a single-line field
          // would flatten any newlines already saved the next time somebody
          // pressed Save. It is sized to match the inputs and drags taller. ?>
    <label style="flex:2 1 220px;">Notes
      <textarea name="notes" rows="1"<?= $ro ?>><?= e($budget['notes'] ?? '') ?></textarea>
    </label>
    <?php if ($budgetLock !== null && !$budgetFixed): ?>
      <?php // Required by the save too. Tim and Jorik, 2026-10-28: a change
            // after sign-off keeps "a short reason". ?>
      <label style="flex:2 1 220px;">Why it is changing
        <input name="change_reason" maxlength="500" required placeholder="e.g. client added two episodes">
      </label>
    <?php endif; ?>
    <?php if (!$budgetFixed): ?>
      <div class="row-save"><button type="submit"><?= $budgetLock !== null ? 'Change signed-off budget' : 'Save budget' ?></button></div>
    <?php endif; ?>
  </div>
</form>
<?php if ($budget && !empty($budget['updated_at'])): ?>
  <p class="muted small">Last changed <?= e(substr((string)$budget['updated_at'], 0, 16)) ?><?php
    if (!empty($budget['updated_by'])): ?> by <?= e($budget['updated_by']) ?><?php endif; ?>.</p>
<?php endif; ?>
<?php // BUDGET REQUESTS (David, 2026-11-06): ask Jorik for a change, and his
      // answer. Drawn by includes/budget_requests.php; only on a signed-off
      // budget, since before sign-off it is changed directly. ?>
<?php if ($budgetLock !== null && $configured):
    require_once __DIR__ . '/includes/budget_requests.php';
    budget_requests_render($projectId, $budgetLock, $cur);
endif; ?>
<?php // THE HISTORY, under the box it is the history of: every change made
      // after sign-off, newest first, from finance_install_10.sql. ?>
<?php if ($budgetChanges): ?>
  <h4>Changes since sign-off</h4>
  <table class="data budget-changes">
    <thead><tr><th>When</th><th>Who</th><th class="num">Was</th><th class="num">Now</th><th>Why</th></tr></thead>
    <tbody>
    <?php foreach ($budgetChanges as $bc): ?>
      <tr>
        <td><?= e(substr((string)$bc['changed_at'], 0, 16)) ?></td>
        <td><?= e($bc['changed_by']) ?></td>
        <td class="num"><?= $bc['old_amount'] === null ? '—' : e(fmt_money_plain((float)$bc['old_amount'], (string)($bc['old_currency'] ?: 'USD'))) ?></td>
        <td class="num"><?= $bc['new_amount'] === null ? '—' : e(fmt_money_plain((float)$bc['new_amount'], (string)($bc['new_currency'] ?: 'USD'))) ?></td>
        <td><?= e($bc['reason']) ?><?php if (!empty($bc['also_changed'])): ?>
          <div class="muted small">Also changed: <?= e($bc['also_changed']) ?>.</div><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php elseif ($budgetLock !== null && $configured && !finance_column_exists('budget_changes', 'reason')): ?>
  <p class="muted small">Changes after sign-off are recorded once <code>finance_install_10.sql</code> has been
    imported into the finance database (by hand, in phpMyAdmin). Until then nobody can change this budget.</p>
<?php endif; ?>

<?php endif; ?>
<?php // ---- end OVERVIEW -------------------------------------------------- ?>

<?php // ---- EXPENSE PROJECTION -------------------------------------------- ?>
<?php if ($tab === 'projection'): ?>

<h3>Expense projection</h3>

<?php
// The phase editor sits HERE rather than on the Overview, at David's request.
// It belongs beside the thing it regroups: this table's department bands, its
// subtotals and the export built from them all key on pipeline_steps.department,
// so the question "should Comp be Post-production?" is asked while looking at
// this page and answered without leaving it.
//
// Still a production fact, not a financial one — it is written on the ordinary
// connection and it regroups the crew list and the timeline too.
?>
<?php if ($hasDeptCol && can_edit()): ?>
  <details class="inline-actions">
    <summary>Which phase each department belongs to</summary>
    <p class="muted small">
      A department's phase is what groups it here, on the expense projection, and in the crew list,
      so moving <em>Comp</em> to Post-production regroups every one of them at once. It is a
      <strong>production</strong> fact rather than a financial one, and it is stored with the
      department, not with the money.
      <br>
      The answer is also remembered against the department's <strong>name</strong>, so every future
      project starts with it filled in rather than asking again. Free text: type a phase that
      isn't listed and it becomes one.
    </p>
    <form method="post">
      <input type="hidden" name="save_departments" value="1">
      <table class="review-table">
        <thead><tr><th>Department</th><th>Covers</th><th>Phase</th></tr></thead>
        <tbody>
        <?php foreach (pipeline_steps($pdo, $projectId) as $st): ?>
          <tr>
            <td class="wf-name">
              <span class="dot" style="background:<?= e($st['color'] ?: '#ccc') ?>"></span><?= e($st['name']) ?>
            </td>
            <td class="muted small">
              <?= e(applies_to_phrase($st['applies_to'], $st['applies_to_asset_type'] ?? null)) ?>
            </td>
            <td>
              <input name="department[<?= (int)$st['id'] ?>]" list="phaseOptions"
                     value="<?= e($st['department'] ?? '') ?>" placeholder="no phase set" size="20">
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <datalist id="phaseOptions">
        <?php foreach (department_options($pdo) as $d): ?><option value="<?= e($d) ?>"></option><?php endforeach; ?>
      </datalist>
      <div class="actions"><button type="submit">Save phases</button></div>
    </form>
  </details>
<?php elseif (!$hasDeptCol): ?>
  <p class="muted small warn-text">
    Phases need migration <strong>015</strong>, which hasn't been applied, so every row below
    groups as <em>Unassigned</em>.
  </p>
<?php endif; ?>


<?php
// ---- Worked out here, DRAWN AT THE FOOT of the tab since 2026-12-01 ----------
//
// (David asked for it at the bottom again on 2026-12-01; the note below is why
// it had been moved up, kept for the record.)
// This sat below the projection until 2026-08-17, and David could not find it:
// the table it followed runs to forty-odd rows on a real show, so the one block
// that says whether the budget is DELIVERABLE was permanently past the fold.
//
// It belongs first. The order a budget is actually built in is: can the plan be
// done at all, then what does it cost. Reading the cost of a plan nobody can
// deliver is answering the second question having skipped the first.
?>
<?php
// ---- MINIMUM vs IDEAL -------------------------------------------------------
//
// The question this answers, and nothing else in the platform could: IS THIS
// BUDGET BUYING A PLAN THAT CAN BE DELIVERED?
//
// The two numbers come from opposite directions and neither is an opinion about
// the other:
//
//   MINIMUM  what the deadline demands of one person per day. Derived from work
//            remaining over working days left over headcount. Nobody types it
//            and nobody can edit it — it is arithmetic on the dates and the
//            progress, and it rises on its own every time either slips.
//   IDEAL    what this project says that work actually takes, per step, on its
//            Days per item on Dates & headcount. Typed from experience, or copied from another
//            project and changed from there.
//
// A minimum ABOVE the ideal is the finding. It does not mean somebody is lazy;
// it means the plan requires a pace the studio does not believe in, and the only
// honest fixes are more people, more time, or less work. Reading it beside the
// budget is the point — those three fixes all cost money, which is the screen
// you are on.
// ⚠ THE MINIMUM COMES FROM step_quota(), NOT FROM dashboard_steps().
//
// This used the dashboard's figure until David noticed the two screens giving
// different answers for the same step: Dates & headcount said 0.85 a day for
// CH sheet, this table said 1.86. Both were arithmetically correct and they were
// answering different questions.
//
//   step_quota()      applies coverage_pct — 39% of 13 characters is 5.1 items.
//   dashboard_steps() ignores coverage by design (2026-08-12: real N/A markings
//                     beat the coverage estimate) and counts from TODAY.
//
// The dashboard's reading is right for a show in flight, where items have been
// marked N/A and what matters is the pace from here. It is wrong for THIS table,
// which asks whether the plan as drawn can be delivered — where coverage is the
// only statement of scope there is. Counting all 13 characters through a step
// that touches 5 overstates the required pace by two and a half times.
//
// ⚠ AND THE WINDOW IS THE STEP'S OWN DATES, START TO DEADLINE, passed to
// step_quota() as its "today". Left to itself step_quota() counts from today once
// a step has started, and that is a different question. David, 2026-09-17: on its
// deadline day the Animatic read 0.5 a day here, the whole deliverable over the one
// day left, while Dates & headcount read 0.13, the same deliverable over the four
// working days it was planned in, and the verdict called a finished plan 50% over
// the ideal. The planning window is what Dates & headcount has used since
// 2026-09-01, for the reason written at `var from` in assets/wizard.js: a plan must
// not rot while you look at it. A step with no start date is counted from today,
// exactly as that screen counts it.
//
// So this table and Dates & headcount give the same minimum for every step, by
// construction. "Can we still make it from today" is the dashboard's question.
$quotaRows = [];
$quotaOver = 0;
try {
    $qEstimates = project_estimates($pdo, $projectId);
    $qRetake    = project_retake_pct($pdo, $projectId);

    foreach (pipeline_steps($pdo, $projectId) as $st) {
        $planFrom = !empty($st['start_date']) ? (string)$st['start_date'] : null;
        $q = step_quota($pdo, $projectId, $st, $planFrom, $qEstimates, $qRetake);
        // Measured from its own start, a deadline before the start is not one that
        // "has already passed", which is how step_quota() words it. Said as it is.
        if ($planFrom !== null && !empty($st['deadline']) && $st['deadline'] < $planFrom) {
            array_unshift($q['problems'], 'The deadline is before the start date.');
        }

        // The number the budget below is built on, from its one reader: this
        // project's own ideal since 2026-09-17. Every step has one, so every step
        // is a row; until then only steps the type sheet covered were.
        $idealDays    = effective_days_per_unit($pdo, $projectId, $st);
        $idealPerDay  = $idealDays > 0 ? 1 / $idealDays : null;
        $minPerArtist = isset($q['per_artist_day']) && $q['per_artist_day'] !== null
                      ? (float)$q['per_artist_day'] : null;

        $over = ($minPerArtist !== null && $idealPerDay !== null && $idealPerDay > 0)
              ? $minPerArtist / $idealPerDay : null;
        if ($over !== null && $over > 1.05) $quotaOver++;

        $quotaRows[] = [
            'q' => $q, 'step' => $st,
            'ideal_per_day' => $idealPerDay,
            'min_per_artist' => $minPerArtist,
            'over' => $over,
        ];
    }
} catch (Throwable $e) {
    $quotaRows = [];
}
?>


<?php
// WHERE THE DAYS CAME FROM, said in one line rather than left to be worked out
// from the per-row marks below. Since 2026-09-17 every row is costed from this
// project's own ideal quotas. Before database update 034 the old rule stands: the
// type sheet's standard, falling back to what this project was planned at.
$onIdeal    = (int)($proj['rows_on_ideal'] ?? 0);
$onEstimate = (int)($proj['rows_on_estimate'] ?? 0);
?>
<?php if (ideals_per_project($pdo)): ?>
  <p class="muted small ok">
    Every row below is costed from this project's own days per item, set on
    <a href="wizard.php?project=<?= $projectId ?>&amp;step=6">Dates &amp; headcount</a>, which no other project shares.
  </p>
<?php elseif (!($proj['standards_ready'] ?? false)): ?>
  <div class="flash flash-warn">
    <strong>Ideal quotas are not available</strong> (migration 026 has not been applied), so every
    figure below is costed from this project's own estimates instead of the studio standard.
  </div>
<?php elseif ($onEstimate > 0): ?>
  <div class="flash flash-warn">
    <strong><?= $onEstimate ?></strong> of <?= $onIdeal + $onEstimate ?> rows have
    <strong>no studio standard</strong> for <?= e($proj['project_type'] ?? '') ?> projects, so they
    are costed from what this project was planned at. Those are marked
    <em>est.</em> below.
    <a href="wizard.php?project=<?= $projectId ?>&amp;step=6">See the days per item →</a>
  </div>
<?php elseif ($onIdeal > 0): ?>
  <p class="muted small ok">
    Every row below is costed from the studio's ideal quota for
    <?= e($proj['project_type'] ?? '') ?> projects.
  </p>
<?php endif; ?>

<p class="page-actions">
  <a class="button" href="export_projection.php?project=<?= $projectId ?>">Download as Excel ↓</a>
  <span class="muted small">
    Built live from the numbers below, in the fifteen-column shape of
    <code>RTC_ExpenseProjection_v01.xlsx</code>, phase bands, subtotals, grand total and the
    summary block. Because it comes out of the same calculation this page draws, the file and the
    screen cannot disagree.
  </span>
</p>

<?php
// The retake allowance is the single reason a generated projection reads lower
// than a sheet built by hand: the reference sheet applies "+10% RTK" to every
// day-rate line and this project has no allowance set, so nothing is uplifted.
// Said here rather than left to be discovered by comparing two files column by
// column — which is how it was found.
$retakePct = project_retake_pct($pdo, $projectId);
if ($retakePct <= 0):
?>
  <div class="flash flash-warn">
    <strong>No retake allowance is set on this project</strong>, so every figure below is the
    work as estimated with nothing added for revisions. A hand-built sheet carrying
    <em>+10% RTK</em> will read about 10% higher on every day-rate line, and that difference is
    this setting rather than a disagreement about the maths.
    <a href="wizard.php?project=<?= $projectId ?>&amp;step=1">Set it on the Basics screen →</a>
  </div>
<?php else: ?>
  <p class="muted small">
    A retake allowance of <strong>+<?= e(fmt_num($retakePct, 0)) ?>%</strong> is applied to days
    per item, so these figures already include revision time.
  </p>
<?php endif; ?>

<?php if (!$proj['rows']): ?>
  <p class="muted">No departments yet.</p>
<?php else: ?>
  <?php // BULK RATES. Its own form, outside the table, because every row already
        // carries a single-rate form and forms cannot nest. The tick boxes in
        // the table join this form through their form="" attribute. Roles are
        // listed once each, in the order the table draws them.
        $bulkRoles = [];
        foreach ($proj['rows'] as $r) {
            if ($r['crew_id']) $bulkRoles[(string)$r['role']] = true;
        } ?>
  <form method="post" id="bulk-rates" class="bulk-rates">
    <input type="hidden" name="bulk_rates" value="1">
    <input type="hidden" name="confirm_people" value="0">
    <strong>Set a rate for many rows</strong>
    <span class="muted small" id="bulk-count">0 selected</span>
    <label class="small">Full departments selection
      <select id="bulk-role">
        <option value="">choose…</option>
        <?php foreach (array_keys($bulkRoles) as $role): ?>
          <option value="<?= e($role) ?>"><?= e($role) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button type="button" class="secondary" id="bulk-clear">Unselect all</button>
    <span class="bulk-apply">
      <input name="day_rate" inputmode="decimal" size="6" placeholder="rate" aria-label="Rate for the selected rows">
      <select name="rate_unit" aria-label="Unit for the selected rows" class="rate-unit-pick">
        <option value="auto">per second on seconds Departments, else per day</option>
        <option value="day">per day</option>
        <option value="second">per second</option>
      </select>
      <button type="submit">Apply to selection</button>
    </span>
    <span class="muted small">The rate is in USD; a contract in another currency is converted at this project's
      fixed rate. The first choice follows the pipeline: a Department ticked "seconds" is paid per second.</span>
  </form>

  <?php // A hover "i" for a column header (.info-tip in assets/style.css). $right
        // opens it leftwards, for the columns near the table's right edge. ?>
  <?php $colTip = function (string $what, string $html, bool $right = false): string {
      return '<span class="info-tip' . ($right ? ' info-tip-left' : '') . '" tabindex="0" aria-label="About '
           . e($what) . '"><span class="info-tip-i">i</span><span class="info-tip-body" role="tooltip">'
           . $html . '</span></span>';
  }; ?>
  <div class="grid-scroll">
  <table class="proj-table">
    <thead>
      <tr>
        <th>Role / Position</th><th>Artist</th><th>Rate</th>
        <th class="num">Days</th><th class="num">Months</th><th class="num">Projected<?= $colTip('Projected', '<strong>Projected</strong> is this person\'s days times their rate. '
          . '<strong>Months</strong> is days ÷ ' . (int)DAYS_PER_MONTH . ', the working days in a month. '
          . 'A day is ' . e(fmt_num($proj['hours_per_day'], 1)) . ' hours on this project. Worked out every time the page loads, never stored.') ?></th>
        <?php // Says WHOLE STEP because it is the one column here that is not
              // per-row: Days, Months and Projected are all one person's share,
              // and reading this as theirs too is what made the export charge
              // every animator for all of the footage. ?>
        <th class="num" title="The department's total. Days, Months and Projected are one person's share of it.">Units
          <span class="muted">(department)</span></th>
        <th class="num">Actual days<?= $colTip('Actual days', '<strong>Actual days</strong> is the time logged by this '
          . 'person in this department. <em>+ days</em> logs days for them here with no task, adding to what they '
          . 'logged (it counts on their statement too).', true) ?></th>
        <th class="num">Logged
          <span class="muted">× rate</span><?= $colTip('Logged × rate', '<strong>Logged × rate</strong> is the actual days at '
          . 'this row\'s rate: what the work done so far is worth. An estimate beside the invoices, never counted in '
          . 'Actual or Difference. A flat fee or a per-second rate has no days to price.', true) ?></th>
        <th class="num">Actual<?= $colTip('Actual', '<strong>Actual</strong> comes from the invoices attached to this '
          . 'position, not from days times a rate. A dash means nothing was invoiced, which is not the same as free. '
          . 'Invoices that name no position are not in it.', true) ?></th>
        <th class="num">Difference<?= $colTip('Difference', '<strong>Difference</strong> is projected minus actual: '
          . 'green means it cost less than planned. On a subtotal it is the whole phase\'s projection minus what has '
          . 'been invoiced so far, so it also counts the rows nobody has invoiced yet.', true) ?></th>
        <?php // David, 2026-11-04: "a check mark to state if the artist or account
              // has already finished worked and so we can say the difference
              // between actual vs projected is final". ?>
        <th>Done<?= $colTip('Done', 'Tick <strong>Done</strong> when somebody has finished on this position: '
          . 'no more invoices are expected, so its Difference is marked <em>final</em>. A subtotal is final once '
          . 'every row in it is done.', true) ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($proj['by_department'] as $dept => $group): ?>
      <tr class="track-group"><td colspan="12">
        <label class="bulk-tick" title="Tick every row in <?= e($dept) ?>">
          <input type="checkbox" class="bulk-dept-all" data-dept="<?= e($dept) ?>"
                 aria-label="Tick every row in <?= e($dept) ?>"></label>
        <span class="group-badge"><?= e(strtoupper($dept)) ?></span>
        <span class="muted small"><?= (int)($group['people'] ?? count($group['rows'])) ?> people ·
          <?= e(fmt_num($group['days'], 1)) ?> days</span>
      </td></tr>

      <?php $groupOpen = 0; // rows with a person still not marked finished
            foreach ($group['rows'] as $r):
              $rKey = (int)$r['crew_id'] . '|' . (int)$r['step']['id'];
              $rDone = $r['crew_id'] && isset($doneMap[$rKey]);
              if ($r['crew_id'] && !$rDone) $groupOpen++; ?>
        <tr<?= $rDone ? ' class="pos-done"' : '' ?>>
          <td class="wf-name">
            <?php if ($r['crew_id']): ?>
              <input type="checkbox" class="bulk-row" form="bulk-rates" name="crew_ids[]"
                     value="<?= (int)$r['crew_id'] ?><?= !empty($r['own_position']) ? ':' . (int)$r['step']['id'] : '' ?>"
                     data-own="<?= !empty($r['own_position']) ? '1' : '0' ?>" data-dept="<?= e($dept) ?>"
                     data-role="<?= e((string)$r['role']) ?>" data-slot="<?= $r['is_slot'] ? '1' : '0' ?>"
                     data-name="<?= e((string)$r['artist']) ?>"
                     aria-label="Tick <?= e((string)$r['artist']) ?> for a bulk rate">
            <?php endif; ?>
            <span class="dot" style="background:<?= e($r['step']['color'] ?: '#ccc') ?>"></span><?= e($r['role']) ?>
          </td>
          <?php // WHO INVOICED IT (David, 2026-11-04). A position can be invoiced
                // by artists other than the one holding it ("Luka + 2 others"),
                // and a step-level line lists everybody who invoiced the step.
                // The amounts are in the tooltip, in dollars like Actual. ?>
          <?php $others = array_values(array_filter($r['payees'] ?? [],
                    fn($pp) => !$r['crew_id'] || (int)($pp['crew_id'] ?? 0) !== (int)$r['crew_id']));
                $othersTip = implode("\n", array_map(fn($pp) => $pp['name'] . ': ' . number_format($pp['amount'], 2), $r['payees'] ?? [])); ?>
          <td>
            <?php if (!empty($r['step_level'])): ?>
              <span class="muted small" title="<?= e($othersTip) ?>">invoiced to the department:
                <?= e(implode(', ', array_map(fn($pp) => $pp['name'], $others))) ?></span>
            <?php elseif ($r['crew_id']): ?>
              <a href="person.php?project=<?= $projectId ?>&amp;crew=<?= (int)$r['crew_id'] ?>&amp;from=finance"><?= e($r['artist']) ?></a>
              <?php if ($r['is_slot']): ?><span class="slot-tag">slot</span><?php endif; ?>
              <?php if ($others): ?>
                <div class="muted small" title="<?= e($othersTip) ?>">+ <?= count($others) === 1
                    ? e($others[0]['name']) : count($others) . ' others' ?></div>
              <?php endif; ?>
            <?php else: ?>
              <span class="warn-text small">nobody assigned</span>
            <?php endif; ?>
          </td>
          <?php // EDITABLE HERE. A rate belongs to a PERSON, not to this row —
                // crew_terms is keyed on crew_id alone — so setting it here sets
                // it everywhere that person appears, on this project and every
                // other. The exception is a position with its OWN contract
                // (finance_install_13, 2026-10-29): its box edits that contract,
                // on this show only, and says "own contract". The note under the table says so, because two rows for
                // the same artist changing together would otherwise look like a
                // bug.
                //
                // It posts and reloads rather than saving in the background: the
                // Projected column, the subtotals, the grand total and the margin
                // all move with it, and every one of them comes from
                // expense_projection(). Recomputing them in the browser would be
                // a second implementation of the money, free to disagree with
                // the first. ?>
          <td class="small">
            <?php if ($r['crew_id'] && !empty($r['from_salary'])): ?>
              <?php // A SALARY (2026-11-11): the rate is worked out from it on the
                    // person page and cannot be typed here. ?>
              <span class="rate-edit"><input value="<?= e(fmt_num(round((float)$r['rate'], 2), 2)) ?>" size="6" readonly
                     class="rate-from-salary" aria-label="Day rate for <?= e((string)$r['artist']) ?>, from salary"></span>
              <span class="muted"><?= e($r['currency'] ?: 'USD') ?> / day</span>
              <div class="muted small" title="Monthly salary ÷ <?= SALARY_DAYS_PER_MONTH ?> working days; change the salary on the person page">salary calculation</div>
            <?php elseif ($r['crew_id']): ?>
              <form method="post" class="rate-edit">
                <input type="hidden" name="set_rate" value="1">
                <input type="hidden" name="crew_id" value="<?= (int)$r['crew_id'] ?>">
                <?php if (!empty($r['own_position'])): ?>
                  <input type="hidden" name="step_id" value="<?= (int)$r['step']['id'] ?>">
                <?php endif; ?>
                <?php // Saves on leaving the field, the same submit-on-change the
                      // role picker and the status dropdown use. ?>
                <?php // DOLLARS FIRST (David, 2026-11-02): a contract in another
                      // currency with a fixed rate shows its dollar rate in the
                      // box, like the Projected column, and its own currency
                      // under it. in_usd tells the save to convert back. ?>
                <?php $boxUsd = !empty($r['fx']) && $r['rate_usd'] !== null; ?>
                <?php if ($boxUsd): ?><input type="hidden" name="in_usd" value="1"><?php endif; ?>
                <input name="day_rate" inputmode="decimal" size="6" onchange="this.form.submit()"
                       value="<?= $r['rate'] !== null ? e(fmt_num(round((float)($boxUsd ? $r['rate_usd'] : $r['rate']), 2), 2)) : '' ?>"
                       placeholder="set" aria-label="Day rate for <?= e((string)$r['artist']) ?>"
                       class="<?= $r['rate'] === null ? 'rate-unset' : '' ?>">
                <?php // DAY OR SECOND (David, 2026-12-14). With no rate yet, a row on a
                      // Department measured in seconds starts on "second": the
                      // pipeline decides, the picker overrides. An hourly or flat
                      // contract shows its own unit as a third choice, so opening
                      // the row never quietly turns it into days. ?>
                <?php $secDept = !empty($r['step']['tracks_seconds']);
                      $unitNow = $r['rate'] !== null ? (string)($r['rate_unit'] ?: 'day') : ($secDept ? 'second' : 'day'); ?>
                <span class="muted"><?= e($boxUsd ? 'USD' : ($r['currency'] ?: 'USD')) ?> /</span>
                <select name="rate_unit" class="rate-unit-pick" onchange="this.form.submit()"
                        aria-label="Unit of the rate for <?= e((string)$r['artist']) ?>">
                  <?php foreach (array_unique(['day', 'second', $unitNow]) as $u): ?>
                    <option value="<?= e($u) ?>" <?= $u === $unitNow ? 'selected' : '' ?>><?= e($u) ?></option>
                  <?php endforeach; ?>
                </select>
                <?php if (!empty($r['own_position'])): ?>
                  <div class="muted small" title="This position has its own contract on this show; the box changes it here only">own contract</div>
                <?php endif; ?>
                <?php if ($boxUsd): ?>
                  <div class="muted small" title="<?= e(fx_describe($r['fx'])) ?>">(<?= e(number_format((float)$r['rate'], 2) . ' ' . $r['currency']) ?>)</div>
                <?php endif; ?>
              </form>
            <?php else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td class="num" title="Rounded up to whole days, from <?= e(fmt_num((float)($r['days_exact'] ?? $r['days']), 2)) ?>"><?= !empty($r['step_level']) ? '<span class="muted">—</span>' : e(fmt_num($r['days'], 2)) ?>
            <?php // Which number produced these days. An unmarked row rests on a
                  // studio decision; an "est." row rests on one project's guess,
                  // and the difference matters the moment a budget is queried. ?>
            <?php if (!empty($r['rate_mismatch'])): ?>
              <?php // A per-second rate on a step that is not measured in seconds.
                    // There is nothing to multiply it by, so the row is unpriced
                    // rather than costed against an item count — which would be a
                    // confident wrong number nothing on screen would question. ?>
              <div class="err small">rate is per second, this department is not</div>
            <?php endif; ?>
            <?php // A supervision position is costed from its dates, not from a
                  // quota, and the row says which dates. ?>
            <?php if (!empty($r['supervision'])): ?>
              <div class="muted small"><?= $r['start_date'] && $r['end_date']
                  ? e($r['start_date'] . ' → ' . $r['end_date'])
                  : '<a href="wizard.php?project=' . $projectId . '&amp;step=6#supervision">set its dates</a>' ?></div>
            <?php endif; ?>
            <?php if (($r['days_source'] ?? '') === 'estimate'): ?>
              <span class="est-tag" title="No studio standard for this department, so this row is costed from the project's own estimate">est.</span>
            <?php endif; ?>
          </td>
          <td class="num muted"><?= !empty($r['step_level']) ? '—' : e(fmt_num($r['months'], 2)) ?></td>
          <td class="num"><?= $r['cost'] === null ? '<span class="muted">—</span>' : e(number_format($r['cost'], 2)) ?>
            <?php if (($r['cost_own'] ?? null) !== null): ?>
              <div class="muted small"><?= e(number_format($r['cost_own'], 2) . ' ' . $r['currency']) ?></div>
            <?php endif; ?></td>
          <?php // 1dp, not 0. Whole numbers still print clean because fmt_num()
                // trims the trailing zero, but 40.5 seconds of footage was
                // rendering as "41" — overstating the show and disagreeing with
                // the export, which writes the column at full precision. ?>
          <td class="num muted" title="The whole department. The Days column beside it is this row's share of it."><?=
                (!empty($r['step_level']) ? '—' : e(fmt_num($r['units'], 1))) ?></td>
          <?php // EDITABLE FOR ADMINS (David, 2026-11-05). "+ days" logs time for
                // this person on this step with no task (migration 076): it adds
                // to what they logged, never replaces it, and each entry can be
                // removed here. Not on supervision or step-level lines, which
                // have no lane to log on. ?>
          <?php $sdKey = (int)$r['crew_id'] . '|' . (int)$r['step']['id'];
                $sdRows = $stepDays[$sdKey] ?? [];
                $sdMins = array_sum(array_map(fn($x) => (int)$x['minutes'], $sdRows));
                $sdEditable = $r['crew_id'] && (int)$r['step']['id'] > 0 && empty($r['supervision']) && empty($r['step_level']); ?>
          <td class="num muted days-cell"><?= $r['actual_days'] > 0 ? e(fmt_num($r['actual_days'], 2)) : '—' ?>
            <?php if ($sdMins > 0): ?>
              <div class="small" title="Typed from Finance, not logged by the artist">incl. <?= e(fmt_hours($sdMins)) ?> typed</div>
            <?php endif; ?>
            <?php if ($sdEditable): ?>
              <details class="days-edit">
                <summary title="<?= $stepDaysReady ? 'Log days for this person in this department' : 'Needs migration 076 (migrate.php)' ?>">+ days</summary>
                <?php if (!$stepDaysReady): ?>
                  <p class="small warn-text">Needs migration 076. Open migrate.php to run it.</p>
                <?php else: ?>
                  <form method="post">
                    <input type="hidden" name="add_step_days" value="1">
                    <input type="hidden" name="crew_id" value="<?= (int)$r['crew_id'] ?>">
                    <input type="hidden" name="step_id" value="<?= (int)$r['step']['id'] ?>">
                    <input name="days" inputmode="decimal" size="4" placeholder="days" required
                           aria-label="Days to log for <?= e((string)$r['artist']) ?>">
                    <input type="date" name="log_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"
                           aria-label="The day it was worked">
                    <button type="submit">Log</button>
                  </form>
                  <?php foreach ($sdRows as $sd): ?>
                    <form method="post" class="days-entry" onsubmit="return confirm('Remove this entry?');">
                      <span class="small"><?= e(fmt_hours((int)$sd['minutes'])) ?> · <?= e((string)$sd['log_date']) ?>
                        <?= !empty($sd['entered_name']) ? '· ' . e((string)$sd['entered_name']) : '' ?></span>
                      <button type="submit" name="remove_step_days" value="<?= (int)$sd['id'] ?>" class="link-danger">remove</button>
                    </form>
                  <?php endforeach; ?>
                <?php endif; ?>
              </details>
            <?php endif; ?>
          </td>
          <?php // Muted and apart from Actual: an estimate of the work done, never
                // the money billed (David, 2026-11-02). A flat or per-second rate
                // has no days to price, and says so rather than showing a dash
                // that reads as "nothing logged". ?>
          <td class="num muted"><?php if (($r['logged_value'] ?? null) !== null): ?><?=
                e(number_format($r['logged_value'], 2)) ?><?php
              elseif ($r['actual_days'] > 0 && in_array($r['rate_unit'], ['flat', 'second'], true)): ?><span
                class="small" title="This rate is not by the day, so logged days cannot be priced">not by day</span><?php
              else: ?>—<?php endif; ?></td>
          <?php // ⚠ AN INVOICE SHOWS WHETHER OR NOT ANY TIME WAS LOGGED (2026-11-02).
                // This cell used to wait for logged days: a leftover from 2026-08-17,
                // when actual cost WAS logged days x rate and had nothing to show
                // without them. Since 2026-08-18 it is the invoices, which do not
                // depend on the time log, so the wait only hid them. On MSD every
                // Pre-production row showed a dash under a subtotal of 12,575,
                // because the subtotal (and the export) never waited. ?>
          <td class="num"><?= $r['actual_cost'] === null
                ? '<span class="muted">—</span>' : e(number_format($r['actual_cost'], 2)) ?></td>
          <?php // Red over, green under, and plain on exactly the plan (David,
                // 2026-11-04: a 0.00 in green read as a saving). Half a cent,
                // because a float sum of invoices does not land on 0.0. ?>
          <td class="num <?= $r['variance'] !== null && abs($r['variance']) >= 0.005
                ? ($r['variance'] < 0 ? 'err' : 'ok') : '' ?>">
            <?= $r['variance'] === null
                ? '<span class="muted">—</span>' : e(number_format($r['variance'], 2)) ?>
            <?php if ($rDone && $r['variance'] !== null): ?><br><span class="muted small">final</span><?php endif; ?>
          </td>
          <?php // Ticks and posts at once, like the rate box. Admin-only page. ?>
          <td class="pos-done-cell">
            <?php if ($r['crew_id']): ?>
              <form method="post">
                <input type="hidden" name="set_done" value="1">
                <input type="hidden" name="crew_id" value="<?= (int)$r['crew_id'] ?>">
                <input type="hidden" name="step_id" value="<?= (int)$r['step']['id'] ?>">
                <input type="hidden" name="done" value="<?= $rDone ? '0' : '1' ?>">
                <input type="checkbox" <?= $rDone ? 'checked' : '' ?> onchange="this.form.submit()"
                       <?= $doneReady ? '' : 'disabled' ?>
                       title="<?= e(!$doneReady
                           ? 'Needs finance_install_14.sql imported into the finance database'
                           : ($rDone ? 'Finished (' . ($doneMap[$rKey]['done_by'] ?? '') . ', '
                               . substr((string)($doneMap[$rKey]['done_at'] ?? ''), 0, 10) . '). Untick if more work comes.'
                               : 'Tick when ' . $r['artist'] . ' has finished here: the Difference is then final')) ?>"
                       aria-label="<?= e($r['artist'] . ' finished on ' . $r['role']) ?>">
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>

      <tr class="subtotal">
        <td colspan="5"><?= e($dept) ?> subtotal</td>
        <td class="num"><strong><?= e(number_format($group['cost'], 2)) ?></strong></td>
        <td></td><td></td>
        <td class="num muted"><?= $group['logged'] > 0 ? e(number_format($group['logged'], 2)) : '—' ?></td>
        <td class="num"><?= $group['actual'] > 0 ? e(number_format($group['actual'], 2)) : '—' ?></td>
        <td class="num"><?= $group['actual'] > 0 ? e(number_format($group['cost'] - $group['actual'], 2)) : '—' ?>
          <?php if ($group['actual'] > 0 && $groupOpen === 0): ?><br><span class="muted small">final</span><?php endif; ?></td>
        <td class="muted small"><?= $groupOpen === 0 ? 'all done' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr>
        <th colspan="5">Total projected, people</th>
        <th class="num"><?= e(fmt_money_plain($proj['total'], $proj['currency'])) ?></th>
        <th></th><th></th>
        <th class="num muted"><?= ($proj['logged_total'] ?? 0) > 0 ? e(number_format($proj['logged_total'], 2)) : '—' ?></th>
        <th class="num"><?= $proj['actual_total'] > 0 ? e(number_format($proj['actual_total'], 2)) : '—' ?></th>
        <th class="num"><?= $proj['actual_total'] > 0
              ? e(number_format($proj['total'] - $proj['actual_total'], 2)) : '—' ?></th>
        <th></th>
      </tr>
      <?php // Studio days counted into the total (David, 2026-12-01: "we need to
            // include the studio days in the total budget"). The days are their own
            // block below, not a position, so they join here at the foot only. ?>
      <?php if (!empty($proj['studio_total'])): ?>
      <tr>
        <?php // Named "Studio fixed cost", with the days booked on Dates & headcount
              // in the Days and Months columns (David, 2026-12-01). ?>
        <?php $sdDays = (float)($proj['studio']['planned_days'] ?? 0);
              // Actual days, Logged × rate and Actual too (David, 2026-12-01: "make
              // sure we're reflecting the logged x rate and actual expense"). The
              // studio has no invoices: what is charged is the time leadership logs
              // (2026-11-24), so its Actual IS logged days × the studio day rate.
              $sdLoggedDays = (float)($proj['studio']['logged_days'] ?? 0);
              $sdActual     = (float)($proj['studio']['logged_value'] ?? 0);
              $allActual    = (float)$proj['actual_total'] + $sdActual;
              $allTotal     = (float)$proj['total'] + (float)$proj['studio_total']; ?>
        <th colspan="3" class="muted">+ Studio fixed cost <a href="#studio-days" class="small">(below)</a></th>
        <th class="num"><?= $sdDays > 0 ? e(fmt_num($sdDays, 1)) : '—' ?></th>
        <th class="num"><?= $sdDays > 0 ? e(fmt_num($sdDays / DAYS_PER_MONTH, 2)) : '—' ?></th>
        <th class="num"><?= e(fmt_money_plain($proj['studio_total'], 'USD')) ?></th>
        <th></th>
        <th class="num"><?= $sdLoggedDays > 0 ? e(fmt_num($sdLoggedDays, 1)) : '—' ?></th>
        <th class="num muted"><?= $sdActual > 0 ? e(number_format($sdActual, 2)) : '—' ?></th>
        <th class="num"><?= $sdActual > 0 ? e(number_format($sdActual, 2)) : '—' ?></th>
        <th class="num"><?= $sdActual > 0 ? e(number_format((float)$proj['studio_total'] - $sdActual, 2)) : '—' ?></th>
        <th></th>
      </tr>
      <tr>
        <th colspan="5">Total projected, people and studio fixed cost</th>
        <th class="num"><?= e(fmt_money_plain($allTotal, $proj['currency'])) ?></th>
        <th></th><th></th>
        <th class="num muted"><?php $allLogged = (float)($proj['logged_total'] ?? 0) + $sdActual; ?>
          <?= $allLogged > 0 ? e(number_format($allLogged, 2)) : '—' ?></th>
        <th class="num"><?= $allActual > 0 ? e(number_format($allActual, 2)) : '—' ?></th>
        <th class="num"><?= $allActual > 0 ? e(number_format($allTotal - $allActual, 2)) : '—' ?></th>
        <th></th>
      </tr>
      <?php endif; ?>
    </tfoot>
  </table>
  </div>

  <script>
  // Bulk rates: ticking by department or role, the running count, and the
  // warning before a real person's rate is rewritten on every show. The server
  // refuses people without confirm_people=1, so this is the ask, not the guard.
  (function () {
    var form = document.getElementById('bulk-rates');
    if (!form) { return; }
    var rows = Array.prototype.slice.call(document.querySelectorAll('.bulk-row'));
    var count = document.getElementById('bulk-count');
    function refresh() {
      var n = rows.filter(function (b) { return b.checked; }).length;
      count.textContent = n + ' selected';
      document.querySelectorAll('.bulk-dept-all').forEach(function (all) {
        var mine = rows.filter(function (b) { return b.dataset.dept === all.dataset.dept; });
        var on = mine.filter(function (b) { return b.checked; }).length;
        all.checked = mine.length > 0 && on === mine.length;
        all.indeterminate = on > 0 && on < mine.length;
      });
    }
    rows.forEach(function (b) { b.addEventListener('change', refresh); });
    document.querySelectorAll('.bulk-dept-all').forEach(function (all) {
      all.addEventListener('change', function () {
        rows.forEach(function (b) { if (b.dataset.dept === all.dataset.dept) { b.checked = all.checked; } });
        refresh();
      });
    });
    document.getElementById('bulk-role').addEventListener('change', function () {
      var role = this.value;
      if (role !== '') {
        rows.forEach(function (b) { if (b.dataset.role === role) { b.checked = true; } });
      }
      this.value = '';
      refresh();
    });
    document.getElementById('bulk-clear').addEventListener('click', function () {
      rows.forEach(function (b) { b.checked = false; });
      refresh();
    });
    form.addEventListener('submit', function (ev) {
      var picked = rows.filter(function (b) { return b.checked; });
      if (!picked.length) { ev.preventDefault(); alert('Tick at least one row first.'); return; }
      if (form.day_rate.value.trim() === '') { ev.preventDefault(); alert('Type the rate to apply.'); return; }
      var people = [];
      picked.forEach(function (b) {
        // A position with its own contract changes on this show only.
        if (b.dataset.slot !== '1' && b.dataset.own !== '1' && people.indexOf(b.dataset.name) < 0) { people.push(b.dataset.name); }
      });
      form.confirm_people.value = '0';
      if (people.length) {
        if (!confirm('These are real people, not slots:\n\n  ' + people.join('\n  ')
            + '\n\nA person\'s rate is theirs everywhere, so this changes it on every show '
            + 'they are booked on, not just this one. Apply anyway?')) {
          ev.preventDefault();
          return;
        }
        form.confirm_people.value = '1';
      }
    });
    refresh();
  }());
  </script>

  <?php // The column meanings live in the "i" beside each header now (David,
        // 2026-12-01: "instead of having all this paragraph let's just have a
        // small circle button"). Only a missing update is still said here. ?>
  <?php if (!$doneReady): ?>
    <p class="warn-text small">The Done ticks need <code>finance_install_14.sql</code> imported into the
      finance database first.</p>
  <?php endif; ?>

  <?php if ($proj['unpriced_days'] > 0): ?>
    <p class="flash flash-warn">
      <strong><?= e(fmt_num($proj['unpriced_days'], 1)) ?> person-days have no rate behind them</strong>,
      mostly lanes still held by unfilled slots. Those days are <em>excluded</em> from the total
      rather than counted as free, so the real cost is higher than it says. Type one into the
      <strong>Rate</strong> column above and every figure on this page moves with it.
    </p>
  <?php endif; ?>
<?php endif; ?>

<?php if ($unattached > 0): ?>
  <p class="flash flash-warn">
    <strong><?= e(fmt_money_plain($unattached, $cur)) ?> of invoices name no position</strong>,
    a kill fee, a one-off, or simply nobody picked one. That money counts against the budget but
    cannot appear on a row above, because spreading it across rows would put a figure into a
    subtotal that nobody agreed to. Edit those invoices to attach them, or leave them as they are.
  </p>
<?php endif; ?>

<?php // STUDIO DAYS (David, 2026-11-24): leadership at the studio day rate, booked
      // on Dates & headcount. Its own block, not a row of the table above: it is
      // nobody's position, and the table's subtotals are positions. ?>
<?php if (!empty($proj['studio'])): $sd = $proj['studio']; ?>
<h3 id="studio-days">Studio fixed cost</h3>
<?php if (!empty($sd['error'])): ?>
  <div class="flash flash-err">The studio fixed cost could not be worked out: <?= e($sd['error']) ?></div>
<?php else: ?>
  <table class="review-table">
    <tr><th>Booked</th><th class="num">Logged</th><th class="num">Studio day rate</th>
        <th class="num">Cost of the days booked</th><th class="num">Logged × rate</th><th class="num">In the forecast</th></tr>
    <tr>
      <td><a href="wizard.php?project=<?= (int)$projectId ?>&amp;step=6#studio-days"><?= e(fmt_num($sd['planned_days'], 1)) ?> days</a></td>
      <td class="num<?= $sd['over_days'] > 0.05 ? ' err' : '' ?>"><?= e(fmt_num($sd['logged_days'], 1)) ?>
        <?php if ($sd['over_days'] > 0.05): ?><span class="small">· <?= e(fmt_num($sd['over_days'], 1)) ?> over</span><?php endif; ?></td>
      <td class="num"><?= $sd['rate'] !== null && $sd['priced'] ? e(fmt_money_plain((float)$sd['rate'], 'USD')) : '—' ?></td>
      <td class="num"><?= $sd['planned_cost'] !== null ? e(fmt_money_plain((float)$sd['planned_cost'], 'USD')) : '—' ?></td>
      <td class="num muted"><?= $sd['logged_value'] !== null ? e(fmt_money_plain((float)$sd['logged_value'], 'USD')) : '—' ?></td>
      <td class="num"><strong><?= $sd['cost'] !== null ? e(fmt_money_plain((float)$sd['cost'], 'USD')) : '—' ?></strong></td>
    </tr>
  </table>
  <p class="muted small">
    <?php if (!$sd['set_up']): ?>
      <span class="warn-text">Not priced yet: the studio day rate needs finance update 20.</span>
    <?php elseif (!$sd['priced']): ?>
      <span class="warn-text">Not priced yet: add the studio's fixed costs on <a href="finance.php#studio-costs">Studio finances</a>.</span>
    <?php else: ?>
      <?php if ($sd['unpriced_days'] > 0.05): ?>
        <span class="warn-text"><?= e(fmt_num($sd['unpriced_days'], 1)) ?> of the days fall in
          <?= e($sd['unpriced_text']) ?>, when <a href="finance.php#studio-costs">Studio finances</a> has no fixed
          costs, so they are not priced and the cost leaves them out.</span><br>
      <?php endif; ?>
      The days booked, spread over the show's working days at each month's rate. Logged time is every hour
      <?= $sd['member_names'] ? e(implode(', ', $sd['member_names'])) : 'leadership' ?> log on this show, on any task
      (Desk time on the show, cards, departments): every salaried person except Junior, all priced at this show's
      studio day rate whatever month it was logged. Once that passes the days booked, the extra days count too.
      <?php if (!$sd['members']): ?>
        <span class="warn-text">Nobody counts yet: tick Salaried for leadership on Users.</span>
      <?php endif; ?>
    <?php endif; ?>
  </p>
<?php endif; ?>
<?php endif; ?>

<h3>Other expenses <span class="muted">· <?= count($proj['other'] ?? []) ?></span></h3>

<p class="muted small">
  Costs with no lane behind them, software seats, render or cloud time, a music licence, stock,
  equipment, travel. The projection above is computed from departments and can only ever contain
  people; <strong>these are the rest of what a show spends</strong>, and they count toward the
  Expense projection and Budget vs Expenses at the top of this page.
  <br>
  <strong>An invoice is a person charging you for their time; an expense is everything that is
  not somebody's time.</strong> Put a freelancer's invoice in Invoices below and a vendor's in here, and the two can
  never double-count the same money.
</p>

<?php if (expenses_need_upgrade()): ?>
  <div class="flash flash-warn">
    Other expenses need <code>finance_install_05.sql</code>, which hasn't been imported into the
    finance database yet. Until it is, this section cannot record anything, and
    <strong>Expense projection and Budget vs Expenses above are people only</strong>.
  </div>
<?php else: ?>

  <?php if (!empty($proj['other'])): ?>
    <div class="grid-scroll">
    <table class="grid-table">
      <thead>
        <tr>
          <th>Description</th><th>Vendor</th><th class="num">Amount</th>
          <th>Status</th><th>Incurred</th><th>Paid</th><th>Document</th><th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($proj['by_category'] as $cat => $group): ?>
        <tr class="phase-head">
          <td colspan="8"><strong><?= e($cat) ?></strong>
            <span class="muted small">
              <?= count($group['rows']) ?> item<?= count($group['rows']) === 1 ? '' : 's' ?>
            </span>
          </td>
        </tr>
        <?php foreach ($group['rows'] as $ex): ?>
          <tr>
            <td><?= e($ex['description']) ?>
              <?php if (!empty($ex['notes'])): ?>
                <div class="muted small"><?= e($ex['notes']) ?></div>
              <?php endif; ?>
            </td>
            <td class="muted small"><?= e($ex['vendor'] ?: '—') ?></td>
            <td class="num"><?php if (($ex['amount_own'] ?? null) !== null): // converted at the project's fixed rate ?>
                <?= e(number_format((float)$ex['amount_usd'], 2)) ?> <span class="muted small">USD
                (<?= e(number_format((float)$ex['amount'], 2) . ' ' . $ex['currency']) ?>)</span>
              <?php else: ?>
                <?= e(number_format((float)$ex['amount'], 2)) ?>
                <span class="muted small"><?= e($ex['currency']) ?></span>
              <?php endif; ?></td>
            <td class="small">
              <span class="<?= $ex['status'] === 'paid' ? 'ok' : ($ex['status'] === 'planned' ? 'muted' : '') ?>">
                <?= e($ex['status']) ?></span>
            </td>
            <td class="muted small"><?= e($ex['incurred_date'] ?: '—') ?></td>
            <td class="muted small"><?= e($ex['paid_date'] ?: '—') ?></td>
            <td class="small">
              <?php if (!empty($ex['document_url'])): ?>
                <a href="<?= e($ex['document_url']) ?>" target="_blank" rel="noopener">open →</a>
              <?php else: ?><span class="muted">—</span><?php endif; ?>
            </td>
            <td class="row-actions">
              <?php if (can_edit()): ?>
                <form method="post" onsubmit="return confirm('Remove this expense?');">
                  <button type="submit" name="delete_expense" value="<?= (int)$ex['id'] ?>"
                          class="link-danger">remove</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <tr class="subtotal">
          <td colspan="2"><?= e($cat) ?> subtotal</td>
          <td class="num"><strong><?= e(number_format($group['amount'], 2)) ?></strong></td>
          <td colspan="5" class="muted small">
            <?= $group['paid'] > 0 ? e(number_format($group['paid'], 2)) . ' already paid' : '' ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <th colspan="2">Total other expenses</th>
          <th class="num"><?= e(fmt_money_plain($proj['other_total'], $proj['currency'])) ?></th>
          <th colspan="5" class="muted small">
            <?= $proj['other_paid'] > 0 ? e(number_format($proj['other_paid'], 2)) . ' paid so far' : '' ?>
          </th>
        </tr>
      </tfoot>
    </table>
    </div>

    <p class="summary-line">
      <strong><?= e(number_format($proj['total'], 2)) ?></strong> people
      + <strong><?= e(number_format($proj['other_total'], 2)) ?></strong> other
      <?php if (!empty($proj['studio_total'])): ?>
        + <strong><?= e(number_format($proj['studio_total'], 2)) ?></strong> studio fixed cost
      <?php endif; ?>
      = <strong><?= e(fmt_money_plain($grandTotal, $proj['currency'])) ?></strong> projected
      <?php if ($budgetAmount !== null): ?>
        against a <?= e(fmt_money_plain($budgetAmount, $cur)) ?> budget
      <?php endif; ?>
    </p>
  <?php else: ?>
    <p class="muted">Nothing recorded yet. Anything the show pays for that is not somebody's day
       rate belongs here.</p>
  <?php endif; ?>

  <?php if (can_edit()): ?>
    <h4>Add expenses</h4>
    <form method="post">
      <input type="hidden" name="save_expenses" value="1">
      <div class="grid-scroll">
        <table class="grid-table" id="expenseGrid">
          <thead>
            <tr>
              <th>Category</th><th>Description</th><th>Vendor</th><th>Amount</th>
              <th>Currency</th><th>Status</th><th>Incurred</th><th>Paid on</th>
              <th>Document link</th><th>Notes</th>
            </tr>
          </thead>
          <tbody>
            <?php for ($r = 0; $r < 5; $r++): $n = 'rows[' . $r . ']'; ?>
              <tr>
                <td><input name="<?= $n ?>[category]" list="expenseCategories" size="14"
                           placeholder="e.g. Software"></td>
                <td><input name="<?= $n ?>[description]" size="22" placeholder="What it is"></td>
                <td><input name="<?= $n ?>[vendor]" size="14" placeholder="Who from"></td>
                <td><input name="<?= $n ?>[amount]" inputmode="decimal" size="8" placeholder="1200"></td>
                <td><input name="<?= $n ?>[currency]" maxlength="3" size="3"
                           style="text-transform:uppercase" value="<?= e($cur) ?>"></td>
                <td>
                  <select name="<?= $n ?>[status]">
                    <option value="planned">planned</option>
                    <option value="committed">committed</option>
                    <option value="paid">paid</option>
                  </select>
                </td>
                <td><input type="date" name="<?= $n ?>[incurred_date]"></td>
                <td><input type="date" name="<?= $n ?>[paid_date]"></td>
                <td><input type="url" name="<?= $n ?>[document_url]" size="16"
                           placeholder="https://drive.google.com/…"></td>
                <td><input name="<?= $n ?>[notes]" size="18"></td>
              </tr>
            <?php endfor; ?>
          </tbody>
        </table>
      </div>
      <datalist id="expenseCategories">
        <?php foreach (expense_categories() as $c): ?><option value="<?= e($c) ?>"></option><?php endforeach; ?>
      </datalist>
      <div class="actions">
        <button type="submit">Record expenses</button>
        <button type="button" class="secondary" onclick="expenseAddRows()">Add 5 more rows</button>
      </div>
      <p class="muted small">
        <strong>All three statuses count toward the projection</strong>, which is the point, a
        projection is what the show will cost, not what it has cost so far. <em>Planned</em> is
        budgeted, <em>committed</em> is ordered, <em>paid</em> is settled. Marking one paid without
        a date fills in today. The category list grows as you use it and is shared across every
        project, so the same words mean the same thing on the next show.
      </p>
    </form>

    <script>
    function expenseAddRows() {
      var body = document.querySelector('#expenseGrid tbody');
      if (!body) { return; }
      for (var k = 0; k < 5; k++) {
        var n = body.rows.length;
        var copy = body.rows[n - 1].cloneNode(true);
        var fields = copy.querySelectorAll('input, select');
        for (var i = 0; i < fields.length; i++) {
          var f = fields[i];
          f.name = f.name.replace(/rows\[\d+\]/, 'rows[' + n + ']');
          if (f.tagName === 'SELECT') { f.selectedIndex = 0; }
          else if (!/\[currency\]$/.test(f.name)) { f.value = ''; }
        }
        body.appendChild(copy);
      }
    }
    </script>
  <?php endif; ?>
<?php endif; ?>

<?php // MINIMUM AGAINST IDEAL, at the foot of the tab since 2026-12-01 (David:
      // "let's move this part to the bottom of the page"). It was moved to the
      // top on 2026-08-17 because it got lost below the table; David now wants
      // the cost first. Its figures are worked out above ($quotaRows). ?>
<h3>Minimum against ideal</h3>

<p class="muted small">
  Two numbers from opposite directions. <strong>Minimum</strong> is what the plan demands of one
  person per day: the department's work spread over the working days from its start to its deadline,
  divided by the people on it, the same figure Dates &amp; headcount shows. It is arithmetic and
  <strong>not editable</strong>. <strong>Ideal</strong> is what this project says that work actually
  takes, its days per item on
  <a href="wizard.php?project=<?= $projectId ?>&amp;step=6">Dates &amp; headcount</a>.
</p>

<?php if (!$quotaRows): ?>
  <div class="empty-state">
    <p>This project has no departments yet, so there is nothing to compare.</p>
  </div>
<?php else: ?>

  <?php if ($quotaOver > 0): ?>
    <div class="flash flash-err">
      <strong><?= $quotaOver ?> department<?= $quotaOver === 1 ? '' : 's' ?></strong>
      <?= $quotaOver === 1 ? 'demands' : 'demand' ?> a pace above this project's ideal. That is not
      an ambitious plan, it is one the people on it are not expected to hit. The three fixes are
      more people, more time, or less work, and all three land on this page.
    </div>
  <?php endif; ?>

  <?php
  // ⚠ NO .grid-scroll WRAPPER — that is what stopped the header sticking.
  // overflow-x:auto makes the div the nearest scrolling ancestor, and
  // position:sticky sticks to THAT box, not the page. The box itself never
  // scrolls vertically, so the header looked frozen rather than stuck. Same
  // fix as standards.php the same day: drop the wrapper, give the table a
  // colgroup so it lays out in the page width without needing one.
  ?>
  <table class="grid-table quota-compare-table">
    <colgroup>
      <col style="width:16%"> <?php // Step ?>
      <col style="width:12%"> <?php // Covers ?>
      <col style="width:10%"> <?php // Work ?>
      <col style="width:8%">  <?php // People ?>
      <col style="width:12%"> <?php // Minimum / person / day ?>
      <col style="width:12%"> <?php // Ideal / person / day ?>
      <col style="width:30%"> <?php // Verdict ?>
    </colgroup>
    <thead>
      <tr>
        <th>Department</th><th>Covers</th>
        <th class="num">Work</th>
        <th class="num">People</th>
        <th class="num">Minimum / person / day</th>
        <th class="num">Ideal / person / day</th>
        <th>Verdict</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($quotaRows as $q):
      $qq = $q['q']; $over = $q['over'];
      $cls = ($over === null) ? '' : ($over > 1.05 ? 'err' : ($over < 0.95 ? 'ok' : 'muted')); ?>
      <tr class="<?= $over !== null && $over > 1.05 ? 'has-problem' : '' ?>">
        <td class="wf-name">
          <span class="dot" style="background:<?= e($q['step']['color'] ?: '#ccc') ?>"></span><?= e($q['step']['name']) ?>
        </td>
        <td class="muted small">
          <?= e(applies_to_phrase($q['step']['applies_to'], $q['step']['applies_to_asset_type'] ?? null)) ?>
        </td>
        <?php // The work this step actually covers, after coverage — the same
              // figure the Dates & headcount screen shows in its Work column. ?>
        <td class="num"><?= e(fmt_num((float)($qq['units'] ?? 0), 1)) ?>
          <div class="muted small"><?= e($qq['unit_label'] ?? '') ?></div></td>
        <td class="num muted"><?= !empty($qq['headcount']) ? e(fmt_num((float)$qq['headcount'], 1)) : '—' ?></td>
        <td class="num <?= $cls ?>">
          <?= $q['min_per_artist'] !== null ? e(fmt_num($q['min_per_artist'], 2)) : '<span class="muted">—</span>' ?>
        </td>
        <td class="num"><?= $q['ideal_per_day'] !== null ? e(fmt_num($q['ideal_per_day'], 2)) : '—' ?></td>
        <td class="small">
          <?php if ($over === null): ?>
            <?php // Whatever stopped the pace being worked out: no deadline, no
                  // people, a deadline before the start. Said as the quota says it,
                  // not as one guess that was only right for the first of those. ?>
            <span class="muted"><?= e((string)($qq['problems'][0] ?? 'There is no pace to compare yet.')) ?></span>
          <?php elseif ($over > 1.05): ?>
            <span class="err">Asks for <?= e(fmt_num(($over - 1) * 100, 0)) ?>% more than the ideal.</span>
          <?php elseif ($over < 0.95): ?>
            <span class="ok">Comfortable, <?= e(fmt_num((1 - $over) * 100, 0)) ?>% under the ideal.</span>
          <?php else: ?>
            <span class="muted">Right at the ideal.</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <p class="muted small">
    The minimum here is the one on
    <a href="wizard.php?project=<?= $projectId ?>&amp;step=6">Dates &amp; headcount</a>, over each
    department's own dates, so the two cannot disagree. The
    <a href="dashboard.php?project=<?= $projectId ?>">production dashboard</a> asks the other
    question, what the work still left needs from today, and on a department that is running late that
    is the number that goes red first.
  </p>

<?php endif; ?>

<?php endif; ?>
<?php // ---- end EXPENSE PROJECTION ----------------------------------------- ?>

<?php // ---- INVOICES ------------------------------------------------------ ?>
<?php if ($tab === 'invoices'): ?>

<h3>Invoices <span class="muted">· <?= count($invoices) ?></span></h3>

<?php // "Move to another project…" in an edit row opens this confirmation step. ?>
<?php $moveId = (int)($_GET['move_invoice'] ?? 0);
      foreach ($moveId ? $invoices : [] as $iv) {
          if ((int)$iv['id'] === $moveId) invoice_move_panel($pdo, $project, $iv, (int)($_GET['to'] ?? 0), $fxRates);
      } ?>

<?php if ($invoices): ?>
  <table>
    <thead>
      <tr><th>Who</th><th>Position</th><th>Ref</th><th>Period</th><th class="num">Amount</th>
          <th>Issued</th><th>Due</th><th>Status</th><th>Notes</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($invoices as $iv):
      $late = !$iv['paid_date'] && $iv['due_date'] && $iv['due_date'] < $todayStr; ?>
      <tr class="<?= $late ? 'row-overdue' : '' ?>">
        <td><?= e($iv['crew_name'] ?: '—') ?></td>
        <?php // WHAT IT PAYS FOR, which since 2026-11-04 may be the step with no
              // position, or somebody else's position. "unattached" opens the
              // edit row, whose first picker is where it gets attached. ?>
        <?php $ivH = invoice_holder($iv); ?>
        <td class="muted small">
          <?php if ($ivH === null): ?>
            <button type="button" class="linkish warn-text invoice-attach-btn" data-invoice="<?= (int)$iv['id'] ?>"
                    title="Choose the position or department this invoice pays for">unattached</button>
          <?php else: ?>
            <?= e($iv['step_name'] ?: '') ?>
            <?php if ($ivH === 0): ?>
              <br><em>whole department, no position</em>
            <?php elseif ((int)($iv['crew_id'] ?? 0) !== $ivH): ?>
              <br><em>on <?= e($ivPosLabel[$ivH . '|' . (int)$iv['step_id']] ?? 'another') ?>'s position</em>
            <?php endif; ?>
          <?php endif; ?>
        </td>
        <td class="muted small">
          <?php if (!empty($iv['document_url'])): ?>
            <a href="<?= e($iv['document_url']) ?>" target="_blank" rel="noopener"><?= e($iv['invoice_ref'] ?: 'document') ?></a>
          <?php else: ?><?= e($iv['invoice_ref'] ?: '—') ?><?php endif; ?>
          <?php // A line of a monthly invoice (IN4): its number, dates and status
                // are the invoice's, so they are changed there, for every project. ?>
          <?php if (!empty($iv['header_id'])): ?>
            <br><a href="finance_invoice.php?id=<?= (int)$iv['header_id'] ?>" title="One line of a monthly invoice that covers other projects too">monthly invoice →</a>
          <?php endif; ?>
        </td>
        <?php // Typed period first; a blank end falls back to the timeline's,
              // marked so a default is never mistaken for what the invoice says. ?>
        <?php // The position it pays for, or the step itself (2026-11-04), not the sender's. ?>
        <?php $tl = $ivH === null ? [null, null] : ($posDates[$ivH . '|' . (int)$iv['step_id']] ?? [null, null]);
              $pFrom = $iv['period_start'] ?: $tl[0];
              $pTo   = $iv['period_end'] ?: $tl[1];
              $pFromTl = !$iv['period_start'] && $tl[0];
              $pToTl   = !$iv['period_end'] && $tl[1]; ?>
        <td class="muted small"><?= e($pFrom ?: '—') . ' → ' . e($pTo ?: '—') ?>
          <?php if ($pFromTl || $pToTl): ?>
            <br><em title="Not typed on this invoice: the position's dates on the timeline. Edit the invoice to set its own.">from timeline</em>
          <?php endif; ?>
        </td>
        <?php // Both amounts when the project's fixed rate converts it, dollars
              // first (2026-10-28). The invoice itself stays in its own money. ?>
        <?php $ivUsd = ($iv['currency'] ?? 'USD') !== 'USD'
                  ? fx_to_usd((float)$iv['amount'], $iv['currency'], $fxRates) : null; ?>
        <td class="num"><?= e($ivUsd !== null
              ? fmt_money_both($ivUsd, (float)$iv['amount'], (string)$iv['currency'])
              : fmt_money_plain((float)$iv['amount'], $iv['currency'])) ?></td>
        <td class="muted small"><?= e($iv['issued_date'] ?: '—') ?></td>
        <td class="muted small <?= $late ? 'err' : '' ?>"><?= e($iv['due_date'] ?: '—') ?></td>
        <td><?= $iv['paid_date']
              ? '<span class="ok">Paid ' . e($iv['paid_date']) . '</span>'
              : '<span class="' . ($iv['status'] === 'disputed' ? 'err' : ($iv['status'] === 'expected' ? 'muted' : 'warn-text')) . '">'
                . e(invoice_status_label((string)$iv['status'])) . '</span>' ?></td>
        <?php // ⚠ NOTES ARE EDITABLE IN PLACE, the one field on a recorded invoice
              // that is. A note is what you learn AFTER recording ("paid by wire,
              // fee deducted", "disputed: missing week 3"), so a note box that
              // only exists at recording time is a note nobody writes. Until
              // 2026-10-23 this table did not even print them.
              //
              // Saves when you press Enter or leave the box. It posts only the id
              // and the note to save_invoice_notes(), never the whole invoice:
              // save_invoice() rewrites every column, and a form that sent only
              // the note through it would blank the rest. ?>
        <td>
          <form method="post" class="invoice-note">
            <input type="hidden" name="save_invoice_notes" value="<?= (int)$iv['id'] ?>">
            <input name="notes" value="<?= e($iv['notes'] ?? '') ?>" size="22" maxlength="2000"
                   placeholder="add a note" title="Press Enter or click away to save"
                   onchange="this.form.submit()">
          </form>
        </td>
        <td class="row-actions">
          <button type="button" class="linkish invoice-edit-btn" data-invoice="<?= (int)$iv['id'] ?>"
                  aria-expanded="false">edit</button>
          <form method="post" onsubmit="return confirm('Remove this invoice?');">
            <button type="submit" name="delete_invoice" value="<?= (int)$iv['id'] ?>" class="link-danger">remove</button>
          </form>
        </td>
      </tr>
      <?php // EDIT IN PLACE (David, 2026-10-26): every field of this invoice,
            // opened under its own row by "edit", saved through save_invoice()'s
            // update path. ALL the columns travel, because that path rewrites
            // every one of them. ?>
      <tr class="invoice-edit" id="invoiceEdit<?= (int)$iv['id'] ?>" hidden>
        <td colspan="10">
          <form method="post" class="invoice-edit-form">
            <input type="hidden" name="update_invoice" value="<?= (int)$iv['id'] ?>">
            <?php $ivSel = $ivH === null ? '' : $ivH . ':' . (int)$iv['step_id'];
                  $ivPay = ($iv['crew_id'] ?? null) === null ? 'other'
                         : ((int)$iv['crew_id'] === (int)$ivH ? '' : (string)(int)$iv['crew_id']); ?>
            <label>Pays for
              <select name="position">
                <option value="">no particular position (unattached)</option>
                <optgroup label="A position">
                  <?php foreach ($positions as $ps):
                    $v = (int)$ps['crew_id'] . ':' . (int)$ps['step_id']; ?>
                    <option value="<?= e($v) ?>" <?= $ivSel === $v ? 'selected' : '' ?>><?= e($ps['label']) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <optgroup label="A whole department, no position">
                  <?php foreach ($ivSteps as $st): $v = '0:' . (int)$st['id']; ?>
                    <option value="<?= e($v) ?>" <?= $ivSel === $v ? 'selected' : '' ?>><?= e($st['name']) ?>, whole department</option>
                  <?php endforeach; ?>
                </optgroup>
              </select>
            </label>
            <label>Sent by
              <select name="payee">
                <option value="" <?= $ivPay === '' ? 'selected' : '' ?>>the person on the position</option>
                <?php foreach ($ivPayees as $pp): ?>
                  <option value="<?= (int)$pp['id'] ?>" <?= $ivPay === (string)(int)$pp['id'] ? 'selected' : '' ?>><?= e($pp['name']) ?></option>
                <?php endforeach; ?>
                <option value="other" <?= $ivPay === 'other' ? 'selected' : '' ?>>somebody not on the crew (the name typed)</option>
              </select>
            </label>
            <label>Name on the invoice <input name="crew_name" value="<?= e($iv['crew_name'] ?? '') ?>" size="16"></label>
            <label>Their reference <input name="invoice_ref" value="<?= e($iv['invoice_ref'] ?? '') ?>" size="10"></label>
            <label>Amount <input name="amount" inputmode="decimal" size="9" required
                   value="<?= e(number_format((float)$iv['amount'], 2, '.', '')) ?>"></label>
            <label>Currency <input name="currency" maxlength="3" size="3" style="text-transform:uppercase"
                   value="<?= e($iv['currency'] ?? 'USD') ?>"></label>
            <label>Status
              <select name="status">
                <?php foreach (invoice_statuses() as $sv => $sl): ?>
                  <option value="<?= e($sv) ?>" <?= ($iv['status'] ?? '') === $sv ? 'selected' : '' ?>><?= e($sl) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Period from <input type="date" name="period_start" value="<?= e($iv['period_start'] ?? '') ?>"></label>
            <label>Period to <input type="date" name="period_end" value="<?= e($iv['period_end'] ?? '') ?>"></label>
            <?php // Copies the timeline's dates into the boxes, to keep or change.
                  // Left blank, the list shows the timeline's anyway. ?>
            <?php if ($tl[0] || $tl[1]): ?>
              <button type="button" class="secondary invoice-period-tl"
                      data-start="<?= e($tl[0] ?? '') ?>" data-end="<?= e($tl[1] ?? '') ?>"
                      title="Timeline: <?= e(($tl[0] ?: '—') . ' → ' . ($tl[1] ?: '—')) ?>">use timeline dates</button>
            <?php endif; ?>
            <label>Issued <input type="date" name="issued_date" value="<?= e($iv['issued_date'] ?? '') ?>"></label>
            <label>Due <input type="date" name="due_date" value="<?= e($iv['due_date'] ?? '') ?>"></label>
            <label>Paid on <input type="date" name="paid_date" value="<?= e($iv['paid_date'] ?? '') ?>"></label>
            <label>Document link <input type="url" name="document_url" value="<?= e($iv['document_url'] ?? '') ?>" size="22"></label>
            <label class="invoice-edit-notes">Notes <input name="notes" value="<?= e($iv['notes'] ?? '') ?>" maxlength="2000"></label>
            <div class="invoice-edit-actions">
              <button type="submit">Save</button>
              <button type="button" class="secondary invoice-edit-cancel" data-invoice="<?= (int)$iv['id'] ?>">Cancel</button>
              <?php // Recorded on the wrong show (David, 2026-11-13): moves it, in place. ?>
              <a class="button secondary" href="?project=<?= $projectId ?>&amp;tab=invoices&amp;move_invoice=<?= (int)$iv['id'] ?>#move"
                 title="Put this invoice on another project, keeping everything else about it">Move to another project…</a>
              <span class="muted small">Setting a paid date marks it paid; Paid with no date fills in today;
                another status on a paid invoice clears its paid date.</span>
            </div>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php // ⚠ THE TOTAL ROW THIS TABLE NEVER HAD. Until 2026-10-06 answering
          // "what have we invoiced on this show" meant adding the column up by
          // hand, which is slow and, on a long list, wrong. Split paid from
          // unpaid because those are two different facts, and kept per currency
          // unless the project's fixed rate converts it to dollars (2026-10-28). ?>
    <tfoot>
      <?php foreach (array_unique(array_merge(array_keys($stop['paid']), array_keys($stop['unpaid']))) as $c): ?>
        <tr>
          <th colspan="4">Total<?= count($stop['currencies']) > 1 ? ' in ' . e($c) : '' ?></th>
          <th class="num"><?= e(fmt_money_plain(
                ($stop['paid'][$c] ?? 0) + ($stop['unpaid'][$c] ?? 0), $c)) ?></th>
          <th colspan="2"><?= e(fmt_money_plain($stop['paid'][$c] ?? 0, $c)) ?> paid</th>
          <th colspan="3"><?= ($stop['unpaid'][$c] ?? 0) > 0
                  ? '<span class="warn-text">' . e(fmt_money_plain($stop['unpaid'][$c], $c)) . ' outstanding</span>'
                  : 'nothing outstanding' ?></th>
        </tr>
      <?php endforeach; ?>
    </tfoot>
  </table>
  <?php if ($stop['mixed']): ?>
    <p class="muted small">
      One total per currency, never added together: a currency is converted only at a rate
      fixed for this project, and these have none.
    </p>
  <?php endif; ?>
<?php else: ?>
  <p class="muted">Nothing recorded yet.</p>
<?php endif; ?>

<h3>Record invoices</h3>

<p class="muted small">
  One row per invoice, five at a time, a month's invoices arrive as a batch, and one form submit
  each was six page loads to do one afternoon's bookkeeping. Only the <strong>amount</strong> is
  required; blank rows are ignored. A row with details but no amount is <em>not</em> ignored, it
  is reported, because that is somebody who was interrupted mid-typing rather than a row nobody
  wanted. <strong>Notes</strong> is the last box on the right (scroll the grid sideways); a note
  can also be added or changed later, straight in the Notes column of the list above.
</p>

<form method="post">
  <input type="hidden" name="save_invoices" value="1">
  <div class="grid-scroll">
    <table class="grid-table" id="invoiceGrid">
      <thead>
        <tr>
          <th>Position <span class="muted small">(what it pays for)</span></th>
          <th>Sent by</th>
          <th>Name on the invoice</th>
          <th>Their reference</th>
          <th>Amount</th>
          <th>Currency</th>
          <th>Status</th>
          <th>Period from</th>
          <th>Period to</th>
          <th>Issued</th>
          <th>Due</th>
          <th>Paid on</th>
          <th>Document link</th>
          <th>Notes</th>
        </tr>
      </thead>
      <tbody>
        <?php for ($r = 0; $r < 5; $r++): $n = 'rows[' . $r . ']'; ?>
          <tr>
            <td>
              <select name="<?= $n ?>[position]" onchange="invPosition(this)">
                <option value="">no particular position</option>
                <optgroup label="A position">
                  <?php foreach ($positions as $ps): ?>
                    <option value="<?= (int)$ps['crew_id'] ?>:<?= (int)$ps['step_id'] ?>"
                            data-crewname="<?= e($ps['crew_name']) ?>"
                            data-start="<?= e($ps['start'] ?? '') ?>" data-end="<?= e($ps['end'] ?? '') ?>"><?= e($ps['label']) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <optgroup label="A whole department, no position">
                  <?php foreach ($ivSteps as $st): ?>
                    <option value="0:<?= (int)$st['id'] ?>" data-crewname=""
                            data-start="<?= e($st['start_date'] ?? '') ?>" data-end="<?= e($st['deadline'] ?? '') ?>"><?= e($st['name']) ?>, whole department</option>
                  <?php endforeach; ?>
                </optgroup>
              </select>
            </td>
            <td>
              <select name="<?= $n ?>[payee]" onchange="invPayee(this)">
                <option value="">the person on the position</option>
                <?php foreach ($ivPayees as $pp): ?>
                  <option value="<?= (int)$pp['id'] ?>" data-crewname="<?= e($pp['name']) ?>"><?= e($pp['name']) ?></option>
                <?php endforeach; ?>
                <option value="other">somebody not on the crew</option>
              </select>
            </td>
            <td><input name="<?= $n ?>[crew_name]" size="16" placeholder="Filled in by the picker"></td>
            <td><input name="<?= $n ?>[invoice_ref]" size="10" placeholder="2026-014"></td>
            <td><input name="<?= $n ?>[amount]" inputmode="decimal" size="8" placeholder="2400"></td>
            <td><input name="<?= $n ?>[currency]" maxlength="3" size="3"
                       style="text-transform:uppercase" value="<?= e($cur) ?>"></td>
            <td>
              <?php // Expected / Pending / Paid once finance_install_09 is in
                    // (David, 2026-10-26); the old four until then. ?>
              <select name="<?= $n ?>[status]">
                <?php foreach (invoice_statuses() as $sv => $sl): ?>
                  <option value="<?= e($sv) ?>" <?= $sv === invoice_default_status() ? 'selected' : '' ?>><?= e($sl) ?></option>
                <?php endforeach; ?>
              </select>
            </td>
            <td><input type="date" name="<?= $n ?>[period_start]"></td>
            <td><input type="date" name="<?= $n ?>[period_end]"></td>
            <td><input type="date" name="<?= $n ?>[issued_date]" value="<?= $todayStr ?>"></td>
            <td><input type="date" name="<?= $n ?>[due_date]"></td>
            <td><input type="date" name="<?= $n ?>[paid_date]"></td>
            <td><input type="url" name="<?= $n ?>[document_url]" size="16" placeholder="https://drive.google.com/…"></td>
            <td><input name="<?= $n ?>[notes]" size="18" placeholder="optional"></td>
          </tr>
        <?php endfor; ?>
      </tbody>
    </table>
  </div>

  <div class="actions">
    <button type="submit">Record invoices</button>
    <button type="button" class="secondary" onclick="invAddRows()">Add 5 more rows</button>
  </div>
  <p class="muted small">
    <strong>Pays for</strong> a whole department puts the invoice on a line of its own under that department on the
    projection, counted in the department's phase. <strong>Sent by</strong> somebody other than the
    person on the position keeps it on that position's row, and lists it on the sender's statement.
    <?php if (!$ivHolderReady): ?>
      <span class="warn-text">Sending an invoice from somebody other than the position's holder needs
      <code>finance_install_15.sql</code> imported into the finance database first.</span>
    <?php endif; ?>
    Choosing a <strong>position</strong> puts that invoice on that row of the projection above,
    crew and department together are the lane, which is why "who" alone cannot say what a payment was
    for. Leaving it blank is a real answer: a kill fee or a one-off counts in the project total and
    is listed as unattached, rather than being forced onto a row nobody agreed to.
    Marking one <strong>paid</strong> without a date fills in today.
  </p>
</form>

<script>
// "edit" on a recorded invoice opens its row of fields underneath; Cancel or a
// second "edit" shuts it again. Nothing saves until Save.
document.addEventListener('click', function (e) {
  // "unattached" in the Position column opens the same row, at its picker.
  var b = e.target.closest ? e.target.closest('.invoice-edit-btn, .invoice-edit-cancel, .invoice-attach-btn') : null;
  if (!b) return;
  var row = document.getElementById('invoiceEdit' + b.getAttribute('data-invoice'));
  if (!row) return;
  var open = b.classList.contains('invoice-edit-cancel') ? false : row.hidden;
  row.hidden = !open;
  var btn = document.querySelector('.invoice-edit-btn[data-invoice="' + b.getAttribute('data-invoice') + '"]');
  if (btn) { btn.setAttribute('aria-expanded', open ? 'true' : 'false'); btn.textContent = open ? 'close' : 'edit'; }
  if (open) {
    var f = row.querySelector(b.classList.contains('invoice-attach-btn') ? 'select[name="position"]' : 'input[name="amount"]');
    if (f) f.focus();
  }
});

// Fill the visible name from the position picker, within THIS row only.
//
// The old single form did this with document.getElementById, which addresses
// exactly one field on the page, with five rows it would have written every
// pick into the first row's name box. The id that actually matters is not sent
// from here at all: the server re-resolves the position itself, so a name and
// an id can never disagree about which lane an invoice belongs to.
function invPosition(sel) {
  var row = sel.closest('tr');
  if (!row) { return; }
  var name = row.querySelector('[name$="[crew_name]"]');
  var picked = sel.options[sel.selectedIndex];
  if (name && picked && (name.value === '' || name.dataset.auto === '1')) {
    name.value = picked.dataset.crewname || '';
    name.dataset.auto = '1';
  }
  // The period comes from the position's dates on the timeline (David,
  // 2026-11-04), the same way: filled while empty or still the picker's own,
  // never over a date somebody typed. Change the boxes to override.
  [['period_start', 'start'], ['period_end', 'end']].forEach(function (p) {
    var f = row.querySelector('[name$="[' + p[0] + ']"]');
    if (f && picked && (f.value === '' || f.dataset.auto === '1')) {
      f.value = picked.dataset[p[1]] || '';
      f.dataset.auto = '1';
    }
  });
}
// A typed date is the user's, so a later pick of position leaves it alone.
document.addEventListener('input', function (e) {
  var t = e.target;
  if (t && t.dataset && t.dataset.auto === '1' && /\[(crew_name|period_start|period_end)\]$/.test(t.name || '')) {
    delete t.dataset.auto;
  }
});

// "use timeline dates" on an invoice being edited: copies the position's dates
// into its period boxes, to keep or change before Save.
document.addEventListener('click', function (e) {
  var b = e.target.closest ? e.target.closest('.invoice-period-tl') : null;
  if (!b) return;
  var form = b.closest('form');
  if (!form) return;
  form.querySelector('[name="period_start"]').value = b.getAttribute('data-start') || '';
  form.querySelector('[name="period_end"]').value = b.getAttribute('data-end') || '';
});

// "Sent by" a person fills the name box the same way; the server names the
// invoice from the person anyway, so this is only what you see while typing.
function invPayee(sel) {
  var row = sel.closest('tr');
  if (!row) { return; }
  var name = row.querySelector('[name$="[crew_name]"]');
  var picked = sel.options[sel.selectedIndex];
  if (name && picked && picked.dataset.crewname && (name.value === '' || name.dataset.auto === '1')) {
    name.value = picked.dataset.crewname;
    name.dataset.auto = '1';
  }
}

function invAddRows() {
  var body = document.querySelector('#invoiceGrid tbody');
  if (!body) { return; }
  for (var k = 0; k < 5; k++) {
    var n = body.rows.length;
    var copy = body.rows[n - 1].cloneNode(true);
    var fields = copy.querySelectorAll('input, select');
    for (var i = 0; i < fields.length; i++) {
      var f = fields[i];
      f.name = f.name.replace(/rows\[\d+\]/, 'rows[' + n + ']');
      // Currency and the issued date are defaults worth keeping on a new row;
      // everything else starts empty.
      var keep = /\[(currency|issued_date)\]$/.test(f.name);
      if (f.tagName === 'SELECT') { f.selectedIndex = 0; }
      else if (!keep) { f.value = ''; delete f.dataset.auto; }
    }
    body.appendChild(copy);
  }
}
</script>

<p class="muted small">
  The invoice document stays in Drive under Drive's own permissions; only the link is stored.
  <strong>The reference is theirs, not ours</strong>, nothing is generated here, because a second
  number guarantees the two disagree the moment somebody quotes one over email.
  Marking an invoice paid without a date fills in today: a status that cannot be checked later
  is not a record.
</p>

<?php endif; ?>
<?php // ---- end INVOICES --------------------------------------------------- ?>

<?php // ---- BUDGET POOL ----------------------------------------------------
      //
      // David, 2026-10-16: the show in days rather than money, so a producer can
      // steer by the pool draining. Everything is computed in budget_pool(); this
      // block only draws it, which is the same split every other tab here keeps.
      ?>
<?php if ($tab === 'statements'):
    // ARTIST STATEMENTS (David, 2026-10-26). Everybody with something to invoice
    // on this show, what each should invoice so far, and a link to the full
    // statement — the same page the artist opens as their own from My tasks.
    // Computed in includes/statements.php; this block only draws it.
    require_once __DIR__ . '/includes/statements.php';
    $stPeople = statement_people($pdo, $projectId);
    $stTerms = crew_terms(array_keys($stPeople));
    // Positions with a contract of their own (finance_install_13), per person:
    // [crew id][step id] => row, the shape artist_statement() takes.
    $stPos = [];
    foreach (position_terms_for(array_keys($stPeople), $projectId) as $row) {
        $stPos[(int)$row['crew_id']][(int)$row['step_id']] = $row;
    }
    $stInv = [];
    foreach (project_invoices($projectId) as $inv) $stInv[(int)$inv['crew_id']][] = $inv;
    $stProj = expense_projection($pdo, $projectId);
    // The position(s) each person holds (David, 2026-11-11: "let's also add
    // the position in the table"), and since the same day ONE ROW PER
    // POSITION: "we need to separate the artists and their contract by the
    // position/slot that they're hired for in the staffing tab. Let's add the
    // position at the far left". The same positions the invoices and the
    // expense projection use: a slot (step), or a supervision position, in
    // pipeline order. statement_position_rows() splits the figures.
    $stHeldBy = [];
    try {
        foreach (project_positions($pdo, $projectId) as $pp) {
            if (trim((string)$pp['step_name']) !== '') $stHeldBy[(int)$pp['crew_id']][] = $pp;
        }
    } catch (Throwable $ex) { $stHeldBy = []; }
?>
  <h3>Artist statements</h3>
  <p class="muted small">
    What each person on the show should invoice, counted from their contract dates (or, where none
    are set, from the dates of the departments they are in). Days come from time logged in Anima, seconds
    from shots <strong>approved</strong> on the footage departments, and the amount follows each person's
    rate unit. <strong>Left to invoice</strong> is the planned work not yet logged (days left, or
    seconds not yet approved) at their rate; for a flat fee, the fee less what has been invoiced.
    Every artist sees their own statement, and only theirs, from My tasks.
  </p>
  <?php if (!$stPeople): ?>
    <div class="empty-state"><p>Nobody has a position, a task or logged time on this show yet.</p></div>
  <?php else: ?>
    <?php // A box of its own so the headings and the totals both stay in view
          // on a long cast (David, 2026-10-26: "total sum at the end for all
          // columns and a sticky header at the top") — the .bd-scroll note in
          // style.css says why sticky needs the bounded box. ?>
    <?php // FILTERS (David, 2026-11-11: "can we add filters on top of this
          // table"). Done in the browser on the rows already drawn, from the
          // data-* figures on each row, so no figure or query changes. Hidden
          // until the script below shows it, so without JavaScript nothing
          // half-works. Each viewer's choice is kept in their own browser. ?>
    <div class="inline-form stmt-filter-bar" id="stmtFilter" hidden>
      <label>Artist <input type="search" id="stmtFilterName" placeholder="Search by name" autocomplete="off"></label>
      <label>Position
        <select id="stmtFilterPos" data-multi data-multi-label=""><option value="">All positions</option></select></label>
      <label>Rate
        <select id="stmtFilterRate" data-multi data-multi-label=""><option value="">Any rate</option>
          <option value="day">Per day</option><option value="hour">Per hour</option>
          <option value="second">Per second</option><option value="flat">Flat fee</option>
        </select></label>
      <label>Status
        <select id="stmtFilterStatus" data-multi data-multi-label=""><option value="">All</option>
          <option value="left">Left to invoice</option>
          <option value="over">Invoiced ahead of logged</option>
          <option value="nolog">Nothing logged</option>
          <option value="settled">Settled</option>
        </select></label>
      <label>On the show
        <select id="stmtFilterWhen"><option value="">Any time</option>
          <option value="today">Today</option><option value="date">On a date…</option>
        </select></label>
      <input type="date" id="stmtFilterDate" aria-label="On the show on this date" hidden>
      <span class="muted small" id="stmtFilterCount"></span>
      <a href="#" id="stmtFilterClear" hidden>Clear</a>
    </div>
    <div class="bd-scroll">
    <table class="review-table statement-list">
      <thead><tr>
        <th>Position</th><th>Artist</th><th>Dates</th><th>Rate</th>
        <th class="num">Days planned</th><th class="num">Logged</th><th class="num">Days left</th><th class="num">Approved sec</th>
        <th class="num">Earned so far</th><th class="num">Invoiced</th><th class="num">Left to invoice</th><th></th>
      </tr></thead>
      <tbody>
      <?php
      // Totals. Days, hours and seconds add up across everybody; money only
      // within one currency, so the money columns get a line per currency.
      $stTot = ['planned_days' => 0.0, 'hours' => 0.0, 'days' => 0.0, 'approved_seconds' => 0.0];
      // Days left adds only what is still to do: somebody over their plan
      // does not cancel out somebody who has not started (2026-11-11).
      $stDaysLeft = 0.0;
      $stMoney = [];   // currency => ['due' =>, 'invoiced' =>, 'left' =>]
      $stRows = 0;
      foreach ($stPeople as $cid => $name):
        foreach (statement_position_rows($pdo, $projectId, $cid, $stTerms[$cid] ?? null, $stInv[$cid] ?? [], $stProj,
                                         $fxRates, $stPos[$cid] ?? [], $stHeldBy[$cid] ?? []) as $st):
          $stRows++;
          $w = $st['window'];
          $cur = $st['currency'];
          foreach ($stTot as $k => $v) $stTot[$k] = $v + (float)$st[$k];
          $stDaysLeft += max(0.0, (float)$st['days_left']);
          $m = $stMoney[$cur] ?? ['due' => 0.0, 'invoiced' => 0.0, 'left' => 0.0];
          $m['due'] += (float)($st['due'] ?? 0);
          $m['invoiced'] += (float)$st['invoiced'];
          $m['left'] += (float)($st['left'] ?? 0);
          $stMoney[$cur] = $m;
          // The rate units on the row, for the Rate filter: every contract's
          // when there are several, none when there is no rate at all.
          $stUnits = [];
          if (count($st['lines']) > 1) { foreach ($st['lines'] as $l) $stUnits[(string)$l['unit']] = true; }
          elseif ($st['rate'] !== null) $stUnits[(string)$st['unit']] = true; ?>
        <tr data-stmt="1" data-name="<?= e($name) ?>" data-positions="<?= e((string)($st['position'] ?? '')) ?>" data-units="<?= e(implode(' ', array_keys($stUnits))) ?>"
            data-from="<?= e((string)($w['from'] ?? '')) ?>" data-to="<?= e((string)($w['to'] ?? '')) ?>"
            data-planned="<?= e((string)(float)$st['planned_days']) ?>" data-hours="<?= e((string)(float)$st['hours']) ?>"
            data-days="<?= e((string)(float)$st['days']) ?>" data-daysleft="<?= e((string)(float)$st['days_left']) ?>" data-secs="<?= e((string)(float)$st['approved_seconds']) ?>"
            data-cur="<?= e($cur) ?>" data-due="<?= $st['due'] !== null ? e((string)(float)$st['due']) : '' ?>"
            data-inv="<?= e((string)(float)$st['invoiced']) ?>" data-left="<?= $st['left'] !== null ? e((string)(float)$st['left']) : '' ?>">
          <td class="small"><?= $st['position'] !== null ? e($st['position']) : '<span class="muted">—</span>' ?></td>
          <td><a href="statement.php?project=<?= $projectId ?>&amp;crew=<?= (int)$cid ?>"><?= e($name) ?></a></td>
          <td class="muted small">
            <?= $w['from'] ? e(date('j M', strtotime($w['from']))) : '—' ?> –
            <?= $w['to'] ? e(date('j M Y', strtotime($w['to']))) : '—' ?>
            <?php if ($w['source'] === 'department'): ?><br><span title="No contract dates set; the dates of their departments">departments</span><?php endif; ?>
          </td>
          <td class="small"><?php if (count($st['lines']) > 1): ?><?= count($st['lines']) ?> contracts<br><span class="muted">see the statement</span><?php else: ?><?php if ($st['rate'] !== null && $st['fx'] && $st['rate_usd'] !== null): // dollars first (2026-11-02) ?><?= e(fmt_money($st['rate_usd'], $st['unit'], 'USD')) ?><br><span class="muted">(<?= e(number_format($st['rate'], 2) . ' ' . $st['rate_currency']) ?>)</span><?php else: ?><?= $st['rate'] !== null ? e(fmt_money($st['rate'], $st['unit'], $st['rate_currency'])) : '<span class="warn-text">no rate</span>' ?><?php endif; ?><?php endif; ?></td>
          <td class="num"><?= e(fmt_num($st['planned_days'], 1)) ?></td>
          <td class="num"><?= e(fmt_num($st['hours'], 1)) ?> h<br><span class="muted small"><?= e(fmt_num($st['days'], 2)) ?> d</span></td>
          <?php // DAYS LEFT: planned less logged (David, 2026-11-11). Logged past
                // the plan shows as "over", in amber, rather than as a minus. ?>
          <td class="num"><?php if ($st['days_left'] < -0.005): ?><span class="warn-text"><?= e(fmt_num(-$st['days_left'], 2)) ?> over</span><?php else: ?><?= e(fmt_num(max(0.0, $st['days_left']), 2)) ?><?php endif; ?></td>
          <td class="num"><?= $st['approved_seconds'] > 0 ? e(statement_secs($st['approved_seconds'])) : '<span class="muted">—</span>' ?></td>
          <td class="num"><?= e(fmt_money_plain($st['due'], $cur)) ?></td>
          <?php // Invoiced ahead of the logged time is still worth seeing, now that
                // Left to invoice no longer goes negative to show it. ?>
          <td class="num"><?= e(fmt_money_plain($st['invoiced'], $cur)) ?><?php if ($st['due'] !== null && $st['invoiced'] > $st['due'] + 0.005): ?><br><span class="warn-text small" title="More has been invoiced than the logged time is worth so far">ahead of logged</span><?php endif; ?></td>
          <td class="num"><strong><?= e(fmt_money_plain($st['left'], $cur)) ?></strong></td>
          <td><a href="statement.php?project=<?= $projectId ?>&amp;crew=<?= (int)$cid ?>">Statement →</a></td>
        </tr>
      <?php endforeach; endforeach; ?>
        <tr class="stmt-filter-empty" hidden><td colspan="12" class="muted">Nobody matches these filters.</td></tr>
      </tbody>
      <?php ksort($stMoney);
            $stMoneyCell = function (string $k) use ($stMoney) {
                $lines = [];
                foreach ($stMoney as $c => $m) $lines[] = e(fmt_money_plain(round($m[$k], 2), $c));
                return $lines ? implode('<br>', $lines) : '—';
            }; ?>
      <tfoot id="stmtFoot"><tr>
        <td colspan="4"><strong>Total</strong> <span class="muted small"><?= count($stPeople) ?> people<?= $stRows !== count($stPeople) ? ' · ' . (int)$stRows . ' rows' : '' ?></span></td>
        <td class="num"><strong><?= e(fmt_num($stTot['planned_days'], 1)) ?></strong></td>
        <td class="num"><strong><?= e(fmt_num($stTot['hours'], 1)) ?> h</strong><br><span class="muted small"><?= e(fmt_num($stTot['days'], 2)) ?> d</span></td>
        <td class="num"><strong><?= e(fmt_num($stDaysLeft, 2)) ?></strong></td>
        <td class="num"><strong><?= $stTot['approved_seconds'] > 0 ? e(statement_secs($stTot['approved_seconds'])) : '—' ?></strong></td>
        <td class="num"><strong><?= $stMoneyCell('due') ?></strong></td>
        <td class="num"><strong><?= $stMoneyCell('invoiced') ?></strong></td>
        <td class="num"><strong><?= $stMoneyCell('left') ?></strong></td>
        <td></td>
      </tr></tfoot>
    </table>
    </div>
    <script>
    (function () {
      // THE TOTALS FOLLOW THE FILTER. With a filter on, the Total row adds up
      // only the rows still showing ("Total · 3 of 23 people"), worked out
      // here from the same figures the rows print; with no filter it is put
      // back exactly as the server drew it. Chosen over a whole-show total
      // because a filter is asked a question ("how much is left to invoice
      // on the day-rate people?") and the answer is the sum of what is shown.
      var bar = document.getElementById('stmtFilter'), foot = document.getElementById('stmtFoot');
      if (!bar || !foot) return;
      var nameIn = document.getElementById('stmtFilterName'), rateSel = document.getElementById('stmtFilterRate'),
          statusSel = document.getElementById('stmtFilterStatus'), posSel = document.getElementById('stmtFilterPos'), whenSel = document.getElementById('stmtFilterWhen'),
          dateIn = document.getElementById('stmtFilterDate'), countEl = document.getElementById('stmtFilterCount'),
          clearA = document.getElementById('stmtFilterClear'), emptyRow = document.querySelector('.statement-list .stmt-filter-empty');
      var rows = Array.prototype.slice.call(document.querySelectorAll('.statement-list tbody tr[data-stmt]'));
      var footHtml = foot.innerHTML;
      // Kept per viewer and per show, in this browser only. Every access is
      // wrapped: localStorage throws outright in some privacy modes.
      var KEY = 'anima.stmtFilter.<?= (int)$projectId ?>';
      function load() { try { return JSON.parse(window.localStorage.getItem(KEY) || '{}') || {}; } catch (e) { return {}; } }
      function save(v) { try { window.localStorage.setItem(KEY, JSON.stringify(v)); } catch (e) { /* ignore */ } }

      // Only the rate units somebody on this show is actually paid in.
      var present = {};
      rows.forEach(function (tr) { (tr.getAttribute('data-units') || '').split(' ').forEach(function (u) { if (u) present[u] = true; }); });
      Array.prototype.forEach.call(rateSel.options, function (o) { if (o.value && !present[o.value]) o.remove(); });
      // Every position somebody holds, in the order they first appear (the
      // rows' own pipeline order). A person on two steps matches either.
      var posSeen = {};
      rows.forEach(function (tr) {
        (tr.getAttribute('data-positions') || '').split('|').forEach(function (p) {
          if (!p || posSeen[p]) return;
          posSeen[p] = true;
          var o = document.createElement('option'); o.value = p; o.textContent = p; posSel.appendChild(o);
        });
      });
      if (posSel.options.length < 2) posSel.closest('label').hidden = true;

      function num(tr, k) { var v = tr.getAttribute('data-' + k); return v === '' || v === null ? null : parseFloat(v); }
      // The PHP formatters, the same way round: number_format, fmt_num, fmt_secs.
      function money(v) { return ((Math.round(v * 100) / 100) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
      function fnum(v, d) { var s = v.toFixed(d); return s.indexOf('.') !== -1 ? s.replace(/0+$/, '').replace(/\.$/, '') : s; }
      function fsecs(s) { if (s < 0) s = 0; var m = Math.floor(s / 60), r = (s - m * 60).toFixed(2); return m + ':' + (r.length < 5 ? '0' + r : r); }
      function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
      function today() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }

      // Position, Rate and Status pick several, with Include / Exclude (David,
      // 2026-11-20): assets/multi-filter.js. A row passes on ANY ticked, or
      // NONE under Exclude. A plain dropdown still works without it.
      var MF = window.MultiFilter || {
        state: function (el) { return { values: el.value ? [el.value] : [], exclude: false }; },
        matches: function (el, v, same) { return !el.value || (same ? same(el.value, v) : el.value === v); },
        set: function (el, v) { el.value = v[0] || ''; }, clear: function (el) { el.value = ''; }
      };
      function statusIs(status, tr) {
        var left = num(tr, 'left'), due = num(tr, 'due');
        if (status === 'left') return left !== null && left > 0;
        // Left to invoice never goes below zero since 2026-11-11 (it is
        // the work still to do), so over-invoiced is the "ahead of
        // logged" case: more invoiced than the logged time has earned.
        if (status === 'over') return due !== null && num(tr, 'inv') > due + 0.005;
        if (status === 'nolog') return !(num(tr, 'hours') > 0) && !(num(tr, 'secs') > 0);
        // Settled: nothing left to invoice, something earned, and all of
        // it invoiced. Somebody with nothing earned yet is not settled.
        if (status === 'settled') return left !== null && left === 0 && due !== null && due > 0 && num(tr, 'inv') >= due - 0.005;
        return true;
      }
      function apply(persist) {
        var q = nameIn.value.trim().toLowerCase(), when = whenSel.value;
        var pos = MF.state(posSel).values.length, rate = MF.state(rateSel).values.length,
            status = MF.state(statusSel).values.length;
        dateIn.hidden = when !== 'date';
        var on = when === 'today' ? today() : (when === 'date' ? dateIn.value : '');
        var shown = [];
        rows.forEach(function (tr) {
          var ok = true;
          if (q && (tr.getAttribute('data-name') || '').toLowerCase().indexOf(q) === -1) ok = false;
          // A person on two steps holds two positions and is paid in two units.
          if (ok && pos) ok = MF.matches(posSel, (tr.getAttribute('data-positions') || '').split('|').filter(Boolean));
          if (ok && rate) ok = MF.matches(rateSel, (tr.getAttribute('data-units') || '').split(' ').filter(Boolean));
          if (ok && status) ok = MF.matches(statusSel, tr, function (st, row) { return statusIs(st, row); });
          // On the show on a date: inside their Dates. A missing end is open,
          // so a row with no dates at all (salaried, say) is never hidden.
          if (ok && on) {
            var f = tr.getAttribute('data-from'), t = tr.getAttribute('data-to');
            if ((f && on < f) || (t && on > t)) ok = false;
          }
          tr.hidden = !ok;
          if (ok) shown.push(tr);
        });
        var active = !!(q || pos || rate || status || on);
        clearA.hidden = !active;
        emptyRow.hidden = shown.length > 0;
        countEl.textContent = active ? 'Showing ' + shown.length + ' of ' + rows.length : rows.length + ' rows';
        if (!active) { foot.innerHTML = footHtml; }
        else {
          var t = { planned: 0, hours: 0, days: 0, secs: 0 }, dl = 0, m = {};
          shown.forEach(function (tr) {
            for (var k in t) t[k] += num(tr, k) || 0;
            dl += Math.max(0, num(tr, 'daysleft') || 0);   // over-plan does not cancel, as on the server
            var c = tr.getAttribute('data-cur');
            m[c] = m[c] || { due: 0, inv: 0, left: 0 };
            m[c].due += num(tr, 'due') || 0; m[c].inv += num(tr, 'inv') || 0; m[c].left += num(tr, 'left') || 0;
          });
          var curs = Object.keys(m).sort();
          var cell = function (k) { return curs.length ? curs.map(function (c) { return esc(money(m[c][k]) + ' ' + c); }).join('<br>') : '—'; };
          foot.innerHTML = '<tr><td colspan="4"><strong>Total</strong> <span class="muted small">' + shown.length + ' of ' + rows.length + ' rows · filtered</span></td>'
            + '<td class="num"><strong>' + esc(fnum(t.planned, 1)) + '</strong></td>'
            + '<td class="num"><strong>' + esc(fnum(t.hours, 1)) + ' h</strong><br><span class="muted small">' + esc(fnum(t.days, 2)) + ' d</span></td>'
            + '<td class="num"><strong>' + esc(fnum(dl, 2)) + '</strong></td>'
            + '<td class="num"><strong>' + (t.secs > 0 ? esc(fsecs(t.secs)) : '—') + '</strong></td>'
            + '<td class="num"><strong>' + cell('due') + '</strong></td>'
            + '<td class="num"><strong>' + cell('inv') + '</strong></td>'
            + '<td class="num"><strong>' + cell('left') + '</strong></td><td></td></tr>';
        }
        var kept = function (el) { var s = MF.state(el); return s.values.length ? { v: s.values, x: s.exclude } : ''; };
        if (persist) save({ q: nameIn.value, pos: kept(posSel), rate: kept(rateSel), status: kept(statusSel), when: when, date: dateIn.value });
      }

      var s = load();
      nameIn.value = s.q || '';
      // Kept as { v, x } since 2026-11-20; an older entry is one string.
      function restore(el, k) {
        var p = typeof k === 'string' ? { v: k ? [k] : [], x: false } : (k || { v: [], x: false });
        var have = Array.prototype.map.call(el.options, function (o) { return o.value; });
        var v = (p.v || []).filter(function (x) { return x && have.indexOf(x) !== -1; });
        if (v.length) MF.set(el, v, !!p.x);
      }
      restore(posSel, s.pos); restore(rateSel, s.rate); restore(statusSel, s.status);
      if (s.when) whenSel.value = s.when;
      dateIn.value = s.date || '';
      if (whenSel.value === 'date' && !dateIn.value) dateIn.value = today();
      [nameIn, dateIn].forEach(function (el) { el.addEventListener('input', function () { apply(true); }); });
      [posSel, rateSel, statusSel, whenSel].forEach(function (el) {
        el.addEventListener('change', function () {
          if (el === whenSel && whenSel.value === 'date' && !dateIn.value) dateIn.value = today();
          apply(true);
        });
      });
      clearA.addEventListener('click', function (e) {
        e.preventDefault();
        nameIn.value = ''; MF.clear(posSel); MF.clear(rateSel); MF.clear(statusSel); whenSel.value = ''; dateIn.value = '';
        apply(true);
      });
      bar.hidden = false;
      apply(false);
    })();
    </script>
  <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'pool'): ?>
<?php $pool = budget_pool($pdo, $project); $pcur = $pool['currency']; ?>

<h3>The pool <span class="muted">— the show in days, not money</span></h3>

<?php if (!$pool['days']['rows'] && !$pool['seconds']['rows'] && empty($pool['days']['extra'])): ?>
  <?php // ⚠ AN EMPTY SCREEN HAS TO SAY WHY. Three different things produce no
        // pool at all, and "nothing here" would send somebody hunting through
        // four screens to find out which. ?>
  <div class="flash flash-warn">
    <p><strong>There is no pool to show yet.</strong> It is the days in the
      <a href="?project=<?= $projectId ?>&amp;tab=projection">expense projection</a>, so it needs:</p>
    <ul class="small">
      <li>departments with work in them — shots or assets, and days per item;</li>
      <li>somebody standing in each department — set on
        <a href="crew.php?project=<?= $projectId ?>">Staffing</a>, slots count as well as people;</li>
      <li>and, to check the work fits, a start date and a deadline on each department — set on
        <a href="production.php?project=<?= $projectId ?>">Dates &amp; headcount</a>.</li>
    </ul>
    <p class="small">Nothing is typed in here. Fix those and this screen fills itself in.</p>
  </div>
<?php else: ?>

<div class="dash-strip">
  <div><span class="muted small">Day pool</span>
    <strong><?= e(fmt_num($pool['days']['pool'], 1)) ?> days</strong>
    <span class="muted small">the work in the
      <a href="?project=<?= $projectId ?>&amp;tab=projection">expense projection</a></span></div>
  <?php // CAPACITY, BESIDE THE POOL (2026-10-29). The pool is the work; this is
        // what the dates allow for it. The figure that matters is which steps
        // need more than their dates give, so it is named in the same cell. ?>
  <div><span class="muted small">Dates allow</span>
    <strong><?= e(fmt_num($pool['days']['window'], 1)) ?> days</strong>
    <?php if ($pool['days']['short']): ?>
      <span class="warn-text small"><?= count($pool['days']['short']) ?>
        department<?= count($pool['days']['short']) === 1 ? ' does' : 's do' ?> not fit their dates</span>
    <?php else: ?>
      <span class="muted small">slots &times; each department's window</span>
    <?php endif; ?></div>
  <div><span class="muted small">Days worked</span>
    <strong><?= e(fmt_num($pool['days']['used'], 1)) ?> days</strong>
    <?php // ⚠ THE SOURCE IS ON THE FIGURE, not in a footnote. Two very
          // different numbers can sit here — what the plan says has been
          // consumed, and what somebody actually recorded — and a reader who
          // does not know which is looking at is worse off than one who has no
          // number at all. ?>
    <span class="muted small">from logged hours</span>
    <?php if ($pool['unlogged']): ?>
      <span class="warn-text small"><?= count($pool['unlogged']) ?>
        department<?= count($pool['unlogged']) === 1 ? ' has' : 's have' ?> none logged</span>
    <?php endif; ?></div>
  <div><span class="muted small">Unused</span>
    <strong class="<?= $pool['days']['left'] < 0 ? 'err' : '' ?>">
      <?= e(fmt_num(abs($pool['days']['left']), 1)) ?> days</strong>
    <span class="<?= $pool['days']['left'] < 0 ? 'err' : 'muted' ?> small">
      <?= $pool['days']['left'] < 0 ? 'OVERDRAWN'
          : e(fmt_num(100 - $pool['days']['pct_used'], 0)) . '% of the pool' ?></span></div>
  <div><span class="muted small">Work done</span>
    <strong><?= e(fmt_num($pool['work']['done'], 0)) ?> of <?= e(fmt_num($pool['work']['total'], 0)) ?></strong>
    <span class="muted small">shots and assets</span></div>
  <div><span class="muted small">Pace</span>
    <strong class="<?= e($pool['days']['pace_class']) ?>">
      <?= e(fmt_num($pool['days']['pct_used'], 0)) ?>% / <?= e(fmt_num($pool['work']['pct'], 0)) ?>%</strong>
    <span class="<?= e($pool['days']['pace_class']) ?> small"><?= e($pool['days']['pace_text']) ?></span></div>
</div>

<?php // THE WHOLE SHOW AS ONE DONUT, used against unused (David, 2026-10-21:
      // "show the remaining days unused", and hovering says how many days). ?>
<div class="pool-detail pool-overall">
  <?= pool_days_donut_svg((float)$pool['days']['used'], (float)$pool['days']['pool']) ?>
  <div>
    <p><strong><?= e(fmt_num($pool['days']['used'], 1)) ?> days worked</strong>
      <span class="muted">of <?= e(fmt_num($pool['days']['pool'], 1)) ?></span></p>
    <p class="<?= $pool['days']['left'] < 0 ? 'err' : 'muted' ?>">
      <?= $pool['days']['left'] < 0
          ? e(fmt_num(abs($pool['days']['left']), 1)) . ' days over the pool'
          : e(fmt_num($pool['days']['left'], 1)) . ' days still unused' ?></p>
    <p class="muted small">Point at the donut to see each part in days.</p>
  </div>
</div>

<p class="muted small">
  Every figure above is in <strong>days</strong>; money appears only inside a department, next to the
  rate that converts it. The pool is <em>not typed in</em> — it is the Days column of the
  <a href="?project=<?= $projectId ?>&amp;tab=projection">expense projection</a>, the work each
  department needs (its items &times; days per item &times; the retake allowance, a whole day per
  person), so the two screens always agree. <strong>Dates allow</strong> is each department's slots
  multiplied by the working days between its start date and its deadline on
  <a href="production.php?project=<?= $projectId ?>">Dates &amp; headcount</a>: a department that
  needs more than that will not fit its dates as they stand.
  Days worked are only what has been logged — by hand or with the timer on
  <a href="mytasks.php">My tasks</a> — divided by this project's
  <?= e(fmt_num($pool['hours_per_day'], 1)) ?>-hour day. The dates are never used to guess it.
  <?php if ($pool['unlogged']): ?>
    A department nobody has logged time on counts as 0 days worked: <?= e(implode(', ', $pool['unlogged'])) ?>.
  <?php endif; ?>
</p>

<?php if ($pool['undated']): ?>
  <?php // ⚠ NAMED, NOT DROPPED. A step with no dates is in the pool (its work needs
        // no dates) but cannot be checked against them, and leaving that unsaid
        // would make "Dates allow" look like it covers the whole show — the
        // exact shape of failure Lesson 11 records. ?>
  <div class="flash flash-warn">
    <strong><?= count($pool['undated']) ?>
      department<?= count($pool['undated']) === 1 ? ' has' : 's have' ?> no dates</strong>,
    so <?= count($pool['undated']) === 1 ? 'its' : 'their' ?> work is in the pool but nothing says
    whether it fits: <?= e(implode(', ', $pool['undated'])) ?>. "Dates allow" leaves
    <?= count($pool['undated']) === 1 ? 'it' : 'them' ?> out, and before any time is logged
    <?= count($pool['undated']) === 1 ? 'it uses' : 'they use' ?> nothing.
    <a href="production.php?project=<?= $projectId ?>">Set the dates</a>.
  </div>
<?php endif; ?>

<?php if ($pool['days']['rows']): ?>
<h3>By department</h3>
<div class="step-cards">
  <?php foreach ($pool['days']['rows'] as $r): ?>
    <?php
    // The bar carries the step's own colour until the comparison has something
    // to say, then it carries the verdict — the same rule the production
    // dashboard's cards follow, so the two read as one family.
    $bar = $r['pace_class'] === 'ok' ? 'var(--ok)'
         : ($r['pace_class'] === 'err' ? 'var(--danger)'
            : ($r['color'] ?: 'var(--step-default)'));
    ?>
    <article class="step-card">
      <div class="step-card-head">
        <h4><a href="?project=<?= $projectId ?>&amp;tab=pool&amp;step=<?= (int)$r['id'] ?>#step-<?= (int)$r['id'] ?>"><?= e($r['name']) ?></a></h4>
        <span class="unit-badge"><?= (int)$r['slots'] ?> slot<?= $r['slots'] === 1 ? '' : 's' ?></span>
      </div>
      <?php // ⚠ OVER BUDGET IS SAID THREE TIMES ON THE CARD (David, 2026-11-05):
            // the number and the note go red, and the bar runs past the budget
            // instead of stopping at full. A bar capped at 100% made a step 30%
            // over look exactly like one that had just finished on budget. When
            // over, the track stands for the days worked: the budget part keeps
            // the card's colour, a line marks where the budget ends, and the
            // overrun after it is red. The pace colour is unchanged (David).
            // 0.05 days of slack so rounding never reads "0.0 days over".
            $over = $r['pool'] > 0 && $r['left'] < -0.05; ?>
      <?php if ($over): ?>
        <div class="mini-bar" style="display:flex" title="<?= e(fmt_num($r['used'], 1)) ?> days worked against a budget of <?= e(fmt_num($r['pool'], 1)) ?>">
          <span style="width:<?= e(fmt_num($r['pool'] / $r['used'] * 100, 1)) ?>%;background:<?= e($bar) ?>;border-radius:3px 0 0 3px"></span>
          <span style="flex:1;background:var(--danger);border-left:2px solid var(--text);border-radius:0 3px 3px 0"></span>
        </div>
      <?php else: ?>
        <div class="mini-bar"><span style="width:<?= e(fmt_num(min(100, $r['pct_used']), 1)) ?>%;background:<?= e($bar) ?>"></span></div>
      <?php endif; ?>
      <div class="mini-num<?= $over ? ' err' : '' ?>"><?= e(fmt_num($r['used'], 1)) ?><span class="mini-total">/<?= e(fmt_num($r['pool'], 1)) ?> days</span></div>
      <div class="muted small">
        <?php if ($over): ?>
          <span class="err"><?= e(fmt_num(abs($r['left']), 1)) ?> days over budget</span>
        <?php else: ?>
          <?= e(fmt_num(max(0, $r['left']), 1)) ?> days unused
        <?php endif; ?>
        <?php if ($r['rate_min'] !== null): ?>
          · <?= $r['rate_same']
                ? e(fmt_money_plain($r['rate_min'], $pcur)) . ' a day'
                : e(fmt_money_plain($r['rate_min'], $pcur)) . '—' . e(fmt_money_plain($r['rate_max'], $pcur)) . ' a day' ?>
        <?php endif; ?>
      </div>
      <?php // Does the work fit the dates? Said on every card, in words. ?>
      <?php if ($r['short'] === null): ?>
        <div class="warn-text small">no dates, so nothing checks it fits</div>
      <?php elseif ($r['short'] > 0): ?>
        <div class="warn-text small">needs <?= e(fmt_num($r['pool'], 1)) ?>, dates allow
          <?= e(fmt_num($r['window'], 1)) ?> — <?= e(fmt_num($r['short'], 1)) ?> days short</div>
      <?php else: ?>
        <div class="muted small">dates allow <?= e(fmt_num($r['window'], 1)) ?> days</div>
      <?php endif; ?>
      <div class="mini-pace">
        <div><strong><?= e(fmt_unit($r['done'], $r['unit'])) ?></strong>
          of <?= e(fmt_unit($r['total'], $r['unit'])) ?> done</div>
        <div class="<?= e($r['pace_class']) ?> small"><?= e($r['pace_text']) ?></div>
        <?php // ⚠ UNDERSTAFFING LOOKS LIKE UNDERSPENDING, and this is the line
              // that stops it reading as good news. The pool counts the slots the
              // plan plans for; only people who exist burn it. ?>
        <?php if ($r['filled'] < $r['slots']): ?>
          <div class="warn-text small"><?= (int)$r['filled'] ?> of <?= (int)$r['slots'] ?> slots filled
            — the pool assumes <?= (int)$r['slots'] ?></div>
        <?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php // SUPERVISION AND STUDIO DAYS (David, 2026-11-24): days with no quota, in the
      // pool's total above. Booked against logged, nothing else: no items, so no
      // pace. Over budget is said the same three ways as on a department card. ?>
<?php if (!empty($pool['days']['extra'])): ?>
<h3>Supervision and studio days <span class="muted small">no quota, drawn down by logged time</span></h3>
<div class="step-cards">
  <?php foreach ($pool['days']['extra'] as $x): $over = $x['pool'] > 0 && $x['left'] < -0.05; ?>
    <article class="step-card">
      <div class="step-card-head">
        <h4><?= e($x['name']) ?></h4>
        <span class="unit-badge"><?= e($x['who']) ?></span>
      </div>
      <?php if ($over): ?>
        <div class="mini-bar" style="display:flex" title="<?= e(fmt_num($x['used'], 1)) ?> days logged against <?= e(fmt_num($x['pool'], 1)) ?> booked">
          <span style="width:<?= e(fmt_num($x['pool'] / $x['used'] * 100, 1)) ?>%;background:var(--step-default);border-radius:3px 0 0 3px"></span>
          <span style="flex:1;background:var(--danger);border-left:2px solid var(--text);border-radius:0 3px 3px 0"></span>
        </div>
      <?php else: ?>
        <div class="mini-bar"><span style="width:<?= e(fmt_num(min(100, $x['pct_used']), 1)) ?>%;background:var(--violet)"></span></div>
      <?php endif; ?>
      <div class="mini-num<?= $over ? ' err' : '' ?>"><?= e(fmt_num($x['used'], 1)) ?><span class="mini-total">/<?= e(fmt_num($x['pool'], 1)) ?> days</span></div>
      <div class="muted small">
        <?php if ($over): ?>
          <span class="err"><?= e(fmt_num(abs($x['left']), 1)) ?> days over budget</span>
        <?php else: ?>
          <?= e(fmt_num(max(0, $x['left']), 1)) ?> days unused
        <?php endif; ?>
        <?php if ($x['rate'] !== null): ?> · <?= e(fmt_money_plain($x['rate'], $x['currency'])) ?> a day<?php endif; ?>
      </div>
      <?php if ($x['used'] <= 0): ?><div class="warn-text small">No time logged yet</div><?php endif; ?>
    </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($pool['seconds']['rows']): ?>
  <h3>Paid by the second <span class="muted">a separate pool, in seconds</span></h3>
  <p class="muted small">
    ⚠ These add nothing to the day pool above and take nothing from it — a second is not a day,
    and the two are never summed. They carry no pace line either: a per-second artist is paid for
    seconds <em>approved</em>, so what has been spent and what has been delivered are the same
    measurement, and comparing them would always say "level".
  </p>
  <div class="step-cards">
    <?php foreach ($pool['seconds']['rows'] as $r): ?>
      <article class="step-card">
        <div class="step-card-head">
          <h4><?= e($r['name']) ?></h4>
          <span class="unit-badge">per second</span>
        </div>
        <div class="mini-bar"><span style="width:<?= e(fmt_num(min(100, $r['pct_used']), 1)) ?>%;background:<?= e($r['color'] ?: 'var(--step-default)') ?>"></span></div>
        <div class="mini-num"><?= e(fmt_num($r['used'], 3)) ?><span class="mini-total">/<?= e(fmt_num($r['pool'], 3)) ?>s approved</span></div>
        <div class="muted small">
          <?= e(fmt_num($r['left'], 3)) ?>s to go
          <?php if ($r['rate'] !== null): ?>
            · <?= e(fmt_money_plain($r['rate'], $pcur)) ?> a second
            · <?= e(fmt_money_plain($r['rate'] * $r['pool'], $pcur)) ?> the lot
          <?php endif; ?>
        </div>
        <?php if (!$r['tracks_seconds']): ?>
          <div class="warn-text small">This department is tracked in items, not seconds, so the figures
            above are item counts. Set it to track seconds for a real seconds pool.</div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
  <p class="muted small">
    <?= e(fmt_num($pool['seconds']['used'], 3)) ?>s approved of
    <?= e(fmt_num($pool['seconds']['pool'], 3)) ?>s across
    <?= count($pool['seconds']['rows']) ?> department<?= count($pool['seconds']['rows']) === 1 ? '' : 's' ?>.
  </p>
<?php endif; ?>

<?php
// ---- one step in detail ----------------------------------------------------
// Reached by clicking a card. Rendered underneath rather than on its own page:
// the comparison that matters is between this step and the pool it came out of,
// and a separate page would put them a navigation apart.
$openId = (int)($_GET['step'] ?? 0);
$open = null;
foreach ($pool['days']['rows'] as $r) if ((int)$r['id'] === $openId) $open = $r;
?>
<?php if ($open): ?>
  <h3 id="step-<?= (int)$open['id'] ?>"><?= e($open['name']) ?>
    <span class="muted">— the detail behind the card</span></h3>
  <div class="dash-strip">
    <div><span class="muted small">Rate on this department</span>
      <strong><?= $open['rate_min'] === null ? '—'
            : e(fmt_money_plain($open['rate_min'], $pcur)) ?></strong>
      <?php // Which steps already agree on one rate is the map of how far the
            // studio is from the standard rate card David wants. Said per step,
            // because that is where it will be set. ?>
      <?php if ($open['rate_min'] === null): ?>
        <span class="warn-text small">no rate on file for anybody here</span>
      <?php elseif ($open['rate_same']): ?>
        <span class="ok small">every slot agrees — already standard</span>
      <?php else: ?>
        <span class="warn-text small">slots differ: <?= e(fmt_money_plain($open['rate_min'], $pcur)) ?>
          to <?= e(fmt_money_plain($open['rate_max'], $pcur)) ?></span>
      <?php endif; ?></div>
    <div><span class="muted small">Pool in days</span>
      <strong><?= e(fmt_num($open['pool'], 1)) ?> days</strong>
      <span class="muted small">projected work for <?= (int)$open['slots'] ?> slot<?= $open['slots'] === 1 ? '' : 's' ?></span></div>
    <div><span class="muted small">Dates allow</span>
      <strong><?= $open['window'] === null ? '—' : e(fmt_num($open['window'], 1)) . ' days' ?></strong>
      <span class="<?= $open['short'] ? 'warn-text' : 'muted' ?> small">
        <?= $open['window'] === null ? 'no start date or deadline'
            : ($open['short'] ? e(fmt_num($open['short'], 1)) . ' days short' : 'the work fits') ?></span></div>
    <div><span class="muted small">Pool in money</span>
      <strong><?= $open['rate_min'] === null ? '—'
            : e(fmt_money_plain($open['pool'] * $open['rate_min'], $pcur)) ?></strong>
      <span class="muted small">at the rate beside it</span></div>
    <div><span class="muted small">Days worked</span>
      <strong><?= e(fmt_num($open['used'], 1)) ?> days</strong>
      <?php if ($open['unlogged']): ?>
        <span class="warn-text small">No time logged yet</span>
      <?php else: ?>
        <span class="muted small">from logged hours</span>
      <?php endif; ?></div>
    <div><span class="muted small">Days worked in money</span>
      <strong><?= $open['rate_min'] === null ? '—'
            : e(fmt_money_plain($open['used'] * $open['rate_min'], $pcur)) ?></strong>
      <span class="muted small">same rate, so it tracks the days</span></div>
    <div><span class="muted small">Unused</span>
      <strong class="<?= $open['left'] < 0 ? 'err' : '' ?>"><?= e(fmt_num(abs($open['left']), 1)) ?> days</strong>
      <span class="<?= $open['left'] < 0 ? 'err' : 'muted' ?> small">
        <?= $open['left'] < 0 ? 'OVERDRAWN' : e(fmt_num(100 - $open['pct_used'], 0)) . '% still to use' ?></span></div>
  </div>

  <?php // TWO DONUTS ON ONE LINE (David, 2026-10-21): the days, used against
        // unused, with what they say beside them; then the step's shots or assets
        // by status, "to the right of the days used", with its colour key beside
        // it rather than under it. Both rings sit on the same line, captioned the
        // same way, so they read as a pair. Both answer on hover. ?>
  <?php $spread = pool_status_slices($pdo, $projectId, (int)$open['id']); ?>
  <div class="pool-detail pool-pair">
    <figure class="pool-fig">
      <?= pool_days_donut_svg((float)$open['used'], (float)$open['pool']) ?>
      <figcaption class="muted small">Days, worked and unused</figcaption>
    </figure>
    <div class="pool-pair-text">
      <p class="<?= e($open['pace_class']) ?>"><strong><?= e($open['pace_text']) ?></strong></p>
      <p class="muted small">
        <?= e(fmt_unit($open['done'], $open['unit'])) ?> of
        <?= e(fmt_unit($open['total'], $open['unit'])) ?> approved.
        <?php if ($open['filled'] < $open['slots']): ?>
          Only <?= (int)$open['filled'] ?> of <?= (int)$open['slots'] ?> slots are filled, so the
          days are being worked more slowly than the plan assumes — this department is not under budget,
          it is under-staffed.
        <?php endif; ?>
      </p>
      <p class="muted small">
        <a href="step.php?project=<?= $projectId ?>&amp;step=<?= (int)$open['id'] ?>">Open the department</a>
        · <a href="?project=<?= $projectId ?>&amp;tab=pool">close this</a>
      </p>
    </div>
    <div class="pool-status">
      <figure class="pool-fig">
        <?= pool_donut_svg($spread['slices'], (string)$spread['total'], $spread['noun']) ?>
        <figcaption class="muted small">By status</figcaption>
      </figure>
      <?php if ($spread['slices']): ?>
        <ul class="pool-legend">
          <?php foreach ($spread['slices'] as $sl): ?>
            <li><span class="dot" style="background:<?= e($sl['color']) ?>"></span><?= e($sl['small']) ?>
              <span class="muted"><?= e($sl['big']) ?></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>

  <?php // WHO IS ON IT, AND HOW EACH ONE STANDS (David, 2026-10-21: "a list to show
        // who is working on it and how much has been spent on that person vs.
        // budget, so management can spot who is over/under budget at a glance").
        // Worst first; the reading column carries the verdict in words and colour.
        // pool_step_people() says where every figure comes from. ?>
  <?php $who = pool_step_people($pdo, $project, (int)$open['id'], $pool['source'], (float)$open['lane_days']);
        $wcur = $who['currency']; ?>
  <h4>Who is on it <span class="muted small">— each person against their share of the pool</span></h4>
  <?php if (!$who['rows']): ?>
    <p class="muted small">Nobody paid by the day is in this department.</p>
  <?php else: ?>
    <div class="table-scroll">
    <table class="pool-people">
      <thead><tr>
        <th>Person</th><th class="num">Rate</th>
        <th class="num">Budget</th><th class="num">Worked</th><th class="num">Unused</th>
        <th class="num">Invoiced</th><th class="num">Work done</th><th>Reading</th>
      </tr></thead>
      <tbody>
      <?php foreach ($who['rows'] as $p): ?>
        <tr class="<?= $p['reading_class'] === 'err' ? 'pool-over' : '' ?>">
          <td><?php if ($p['is_slot']): ?>
                <span class="muted"><?= e($p['name']) ?></span> <span class="unit-badge">slot</span>
              <?php else: ?>
                <a href="person.php?project=<?= $projectId ?>&amp;crew=<?= (int)$p['crew_id'] ?>"><?= e($p['name']) ?></a>
              <?php endif; ?></td>
          <td class="num"><?= $p['rate'] !== null ? e(fmt_money_plain($p['rate'], $wcur)) . '<span class="muted small"> / day</span>'
                                                  : '<span class="warn-text small">no rate</span>' ?></td>
          <td class="num"><?= e(fmt_num($p['budget_days'], 1)) ?> d
            <?php if ($p['budget_money'] !== null): ?><div class="muted small"><?= e(fmt_money_plain($p['budget_money'], $wcur)) ?></div><?php endif; ?></td>
          <td class="num <?= $p['reading_class'] === 'err' ? 'err' : '' ?>"><?= e(fmt_num($p['used_days'], 1)) ?> d
            <?php if ($p['used_money'] !== null): ?><div class="muted small"><?= e(fmt_money_plain($p['used_money'], $wcur)) ?></div><?php endif; ?></td>
          <td class="num <?= $p['left_days'] < 0 ? 'err' : '' ?>"><?= $p['left_days'] < 0 ? '−' : '' ?><?= e(fmt_num(abs($p['left_days']), 1)) ?> d
            <?php if ($p['left_money'] !== null): ?><div class="muted small"><?= $p['left_money'] < 0 ? '−' : '' ?><?= e(fmt_money_plain(abs($p['left_money']), $wcur)) ?></div><?php endif; ?></td>
          <td class="num"><?= $p['invoiced'] !== null ? e(fmt_money_plain($p['invoiced'], $wcur)) : '<span class="muted">—</span>' ?></td>
          <td class="num"><?= $p['items'] > 0 ? (int)$p['done'] . ' of ' . (int)$p['items'] : '<span class="muted">—</span>' ?></td>
          <td class="<?= e($p['reading_class']) ?> small"><?= e($p['reading']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <?php $tt = $who['totals']; ?>
      <tfoot><tr>
        <th>All</th><th></th>
        <th class="num"><?= e(fmt_num($tt['budget_days'], 1)) ?> d
          <?php if ($tt['budget_money'] > 0): ?><div class="muted small"><?= e(fmt_money_plain($tt['budget_money'], $wcur)) ?><?= $tt['priced'] ? '' : ' +' ?></div><?php endif; ?></th>
        <th class="num"><?= e(fmt_num($tt['used_days'], 1)) ?> d
          <?php if ($tt['used_money'] > 0): ?><div class="muted small"><?= e(fmt_money_plain($tt['used_money'], $wcur)) ?><?= $tt['priced'] ? '' : ' +' ?></div><?php endif; ?></th>
        <th class="num"><?= e(fmt_num($tt['budget_days'] - $tt['used_days'], 1)) ?> d</th>
        <th class="num"><?= $tt['invoiced'] > 0 ? e(fmt_money_plain($tt['invoiced'], $wcur)) : '' ?></th>
        <th></th><th></th>
      </tr></tfoot>
    </table>
    </div>
    <p class="muted small">
      Budget is each person's share of the projected work in days (their Days on the expense
      projection), times their day rate. Used is the days they logged in this department.
      Invoiced is what they have billed against this position.
      <?php if (!$tt['priced']): ?>A "+" on a total means somebody here has no day rate, so money is missing from it.<?php endif; ?>
      People paid by the second are left out, because they have no day budget.
    </p>
  <?php endif; ?>
<?php endif; ?>

<?php endif; ?>
<script>
  // The pool donuts answer on hover: the middle of the ring shows the part under
  // the pointer, in days or items, and goes back to its own figure on leaving.
  // Each segment's <title> carries the same words for touch and screen readers.
  (function () {
    function say(svg, big, small) {
      var b = svg.querySelector('.pool-donut-big'), s = svg.querySelector('.pool-donut-small');
      if (b) b.textContent = big !== null ? big : b.getAttribute('data-rest');
      if (s) s.textContent = small !== null ? small : s.getAttribute('data-rest');
    }
    Array.prototype.forEach.call(document.querySelectorAll('.pool-donut'), function (svg) {
      Array.prototype.forEach.call(svg.querySelectorAll('.pool-seg'), function (seg) {
        seg.addEventListener('mouseenter', function () {
          say(svg, seg.getAttribute('data-big'), seg.getAttribute('data-small'));
        });
        seg.addEventListener('mouseleave', function () { say(svg, null, null); });
      });
    });
  }());
</script>
<?php endif; ?>
<?php // ---- end BUDGET POOL ------------------------------------------------ ?>

</div>
</body></html>
