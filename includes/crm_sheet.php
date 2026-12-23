<?php
// COMMERCIAL ⇄ the leads Google Sheet, both ways (migration 118).
//
// David, 2026-12-22: "We will be using this spreadsheet as the source of
// truth", and "We can either modify the spreadsheet or the data from the
// Commercial tab, they should sync". Asked what happens when both sides change
// the same cell before a sync: "Sheet wins, Anima logs it".
//
// ⚠ WHY THIS SYNC GOES BOTH WAYS WHEN THE SPELL BACKUP DOES NOT. The Spell
// backup (includes/sheet_backup.php, DECISIONS 2026-11-19) turned a two-way
// sync down: there the sheet is a copy for outages, and a sort or a fill-down
// would silently rewrite real production statuses. Here the sheet is where the
// leads LIVE, so edits there are the point. The same protections apply:
//
//   - ROWS ARE MATCHED BY THE "Anima ID" COLUMN, never by position, so sorting,
//     filtering or inserting rows in the sheet is safe. The id is the contact's.
//   - A CELL IS COMPARED WITH WHAT BOTH SIDES LAST AGREED (crm_sheet_rows), so
//     the sync knows WHICH side changed it: only the sheet → Anima takes it;
//     only Anima → the sheet takes it; both → the sheet's value is kept and
//     Anima's is written in the lead's activity, so nothing is lost unseen.
//   - A ROW WITHOUT AN ID is a lead someone typed into the sheet: Anima adds it
//     (to the company already in Commercial, by name, when there is one) and
//     writes the new id back.
//   - A ROW DELETED FROM THE SHEET is NOT deleted from Anima. It is listed in
//     the sync's report and not added back. Deleting stays a choice made in
//     Commercial.
//   - A contact deleted in Anima keeps its row in the sheet (reported). Nothing
//     is ever removed from the sheet by the sync.
//   - Values are written RAW: a cell that starts with "=" arrives as text,
//     never as a formula, whatever Apollo or anybody typed.
//
// ⚠ WHICH COLUMNS. The sheet's own headings decide: the sync recognises Apollo's
// export headings (Company Name, # Employees, Email, Person Linkedin Url…) and
// leaves every other column alone. It adds only what it needs and Apollo does
// not export: "Anima ID" (the key), and Anima's own read-only columns (Anima
// Status, Anima Grade, Anima Grade Reason, Anima Job Check). A fresh empty
// tab gets a full set of headings.
//
// ⚠ ONE CONTACT, ONE ROW, like Apollo's export. Company columns repeat on every
// row of that company; a change on any one of them is a change to the company.
// A lead with no contacts has no row.
//
// ⚠ IT MUST BE A GOOGLE SHEET, not an Excel file opened in Google Sheets: the
// Sheets API cannot read or write an .xlsx. A link whose id is 33 characters
// long (like the one shared on 2026-12-22) is usually an uploaded Excel file;
// File → Save as Google Sheets makes a real one with a new link.
//
// Run by cron_crm.php every few minutes, and by the "Sync now" button. A MySQL
// named lock keeps two syncs from running at once.

require_once __DIR__ . '/crm_facts.php';
require_once __DIR__ . '/google_sheets.php';

/**
 * The columns the sync knows. h: the heading (Apollo's own wording), lvl:
 * lead or contact, src: where the value lives, t: type for comparing, out:
 * Anima writes it and never reads it back. 'Name' is First Name + Last Name.
 *
 * a: other headings that mean the same column. The studio's own sheet (the
 * GAMES tab, kept by hand before Apollo) says Company, Name, Position, Contact
 * Linkedin, Contact Email… (David, 2026-12-23: "main list is in GAMES tab").
 * The sheet's own heading is used wherever it has one; h is the name the
 * snapshot is kept under, and the heading a column gets when the sync adds it.
 * opt: never added to a sheet that lacks it. add: added to any sheet that
 * lacks it (on an empty tab every column without opt is added).
 */
function crm_sheet_cols(): array {
    $L = 'lead'; $C = 'contact';
    return [
        ['h' => 'Name', 'lvl' => $C, 'src' => 'name', 'f' => 'full', 't' => 's', 'opt' => true, 'a' => ['Full Name', 'Contact Name', 'Contact']],
        ['h' => 'First Name', 'lvl' => $C, 'src' => 'name', 'f' => 'first', 't' => 's'],
        ['h' => 'Last Name', 'lvl' => $C, 'src' => 'name', 'f' => 'last', 't' => 's'],
        ['h' => 'Title', 'lvl' => $C, 'src' => 'c', 'f' => 'title', 't' => 's:255', 'a' => ['Position', 'Job Title', 'Role']],
        ['h' => 'Company Name', 'lvl' => $L, 'src' => 'lead', 'f' => 'company', 't' => 's:255', 'a' => ['Company', 'Client']],
        ['h' => 'Type of games', 'lvl' => $L, 'src' => 'lead', 'f' => 'project_type', 't' => 's:255', 'opt' => true, 'a' => ['Project type', 'Type']],
        ['h' => 'Email', 'lvl' => $C, 'src' => 'c', 'f' => 'email', 't' => 's:255', 'a' => ['Contact Email', 'Email Address']],
        ['h' => 'Email Status', 'lvl' => $C, 'src' => 'cf', 'f' => 'email_status', 't' => 's:30', 'a' => ['Email status (Apollo)']],
        ['h' => 'Phone', 'lvl' => $C, 'src' => 'c', 'f' => 'phone', 't' => 's:80', 'opt' => true, 'add' => true, 'a' => ['Contact Phone']],
        ['h' => 'Work Direct Phone', 'lvl' => $C, 'src' => 'cf', 'f' => 'direct_phone', 't' => 's:80'],
        ['h' => 'Mobile Phone', 'lvl' => $C, 'src' => 'cf', 'f' => 'mobile_phone', 't' => 's:80'],
        ['h' => 'Corporate Phone', 'lvl' => $C, 'src' => 'cf', 'f' => 'corporate_phone', 't' => 's:80', 'a' => ['Company main phone', 'Company Phone']],
        ['h' => 'Seniority', 'lvl' => $C, 'src' => 'cf', 'f' => 'seniority', 't' => 's:60'],
        ['h' => 'Departments', 'lvl' => $C, 'src' => 'cf', 'f' => 'department', 't' => 's:160'],
        ['h' => 'Person Linkedin Url', 'lvl' => $C, 'src' => 'cf', 'f' => 'linkedin_url', 't' => 's:255', 'a' => ['Contact Linkedin', 'LinkedIn', 'Linkedin Url']],
        ['h' => 'City', 'lvl' => $C, 'src' => 'cf', 'f' => 'city', 't' => 's:120'],
        ['h' => 'Country', 'lvl' => $C, 'src' => 'cf', 'f' => 'country', 't' => 's:80'],
        ['h' => 'Website', 'lvl' => $L, 'src' => 'lead', 'f' => 'website', 't' => 's:255', 'a' => ['Company website']],
        ['h' => 'Company Linkedin Url', 'lvl' => $L, 'src' => 'lf', 'f' => 'linkedin_url', 't' => 's:255'],
        ['h' => '# Employees', 'lvl' => $L, 'src' => 'lf', 'f' => 'employees', 't' => 'i', 'a' => ['Employees (Apollo est.)', 'Employees']],
        ['h' => 'Industry', 'lvl' => $L, 'src' => 'lf', 'f' => 'industry', 't' => 's:120'],
        ['h' => 'Annual Revenue', 'lvl' => $L, 'src' => 'lf', 'f' => 'annual_revenue', 't' => 'i', 'a' => ['Annual revenue (Apollo est.)', 'Revenue']],
        ['h' => 'Total Funding', 'lvl' => $L, 'src' => 'lf', 'f' => 'total_funding', 't' => 'i'],
        ['h' => 'Latest Funding', 'lvl' => $L, 'src' => 'lf', 'f' => 'latest_funding', 't' => 's:60'],
        ['h' => 'Latest Funding Amount', 'lvl' => $L, 'src' => 'lf', 'f' => 'latest_funding_amount', 't' => 'i'],
        ['h' => 'Last Raised At', 'lvl' => $L, 'src' => 'lf', 'f' => 'last_raised_at', 't' => 'd'],
        ['h' => 'Company City', 'lvl' => $L, 'src' => 'lf', 'f' => 'city', 't' => 's:120'],
        ['h' => 'Company Country', 'lvl' => $L, 'src' => 'lf', 'f' => 'country', 't' => 's:80'],
        ['h' => 'Keywords', 'lvl' => $L, 'src' => 'lf', 'f' => 'keywords', 't' => 't'],
        ['h' => 'Primary Intent Topic', 'lvl' => $L, 'src' => 'lf', 'f' => 'intent_topic', 't' => 's:160'],
        ['h' => 'Primary Intent Score', 'lvl' => $L, 'src' => 'lf', 'f' => 'intent_score', 't' => 's:20'],
        ['h' => 'Apollo Person Id', 'lvl' => $C, 'src' => 'cf', 'f' => 'apollo_person_id', 't' => 's:40'],
        ['h' => 'Apollo Account Id', 'lvl' => $L, 'src' => 'lf', 'f' => 'apollo_account_id', 't' => 's:40'],
        // The sheet's own per-person columns (migration 120; David and Tim,
        // 2026-12-23). lvl row: one value per sheet row, a contact's row or a
        // company row with nobody on it yet. Never added to a sheet without them.
        ['h' => 'Priority', 'lvl' => 'row', 'src' => 'rf', 'f' => 'priority', 't' => 's:60', 'opt' => true],
        ['h' => 'Outreach status', 'lvl' => 'row', 'src' => 'rf', 'f' => 'outreach_status', 't' => 's:120', 'opt' => true],
        ['h' => 'Contacted through', 'lvl' => 'row', 'src' => 'rf', 'f' => 'contacted_through', 't' => 's:120', 'opt' => true],
        ['h' => 'Date of First Lead', 'lvl' => 'row', 'src' => 'rf', 'f' => 'first_lead', 't' => 's:40', 'opt' => true, 'a' => ['First Lead', 'Date First Lead']],
        ['h' => 'Date Last Contacted', 'lvl' => 'row', 'src' => 'rf', 'f' => 'last_contacted', 't' => 's:40', 'opt' => true, 'a' => ['Last Contacted']],
        ['h' => 'Other Notes', 'lvl' => 'row', 'src' => 'rf', 'f' => 'notes', 't' => 't', 'opt' => true, 'a' => ['Notes']],
        ['h' => 'Contacted by', 'lvl' => 'row', 'src' => 'rf', 'f' => 'contacted_by', 't' => 's:120', 'opt' => true],
        ['h' => 'Anima Status', 'lvl' => $L, 'src' => 'stage', 'f' => 'stage', 't' => 's', 'add' => true],
        ['h' => 'Anima Grade', 'lvl' => $L, 'src' => 'calc', 'f' => 'grade', 't' => 's', 'out' => true, 'add' => true],
        ['h' => 'Anima Grade Reason', 'lvl' => $L, 'src' => 'calc', 'f' => 'grade_summary', 't' => 's', 'out' => true, 'add' => true],
        ['h' => 'Anima Job Check', 'lvl' => $C, 'src' => 'calc', 'f' => 'job', 't' => 's', 'out' => true, 'add' => true],
        ['h' => 'Anima ID', 'lvl' => $C, 'src' => 'key', 'f' => 'id', 't' => 's', 'add' => true],
    ];
}

/** Where the leads sheet is: [spreadsheet id, tab id or null], from config.php's 'crm_leads_sheet' (a link or an id). */
function crm_sheet_where(): array {
    global $config;
    $v = trim((string)($config['crm_leads_sheet'] ?? ''));
    $id = $v; $gid = null;
    if (preg_match('#/d/([a-zA-Z0-9_-]+)#', $v, $m)) $id = $m[1];
    if (preg_match('#[?&\#]gid=(\d+)#', $v, $m)) $gid = (int)$m[1];
    return [$id, $gid];
}

/** What is missing before the sync can run, as a sentence, or null. */
function crm_sheet_problem(): ?string {
    global $config;
    [$id] = crm_sheet_where();
    if ($id === '') return "The leads sheet isn't connected yet: config.php needs 'crm_leads_sheet' (the sheet's link).";
    return gsheet_key_problem();
}

/**
 * Whether Anima can take this value from the sheet. One it cannot (a status
 * that is not one of Commercial's, a blank company name) is put back to
 * Anima's value at the sync, instead of the two sides quietly disagreeing.
 */
function crm_sheet_takes(array $col, string $v): bool {
    if ($col['src'] === 'stage') {
        foreach (CRM_STAGES as $k => $s) if (strcasecmp($s['label'], $v) === 0 || strcasecmp($k, $v) === 0) return true;
        return false;
    }
    if ($col['src'] === 'lead' && $col['f'] === 'company') return $v !== '';
    return true;
}

/** A value made comparable for its column type. */
function crm_sheet_norm(string $t, $v): string {
    $s = trim(str_replace("\r\n", "\n", (string)($v ?? '')));
    if ($t === 'i') { $n = crm_fact_int($s); return $n === null ? '' : (string)$n; }
    if ($t === 'd') return (string)(crm_date($s) ?? '');
    if (str_starts_with($t, 's:80')) return crm_clean_phone($s);
    return $s;
}

/** Column number → A, B, … Z, AA … */
function crm_sheet_letter(int $i): string {
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

/** Anima's value for one column of one contact's row. $rf: the row's own fields (migration 120). */
function crm_sheet_anima(array $col, array $lead, array $lf, array $c, array $cf, array $rf = []): string {
    switch ($col['src']) {
        case 'rf': return crm_sheet_norm($col['t'], $rf[$col['f']] ?? '');
        case 'lead': return (string)($lead[$col['f']] ?? '');
        case 'lf': return crm_sheet_norm($col['t'], $lf[$col['f']] ?? '');
        case 'c': return (string)($c[$col['f']] ?? '');
        case 'cf': return crm_sheet_norm($col['t'], $cf[$col['f']] ?? '');
        case 'stage': return crm_stage_label(crm_stage($lead['stage']));
        case 'key': return isset($c['id']) ? (string)$c['id'] : 'L' . $lead['id'];
        case 'name':
            if ($col['f'] === 'full') return trim((string)($c['name'] ?? ''));
            $parts = preg_split('/\s+/', trim((string)($c['name'] ?? '')), 2);
            return $col['f'] === 'first' ? ($parts[0] ?? '') : ($parts[1] ?? '');
        case 'calc':
            if ($col['f'] === 'grade') return ($lf['grade'] ?? '') !== '' && $lf['grade'] !== null ? $lf['grade'] . ' · ' . (int)$lf['grade_score'] . '/100' : '';
            if ($col['f'] === 'grade_summary') return (string)($lf['grade_summary'] ?? '');
            if ($col['f'] === 'job') {
                $st = (string)($cf['job_status'] ?? '');
                $when = !empty($cf['job_checked_at']) ? ' (' . date('M j', strtotime((string)$cf['job_checked_at'])) . ')' : '';
                if ($st === 'same') return 'Still there' . $when;
                if ($st === 'moved') return 'Moved to ' . $cf['job_company'] . ($cf['job_title'] ? ' as ' . $cf['job_title'] : '') . $when;
                if ($st === 'unknown') return 'Unknown' . $when;
                return '';
            }
    }
    return '';
}

/**
 * Run one sync. Returns ['ok' => bool, 'status' => one line, 'lines' => details].
 * $dry: read and work out what would change, write nothing.
 */
function crm_sheet_sync(PDO $pdo, bool $dry = false): array {
    if (($p = crm_sheet_problem()) !== null) return ['ok' => false, 'status' => $p, 'lines' => []];
    if (!crm_facts_available($pdo)) return ['ok' => false, 'status' => 'Commercial needs database update 118 first.', 'lines' => []];
    if ((int)$pdo->query("SELECT GET_LOCK('anima_crm_sheet', 0)")->fetchColumn() !== 1) {
        return ['ok' => true, 'status' => 'A sync is already running.', 'lines' => []];
    }
    try {
        $res = crm_sheet_sync_locked($pdo, $dry);
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (stripos($msg, 'not supported for this document') !== false || stripos($msg, 'FAILED_PRECONDITION') !== false) {
            $msg = 'The leads file is an Excel file, which the Google Sheets API cannot edit. Open it in Google Sheets, choose File → Save as Google Sheets, share the new sheet with the service account, and put its link in config.php.';
        }
        $res = ['ok' => false, 'status' => 'The sheet sync failed: ' . $msg, 'lines' => []];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('anima_crm_sheet')");
    }
    if (!$dry) crm_sheet_remember($pdo, $res);
    return $res;
}

/** The last result, for the screen: studio_settings rows (migration 112), quietly skipped before then. */
function crm_sheet_remember(PDO $pdo, array $res): void {
    try {
        $up = $pdo->prepare('INSERT INTO studio_settings (name, value, updated_by, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()');
        $up->execute(['crm_sheet_synced_at', date('c'), 'sync']);
        $up->execute(['crm_sheet_result', mb_substr(($res['ok'] ? '' : '! ') . $res['status'], 0, 250), 'sync']);
    } catch (Throwable $e) { /* the result is shown on screen anyway */ }
}

function crm_sheet_last(PDO $pdo): array {
    try {
        $r = $pdo->query("SELECT name, value FROM studio_settings WHERE name IN ('crm_sheet_synced_at','crm_sheet_result')")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) { $r = []; }
    $txt = (string)($r['crm_sheet_result'] ?? '');
    [$id, $gid] = crm_sheet_where();
    return [
        'configured' => crm_sheet_problem() === null,
        'problem' => crm_sheet_problem(),
        'url' => $id !== '' ? 'https://docs.google.com/spreadsheets/d/' . rawurlencode($id) . '/edit' . ($gid !== null ? '#gid=' . $gid : '') : '',
        'at' => $r['crm_sheet_synced_at'] ?? null,
        'ok' => !str_starts_with($txt, '! '),
        'status' => ltrim($txt, '! '),
    ];
}

function crm_sheet_sync_locked(PDO $pdo, bool $dry): array {
    [$sheetId, $gid] = crm_sheet_where();
    $meta = gsheet_call('GET', rawurlencode($sheetId) . '?fields=' . rawurlencode('sheets(properties(sheetId,title,gridProperties(rowCount,columnCount)))'));
    $tab = null;
    foreach ($meta['sheets'] ?? [] as $s) {
        if ($tab === null || ($gid !== null && (int)$s['properties']['sheetId'] === $gid)) $tab = $s['properties'];
        if ($gid !== null && (int)$s['properties']['sheetId'] === $gid) break;
    }
    if (!$tab) throw new RuntimeException('The spreadsheet has no tabs.');
    $title = (string)$tab['title'];
    $gridCols = (int)($tab['gridProperties']['columnCount'] ?? 26);
    $values = gsheet_read($sheetId, [gsheet_range($title, 'A1:ZZ')])[0] ?? [];

    // ---- headings -----------------------------------------------------------------
    $cols = crm_sheet_cols();
    // Before migration 120 the sheet's own per-person columns are left alone.
    if (!crm_rows_available($pdo)) $cols = array_values(array_filter($cols, fn($c) => $c['src'] !== 'rf'));
    $header = array_map(fn($h) => trim((string)$h), $values[0] ?? []);
    $norm = fn($h) => strtolower(preg_replace('/[^a-z0-9#]+/i', ' ', trim($h)));
    $at = [];
    foreach ($header as $i => $h) if ($h !== '' && !isset($at[$norm($h)])) $at[$norm($h)] = $i;
    $fresh = !array_filter($header, fn($h) => $h !== '');
    $newHeads = [];
    $taken = [];
    foreach ($cols as $k => $col) {
        $i = null;
        foreach (array_merge([$col['h']], $col['a'] ?? []) as $h) {
            $j = $at[$norm($h)] ?? null;
            if ($j !== null && !isset($taken[$j])) { $i = $j; break; }
        }
        if ($i !== null) $taken[$i] = true;
        // A sheet with a single Name column needs no First/Last Name columns added.
        if ($i === null && !$fresh && $col['src'] === 'name') { $cols[$k]['i'] = null; continue; }
        if ($i === null && ($fresh ? empty($col['opt']) : !empty($col['add']))) {
            $i = count($header) + count($newHeads);
            $newHeads[$i] = $col['h'];
        }
        $cols[$k]['i'] = $i;
    }
    $cols = array_values(array_filter($cols, fn($c) => $c['i'] !== null));
    $keyCol = null;
    foreach ($cols as $c) if ($c['src'] === 'key') $keyCol = $c['i'];
    // A row's value for a column, by the column's canonical heading.
    $get = function (array $row, string $h) use ($cols): string {
        foreach ($cols as $c) if ($c['h'] === $h) return trim((string)($row[$c['i']] ?? ''));
        return '';
    };
    $rowName = fn(array $row) => $get($row, 'Name') !== '' ? $get($row, 'Name') : trim($get($row, 'First Name') . ' ' . $get($row, 'Last Name'));
    $width = max(count($header) + count($newHeads), 1);

    // ---- Anima's side -------------------------------------------------------------
    $leads = [];
    foreach ($pdo->query('SELECT * FROM crm_leads')->fetchAll() as $l) $leads[(int)$l['id']] = $l;
    $lfs = [];
    foreach ($pdo->query('SELECT * FROM crm_lead_facts')->fetchAll() as $f) $lfs[(int)$f['lead_id']] = $f;
    $contacts = [];
    foreach ($pdo->query('SELECT * FROM crm_contacts ORDER BY lead_id, position, id')->fetchAll() as $c) $contacts[(int)$c['id']] = $c;
    $cfs = [];
    foreach ($pdo->query('SELECT * FROM crm_contact_facts')->fetchAll() as $f) $cfs[(int)$f['contact_id']] = $f;
    $rfs = crm_rows_all($pdo);   // row id => the row's own fields
    $snap = [];
    foreach ($pdo->query('SELECT * FROM crm_sheet_rows')->fetchAll() as $r) {
        $snap[(int)$r['contact_id']] = ['vals' => json_decode((string)$r['vals'], true) ?: [], 'gone' => (int)$r['gone'] === 1];
    }

    // ---- the sheet's rows ----------------------------------------------------------
    $rows = [];      // contact id => sheet row index (0-based, 0 = headings)
    $lrows = [];     // lead id => sheet row index, for a company row with nobody on it yet
    $unkeyed = [];   // sheet row index => cells, rows someone added in the sheet
    $promote = [];   // sheet row index => lead id: a company row someone has since typed a person into
    $report = ['fromSheet' => 0, 'toSheet' => 0, 'clash' => 0, 'added' => 0, 'appended' => 0, 'goneSheet' => 0, 'goneAnima' => 0, 'twice' => 0, 'skipped' => 0];
    $cell = fn(array $row, int $i) => (string)($row[$i] ?? '');
    for ($r = 1, $n = count($values); $r < $n; $r++) {
        $row = $values[$r];
        if (!array_filter($row, fn($v) => trim((string)$v) !== '')) continue;
        $id = $keyCol !== null ? trim($cell($row, $keyCol)) : '';
        if ($id === '') { $unkeyed[$r] = $row; continue; }
        // ⚠ A COMPANY ROW, nobody on it yet (David, 2026-12-23: rows such as
        // "10:10 games" list only the company). Its Anima ID is L and the
        // lead's id, and its snapshot is kept under minus the lead's id (a
        // contact's is under its own id; ids are never negative).
        if (preg_match('/^L(\d+)$/i', $id, $m)) {
            $lid = (int)$m[1];
            if (!isset($leads[$lid])) { $report['goneAnima']++; continue; }
            if (isset($lrows[$lid]) || in_array($lid, $promote, true)) { $report['twice']++; continue; }
            if ($rowName($row) !== '' || $get($row, 'Email') !== '') { $unkeyed[$r] = $row; $promote[$r] = $lid; continue; }
            $lrows[$lid] = $r;
            continue;
        }
        if (!ctype_digit($id)) { $report['skipped']++; continue; }
        $cid = (int)$id;
        if (isset($rows[$cid])) { $report['twice']++; continue; }
        if (!isset($contacts[$cid])) { $report['goneAnima']++; continue; }
        $rows[$cid] = $r;
    }

    $writes = [];    // [row, col, value]
    $applyLead = []; // lead id => [col => sheet value]
    $applyContact = [];
    $applyRow = [];  // row id => [field => sheet value]
    $newSnap = [];
    $clashes = [];   // lead id => [sentences]
    $edited = [];    // lead id => [headings taken from the sheet]

    // Company columns: decided once per lead over all its rows.
    $rowsByLead = [];
    foreach ($rows as $cid => $r) $rowsByLead[(int)$contacts[$cid]['lead_id']][$cid] = $r;
    foreach ($lrows as $lid => $r) $rowsByLead[$lid][-$lid] = $r;

    foreach ($cols as $col) {
        if ($col['src'] === 'key') continue;
        // The row's own columns: one value per row, a contact's or a company row's.
        if ($col['lvl'] === 'row') {
            $members = $rows;
            foreach ($lrows as $lid => $r) $members[-$lid] = $r;
            foreach ($members as $rid => $r) {
                $lid = $rid > 0 ? (int)$contacts[$rid]['lead_id'] : -$rid;
                $A = crm_sheet_norm($col['t'], $rfs[$rid][$col['f']] ?? '');
                $S = crm_sheet_norm($col['t'], $cell($values[$r], $col['i']));
                $base = $snap[$rid]['vals'][$col['h']] ?? null;
                $changed = $base === null ? ($S !== '' && $S !== $A) : $S !== (string)$base;
                $final = $changed ? $S : $A;
                if ($changed && $S !== $A) {
                    $applyRow[$rid][$col['f']] = $S;
                    // The first sync after migration 120 copies every row's
                    // values in: not an edit worth a line in each activity.
                    if ($base !== null) $edited[$lid][] = $col['h'];
                    if ($base !== null && $A !== (string)$base) {
                        $who = $rid > 0 ? ($contacts[$rid]['name'] ?: $contacts[$rid]['email']) : 'the company row';
                        $clashes[$lid][] = "{$col['h']} of {$who}: the sheet's \"{$S}\" replaced Anima's \"{$A}\"";
                    }
                }
                $newSnap[$rid][$col['h']] = $final;
                if ($S !== $final) $writes[] = [$r, $col['i'], $final];
            }
            continue;
        }
        if ($col['lvl'] === 'lead') {
            foreach ($rowsByLead as $lid => $members) {
                $lead = $leads[$lid]; $lf = $lfs[$lid] ?? [];
                $first = array_key_first($members);
                $A = crm_sheet_norm($col['t'], crm_sheet_anima($col, $lead, $lf, $first > 0 ? $contacts[$first] : [], $first > 0 ? ($cfs[$first] ?? []) : []));
                $final = $A; $fromSheet = null; $baseSeen = null;
                if (empty($col['out'])) {
                    foreach ($members as $cid => $r) {
                        $S = crm_sheet_norm($col['t'], $cell($values[$r], $col['i']));
                        $base = $snap[$cid]['vals'][$col['h']] ?? null;
                        $changed = $base === null ? ($S !== '' && $S !== $A) : $S !== (string)$base;
                        if ($changed && crm_sheet_takes($col, $S)) { $fromSheet = $S; $baseSeen = $base; break; }
                    }
                    if ($fromSheet !== null) {
                        $final = $fromSheet;
                        if ($final !== $A) {
                            $applyLead[$lid][$col['h']] = [$col, $final];
                            $edited[$lid][] = $col['h'];
                            if ($baseSeen !== null && $A !== (string)$baseSeen) {
                                $clashes[$lid][] = "{$col['h']}: the sheet's \"{$final}\" replaced Anima's \"{$A}\"";
                            }
                        }
                    }
                }
                foreach ($members as $cid => $r) {
                    if (crm_sheet_norm($col['t'], $cell($values[$r], $col['i'])) !== $final) $writes[] = [$r, $col['i'], $final];
                    if (empty($col['out'])) $newSnap[$cid][$col['h']] = $final;
                }
            }
            continue;
        }
        foreach ($rows as $cid => $r) {
            $c = $contacts[$cid]; $lid = (int)$c['lead_id'];
            $A = crm_sheet_norm($col['t'], crm_sheet_anima($col, $leads[$lid], $lfs[$lid] ?? [], $c, $cfs[$cid] ?? []));
            $S = crm_sheet_norm($col['t'], $cell($values[$r], $col['i']));
            $final = $A;
            if (empty($col['out'])) {
                $base = $snap[$cid]['vals'][$col['h']] ?? null;
                $changed = $base === null ? ($S !== '' && $S !== $A) : $S !== (string)$base;
                if ($changed && $S !== $A) {
                    $final = $S;
                    $applyContact[$cid][$col['h']] = [$col, $S];
                    $edited[$lid][] = $col['h'];
                    if ($base !== null && $A !== (string)$base) {
                        $clashes[$lid][] = "{$col['h']} of " . ($c['name'] ?: $c['email']) . ": the sheet's \"{$S}\" replaced Anima's \"{$A}\"";
                    }
                } elseif ($changed) {
                    $final = $S;
                }
                $newSnap[$cid][$col['h']] = $final;
            }
            if ($S !== $final) $writes[] = [$r, $col['i'], $final];
        }
    }

    // ---- apply the sheet's changes to Anima ---------------------------------------------
    if (!$dry) {
        $pdo->beginTransaction();
        try {
            foreach ($applyLead as $lid => $sets) {
                crm_sheet_apply($pdo, $lid, null, $sets);
                $report['fromSheet'] += count($sets);
            }
            foreach ($applyContact as $cid => $sets) {
                crm_sheet_apply($pdo, (int)$contacts[$cid]['lead_id'], $cid, $sets);
                $report['fromSheet'] += count($sets);
            }
            foreach ($applyRow as $rid => $vals) {
                crm_rows_put($pdo, $rid, $vals);
                $report['fromSheet'] += count($vals);
            }
            foreach ($edited as $lid => $heads) {
                $heads = array_values(array_unique($heads));
                crm_add_activity($pdo, $lid, 'Note', 'Updated from the Google Sheet: ' . implode(', ', $heads));
                crm_touch($pdo, $lid);
            }
            foreach ($clashes as $lid => $list) {
                $report['clash'] += count($list);
                crm_add_activity($pdo, $lid, 'Note', "Changed in both the sheet and Anima since the last sync; the sheet's value was kept (Anima's is here):\n- " . implode("\n- ", $list));
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    } else {
        foreach ($applyLead as $s) $report['fromSheet'] += count($s);
        foreach ($applyContact as $s) $report['fromSheet'] += count($s);
        foreach ($applyRow as $s) $report['fromSheet'] += count($s);
    }

    // ---- rows typed into the sheet: new leads and contacts in Anima -----------------------
    foreach ($unkeyed as $r => $row) {
        $company = $get($row, 'Company Name');
        $name = $rowName($row);
        $email = $get($row, 'Email');
        $lid = $promote[$r] ?? null;
        if (($company === '' && !$lid) || $keyCol === null) { $report['skipped']++; continue; }
        if ($dry) { $report['added']++; continue; }
        if ($name === '' && $email === '') {
            // A company and nobody yet: a Prospect with no contacts.
            $lid = crm_sheet_add_company($pdo, $cols, $row, $company);
            if (isset($rowsByLead[$lid]) || isset($lrows[$lid]) || isset($newSnap[-$lid])) { $report['twice']++; continue; }
            $lrows[$lid] = $r;
            $writes[] = [$r, $keyCol, 'L' . $lid];
            $report['added']++;
            foreach ($cols as $c) if (($c['lvl'] === 'lead' || $c['lvl'] === 'row') && empty($c['out'])) $newSnap[-$lid][$c['h']] = crm_sheet_norm($c['t'], $cell($row, $c['i']));
            continue;
        }
        $cid = crm_sheet_add_row($pdo, $cols, $row, $company, $name, $email, $lid);
        // Already on a row of its own: this one is a copy; left without an id.
        if (isset($rows[$cid]) || isset($newSnap[$cid])) { $report['twice']++; continue; }
        $writes[] = [$r, $keyCol, (string)$cid];
        $report['added']++;
        // What the row says is now what both sides agree on.
        foreach ($cols as $c) if ($c['src'] !== 'key' && empty($c['out'])) $newSnap[$cid][$c['h']] = crm_sheet_norm($c['t'], $cell($row, $c['i']));
    }

    // ---- contacts only Anima has: add a row, unless the sheet deleted it ------------------------
    $append = [];
    foreach ($contacts as $cid => $c) {
        if (isset($rows[$cid]) || isset($newSnap[$cid])) continue;
        if (isset($snap[$cid])) {
            if (!$snap[$cid]['gone']) { $report['goneSheet']++; if (!$dry) $pdo->prepare('UPDATE crm_sheet_rows SET gone = 1 WHERE contact_id = ?')->execute([$cid]); }
            continue;
        }
        if ($keyCol === null) continue;
        $lid = (int)$c['lead_id'];
        // The company's row with nobody on it: this person goes on that row.
        if (isset($lrows[$lid])) {
            $r = $lrows[$lid];
            unset($lrows[$lid]);
            $moved = [];
            foreach ($cols as $col) {
                $v = crm_sheet_norm($col['t'], crm_sheet_anima($col, $leads[$lid], $lfs[$lid] ?? [], $c, $cfs[$cid] ?? [], $rfs[$cid] ?? []));
                // The row's own columns stay on the row: they become this person's.
                if ($col['lvl'] === 'row' && isset($newSnap[-$lid][$col['h']])) { $v = $newSnap[-$lid][$col['h']]; $moved[$col['f']] = $v; }
                if ($col['lvl'] === 'contact' || $col['src'] === 'key') {
                    if ($cell($values[$r] ?? [], $col['i']) !== $v) $writes[] = [$r, $col['i'], $v];
                }
                // Company columns: what this sync settled for the company row.
                if ($col['lvl'] === 'lead' && isset($newSnap[-$lid][$col['h']])) $v = $newSnap[-$lid][$col['h']];
                if (empty($col['out']) && $col['src'] !== 'key') $newSnap[$cid][$col['h']] = $v;
            }
            if ($moved && !$dry) crm_rows_put($pdo, $cid, $moved);
            continue;
        }
        $line = array_fill(0, $width, '');
        foreach ($cols as $col) {
            $v = crm_sheet_norm($col['t'], crm_sheet_anima($col, $leads[$lid], $lfs[$lid] ?? [], $c, $cfs[$cid] ?? [], $rfs[$cid] ?? []));
            $line[$col['i']] = $v;
            if (empty($col['out']) && $col['src'] !== 'key') $newSnap[$cid][$col['h']] = $v;
        }
        // Keep the columns the sync does not know as blanks, so the row lines up.
        foreach ($header as $i => $h) if (!isset($line[$i])) $line[$i] = '';
        ksort($line);
        $append[] = $line;
    }
    // Companies with nobody on them yet, which only Anima has: a company row.
    foreach ($leads as $lid => $l) {
        // (A company row someone typed a person into this time has a contact now.)
        if ($keyCol === null || isset($rowsByLead[$lid]) || isset($lrows[$lid]) || isset($newSnap[-$lid]) || in_array($lid, $promote, true)) continue;
        $has = false;
        foreach ($contacts as $c) if ((int)$c['lead_id'] === $lid) { $has = true; break; }
        if ($has) continue;
        if (isset($snap[-$lid])) {
            if (!$snap[-$lid]['gone']) { $report['goneSheet']++; if (!$dry) $pdo->prepare('UPDATE crm_sheet_rows SET gone = 1 WHERE contact_id = ?')->execute([-$lid]); }
            continue;
        }
        $line = array_fill(0, $width, '');
        foreach ($cols as $col) {
            if ($col['lvl'] === 'contact') continue;
            $v = crm_sheet_norm($col['t'], crm_sheet_anima($col, $l, $lfs[$lid] ?? [], [], [], $rfs[-$lid] ?? []));
            $line[$col['i']] = $v;
            if (empty($col['out']) && $col['src'] !== 'key') $newSnap[-$lid][$col['h']] = $v;
        }
        ksort($line);
        $append[] = $line;
    }
    $report['appended'] = count($append);
    $report['toSheet'] = count(array_filter($writes, fn($w) => $w[1] !== $keyCol));

    // ---- write the sheet --------------------------------------------------------------------
    if (!$dry) {
        $need = $width - $gridCols;
        if ($need > 0) {
            gsheet_batch_update($sheetId, [['appendDimension' => ['sheetId' => (int)$tab['sheetId'], 'dimension' => 'COLUMNS', 'length' => $need]]]);
        }
        $data = [];
        foreach ($newHeads as $i => $h) $data[] = ['range' => gsheet_range($title, crm_sheet_letter($i) . '1'), 'values' => [[$h]]];
        foreach ($writes as [$r, $i, $v]) $data[] = ['range' => gsheet_range($title, crm_sheet_letter($i) . ($r + 1)), 'values' => [[$v]]];
        foreach (array_chunk($data, 500) as $chunk) {
            gsheet_call('POST', rawurlencode($sheetId) . '/values:batchUpdate', ['valueInputOption' => 'RAW', 'data' => $chunk]);
        }
        if ($append) {
            gsheet_call('POST', rawurlencode($sheetId) . '/values/' . rawurlencode(gsheet_range($title, 'A1')) . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS',
                ['values' => $append]);
        }
        $up = $pdo->prepare('INSERT INTO crm_sheet_rows (contact_id, vals, gone, synced_at) VALUES (?, ?, 0, ?) ON DUPLICATE KEY UPDATE vals = VALUES(vals), gone = 0, synced_at = VALUES(synced_at)');
        foreach ($newSnap as $cid => $v) $up->execute([$cid, json_encode($v, JSON_UNESCAPED_UNICODE), crm_now()]);
    }

    $parts = [];
    if ($report['fromSheet']) $parts[] = "{$report['fromSheet']} change" . ($report['fromSheet'] === 1 ? '' : 's') . ' from the sheet';
    if ($report['toSheet']) $parts[] = "{$report['toSheet']} cell" . ($report['toSheet'] === 1 ? '' : 's') . ' updated in the sheet';
    if ($report['added']) $parts[] = "{$report['added']} new from the sheet";
    if ($report['appended']) $parts[] = "{$report['appended']} row" . ($report['appended'] === 1 ? '' : 's') . ' added to the sheet';
    $lines = [];
    if ($report['clash']) $lines[] = "{$report['clash']} cell(s) were changed on both sides; the sheet's value was kept and Anima's is in each lead's activity.";
    if ($report['goneSheet']) $lines[] = "{$report['goneSheet']} contact(s) were deleted from the sheet. They stay in Commercial; delete them there if they should go.";
    if ($report['goneAnima']) $lines[] = "{$report['goneAnima']} row(s) belong to contacts deleted in Commercial. Their rows were left in the sheet.";
    if ($report['twice']) $lines[] = "{$report['twice']} row(s) repeat another row's Anima ID (a copied row?) and were skipped.";
    if ($report['skipped']) $lines[] = "{$report['skipped']} row(s) were skipped: a new row needs a company name; the Anima ID column must hold only what Anima wrote there.";
    $status = ($dry ? 'Dry run: ' : 'Synced: ') . ($parts ? implode(', ', $parts) : 'nothing to change') . '.';
    return ['ok' => true, 'status' => $status, 'lines' => $lines, 'report' => $report];
}

/** The sheet's values into one lead (and one of its contacts). $sets: heading => [column, value]. */
function crm_sheet_apply(PDO $pdo, int $leadId, ?int $contactId, array $sets): void {
    $leadCols = []; $lf = []; $c = []; $cf = []; $rf = []; $name = null;
    foreach ($sets as [$col, $v]) {
        switch ($col['src']) {
            case 'lead':
                if ($col['f'] === 'company' && trim($v) === '') break;   // a lead keeps a name
                $leadCols[$col['f']] = crm_str($v, 255);
                break;
            case 'lf': $lf[$col['f']] = $v; break;
            case 'c': $c[$col['f']] = crm_str($v, $col['f'] === 'phone' ? 80 : 255); break;
            case 'cf': $cf[$col['f']] = $v; break;
            case 'rf': $rf[$col['f']] = $v; break;
            case 'name': $name = $name ?? []; $name[$col['f']] = $v; break;
            case 'stage':
                foreach (CRM_STAGES as $k => $s) {
                    if (strcasecmp($s['label'], trim($v)) === 0 || strcasecmp($k, trim($v)) === 0) {
                        crm_set_stage($pdo, crm_lead($pdo, $leadId), $k);
                    }
                }
                break;
        }
    }
    if ($leadCols) {
        $sql = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($leadCols)));
        $pdo->prepare("UPDATE crm_leads SET {$sql}, updated_at = ? WHERE id = ?")->execute(array_merge(array_values($leadCols), [crm_now(), $leadId]));
    }
    if ($lf) crm_facts_put_lead($pdo, $leadId, $lf);
    if ($contactId) {
        if ($name !== null) {
            $q = $pdo->prepare('SELECT name FROM crm_contacts WHERE id = ?');
            $q->execute([$contactId]);
            $parts = preg_split('/\s+/', trim((string)$q->fetchColumn()), 2);
            $full = isset($name['full']) ? trim($name['full'])
                : trim(($name['first'] ?? ($parts[0] ?? '')) . ' ' . ($name['last'] ?? ($parts[1] ?? '')));
            if ($full !== '') $c['name'] = crm_str($full, 255);
        }
        if ($c) {
            $sql = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($c)));
            $pdo->prepare("UPDATE crm_contacts SET {$sql} WHERE id = ?")->execute(array_merge(array_values($c), [$contactId]));
        }
        if ($cf) crm_facts_put_contact($pdo, $contactId, $cf);
        if ($rf) crm_rows_put($pdo, $contactId, $rf);
    } elseif ($rf) {
        crm_rows_put($pdo, -$leadId, $rf);   // a company row with nobody on it
    }
}

/** The lead called $company (any case), or a new Prospect by that name. Inside the caller's transaction. */
function crm_sheet_lead_for(PDO $pdo, string $company): int {
    $find = $pdo->prepare('SELECT id FROM crm_leads WHERE LOWER(TRIM(company)) = ? ORDER BY updated_at DESC, id DESC LIMIT 1');
    $find->execute([mb_strtolower(trim($company))]);
    if ($id = (int)$find->fetchColumn()) return $id;
    $now = crm_now();
    $pdo->prepare("INSERT INTO crm_leads (company, website, stage, source, tags, created_at, updated_at) VALUES (?, '', 'contacted', 'Google Sheet', '[]', ?, ?)")
        ->execute([crm_str($company, 255), $now, $now]);
    $id = (int)$pdo->lastInsertId();
    crm_add_activity($pdo, $id, 'Stage', 'Added from the Google Sheet as Contacted', null, $now);
    return $id;
}

/** A company row typed into the sheet, nobody on it: its lead (found by name, or new in Prospects), with the row's company columns. */
function crm_sheet_add_company(PDO $pdo, array $cols, array $row, string $company): int {
    $pdo->beginTransaction();
    try {
        $leadId = crm_sheet_lead_for($pdo, $company);
        $sets = [];
        foreach ($cols as $c) {
            if ($c['lvl'] === 'contact' || $c['src'] === 'key' || !empty($c['out']) || ($c['src'] === 'lead' && $c['f'] === 'company')) continue;
            $v = trim((string)($row[$c['i']] ?? ''));
            if ($v !== '' && crm_sheet_takes($c, $v)) $sets[$c['h']] = [$c, $v];
        }
        crm_sheet_apply($pdo, $leadId, null, $sets);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return $leadId;
}

/** A row typed into the sheet: its company (found by name, or new in Prospects) and its contact. Returns the contact id. */
function crm_sheet_add_row(PDO $pdo, array $cols, array $row, string $company, string $name, string $email, ?int $leadId = null): int {
    $cell = fn(int $i) => trim((string)($row[$i] ?? ''));
    $pdo->beginTransaction();
    try {
        $leadId = $leadId ?: crm_sheet_lead_for($pdo, $company);
        // The same person already on the lead (same email, or same name without one) is linked, not added twice.
        $key = crm_contact_key(['email' => $email, 'name' => $name]);
        $have = $pdo->prepare('SELECT id, name, email FROM crm_contacts WHERE lead_id = ?');
        $have->execute([$leadId]);
        $cid = 0;
        foreach ($have->fetchAll() as $h) if (crm_contact_key($h) === $key) { $cid = (int)$h['id']; break; }
        if (!$cid) {
            $pos = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM crm_contacts WHERE lead_id = ?');
            $pos->execute([$leadId]);
            $pdo->prepare("INSERT INTO crm_contacts (lead_id, position, name, email, channel, contacted_at, created_at) VALUES (?, ?, ?, ?, 'Email', ?, ?)")
                ->execute([$leadId, (int)$pos->fetchColumn(), crm_str($name, 255), crm_str($email, 255), date('Y-m-d'), crm_now()]);
            $cid = (int)$pdo->lastInsertId();
            crm_add_activity($pdo, $leadId, 'Note', 'Added ' . ($name ?: $email) . ' from the Google Sheet', $cid);
        }
        $sets = [];
        foreach ($cols as $c) {
            if ($c['src'] === 'key' || !empty($c['out']) || ($c['src'] === 'lead' && $c['f'] === 'company')) continue;
            $v = $cell($c['i']);
            if ($v !== '') $sets[$c['h']] = [$c, $v];
        }
        crm_sheet_apply($pdo, $leadId, $cid, $sets);
        crm_touch($pdo, $leadId);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return $cid;
}
