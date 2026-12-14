<?php
// Departments that apply to EPISODES: one task per episode of the show.
//
// David, 2026-12-14: "how can I change the animatic to apply for episodes (one
// animatic per episode)?", then "Yes, build it". Before this an animatic could
// be one task for the whole show ('project', migration 006) or one per shot,
// and neither is how a series is cut: there is one animatic per episode.
//
// ⚠ NO EPISODES TABLE. An episode is a distinct, non-blank `shots.episode`
// value of the show, exactly what the breakdown, the board's Production groups
// and the shot labels already read. A second list of episodes would be one
// more thing to keep in step with the shots, and the first time the two
// disagreed an episode's animatic would hang off nothing.
//
// ⚠ THE ITEM KEY, and why it looks the way it does. Every task is a
// (step_id, item_key) row in `progress`, item_key VARCHAR(20). The existing
// kinds are 's'+shot id, 'a'+asset id and 'p'+project id. An episode key is
//
//     'e' + project id + '-' + the episode, upper-cased, letters and digits only
//     e.g. 'e12-EP01'
//
// and 'e' + project id alone ('e12') for a show with no episodes at all, whose
// one task then covers the whole show the way a 'project' department does.
//
// The project id comes FIRST on purpose: everywhere a key is read with
// `(int)substr($key, 1)`, an 'e' key yields the project id, exactly as a 'p'
// key does, so the "does this belong to this project?" check every endpoint
// already runs for 'p' runs unchanged for 'e'. The episode part is then checked
// against the show's own shots (episode_by_key()).
//
// Normalising ("Ep 01" and "EP-01" make the same key) is deliberate: it keeps
// the key inside 20 characters and inside the characters a URL, a data
// attribute and a CSS selector all take without escaping. A label too long to
// fit is cut and given a 4-character fingerprint, so two long episode names
// that start alike still get two different keys.

/** The longest an item_key may be: progress.item_key is VARCHAR(20). */
const EPISODE_ITEM_KEY_MAX = 20;

/** The migration that adds Episodes, named in the greyed-out option. */
const EPISODE_MIGRATION = '113';

/**
 * Can pipeline_steps.applies_to hold 'episode' yet? False until migration 113
 * has run. Asked once per request.
 *
 * ⚠ CODE SHIPS BEFORE THE MIGRATION RUNS (CLAUDE.md). Saving 'episode' into the
 * old ENUM fails outright under strict mode, or worse, stores '' under a lax
 * one. So the Applies to menus offer Episodes only once this is true, and the
 * save refuses it before then.
 */
function applies_to_episode_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $row = $pdo->query("SHOW COLUMNS FROM pipeline_steps LIKE 'applies_to'")->fetch(PDO::FETCH_ASSOC);
        $type = $row ? (string)($row['Type'] ?? $row['type'] ?? '') : '';
        $ready = stripos($type, "'episode'") !== false;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** The episode part of a key: "Ep 01" → EP01. Never '' for a non-blank label. */
function episode_key_part(string $episode, int $room = EPISODE_ITEM_KEY_MAX): string {
    $raw = trim($episode);
    if ($raw === '') return '';
    $part = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
    // A label written entirely in characters the key cannot carry still needs
    // a key of its own; a fingerprint of it is stable.
    if ($part === '') $part = 'X' . strtoupper(substr(md5($raw), 0, 6));
    if (strlen($part) > $room) {
        $part = substr($part, 0, max(1, $room - 4)) . strtoupper(substr(md5($part), 0, 4));
    }
    return $part;
}

/** The item_key for one episode of a show, or for the whole show when $episode is ''. */
function episode_item_key(int $projectId, string $episode): string {
    $prefix = 'e' . $projectId;
    if (trim($episode) === '') return $prefix;
    $room = EPISODE_ITEM_KEY_MAX - strlen($prefix) - 1;   // less the '-' between
    return $prefix . '-' . episode_key_part($episode, $room);
}

/** Is this an episode key at all? Says nothing about which show it belongs to. */
function is_episode_key(string $itemKey): bool {
    return preg_match('/^e\d+(?:-[A-Z0-9]+)?$/', $itemKey) === 1;
}

/**
 * The episodes of a show, in natural order (EP2 before EP10).
 *
 * Each is ['key', 'label', 'shots' => how many shots it holds]. A show with no
 * episode on any shot gives ONE entry, label '' and the 'e'+id key, so an
 * Episodes department on a single film is one task for the whole thing, which
 * is what a person expects rather than no task at all.
 */
function project_episodes(PDO $pdo, int $projectId): array {
    static $cache = [];
    if (isset($cache[$projectId])) return $cache[$projectId];

    $byKey = [];
    try {
        $q = $pdo->prepare(
            "SELECT TRIM(episode) AS ep, COUNT(*) AS n FROM shots
              WHERE project_id = ? AND episode IS NOT NULL AND TRIM(episode) <> ''
              GROUP BY TRIM(episode)"
        );
        $q->execute([$projectId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $label = (string)$r['ep'];
            $key = episode_item_key($projectId, $label);
            // Two spellings of one episode ("EP01", "ep01") share a key, and so
            // one task; the first spelling seen names it.
            if (isset($byKey[$key])) { $byKey[$key]['shots'] += (int)$r['n']; continue; }
            $byKey[$key] = ['key' => $key, 'label' => $label, 'shots' => (int)$r['n']];
        }
    } catch (PDOException $e) {
        $byKey = [];
    }
    $out = array_values($byKey);
    usort($out, fn($a, $b) => strnatcasecmp($a['label'], $b['label']));
    if (!$out) $out = [['key' => episode_item_key($projectId, ''), 'label' => '', 'shots' => 0]];
    return $cache[$projectId] = $out;
}

/** How many tasks one Episodes department has on this show: never 0. */
function project_episode_count(PDO $pdo, int $projectId): int {
    return count(project_episodes($pdo, $projectId));
}

/**
 * The episode an item key names on this show, or null when it names none: a
 * different show, a typo, or an episode whose shots have all been renamed.
 */
function episode_by_key(PDO $pdo, int $projectId, string $itemKey): ?array {
    if (!is_episode_key($itemKey)) return null;
    foreach (project_episodes($pdo, $projectId) as $ep) {
        if ($ep['key'] === $itemKey) return $ep;
    }
    return null;
}

/** What an episode task's row is called: "EP01", or "Whole show" when there are none. */
function episode_display(array $episode): string {
    return $episode['label'] !== '' ? $episode['label'] : 'Whole show';
}

/**
 * An episode key's own reading of its label, for places that hold only the
 * key and no database handle to spare: 'e12-EP01' → 'EP01'. The label as typed
 * is in project_episodes().
 */
function episode_label_from_key(string $itemKey): string {
    $dash = strpos($itemKey, '-');
    return $dash === false ? 'Whole show' : substr($itemKey, $dash + 1);
}

/**
 * What a task list calls an episode task's item, from its key alone: 'EP01',
 * 'Whole show', or '' for a key that is not an episode's. Lists that name a
 * task as "shot or asset, else the whole project" call this before giving up,
 * so an episode's animatic reads "Animatic, EP01" rather than "Animatic".
 */
function episode_task_label(?string $itemKey): string {
    $k = (string)$itemKey;
    return is_episode_key($k) ? episode_label_from_key($k) : '';
}
