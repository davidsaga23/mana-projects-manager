<?php
// TALKING TO APOLLO (apollo.io), with plain cURL, for Commercial.
//
// David, 2026-12-22: from Commercial, "ask claude to fill up all or the
// selected leads from apollo as some of them are not complete (missing phone,
// or email)", and "see if all or the selected leads are still working in the
// same company". Both are Apollo's People Enrichment (POST /api/v1/people/match):
// given the person's Apollo id (it is in every Apollo export), it answers with
// who they are NOW: current company and title, email, LinkedIn, and on request
// their phones.
//
// ⚠ IT COSTS CREDITS, from Mana's Apollo plan (Apollo's docs, 2026-12):
//   - about 1 credit per person matched (email or details);
//   - 8 more when a MOBILE number comes back, so phones are a separate tick
//     box ("Include mobile numbers") rather than the default;
//   - nothing when Apollo finds nobody.
// Every call records its estimate on the job (crm_jobs.credits), and the
// worker stops for the month at config.php's 'apollo_monthly_credits'.
//
// ⚠ PHONES ARRIVE LATER. Apollo answers the main request at once but looks
// phones up in the background; we ask with poll_only=true (no webhook, so no
// public address Apollo has to reach) and the worker collects them on a later
// run with GET /api/v1/webhook_result/{request_id}.
//
// ⚠ NO BUYING INTENT FROM THE API. Apollo's documented enrichment answers do
// not carry intent scores; they come in the CSV EXPORT (Primary/Secondary Intent
// Topic and Score), and only once intent topics are chosen in Apollo's
// settings. So intent arrives with the import, not from here.
//
// ⚠ THE KEY IS A SECRET: config.php's 'apollo_api_key', never in git, never
// echoed. Only the background worker (cron_crm.php) calls this file, so a
// slow Apollo never holds a page open.

const APOLLO_API = 'https://api.apollo.io/api/v1/';

function apollo_configured(): bool {
    global $config;
    return trim((string)($config['apollo_api_key'] ?? '')) !== '';
}

/**
 * One call. Returns the decoded answer.
 * @throws RuntimeException with Apollo's own reason
 */
/**
 * Query string the way Apollo reads it: a list as name[]=a&name[]=b (Apollo's
 * docs write person_titles[]). PHP's http_build_query() would write
 * name[0]=a&name[1]=b, which Apollo's servers read as a map, not a list.
 */
function apollo_query(array $query): string {
    $out = [];
    foreach ($query as $k => $v) {
        if (is_array($v)) {
            foreach ($v as $x) $out[] = rawurlencode($k) . '[]=' . rawurlencode((string)$x);
        } else {
            // A key such as revenue_range[min] keeps its brackets, as Apollo's docs write it.
            $out[] = str_replace(['%5B', '%5D'], ['[', ']'], rawurlencode($k)) . '=' . rawurlencode(is_bool($v) ? ($v ? 'true' : 'false') : (string)$v);
        }
    }
    return implode('&', $out);
}

function apollo_call(string $method, string $path, array $query = []): array {
    global $config;
    if (!apollo_configured()) throw new RuntimeException('No Apollo API key in config.php yet.');
    $url = APOLLO_API . $path . ($query ? '?' . apollo_query($query) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Cache-Control: no-cache',
            'accept: application/json',
            'x-api-key: ' . trim((string)$config['apollo_api_key']),
        ],
        CURLOPT_POSTFIELDS     => $method === 'POST' ? '{}' : null,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Could not reach Apollo: ' . $err);
    $body = json_decode((string)$raw, true);
    if ($code === 401 || $code === 403) {
        throw new RuntimeException('Apollo refused the key (HTTP ' . $code . '). Check apollo_api_key in config.php, and that the plan includes API access.');
    }
    if ($code === 429) throw new RuntimeException('Apollo says too many requests for now; it will be tried again.');
    if ($code === 404) return ['_not_found' => true];
    if ($code < 200 || $code >= 300 || !is_array($body)) {
        $why = is_array($body) ? ($body['error'] ?? $body['message'] ?? '') : '';
        throw new RuntimeException('Apollo answered HTTP ' . $code . ($why ? ': ' . (is_string($why) ? $why : json_encode($why)) : '.'));
    }
    return $body;
}

/**
 * Who this person is now. $who has any of: id (Apollo person id), name,
 * domain, organization_name, email, linkedin_url. With $phones, Apollo also
 * starts a phone look-up and the answer's 'request_id' is what to poll.
 *
 * Returns ['person' => array|null, 'request_id' => string, 'phone_status' => string, 'credits' => int].
 */
function apollo_person(array $who, bool $phones = false): array {
    $q = [];
    foreach (['id', 'name', 'first_name', 'last_name', 'domain', 'organization_name', 'email', 'linkedin_url'] as $k) {
        if (trim((string)($who[$k] ?? '')) !== '') $q[$k] = trim((string)$who[$k]);
    }
    if (!$q) throw new RuntimeException('Nothing to look this person up by (no Apollo id, name or email).');
    if ($phones) { $q['reveal_phone_number'] = 'true'; $q['poll_only'] = 'true'; }
    $a = apollo_call('POST', 'people/match', $q);
    $p = $a['person'] ?? null;
    $conf = strtolower((string)($p['match_confidence'] ?? ''));
    if (!is_array($p) || $conf === 'none') return ['person' => null, 'request_id' => '', 'phone_status' => '', 'credits' => 0];
    return [
        'person' => $p,
        'request_id' => (string)($a['request_id_str'] ?? ''),
        'phone_status' => (string)($a['phone_enrichment']['status'] ?? ''),
        'credits' => 1,
    ];
}

/**
 * Every phone number anywhere in an Apollo answer, as [['number' => ..., 'type' =>
 * 'mobile' / 'work_direct' / 'work_hq' / ...]]. Apollo puts them on
 * person.contact.phone_numbers in a match, and in the polled result in a shape
 * its docs do not spell out, so this looks for the number objects themselves
 * (anything with a raw_number or sanitized_number) wherever they are.
 */
function apollo_phones_in(array $a): array {
    $out = []; $seen = [];
    $walk = function ($node) use (&$walk, &$out, &$seen) {
        if (!is_array($node)) return;
        $num = (string)($node['sanitized_number'] ?? $node['raw_number'] ?? '');
        if ($num !== '' && !is_array($node['sanitized_number'] ?? null)) {
            if (!isset($seen[$num])) {
                $seen[$num] = true;
                $out[] = ['number' => $num, 'type' => strtolower((string)($node['type'] ?? $node['type_cd'] ?? ''))];
            }
            return;
        }
        foreach ($node as $v) $walk($v);
    };
    $walk($a);
    return $out;
}

/**
 * The phones of a pending look-up: null while Apollo is still working on it,
 * [] when it has nothing, else the numbers (apollo_phones_in()).
 */
function apollo_phone_result(string $requestId): ?array {
    $a = apollo_call('GET', 'webhook_result/' . rawurlencode($requestId));
    if (!empty($a['_not_found'])) return [];
    $status = strtolower((string)($a['status'] ?? $a['phone_enrichment']['status'] ?? ''));
    if (in_array($status, ['pending', 'in_progress', 'processing', 'queued'], true)) return null;
    return apollo_phones_in($a);
}

/** The person's current job, from Apollo's answer: [company, title, domain]. */
function apollo_current_job(array $p): array {
    foreach ((array)($p['employment_history'] ?? []) as $e) {
        if (!empty($e['current'])) {
            return [(string)($e['organization_name'] ?? ''), (string)($e['title'] ?? ''), ''];
        }
    }
    $org = (array)($p['organization'] ?? []);
    return [(string)($org['name'] ?? ''), (string)($p['title'] ?? ''), (string)($org['primary_domain'] ?? '')];
}

/**
 * Is "Wildlife Studios" the same company as "Wildlife Studios Inc."? A loose
 * match on the name's words, so a suffix or a "The" does not read as someone
 * having moved. The Apollo account id is checked first when both sides have one.
 */
function apollo_same_company(string $a, string $b): bool {
    $norm = function (string $s): string {
        $s = mb_strtolower($s);
        $s = preg_replace('/\b(inc|llc|ltd|limited|corp|corporation|co|gmbh|s\.?a|plc|the|studios?|games|entertainment|interactive)\b\.?/u', ' ', $s);
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s));
    };
    $x = $norm($a); $y = $norm($b);
    if ($x === '' || $y === '') return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    return $x === $y || str_starts_with($x, $y . ' ') || str_starts_with($y, $x . ' ');
}
