<?php
// Calibration des misères : taux simulé (évaluation d'enchère) contre résultat réel face à des défenseurs experts.
require __DIR__ . '/../public/lib/Ai.php';
$N = (int)($argv[1] ?? 120);
$bins = [];
$done = 0; $tries = 0;
while ($done < $N && $tries++ < 20000) {
    $g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
    Engine::newDeal($g);
    $ev = Ai::evaluateHand($g, 0);
    foreach (['GM', 'PM', 'PIC'] as $code) {
        $p = $ev['mis'][$code];
        if ($p < 0.35) continue;
        $h = $g;
        $h['contract'] = ['code' => $code, 'suit' => -1, 'trump' => -1, 'declarers' => [0], 'target' => W::target($code), 'label' => $code, 'leader' => 0];
        $h['play'] = ['leader' => 0, 'turn' => 0, 'trick' => [], 'tricks' => [0, 0, 0, 0], 'history' => [], 'last' => null, 'exposed' => false, 'voids' => array_fill(0, 4, [0, 0, 0, 0])];
        $h['phase'] = $code === 'PM' ? 'discard' : 'playing';
        if ($code === 'PM') for ($s = 0; $s < 4; $s++) Ai::act($h, $s, 'normal');
        $guard = 0;
        while ($h['phase'] === 'playing' && $guard++ < 60) { $q = Engine::actor($h); Ai::act($h, $q, 'expert'); }
        $ok = $h['result']['ok'] ? 1 : 0;
        $b = $code . ' ' . number_format(floor($p * 10) / 10, 1);
        $bins[$b][] = $ok;
        $done++;
        break;
    }
}
ksort($bins);
foreach ($bins as $k => $v) printf("%-8s réel %.2f (n=%d)\n", $k, array_sum($v) / count($v), count($v));
