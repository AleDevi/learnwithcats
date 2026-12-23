<?php
// LearnWithCats shared world API.
//
//   GET  index.php?action=world             living cats + recent tombstones
//        (header X-Player: ID marks the player's own cats)
//   POST index.php?action=add               put a player's cats in the world
//   POST index.php?action=litter            record kittens born today
//   POST index.php?action=report            report a cat with a bad name
//   POST index.php?action=home              take one of your own cats home
//   POST index.php?action=back              bring one of your cats back to the square
//
// The server only stores and checks. Age, death and litters are calculated
// from timestamps (js/world/life.js, api/life.php), so no timers are needed.
//
// Anyone can call this API without an account, so it trusts nothing it gets:
// every value is checked against a fixed list or pattern, kittens are worked
// out again by the server, and each internet address has a daily limit.

declare(strict_types=1);

// Never show PHP errors to visitors: they go to the server's error log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/moderation.php';
require __DIR__ . '/life.php';

const MAX_LIVING_PER_PLAYER = 3;
const MAX_LIVING_TOTAL = 200;      // cats put in the square by players
const MAX_LIVING_WITH_KITTENS = 320; // kittens are born until the square holds this many
const MAX_ADDS_PER_DAY = 30;
const MAX_LITTERS = 2;
const REPORTS_TO_HIDE = 3;          // from 3 different internet addresses
const DAY = 86400;
const TOMB_DAYS = 30;
// What one internet address may do in a day. A whole school class can share
// one address, so these are generous; they stop scripts, not players.
const IP_LIMITS = ['add' => 60, 'report' => 30, 'litter' => 300, 'home' => 100, 'back' => 100];

// The `hidden` column: where a cat is.
const IN_SQUARE = 0;
const HIDDEN_BY_REPORTS = 1; // only the database keeps it, until it leaves the cemetery
const AT_HOME = 2;           // taken home by its owner: only the owner sees it

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $code, array $params = [], int $status = 400): never {
    reply(['error' => $code, 'params' => (object) $params], $status);
}

function config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $file = __DIR__ . '/config.php';
    if (!is_file($file)) fail('not_configured', [], 503);
    $c = require $file;
    $salt = $c['salt'] ?? '';
    // The salt turns player ids and addresses into pseudonymous codes: anyone who
    // knows the salt could link a code back to an id or address, so it must stay secret.
    if (!is_string($salt) || strlen($salt) < 20 || str_starts_with($salt, 'CHANGE-ME')) {
        error_log('LearnWithCats: set a long random salt in api/config.php');
        fail('not_configured', [], 503);
    }
    return $c;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config();
    $pdo = new PDO($c['dsn'], $c['user'] ?? null, $c['password'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if (str_starts_with($c['dsn'], 'sqlite:')) {
        // local development: create the tables on first use
        $pdo->exec(file_get_contents(__DIR__ . '/schema-sqlite.sql'));
    }
    return $pdo;
}

function owner_hash(string $playerId): string {
    return hash('sha256', config()['salt'] . ':' . $playerId);
}

// The visitor's internet address, never stored as it is: only as a salted
// hash: a pseudonymous code, not an anonymous one, because with the salt it
// can be linked back. IPv6 users usually own a whole /64 block, so that block
// counts as one.
function address_hash(): string {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16) $ip = bin2hex(substr($bin, 0, 8)) . '::/64';
    return hash('sha256', config()['salt'] . ':ip:' . $ip);
}

// Counts what this address did today; fails with slow_down past the limit.
// The count only goes up while it stays within the limit, in one UPDATE, so
// requests sent at the same moment can't slip past it together.
function limit_address(string $action, int $now, int $amount = 1): void {
    $day = intdiv($now, DAY);
    $bucket = address_hash();
    $cap = IP_LIMITS[$action];
    if ($amount > $cap) fail('slow_down', [], 429);
    $key = ['b' => $bucket, 'd' => $day, 'a' => $action];
    $up = db()->prepare('UPDATE hits SET n = n + :n WHERE bucket = :b AND day = :d AND action = :a AND n + :m <= ' . $cap);
    $up->execute($key + ['n' => $amount, 'm' => $amount]);
    if ($up->rowCount() === 1) return;
    try {
        db()->prepare('INSERT INTO hits (bucket, day, action, n) VALUES (:b, :d, :a, :n)')
            ->execute($key + ['n' => $amount]);
        return; // first one today
    } catch (PDOException $e) {
        // the row exists already: either it is full, or another request made it a moment ago
    }
    $up->execute($key + ['n' => $amount, 'm' => $amount]);
    if ($up->rowCount() !== 1) fail('slow_down', [], 429);
}

// Keeps only what the game shows: cats leave the database when they leave the
// cemetery, and the daily counters after two days.
function clean_up(int $now): void {
    $gone = 'born + lifespan * ' . DAY . ' < ' . ($now - (TOMB_DAYS + 1) * DAY);
    db()->exec("DELETE FROM reports WHERE cat IN (SELECT id FROM cats WHERE $gone)");
    db()->exec("DELETE FROM cats WHERE $gone");
    db()->exec('DELETE FROM hits WHERE day < ' . (intdiv($now, DAY) - 1));
}

function body(): array {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 20000) fail('too_big');
    $data = json_decode($raw, true);
    if (!is_array($data)) fail('bad_request');
    return $data;
}

// ---------- validation ----------

// Plain Latin letters and the accented letters of European languages only.
// Letters from other alphabets, and rare Latin ones (phonetic letters, small
// capitals), can look like ordinary letters and slip bad words past the
// filter. A name starts and ends with a letter or digit and has no double
// spaces, so "Luna" and "Luna " can't be two different cats.
const NAME_CHAR = 'A-Za-z0-9\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{FF}\x{100}-\x{17F}\x{218}-\x{21B}';
const NAME_RE = '/^(?!.*  )[' . NAME_CHAR . '](?:[' . NAME_CHAR . ' \'-]{0,18}[' . NAME_CHAR . '])?$/u';
const LOOKS = [
    'ears' => ['pointy', 'round', 'folded'],
    'eyes' => ['normal', 'happy', 'sleepy', 'surprised', 'squint'],
    'mouth' => ['neutral', 'smile', 'tongue'],
    'tail' => ['short', 'medium', 'long'],
    'body' => ['small', 'medium', 'long'],
];
const SPECIES = ['lion', 'cheetah', 'lynx', 'tiger', 'snow_leopard', 'caracal'];
const LANGS = ['cat', 'python', 'javascript', 'c', 'cpp', 'rust'];
const ADV = [
    'eye_color' => ['green', 'amber', 'copper', 'blue', 'odd'],
    'tabby_type' => ['mackerel', 'spotted', 'classic'],
    'collar' => ['red', 'blue', 'green', 'pink', 'yellow'],
    'weight' => [2, 9], 'speed' => [1, 5], 'sleepiness' => [1, 5], 'friendliness' => [1, 5],
    'bell' => 'bool', 'bow' => 'bool', 'hat' => 'bool',
];

function check_name($name, string $what = 'name'): string {
    if (!is_string($name) || !preg_match(NAME_RE, $name)) fail('bad_name', ['name' => is_string($name) ? $name : '']);
    if (lwc_is_blocked($name)) fail('blocked_name', ['what' => $what]);
    if (lwc_is_contact($name)) fail('contact_name', ['what' => $what]);
    return $name;
}

function check_player($p): array {
    if (!is_array($p) || !is_string($p['id'] ?? null) || !preg_match('/^[A-Za-z0-9-]{16,64}$/', $p['id'])) fail('bad_player');
    $name = check_name($p['name'] ?? null, 'player');
    return ['owner' => owner_hash($p['id']), 'name' => $name];
}

// Only the player id: taking a cat home or back needs no player name.
function check_player_id($p): string {
    if (!is_array($p) || !is_string($p['id'] ?? null) || !preg_match('/^[A-Za-z0-9-]{16,64}$/', $p['id'])) fail('bad_player');
    return owner_hash($p['id']);
}

function check_cat_id($id): string {
    if (!is_string($id) || !preg_match('/^[0-9a-f]{16}$/', $id)) fail('bad_request');
    return $id;
}

function pair_of($v, array $allowed, int $n): bool {
    if (!is_array($v) || count($v) !== $n) return false;
    foreach ($v as $a) if (!in_array($a, $allowed, true)) return false;
    return true;
}

function check_genome($g): array {
    if (!is_array($g)) fail('bad_genome');
    $female = ($g['sex'] ?? null) === 'female';
    if (!$female && ($g['sex'] ?? null) !== 'male') fail('bad_genome');
    $ok = pair_of($g['O'] ?? null, ['O', 'o'], $female ? 2 : 1)
        && pair_of($g['D'] ?? null, ['D', 'd'], 2)
        && pair_of($g['A'] ?? null, ['A', 'a'], 2)
        && pair_of($g['S'] ?? null, ['S', 's'], 2)
        && pair_of($g['L'] ?? null, [1, 2, 3], 2);
    if (!$ok) fail('bad_genome');
    return ['sex' => $g['sex'], 'O' => $g['O'], 'D' => $g['D'], 'A' => $g['A'], 'S' => $g['S'], 'L' => $g['L']];
}

function check_looks($looks): array {
    $out = [];
    foreach ((array) $looks as $k => $v) {
        if (!isset(LOOKS[$k]) || !in_array($v, LOOKS[$k], true)) fail('bad_cat');
        $out[$k] = $v;
    }
    return $out;
}

function check_adv($adv): array {
    $out = [];
    foreach ((array) $adv as $k => $v) {
        $rule = ADV[$k] ?? null;
        if ($rule === null) fail('bad_cat');
        if ($rule === 'bool') {
            if (!is_bool($v)) fail('bad_cat');
        } elseif (is_int($rule[0])) {
            if ((!is_int($v) && !is_float($v)) || $v < $rule[0] || $v > $rule[1]) fail('bad_cat');
        } elseif (!in_array($v, $rule, true)) {
            fail('bad_cat');
        }
        $out[$k] = $v;
    }
    return $out;
}

function check_cat($c): array {
    if (!is_array($c)) fail('bad_cat');
    $name = check_name($c['name'] ?? null);
    $genome = check_genome($c['genome'] ?? null);
    $lifespan = 4 + $genome['L'][0] + $genome['L'][1];
    $species = $c['species'] ?? null;
    if ($species !== null && !in_array($species, SPECIES, true)) fail('bad_cat');
    $lang = $c['srcLang'] ?? 'cat';
    if (!in_array($lang, LANGS, true)) fail('bad_cat');
    return [
        'name' => $name, 'genome' => $genome, 'lifespan' => $lifespan, 'species' => $species,
        'srcLang' => $lang, 'looks' => check_looks($c['looks'] ?? []), 'adv' => check_adv($c['adv'] ?? []),
    ];
}

// ---------- rows ----------

function new_id(): string {
    return bin2hex(random_bytes(8));
}

function insert_cat(array $cat, array $extra): array {
    $row = [
        'id' => $extra['id'] ?? new_id(),
        'name' => $cat['name'],
        'name_key' => mb_strtolower($cat['name'], 'UTF-8'),
        'owner' => $extra['owner'],
        'owner_name' => $extra['owner_name'],
        'src_lang' => $cat['srcLang'],
        'born' => $extra['born'],
        'lifespan' => $cat['lifespan'],
        'species' => $cat['species'],
        'mother' => $extra['mother'] ?? null,
        'father' => $extra['father'] ?? null,
        'litter' => $extra['litter'] ?? null,
        'data' => json_encode(['genome' => $cat['genome'], 'looks' => $cat['looks'], 'adv' => $cat['adv']]),
        'created' => time(),
    ];
    $cols = implode(', ', array_keys($row));
    $marks = implode(', ', array_map(fn ($k) => ":$k", array_keys($row)));
    db()->prepare("INSERT INTO cats ($cols) VALUES ($marks)")->execute($row);
    return $row;
}

function to_record(array $row, ?string $me): array {
    $data = json_decode($row['data'], true);
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'ownerName' => $row['owner_name'],
        'mine' => $me !== null && hash_equals($row['owner'], $me),
        'srcLang' => $row['src_lang'],
        'born' => (int) $row['born'],
        'lifespan' => (int) $row['lifespan'],
        'species' => $row['species'],
        'mother' => $row['mother'],
        'father' => $row['father'],
        'litter' => $row['litter'],
        'genome' => $data['genome'],
        'looks' => (object) $data['looks'],
        'adv' => (object) $data['adv'],
        'props' => (object) [],
    ];
}

// Times are written into the SQL as whole numbers: SQLite would compare a
// bound parameter as text.
function alive_where(int $now): string {
    return 'born + lifespan * ' . DAY . ' > ' . $now;
}

function living_where(int $now): string {
    return 'hidden = ' . IN_SQUARE . ' AND ' . alive_where($now);
}

// ---------- actions ----------

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$now = time();

try {
    if ($action === 'world' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        // The player id comes in a header, so it doesn't end up in the server's access log.
        $pid = $_SERVER['HTTP_X_PLAYER'] ?? null;
        $me = is_string($pid) && preg_match('/^[A-Za-z0-9-]{16,64}$/', $pid) ? owner_hash($pid) : null;
        $recent = 'born + lifespan * ' . DAY . ' > ' . ($now - TOMB_DAYS * DAY);
        $q = db()->query('SELECT * FROM cats WHERE hidden = ' . IN_SQUARE . " AND $recent ORDER BY born");
        $out = ['now' => $now, 'cats' => array_map(fn ($r) => to_record($r, $me), $q->fetchAll())];
        // cats at home are shown to their owner only
        $home = [];
        if ($me !== null) {
            $q = db()->prepare('SELECT * FROM cats WHERE owner = :o AND hidden = ' . AT_HOME . " AND $recent ORDER BY born");
            $q->execute(['o' => $me]);
            $home = array_map(fn ($r) => to_record($r, $me), $q->fetchAll());
        }
        reply($out + ['home' => $home]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('bad_request', [], 405);
    $in = body();
    if (!isset(IP_LIMITS[$action])) fail('bad_request', [], 404);
    clean_up($now);

    if ($action === 'add') {
        $player = check_player($in['player'] ?? null);
        $cats = $in['cats'] ?? null;
        if (!is_array($cats) || !array_is_list($cats) || count($cats) < 1 || count($cats) > MAX_LIVING_PER_PLAYER) fail('bad_request');
        $cats = array_map('check_cat', $cats);
        limit_address('add', $now, count($cats));

        $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE owner = :o AND mother IS NULL AND ' . living_where($now));
        $q->execute(['o' => $player['owner']]);
        $living = (int) $q->fetchColumn();
        if ($living + count($cats) > MAX_LIVING_PER_PLAYER) fail('too_many_living', ['max' => MAX_LIVING_PER_PLAYER, 'living' => $living]);

        $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE owner = :o AND created > ' . ($now - DAY));
        $q->execute(['o' => $player['owner']]);
        if ((int) $q->fetchColumn() + count($cats) > MAX_ADDS_PER_DAY) fail('slow_down');

        $q = db()->query('SELECT COUNT(*) FROM cats WHERE ' . living_where($now));
        if ((int) $q->fetchColumn() + count($cats) > MAX_LIVING_TOTAL) fail('world_full');

        foreach ($cats as $c) {
            $key = mb_strtolower($c['name'], 'UTF-8');
            // a name that players hid with reports can't come straight back
            // (it stays refused until the hidden cat leaves the database)
            $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE name_key = :n AND hidden = ' . HIDDEN_BY_REPORTS);
            $q->execute(['n' => $key]);
            if ((int) $q->fetchColumn() > 0) fail('blocked_name', ['what' => 'name']);
            $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE name_key = :n AND ' . living_where($now));
            $q->execute(['n' => $key]);
            if ((int) $q->fetchColumn() > 0) fail('name_taken', ['name' => $c['name']]);
        }
        $added = [];
        foreach ($cats as $c) {
            $row = insert_cat($c, ['owner' => $player['owner'], 'owner_name' => $player['name'], 'born' => $now]);
            $added[] = to_record($row, $player['owner']);
        }
        reply(['cats' => $added]);
    }

    if ($action === 'litter') {
        // The browser only says which litter is due; the server checks that it
        // really is, and works out the kittens itself (api/life.php).
        limit_address('litter', $now);
        $key = $in['key'] ?? '';
        if (!is_string($key) || !preg_match('/^([0-9a-f]{16}):([0-9a-f]{16}):(\d{1,9})$/', $key, $m)) fail('bad_litter');
        [, $motherId, $fatherId, $day] = $m;
        $day = (int) $day;
        if ($day !== intdiv($now, DAY) && $day !== intdiv($now, DAY) - 1) fail('bad_litter');

        $exists = db()->prepare('SELECT COUNT(*) FROM cats WHERE litter = :k');
        $exists->execute(['k' => $key]);
        if ((int) $exists->fetchColumn() > 0) reply(['cats' => []]); // someone else was faster

        $q = db()->query('SELECT * FROM cats WHERE species IS NULL AND ' . living_where($now));
        $parents = [];
        foreach ($q->fetchAll() as $r) {
            $part = ($now - (int) $r['born']) / ((int) $r['lifespan'] * DAY);
            if ($part < KITTEN_PART) continue; // kittens don't have kittens
            $data = json_decode($r['data'], true);
            $parents[$r['id']] = $r + ['genome' => $data['genome'], 'looks' => $data['looks'] ?? []];
        }
        $mother = $parents[$motherId] ?? null;
        $father = $parents[$fatherId] ?? null;
        if (!$mother || !$father || $mother['genome']['sex'] !== 'female' || $father['genome']['sex'] !== 'male') fail('bad_litter');

        // the father is the living adult male with the lowest number under the chance
        $best = null;
        foreach ($parents as $id => $p) {
            if ($p['genome']['sex'] !== 'male') continue;
            $h = lwc_couple_number($motherId, (string) $id, $day);
            if ($h < LITTER_CHANCE && ($best === null || $h < $best[1])) $best = [(string) $id, $h];
        }
        if ($best === null || $best[0] !== $fatherId) fail('bad_litter');

        $past = db()->prepare('SELECT COUNT(DISTINCT litter) FROM cats WHERE mother = :m');
        $past->execute(['m' => $motherId]);
        if ((int) $past->fetchColumn() >= MAX_LITTERS) fail('bad_litter');

        $litter = lwc_litter($key, $mother, $father, $day);
        if ($litter['born'] > $now) fail('bad_litter'); // later today

        $q = db()->query('SELECT COUNT(*) FROM cats WHERE ' . living_where($now));
        if ((int) $q->fetchColumn() + count($litter['kittens']) > MAX_LIVING_WITH_KITTENS) fail('world_full');

        $added = [];
        db()->beginTransaction();
        try {
            foreach ($litter['kittens'] as $i => $k) {
                $kit = [
                    'name' => $k['name'], 'genome' => $k['genome'], 'looks' => $k['looks'], 'adv' => [],
                    'lifespan' => 4 + $k['genome']['L'][0] + $k['genome']['L'][1], 'species' => null, 'srcLang' => $mother['src_lang'],
                ];
                $row = insert_cat($kit, [
                    // the same id for the same kitten everywhere: a second copy can't be stored
                    'id' => substr(hash('sha256', "$key:$i"), 0, 16),
                    'owner' => $mother['owner'], 'owner_name' => $mother['owner_name'], 'born' => $litter['born'],
                    'mother' => $motherId, 'father' => $fatherId, 'litter' => $key,
                ]);
                $added[] = to_record($row, null);
            }
            db()->commit();
        } catch (PDOException $e) {
            db()->rollBack();
            reply(['cats' => []]); // stored a moment ago by someone else
        }
        reply(['cats' => $added]);
    }

    if ($action === 'report') {
        check_player($in['player'] ?? null);
        $id = $in['id'] ?? '';
        if (!is_string($id) || !preg_match('/^[0-9a-f]{16}$/', $id)) fail('bad_request');
        $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE id = :c AND hidden = ' . IN_SQUARE);
        $q->execute(['c' => $id]);
        if ((int) $q->fetchColumn() === 0) reply(['ok' => true]);
        limit_address('report', $now);
        // one report per cat per internet address, so one person can't hide a cat alone
        $reporter = address_hash();
        $q = db()->prepare('SELECT COUNT(*) FROM reports WHERE cat = :c AND reporter = :r');
        $q->execute(['c' => $id, 'r' => $reporter]);
        if ((int) $q->fetchColumn() === 0) {
            db()->prepare('INSERT INTO reports (cat, reporter, created) VALUES (:c, :r, :t)')
                ->execute(['c' => $id, 'r' => $reporter, 't' => $now]);
            $q = db()->prepare('SELECT COUNT(*) FROM reports WHERE cat = :c');
            $q->execute(['c' => $id]);
            if ((int) $q->fetchColumn() >= REPORTS_TO_HIDE) {
                db()->prepare('UPDATE cats SET hidden = ' . HIDDEN_BY_REPORTS . ' WHERE id = :c')->execute(['c' => $id]);
            }
        }
        reply(['ok' => true]);
    }

    if ($action === 'home') {
        // Only the owner, only a living cat, only from the square: a cat hidden
        // by reports stays hidden. The cat is not deleted, and it still counts
        // in the owner's adds of the day (they count by creation time), so
        // taking cats home can't be used to put more new cats in the square.
        $owner = check_player_id($in['player'] ?? null);
        $id = check_cat_id($in['id'] ?? null);
        limit_address('home', $now);
        $up = db()->prepare('UPDATE cats SET hidden = ' . AT_HOME . ' WHERE id = :c AND owner = :o AND ' . living_where($now));
        $up->execute(['c' => $id, 'o' => $owner]);
        // the same answer for "no such cat" and "not yours"
        if ($up->rowCount() !== 1) fail('cannot_take_home', [], 404);
        reply(['ok' => true]);
    }

    if ($action === 'back') {
        // Coming back follows the same rules as a new cat: a kind name that no
        // living cat has, at most 3 grown-up cats per player, room in the square.
        $owner = check_player_id($in['player'] ?? null);
        $id = check_cat_id($in['id'] ?? null);
        limit_address('back', $now);
        $q = db()->prepare('SELECT * FROM cats WHERE id = :c AND owner = :o AND hidden = ' . AT_HOME . ' AND ' . alive_where($now));
        $q->execute(['c' => $id, 'o' => $owner]);
        $cat = $q->fetch();
        if (!$cat) fail('cannot_bring_back', [], 404);

        // the word list may have grown while the cat was at home
        if (lwc_is_blocked($cat['name'])) fail('blocked_name', ['what' => 'name']);
        $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE name_key = :n AND hidden = ' . HIDDEN_BY_REPORTS);
        $q->execute(['n' => $cat['name_key']]);
        if ((int) $q->fetchColumn() > 0) fail('blocked_name', ['what' => 'name']);
        $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE name_key = :n AND ' . living_where($now));
        $q->execute(['n' => $cat['name_key']]);
        if ((int) $q->fetchColumn() > 0) fail('name_taken', ['name' => $cat['name']]);

        $kitten = $cat['mother'] !== null;
        if (!$kitten) {
            $q = db()->prepare('SELECT COUNT(*) FROM cats WHERE owner = :o AND mother IS NULL AND ' . living_where($now));
            $q->execute(['o' => $owner]);
            $living = (int) $q->fetchColumn();
            if ($living >= MAX_LIVING_PER_PLAYER) fail('too_many_living', ['max' => MAX_LIVING_PER_PLAYER, 'living' => $living]);
        }
        $q = db()->query('SELECT COUNT(*) FROM cats WHERE ' . living_where($now));
        if ((int) $q->fetchColumn() >= ($kitten ? MAX_LIVING_WITH_KITTENS : MAX_LIVING_TOTAL)) fail('world_full');

        $up = db()->prepare('UPDATE cats SET hidden = ' . IN_SQUARE . ' WHERE id = :c AND hidden = ' . AT_HOME);
        $up->execute(['c' => $id]);
        if ($up->rowCount() !== 1) fail('cannot_bring_back', [], 404);
        reply(['ok' => true]);
    }

    fail('bad_request', [], 404);
} catch (Throwable $e) {
    error_log('LearnWithCats: ' . $e->getMessage());
    fail('server', [], 500);
}
