<?php
// Génère des positions d'entraînement : donnes jouées par 4 IA à pleine force ; à chaque carte non forcée,
// on enregistre la position (encodée du point de vue du joueur) et la valeur Monte-Carlo de chaque carte.
// Usage : php tools/nn/gen-data.php <donnes> <tirages> <fichier.jsonl> [part gardée des contrats courants] [pénalité]
//         (ex. 0.4 : on ne joue que 40 % des emballages, solos et trous, pour mieux couvrir misères et abondances)
//         pénalité (points, défaut 0) : retirée à la valeur des coups que les garde-fous de l'IA interdisent au réseau
//         (impasse sans marge, prise sûre refusée, honneur défaussé, petit atout entamé en défense), pour qu'il les apprenne
require __DIR__ . '/../../public/lib/Nn.php';

$N = (int)($argv[1] ?? 10);
$S = (int)($argv[2] ?? 64);
$out = $argv[3] ?? 'data.jsonl';
$keep = (float)($argv[4] ?? 1.0);
$PEN = (float)($argv[5] ?? 0.0);

require_once __DIR__ . '/gen-interdits.php';
$fh = fopen($out, 'a');
$deals = 0; $pos = 0; $t0 = microtime(true);

while ($deals < $N) {
    $g = ['dealer' => random_int(0, 3), 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
    Engine::newDeal($g);
    $guard = 0;
    while (in_array($g['phase'], ['bidding', 'discard', 'trump'], true) && $guard++ < 200) {
        if ($g['phase'] === 'discard') { for ($s = 0; $s < 4; $s++) if ($g['discards'][$s] === null) Ai::act($g, $s, 'expert'); continue; }
        Ai::act($g, Engine::actor($g), 'expert');
    }
    if ($g['phase'] !== 'playing') continue; // tout le monde a passé
    $k = $g['contract']['code'];
    if (($k[0] === 'E' || $k[0] === 'S' || $k === 'TROU') && mt_rand() / mt_getrandmax() > $keep) continue;
    $lines = '';
    while ($g['phase'] === 'playing') {
        $p = $g['play']['turn'];
        $legal = Engine::legalCards($g['hands'][$p], $g['play']['trick']);
        if (count($legal) === 1) { Engine::applyPlay($g, $p, $legal[0]); continue; }
        $sim = Ai::simFromGame($g);
        [$card] = Ai::chooseCard($g, $p, 'expert', $S, 60.0);
        $vals = Ai::$lastVals;
        // garde-fous : seulement là où l'IA s'en sert (emballages, solos, trous)
        if ($vals && $PEN > 0 && ($k[0] === 'E' || $k[0] === 'S' || $k === 'TROU')) foreach (interdits($sim, $p, $g['hands'][$p], $legal) as $c => $_) if (isset($vals[$c])) $vals[$c] -= $PEN;
        if ($vals) {
            $map = Nn::suitMap($g['contract']['trump']);
            $a = []; $d = [];
            foreach (Nn::encode($sim, $p) as $i => $v) { if ($v == 1.0) $a[] = $i; else $d[] = [$i, round($v, 4)]; }
            $v = [];
            foreach ($vals as $c => $x) $v[] = [Nn::toCanon($c, $map), round($x, 3)];
            $lines .= json_encode(['a' => $a, 'd' => $d, 'v' => $v, 'h' => Nn::toCanon(Ai::$lastHeur, $map), 'k' => $g['contract']['code']]) . "\n";
            $pos++;
        }
        Engine::applyPlay($g, $p, $card);
    }
    fwrite($fh, $lines);
    fflush($fh);
    $deals++;
}
fclose($fh);
fprintf(STDERR, "%d donnes, %d positions en %.0f s\n", $deals, $pos, microtime(true) - $t0);
