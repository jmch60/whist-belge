<?php
/**
 * API JSON du jeu de whist.
 * Stockage : un fichier JSON par table dans data/rooms (verrou flock), aucune base de données requise.
 * Les IA jouent « à la demande » lors des requêtes des joueurs (pas de tâche de fond nécessaire).
 */
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/lib/Nn.php'; // charge aussi Ai.php ; les poids du réseau ne sont lus que s'il sert
require __DIR__ . '/lib/Comptes.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const DATA_DIR = __DIR__ . '/data/rooms';
const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const AWAY_AFTER = 45;      // secondes sans nouvelles avant que l'IA joue pour un humain
const GUARD = "<?php http_response_code(404); exit; ?>\n"; // empêche la lecture directe des fichiers de table
const BOT_NAMES = ['Ariane', 'Bruno', 'Chloé', 'Denis', 'Élise', 'Fabien', 'Gaëlle', 'Hugo', 'Inès', 'Jules', 'Katia', 'Léon', 'Mila', 'Noé', 'Odile', 'Pierre'];

function out(array $d, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

function input(): array
{
    $raw = file_get_contents('php://input');
    $j = $raw ? json_decode($raw, true) : null;
    return is_array($j) ? array_merge($_GET, $j) : $_GET;
}

function cleanName($n, string $default = 'Joueur'): string
{
    $n = trim(preg_replace('/[\x00-\x1F<>]/u', '', (string)$n));
    if ($n === '') $n = $default;
    return mb_substr($n, 0, 16);
}

/** Joueur connecté, sans jamais bloquer le jeu si la base est indisponible. */
function compte(): ?array
{
    try { return Comptes::disponible() ? Comptes::moi() : null; } catch (Throwable $e) { return null; }
}

/** Place d'un humain : liée à son compte s'il est connecté (son pseudo), sinon un invité qui ne peut pas usurper un pseudo inscrit. */
function humanSeat($name, string $default, string $token): array
{
    $moi = compte();
    if ($moi) return ['type' => 'human', 'name' => $moi['pseudo'], 'compte' => $moi['id'], 'token' => $token, 'seen' => time(), 'ready' => true];
    $n = cleanName($name, $default);
    try { if (Comptes::disponible() && Comptes::pseudoReserve($n)) $n = mb_substr($n, 0, 9) . ' (invité)'; } catch (Throwable $e) { }
    return ['type' => 'human', 'name' => $n, 'token' => $token, 'seen' => time(), 'ready' => true];
}

function roomPath(string $code): string { return DATA_DIR . '/' . $code . '.php'; }

function decodeRoom(string $raw): ?array
{
    // ligne de garde (quelle que soit la fin de ligne) puis les données JSON
    if (strncmp($raw, '<?php', 5) === 0) { $nl = strpos($raw, "\n"); $raw = $nl === false ? '' : substr($raw, $nl + 1); }
    $r = json_decode($raw ?: 'null', true);
    // reste d'une ancienne version plus longue après un JSON complet (écritures concurrentes d'avant le verrou actuel) :
    // on retrouve la table en coupant la fin
    for ($k = 1; !is_array($r) && $k <= 64 && $k < strlen($raw); $k++) $r = json_decode(substr($raw, 0, -$k), true);
    return is_array($r) ? $r : null;
}

/** Ouvre une table avec verrou exclusif. Retourne [handle, room]. */
function openRoom(string $code): array
{
    if (!preg_match('/^[A-Z2-9]{5}$/', $code)) fail('Table introuvable.', 404);
    $p = roomPath($code);
    if (!is_file($p)) fail('Table introuvable ou expirée.', 404);
    // verrou par création de dossier : atomique même sur un stockage partagé entre plusieurs serveurs (hébergement
    // mutualisé), contrairement à flock() ; un verrou abandonné (requête interrompue) expire au bout de 20 secondes
    $lk = $p . '.lock';
    $t0 = microtime(true);
    while (!@mkdir($lk)) {
        clearstatcache(true, $lk);
        $m = @filemtime($lk);
        if ($m && time() - $m > 20) { @rmdir($lk); continue; }
        if (microtime(true) - $t0 > 8) fail('Serveur occupé, réessayez.', 503);
        usleep(20000);
    }
    $h = ['path' => $p, 'lock' => $lk];
    $GLOBALS['roomLocks'][$lk] = true;
    $room = decodeRoom((string)@file_get_contents($p));
    if (!$room) { closeRoom($h); fail('Table corrompue.', 500); }
    return [$h, $room];
}

/**
 * Archive des donnes terminées où au moins un humain a joué (pour étudier et entraîner l'IA sur le jeu humain).
 * Une ligne JSON par donne dans data/archive/parties-AAAA-MM.php (protégé comme les tables) ; on n'y garde
 * que le type des places (humain ou IA), jamais les prénoms ni les jetons.
 */
/**
 * Administration : statistiques de jeu tirées de l'archive des donnes (toutes les donnes jouées par au moins un humain)
 * et des tables ouvertes en ce moment.
 */
function adminStats(): array
{
    $fam = function (string $k): string {
        if ($k === '') return 'Tous passent';
        if ($k[0] === 'E') return 'Emballage';
        if ($k[0] === 'S') return 'Seul';
        if (strpos($k, 'AB') === 0) return 'Abondance';
        return ['TROU' => 'Trou', 'TROUR' => 'Trou royal', 'PM' => 'Petite misère', 'PCSM' => 'Piccolissimo', 'PIC' => 'Piccolo', 'GM' => 'Grande misère', 'GMT' => 'Misère sur table', 'PC' => 'Petit chelem', 'GC' => 'Grand chelem'][$k] ?? $k;
    };
    $tot = ['donnes' => 0, 'parties' => [], 'humains' => 0, 'solo' => 0];
    $parJour = []; $contrats = [];
    $depuis = strtotime('-29 days 00:00');
    foreach (glob(__DIR__ . '/data/archive/parties-*.php') ?: [] as $f) {
        foreach (file($f) as $l) {
            if ($l === '' || $l[0] !== '{') continue;
            $j = json_decode($l, true);
            if (!$j || empty($j['donne'])) continue;
            $d = $j['donne']; $t = strtotime($j['date']);
            $tot['donnes']++;
            $h = count(array_filter($j['places'], function ($p) { return $p === 'humain'; }));
            $tot['humains'] += $h; if ($h === 1) $tot['solo']++;
            if ($t >= $depuis) { $k = date('Y-m-d', $t); $parJour[$k] = ($parJour[$k] ?? 0) + 1; }
            $decl = $d['declarers'] ?? [];
            if (!$decl) { $contrats['Tous passent']['n'] = ($contrats['Tous passent']['n'] ?? 0) + 1; continue; }
            $qui = in_array('humain', array_map(function ($s) use ($j) { return $j['places'][$s]; }, $decl), true) ? 'h' : 'ia';
            $c = &$contrats[$fam($d['code'] ?? '')];
            $c['n'] = ($c['n'] ?? 0) + 1;
            $c[$qui] = ($c[$qui] ?? 0) + 1;
            if (!empty($d['ok'])) $c[$qui . 'ok'] = ($c[$qui . 'ok'] ?? 0) + 1;
            unset($c);
        }
    }
    ksort($parJour);
    uasort($contrats, function ($a, $b) { return $b['n'] <=> $a['n']; });
    // tables ouvertes : fichier de table modifié dans le dernier quart d'heure
    $ouvertes = [];
    foreach (glob(DATA_DIR . '/*.php') ?: [] as $f) {
        if (time() - filemtime($f) > 900) continue;
        $r = json_decode(substr(file_get_contents($f), strlen(GUARD)), true);
        if (!$r) continue;
        $hum = array_values(array_map(function ($s) { return $s['name']; }, array_filter($r['seats'], function ($s) { return $s['type'] === 'human'; })));
        $ouvertes[] = ['mode' => $r['mode'], 'statut' => $r['status'], 'humains' => $hum, 'donne' => $r['game']['dealNo'] ?? 0, 'vu' => filemtime($f)];
    }
    $db = Comptes::db();
    $inscrits = (int)$db->query('SELECT COUNT(*) FROM joueurs')->fetchColumn();
    $confirmes = (int)$db->query('SELECT COUNT(*) FROM joueurs WHERE email_ok = 1')->fetchColumn();
    $actifs = (int)$db->query('SELECT COUNT(*) FROM joueurs WHERE vu > ' . (time() - 7 * 86400))->fetchColumn();
    return ['donnes' => $tot['donnes'], 'parties' => null, 'solo' => $tot['solo'], 'aPlusieurs' => $tot['donnes'] - $tot['solo'],
        'inscrits' => $inscrits, 'confirmes' => $confirmes, 'actifs7j' => $actifs, 'parJour' => $parJour, 'contrats' => $contrats, 'ouvertes' => $ouvertes];
}

function archiveDeals(array &$room): void
{
    $last = (int)($room['archivedNo'] ?? 0); // n° de la dernière donne archivée (la liste en mémoire est tronquée)
    $done = array_values(array_filter($room['game']['archive'] ?? [], function ($d) use ($last) { return $d['no'] > $last; }));
    if (!$done) return;
    $types = array_map(function ($s) { return $s['type'] === 'human' ? 'humain' : 'ia'; }, $room['seats']);
    if (in_array('humain', $types, true)) {
        $dir = __DIR__ . '/data/archive';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $file = $dir . '/parties-' . date('Y-m') . '.php';
        $lines = is_file($file) ? '' : GUARD;
        foreach ($done as $d) {
            $lines .= json_encode(['date' => date('c'), 'places' => $types, 'ia' => $room['ai'] ?? 'reseau', 'donne' => $d], JSON_UNESCAPED_UNICODE) . "\n";
            try { if (Comptes::disponible()) Comptes::enregistrerDonne($room, $d); } catch (Throwable $e) { error_log('whist comptes : ' . $e->getMessage()); }
        }
        @file_put_contents($file, $lines, FILE_APPEND | LOCK_EX);
    }
    $room['archivedNo'] = end($done)['no'];
}

function saveRoom($fh, array $room): void
{
    if (($room['status'] ?? '') === 'playing') archiveDeals($room);
    $room['updated'] = time();
    $json = json_encode($room, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) { error_log('whist : table non enregistrée (' . json_last_error_msg() . ')'); return; }
    // écriture d'un seul coup : fichier temporaire puis renommage, jamais de table à moitié écrite
    $tmp = $fh['path'] . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, GUARD . $json) === false) { error_log('whist : écriture impossible'); return; }
    if (!@rename($tmp, $fh['path'])) { @unlink($fh['path']); @rename($tmp, $fh['path']); }
}
function closeRoom($fh): void { @rmdir($fh['lock']); unset($GLOBALS['roomLocks'][$fh['lock']]); }
// une erreur ou un fail() en cours de route libère quand même le verrou
register_shutdown_function(function () { foreach (array_keys($GLOBALS['roomLocks'] ?? []) as $lk) @rmdir($lk); });

function seatOf(array $room, string $token): int
{
    if ($token === '') return -1;
    foreach ($room['seats'] as $i => $s) if ($s['type'] === 'human' && hash_equals($s['token'], $token)) return $i;
    return -1;
}

function newToken(): string { return bin2hex(random_bytes(16)); }

function botName(array $room): string
{
    $used = array_column($room['seats'], 'name');
    $free = array_values(array_diff(BOT_NAMES, $used));
    return $free ? $free[random_int(0, count($free) - 1)] : 'IA';
}

/**
 * IA nommée d'après sa place autour de la table (vue de l'hôte, assis au Sud) quand on joue seul ;
 * entre amis, chacun se voit au Sud : les points cardinaux prêteraient à confusion, l'IA reçoit un prénom.
 */
function makeBot(array $room, int $seat): array
{
    $pos = ['Sud', 'Ouest', 'Nord', 'Est'][($seat - ($room['host'] ?? 0) + 4) % 4];
    $used = [];
    foreach ($room['seats'] as $i => $s) if ($i !== $seat) $used[] = $s['name'];
    $name = ($room['mode'] ?? 'solo') === 'friends' || in_array($pos, $used, true) ? botName($room) : $pos;
    return ['type' => 'bot', 'name' => $name, 'token' => '', 'seen' => 0, 'ready' => true];
}

function cleanup(): void
{
    if (random_int(1, 20) !== 1) return;
    foreach (glob(DATA_DIR . '/[A-Z2-9][A-Z2-9][A-Z2-9][A-Z2-9][A-Z2-9].php') ?: [] as $f) if (filemtime($f) < time() - 3 * 86400) @unlink($f);
    foreach (glob(DATA_DIR . '/*.tmp') ?: [] as $f) if (filemtime($f) < time() - 3600) @unlink($f);
    foreach (glob(DATA_DIR . '/*.lock', GLOB_ONLYDIR) ?: [] as $f) if (filemtime($f) < time() - 3600) @rmdir($f);
}

function speedFactor(array $room): float
{
    return ['lent' => 1.6, 'normal' => 1.0, 'rapide' => 0.55][$room['speed']] ?? 1.0;
}

/** Délai avant la prochaine action automatique. */
function pace(array &$room): void
{
    $g = $room['game'];
    $f = speedFactor($room);
    $d = 0.85;
    if ($g['phase'] === 'bidding') $d = 2.1; // laisse le temps de voir chaque annonce
    if ($g['phase'] === 'playing' && !$g['play']['trick'] && $g['play']['history']) $d = 1.7;
    if ($g['phase'] === 'end' || $g['phase'] === 'allpass') $d = 0.5;
    $room['botAt'] = microtime(true) + $d * $f;
}

function isAuto(array $room, int $s): bool
{
    $seat = $room['seats'][$s];
    if ($seat['type'] === 'bot') return true;
    return $seat['type'] === 'human' && time() - (int)$seat['seen'] > AWAY_AFTER;
}

/** Fait avancer la partie (IA, joueurs absents, donne suivante). Retourne true si modifié. */
/**
 * Style d'annonce d'une IA : celui de la table, ou, en « panaché », un style tiré au sort pour chaque place
 * (gardé pour toute la partie et jamais montré aux joueurs).
 */
function seatStyle(array $room, int $seat): string
{
    $st = $room['style'] ?? 'audacieuse';
    if ($st !== 'mixte') return $st;
    if ($seat < 0) return 'audacieuse';
    // tirage stable pour la partie (table, début de partie, place) sans rien stocker : il ne change pas d'un coup à l'autre
    return crc32(($room['code'] ?? '') . ':' . ($room['partie'] ?? 0) . ':' . $seat . ':' . ($room['sel'] ?? '')) % 2 ? 'prudente' : 'audacieuse';
}

/** En « panaché » : style de chaque IA, nom => style (dévoilé à un joueur qui quitte la table ou qui le demande). */
function botStyles(array $room): array
{
    if (($room['style'] ?? '') !== 'mixte') return [];
    $out = [];
    foreach ($room['seats'] as $i => $st) if ($st['type'] === 'bot') $out[] = ['name' => $st['name'], 'style' => seatStyle($room, $i)];
    return $out;
}

/** Messages de mise en relation vocale destinés à la place $seat, postérieurs à $since. */
function rtcFor(array $room, int $seat, int $since): array
{
    if ($seat < 0) return [];
    $out = [];
    foreach ($room['rtc'] ?? [] as $m) if ($m['to'] === $seat && $m['id'] > $since) $out[] = ['id' => $m['id'], 'from' => $m['from'], 'k' => $m['k'], 'd' => $m['d']];
    return $out;
}

function tick(array &$room): bool
{
    if ($room['status'] !== 'playing') return false;
    $g = &$room['game'];
    $now = microtime(true);
    if ($now < ($room['botAt'] ?? 0)) return false;
    $level = 'expert'; // l'IA joue toujours au maximum de ses possibilités
    Ai::$useNet = true; // le réseau propose le coup de départ, les simulations le vérifient
    Ai::useStyle(seatStyle($room, Engine::actor($g)));
    switch ($g['phase']) {
        case 'allpass':
            if ($now - ($g['allpassAt'] ?? 0) < 2.2 * speedFactor($room)) return false;
            Engine::afterAllPass($g); // friche ou bili (même donneur) si la table le prévoit
            pace($room);
            return true;
        case 'bili':
            $ch = false;
            for ($s = 0; $s < 4; $s++) if ($g['phase'] === 'bili' && $s !== $g['dealer'] && $g['bili']['gives'][$s] === null && isAuto($room, $s)) { Ai::act($g, $s, $level); $ch = true; }
            if ($ch) pace($room);
            return $ch;
        case 'end':
            for ($s = 0; $s < 4; $s++) if (!$g['ready'][$s] && !isAuto($room, $s)) return false;
            Engine::nextDeal($g);
            pace($room);
            return true;
        case 'discard':
            $ch = false;
            for ($s = 0; $s < 4; $s++) if ($g['discards'][$s] === null && isAuto($room, $s)) { Ai::useStyle(seatStyle($room, $s)); Ai::act($g, $s, $level); $ch = true; }
            if ($ch) pace($room);
            return $ch;
    }
    $a = Engine::actor($g);
    if ($a < 0 || !isAuto($room, $a)) return false;
    $ok = Ai::act($g, $a, $level);
    pace($room);
    return $ok;
}

function startGame(array &$room): void
{
    // entre amis : places tirées au sort au lancement (les humains ne se retrouvent pas toujours en face l'un de l'autre)
    if (($room['mode'] ?? '') === 'friends') {
        $order = [0, 1, 2, 3];
        for ($i = 3; $i > 0; $i--) { $j = random_int(0, $i); [$order[$i], $order[$j]] = [$order[$j], $order[$i]]; }
        $old = $room['seats']; $host = $room['host'];
        foreach ($order as $new => $from) { $room['seats'][$new] = $old[$from]; if ($from === $host) $room['host'] = $new; }
        $room['voice'] = [];
    }
    $room['status'] = 'playing';
    $room['archivedNo'] = 0;
    $room['partie'] = time(); // identifie la partie (le code de table peut resservir plus tard)
    $room['sel'] = bin2hex(random_bytes(6)); // secret du tirage des styles en « panaché » (jamais envoyé aux joueurs)
    $room['game'] = ['dealer' => random_int(0, 3), 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'evSeq' => 0, 'melange' => $room['melange'] ?? '',
        'opts' => W::cleanOpts($room['opts'] ?? [])];
    Engine::newDeal($room['game']);
    $room['botAt'] = microtime(true) + 1.2;
    $room['version']++;
}

function viewFor(array $room, int $seat, int $since, bool $reveal = false): array
{
    $seats = [];
    foreach ($room['seats'] as $i => $s) {
        $seats[] = ['type' => $s['type'], 'name' => $s['name'], 'inscrit' => !empty($s['compte']), 'away' => $s['type'] === 'human' && time() - (int)$s['seen'] > AWAY_AFTER,
            'voice' => $s['type'] === 'human' && !empty($room['voice'][$i])];
    }
    $r = [
        'code' => $room['code'], 'version' => $room['version'], 'status' => $room['status'],
        'seat' => $seat, 'host' => $room['host'], 'seats' => $seats, 'speed' => $room['speed'],
        'mode' => $room['mode'], 'ai' => $room['ai'] ?? 'reseau', 'style' => $room['style'] ?? 'audacieuse',
        'chat' => $room['chat'] ?? [], 'melange' => $room['melange'] ?? '', 'opts' => W::cleanOpts($room['opts'] ?? []),
        'aiv' => class_exists('Nn') ? Nn::VERSION : '',
    ];
    if ($room['status'] === 'playing') {
        $g = $room['game'];
        $r['game'] = Engine::view($g, $seat);
        // débogage (Ctrl+Maj+R) : toutes les mains, seulement pour un joueur seul face aux IA
        if ($reveal && $seat >= 0 && isset($g['hands'])) {
            $alone = true;
            foreach ($room['seats'] as $i => $st) if ($i !== $seat && $st['type'] !== 'bot') $alone = false;
            if ($alone) $r['game']['reveal'] = $g['hands'];
        }
        $ev = [];
        foreach ($g['events'] as $e) if ($e['id'] > $since) $ev[] = $e;
        $r['events'] = $ev;
        $r['evSeq'] = $g['evSeq'];
    }
    return $r;
}

// ======================================================================= routes

if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
$in = input();
$action = (string)($in['action'] ?? '');
$token = (string)($in['token'] ?? '');

switch ($action) {
    case 'create': {
        cleanup();
        $mode = ($in['mode'] ?? 'solo') === 'friends' ? 'friends' : 'solo';
        $speed = in_array($in['speed'] ?? '', ['lent', 'normal', 'rapide'], true) ? $in['speed'] : 'normal';
        $ai = 'reseau'; // le réseau propose le coup de départ de l'IA experte (choix retiré de l'interface : force égale)
        $style = in_array($in['style'] ?? '', ['prudente', 'mixte'], true) ? $in['style'] : 'audacieuse';
        $melange = ($in['melange'] ?? '') === 'humain' ? 'humain' : '';
        $opts = W::cleanOpts($in['opts'] ?? []); // règles optionnelles : piccolissimo, trou royal, jeu blanc, friche / bili
        do {
            $code = '';
            for ($i = 0; $i < 5; $i++) $code .= CODE_CHARS[random_int(0, strlen(CODE_CHARS) - 1)];
        } while (is_file(roomPath($code)));
        $tok = newToken();
        $room = [
            'code' => $code, 'created' => time(), 'updated' => time(), 'version' => 1, 'mode' => $mode,
            'status' => 'lobby', 'host' => 0, 'speed' => $speed, 'ai' => $ai, 'style' => $style, 'melange' => $melange, 'opts' => $opts, 'botAt' => 0,
            'seats' => [humanSeat($in['name'] ?? '', $mode === 'friends' ? 'Joueur 1' : 'Sud', $tok)],
        ];
        for ($i = 1; $i < 4; $i++) $room['seats'][] = $mode === 'solo' ? makeBot($room, $i) : ['type' => 'open', 'name' => '', 'token' => '', 'seen' => 0];
        if ($mode === 'solo') startGame($room);
        file_put_contents(roomPath($code), GUARD . json_encode($room, JSON_UNESCAPED_UNICODE), LOCK_EX);
        out(['code' => $code, 'token' => $tok, 'seat' => 0]);
    }

    case 'join': {
        [$fh, $room] = openRoom(strtoupper((string)($in['code'] ?? '')));
        $s = seatOf($room, $token);
        if ($s < 0) {
            $want = isset($in['seat']) ? (int)$in['seat'] : -1;
            foreach ($room['seats'] as $i => $st) {
                if ($want >= 0 && $i !== $want) continue;
                if ($st['type'] === 'open' || ($want === $i && $st['type'] === 'bot' && $room['status'] === 'lobby')) { $s = $i; break; }
            }
            if ($s < 0) { closeRoom($fh); fail('Cette table est complète.', 409); }
            $token = newToken();
            $room['seats'][$s] = humanSeat($in['name'] ?? '', 'Joueur ' . ($s + 1), $token);
            $room['version']++;
            saveRoom($fh, $room);
        }
        closeRoom($fh);
        out(['code' => $room['code'], 'token' => $token, 'seat' => $s]);
    }

    case 'state': {
        [$fh, $room] = openRoom((string)($in['code'] ?? ''));
        $s = seatOf($room, $token);
        $dirty = false;
        if ($s >= 0 && time() - (int)$room['seats'][$s]['seen'] > 8) { $room['seats'][$s]['seen'] = time(); $dirty = true; }
        if (tick($room)) { $room['version']++; $dirty = true; }
        if ($dirty) saveRoom($fh, $room);
        closeRoom($fh);
        $v = (int)($in['v'] ?? 0);
        $rtc = rtcFor($room, $s, (int)($in['rtc'] ?? 0));
        if ($v === $room['version']) out(['same' => true, 'version' => $v, 'wait' => max(0, ($room['botAt'] ?? 0) - microtime(true)), 'rtc' => $rtc]);
        $r = viewFor($room, $s, (int)($in['since'] ?? 0), !empty($in['reveal']));
        $r['wait'] = max(0, ($room['botAt'] ?? 0) - microtime(true));
        $r['rtc'] = $rtc;
        out($r);
    }

    case 'rtc': { // conversation vocale : présence (micro ouvert ou non) et messages de mise en relation entre navigateurs
        [$fh, $room] = openRoom((string)($in['code'] ?? ''));
        $s = seatOf($room, $token);
        if ($s < 0) { closeRoom($fh); fail('Vous ne participez pas à cette table.', 403); }
        $now = microtime(true);
        $room['rtc'] = array_values(array_filter($room['rtc'] ?? [], function ($m) use ($now) { return $now - $m['t'] < 60; }));
        if (($in['kind'] ?? '') === 'voice') {
            $room['voice'][$s] = !empty($in['on']);
            $room['version']++; // les autres joueurs doivent voir le micro s'ouvrir ou se fermer
        } else {
            $to = (int)($in['to'] ?? -1);
            $k = (string)($in['k'] ?? '');
            $d = $in['d'] ?? null;
            if ($to < 0 || $to > 3 || $to === $s || !in_array($k, ['offer', 'answer', 'ice'], true) || strlen(json_encode($d)) > 20000) { closeRoom($fh); fail('Message refusé.', 400); }
            $room['rtcSeq'] = ($room['rtcSeq'] ?? 0) + 1;
            $room['rtc'][] = ['id' => $room['rtcSeq'], 'from' => $s, 'to' => $to, 'k' => $k, 'd' => $d, 't' => $now];
            $room['rtc'] = array_slice($room['rtc'], -200);
        }
        saveRoom($fh, $room);
        closeRoom($fh);
        out(['ok' => true, 'version' => $room['version']]);
    }

    case 'act': {
        [$fh, $room] = openRoom((string)($in['code'] ?? ''));
        $s = seatOf($room, $token);
        if ($s < 0) { closeRoom($fh); fail('Vous ne participez pas à cette table.', 403); }
        $room['seats'][$s]['seen'] = time();
        $kind = (string)($in['kind'] ?? '');
        $ok = false;
        $isHost = $s === $room['host'];
        if ($kind === 'chat') {
            // discussion de table : texte brut, court, un message par seconde au plus et par joueur
            $t = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($in['text'] ?? '')));
            $t = mb_substr($t, 0, 200);
            if ($t !== '' && microtime(true) - ($room['chatAt'][$s] ?? 0) >= 1.0) {
                $room['chatSeq'] = ($room['chatSeq'] ?? 0) + 1;
                $room['chat'][] = ['id' => $room['chatSeq'], 'seat' => $s, 'name' => $room['seats'][$s]['name'], 'text' => $t, 't' => time()];
                $room['chat'] = array_slice($room['chat'], -40);
                $room['chatAt'][$s] = microtime(true);
                $ok = true;
            }
        } elseif ($room['status'] === 'lobby') {
            switch ($kind) {
                case 'seat': // l'hôte bascule un siège IA / libre
                    $i = (int)($in['seat'] ?? -1);
                    if ($isHost && $i >= 0 && $i < 4 && $i !== $s && $room['seats'][$i]['type'] !== 'human') {
                        $room['seats'][$i] = $room['seats'][$i]['type'] === 'bot' ? ['type' => 'open', 'name' => '', 'token' => '', 'seen' => 0] : makeBot($room, $i);
                        $ok = true;
                    }
                    break;
                case 'kick':
                    $i = (int)($in['seat'] ?? -1);
                    if ($isHost && $i >= 0 && $i < 4 && $i !== $s) { $room['seats'][$i] = makeBot($room, $i); $ok = true; }
                    break;
                case 'settings':
                    if ($isHost) {
                        if (in_array($in['speed'] ?? '', ['lent', 'normal', 'rapide'], true)) $room['speed'] = $in['speed'];
                        if (in_array($in['ai'] ?? '', ['regles', 'reseau'], true)) $room['ai'] = $in['ai'];
                        if (in_array($in['style'] ?? '', ['audacieuse', 'prudente', 'mixte'], true)) $room['style'] = $in['style'];
                        if (isset($in['melange'])) $room['melange'] = $in['melange'] === 'humain' ? 'humain' : '';
                        if (isset($in['opts'])) $room['opts'] = W::cleanOpts($in['opts']);
                        $ok = true;
                    }
                    break;
                case 'start':
                    if ($isHost) {
                        foreach ($room['seats'] as $i => $st) if ($st['type'] === 'open') $room['seats'][$i] = makeBot($room, $i);
                        startGame($room);
                        $ok = true;
                    }
                    break;
            }
        } else {
            $g = &$room['game'];
            switch ($kind) {
                case 'bid': $ok = Engine::applyBid($g, $s, (string)($in['id'] ?? '')); break;
                case 'play': $ok = Engine::applyPlay($g, $s, (int)($in['card'] ?? -1)); break;
                case 'discard': $ok = Engine::applyDiscard($g, $s, (int)($in['card'] ?? -1)); break;
                case 'bili': $ok = Engine::applyBiliGive($g, $s, is_array($in['cards'] ?? null) ? $in['cards'] : []); break;
                case 'trump': $ok = Engine::applyTrump($g, $s, (int)($in['suit'] ?? -1)); break;
                case 'ready':
                    if ($g['phase'] === 'end') { $g['ready'][$s] = true; $ok = true; }
                    break;
                case 'settings':
                    if ($isHost && in_array($in['speed'] ?? '', ['lent', 'normal', 'rapide'], true)) { $room['speed'] = $in['speed']; $ok = true; }
                    if ($isHost && in_array($in['ai'] ?? '', ['regles', 'reseau'], true)) { $room['ai'] = $in['ai']; $ok = true; }
                    if ($isHost && in_array($in['style'] ?? '', ['audacieuse', 'prudente', 'mixte'], true)) { $room['style'] = $in['style']; $ok = true; }
                    if ($isHost && isset($in['melange'])) { $room['melange'] = $g['melange'] = $in['melange'] === 'humain' ? 'humain' : ''; $ok = true; }
                    // règles optionnelles : elles valent dès la prochaine donne
                    if ($isHost && isset($in['opts'])) { $room['opts'] = $g['nextOpts'] = W::cleanOpts($in['opts']); $ok = true; }
                    break;
                case 'restart':
                    if ($isHost) { unset($g); startGame($room); $ok = true; }
                    break;
            }
            unset($g);
            if ($ok && in_array($kind, ['bid', 'play', 'discard', 'trump', 'bili'], true)) pace($room);
            if ($ok && $kind === 'ready') $room['botAt'] = microtime(true) + 0.3;
        }
        if ($ok) { $room['version']++; saveRoom($fh, $room); }
        else saveRoom($fh, $room);
        closeRoom($fh);
        if (!$ok) fail('Action impossible pour le moment.', 409);
        out(['ok' => true, 'version' => $room['version']]);
    }

    case 'deal': { // détail d'une donne terminée (mains, annonces, plis)
        [$fh, $room] = openRoom((string)($in['code'] ?? ''));
        $s = seatOf($room, $token);
        closeRoom($fh);
        if ($s < 0 || $room['status'] !== 'playing') fail('Donne indisponible.', 403);
        $d = Engine::findDeal($room['game'], (int)($in['no'] ?? 0));
        if (!$d) fail('Cette donne n\'est pas encore terminée.', 404);
        out(['deal' => $d]);
    }

    case 'styles': { // en « panaché » : dévoile le style de chaque IA (joueurs de la table seulement)
        [$fh, $room] = openRoom((string)($in['code'] ?? ''));
        closeRoom($fh);
        if (seatOf($room, $token) < 0) fail('Vous ne participez pas à cette table.', 403);
        out(['styles' => botStyles($room)]);
    }

    case 'leave': {
        [$fh, $room] = openRoom((string)($in['code'] ?? ''));
        $s = seatOf($room, $token);
        $styles = $s >= 0 ? botStyles($room) : [];
        if ($s >= 0) {
            $room['seats'][$s] = $room['status'] === 'lobby' ? ['type' => 'open', 'name' => '', 'token' => '', 'seen' => 0] : makeBot($room, $s);
            if ($room['host'] === $s) {
                foreach ($room['seats'] as $i => $st) if ($st['type'] === 'human') { $room['host'] = $i; break; }
            }
            $room['version']++;
            saveRoom($fh, $room);
        }
        closeRoom($fh);
        out(['ok' => true, 'styles' => $styles]);
    }
}
// ------------------------------------------------------- comptes (facultatifs)
if (strpos($action, 'compte_') === 0 || strpos($action, 'admin_') === 0) {
    if (!Comptes::disponible()) fail('Les comptes ne sont pas disponibles sur ce serveur (SQLite absent).', 503);
    try {
        $moi = Comptes::moi();
        switch ($action) {
            case 'compte_moi': out(['moi' => $moi]);
            case 'compte_inscription': out(['moi' => Comptes::inscrire((string)($in['pseudo'] ?? ''), (string)($in['motdepasse'] ?? ''), (string)($in['email'] ?? ''))]);
            case 'compte_connexion': out(['moi' => Comptes::connecter((string)($in['pseudo'] ?? ''), (string)($in['motdepasse'] ?? ''))]);
            case 'compte_deconnexion': Comptes::deconnecter(); out(['ok' => true]);
            case 'compte_profil': out(['moi' => Comptes::modifierProfil($in)]);
            case 'compte_supprimer': Comptes::supprimer((string)($in['motdepasse'] ?? '')); out(['ok' => true]);
            case 'compte_reinit_demande': Comptes::demanderReinit((string)($in['qui'] ?? ''), Comptes::lienJeu()); out(['ok' => true]);
            case 'compte_reinit': out(['moi' => Comptes::reinitialiser((string)($in['jeton'] ?? ''), (string)($in['motdepasse'] ?? ''))]);
            case 'compte_classement': out(['classement' => Comptes::classement()]);
            case 'compte_confirmer': out(['pseudo' => Comptes::confirmer((string)($in['jeton'] ?? '')), 'moi' => Comptes::moi()]);
            case 'compte_renvoyer': Comptes::renvoyerConfirmation(); out(['ok' => true]);
        }
        if (!$moi) fail('Connectez-vous pour voir vos statistiques.', 401);
        if (strpos($action, 'admin_') === 0 && !Comptes::estAdmin($moi)) fail('Réservé à l\'administrateur du site.', 403);
        switch ($action) {
            case 'admin_inscrits': out(['inscrits' => Comptes::adminInscrits()]);
            case 'admin_parties': out(['parties' => Comptes::adminParties()]);
            case 'admin_stats': out(['stats' => adminStats()]);
            case 'compte_stats': out(['stats' => Comptes::statistiques($moi['id'])]);
            case 'compte_historique': out(['historique' => Comptes::historique($moi['id'])]);
            case 'compte_donne':
                $d = Comptes::donne($moi['id'], (int)($in['id'] ?? 0));
                if (!$d) fail('Donne introuvable.', 404);
                out(['deal' => $d]);
        }
    } catch (RuntimeException $e) {
        fail($e->getMessage(), $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 400);
    } catch (Throwable $e) {
        error_log('whist comptes : ' . $e->getMessage());
        fail('Erreur du serveur de comptes.', 500);
    }
}
fail('Action inconnue.');
