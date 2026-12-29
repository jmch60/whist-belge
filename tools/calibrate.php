<?php
// Calibration des estimations de levées (formule) contre des parties simulées.
require __DIR__ . '/../public/lib/Ai.php';
$N = (int)($argv[1] ?? 1500);
$pairBins = []; $soloBins = []; $misBins = [];
for ($i = 0; $i < $N; $i++) {
    $deck = range(0, 51); shuffle($deck);
    $hands = array_chunk($deck, 13);
    // paire : proposeur = meilleure formule seule, partenaire = meilleure formule partenaire
    $best = [-1, -1, -1]; // seat, suit, f
    for ($s = 0; $s < 4; $s++) for ($t = 0; $t < 4; $t++) { $f = Ai::formulaTricks($hands[$s], $t); if ($f > $best[2]) $best = [$s, $t, $f]; }
    [$ps, $tr, $f] = $best;
    $bp = [-1, -1];
    for ($s = 0; $s < 4; $s++) if ($s !== $ps) { $fp = Ai::formulaTricks($hands[$s], $tr, true); if ($fp > $bp[1]) $bp = [$s, $fp]; }
    $sim = new Sim(); $sim->setContract('E8', $tr, [$ps, $bp[0]]);
    for ($s = 0; $s < 4; $s++) $sim->hands[$s] = B::mask($hands[$s]);
    $sim->leader = random_int(0, 3);
    Ai::rollout($sim);
    $k = (int)round($f + $bp[1]);
    $pairBins[$k][] = $sim->tricks[$ps] + $sim->tricks[$bp[0]];
    // solo
    $sim = new Sim(); $sim->setContract('S6', $tr, [$ps]);
    for ($s = 0; $s < 4; $s++) $sim->hands[$s] = B::mask($hands[$s]);
    $sim->leader = ($ps + 1) % 4;
    Ai::rollout($sim);
    $soloBins[(int)round($f)][] = $sim->tricks[$ps];
}
echo "PAIRE  f+fp -> levées moyennes (n)\n";
ksort($pairBins);
foreach ($pairBins as $k => $v) printf("  %2d -> %.2f  P(>=8)=%.2f (n=%d)\n", $k, array_sum($v) / count($v), count(array_filter($v, function ($x) { return $x >= 8; })) / count($v), count($v));
echo "SOLO  f -> levées moyennes\n";
ksort($soloBins);
foreach ($soloBins as $k => $v) printf("  %2d -> %.2f  P(>=6)=%.2f P(>=9)=%.2f (n=%d)\n", $k, array_sum($v) / count($v), count(array_filter($v, function ($x) { return $x >= 6; })) / count($v), count(array_filter($v, function ($x) { return $x >= 9; })) / count($v), count($v));
