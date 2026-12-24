<?php
// Commercial: every read and save the CRM screens make, as JSON.
//
// GET  ?action=load            everything the six views draw from
// GET  ?action=research        just the queue and sheet status, polled while work is queued
// POST {action: ..., ...}      one change; the screens reload the data after it
//
// Apollo leads, Claude grading, Apollo fill-in, job checks and the leads sheet
// (David, 2026-12-22; migration 118): jobs_queue, sheet_sync and moved_add
// below. Queueing is all a page does; the slow work runs in cron_crm.php.
//
// The rules (stage history, proposal Sent → Proposal, quote Approved → deal
// value, Q-YYYY-NNN numbering, import grouping and duplicate skipping) are in
// includes/crm.php, not here and not in the browser.
//
// WHO: the "Commercial" switch (includes/features.php), which the access gate
// in require_login_json() reads for this script, and an account that can save.
// Administrators only to begin with (David, 2026-11-12).

require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/crm.php';
require_once __DIR__ . '/includes/crm_jobs.php';
require_once __DIR__ . '/includes/crm_sheet.php';
require_once __DIR__ . '/includes/crm_find.php';
require_login_json();

/** The queue and the sheet, for the screen; null before migration 118. Never throws. */
function crm_research_status(PDO $pdo): ?array {
    if (!crm_facts_available($pdo)) return null;
    try {
        return ['jobs' => crm_jobs_summary($pdo), 'sheet' => crm_sheet_last($pdo), 'rows' => crm_rows_available($pdo)];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

header('Content-Type: application/json');
header('Cache-Control: no-store');

function crm_out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!crm_allowed()) crm_out(['ok' => false, 'error' => "Commercial isn't open to your account."], 403);
if (!crm_available($pdo)) crm_out(['ok' => false, 'error' => 'Commercial needs database update 089. An administrator can apply it from Migrations.'], 503);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $get = (string)($_GET['action'] ?? '');
        if ($get === 'research') crm_out(['ok' => true, 'research' => crm_research_status($pdo)]);
        if ($get !== 'load') throw new RuntimeException('Unknown request.');
        crm_out(['ok' => true] + crm_load($pdo) + ['research' => crm_research_status($pdo)]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Unknown request.');

    // Saves come from this app's own script only: it sends this header, which
    // a form on another site cannot, so a page elsewhere cannot make a signed-in
    // admin's browser change the CRM.
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'anima-crm') {
        throw new RuntimeException('That request did not come from the Commercial screen.');
    }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) throw new RuntimeException('The request was empty.');
    $action = (string)($in['action'] ?? '');
    $id = (int)($in['id'] ?? 0);

    switch ($action) {
        case 'lead_save':
            [$newId, $msg] = crm_save_lead($pdo, (array)($in['lead'] ?? []), $id);
            // Saved by hand: the company and everyone on it are no longer New.
            $cs = $pdo->prepare('SELECT id FROM crm_contacts WHERE lead_id = ?');
            $cs->execute([(int)$newId]);
            crm_seen($pdo, [(int)$newId], $cs->fetchAll(PDO::FETCH_COLUMN));
            crm_out(['ok' => true, 'id' => (string)$newId, 'message' => $msg]);
        case 'lead_stage':
            crm_out(['ok' => true, 'message' => crm_move($pdo, $id, (string)($in['stage'] ?? ''))]);
        case 'lead_log':
            crm_log($pdo, $id, (string)($in['type'] ?? ''), (string)($in['text'] ?? ''), $in['contactId'] ?? null);
            crm_out(['ok' => true, 'message' => ((string)$in['type']) . ' logged']);
        case 'lead_snooze':
            crm_out(['ok' => true, 'message' => crm_snooze($pdo, $id, (int)($in['days'] ?? 0))]);
        case 'lead_value':
            $num = crm_str($in['quoteNumber'] ?? '', 20);
            $v = crm_money($in['value'] ?? null) ?? 0.0;
            crm_set_value($pdo, $id, $v, trim('Deal value set to ' . crm_usd($v) . ' from quote ' . $num));
            $c = crm_lead($pdo, $id);
            crm_out(['ok' => true, 'message' => "{$c['company']} deal value set to " . crm_usd($v)]);
        case 'leads_stage':
            crm_out(['ok' => true, 'message' => crm_bulk_stage($pdo, crm_ids($in['ids'] ?? []), (string)($in['stage'] ?? ''))]);
        case 'leads_mine':
            crm_out(['ok' => true, 'message' => crm_bulk_mine($pdo, crm_ids($in['ids'] ?? []))]);
        case 'leads_delete':
            $n = crm_delete_leads($pdo, crm_ids($in['ids'] ?? []));
            crm_out(['ok' => true, 'message' => $n === 1 ? 'Lead deleted' : "Deleted {$n} leads"]);
        case 'proposal_save':
            [$newId, $msgs] = crm_save_proposal($pdo, (array)($in['proposal'] ?? []), $id);
            crm_out(['ok' => true, 'id' => (string)$newId, 'message' => implode('. ', $msgs)]);
        case 'proposal_status':
            crm_out(['ok' => true, 'message' => implode('. ', crm_proposal_status($pdo, $id, (string)($in['status'] ?? '')))]);
        case 'proposal_delete':
            $pdo->prepare('DELETE FROM crm_proposals WHERE id = ?')->execute([$id]);
            crm_out(['ok' => true, 'message' => 'Proposal deleted']);
        case 'quote_save':
            [$newId, $msgs] = crm_save_quote($pdo, (array)($in['quote'] ?? []), $id);
            crm_out(['ok' => true, 'id' => (string)$newId, 'message' => implode('. ', $msgs)]);
        case 'quote_status':
            crm_out(['ok' => true, 'message' => implode('. ', crm_quote_status($pdo, $id, (string)($in['status'] ?? '')))]);
        case 'quote_delete':
            $pdo->prepare('DELETE FROM crm_quotes WHERE id = ?')->execute([$id]);
            crm_out(['ok' => true, 'message' => 'Quote deleted']);
        case 'import':
            $r = crm_import($pdo, (string)($in['name'] ?? ''), (array)($in['creates'] ?? []), (array)($in['adds'] ?? []), !empty($in['assignMe']));
            crm_out(['ok' => true] + $r);

        // ---- Apollo leads, grading, fill-in, job checks, the sheet (migration 118) ----
        case 'jobs_queue': {
            if (!crm_facts_available($pdo)) throw new RuntimeException('This needs database update 118. An administrator can apply it from Migrations.');
            $kind = (string)($in['kind'] ?? '');
            $n = crm_jobs_queue($pdo, $kind, crm_ids($in['ids'] ?? []), crm_ids($in['contactIds'] ?? []), !empty($in['phones']));
            $what = ['grade' => 'compan', 'enrich' => 'contact', 'jobcheck' => 'contact'][$kind] ?? 'item';
            $word = $what === 'compan' ? ($n === 1 ? 'company' : 'companies') : ($n === 1 ? $what : $what . 's');
            $msg = $n ? (CRM_JOB_KINDS[$kind] . ": {$n} {$word} queued. Results appear here within a few minutes.")
                      : 'Nothing new to queue: those are already waiting, or have no contacts.';
            crm_out(['ok' => true, 'queued' => $n, 'message' => $msg]);
        }
        case 'sheet_sync': {
            // The one slow-ish thing a page does here: a few calls to Google,
            // seconds, not minutes. The lock in crm_sheet_sync() keeps it from
            // running beside the cron job's sync.
            if (!crm_facts_available($pdo)) throw new RuntimeException('This needs database update 118. An administrator can apply it from Migrations.');
            @set_time_limit(120);
            $r = crm_sheet_sync($pdo);
            if (!$r['ok']) throw new RuntimeException($r['status']);
            crm_out(['ok' => true, 'message' => $r['status'], 'lines' => $r['lines']]);
        }
        // ---- Find leads: search Apollo from Commercial (includes/crm_find.php) ----
        case 'find_filters':
            @set_time_limit(90);
            crm_out(['ok' => true] + crm_find_filters($pdo, (string)($in['ask'] ?? '')));
        case 'find_search':
            crm_out(['ok' => true] + crm_find_search($pdo, (array)($in['filters'] ?? []), (int)($in['page'] ?? 1), (array)($in['orgCache'] ?? [])));
        case 'find_add':
            crm_out(['ok' => true] + crm_find_add($pdo, (array)($in['people'] ?? []), !empty($in['enrich']), !empty($in['phones']), !empty($in['grade'])));
        // ---- one person's detail (Prospects, 2026-12-23) ----
        case 'seen':
            // Opened in the drawer or the person's detail: off comes "New" (migration 121).
            crm_seen($pdo, (array)($in['leads'] ?? []), (array)($in['contacts'] ?? []));
            crm_out(['ok' => true]);
        case 'person_save':
            crm_seen($pdo, [(int)($in['leadId'] ?? 0)], [(int)($in['contactId'] ?? 0)]);
            crm_out(['ok' => true, 'message' => crm_person_save($pdo, (int)($in['contactId'] ?? 0), (int)($in['leadId'] ?? 0), (array)($in['person'] ?? []))]);
        case 'grade_edit': {
            // David, 2026-12-24: "a way to override the grade manually if needed
            // and the option to add or edit to the summary text in the grading".
            // The letter, score and summary are replaced; Claude's own answer
            // stays in the detail ('claude') so the drawer can say what it was,
            // and "Grade again" starts over from a fresh Claude grade.
            if (!crm_facts_available($pdo)) throw new RuntimeException('Run database update 118 first.');
            crm_lead($pdo, $id);
            $grade = crm_grade($in['grade'] ?? '');
            if ($grade === null) throw new RuntimeException('Pick a grade: A, B, C or D.');
            $score = ($in['score'] ?? '') === '' || $in['score'] === null ? null : max(0, min(100, (int)$in['score']));
            $summary = crm_str($in['summary'] ?? '', 2000);
            $q = $pdo->prepare('SELECT grade, grade_score, grade_summary, grade_detail FROM crm_lead_facts WHERE lead_id = ?');
            $q->execute([$id]);
            $old = $q->fetch() ?: ['grade' => null, 'grade_score' => null, 'grade_summary' => '', 'grade_detail' => null];
            $detail = json_decode((string)($old['grade_detail'] ?? ''), true);
            if (!is_array($detail)) $detail = ['criteria' => []];
            if (!isset($detail['claude']) && $old['grade'] !== null && empty($detail['manual'])) {
                $detail['claude'] = ['grade' => $old['grade'], 'score' => $old['grade_score'] === null ? null : (int)$old['grade_score'], 'summary' => (string)$old['grade_summary']];
            }
            $detail['grade'] = $grade; $detail['score'] = $score; $detail['summary'] = $summary;
            $detail['manual'] = ['by' => current_user_display(), 'at' => crm_now()];
            crm_facts_set_raw($pdo, 'crm_lead_facts', 'lead_id', $id, [
                'grade' => $grade, 'grade_score' => $score, 'grade_summary' => $summary,
                'grade_detail' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $was = $old['grade'] !== null ? $old['grade'] . ($old['grade_score'] !== null ? ' (' . (int)$old['grade_score'] . ')' : '') : 'ungraded';
            crm_add_activity($pdo, $id, 'Note', 'Grade set by hand to ' . $grade . ($score !== null ? " ($score/100)" : '') . ', was ' . $was . ($summary !== (string)$old['grade_summary'] ? '. Summary: ' . $summary : ''));
            crm_touch($pdo, $id);
            crm_out(['ok' => true, 'message' => 'Grade saved']);
        }
        case 'lead_field': {
            // A company's name or type of games, edited in the Prospects table (2026-12-23).
            $field = ['company' => 'company', 'type' => 'project_type'][(string)($in['field'] ?? '')] ?? null;
            if (!$field) throw new RuntimeException('That can’t be edited here.');
            $v = crm_str($in['value'] ?? '', 255);
            if ($field === 'company' && $v === '') throw new RuntimeException('A company needs a name.');
            $lead = crm_lead($pdo, $id);
            if ((string)$lead[$field] === $v) crm_out(['ok' => true, 'message' => 'Nothing changed']);
            $pdo->prepare("UPDATE crm_leads SET {$field} = ?, updated_at = ? WHERE id = ?")->execute([$v, crm_now(), $id]);
            crm_seen($pdo, [$id], []);
            crm_add_activity($pdo, $id, 'Note', ($field === 'company' ? 'Renamed' : 'Type of games set') . ' from “' . $lead[$field] . '” to “' . $v . '”');
            crm_out(['ok' => true, 'message' => 'Saved']);
        }
        case 'people_status': {
            // Several people's Outreach status at once (Prospects' tick boxes).
            $st = (string)($in['status'] ?? '');
            if (trim($st) === '') throw new RuntimeException('Type the outreach status to set.');
            $n = 0;
            foreach (array_slice((array)($in['keys'] ?? []), 0, 2000) as $k) {
                if (!preg_match('/^([cl])(\d+)$/', (string)$k, $m)) continue;
                $r = $m[1] === 'c' ? crm_person_save($pdo, (int)$m[2], 0, ['row' => ['status' => $st]])
                                   : crm_person_save($pdo, 0, (int)$m[2], ['row' => ['status' => $st]]);
                if ($r === 'Saved') $n++;
            }
            crm_out(['ok' => true, 'message' => $n ? "Outreach status set to “" . crm_str($st, 120) . "” for {$n} " . ($n === 1 ? 'person' : 'people') : 'Nothing changed']);
        }
        case 'moved_add':
            crm_out(['ok' => true] + crm_moved_add($pdo, (int)($in['contactId'] ?? 0), !empty($in['enrich'])));
    }
    throw new RuntimeException('Unknown request.');
} catch (Throwable $e) {
    // A RuntimeException is a sentence written for the reader; anything else is
    // a fault, said plainly rather than dressed up as advice.
    // (A PDOException is a RuntimeException too, so it is named first.)
    $msg = ($e instanceof RuntimeException && !($e instanceof PDOException)) ? $e->getMessage() : 'Couldn’t save: ' . $e->getMessage();
    crm_out(['ok' => false, 'error' => $msg], 400);
}
