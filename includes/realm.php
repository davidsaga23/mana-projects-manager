<?php
// The Realm — the studio as a village you can walk around (migration 081).
//
// David, 2026-11-12: "an epic fantasy office space where we can hang out, visit
// other artist's offices, request meetings so they open up a voice chat." This
// file is STAGE 1 of that: the village, who is in it, how each door stands and
// what each character wears. Chat, voice, mana and the Slack bridge are later
// stages and none of it is here.
//
// What was settled that day, and is relied on below:
//   * ONE VILLAGE. Everybody's house is in the same place whatever shows they
//     are on ("If a person is in 2 or more different projects where is their
//     office going to be? I think they should stay in one place only").
//   * A SHOW IS LANDSCAPE, not a neighbourhood ("mountains, valley, forest ...
//     I don't think we'll ever have more than 5 projects at the same time"), and
//     land with no show on it is drawn as inactive.
//   * A CHARACTER ON THE MAP MEANS THAT PERSON IS ONLINE. Resting after 25
//     minutes without touching the page (David's number), away once the page is
//     closed.
//   * OTHERS SEE WHERE YOU ARRIVED, never the walk ("Let's start only where they
//     have arrived"). So the only thing stored about movement is `place`.
//     CHANGED BY DAVID ON 2026-11-13: "let's make see other people walk a feature
//     across the board". Since migration 087 the spot a character is standing on
//     is stored too (`spot_x`, `spot_y`), see "where a character stands" below.
//     `place` and `inside` still decide everything that is ALLOWED.
//   * THREE DOORS: open (walk in), ajar (knock, which arrives with voice),
//     sealed (leave them be).
//
// ⚠ IT IS ALWAYS THE REAL LOGIN, NEVER A PREVIEWED ONE. Every function here
// takes the user id from realm_user_id(), which reads the session's own
// account. "View as Renata" must not make Renata appear at her door when she is
// not there, so the page and the API both refuse to run inside a preview.
//
// ⚠ NOTHING HERE TOUCHES MONEY. No rate, budget or invoice is read, and the
// finance connection is never opened.

// Voice (migration 085) has its own file; the map needs it to say who is talking.
require_once __DIR__ . '/realm_voice.php';
// The merchant (migration 092): what can be bought, and what each person owns.
// Only a list and a few small functions; nothing runs when it is loaded.
require_once __DIR__ . '/realm_shop.php';
// Giving and swapping what was bought (the same migration).
require_once __DIR__ . '/realm_trade.php';
// Each show's sky over its land (no migration): weather and fireworks, read from Anima.
require_once __DIR__ . '/realm_weather.php';
// Status messages and lunch in the Diner (migration 099, David 2026-11-16).
require_once __DIR__ . '/realm_status.php';
// Birthdays (migration 100): whose house is decorated today. Pure, never throws.
require_once __DIR__ . '/birthday.php';
// episode_task_label(): an episode's task is named by its episode (2026-12-14). Pure.
require_once __DIR__ . '/episodes.php';

/** How many plots the village has. Must match the plots assets/realm.js lays out. */
const REALM_SLOTS = 26;
/** A heartbeat older than this many seconds means the page is closed. */
const REALM_ONLINE_SECONDS = 90;
/** David, 2026-11-12: "25 min" before somebody shows as resting. */
const REALM_IDLE_MINUTES = 25;

const REALM_DOORS  = ['open', 'ajar', 'sealed'];
const REALM_KINDS  = ['study', 'tower', 'forge'];
const REALM_CLOAKS = ['candle', 'mana', 'spell', 'ember', 'violet', 'rose', 'teal'];
const REALM_HATS   = ['none', 'hat', 'hood'];
const REALM_PETS   = ['none', 'owl', 'cat'];
/** The five pieces of landscape, in the order a new show takes them. */
const REALM_LANDS  = ['peaks', 'wood', 'ash', 'lake', 'moor'];

/** Have the tables arrived (migration 081)? Asked once per request; never throws. */
function realm_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->query('SELECT 1 FROM realm_people LIMIT 1');
        $pdo->query('SELECT 1 FROM realm_lands LIMIT 1');
        return $ok = true;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

/** The account that is really logged in. Never the previewed one: see the note at the top. */
function realm_user_id(): int {
    return (int)($_SESSION['user_id'] ?? 0);
}

/**
 * Somebody opened the Realm. Give them a row and a plot if they have none, and
 * stand them at their own door: wherever they were yesterday, they arrive home.
 *
 * The plot is the lowest free number. Two people arriving in the same second
 * could both pick it, so the UNIQUE key decides and the loser simply tries the
 * next one. Never throws: a village that is full leaves house_slot NULL, and
 * that person sees the map but has no house until a plot is added.
 */
function realm_enter(PDO $pdo, int $uid): void {
    if ($uid <= 0) return;
    try {
        $pdo->prepare('INSERT IGNORE INTO realm_people (user_id, house_kind, cloak, created_at) VALUES (?, ?, ?, NOW())')
            ->execute([$uid, REALM_KINDS[$uid % count(REALM_KINDS)], REALM_CLOAKS[$uid % count(REALM_CLOAKS)]]);
        $pdo->prepare('UPDATE realm_people SET place = ?, inside = 0,' . realm_spot_reset($pdo) . ' last_ping = NOW(), last_active = NOW() WHERE user_id = ?')
            ->execute(['user:' . $uid, $uid]);
        // Somebody whose status is Lunch (migration 099) arrives at the Diner
        // instead, inside, as setting it put them there. An expired lunch was
        // cleared by the sweep first and leaves them at home.
        if (realm_status_ready($pdo)) {
            realm_status_sweep($pdo);
            $pdo->prepare("UPDATE realm_people SET place = 'diner', inside = 1 WHERE user_id = ? AND status_kind = 'lunch'")->execute([$uid]);
        }

        realm_give_house($pdo, $uid);
    } catch (Throwable $e) {
        // The page still draws; it says the person has no house yet.
    }
}

/**
 * Give $uid the first free plot, if they have a realm_people row and no plot yet.
 * Taken out of realm_enter() so realm_seat_everyone() can use it too. Never throws.
 */
function realm_give_house(PDO $pdo, int $uid): void {
    try {
        $q = $pdo->prepare('SELECT house_slot FROM realm_people WHERE user_id = ?');
        $q->execute([$uid]);
        if ($q->fetchColumn() !== null) return;

        for ($try = 0; $try < 4; $try++) {
            $taken = array_map('intval', $pdo->query('SELECT house_slot FROM realm_people WHERE house_slot IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
            $free = null;
            for ($s = 0; $s < REALM_SLOTS; $s++) {
                if (!in_array($s, $taken, true)) { $free = $s; break; }
            }
            if ($free === null) return;
            try {
                $pdo->prepare('UPDATE realm_people SET house_slot = ? WHERE user_id = ? AND house_slot IS NULL')
                    ->execute([$free, $uid]);
                return;
            } catch (PDOException $e) {
                // Somebody took that plot between the read and the write. Look again.
            }
        }
    } catch (Throwable $e) {
        // The page still draws; it says the person has no house yet.
    }
}

/**
 * EVERYBODY WITH AN ACTIVE LOGIN LIVES IN THE VILLAGE (David, 2026-11-17: "let's also list in the
 * people's section in realm all the people with active users that can be DM in realm, that includes
 * Tim, Jorik, Junior, Diego and Angelys").
 *
 * A person used to get their row, and their house, the first time THEY opened the Realm
 * (realm_enter()). Until then they were missing from People, had no house on the map, and could not
 * be sent a raven, because a raven needs the other end to live in the Realm
 * (realm_channel_access()). Now, whenever anybody opens the Realm, every active login that may see
 * it gets a row and a plot: they show in People as away, their house stands unlit with its door
 * open, and a raven can be left for them, which their bell and the Realm button's count announce.
 *
 *   * WHO: active users (`users.active = 1`), not clients, and only those the `realm` switch is on
 *     for (feature_for_user(): somebody switched off on Users, Access stays out).
 *   * NOTHING ELSE CHANGES FOR THEM: no ping, so they are away; their look is the same default
 *     realm_enter() gives (house and cloak from their id), which they can change on their first visit.
 *   * CHEAP: called when the Realm page is opened, not on the heartbeat. One query lists who is
 *     missing; usually nobody is, and nothing is written.
 *   * If the village's REALM_SLOTS plots run out, the people left over have a row but no house, and
 *     the page's existing note ("Every plot in the village is taken") covers them.
 * Never throws.
 */
function realm_seat_everyone(PDO $pdo): void {
    try {
        $rows = $pdo->query("SELECT u.id, u.role FROM users u
                          LEFT JOIN realm_people rp ON rp.user_id = u.id
                              WHERE u.active = 1 AND u.role <> 'client' AND (rp.user_id IS NULL OR rp.house_slot IS NULL)
                           ORDER BY u.id")->fetchAll();
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            if (function_exists('feature_for_user') && !feature_for_user('realm', $id, (string)$r['role'])) continue;
            $pdo->prepare('INSERT IGNORE INTO realm_people (user_id, house_kind, cloak, created_at) VALUES (?, ?, ?, NOW())')
                ->execute([$id, REALM_KINDS[$id % count(REALM_KINDS)], REALM_CLOAKS[$id % count(REALM_CLOAKS)]]);
            realm_give_house($pdo, $id);
        }
    } catch (Throwable $e) {
        // The village is drawn with whoever already lives in it.
    }
}

/**
 * Match the five lands to the shows that are active right now. A show that is no
 * longer active gives its land back; a newly active one takes the first free
 * land. The Studio is not a show and never takes one.
 *
 * Called when somebody opens the page, not on every heartbeat: a show changes
 * status a few times a year.
 */
function realm_sync_lands(PDO $pdo): void {
    try {
        $extra = function_exists('studio_exclude_sql') ? studio_exclude_sql($pdo, 'p') : '';
        $active = array_map('intval', $pdo->query("SELECT p.id FROM projects p WHERE p.status = 'active'" . $extra . ' ORDER BY p.id')->fetchAll(PDO::FETCH_COLUMN));
        $claims = [];
        foreach ($pdo->query('SELECT land, project_id FROM realm_lands') as $r) {
            $claims[(string)$r['land']] = (int)$r['project_id'];
        }
        foreach ($claims as $land => $pid) {
            if (!in_array($pid, $active, true) || !in_array($land, REALM_LANDS, true)) {
                $pdo->prepare('DELETE FROM realm_lands WHERE land = ?')->execute([$land]);
                unset($claims[$land]);
            }
        }
        foreach ($active as $pid) {
            if (in_array($pid, $claims, true)) continue;
            foreach (REALM_LANDS as $land) {
                if (isset($claims[$land])) continue;
                $pdo->prepare('INSERT IGNORE INTO realm_lands (land, project_id, claimed_at) VALUES (?, ?, NOW())')->execute([$land, $pid]);
                $claims[$land] = $pid;
                break;
            }
        }
    } catch (Throwable $e) {
        // The map draws every land as unclaimed rather than failing.
    }
}

/**
 * The five lands and the show on each, for the person asking.
 *
 * ⚠ A SHOW'S NAME IS ONLY GIVEN TO SOMEBODY WHO MAY SEE THAT SHOW. Since
 * 2026-11-04 a scoped account only sees the shows it is staffed on, and the map
 * must not become the one place that rule leaks. Everybody sees that the land
 * is taken; only people on the show see by what.
 */
function realm_lands(PDO $pdo): array {
    $out = [];
    foreach (REALM_LANDS as $land) $out[$land] = ['land' => $land, 'claimed' => false, 'name' => '', 'project_id' => 0];
    try {
        $rows = $pdo->query('SELECT l.land, p.id, p.name FROM realm_lands l JOIN projects p ON p.id = l.project_id')->fetchAll();
        foreach ($rows as $r) {
            $land = (string)$r['land'];
            if (!isset($out[$land])) continue;
            $mine = function_exists('may_see_project') ? may_see_project($pdo, (int)$r['id']) : true;
            $out[$land] = ['land' => $land, 'claimed' => true,
                           'name' => $mine ? (string)$r['name'] : 'Another show',
                           'project_id' => $mine ? (int)$r['id'] : 0];
        }
    } catch (Throwable $e) {
        // Unclaimed, as above.
    }
    return array_values($out);
}

/** The heartbeat. $active says the person touched the page since the last one. */
function realm_ping(PDO $pdo, int $uid, bool $active): void {
    try {
        $pdo->prepare('UPDATE realm_people SET last_ping = NOW(), last_active = IF(?, NOW(), last_active) WHERE user_id = ?')
            ->execute([$active ? 1 : 0, $uid]);
    } catch (Throwable $e) {
        // A missed heartbeat shows the person as away a little early; the next one corrects it.
    }
}

/** Set your own door. Returns '' when saved, or the sentence to show. */
function realm_set_door(PDO $pdo, int $uid, string $door): string {
    if (!in_array($door, REALM_DOORS, true)) return 'That is not a way a door can stand.';
    $pdo->prepare('UPDATE realm_people SET door = ?, last_active = NOW() WHERE user_id = ?')->execute([$door, $uid]);
    return '';
}

/** Set what your own character wears and which kind of house you have. Unknown values are ignored. */
function realm_set_look(PDO $pdo, int $uid, array $in): string {
    $set = [];
    $args = [];
    // What the merchant sells is worn only by somebody who owns it (migration
    // 092, includes/realm_shop.php). ⚠ CHECKED HERE, not only on the screen:
    // "Your character" lets a thing be tried on, and this is what stops it
    // being saved. One refused piece refuses the whole change, so the person
    // is told instead of finding half of it applied.
    $owned = null;
    foreach (['cloak' => REALM_CLOAKS, 'hat' => REALM_HATS, 'pet' => REALM_PETS, 'house_kind' => REALM_KINDS] as $col => $allowed) {
        $v = (string)($in[$col] ?? '');
        if ($v === '') continue;
        if (in_array($v, $allowed, true)) { $set[] = $col . ' = ?'; $args[] = $v; continue; }
        if (isset(REALM_SHOP[$v]) && REALM_SHOP[$v][0] === $col) {
            if ($owned === null) $owned = realm_owned($pdo, $uid);
            if (!in_array($v, $owned, true)) {
                return ucfirst(REALM_SHOP_NAMES[$v] ?? 'that') . ' is not yours yet. The merchant in the Tavern sells it for ' . (int)REALM_SHOP[$v][1] . ' coins.';
            }
            $set[] = $col . ' = ?'; $args[] = $v;
        }
    }
    if (!$set) return 'Nothing to change.';
    $args[] = $uid;
    $pdo->prepare('UPDATE realm_people SET ' . implode(', ', $set) . ', last_active = NOW() WHERE user_id = ?')->execute($args);
    return '';
}

/**
 * Your character arrived somewhere. $place is 'tavern', 'council', 'diner',
 * 'land:<name>' or 'user:<id>'; $inside says whether you went in or stopped at the door.
 *
 * ⚠ THE DOOR IS CHECKED HERE, not only on the screen: going INSIDE somebody
 * else's house needs their door open and them at home. Standing outside is
 * always allowed. Your own house is always yours to enter.
 */
function realm_arrive(PDO $pdo, int $uid, string $place, bool $inside): string {
    if ($place === 'tavern' || $place === 'council' || $place === 'diner') {
        // Always open. The Diner (David, 2026-11-16) is where lunch is eaten;
        // anybody may walk in, as into the Tavern.
    } elseif (strpos($place, 'land:') === 0) {
        $land = substr($place, 5);
        $q = $pdo->prepare('SELECT 1 FROM realm_lands WHERE land = ?');
        $q->execute([$land]);
        if (!in_array($land, REALM_LANDS, true) || !$q->fetchColumn()) return 'No show has made camp there.';
    } elseif (preg_match('/^user:(\d+)$/', $place, $m) === 1) {
        $owner = (int)$m[1];
        $q = $pdo->prepare('SELECT door, house_slot, TIMESTAMPDIFF(SECOND, last_ping, NOW()) AS age FROM realm_people WHERE user_id = ?');
        $q->execute([$owner]);
        $row = $q->fetch();
        if (!$row || $row['house_slot'] === null) return 'Nobody lives there.';
        if ($inside && $owner !== $uid) {
            if ($row['age'] === null || (int)$row['age'] > REALM_ONLINE_SECONDS) return 'Nobody is home.';
            if ($row['door'] === 'sealed') return 'That door is sealed. They are not to be disturbed.';
            // Ajar: only somebody the owner has just let in (migration 084).
            if ($row['door'] !== 'open' && !realm_has_pass($pdo, $uid, $owner)) return 'That door is ajar. Knock, and wait to be let in.';
        }
    } else {
        return 'That is not a place in the Realm.';
    }
    // Arriving forgets the spot: at a building you stand where the map puts
    // you, and in a room you come in at the door, until you walk again.
    $pdo->prepare('UPDATE realm_people SET place = ?, inside = ?,' . realm_spot_reset($pdo) . ' last_ping = NOW(), last_active = NOW() WHERE user_id = ?')
        ->execute([$place, $inside ? 1 : 0, $uid]);
    return '';
}

// ---- where a character stands (migration 087) ---------------------------------
// David, 2026-11-13: "let's also have the option for the avatars to move freely
// inside each house", and then, asked whether the others should see it: "Yes",
// and "let's make see other people walk a feature across the board". So it is
// stored for the village map as well as for the rooms.
//
// One spot per person, in the units of wherever they are: the room's own
// (240 by 160) while `inside` is 1, the map's (1600 by 1000) while it is 0.
// NULL means "has not walked since arriving", and the screen then stands them
// where it always did.
//
// ⚠ A SPOT IS FOR SHOW AND GRANTS NOTHING. Knocking, going inside, voice and
// whatever comes later (praise, trades) are decided by `place` and `inside`
// alone, as before; David kept "in the same room" as the rule that day. So a
// made-up spot can only draw the sender's own character somewhere odd, and it
// is still held to the floor of the room or the edges of the map.
//
// ⚠ THE LOAD, which is why David's first answer (2026-11-12) was "only where
// they have arrived". The hosting cannot hold a connection open, so a spot is
// sent by the walker (when they stop, and at most every 2 seconds on the way,
// assets/realm.js) and read by the others on requests they ALREADY make: the
// unread counts, an open conversation, the voice beat, the heartbeat. Nothing
// here adds a request of its own for reading.

/** The floor of a room and the walkable edges of the map. Must match FLOOR and keyTick() in assets/realm.js. */
const REALM_ROOM_FLOOR = [18, 222, 58, 148];
const REALM_MAP_EDGES  = [20, 1580, 40, 990];

/** Has migration 087 arrived? Asked once per request; never throws. */
function realm_spots_ready(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->query('SELECT spot_x, spot_y FROM realm_people LIMIT 1');
        return $ok = true;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

/** The piece of an UPDATE that forgets the spot; empty until migration 087 has run. */
function realm_spot_reset(PDO $pdo): string {
    return realm_spots_ready($pdo) ? ' spot_x = NULL, spot_y = NULL,' : '';
}

/**
 * The asker is standing at $x,$y. Their OWN row only, and only a spot that is
 * on the floor of a room (when they are inside one) or within the map (when
 * they are not): the row itself says which, in the WHERE. Anything else is
 * dropped without a word, since a spot is never worth an error on the screen.
 */
function realm_stand(PDO $pdo, int $uid, int $x, int $y): void {
    if (!realm_spots_ready($pdo)) return;
    try {
        [$rx0, $rx1, $ry0, $ry1] = REALM_ROOM_FLOOR;
        [$mx0, $mx1, $my0, $my1] = REALM_MAP_EDGES;
        $pdo->prepare('UPDATE realm_people SET spot_x = ?, spot_y = ?
                        WHERE user_id = ?
                          AND ((inside = 1 AND ? BETWEEN ? AND ? AND ? BETWEEN ? AND ?)
                            OR (inside = 0 AND ? BETWEEN ? AND ? AND ? BETWEEN ? AND ?))')
            ->execute([$x, $y, $uid, $x, $rx0, $rx1, $y, $ry0, $ry1, $x, $mx0, $mx1, $y, $my0, $my1]);
    } catch (Throwable $e) {
        // The next one corrects it.
    }
}

/**
 * Where the people the asker can SEE are standing:
 *   at   the room the asker is inside, or '' when they are out on the map, so
 *        the page can drop an answer that crossed with them going through a door
 *   who  [[user id, x, y, place], ...]; x and y are null for somebody who has
 *        not walked since they arrived
 * Somebody inside a room sees the others in that same room; somebody out on the
 * map sees the others out on the map. Only people whose page is open. `place`
 * is sent so that somebody arriving at a building, or walking into the room, is
 * seen within seconds rather than at the next 25-second heartbeat: it is what
 * the map already shows everybody, only sooner.
 * Null until migration 087 has run, so the screen knows to stand people where
 * it always did. Never throws.
 */
function realm_spots(PDO $pdo, int $uid): ?array {
    if (!realm_spots_ready($pdo)) return null;
    $out = ['at' => '', 'who' => []];
    try {
        $q = $pdo->prepare('SELECT place, inside FROM realm_people WHERE user_id = ?');
        $q->execute([$uid]);
        $me = $q->fetch();
        if (!$me) return $out;
        $inside = (int)$me['inside'] === 1;
        $out['at'] = $inside ? (string)$me['place'] : '';
        $q = $pdo->prepare('SELECT user_id, spot_x, spot_y, place
                              FROM realm_people
                             WHERE user_id <> ? AND inside = ? AND (? = 0 OR place = ?)
                               AND house_slot IS NOT NULL
                               AND last_ping > DATE_SUB(NOW(), INTERVAL ' . REALM_ONLINE_SECONDS . ' SECOND)
                          ORDER BY user_id');
        $q->execute([$uid, $inside ? 1 : 0, $inside ? 1 : 0, (string)$me['place']]);
        foreach ($q->fetchAll() as $r) {
            $walked = $r['spot_x'] !== null && $r['spot_y'] !== null;
            $out['who'][] = [(int)$r['user_id'], $walked ? (int)$r['spot_x'] : null, $walked ? (int)$r['spot_y'] : null, (string)$r['place']];
        }
    } catch (Throwable $e) {
        // Nobody moves for a moment; the next answer corrects it.
    }
    return $out;
}

// ---- what somebody is working on --------------------------------------------
// David, 2026-11-13: point at a character on the map, or in a room, to see the
// task they have the clock running on. Asked how far that goes, he chose
// "Everyone in the Realm" (every person in the Realm sees everybody's), and,
// when nobody's clock is running, "Just their name".
//
// ⚠ READ ONLY. This reads Anima's one timer (time_timers, migrations 043 and
// 048: one row per person, the clock My tasks and the focus desk start) and
// today's time log. It never writes either: a look at somebody is not a reason
// to touch their hours.
//
// ⚠ NO NEW POLLING. It rides on the state the heartbeat already fetches, so it
// is as fresh as the characters' positions (25 s); the page counts the minutes
// on between two heartbeats.

/**
 * The clock running for each person, keyed by crew id.
 *
 * Each value:
 *   title  the step and the shot or asset ('Lighting, FCM_sh020'), or the card's title
 *   show   the project's name
 *   mins   minutes on that task today: what is already logged today, plus the
 *          clock now running if it counts (a plain timer or a focus block; a
 *          break is not work and logs nothing)
 *   tick   true when the page should keep adding minutes to `mins`
 *   brk    'Short break' / 'Long break' during a Pomodoro break, else ''
 *   link   where Anima shows it: the task in Spell, or the card. Anima's own
 *          page decides what the viewer may see there.
 *
 * An empty list on a database without timers, or if anything fails: the map
 * then shows names only, as it did before.
 */
function realm_clocks(PDO $pdo): array {
    $out = [];
    try {
        if (!function_exists('column_exists') || !column_exists($pdo, 'time_timers', 'crew_id')) return [];
        $phase = column_exists($pdo, 'time_timers', 'phase');
        $rows = $pdo->query(
            'SELECT t.crew_id, t.progress_id, t.ticket_id, t.project_id, ' . ($phase ? 't.phase' : 'NULL') . ' AS phase,
                    TIMESTAMPDIFF(SECOND, t.started_at, NOW()) AS run_s,
                    p.name AS project_name, pr.step_id, pr.item_key, ps.name AS step_name,
                    s.episode, s.shot_code, a.name AS asset_name, tk.title AS ticket_title
               FROM time_timers t
               JOIN projects p ON p.id = t.project_id
          LEFT JOIN progress pr ON pr.id = t.progress_id
          LEFT JOIN pipeline_steps ps ON ps.id = pr.step_id
          LEFT JOIN shots  s ON s.id = pr.shot_id
          LEFT JOIN assets a ON a.id = pr.asset_id
          LEFT JOIN tickets tk ON tk.id = t.ticket_id'
        )->fetchAll();
        if (!$rows) return [];
        // Today's logged minutes per person and task, in its own try: a missing
        // or odd time log still leaves the task itself to show.
        $today = [];
        try {
            foreach ($pdo->query('SELECT crew_id, progress_id, ticket_id, SUM(minutes) AS m
                                    FROM time_logs WHERE log_date = CURDATE()
                                GROUP BY crew_id, progress_id, ticket_id') as $l) {
                $k = (int)$l['crew_id'] . ':' . ($l['progress_id'] !== null ? 'p' . (int)$l['progress_id'] : 't' . (int)$l['ticket_id']);
                $today[$k] = (int)$l['m'];
            }
        } catch (Throwable $e) {
            $today = [];
        }
        foreach ($rows as $r) {
            $crew = (int)$r['crew_id'];
            $isTask = $r['progress_id'] !== null;
            if ($isTask) {
                $what = (string)($r['shot_code'] ?? '') !== ''
                    ? shot_label_safe($r['episode'], $r['shot_code'])
                    : (string)($r['asset_name'] ?? '');
                if ($what === '') $what = episode_task_label($r['item_key'] ?? null);
                $title = trim((string)$r['step_name'] . ($what !== '' ? ', ' . $what : ''));
                $link = 'spell.php?project=' . (int)$r['project_id']
                      . '&open=' . rawurlencode((int)$r['step_id'] . ':' . (string)$r['item_key']);
            } else {
                $title = (string)($r['ticket_title'] ?? '');
                $link = $r['ticket_id'] !== null ? 'ticket.php?id=' . (int)$r['ticket_id'] : '';
            }
            $ph = (string)($r['phase'] ?? '');
            $brk = $ph === 'short_break' ? 'Short break' : ($ph === 'long_break' ? 'Long break' : '');
            $run = $brk === '' ? max(0, (int)$r['run_s']) : 0;
            $k = $crew . ':' . ($isTask ? 'p' . (int)$r['progress_id'] : 't' . (int)$r['ticket_id']);
            $out[$crew] = [
                'title' => $title !== '' ? $title : 'A task',
                'show'  => (string)$r['project_name'],
                'mins'  => (int)($today[$k] ?? 0) + intdiv($run, 60),
                'tick'  => $brk === '',
                'brk'   => $brk,
                'link'  => $link,
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/** shot_label() (includes/functions.php) when it is loaded, the same words otherwise. */
function shot_label_safe($episode, $shotCode): string {
    if (function_exists('shot_label')) return shot_label($episode, $shotCode);
    $ep = trim((string)$episode); $sh = trim((string)$shotCode);
    return $sh === '' ? '' : ($ep !== '' ? $ep . '_' . $sh : $sh);
}

/**
 * Everything the map draws: every person with a house, and the five lands.
 *
 * A person is 'online' (heartbeat fresh, touched the page lately), 'idle'
 * (heartbeat fresh, nothing touched for REALM_IDLE_MINUTES) or 'away'. Somebody
 * away is reported at home and outside, whatever was last stored: a closed page
 * cannot be standing in the tavern.
 *
 * `focus` is true while that person's Pomodoro is in a focus phase, read from
 * the timer Anima already runs (migrations 043 and 048). Nothing is written to
 * it. `voice` is true while they are in the voice chat of the room they are
 * inside, and `muted` while their microphone is off there (migration 085). Clients and switched-off accounts are never listed.
 * `work` is the task their clock is running on (realm_clocks()), or null.
 * `birthday_today` is true on the day their birthday is celebrated (migration 100).
 */
function realm_state(PDO $pdo, int $uid): array {
    $people = [];
    $clocks = realm_clocks($pdo);
    // Statuses that ran out are cleared, and lunchers sent back, before anybody is read (migration 099).
    realm_status_sweep($pdo);
    $status = realm_status_ready($pdo);
    // Whose birthday is celebrated today (includes/birthday.php). Only this yes
    // or no leaves the server, and only on the day: never the date itself.
    $bdays = birthdays_today($pdo);
    try {
        $timer = function_exists('column_exists') && column_exists($pdo, 'time_timers', 'phase');
        // In voice (migration 085): a fresh voice row that names the room the person is in.
        $voice = realm_voice_available($pdo);
        $sql = 'SELECT rp.user_id, rp.house_slot, rp.house_kind, rp.door, rp.place, rp.inside, rp.cloak, rp.hat, rp.pet,' . ($status ? '
                       rp.status_kind, rp.status_emoji, rp.status_text, rp.status_from,
                       IF(rp.status_until IS NULL, NULL, TIMESTAMPDIFF(SECOND, NOW(), rp.status_until)) AS status_left,' : '') . '
                       TIMESTAMPDIFF(SECOND, rp.last_ping, NOW()) AS ping_age,
                       TIMESTAMPDIFF(MINUTE, rp.last_active, NOW()) AS idle_min,
                       u.display_name, u.username, u.crew_id AS crew_ref, c.name AS crew_name, ' . ($timer ? 't.phase' : 'NULL') . ' AS phase,
                       ' . ($voice ? 'rv.user_id' : 'NULL') . ' AS v_user, ' . ($voice ? 'rv.muted' : '0') . ' AS v_muted
                  FROM realm_people rp
                  JOIN users u ON u.id = rp.user_id
             LEFT JOIN crew c ON c.id = u.crew_id' . ($timer ? '
             LEFT JOIN time_timers t ON t.crew_id = u.crew_id' : '') . ($voice ? '
             LEFT JOIN realm_voice rv ON rv.user_id = rp.user_id AND rv.place = rp.place
                                     AND rv.last_seen > DATE_SUB(NOW(), INTERVAL ' . REALM_VOICE_SECONDS . ' SECOND)' : '') . "
                 WHERE rp.house_slot IS NOT NULL AND u.active = 1 AND u.role <> 'client'
              ORDER BY rp.house_slot";
        foreach ($pdo->query($sql) as $r) {
            $id = (int)$r['user_id'];
            $here = $r['ping_age'] !== null && (int)$r['ping_age'] <= REALM_ONLINE_SECONDS;
            $state = !$here ? 'away' : (($r['idle_min'] !== null && (int)$r['idle_min'] >= REALM_IDLE_MINUTES) ? 'idle' : 'online');
            $name = trim((string)($r['crew_name'] ?: ($r['display_name'] ?: $r['username'])));
            $talks = $here && (int)$r['inside'] === 1 && $r['v_user'] !== null;
            $people[] = [
                'id'     => $id,
                'name'   => $name,
                'slot'   => (int)$r['house_slot'],
                'kind'   => in_array($r['house_kind'], REALM_KINDS, true) ? (string)$r['house_kind'] : 'study',
                'door'   => in_array($r['door'], REALM_DOORS, true) ? (string)$r['door'] : 'open',
                'state'  => $state,
                'place'  => ($here && (string)$r['place'] !== '') ? (string)$r['place'] : 'user:' . $id,
                'inside' => $here && (int)$r['inside'] === 1,
                'focus'  => $here && (string)$r['phase'] === 'focus',
                'voice'  => $talks,
                'muted'  => $talks && (int)$r['v_muted'] === 1,
                // Free or bought (realm_look_known): it was checked against what they own when it was put on.
                'cloak'  => realm_look_known('cloak', (string)$r['cloak']) ? (string)$r['cloak'] : 'mana',
                'hat'    => realm_look_known('hat', (string)$r['hat']) ? (string)$r['hat'] : 'none',
                'pet'    => realm_look_known('pet', (string)$r['pet']) ? (string)$r['pet'] : 'none',
                'me'     => $id === $uid,
                'work'   => $clocks[(int)$r['crew_ref']] ?? null,
                // "Lunch", "In review until 3" (migration 099): shown whether they are here or away.
                'status' => $status ? realm_status_of($r) : null,
                // David, 2026-11-16: "Their house should be decorated with balloons, and colors so everyone knows."
                'birthday_today' => (int)$r['crew_ref'] > 0 && isset($bdays[(int)$r['crew_ref']]),
            ];
        }
    } catch (Throwable $e) {
        $people = [];
    }
    // Each claimed land carries its sky (includes/realm_weather.php): the same
    // for everybody, worked out at most every REALM_SKY_SECONDS for the studio.
    $lands = realm_lands($pdo);
    $skies = realm_skies($pdo);
    foreach ($lands as &$l) {
        $l['sky'] = ($l['claimed'] && isset($skies[$l['land']])) ? $skies[$l['land']] : realm_sky_none();
        // The show's percentage only for those who may see the show (realm_lands() names it for
        // them and says "Another show" to everybody else, with project_id 0).
        if (empty($l['project_id'])) unset($l['sky']['pct']);
    }
    unset($l);
    return ['ok' => true, 'me' => $uid, 'people' => $people, 'lands' => $lands,
            'idle_minutes' => REALM_IDLE_MINUTES, 'slots' => REALM_SLOTS,
            'knocks' => realm_knock_news($pdo, $uid),
            // Where the people I can see are standing (migration 087); null before it.
            'spots' => realm_spots($pdo, $uid),
            // Voice: has migration 085 run, how many fit at a table, and the
            // address-lookup service the browsers ask (includes/realm_voice.php).
            // `share`: has migration 088 run, so a screen can be shared in a call.
            'voice' => ['ready' => realm_voice_available($pdo), 'cap' => REALM_VOICE_CAP, 'ice' => realm_voice_ice(),
                        'share' => realm_share_available($pdo),
                        // `scribe`: has migration 106 run, so calls are written down and
                        // their notes posted (includes/realm_scribe.php). Only on the pages
                        // that load that file; false anywhere else.
                        'scribe' => function_exists('realm_scribe_available') && realm_scribe_available($pdo)],
            // The status picker's choices, and whether migration 099 has run.
            'statuses' => realm_status_menu($pdo)];
}

// ---- knocking (migration 084) -------------------------------------------------
// David, 2026-11-12: "when a door is ajar, let's open the option to knock".
//
// Somebody standing at an ajar door knocks; the owner sees who it is and answers
// "Let in" or "Not now"; being let in walks the visitor inside. A door that is
// open needs no knock and a sealed one takes none.
//
// ⚠ FACE TO FACE. A knock is only taken from somebody whose character is
// standing at that door (their `place` is that house). It is not a way to ping
// somebody from across the map: that is what a raven is for.
//
// ⚠ THE ANSWER IS THE OWNER'S ALONE. realm_knock_answer() matches the knock to
// the session's own account, so nobody can let themselves in.

/** How long a knock waits for an answer, in seconds. */
const REALM_KNOCK_SECONDS = 120;
/** How long being let in lasts, in minutes. */
const REALM_KNOCK_PASS_MINUTES = 10;

/** Has migration 084 arrived? Asked once per request; never throws. */
function realm_knocks_available(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->query('SELECT 1 FROM realm_knocks LIMIT 1');
        return $ok = true;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

/** Knock on $owner's door. Returns '' when the knock was made, or the sentence to show. */
function realm_knock(PDO $pdo, int $uid, int $owner): string {
    if (!realm_knocks_available($pdo)) return 'Knocking needs a database update first. An administrator opens migrate.php once.';
    if ($owner === $uid) return 'That is your own door.';
    $q = $pdo->prepare('SELECT door, house_slot, TIMESTAMPDIFF(SECOND, last_ping, NOW()) AS age FROM realm_people WHERE user_id = ?');
    $q->execute([$owner]);
    $row = $q->fetch();
    if (!$row || $row['house_slot'] === null) return 'Nobody lives there.';
    if ($row['age'] === null || (int)$row['age'] > REALM_ONLINE_SECONDS) return 'Nobody is home.';
    if ($row['door'] === 'sealed') return 'That door is sealed. They are not to be disturbed.';
    if ($row['door'] === 'open') return 'The door is open. Walk in.';
    $q = $pdo->prepare('SELECT place FROM realm_people WHERE user_id = ?');
    $q->execute([$uid]);
    if ((string)$q->fetchColumn() !== 'user:' . $owner) return 'Walk up to the door first.';
    $pdo->prepare('DELETE FROM realm_knocks WHERE from_user = ? AND to_user = ?')->execute([$uid, $owner]);
    $pdo->prepare("INSERT INTO realm_knocks (from_user, to_user, status, created_at) VALUES (?, ?, 'waiting', NOW())")->execute([$uid, $owner]);
    return '';
}

/** Answer a knock on your own door. Returns '' when answered, or the sentence to show. */
function realm_knock_answer(PDO $pdo, int $uid, int $knockId, bool $let): string {
    if (!realm_knocks_available($pdo)) return 'Knocking needs a database update first.';
    $u = $pdo->prepare("UPDATE realm_knocks SET status = ?, answered_at = NOW() WHERE id = ? AND to_user = ? AND status = 'waiting'");
    $u->execute([$let ? 'in' : 'no', $knockId, $uid]);
    return $u->rowCount() === 1 ? '' : 'That knock has already been answered, or they walked away.';
}

/** Has $owner let $uid in during the last REALM_KNOCK_PASS_MINUTES? Never throws. */
function realm_has_pass(PDO $pdo, int $uid, int $owner): bool {
    if (!realm_knocks_available($pdo)) return false;
    try {
        $q = $pdo->prepare("SELECT 1 FROM realm_knocks WHERE from_user = ? AND to_user = ? AND status = 'in'
                               AND answered_at > DATE_SUB(NOW(), INTERVAL " . REALM_KNOCK_PASS_MINUTES . " MINUTE) LIMIT 1");
        $q->execute([$uid, $owner]);
        return (bool)$q->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * What this person needs to know about knocks right now:
 *   for_me  who is waiting at my door: [{id, from, name}]
 *   mine    my own latest knock: {to, status} where status is waiting, in, no
 *           or gone (nobody answered in time); null when there is nothing recent
 *   ready   false until migration 084 has run
 * Sent with the map, with the unread counts and with every chat answer, so a
 * knock is seen within a few seconds whatever the person is doing in the Realm.
 */
function realm_knock_news(PDO $pdo, int $uid): array {
    $out = ['ready' => realm_knocks_available($pdo), 'for_me' => [], 'mine' => null];
    if (!$out['ready']) return $out;
    try {
        $q = $pdo->prepare("SELECT k.id, k.from_user, u.display_name, u.username, c.name AS crew_name
                              FROM realm_knocks k JOIN users u ON u.id = k.from_user
                         LEFT JOIN crew c ON c.id = u.crew_id
                             WHERE k.to_user = ? AND k.status = 'waiting'
                               AND k.created_at > DATE_SUB(NOW(), INTERVAL " . REALM_KNOCK_SECONDS . " SECOND)
                          ORDER BY k.id");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) {
            $out['for_me'][] = ['id' => (int)$r['id'], 'from' => (int)$r['from_user'],
                                'name' => trim((string)($r['crew_name'] ?: ($r['display_name'] ?: $r['username'])))];
        }
        $q = $pdo->prepare('SELECT to_user, status, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age,
                                   TIMESTAMPDIFF(MINUTE, answered_at, NOW()) AS answered
                              FROM realm_knocks WHERE from_user = ? ORDER BY id DESC LIMIT 1');
        $q->execute([$uid]);
        $m = $q->fetch();
        if ($m) {
            $status = (string)$m['status'];
            if ($status === 'waiting' && (int)$m['age'] > REALM_KNOCK_SECONDS) $status = 'gone';
            $old = $status === 'waiting' ? false
                 : ($status === 'gone' ? (int)$m['age'] > REALM_KNOCK_SECONDS + 60
                                       : (int)$m['answered'] >= REALM_KNOCK_PASS_MINUTES);
            if (!$old) $out['mine'] = ['to' => (int)$m['to_user'], 'status' => $status];
        }
    } catch (Throwable $e) {
        // No news rather than a failed map.
    }
    return $out;
}
