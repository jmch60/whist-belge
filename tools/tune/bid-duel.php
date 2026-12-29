<?php
// Duel duplicate entre deux réglages d'enchères. Chaque donne est jouée deux fois : réglage A aux places
// 0 et 2, puis aux places 1 et 3. Le jeu de la carte est identique pour tous (règles de jeu de l'IA).
// Usage : php tools/tune/bid-duel.php <donnes> '<réglage A en JSON>' '<réglage B en JSON>' [jeu] [filtre]
//         (réglage : uniquement les paramètres qui diffèrent de Ai::$BP ; jeu : normal | rapide)
//         filtre : ne joue la carte que si les enchères diffèrent entre les deux passages (écart nul sinon),
//         ce qui rend les duels au jeu « rapide » (lent) bien plus économiques.
require __DIR__ . '/../../public/lib/Ai.php';

$N = (int)($argv[1] ?? 10);
$base = Ai::$BP;
$PA = array_merge($base, json_decode($argv[2] ?? '{}', true) ?: []);
$PB = array_merge($base, json_decode($argv[3] ?? '{}', true) ?: []);
$play = $argv[4] ?? 'normal';
$filter = ($argv[5] ?? '') === 'filtre';

$sum = 0.0; $sq = 0.0; $n = 0; $diff = 0; $t0 = microtime(true);
$stats = ['A' => [], 'B' => []]; // contrats annoncés par chaque réglage : [nombre, points du camp déclarant]
while ($n < $N) {
    $g0 = ['dealer' => random_int(0, 3), 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
    Engine::newDeal($g0);
    for ($s = 0; $s < 4; $s++) $g0['ai']['eval' . $s] = Ai::evaluateHand($g0, $s); // une seule évaluation par main
    $tot = ['A' => 0, 'B' => 0];
    $labels = [];
    $runs = [];
    foreach ([['A', 'B', 'A', 'B'], ['B', 'A', 'B', 'A']] as $who) {
        $g = $g0;
        $guard = 0;
        while (in_array($g['phase'], ['bidding', 'discard', 'trump'], true) && $guard++ < 400) {
            if ($g['phase'] === 'discard') { for ($s = 0; $s < 4; $s++) if ($g['discards'][$s] === null) Ai::act($g, $s, $play); continue; }
            $p = Engine::actor($g);
            Ai::$BP = $who[$p] === 'A' ? $PA : $PB;
            Ai::act($g, $p, 'expert');
        }
        Ai::$BP = $base;
        $runs[] = [$who, $g];
    }
    $same = $filter && json_encode([$runs[0][1]['contract'] ?? null, $runs[0][1]['hands']]) === json_encode([$runs[1][1]['contract'] ?? null, $runs[1][1]['hands']]);
    if ($same) { $n++; continue; } // mêmes enchères : écart nul en espérance, inutile de jouer la carte
    foreach ($runs as [$who, $g]) {
        $guard = 0;
        while ($g['phase'] !== 'end' && $g['phase'] !== 'allpass' && $guard++ < 400) {
            if ($g['phase'] === 'discard') { for ($s = 0; $s < 4; $s++) if ($g['discards'][$s] === null) Ai::act($g, $s, $play); continue; }
            $p = Engine::actor($g);
            Ai::$BP = $who[$p] === 'A' ? $PA : $PB;
            Ai::act($g, $p, $g['phase'] === 'playing' ? $play : 'expert');
        }
        Ai::$BP = $base;
        if ($g['phase'] === 'end') {
            for ($s = 0; $s < 4; $s++) $tot[$who[$s]] += $g['result']['deltas'][$s];
            $c = $g['contract'];
            $side = $who[$c['declarers'][0]];
            $k = $c['code'][0] === 'E' ? 'Emballage' : ($c['code'][0] === 'S' ? 'Seul' : (strpos($c['code'], 'AB') === 0 ? 'Abondance' : $c['code']));
            $pts = 0; foreach ($c['declarers'] as $d) $pts += $g['result']['deltas'][$d];
            $stats[$side][$k][0] = ($stats[$side][$k][0] ?? 0) + 1;
            $stats[$side][$k][1] = ($stats[$side][$k][1] ?? 0) + $pts;
            $labels[] = $c['code'] . json_encode($c['declarers']);
        } else $labels[] = 'passe';
    }
    if ($labels[0] !== $labels[1]) $diff++;
    $d = ($tot['A'] - $tot['B']) / 2;
    $sum += $d; $sq += $d * $d; $n++;
}
echo json_encode(['n' => $n, 'sum' => $sum, 'sq' => $sq, 'diff' => $diff, 'stats' => $stats, 's' => round(microtime(true) - $t0, 1)]), "\n";
