<?php
// COMMERCIAL: Find leads, a search of Apollo from inside Anima (2026-12-23).
//
// David: "Where can I prompt a new query for claude in anima, so it goes to
// apollo and filters some options there for us? If they look good we can
// enrich them, export them and append them to the current system/spreadsheet",
// and then "this will not replace the export/import from a CSV, this is an
// additional feature". The CSV import is untouched; this is a second way in.
//
// Three steps, each a click in the Find leads window (assets/commercial.js):
//   1. crm_find_filters(): Claude turns a sentence ("marketing directors at AAA
//      studios in the US, 200 to 5,000 people") into Apollo's search filters.
//      The filters are shown and can be changed before anything is searched,
//      and they can also be filled in by hand without Claude.
//   2. crm_find_search(): Apollo's People API Search with those filters. FREE:
//      it uses no Apollo credits. ⚠ It also gives no emails, no LinkedIn, and
//      only the first letters of each surname ("Mo***s"): Apollo keeps those
//      for its paid look-up.
//   3. crm_find_add(): the people ticked go into Prospects as Contacted, under
//      their company (found by name, or new), with their Apollo id. Their real
//      surname, email and LinkedIn come from "Fill from Apollo" (the enrich job,
//      about 1 credit each), which is ticked by default for that reason. The
//      next sheet sync appends them to the GAMES tab.
//
// Nothing here sends anything to anybody: it searches and adds to Commercial.
//
// Search and filters run in the page, not the queue: Apollo answers a search in
// a second or two, and Claude writes the filters in a few seconds (low effort,
// no web search), so nobody waits long and there is nothing to come back for.
// Claude's cost per request (about a cent) counts towards the monthly cap.

require_once __DIR__ . '/crm_jobs.php';

/** Apollo's seniority values, exactly as its search takes them. */
const CRM_FIND_SENIORITIES = ['owner' => 'Owner', 'founder' => 'Founder', 'c_suite' => 'C-suite', 'partner' => 'Partner',
    'vp' => 'VP', 'head' => 'Head', 'director' => 'Director', 'manager' => 'Manager', 'senior' => 'Senior',
    'entry' => 'Entry', 'intern' => 'Intern'];

/** Company sizes offered as ticks, in Apollo's "min,max" form. */
const CRM_FIND_SIZES = ['1,10', '11,50', '51,200', '201,500', '501,1000', '1001,5000', '5001,10000', '10001,1000000'];

const CRM_FIND_PER_PAGE = 25;

/**
 * Apollo's company industries offered as ticks, in Apollo's exact lowercase
 * wording (organization_industries[] takes only exact names). David,
 * 2026-12-23: "the key words will never give me the company industry": video
 * game companies are Apollo's "computer games" industry, which keywords on a
 * person's profile could never reach. Other names can be typed.
 */
const CRM_FIND_INDUSTRIES = ['computer games', 'entertainment', 'animation', 'media production', 'motion pictures & film',
    'online media', 'broadcast media', 'marketing & advertising', 'publishing', 'music', 'sports', 'gambling & casinos',
    'consumer electronics', 'computer software', 'internet'];

/** Apollo's email statuses (contact_email_status[]). */
const CRM_FIND_EMAIL = ['verified', 'unverified', 'likely to engage', 'unavailable'];

/** Most companies the company-keyword step looks up: 2 pages of 100, 1 Apollo credit each. */
const CRM_FIND_ORG_PAGES = 2;

/** The filters, cleaned: whatever arrived (from Claude or the screen), only what Apollo takes. */
function crm_find_clean(array $f): array {
    $list = function ($v, int $max = 25, int $len = 100): array {
        if (is_string($v)) $v = preg_split('/\s*[,;\n]\s*/', $v);
        $out = [];
        foreach ((array)$v as $x) {
            $x = trim(mb_substr(trim((string)$x), 0, $len));
            if ($x !== '' && !in_array(mb_strtolower($x), array_map('mb_strtolower', $out), true)) $out[] = $x;
            if (count($out) >= $max) break;
        }
        return $out;
    };
    $sizes = array_values(array_filter($list($f['sizes'] ?? [], 12, 20), fn($r) => preg_match('/^\d+,\d+$/', $r)));
    return [
        'titles'       => $list($f['titles'] ?? [], 40),
        'strictTitles' => !empty($f['strictTitles']),
        'seniorities'  => array_values(array_intersect($list($f['seniorities'] ?? []), array_keys(CRM_FIND_SENIORITIES))),
        'locations'    => $list($f['locations'] ?? []),
        'orgLocations' => $list($f['orgLocations'] ?? []),
        'sizes'        => $sizes,
        'keywords'     => trim(mb_substr((string)($f['keywords'] ?? ''), 0, 200)),
        'domains'      => array_map(fn($d) => preg_replace('#^(https?://)?(www\.)?#i', '', rtrim($d, '/')), $list($f['domains'] ?? [], 100, 120)),
        'industries'   => array_map('mb_strtolower', $list($f['industries'] ?? [], 20, 80)),
        'notTitles'    => $list($f['notTitles'] ?? [], 20),
        'emailStatus'  => array_values(array_intersect(array_map('mb_strtolower', $list($f['emailStatus'] ?? [])), CRM_FIND_EMAIL)),
        'revMin'       => max(0, (int)($f['revMin'] ?? 0)),
        'revMax'       => max(0, (int)($f['revMax'] ?? 0)),
        'companyKeywords' => array_map('mb_strtolower', $list($f['companyKeywords'] ?? [], 15, 60)),
        // "More filters" (David, 2026-12-23: the rest of People Search's filters).
        'notLocations'    => $list($f['notLocations'] ?? []),
        'notOrgLocations' => $list($f['notOrgLocations'] ?? []),
        'notPastTitles'   => $list($f['notPastTitles'] ?? [], 20),
        'personName'      => trim(mb_substr((string)($f['personName'] ?? ''), 0, 100)),
        // Technologies as Apollo's ids: lowercase, spaces and dots as underscores ("google_analytics").
        'techAny'  => array_map('crm_find_tech', $list($f['techAny'] ?? [], 20, 60)),
        'techAll'  => array_map('crm_find_tech', $list($f['techAll'] ?? [], 20, 60)),
        'techNone' => array_map('crm_find_tech', $list($f['techNone'] ?? [], 20, 60)),
        'hiringTitles'    => $list($f['hiringTitles'] ?? [], 20),
        'hiringLocations' => $list($f['hiringLocations'] ?? []),
        'jobsMin'         => max(0, (int)($f['jobsMin'] ?? 0)),
        'postedDays'      => in_array((int)($f['postedDays'] ?? 0), [7, 30, 90, 180], true) ? (int)$f['postedDays'] : 0,
        'growthMonths'    => in_array((int)($f['growthMonths'] ?? 0), [6, 12, 24], true) ? (int)$f['growthMonths'] : 0,
        'growthMin'       => (string)($f['growthMin'] ?? '') === '' ? null : (int)$f['growthMin'],
        'growthMax'       => (string)($f['growthMax'] ?? '') === '' ? null : (int)$f['growthMax'],
        'lookalikes'      => array_slice(array_map(fn($d) => preg_replace('#^(https?://)?(www\.)?#i', '', rtrim($d, '/')), $list($f['lookalikes'] ?? [], 5, 120)), 0, 5),
        'notDomains'      => array_map(fn($d) => preg_replace('#^(https?://)?(www\.)?#i', '', rtrim($d, '/')), $list($f['notDomains'] ?? [], 200, 120)),
        'skipKnown'       => !empty($f['skipKnown']),
        'naics'           => array_values(array_filter($list($f['naics'] ?? [], 20, 20), fn($c) => preg_match('/^\d{2,6}(-\d{2,6})?$/', $c))),
        'sic'             => array_values(array_filter($list($f['sic'] ?? [], 20, 10), fn($c) => preg_match('/^\d{2,4}$/', $c))),
    ];
}

/** A technology as Apollo's id: "Google Analytics" → google_analytics, "WordPress.org" → wordpress_org. */
function crm_find_tech(string $t): string {
    return trim(preg_replace('/[\s.]+/', '_', mb_strtolower(trim($t))), '_');
}

/** Claude's spend on writing filters this month, kept beside the queue's (crm_jobs_month()). */
function crm_find_spent(PDO $pdo): float {
    try {
        $q = $pdo->prepare('SELECT value FROM studio_settings WHERE name = ?');
        $q->execute(['crm_find_usd_' . date('Ym')]);
        return (float)($q->fetchColumn() ?: 0);
    } catch (Throwable $e) { return 0.0; }
}

function crm_find_spend(PDO $pdo, float $usd): void {
    try {
        $pdo->prepare('INSERT INTO studio_settings (name, value, updated_by, updated_at) VALUES (?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE value = value + VALUES(value), updated_at = NOW()')
            ->execute(['crm_find_usd_' . date('Ym'), (string)round($usd, 4), 'find']);
    } catch (Throwable $e) { /* the cap is a guard, not the books */ }
}

/**
 * A sentence into Apollo filters, by Claude. Returns ['filters' => ..., 'summary' => one line].
 * Structured output: the answer always has the filters' shape.
 */
function crm_find_filters(PDO $pdo, string $ask): array {
    $ask = trim(mb_substr($ask, 0, 1500));
    if ($ask === '') throw new RuntimeException('Describe the people you are looking for first.');
    if (!crm_ai_configured()) throw new RuntimeException('Claude is not set up yet: config.php needs the Anthropic API key. You can still fill in the filters yourself.');
    if (crm_jobs_month($pdo)['usd'] >= crm_ai_cap()) throw new RuntimeException("This month's Claude cap is reached. Fill in the filters yourself, or raise crm_ai_monthly_usd in config.php.");

    $strs = ['type' => 'array', 'items' => ['type' => 'string']];
    $schema = [
        'type' => 'object', 'additionalProperties' => false,
        'required' => ['titles', 'strictTitles', 'seniorities', 'locations', 'orgLocations', 'sizes', 'keywords', 'industries', 'notTitles', 'emailStatus', 'revMin', 'revMax', 'companyKeywords', 'notLocations', 'hiringTitles', 'growthMonths', 'growthMin', 'techAny', 'skipKnown', 'summary'],
        'properties' => [
            'titles' => $strs, 'strictTitles' => ['type' => 'boolean'],
            'seniorities' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(CRM_FIND_SENIORITIES)]],
            'locations' => $strs, 'orgLocations' => $strs,
            'sizes' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => CRM_FIND_SIZES]],
            'keywords' => ['type' => 'string'], 'summary' => ['type' => 'string'],
            'industries' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => CRM_FIND_INDUSTRIES]],
            'notTitles' => $strs,
            'emailStatus' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => CRM_FIND_EMAIL]],
            'revMin' => ['type' => 'integer'], 'revMax' => ['type' => 'integer'],
            'companyKeywords' => $strs,
            'notLocations' => $strs, 'hiringTitles' => $strs, 'techAny' => $strs,
            'growthMonths' => ['type' => 'integer', 'enum' => [0, 6, 12, 24]], 'growthMin' => ['type' => 'integer'],
            'skipKnown' => ['type' => 'boolean'],
        ],
    ];
    $system = "You turn a sales request into filters for Apollo.io's People Search, for the business development team of this studio:\n\n"
        . CRM_MANA_BRIEF . "\n\nFields:\n"
        . "- titles: job titles to look for, as people write them on LinkedIn (\"Marketing Director\", \"Head of Brand\", \"Brand Manager\"). Give the common variants, up to about 15. Apollo also matches similar titles unless strictTitles is true.\n"
        . "- strictTitles: true only when the request insists on exact titles.\n"
        . "- seniorities: Apollo's levels, only when the request implies them (\"senior people\", \"decision makers\" = director, head, vp, c_suite, founder, owner).\n"
        . "- locations: where the PEOPLE are (countries, US states or cities, in English, e.g. \"United States\", \"California, US\", \"London\").\n"
        . "- orgLocations: where the COMPANIES are headquartered, only when asked for.\n"
        . "- sizes: company headcount ranges from the list, covering what was asked (\"200 to 5,000\" = 201,500 + 501,1000 + 1001,5000).\n"
        . "- keywords: usually EMPTY. Apollo matches them as one phrase against each person's profile, so \"AAA video games\" or \"video game publisher\" can match nobody. Only when the request names a niche that titles and sizes cannot capture, and then one or two plain words (\"games\", \"esports\"). Never an adjective like AAA, indie or leading.\n"
        . "- industries: the COMPANY's Apollo industry, the main way to say what kind of company. Video game studios and publishers are \"computer games\". Pick from the list; empty when any industry will do.\n"
        . "- notTitles: titles to leave out, only when asked or clearly implied (\"not interns\", \"no recruiters\").\n"
        . "- emailStatus: [\"verified\"] unless the request says otherwise: the team emails these people, and an unverified address wastes a fill-in credit.\n"
        . "- revMin, revMax: the company's annual revenue in US dollars, only when asked (\"over $50M\" = revMin 50000000). 0 means no limit.\n"
        . "- companyKeywords: words on the COMPANY's Apollo profile, for a niche inside an industry (\"game publishing\", \"mobile games\", \"esports\"). Each search with them costs Apollo credits, so only when the industry alone is too broad and the request names the niche.\n"
        . "- notLocations: where the people must NOT be, only when asked.\n"
        . "- hiringTitles: job titles the company is hiring for right now, only when the request asks for companies that are hiring or growing a team (\"hiring marketing people\" = [\"marketing manager\", \"marketing director\"]).\n"
        . "- growthMonths and growthMin: companies whose headcount grew at least growthMin percent over the last growthMonths months (6, 12 or 24), only when asked for growing companies. 0 and 0 when not.\n"
        . "- techAny: technologies the company uses, only when named (\"Unreal Engine\", \"Unity\").\n"
        . "- skipKnown: true unless the request wants companies already in Commercial too: leaves them out.\n"
        . "- summary: one plain sentence saying what will be searched, for the team to check.\n"
        . "Leave a list empty rather than guessing. Never invent company names.";
    $payload = [
        'model' => CRM_AI_MODEL,
        'max_tokens' => 4000,
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => $ask]],
        'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        'fallbacks' => 'default',
    ];
    $r = crm_ai_post($payload);
    crm_find_spend($pdo, crm_ai_cost((array)($r['usage'] ?? [])));
    $stop = (string)($r['stop_reason'] ?? '');
    if ($stop === 'refusal') throw new RuntimeException('Claude declined that request. Rephrase it, or fill in the filters yourself.');
    if ($stop === 'schema_enforcement_failed' || $stop === 'max_tokens') throw new RuntimeException('Claude could not shape that into filters. Try again, or fill them in yourself.');
    $text = '';
    foreach ((array)($r['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    $j = json_decode($text, true) ?: crm_research_parse($text);
    if (!is_array($j)) throw new RuntimeException('Claude answered in a form Anima could not read. Try again.');
    return ['filters' => crm_find_clean($j), 'summary' => trim(mb_substr((string)($j['summary'] ?? ''), 0, 300))];
}

/**
 * One page of Apollo's People API Search. Uses no credits.
 * Returns ['total' => n, 'page' => p, 'pages' => n, 'people' => [...]], each person
 * marked when Anima already has them (by Apollo id) or their company (by name).
 */
function crm_find_search(PDO $pdo, array $filters, int $page, array $orgCache = []): array {
    if (!apollo_configured()) throw new RuntimeException('Apollo is not set up yet: config.php needs apollo_api_key.');
    $f = crm_find_clean($filters);
    if (!crm_find_narrow($f)) {
        throw new RuntimeException('Add at least some job titles, a seniority, an industry or company websites: without them Apollo would list everybody.');
    }
    // Company keywords exist only in Apollo's company search (1 credit a page):
    // find the companies first, then search for people at them. The companies
    // found come back to the page and are sent again with the next page of
    // results, so paging through people does not pay for them twice.
    $orgs = null;
    if ($f['companyKeywords']) $orgs = crm_find_orgs($pdo, $f, $orgCache);
    if ($orgs && !$orgs['ids']) {
        return ['total' => 0, 'page' => 1, 'pages' => 1, 'people' => [], 'orgs' => $orgs,
                'loosen' => [['key' => 'companyKeywords', 'label' => 'No company in Apollo has those company keywords; without them', 'total' => -1]]];
    }
    // Lookalikes: Apollo wants company ids. Taken from Commercial when the
    // company is there with its Apollo id; otherwise from Apollo's company
    // enrichment by website (1 credit), kept by the page like the companies above.
    $looks = $f['lookalikes'] ? crm_find_lookalikes($pdo, $f['lookalikes'], (array)($orgCache['looks'] ?? [])) : [];
    $f['lookIds'] = array_values($looks);
    if ($orgs !== null) $orgs['looks'] = $looks; elseif ($looks) $orgs = ['looks' => $looks];
    // Leave out companies already in Commercial: their websites (Apollo takes up to 1,000).
    if ($f['skipKnown']) $f['notDomains'] = array_slice(array_values(array_unique(array_merge($f['notDomains'], crm_find_known_domains($pdo)))), 0, 1000);
    $q = crm_find_query($f, max(1, min(500, $page)), CRM_FIND_PER_PAGE, $orgs['ids'] ?? []);
    $a = apollo_call('POST', 'mixed_people/api_search', $q);
    if (!empty($a['_not_found'])) throw new RuntimeException("Apollo's search is not available to this API key (HTTP 404).");
    $total = (int)($a['total_entries'] ?? $a['pagination']['total_entries'] ?? count((array)($a['people'] ?? [])));
    // ⚠ NOBODY FOUND (David and Tim, 2026-12-23: "marketing director and brand
    // managers at AAA games" found no one, and they couldn't tell why). Search
    // again leaving out one filter at a time, one result each (free, like every
    // search here), and say which filter to drop and how many that would find.
    $loosen = [];
    if ($total === 0 && $q['page'] === 1) {
        $tries = ['keywords' => 'the profile keywords', 'companyKeywords' => 'the company keywords', 'emailStatus' => 'the email status',
                  'industries' => 'the industry', 'revenue' => 'the revenue range', 'notTitles' => 'the titles left out',
                  'hiringTitles' => 'the hiring titles', 'growth' => 'the headcount growth', 'techAny' => 'the technologies',
                  'lookalikes' => 'the lookalike companies',
                  'strictTitles' => 'exact titles only', 'sizes' => 'the company sizes',
                  'seniorities' => 'the seniority', 'locations' => 'where people are', 'orgLocations' => 'where companies are',
                  'domains' => 'the company websites', 'titles' => 'the job titles'];
        foreach ($tries as $k => $label) {
            $g = $f;
            if ($k === 'strictTitles') { if (!$f['strictTitles']) continue; $g['strictTitles'] = false; }
            elseif ($k === 'keywords') { if ($f['keywords'] === '') continue; $g['keywords'] = ''; }
            elseif ($k === 'revenue') { if (!$f['revMin'] && !$f['revMax']) continue; $g['revMin'] = $g['revMax'] = 0; }
            elseif ($k === 'growth') { if (!$f['growthMonths']) continue; $g['growthMonths'] = 0; }
            elseif ($k === 'lookalikes') { if (!$f['lookIds']) continue; $g['lookalikes'] = []; $g['lookIds'] = []; }
            else { if (!$f[$k]) continue; $g[$k] = []; }
            if (!crm_find_narrow($g)) continue;
            try {
                $b = apollo_call('POST', 'mixed_people/api_search', crm_find_query($g, 1, 1, $g['companyKeywords'] ? ($orgs['ids'] ?? []) : []));
                $n = (int)($b['total_entries'] ?? $b['pagination']['total_entries'] ?? 0);
                if ($n > 0) $loosen[] = ['key' => $k, 'label' => 'Without ' . $label, 'total' => $n];
            } catch (Throwable $e) { break; }   // a rate limit or an error: what was found so far is enough
        }
    }

    $have = [];
    foreach ($pdo->query("SELECT f.apollo_person_id, c.lead_id FROM crm_contact_facts f JOIN crm_contacts c ON c.id = f.contact_id WHERE f.apollo_person_id <> ''")->fetchAll() as $r) {
        $have[$r['apollo_person_id']] = (int)$r['lead_id'];
    }
    $companies = [];
    foreach ($pdo->query('SELECT id, company FROM crm_leads')->fetchAll() as $r) $companies[mb_strtolower(trim($r['company']))] = (int)$r['id'];

    $people = [];
    foreach ((array)($a['people'] ?? []) as $p) {
        $id = (string)($p['id'] ?? '');
        if ($id === '') continue;
        $org = (array)($p['organization'] ?? []);
        $co = trim((string)($org['name'] ?? ''));
        $people[] = [
            'id' => $id,
            'first' => (string)($p['first_name'] ?? ''),
            'last' => (string)($p['last_name_obfuscated'] ?? $p['last_name'] ?? ''),
            'title' => (string)($p['title'] ?? ''),
            'company' => $co,
            'hasEmail' => !empty($p['has_email']),
            'phone' => (string)($p['has_direct_phone'] ?? ''),
            'inAnima' => isset($have[$id]),
            'companyInAnima' => $co !== '' && isset($companies[mb_strtolower($co)]),
        ];
    }
    return ['total' => $total, 'page' => $q['page'], 'pages' => (int)min(500, max(1, ceil($total / CRM_FIND_PER_PAGE))), 'people' => $people, 'loosen' => $loosen, 'orgs' => $orgs];
}

/** Apollo's query for cleaned filters $f; $orgIds: only people at these companies. */
function crm_find_query(array $f, int $page, int $perPage, array $orgIds = []): array {
    $q = ['page' => $page, 'per_page' => $perPage];
    if ($f['industries']) $q['organization_industries'] = $f['industries'];
    if ($f['notTitles']) $q['person_not_titles'] = $f['notTitles'];
    if ($f['emailStatus']) $q['contact_email_status'] = $f['emailStatus'];
    if ($f['revMin']) $q['revenue_range[min]'] = $f['revMin'];
    if ($f['revMax']) $q['revenue_range[max]'] = $f['revMax'];
    if ($orgIds) $q['organization_ids'] = $orgIds;
    if ($f['notLocations']) $q['person_not_locations'] = $f['notLocations'];
    if ($f['notOrgLocations']) $q['organization_not_locations'] = $f['notOrgLocations'];
    if ($f['notPastTitles']) $q['person_not_past_titles'] = $f['notPastTitles'];
    if ($f['personName'] !== '') $q['q_person_name'] = $f['personName'];
    if ($f['techAny']) $q['currently_using_any_of_technology_uids'] = $f['techAny'];
    if ($f['techAll']) $q['currently_using_all_of_technology_uids'] = $f['techAll'];
    if ($f['techNone']) $q['currently_not_using_any_of_technology_uids'] = $f['techNone'];
    if ($f['hiringTitles']) $q['q_organization_job_titles'] = $f['hiringTitles'];
    if ($f['hiringLocations']) $q['organization_job_locations'] = $f['hiringLocations'];
    if ($f['jobsMin']) $q['organization_num_jobs_range[min]'] = $f['jobsMin'];
    if ($f['postedDays']) $q['organization_job_posted_at_range[min]'] = date('Y-m-d', time() - $f['postedDays'] * 86400);
    // Apollo skips the growth filter unless both the months and a range come together.
    if ($f['growthMonths'] && ($f['growthMin'] !== null || $f['growthMax'] !== null)) {
        $q['organization_headcount_growth_past_n_months'] = $f['growthMonths'];
        if ($f['growthMin'] !== null) $q['organization_headcount_growth_range[min]'] = $f['growthMin'];
        if ($f['growthMax'] !== null) $q['organization_headcount_growth_range[max]'] = $f['growthMax'];
    }
    if (!empty($f['lookIds'])) $q['lookalike_organization_ids'] = array_slice($f['lookIds'], 0, 5);
    if ($f['notDomains']) $q['not_organization_websites_list'] = $f['notDomains'];
    if ($f['naics']) $q['organization_naics_codes'] = $f['naics'];
    if ($f['sic']) $q['organization_sic_codes'] = $f['sic'];
    if ($f['titles']) { $q['person_titles'] = $f['titles']; $q['include_similar_titles'] = $f['strictTitles'] ? 'false' : 'true'; }
    if ($f['seniorities']) $q['person_seniorities'] = $f['seniorities'];
    if ($f['locations']) $q['person_locations'] = $f['locations'];
    if ($f['orgLocations']) $q['organization_locations'] = $f['orgLocations'];
    if ($f['sizes']) $q['organization_num_employees_ranges'] = $f['sizes'];
    if ($f['keywords'] !== '') $q['q_keywords'] = $f['keywords'];
    if ($f['domains']) $q['q_organization_domains_list'] = $f['domains'];
    return $q;
}

/**
 * The people ticked, into Prospects. $people: [{id, first, last, title, company}]
 * as the search gave them. With $enrich, Apollo fills each one's real surname,
 * email and LinkedIn (about 1 credit each; $phones adds mobiles, about 8 more).
 * With $grade, Claude grades each new company. Returns ['message', 'added', 'leads'].
 */
function crm_find_add(PDO $pdo, array $people, bool $enrich, bool $phones, bool $grade): array {
    if (!crm_facts_available($pdo)) throw new RuntimeException('This needs database update 118.');
    $people = array_slice($people, 0, 200);
    $find = $pdo->prepare('SELECT id FROM crm_leads WHERE LOWER(TRIM(company)) = ? ORDER BY updated_at DESC, id DESC LIMIT 1');
    $haveP = $pdo->prepare('SELECT c.id FROM crm_contact_facts f JOIN crm_contacts c ON c.id = f.contact_id WHERE f.apollo_person_id = ? LIMIT 1');
    $owner = crm_owner($pdo, crm_me());
    $newContacts = []; $newLeads = []; $touched = []; $skipped = 0;
    $pdo->beginTransaction();
    try {
        foreach ($people as $raw) {
            $p = (array)$raw;
            $pid = trim(mb_substr((string)($p['id'] ?? ''), 0, 40));
            $company = crm_str($p['company'] ?? '', 255);
            if ($pid === '' || $company === '') { $skipped++; continue; }
            $haveP->execute([$pid]);
            if ($haveP->fetchColumn()) { $skipped++; continue; }
            $find->execute([mb_strtolower($company)]);
            $leadId = (int)$find->fetchColumn();
            $now = crm_now();
            if (!$leadId) {
                $pdo->prepare("INSERT INTO crm_leads (company, website, stage, source, owner_id, tags, created_at, updated_at, created_by) VALUES (?, '', 'contacted', 'Apollo search', ?, '[]', ?, ?, ?)")
                    ->execute([$company, $owner, $now, $now, crm_me()]);
                $leadId = (int)$pdo->lastInsertId();
                crm_add_activity($pdo, $leadId, 'Stage', 'Added from Find leads (Apollo search) as Contacted', null, $now);
                $newLeads[] = $leadId;
            }
            // Until "Fill from Apollo" has run, the surname is Apollo's "Mo***s".
            $name = crm_str(trim((string)($p['first'] ?? '') . ' ' . (string)($p['last'] ?? '')), 255);
            $pos = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM crm_contacts WHERE lead_id = ?');
            $pos->execute([$leadId]);
            $pdo->prepare("INSERT INTO crm_contacts (lead_id, position, name, title, email, phone, channel, contacted_at, created_at) VALUES (?, ?, ?, ?, '', '', 'Email', ?, ?)")
                ->execute([$leadId, (int)$pos->fetchColumn(), $name, crm_str($p['title'] ?? '', 255), date('Y-m-d'), $now]);
            $cid = (int)$pdo->lastInsertId();
            crm_facts_put_contact($pdo, $cid, ['apollo_person_id' => $pid]);
            $newContacts[] = $cid;
            $touched[$leadId][] = $name;
        }
        foreach ($touched as $leadId => $names) {
            $n = count($names);
            crm_add_activity($pdo, $leadId, 'Note', "Added {$n} " . ($n === 1 ? 'person' : 'people') . ' from Find leads (Apollo search): ' . implode(', ', $names));
            crm_touch($pdo, $leadId);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }

    $n = count($newContacts);
    $msg = $n ? "Added {$n} " . ($n === 1 ? 'person' : 'people') . ' to Prospects' . ($newLeads ? ' (' . count($newLeads) . ' new compan' . (count($newLeads) === 1 ? 'y' : 'ies') . ')' : '') . '.'
              : 'Nobody new to add.';
    if ($skipped) $msg .= " {$skipped} already in Commercial, skipped.";
    $notes = [];
    if ($n && $enrich) {
        try { crm_jobs_queue($pdo, 'enrich', [], $newContacts, $phones); $notes[] = 'Apollo is filling their names and emails'; }
        catch (Throwable $e) { $notes[] = 'Fill from Apollo was not queued: ' . $e->getMessage(); }
    }
    if ($newLeads && $grade) {
        try { crm_jobs_queue($pdo, 'grade', $newLeads); $notes[] = 'Claude is grading the new companies'; }
        catch (Throwable $e) { $notes[] = 'Grading was not queued: ' . $e->getMessage(); }
    }
    if ($notes) $msg .= ' ' . implode('; ', $notes) . '.';
    return ['message' => $msg, 'added' => $n, 'leads' => count($touched)];
}

/** The company filters that decide which companies the keyword step finds: their fingerprint. */
function crm_find_org_key(array $f): string {
    return md5(json_encode([$f['companyKeywords'], $f['industries'], $f['sizes'], $f['orgLocations'], $f['revMin'], $f['revMax'], $f['domains']]));
}

/**
 * The companies with these company keywords (Apollo's Organization Search, 1
 * credit a page, up to CRM_FIND_ORG_PAGES pages of 100), narrowed by the other
 * company filters. $cache: what the page sent back from the last search; used
 * when the company filters are the same. Returns ['key', 'ids', 'total'].
 */
function crm_find_orgs(PDO $pdo, array $f, array $cache): array {
    $key = crm_find_org_key($f);
    if (($cache['key'] ?? '') === $key && isset($cache['ids']) && is_array($cache['ids'])) {
        return ['key' => $key, 'ids' => array_values(array_slice(array_filter(array_map('strval', $cache['ids']), fn($x) => preg_match('/^[a-f0-9]{24}$/i', $x)), 0, 100 * CRM_FIND_ORG_PAGES)),
                'total' => (int)($cache['total'] ?? 0), 'reused' => true];
    }
    if (crm_jobs_month($pdo)['credits'] + CRM_FIND_ORG_PAGES > crm_apollo_cap()) {   // (includes this month's company searches)
        throw new RuntimeException("This month's Apollo credit cap is reached, and company keywords need a few credits. Remove the company keywords, or raise apollo_monthly_credits in config.php.");
    }
    $q = ['per_page' => 100, 'q_organization_keyword_tags' => $f['companyKeywords']];
    if ($f['industries']) $q['organization_industries'] = $f['industries'];
    if ($f['sizes']) $q['organization_num_employees_ranges'] = $f['sizes'];
    if ($f['orgLocations']) $q['organization_locations'] = $f['orgLocations'];
    if ($f['domains']) $q['q_organization_domains_list'] = $f['domains'];
    if ($f['revMin']) $q['revenue_range[min]'] = $f['revMin'];
    if ($f['revMax']) $q['revenue_range[max]'] = $f['revMax'];
    $ids = []; $total = 0;
    for ($p = 1; $p <= CRM_FIND_ORG_PAGES; $p++) {
        $a = apollo_call('POST', 'mixed_companies/search', $q + ['page' => $p]);
        crm_find_credit($pdo, 1);
        if (!empty($a['_not_found'])) throw new RuntimeException("Apollo's company search is not available to this API key (HTTP 404), so company keywords can't be used.");
        $total = (int)($a['pagination']['total_entries'] ?? $total);
        $got = 0;
        foreach ((array)($a['organizations'] ?? []) as $o) if (!empty($o['id'])) { $ids[(string)$o['id']] = true; $got++; }
        foreach ((array)($a['accounts'] ?? []) as $o) if (!empty($o['organization_id'])) { $ids[(string)$o['organization_id']] = true; $got++; }
        if ($got < 100 || $p * 100 >= $total) break;
    }
    return ['key' => $key, 'ids' => array_keys($ids), 'total' => $total, 'reused' => false];
}

/** Apollo credits Find leads spent this month (company searches), counted towards the monthly cap. */
function crm_find_credits(PDO $pdo): int {
    try {
        $q = $pdo->prepare('SELECT value FROM studio_settings WHERE name = ?');
        $q->execute(['crm_find_credits_' . date('Ym')]);
        return (int)($q->fetchColumn() ?: 0);
    } catch (Throwable $e) { return 0; }
}

function crm_find_credit(PDO $pdo, int $n): void {
    try {
        $pdo->prepare('INSERT INTO studio_settings (name, value, updated_by, updated_at) VALUES (?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE value = value + VALUES(value), updated_at = NOW()')
            ->execute(['crm_find_credits_' . date('Ym'), (string)$n, 'find']);
    } catch (Throwable $e) { /* the cap is a guard, not the books */ }
}

/** Enough to search with: without any of these Apollo would list everybody. */
function crm_find_narrow(array $f): bool {
    return $f['titles'] || $f['seniorities'] || $f['keywords'] !== '' || $f['domains'] || $f['industries'] || $f['companyKeywords']
        || $f['hiringTitles'] || $f['techAny'] || $f['techAll'] || !empty($f['lookIds']) || $f['naics'] || $f['sic'] || $f['personName'] !== '';
}

/** The websites of every company in Commercial, bare ("2k.com"). */
function crm_find_known_domains(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT website FROM crm_leads WHERE website <> ''")->fetchAll(PDO::FETCH_COLUMN) as $w) {
        $d = strtolower(preg_replace('#^(https?://)?(www\.)?#i', '', trim((string)$w)));
        $d = preg_replace('#/.*$#', '', $d);
        if ($d !== '' && strpos($d, '.') !== false) $out[$d] = true;
    }
    return array_keys($out);
}

/**
 * Lookalike companies' Apollo ids, by website: from Commercial when the company
 * is there with its Apollo id (free), else Apollo's company enrichment (1
 * credit, api/v1/organizations/enrich). $cache: website => id from the page.
 * Returns website => id for those found.
 */
function crm_find_lookalikes(PDO $pdo, array $domains, array $cache): array {
    $out = [];
    $known = [];
    try {
        foreach ($pdo->query("SELECT l.website, f.apollo_account_id FROM crm_leads l JOIN crm_lead_facts f ON f.lead_id = l.id WHERE f.apollo_account_id <> '' AND l.website <> ''")->fetchAll() as $r) {
            $d = preg_replace('#/.*$#', '', strtolower(preg_replace('#^(https?://)?(www\.)?#i', '', trim((string)$r['website']))));
            $known[$d] = (string)$r['apollo_account_id'];
        }
    } catch (Throwable $e) { /* before migration 118: Apollo only */ }
    foreach ($domains as $d) {
        $d = strtolower(preg_replace('#/.*$#', '', $d));
        if (isset($cache[$d]) && preg_match('/^[a-f0-9]{24}$/i', (string)$cache[$d])) { $out[$d] = (string)$cache[$d]; continue; }
        if (isset($known[$d])) { $out[$d] = $known[$d]; continue; }
        if (crm_jobs_month($pdo)['credits'] + 1 > crm_apollo_cap()) throw new RuntimeException("This month's Apollo credit cap is reached, and looking up a lookalike company costs a credit.");
        $a = apollo_call('GET', 'organizations/enrich', ['domain' => $d]);
        crm_find_credit($pdo, 1);
        if (!empty($a['_not_found'])) throw new RuntimeException("Apollo's company enrichment is not available to this API key (HTTP 404): add api/v1/organizations/enrich to the key, or leave lookalikes empty.");
        $id = (string)($a['organization']['id'] ?? '');
        if ($id !== '') $out[$d] = $id;
    }
    return $out;
}

