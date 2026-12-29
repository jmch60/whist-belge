<?php
// Auto-test : fait jouer 4 IA sur N donnes, vérifie la cohérence et mesure les temps.
// Usage : php tools/selfplay.php [donnes=30] [niveau=expert] [options]
// options : liste séparée par des virgules parmi piccolissimo, trouRoyal, jeuBlanc, friche, bili, alterne (règles optionnelles)
require __DIR__ . '/../public/lib/Ai.php';

$N = (int)($argv[1] ?? 30);
$level = $argv[2] ?? 'expert';
$opt = array_filter(explode(',', $argv[3] ?? ''));
$opts = W::cleanOpts(['piccolissimo' => in_array('piccolissimo', $opt, true), 'trouRoyal' => in_array('trouRoyal', $opt, true),
    'jeuBlanc' => in_array('jeuBlanc', $opt, true), 'passe' => in_array('alterne', $opt, true) ? 'alterne' : (in_array('bili', $opt, true) ? 'bili' : (in_array('friche', $opt, true) ? 'friche' : 'none'))]);
$g = ['dealer' => 0, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'opts' => $opts];
$modes = [];
Engine::newDeal($g);
$stats = []; $tmax = ['bid' => 0, 'play' => 0]; $tsum = ['bid' => 0, 'play' => 0]; $tn = ['bid' => 0, 'play' => 0];
$deals = 0; $allpass = 0; $guard = 0;
while ($deals < $N && $guard++ < 100000) {
    if ($g['phase'] === 'allpass') { $allpass++; $deals++; Engine::afterAllPass($g); continue; }
    if ($g['phase'] === 'bili') {
        for ($s = 0; $s < 4; $s++) if ($g['phase'] === 'bili' && $s !== $g['dealer'] && $g['bili']['gives'][$s] === null) Ai::act($g, $s, $level);
        foreach ($g['hands'] as $h) if (count($h) !== 13) { echo 'ECHEC bili : main de ' . count($h) . " cartes\n"; exit(1); }
        continue;
    }
    if ($g['phase'] === 'end') {
        $r = $g['result'];
        $k = preg_replace('/ [♠♣♦♥]$/u', '', $r['label']);
        $stats[$k] = $stats[$k] ?? [0, 0];
        $stats[$k][0]++; if ($r['ok']) $stats[$k][1]++;
        if (array_sum($r['deltas']) === 0 && false) echo "";
        $deals++;
        if (!empty($g['mode'])) $modes[$g['mode']] = ($modes[$g['mode']] ?? 0) + 1;
        Engine::nextDeal($g);
        continue;
    }
    if ($g['phase'] === 'discard') {
        for ($s = 0; $s < 4; $s++) if ($g['discards'][$s] === null) Ai::act($g, $s, $level);
        continue;
    }
    $p = Engine::actor($g);
    $kind = $g['phase'] === 'playing' ? 'play' : 'bid';
    $t0 = microtime(true);
    $ok = Ai::act($g, $p, $level);
    $dt = microtime(true) - $t0;
    $tmax[$kind] = max($tmax[$kind], $dt); $tsum[$kind] += $dt; $tn[$kind]++;
    if (!$ok) { echo "ECHEC action phase {$g['phase']} siège $p\n"; print_r($g['auction'] ?? null); exit(1); }
}
ksort($stats);
echo "Donnes: $deals (toutes passes: $allpass)" . ($modes ? ' — jouées après ' . implode(', ', array_map(function ($k, $v) { return "$k : $v"; }, array_keys($modes), $modes)) : '') . "\n";
foreach ($stats as $k => [$n, $w]) printf("  %-28s %3d  réussis %3d (%d%%)\n", $k, $n, $w, round(100 * $w / $n));
printf("Scores: %s\n", implode(' / ', $g['scores']));
foreach (['bid', 'play'] as $k) if ($tn[$k]) printf("%s: moyenne %.0f ms, max %.0f ms (%d décisions)\n", $k, 1000 * $tsum[$k] / $tn[$k], 1000 * $tmax[$k], $tn[$k]);
