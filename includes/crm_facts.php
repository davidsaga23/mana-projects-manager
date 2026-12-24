<?php
/**
 * COMMERCIAL: what we know about a lead and its people beyond the CRM's own
 * fields (migration 118). Company facts and people details from Apollo, and
 * Claude's grade.
 *
 * David, 2026-12-22: leads come from Apollo ("create a list or filters, export
 * and get a CSV"), land in Prospects, live in a Google Sheet that is the source
 * of truth, and get graded by Claude and filled in from Apollo. Every one of
 * those paths writes through the two functions here, crm_facts_put_lead() and
 * crm_facts_put_contact(), so a value is cleaned the same way whether it came
 * from a CSV, the sheet, Apollo or Claude.
 *
 * ⚠ SIDE TABLES (crm_lead_facts, crm_contact_facts), not columns on the CRM's
 * own tables. A lead without a row simply has no facts yet, and the screens
 * that never knew about facts keep working unchanged. See migration 118.
 *
 * ⚠ SALES, NEVER COST, as all of Commercial (includes/crm.php). Revenue and
 * funding here are the PROSPECT's, as Apollo estimates them; nothing joins them
 * to a show's money.
 */

require_once __DIR__ . '/crm.php';

/**
 * The fields, their column type and size. 's:N' text of up to N characters,
 * 't' long text, 'i' whole number (blank = unknown), 'd' a date.
 */
const CRM_LEAD_FACTS = [
    'apollo_account_id' => 's:40', 'linkedin_url' => 's:255', 'employees' => 'i', 'industry' => 's:120',
    'annual_revenue' => 'i', 'total_funding' => 'i', 'latest_funding' => 's:60', 'latest_funding_amount' => 'i',
    'last_raised_at' => 'd', 'city' => 's:120', 'country' => 's:80', 'keywords' => 't', 'parent_company' => 's:255',
    'intent_topic' => 's:160', 'intent_score' => 's:20',
];
const CRM_CONTACT_FACTS = [
    'apollo_person_id' => 's:40', 'linkedin_url' => 's:255', 'seniority' => 's:60', 'department' => 's:160',
    'email_status' => 's:30', 'direct_phone' => 's:80', 'mobile_phone' => 's:80', 'corporate_phone' => 's:80',
    'city' => 's:120', 'country' => 's:80',
];
const CRM_GRADES = ['A' => 'Approach now', 'B' => 'Worth a try', 'C' => 'Long shot', 'D' => 'Not a fit'];

/**
 * The leads sheet's own per-person columns (migration 120), one row per sheet
 * row: the contact's id, or minus the lead's id for a company row with nobody
 * on it. David and Tim, 2026-12-23: Priority, Outreach status, Contacted
 * through, the two dates, Other Notes and Contacted by belong to each person,
 * shown and editable in Prospects. Dates stay as the sheet writes them.
 * key => [column, type, browser name].
 */
const CRM_ROW_FIELDS = [
    'priority' => ['priority', 's:60', 'priority'],
    'outreach_status' => ['outreach_status', 's:120', 'status'],
    'contacted_through' => ['contacted_through', 's:120', 'through'],
    'first_lead' => ['first_lead', 's:40', 'firstLead'],
    'last_contacted' => ['last_contacted', 's:40', 'lastContacted'],
    'notes' => ['notes', 't', 'notes'],
    'contacted_by' => ['contacted_by', 's:120', 'contactedBy'],
];

/** Has migration 120 run? Never throws. */
function crm_rows_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $pdo->query('SELECT 1 FROM crm_row_fields LIMIT 1'); return $ok = true; }
    catch (Throwable $e) { return $ok = false; }
}

/** Every row's fields: row id => column => value (database names). Empty before migration 120. */
function crm_rows_all(PDO $pdo): array {
    if (!crm_rows_available($pdo)) return [];
    $out = [];
    foreach ($pdo->query('SELECT * FROM crm_row_fields')->fetchAll() as $r) $out[(int)$r['row_id']] = $r;
    return $out;
}

/** The same, in the browser's names. */
function crm_rows_load(PDO $pdo): array {
    $out = [];
    foreach (crm_rows_all($pdo) as $id => $r) {
        $o = [];
        foreach (CRM_ROW_FIELDS as $col => [, , $js]) $o[$js] = (string)($r[$col] ?? '');
        $out[$id] = $o;
    }
    return $out;
}

/** Write some of one row's fields ($vals: column => value). Returns the columns that changed. */
function crm_rows_put(PDO $pdo, int $rowId, array $vals): array {
    if (!crm_rows_available($pdo) || $rowId === 0) return [];
    $q = $pdo->prepare('SELECT * FROM crm_row_fields WHERE row_id = ?');
    $q->execute([$rowId]);
    $have = $q->fetch() ?: null;
    $set = [];
    foreach (CRM_ROW_FIELDS as $col => [, $type]) {
        if (!array_key_exists($col, $vals)) continue;
        $new = $type === 't' ? crm_text($vals[$col], 20000) : crm_str($vals[$col], (int)substr($type, 2));
        if ((string)($have[$col] ?? '') === $new) continue;
        $set[$col] = $new;
    }
    if (!$set) return [];
    $now = crm_now();
    if ($have) {
        $sql = implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($set)));
        $pdo->prepare("UPDATE crm_row_fields SET {$sql}, updated_at = ? WHERE row_id = ?")->execute(array_merge(array_values($set), [$now, $rowId]));
    } else {
        $cols = array_keys($set);
        $pdo->prepare('INSERT INTO crm_row_fields (row_id, ' . implode(', ', $cols) . ', updated_at) VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?)')
            ->execute(array_merge([$rowId], array_values($set), [$now]));
    }
    return array_keys($set);
}

/** Have the tables arrived (migration 118)? Never throws. */
function crm_facts_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        foreach (['crm_lead_facts', 'crm_contact_facts', 'crm_jobs', 'crm_sheet_rows'] as $t) {
            $pdo->query("SELECT 1 FROM {$t} LIMIT 1");
        }
        return $ok = true;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

/**
 * A phone as Apollo exports it. Its CSV writes "'+1 323-951-4000" (the
 * apostrophe keeps a spreadsheet from turning the number into a sum), and
 * that apostrophe must not travel into Anima or back into the sheet.
 */
function crm_clean_phone($v): string {
    return crm_str(ltrim(trim((string)($v ?? '')), "'"), 80);
}

/** A whole number from "450", "209500000", "1,200", "$120M" or "", or null. */
function crm_fact_int($v): ?int {
    $s = strtolower(trim((string)($v ?? '')));
    if ($s === '') return null;
    if (!preg_match('/(-?[\d.,]+)\s*([kmb])?/', $s, $m)) return null;
    $n = (float)str_replace(',', '', $m[1]);
    $n *= ['k' => 1e3, 'm' => 1e6, 'b' => 1e9][$m[2] ?? ''] ?? 1;
    return $n >= 0 && $n < 9.2e18 ? (int)round($n) : null;
}

/** One value cleaned for its column. */
function crm_fact_clean(string $type, $v) {
    if ($type === 'i') return crm_fact_int($v);
    if ($type === 'd') return crm_date($v);
    if ($type === 't') return crm_text($v, 20000);
    $max = (int)substr($type, 2);
    // The three phones are the 80-character columns (with country, which a
    // leading-apostrophe trim cannot hurt).
    if ($max === 80) return crm_clean_phone($v);
    return crm_str($v, $max);
}

/**
 * Write facts for one lead or contact. $vals is column => raw value; columns
 * not in the list are ignored. With $onlyBlank, a value already saved is kept
 * (a re-imported Apollo file fills gaps; it does not undo someone's edit).
 * Returns the columns that changed.
 */
function crm_facts_put(PDO $pdo, string $table, string $key, int $id, array $spec, array $vals, bool $onlyBlank = false): array {
    $q = $pdo->prepare("SELECT * FROM {$table} WHERE {$key} = ?");
    $q->execute([$id]);
    $have = $q->fetch() ?: null;
    $set = [];
    foreach ($spec as $col => $type) {
        if (!array_key_exists($col, $vals)) continue;
        $new = crm_fact_clean($type, $vals[$col]);
        $old = $have[$col] ?? null;
        $blankOld = $old === null || $old === '';
        if ($onlyBlank && !$blankOld) continue;
        if ($onlyBlank && ($new === null || $new === '')) continue;
        if ((string)($old ?? '') === (string)($new ?? '')) continue;
        $set[$col] = $new;
    }
    if (!$set) return [];
    $now = crm_now();
    if ($have) {
        $sql = implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($set)));
        $pdo->prepare("UPDATE {$table} SET {$sql}, updated_at = ? WHERE {$key} = ?")
            ->execute(array_merge(array_values($set), [$now, $id]));
    } else {
        $cols = array_keys($set);
        $pdo->prepare("INSERT INTO {$table} ({$key}, " . implode(', ', $cols) . ', updated_at) VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?)')
            ->execute(array_merge([$id], array_values($set), [$now]));
    }
    return array_keys($set);
}

function crm_facts_put_lead(PDO $pdo, int $leadId, array $vals, bool $onlyBlank = false): array {
    return crm_facts_put($pdo, 'crm_lead_facts', 'lead_id', $leadId, CRM_LEAD_FACTS, $vals, $onlyBlank);
}

function crm_facts_put_contact(PDO $pdo, int $contactId, array $vals, bool $onlyBlank = false): array {
    return crm_facts_put($pdo, 'crm_contact_facts', 'contact_id', $contactId, CRM_CONTACT_FACTS, $vals, $onlyBlank);
}

/** Columns outside the CRM_*_FACTS lists (grade, job check), set by their own code. */
function crm_facts_set_raw(PDO $pdo, string $table, string $key, int $id, array $set): void {
    $q = $pdo->prepare("SELECT 1 FROM {$table} WHERE {$key} = ?");
    $q->execute([$id]);
    $now = crm_now();
    if ($q->fetchColumn()) {
        $sql = implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($set)));
        $pdo->prepare("UPDATE {$table} SET {$sql}, updated_at = ? WHERE {$key} = ?")->execute(array_merge(array_values($set), [$now, $id]));
    } else {
        $cols = array_keys($set);
        $pdo->prepare("INSERT INTO {$table} ({$key}, " . implode(', ', $cols) . ', updated_at) VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?)')
            ->execute(array_merge([$id], array_values($set), [$now]));
    }
}

/** The grade letter, or null. */
function crm_grade($v): ?string {
    $g = strtoupper(trim((string)$v));
    return isset(CRM_GRADES[$g]) ? $g : null;
}

/**
 * Every lead's and contact's facts, keyed by id, in the browser's shape. Read
 * once per load; empty arrays before migration 118.
 */
function crm_facts_load(PDO $pdo): array {
    if (!crm_facts_available($pdo)) return ['leads' => [], 'contacts' => []];
    $leads = [];
    foreach ($pdo->query('SELECT * FROM crm_lead_facts')->fetchAll() as $f) {
        $detail = json_decode((string)($f['grade_detail'] ?? ''), true);
        $leads[(int)$f['lead_id']] = [
            'apolloId' => (string)$f['apollo_account_id'], 'linkedin' => (string)$f['linkedin_url'],
            'employees' => $f['employees'] === null ? null : (int)$f['employees'], 'industry' => (string)$f['industry'],
            'revenue' => $f['annual_revenue'] === null ? null : (int)$f['annual_revenue'],
            'funding' => $f['total_funding'] === null ? null : (int)$f['total_funding'],
            'latestFunding' => (string)$f['latest_funding'],
            'latestFundingAmount' => $f['latest_funding_amount'] === null ? null : (int)$f['latest_funding_amount'],
            'lastRaisedAt' => (string)($f['last_raised_at'] ?? ''), 'city' => (string)$f['city'], 'country' => (string)$f['country'],
            'keywords' => (string)($f['keywords'] ?? ''), 'parent' => (string)$f['parent_company'],
            'intentTopic' => (string)$f['intent_topic'], 'intentScore' => (string)$f['intent_score'],
            'grade' => crm_grade($f['grade']), 'gradeScore' => $f['grade_score'] === null ? null : (int)$f['grade_score'],
            'gradeSummary' => (string)($f['grade_summary'] ?? ''), 'gradeDetail' => is_array($detail) ? $detail : null,
            'gradedAt' => crm_iso($f['graded_at']),
        ];
    }
    $contacts = [];
    foreach ($pdo->query('SELECT * FROM crm_contact_facts')->fetchAll() as $f) {
        $contacts[(int)$f['contact_id']] = [
            'apolloId' => (string)$f['apollo_person_id'], 'linkedin' => (string)$f['linkedin_url'],
            'seniority' => (string)$f['seniority'], 'department' => (string)$f['department'],
            'emailStatus' => (string)$f['email_status'], 'directPhone' => (string)$f['direct_phone'],
            'mobilePhone' => (string)$f['mobile_phone'], 'corporatePhone' => (string)$f['corporate_phone'],
            'city' => (string)$f['city'], 'country' => (string)$f['country'],
            'jobStatus' => (string)$f['job_status'], 'jobCompany' => (string)$f['job_company'],
            'jobTitle' => (string)$f['job_title'], 'jobCheckedAt' => crm_iso($f['job_checked_at']),
            'enrichedAt' => crm_iso($f['enriched_at']),
        ];
    }
    return ['leads' => $leads, 'contacts' => $contacts];
}

/**
 * Posted facts from the import (the browser's camelCase names) to columns.
 * Only what an Apollo CSV can carry; the grade and job check are never posted.
 */
function crm_facts_from_post(array $in, string $level): array {
    $map = $level === 'lead'
        ? ['apolloId' => 'apollo_account_id', 'linkedin' => 'linkedin_url', 'employees' => 'employees', 'industry' => 'industry',
           'revenue' => 'annual_revenue', 'funding' => 'total_funding', 'latestFunding' => 'latest_funding',
           'latestFundingAmount' => 'latest_funding_amount', 'lastRaisedAt' => 'last_raised_at', 'city' => 'city',
           'country' => 'country', 'keywords' => 'keywords', 'parent' => 'parent_company',
           'intentTopic' => 'intent_topic', 'intentScore' => 'intent_score']
        : ['apolloId' => 'apollo_person_id', 'linkedin' => 'linkedin_url', 'seniority' => 'seniority',
           'department' => 'department', 'emailStatus' => 'email_status', 'directPhone' => 'direct_phone',
           'mobilePhone' => 'mobile_phone', 'corporatePhone' => 'corporate_phone', 'city' => 'city', 'country' => 'country'];
    $out = [];
    foreach ($map as $k => $col) {
        if (array_key_exists($k, $in) && trim((string)$in[$k]) !== '') $out[$col] = $in[$k];
    }
    return $out;
}

/**
 * One person's detail, saved from Prospects (David and Tim, 2026-12-23: "each
 * lead needs to have their own entries and these should be editable so that if
 * I change or add an email by hand in anima, it should write that down in the
 * spreadsheet too"). The sheet sync then writes the change to the person's row.
 * $contactId 0 with $leadId: a company row with nobody on it (row fields only).
 * A blank field clears it. Returns a sentence for the screen.
 */
function crm_person_save(PDO $pdo, int $contactId, int $leadId, array $in): string {
    if ($contactId > 0) {
        $q = $pdo->prepare('SELECT * FROM crm_contacts WHERE id = ?');
        $q->execute([$contactId]);
        $c = $q->fetch();
        if (!$c) throw new RuntimeException('That person is no longer in Commercial.');
        $leadId = (int)$c['lead_id'];
    } else {
        $q = $pdo->prepare('SELECT id FROM crm_leads WHERE id = ?');
        $q->execute([$leadId]);
        if (!$q->fetchColumn()) throw new RuntimeException('That company is no longer in Commercial.');
        $c = null;
    }
    $changed = [];
    $pdo->beginTransaction();
    try {
        if ($c) {
            $p = (array)($in['contact'] ?? []);
            $set = [];
            foreach (['name' => 255, 'title' => 255, 'email' => 255, 'phone' => 80] as $k => $max) {
                if (!array_key_exists($k, $p)) continue;
                $v = $k === 'phone' ? crm_clean_phone($p[$k]) : crm_str($p[$k], $max);
                if ($k === 'email') $v = strtolower($v);
                if ($k === 'email' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("“{$v}” doesn’t look like an email address.");
                if ($v !== (string)$c[$k]) { $set[$k] = $v; $changed[] = $k; }
            }
            if (isset($set['name']) && $set['name'] === '' && ($set['email'] ?? $c['email']) === '') throw new RuntimeException('A person needs a name or an email.');
            if ($set) {
                $sql = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($set)));
                $pdo->prepare("UPDATE crm_contacts SET {$sql} WHERE id = ?")->execute(array_merge(array_values($set), [$contactId]));
            }
            $f = (array)($in['facts'] ?? []);
            $map = ['linkedin' => 'linkedin_url', 'emailStatus' => 'email_status', 'country' => 'country', 'city' => 'city',
                    'mobilePhone' => 'mobile_phone', 'directPhone' => 'direct_phone', 'corporatePhone' => 'corporate_phone'];
            $vals = [];
            foreach ($map as $k => $col) if (array_key_exists($k, $f)) $vals[$col] = (string)$f[$k];
            if ($vals) $changed = array_merge($changed, crm_facts_put_contact($pdo, $contactId, $vals));
        }
        $r = (array)($in['row'] ?? []);
        $vals = [];
        foreach (CRM_ROW_FIELDS as $col => [, , $js]) if (array_key_exists($js, $r)) $vals[$col] = (string)$r[$js];
        if ($vals) {
            if (!crm_rows_available($pdo)) throw new RuntimeException('Priority, status, dates and notes need database update 120. An administrator can apply it from Migrations.');
            // A new "Contacted through" means they were contacted today: Date
            // last contacted follows, in the sheet's own format (David,
            // 2026-12-24), unless the same save sets that date itself.
            if (array_key_exists('contacted_through', $vals)) {
                $hq = $pdo->prepare('SELECT contacted_through, last_contacted FROM crm_row_fields WHERE row_id = ?');
                $hq->execute([$contactId > 0 ? $contactId : -$leadId]);
                $was = $hq->fetch() ?: ['contacted_through' => '', 'last_contacted' => ''];
                $throughChanged = trim($vals['contacted_through']) !== '' && trim($vals['contacted_through']) !== trim((string)$was['contacted_through']);
                $dateTyped = array_key_exists('last_contacted', $vals) && trim($vals['last_contacted']) !== trim((string)$was['last_contacted']);
                if ($throughChanged && !$dateTyped) $vals['last_contacted'] = date('n/j/Y');
            }
            $changed = array_merge($changed, crm_rows_put($pdo, $contactId > 0 ? $contactId : -$leadId, $vals));
        }
        if ($changed) {
            $who = $c ? ($c['name'] ?: $c['email']) : 'the company row';
            $labels = ['name' => 'name', 'title' => 'position', 'email' => 'email', 'phone' => 'phone', 'linkedin_url' => 'LinkedIn',
                       'email_status' => 'email status', 'country' => 'country', 'city' => 'city', 'mobile_phone' => 'mobile',
                       'direct_phone' => 'direct phone', 'corporate_phone' => 'office phone', 'priority' => 'priority',
                       'outreach_status' => 'outreach status', 'contacted_through' => 'contacted through', 'first_lead' => 'date of first lead',
                       'last_contacted' => 'date last contacted', 'notes' => 'notes', 'contacted_by' => 'contacted by'];
            crm_add_activity($pdo, $leadId, 'Note', "Edited {$who}: " . implode(', ', array_unique(array_map(fn($k) => $labels[$k] ?? $k, $changed))), $c ? $contactId : null);
            crm_touch($pdo, $leadId);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return $changed ? 'Saved' : 'Nothing changed';
}
