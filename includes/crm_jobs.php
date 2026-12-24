<?php
// COMMERCIAL: the background queue for slow work on leads (migration 118).
//
//   grade     Claude researches the company and grades it (crm_research.php)
//   enrich    Apollo fills a contact's blank email, phones, LinkedIn, title
//   jobcheck  Apollo says where a contact works now; "moved" if not at the lead
//
// David, 2026-12-21, on how the lead tool should be built: Anima "will keep
// growing and growing so I don't things to get too slow or frozen as it has
// happened before". So the Commercial screen only QUEUES work here, which takes
// a moment, and cron_crm.php works through the queue every couple of minutes,
// outside any page. A minute of Claude searching, or an Apollo that answers
// slowly, never holds a page open and never makes anyone else wait.
//
// ⚠ ONE WORKER AT A TIME. A MySQL named lock (GET_LOCK) means a run that is
// still going when cron starts the next one makes the new one step aside.
// A job left 'running' by a run that died (a server restart) goes back to the
// queue after 15 minutes, at most three tries in all.
//
// ⚠ MONTHLY CAPS, so a big selection cannot run up a bill: config.php's
// 'crm_ai_monthly_usd' (Claude, default $40) and 'apollo_monthly_credits'
// (default 300). At the cap, jobs wait in the queue for next month, or for
// someone to raise the cap; the screen says so.

require_once __DIR__ . '/crm_facts.php';
require_once __DIR__ . '/crm_research.php';
require_once __DIR__ . '/apollo.php';

const CRM_JOB_KINDS = ['grade' => 'Grade with Claude', 'enrich' => 'Fill from Apollo', 'jobcheck' => 'Job check'];
const CRM_JOB_TRIES = 3;

function crm_ai_cap(): float {
    global $config;
    return (float)($config['crm_ai_monthly_usd'] ?? 40);
}
function crm_apollo_cap(): int {
    global $config;
    return (int)($config['apollo_monthly_credits'] ?? 300);
}

/** This calendar month's spend: ['usd' => Claude dollars, 'credits' => Apollo credits]. */
function crm_jobs_month(PDO $pdo): array {
    $q = $pdo->prepare('SELECT COALESCE(SUM(cost_usd), 0), COALESCE(SUM(credits), 0) FROM crm_jobs WHERE created_at >= ?');
    $q->execute([date('Y-m-01 00:00:00')]);
    [$usd, $cr] = $q->fetch(PDO::FETCH_NUM);
    // Plus what Find leads spent on Claude writing search filters (includes/crm_find.php).
    try {
        $f = $pdo->prepare('SELECT value FROM studio_settings WHERE name = ?');
        $f->execute(['crm_find_usd_' . date('Ym')]);
        $usd += (float)($f->fetchColumn() ?: 0);
        // …and the Apollo credits its company searches used (company keywords).
        $f->execute(['crm_find_credits_' . date('Ym')]);
        $cr += (int)($f->fetchColumn() ?: 0);
    } catch (Throwable $e) { /* before migration 112 there is nothing to add */ }
    return ['usd' => round((float)$usd, 2), 'credits' => (int)$cr];
}

/**
 * Queue work. Grade is per lead; enrich and job check are per contact, and a
 * lead given for them means all its contacts. Something already waiting in the
 * queue for the same thing is not queued twice. Returns how many were queued.
 */
function crm_jobs_queue(PDO $pdo, string $kind, array $leadIds, array $contactIds = [], bool $phones = false): int {
    if (!isset(CRM_JOB_KINDS[$kind])) throw new RuntimeException('That is not something the queue can do.');
    if ($kind === 'grade' && !crm_ai_configured()) throw new RuntimeException('Claude is not set up yet: config.php needs the Anthropic API key.');
    if ($kind !== 'grade' && !apollo_configured()) throw new RuntimeException('Apollo is not set up yet: config.php needs apollo_api_key.');
    $targets = [];   // [lead_id, contact_id|null]
    if ($kind === 'grade') {
        foreach ($leadIds as $l) $targets[] = [(int)$l, null];
    } else {
        $byLead = $pdo->prepare('SELECT id FROM crm_contacts WHERE lead_id = ? ORDER BY position, id');
        foreach ($leadIds as $l) {
            $byLead->execute([(int)$l]);
            foreach ($byLead->fetchAll(PDO::FETCH_COLUMN) as $c) $targets[(int)$c] = [(int)$l, (int)$c];
        }
        $one = $pdo->prepare('SELECT lead_id FROM crm_contacts WHERE id = ?');
        foreach ($contactIds as $c) {
            $one->execute([(int)$c]);
            if ($l = (int)$one->fetchColumn()) $targets[(int)$c] = [$l, (int)$c];
        }
    }
    $dup = $pdo->prepare("SELECT 1 FROM crm_jobs WHERE kind = ? AND lead_id = ? AND (contact_id <=> ?) AND status IN ('queued','running','waiting')");
    $okLead = $pdo->prepare('SELECT 1 FROM crm_leads WHERE id = ?');
    $ins = $pdo->prepare('INSERT INTO crm_jobs (kind, lead_id, contact_id, phones, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    $n = 0;
    foreach (array_slice(array_values($targets), 0, 500) as [$lead, $contact]) {
        $okLead->execute([$lead]);
        if (!$okLead->fetchColumn()) continue;
        $dup->execute([$kind, $lead, $contact]);
        if ($dup->fetchColumn()) continue;
        $ins->execute([$kind, $lead, $contact, $phones ? 1 : 0, crm_me(), crm_now()]);
        $n++;
    }
    return $n;
}

/** What the screen shows: what is in the queue, the month's spend, and recent failures. */
function crm_jobs_summary(PDO $pdo): array {
    $active = [];
    $q = $pdo->query("SELECT kind, lead_id, contact_id, status FROM crm_jobs WHERE status IN ('queued','running','waiting')");
    foreach ($q->fetchAll() as $j) {
        $active[] = ['kind' => $j['kind'], 'leadId' => (string)$j['lead_id'], 'contactId' => $j['contact_id'] ? (string)$j['contact_id'] : null, 'status' => $j['status']];
    }
    $oldest = $pdo->query("SELECT MIN(created_at) FROM crm_jobs WHERE status = 'queued'")->fetchColumn();
    $last = $pdo->query("SELECT MAX(finished_at) FROM crm_jobs")->fetchColumn();
    $fails = [];
    $q = $pdo->prepare("SELECT j.kind, j.note, j.finished_at, l.company FROM crm_jobs j JOIN crm_leads l ON l.id = j.lead_id WHERE j.status = 'failed' AND j.finished_at >= ? ORDER BY j.finished_at DESC LIMIT 5");
    $q->execute([date('Y-m-d H:i:s', time() - 86400)]);
    foreach ($q->fetchAll() as $f) $fails[] = ['kind' => $f['kind'], 'company' => $f['company'], 'note' => (string)$f['note'], 'at' => crm_iso($f['finished_at'])];
    $m = crm_jobs_month($pdo);
    return [
        'active' => $active,
        'oldestQueued' => crm_iso($oldest ?: null),
        'lastFinished' => crm_iso($last ?: null),
        'failures' => $fails,
        'month' => $m + ['usdCap' => crm_ai_cap(), 'creditsCap' => crm_apollo_cap()],
        'claude' => crm_ai_configured(),
        'apollo' => apollo_configured(),
    ];
}

/**
 * Work through the queue for up to $seconds (a job already started is allowed
 * to finish). Returns lines describing what happened, for the cron log.
 */
function crm_jobs_run(PDO $pdo, int $seconds = 100): array {
    $got = (int)$pdo->query("SELECT GET_LOCK('anima_crm_jobs', 0)")->fetchColumn();
    if ($got !== 1) return ['Another run is still working; this one stepped aside.'];
    $log = [];
    try {
        $start = time();
        // Left 'running' by a run that died: back in the queue, or given up on.
        $stale = date('Y-m-d H:i:s', time() - 900);
        $pdo->prepare("UPDATE crm_jobs SET status = IF(attempts >= ?, 'failed', 'queued'),
                         note = IF(attempts >= ?, 'Stopped part-way too many times.', note),
                         finished_at = IF(attempts >= ?, NOW(), NULL)
                       WHERE status = 'running' AND started_at < ?")
            ->execute([CRM_JOB_TRIES, CRM_JOB_TRIES, CRM_JOB_TRIES, $stale]);

        // Phones Apollo was still looking up.
        foreach ($pdo->query("SELECT * FROM crm_jobs WHERE status = 'waiting' ORDER BY id LIMIT 50")->fetchAll() as $j) {
            try { $log[] = crm_job_collect_phones($pdo, $j); }
            catch (Throwable $e) { $log[] = "Job {$j['id']}: " . $e->getMessage(); }
        }

        while (time() - $start < $seconds) {
            $m = crm_jobs_month($pdo);
            $kinds = [];
            if ($m['usd'] < crm_ai_cap()) $kinds[] = "'grade'";
            if ($m['credits'] < crm_apollo_cap()) { $kinds[] = "'enrich'"; $kinds[] = "'jobcheck'"; }
            if (!$kinds) { $log[] = 'Monthly caps reached; the rest waits.'; break; }
            $j = $pdo->query(sprintf("SELECT * FROM crm_jobs WHERE status = 'queued' AND kind IN (%s) ORDER BY id LIMIT 1", implode(',', $kinds)))->fetch();
            if (!$j) break;
            $claim = $pdo->prepare("UPDATE crm_jobs SET status = 'running', started_at = NOW(), attempts = attempts + 1 WHERE id = ? AND status = 'queued'");
            $claim->execute([(int)$j['id']]);
            if (!$claim->rowCount()) continue;
            $j['attempts'] = (int)$j['attempts'] + 1;
            try {
                [$status, $note, $cost, $credits, $ref] = crm_job_do($pdo, $j);
                $pdo->prepare('UPDATE crm_jobs SET status = ?, note = ?, cost_usd = cost_usd + ?, credits = credits + ?, ext_ref = ?, finished_at = IF(? = \'waiting\', NULL, NOW()) WHERE id = ?')
                    ->execute([$status, $note, $cost, $credits, $ref, $status, (int)$j['id']]);
                $log[] = "{$j['kind']} #{$j['id']}: {$note}";
            } catch (Throwable $e) {
                $again = $j['attempts'] < CRM_JOB_TRIES && !($e instanceof DomainException);
                $pdo->prepare('UPDATE crm_jobs SET status = ?, note = ?, finished_at = IF(? = \'failed\', NOW(), NULL) WHERE id = ?')
                    ->execute([$again ? 'queued' : 'failed', mb_substr($e->getMessage(), 0, 1000), $again ? 'queued' : 'failed', (int)$j['id']]);
                $log[] = "{$j['kind']} #{$j['id']} " . ($again ? 'will retry' : 'failed') . ': ' . $e->getMessage();
                if (str_contains($e->getMessage(), 'refused the key') || str_contains($e->getMessage(), 'Anthropic refused')) break;
            }
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('anima_crm_jobs')");
    }
    return $log;
}

/** One job. Returns [status, note, cost USD, Apollo credits, ext_ref]. DomainException = do not retry. */
function crm_job_do(PDO $pdo, array $j): array {
    $leadId = (int)$j['lead_id'];
    if ($j['kind'] === 'grade') {
        $r = crm_research_lead($pdo, $leadId);
        crm_research_save($pdo, $leadId, $r['grade']);
        return ['done', "Graded {$r['grade']['grade']} ({$r['grade']['score']}/100)", round($r['cost'], 4), 0, ''];
    }
    $cid = (int)$j['contact_id'];
    $q = $pdo->prepare('SELECT c.*, l.company, l.website FROM crm_contacts c JOIN crm_leads l ON l.id = c.lead_id WHERE c.id = ?');
    $q->execute([$cid]);
    $c = $q->fetch();
    if (!$c) throw new DomainException('That contact no longer exists.');
    $q = $pdo->prepare('SELECT * FROM crm_contact_facts WHERE contact_id = ?');
    $q->execute([$cid]);
    $cf = $q->fetch() ?: [];
    $q = $pdo->prepare('SELECT apollo_account_id FROM crm_lead_facts WHERE lead_id = ?');
    $q->execute([$leadId]);
    $accountId = (string)($q->fetchColumn() ?: '');

    $who = ['id' => $cf['apollo_person_id'] ?? ''];
    if ($who['id'] === '') {
        $host = strtolower((string)parse_url(crm_safe_url($c['website']), PHP_URL_HOST));
        $who += ['name' => $c['name'], 'organization_name' => $c['company'], 'domain' => preg_replace('/^www\./', '', $host), 'email' => $c['email']];
    }
    $phones = $j['kind'] === 'enrich' && (int)$j['phones'] === 1;
    $r = apollo_person($who, $phones);
    if (!$r['person']) {
        if ($j['kind'] === 'jobcheck') crm_facts_set_raw($pdo, 'crm_contact_facts', 'contact_id', $cid, ['job_status' => 'unknown', 'job_checked_at' => crm_now()]);
        return ['done', 'Apollo has no match for ' . ($c['name'] ?: $c['email']), 0, 0, ''];
    }
    $p = $r['person'];
    $said = crm_job_note_job($pdo, $c, $cid, $p, $accountId);
    if ($j['kind'] === 'jobcheck') return ['done', $said, 0, $r['credits'], ''];

    $filled = crm_job_fill_contact($pdo, $c, $cf, $p);
    $note = ($filled ? 'Filled ' . implode(', ', $filled) : 'Nothing new from Apollo') . ' for ' . ($c['name'] ?: $c['email']) . '. ' . $said;
    if ($filled) {
        crm_add_activity($pdo, $leadId, 'Note', 'Apollo filled ' . implode(', ', $filled) . ' for ' . ($c['name'] ?: $c['email']), $cid);
        crm_touch($pdo, $leadId);
    }
    if ($phones && $r['request_id'] !== '' && $r['phone_status'] === 'pending') {
        return ['waiting', $note . ' Mobile number: Apollo is still looking.', 0, $r['credits'], $r['request_id']];
    }
    return ['done', $note, 0, $r['credits'], ''];
}

/** Compare where Apollo says they work with the lead's company; record it. Returns a sentence. */
function crm_job_note_job(PDO $pdo, array $c, int $cid, array $p, string $accountId): string {
    [$company, $title] = apollo_current_job($p);
    $orgId = (string)($p['organization_id'] ?? $p['organization']['id'] ?? '');
    if ($company === '' && $orgId === '') {
        $status = 'unknown';
    } elseif ($accountId !== '' && $orgId !== '') {
        $status = $orgId === $accountId || apollo_same_company($company, $c['company']) ? 'same' : 'moved';
    } else {
        $status = apollo_same_company($company, $c['company']) ? 'same' : 'moved';
    }
    $q = $pdo->prepare('SELECT job_status, job_company FROM crm_contact_facts WHERE contact_id = ?');
    $q->execute([$cid]);
    $before = $q->fetch() ?: ['job_status' => '', 'job_company' => ''];
    crm_facts_set_raw($pdo, 'crm_contact_facts', 'contact_id', $cid, [
        'job_status' => $status, 'job_company' => crm_str($company, 255), 'job_title' => crm_str($title, 255), 'job_checked_at' => crm_now(),
    ]);
    $who = $c['name'] ?: $c['email'];
    if ($status === 'moved') {
        if ($before['job_status'] !== 'moved' || $before['job_company'] !== $company) {
            crm_add_activity($pdo, (int)$c['lead_id'], 'Note', "Apollo says {$who} now works at {$company}" . ($title ? " as {$title}" : '') . '.', $cid);
            crm_touch($pdo, (int)$c['lead_id']);
        }
        return "{$who} has moved to {$company}" . ($title ? " ({$title})" : '') . '.';
    }
    return $status === 'same' ? "{$who} is still at {$c['company']}." : "Apollo doesn't say where {$who} works now.";
}

/** Apollo's answer into the contact's BLANK fields only. Returns the names of what was filled. */
function crm_job_fill_contact(PDO $pdo, array $c, array $cf, array $p): array {
    $filled = [];
    $email = (string)($p['email'] ?? '');
    // Apollo stands in "email_not_unlocked@domain.com" for an email it has not revealed.
    if (str_contains($email, 'not_unlocked') || !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
    $set = [];
    // Someone added from Find leads carries Apollo's masked surname ("Mo***s")
    // until now: the real name replaces it.
    $full = trim((string)($p['name'] ?? '')) ?: trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
    if (str_contains((string)$c['name'], '*') && $full !== '' && !str_contains($full, '*')) { $set['name'] = crm_str($full, 255); $filled[] = 'name'; }
    if ($c['email'] === '' && $email !== '') { $set['email'] = $email; $filled[] = 'email'; }
    if ($c['title'] === '' && !empty($p['title'])) { $set['title'] = crm_str($p['title'], 255); $filled[] = 'title'; }
    $byType = ['mobile' => '', 'direct' => '', 'corporate' => ''];
    foreach (apollo_phones_in((array)($p['contact'] ?? []) + ['phone_numbers' => $p['phone_numbers'] ?? []]) as $ph) {
        $t = $ph['type'];
        $slot = str_contains($t, 'mobile') ? 'mobile' : (str_contains($t, 'hq') || str_contains($t, 'corporate') ? 'corporate' : 'direct');
        if ($byType[$slot] === '') $byType[$slot] = $ph['number'];
    }
    if ($c['phone'] === '' && ($best = $byType['direct'] ?: $byType['mobile'] ?: $byType['corporate']) !== '') { $set['phone'] = crm_clean_phone($best); $filled[] = 'phone'; }
    if ($set) {
        $cols = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($set)));
        $pdo->prepare("UPDATE crm_contacts SET {$cols} WHERE id = ?")->execute(array_merge(array_values($set), [(int)$c['id']]));
    }
    $facts = [
        'apollo_person_id' => $p['id'] ?? '', 'linkedin_url' => $p['linkedin_url'] ?? '', 'seniority' => $p['seniority'] ?? '',
        'department' => implode(', ', array_map('strval', (array)($p['departments'] ?? []))), 'email_status' => $p['email_status'] ?? '',
        'direct_phone' => $byType['direct'], 'mobile_phone' => $byType['mobile'], 'corporate_phone' => $byType['corporate'],
        'city' => $p['city'] ?? '', 'country' => $p['country'] ?? '',
    ];
    $names = ['linkedin_url' => 'LinkedIn', 'direct_phone' => 'direct phone', 'mobile_phone' => 'mobile', 'corporate_phone' => 'office phone'];
    foreach (crm_facts_put_contact($pdo, (int)$c['id'], $facts, true) as $col) if (isset($names[$col])) $filled[] = $names[$col];
    crm_facts_set_raw($pdo, 'crm_contact_facts', 'contact_id', (int)$c['id'], ['enriched_at' => crm_now()]);
    // The company's details, where Commercial has none yet (a company that
    // arrived from Find leads has only its name).
    $org = (array)($p['organization'] ?? []);
    if ($org) {
        $leadId = (int)$c['lead_id'];
        if (trim((string)($c['website'] ?? '')) === '' && !empty($org['website_url'])) {
            $pdo->prepare("UPDATE crm_leads SET website = ? WHERE id = ? AND website = ''")->execute([crm_str($org['website_url'], 255), $leadId]);
        }
        crm_facts_put_lead($pdo, $leadId, array_filter([
            'apollo_account_id' => $org['id'] ?? '', 'linkedin_url' => $org['linkedin_url'] ?? '',
            'employees' => $org['estimated_num_employees'] ?? '', 'industry' => $org['industry'] ?? '',
            'annual_revenue' => $org['annual_revenue'] ?? '', 'total_funding' => $org['total_funding'] ?? '',
            'city' => $org['city'] ?? '', 'country' => $org['country'] ?? '',
        ], fn($v) => $v !== '' && $v !== null), true);
    }
    return array_values(array_unique($filled));
}

/** A job waiting for Apollo's phone look-up: collect it, or give up after two hours. */
function crm_job_collect_phones(PDO $pdo, array $j): string {
    $res = apollo_phone_result((string)$j['ext_ref']);
    if ($res === null) {
        if (strtotime((string)$j['started_at']) < time() - 7200) {
            $pdo->prepare("UPDATE crm_jobs SET status = 'done', note = CONCAT(COALESCE(note,''), ' Apollo found no mobile in time.'), finished_at = NOW() WHERE id = ?")->execute([(int)$j['id']]);
            return "enrich #{$j['id']}: no mobile after two hours";
        }
        return "enrich #{$j['id']}: Apollo still looking for phones";
    }
    $q = $pdo->prepare('SELECT * FROM crm_contacts WHERE id = ?');
    $q->execute([(int)$j['contact_id']]);
    $c = $q->fetch();
    $got = [];
    $credits = 0;
    if ($c && $res) {
        $byType = ['mobile' => '', 'direct' => '', 'corporate' => ''];
        foreach ($res as $ph) {
            $t = $ph['type'];
            $slot = str_contains($t, 'mobile') ? 'mobile' : (str_contains($t, 'hq') || str_contains($t, 'corporate') ? 'corporate' : 'direct');
            if ($byType[$slot] === '') $byType[$slot] = $ph['number'];
        }
        $put = crm_facts_put_contact($pdo, (int)$c['id'], ['mobile_phone' => $byType['mobile'], 'direct_phone' => $byType['direct'], 'corporate_phone' => $byType['corporate']], true);
        if (in_array('mobile_phone', $put, true)) { $got[] = 'mobile'; $credits = 8; }
        if (in_array('direct_phone', $put, true)) $got[] = 'direct phone';
        if (in_array('corporate_phone', $put, true)) $got[] = 'office phone';
        if ($c['phone'] === '' && ($best = $byType['mobile'] ?: $byType['direct'] ?: $byType['corporate']) !== '') {
            $pdo->prepare('UPDATE crm_contacts SET phone = ? WHERE id = ?')->execute([crm_clean_phone($best), (int)$c['id']]);
        }
        if ($got) {
            crm_add_activity($pdo, (int)$c['lead_id'], 'Note', 'Apollo found ' . implode(', ', $got) . ' for ' . ($c['name'] ?: $c['email']), (int)$c['id']);
            crm_touch($pdo, (int)$c['lead_id']);
        }
    }
    $msg = $got ? ' Phones: ' . implode(', ', $got) . '.' : ' Apollo had no phone number.';
    $pdo->prepare("UPDATE crm_jobs SET status = 'done', note = CONCAT(COALESCE(note,''), ?), credits = credits + ?, finished_at = NOW() WHERE id = ?")->execute([$msg, $credits, (int)$j['id']]);
    return "enrich #{$j['id']}:" . $msg;
}

/**
 * Someone a job check found at a new company: MOVE them there. David,
 * 2026-12-24: "let's change add there to add to new company, and once you do
 * that we should delete that entry and enrich the new one with the new
 * company" (replacing 2026-12-22's add-and-keep-the-old-row-as-history).
 *
 * ⚠ MOVED, NOT COPIED AND DELETED. The person keeps their id, so their row in
 * the leads sheet (matched by Anima ID) simply changes company at the next
 * sync. A delete would leave the old row in the sheet for good (the sync never
 * removes rows) next to a new one. The old job's email, phone, email status
 * and phones are cleared; their Apollo id, LinkedIn and the sheet's own columns
 * (priority, status, dates, notes) go with them. The new company is found by
 * name in Commercial or added to Prospects. The old company stays, with
 * "nobody yet" if they were its only person.
 * With $enrich, Apollo fills their new email and phone straight away.
 *
 * Returns ['message' => ..., 'id' => the new company's lead id].
 */
function crm_moved_add(PDO $pdo, int $contactId, bool $enrich): array {
    if (!crm_facts_available($pdo)) throw new RuntimeException('This needs database update 118.');
    $q = $pdo->prepare('SELECT c.*, f.job_status, f.job_company, f.job_title, l.company AS old_company
                        FROM crm_contacts c JOIN crm_contact_facts f ON f.contact_id = c.id JOIN crm_leads l ON l.id = c.lead_id WHERE c.id = ?');
    $q->execute([$contactId]);
    $c = $q->fetch();
    if (!$c || $c['job_status'] !== 'moved' || trim((string)$c['job_company']) === '') {
        throw new RuntimeException('Apollo has not reported a new company for this person.');
    }
    $company = crm_str($c['job_company'], 255);
    $oldLead = (int)$c['lead_id'];
    $now = crm_now();
    $enrichId = $contactId;
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare('SELECT id FROM crm_leads WHERE LOWER(TRIM(company)) = ? ORDER BY updated_at DESC, id DESC LIMIT 1');
        $find->execute([mb_strtolower($company)]);
        $leadId = (int)$find->fetchColumn();
        if ($leadId === $oldLead) { $pdo->rollBack(); throw new RuntimeException("{$c['name']} is already listed under {$company}."); }
        $isNew = !$leadId;
        if ($isNew) {
            $pdo->prepare("INSERT INTO crm_leads (company, website, stage, source, owner_id, tags, created_at, updated_at, created_by) VALUES (?, '', 'contacted', 'Apollo', ?, '[]', ?, ?, ?)")
                ->execute([$company, crm_owner($pdo, crm_me()), $now, $now, crm_me()]);
            $leadId = (int)$pdo->lastInsertId();
            crm_add_activity($pdo, $leadId, 'Stage', "Added as Contacted: {$c['name']} moved here from {$c['old_company']}", null, $now);
        }
        // Already on the new company (added there by hand or by an earlier
        // version of this button): the old entry is the one to go.
        $have = $pdo->prepare('SELECT id, name FROM crm_contacts WHERE lead_id = ?');
        $have->execute([$leadId]);
        $dupe = 0;
        foreach ($have->fetchAll() as $h) {
            if (mb_strtolower(trim($h['name'])) === mb_strtolower(trim($c['name']))) { $dupe = (int)$h['id']; break; }
        }
        if ($dupe) {
            $pdo->prepare('DELETE FROM crm_contacts WHERE id = ? AND lead_id = ?')->execute([$contactId, $oldLead]);
            crm_add_activity($pdo, $oldLead, 'Note', "{$c['name']} removed: they work at {$company} now, where they were already listed");
            $enrichId = $dupe;
        } else {
            $pos = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM crm_contacts WHERE lead_id = ?');
            $pos->execute([$leadId]);
            // The old email and phone belong to the old job: cleared.
            $pdo->prepare("UPDATE crm_contacts SET lead_id = ?, position = ?, title = ?, email = '', phone = '' WHERE id = ?")
                ->execute([$leadId, (int)$pos->fetchColumn(), crm_str($c['job_title'], 255), $contactId]);
            crm_facts_set_raw($pdo, 'crm_contact_facts', 'contact_id', $contactId, [
                'email_status' => '', 'direct_phone' => '', 'mobile_phone' => '', 'corporate_phone' => '',
                'job_status' => 'same', 'job_company' => $company, 'job_title' => crm_str($c['job_title'], 255), 'job_checked_at' => $now,
            ]);
            // Fresh at the new company: tagged New there (migration 121).
            if (column_exists($pdo, 'crm_contacts', 'seen_at')) $pdo->prepare('UPDATE crm_contacts SET seen_at = NULL WHERE id = ?')->execute([$contactId]);
            crm_add_activity($pdo, $leadId, 'Note', "{$c['name']} moved here from {$c['old_company']} (Apollo job check)", $contactId);
            crm_add_activity($pdo, $oldLead, 'Note', "{$c['name']} moved to {$company}, where they work now");
        }
        crm_touch($pdo, $leadId);
        crm_touch($pdo, $oldLead);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    $msg = $dupe ? "{$c['name']} was already on {$company}; the old entry is gone"
                 : "{$c['name']} moved to {$company}" . ($isNew ? ' (new in Prospects)' : '');
    if ($enrich && apollo_configured()) {
        crm_jobs_queue($pdo, 'enrich', [], [$enrichId]);
        $msg .= '. Apollo will fill their new email shortly.';
    }
    return ['message' => $msg, 'id' => (string)$leadId];
}
