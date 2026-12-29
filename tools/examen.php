<?php
// Examen des IA : situations de jeu inspirées des exercices corrigés de l'école de whist belge
// (www.whist-belgique.be/entrainement), retenues quand elles sont compatibles avec nos règles et réécrites ici
// avec nos propres mains. Chaque situation donne les réponses jugées parfaites, acceptables ou fautives.
// Usage : php tools/examen.php [essais par situation, défaut 3]
require __DIR__ . '/../public/lib/Nn.php';

$ESSAIS = (int)($argv[1] ?? 3);
const RANGS = ['2' => 0, '3' => 1, '4' => 2, '5' => 3, '6' => 4, '7' => 5, '8' => 6, '9' => 7, '10' => 8, 'V' => 9, 'D' => 10, 'R' => 11, 'A' => 12];
const COUL = ['♠' => 0, '♣' => 1, '♦' => 2, '♥' => 3];

/** « A R 5 ♥, 7 ♠ » → cartes. */
function cartes(string $s): array
{
    $out = [];
    foreach (preg_split('/\s*,\s*/u', trim($s)) as $grp) {
        if ($grp === '') continue;
        $su = COUL[mb_substr($grp, -1)];
        foreach (preg_split('/\s+/u', trim(mb_substr($grp, 0, -1))) as $r) if ($r !== '') $out[] = $su * 13 + RANGS[$r];
    }
    return $out;
}

/** Complète les mains non fixées au hasard (graine fixe), sans donner trois As à un joueur qui n'est pas prévu pour. */
function distribuer(array $fixes, int $graine, bool $trouPermis = false): array
{
    mt_srand($graine);
    for ($essai = 0; $essai < 500; $essai++) {
        $mains = [[], [], [], []];
        $pris = [];
        foreach ($fixes as $s => $m) { $mains[$s] = cartes($m); foreach ($mains[$s] as $c) $pris[$c] = true; }
        $reste = array_values(array_filter(range(0, 51), function ($c) use ($pris) { return !isset($pris[$c]); }));
        for ($i = count($reste) - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$reste[$i], $reste[$j]] = [$reste[$j], $reste[$i]]; }
        for ($s = 0; $s < 4; $s++) while (count($mains[$s]) < 13) $mains[$s][] = array_pop($reste);
        $ok = true;
        for ($s = 0; $s < 4; $s++) {
            $as = count(array_filter($mains[$s], function ($c) { return $c % 13 === 12; }));
            if ($as === 3 && !$trouPermis && !isset($fixes[$s])) $ok = false;
        }
        if ($ok) { foreach ($mains as &$m) sort($m); return $mains; }
    }
    throw new Exception('distribution impossible');
}

function verdict(string $rep, array $ex): string
{
    foreach (['parfait', 'acceptable'] as $v) foreach ($ex[$v] ?? [] as $motif) if (fnmatch($motif, $rep)) return $v;
    return 'erreur';
}

// ---------------------------------------------------------------- annonces
// donneur Est (3) : Sud (0) parle le premier, puis Ouest, Nord, Est.
$ANNONCES = [
    ['titre' => 'Proposer avec environ 5 plis sûrs', 'niveau' => 'facile', 'qui' => 0, 'mains' => [0 => 'A R D 7 5 3 ♥, A 4 ♠, 8 5 2 ♣, 9 6 ♦'], 'avant' => [],
     'parfait' => ['prop:3'], 'leçon' => 'A-R-D et un As à côté : environ 5 plis, la promesse d\'une proposition.'],
    ['titre' => 'Passer sous la promesse', 'niveau' => 'facile', 'qui' => 0, 'mains' => [0 => 'R V 7 5 3 ♥, D 4 ♠, 8 5 2 ♣, R 6 2 ♦'], 'avant' => [],
     'parfait' => ['pass', 'wait'], 'leçon' => 'Aucun pli sûr hors des Rois : on ne propose pas une couleur creuse.'],
    ['titre' => 'La couleur longue d\'abord', 'niveau' => 'facile', 'qui' => 0, 'mains' => [0 => 'R D V 9 6 4 ♣, A 7 ♠, A 5 ♥, 8 6 3 ♦'], 'avant' => [],
     'parfait' => ['prop:1'], 'acceptable' => ['pass', 'wait'], 'leçon' => 'On propose sa longue (six trèfles), pas la couleur de ses As.'],
    ['titre' => 'Emballer avec 3 plis d\'appoint', 'niveau' => 'facile', 'qui' => 2, 'mains' => [2 => 'A 6 2 ♥, A R 4 ♠, 8 7 5 2 ♣, 9 6 3 ♦'], 'avant' => [[0, 'pass'], [1, 'prop:3']],
     'parfait' => ['acc:1'], 'leçon' => 'As d\'atout et As-Roi à côté : les 3 plis qui complètent les 5 promis.'],
    ['titre' => 'Ne pas emballer avec 1 ou 2 plis', 'niveau' => 'facile', 'qui' => 2, 'mains' => [2 => '9 6 2 ♥, R 4 3 ♠, D 7 5 2 ♣, V 6 3 ♦'], 'avant' => [[0, 'pass'], [1, 'prop:3']],
     'parfait' => ['pass'], 'leçon' => 'Un Roi et une Dame ne font pas 3 plis : emballer, c\'est jouer la chute.'],
    ['titre' => 'Pas d\'emballage sans atout', 'niveau' => 'moyen', 'qui' => 2, 'mains' => [2 => 'A R 4 3 ♠, A R 5 2 ♣, V 6 3 2 ♦, 7 ♣'], 'avant' => [[0, 'pass'], [1, 'prop:3']],
     'parfait' => ['pass', 'prop:*'], 'leçon' => 'Sans cœur, les As latéraux se feront couper : on n\'emballe pas.'],
    ['titre' => 'Petite misère propre', 'niveau' => 'moyen', 'qui' => 1, 'mains' => [1 => '2 3 5 8 ♠, 2 4 7 ♥, 3 4 6 ♣, 2 5 9 ♦'], 'avant' => [[0, 'prop:2']],
     'parfait' => ['sp:PM', 'sp:GM'], 'acceptable' => ['pass', 'sp:GMT'], 'leçon' => 'Que des petites cartes : aucun pli ne peut être forcé.'],
    ['titre' => 'Misère avec deux honneurs dangereux', 'niveau' => 'moyen', 'qui' => 1, 'mains' => [1 => 'R 5 ♠, D 4 2 ♥, 2 3 6 8 ♣, 2 4 7 9 ♦'], 'avant' => [[0, 'prop:2']],
     'parfait' => ['pass'], 'leçon' => 'Deux honneurs mal gardés dans deux couleurs, un seul écart : la misère chute.'],
    ['titre' => 'Piccolo avec un As sec', 'niveau' => 'moyen', 'qui' => 1, 'mains' => [1 => 'A ♠, 2 3 5 7 ♥, 2 4 6 8 ♣, 3 5 7 9 ♦'], 'avant' => [[0, 'prop:2']],
     'parfait' => ['sp:PIC'], 'acceptable' => ['sp:PM'], 'leçon' => 'L\'As sec fait le pli exigé, le reste se défausse : le piccolo, mieux payé.'],
    ['titre' => 'Pas de piccolo avec As-Roi', 'niveau' => 'moyen', 'qui' => 1, 'mains' => [1 => 'A R ♠, 2 3 5 7 ♥, 2 4 6 ♣, 3 5 7 9 ♦'], 'avant' => [[0, 'prop:2']],
     'parfait' => ['pass'], 'acceptable' => ['acc:*'], 'leçon' => 'As-Roi dans la même couleur : deux prises probables, ni piccolo ni misère (emballer reste défendable).'],
    ['titre' => 'Abondance au nombre de plis sûrs', 'niveau' => 'difficile', 'qui' => 2, 'mains' => [2 => 'A R D V 10 9 8 ♥, A R ♠, 5 ♣, 4 3 2 ♦', 1 => 'R D 9 6 ♦'], 'avant' => [[0, 'pass'], [1, 'prop:2']],
     'parfait' => ['sp:AB9:3'], 'acceptable' => ['acc:*'], 'leçon' => 'Sept cœurs de tête et As-Roi de pique : neuf plis avec l\'entame, pas dix.'],
    ['titre' => 'Grand chelem visible', 'niveau' => 'difficile', 'qui' => 2, 'mains' => [2 => 'A R D V 10 9 8 7 6 5 ♥, A ♠, A ♣, A ♦', 1 => 'R D 9 6 ♦'], 'avant' => [[0, 'pass'], [1, 'prop:2']],
     'parfait' => ['sp:GC:3', 'sp:GC:-1'], 'acceptable' => ['sp:PC:*'], 'leçon' => 'Dix cœurs maîtres et trois As : les treize plis sont visibles.'],
];

// ------------------------------------------------------------ jeu de la carte
// Chaque situation : contrat, déclarants, pli(s) déjà joués, et le joueur qui doit jouer.
$CARTE = [
    ['titre' => 'Défense contre un solo : pas d\'entame atout', 'niveau' => 'moyen', 'contrat' => 'S6', 'atout' => 0, 'decl' => [3], 'qui' => 0,
     'mains' => [0 => '4 3 ♠, A R D 7 5 ♥, 9 8 2 ♣, 7 6 3 ♦'], 'plis' => [], 'pli' => [],
     'parfait' => ['*♥'], 'acceptable' => ['*♣', '*♦'], 'leçon' => 'Contre un joueur seul, on ne purge pas ses atouts : on joue sa longue maîtresse.'],
    ['titre' => 'Le partenaire tient le pli : jouer petit', 'niveau' => 'facile', 'contrat' => 'E8', 'atout' => 3, 'decl' => [1, 3], 'qui' => 0,
     'mains' => [0 => 'R 7 3 ♦, 8 5 ♥, D 9 4 2 ♣, V 10 6 3 ♠', 2 => 'A 9 5 ♦'], 'plis' => [], 'pli' => [[2, 'A ♦'], [3, '4 ♦']], 'meneur' => 2,
     'parfait' => ['3♦'], 'acceptable' => ['7♦'], 'leçon' => 'Le pli est gagné par l\'As du partenaire : on garde son Roi pour plus tard.'],
    ['titre' => 'Couper avec le plus petit atout suffisant', 'niveau' => 'facile', 'contrat' => 'E8', 'atout' => 3, 'decl' => [1, 3], 'qui' => 0,
     'mains' => [0 => 'D 9 3 ♥, A V 7 4 ♠, 9 8 6 5 3 2 ♦'], 'plis' => [], 'pli' => [[1, 'R ♣'], [2, '2 ♣'], [3, '5 ♣']], 'meneur' => 1,
     'parfait' => ['3♥'], 'acceptable' => ['9♥'], 'leçon' => 'Personne n\'a coupé : le 3 d\'atout suffit, on garde la Dame.'],
    ['titre' => 'Contre une abondance : garder ses maîtresses', 'niveau' => 'difficile', 'contrat' => 'AB9', 'atout' => 0, 'decl' => [3], 'qui' => 0,
     'mains' => [0 => 'A R 5 ♣, 7 4 2 ♦, 9 8 6 3 ♥, V 10 6 ♦'], 'plis' => [], 'pli' => [[3, 'A ♠']], 'meneur' => 3,
     'parfait' => ['2♦', '4♦', '7♦', '3♥', '6♥', '8♥', '9♥', '6♦', '10♦', 'V♦', '5♣'], 'leçon' => 'Sans atout, on défausse ses petites cartes et on garde As-Roi pour la fin.'],
    ['titre' => 'Entame en défense : la séquence maîtresse plutôt qu\'un petit singleton', 'niveau' => 'moyen', 'contrat' => 'E8', 'atout' => 3, 'decl' => [1, 3], 'qui' => 0,
     'mains' => [0 => 'A R 6 4 ♣, 3 ♦, 8 7 5 ♥, V 9 6 4 2 ♠'], 'plis' => [], 'pli' => [], 'meneur' => 0,
     'parfait' => ['A♣', 'R♣'], 'acceptable' => ['*♠'], 'leçon' => 'A-R encaissent sans rien donner ; pour l\'école belge, le petit singleton serait un « faux renom ».'],
];

// ------------------------------------------------------------------ passage
$bilan = ['parfait' => 0, 'acceptable' => 0, 'erreur' => 0];
$lignes = [];
foreach ($ANNONCES as $i => $ex) {
    $rep = [];
    for ($k = 0; $k < $ESSAIS; $k++) {
        $g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
        Engine::newDeal($g, distribuer($ex['mains'], 1000 * $i + $k));
        foreach ($ex['avant'] as [$s, $id]) if (!Engine::applyBid($g, $s, $id)) throw new Exception("{$ex['titre']} : annonce $id refusée pour $s");
        if (Engine::actor($g) !== $ex['qui']) throw new Exception("{$ex['titre']} : c'est à " . Engine::actor($g) . ' de parler');
        [$id] = Ai::chooseBid($g, $ex['qui']);
        $rep[] = $id;
    }
    $lignes[] = ['Annonces', $ex, $rep];
}
foreach ($CARTE as $i => $ex) {
    $rep = ['regles' => [], 'reseau' => []];
    for ($k = 0; $k < $ESSAIS; $k++) {
        $sim = new Sim();
        $sim->setContract($ex['contrat'], $ex['atout'], $ex['decl']);
        $mains = distribuer($ex['mains'], 5000 + 1000 * $i + $k, true);
        // les cartes du pli en cours sont déjà sorties des mains
        foreach ($ex['pli'] as [$s, $c]) { $cc = cartes($c)[0]; if (!in_array($cc, $mains[$s], true)) { $mains[$s][array_key_last($mains[$s])] = $cc; } }
        for ($s = 0; $s < 4; $s++) $sim->hands[$s] = B::mask($mains[$s]);
        $sim->leader = $ex['meneur'] ?? $ex['qui'];
        foreach ($ex['pli'] as [$s, $c]) $sim->play($s, cartes($c)[0]);
        foreach (['regles' => function () use ($sim, $ex) { return Heur::choose($sim, $ex['qui']); },
                  'reseau' => function () use ($sim, $ex) { return Nn::chooseSim($sim, $ex['qui']); }] as $who => $f) {
            $c = $f();
            $rep[$who][] = W::cardShort($c);
        }
    }
    $lignes[] = ['Jeu de la carte', $ex, $rep];
}

$parTheme = [];
foreach ($lignes as [$theme, $ex, $rep]) {
    echo "\n[$theme · {$ex['niveau']}] {$ex['titre']}\n";
    $series = isset($rep['regles']) ? $rep : ['IA' => $rep];
    foreach ($series as $who => $r) {
        $vs = array_map(function ($x) use ($ex) { return verdict($x, $ex); }, $r);
        $maj = array_count_values($vs); arsort($maj); $v = array_key_first($maj);
        $bilan[$v]++;
        $parTheme["$theme ($who)"][$v] = ($parTheme["$theme ($who)"][$v] ?? 0) + 1;
        printf("  %-7s %-10s %s\n", $who, strtoupper($v), implode(', ', $r));
    }
    echo "  leçon : {$ex['leçon']}\n";
}
echo "\nBilan : ", json_encode($bilan, JSON_UNESCAPED_UNICODE), "\n";
foreach ($parTheme as $t => $b) echo "  $t : ", json_encode($b, JSON_UNESCAPED_UNICODE), "\n";
