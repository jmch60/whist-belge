<?php
// Convertit des positions d'entraînement au format de la version 5 : garde la position brute (entrées 0-672)
// et y ajoute les repères de joueur calculés par Nn::derive(). Les enchères et appels éventuels sont retirés.
// Usage : php tools/nn/derive-data.php <entrée.jsonl> <sortie.jsonl>
require __DIR__ . '/../../public/lib/Nn.php';

[, $in, $out] = $argv;
$fi = fopen($in, 'r'); $fo = fopen($out, 'w');
$n = 0;
while (($l = fgets($fi)) !== false) {
    if (trim($l) === '') continue;
    $r = json_decode($l, true);
    $f = [];
    foreach ($r['a'] as $i) if ($i < Nn::BASE) $f[$i] = 1.0;
    foreach ($r['d'] as [$i, $v]) if ($i < Nn::BASE) $f[$i] = $v;
    $f += Nn::derive($f);
    $a = []; $d = [];
    foreach ($f as $i => $v) { if ($v == 1.0) $a[] = $i; else $d[] = [$i, round($v, 4)]; }
    $r['a'] = $a; $r['d'] = $d;
    fwrite($fo, json_encode($r) . "\n");
    $n++;
}
fclose($fo);
fprintf(STDERR, "%s : %d positions\n", basename($out), $n);
