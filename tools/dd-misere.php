<?php
// Analyse « à cartes ouvertes » d'une misère : la défense peut-elle forcer le déclarant à prendre un pli ?
// Recherche exhaustive (défense coopérative, chacun connaît toutes les mains), avec mémoïsation.
// Usage : php tools/dd-misere.php
ob_start(); require __DIR__ . '/analyse-coup.php'; ob_end_clean();

/** true si la défense peut obliger $decl à gagner au moins un pli à partir de cette position. */
function forced(array $hands, int $leader, array $trick, int $decl, array &$memo): bool
{
    if (!$trick) {
        if (!$hands[0] && !$hands[1] && !$hands[2] && !$hands[3]) return false;
        $key = implode(',', $hands) . ':' . $leader;
        if (isset($memo[$key])) return $memo[$key];
    }
    $p = ($leader + count($trick)) % 4;
    $h = $hands[$p];
    $legal = $h;
    if ($trick) { $led = intdiv($trick[0], 13); $f = $h & (8191 << (13 * $led)); if ($f) $legal = $f; }
    $res = $p !== $decl ? false : true; // défense : cherche un coup gagnant ; déclarant : cherche à s'échapper
    foreach (B::cards($legal) as $c) {
        $nh = $hands; $nh[$p] &= ~(1 << $c);
        $nt = $trick; $nt[] = $c;
        if (count($nt) === 4) {
            $led = intdiv($nt[0], 13); $bi = 0;
            for ($i = 1; $i < 4; $i++) if (intdiv($nt[$i], 13) === $led && $nt[$i] > $nt[$bi]) $bi = $i;
            $w = ($leader + $bi) % 4;
            $r = $w === $decl ? true : forced($nh, $w, [], $decl, $memo);
        } else {
            $r = forced($nh, $leader, $nt, $decl, $memo);
        }
        if ($p !== $decl && $r) { $res = true; break; }
        if ($p === $decl && !$r) { $res = false; break; }
    }
    if (!$trick) $memo[$key] = $res;
    return $res;
}

$g = etat($d3, 4, 3);
$hands = array_map(function ($h) { return B::mask($h); }, $g['hands']);
$trick = array_map(function ($x) { return $x['card']; }, $g['play']['trick']);
echo "Misère sur table d'Ouest, pli 4 : Est (absent à ♠) défausse…\n";
foreach (Engine::legalCards($g['hands'][3], $g['play']['trick']) as $c) {
    $memo = [];
    $t0 = microtime(true);
    $nh = $hands; $nh[3] &= ~(1 << $c);
    $nt = array_merge($trick, [$c]);
    $led = intdiv($nt[0], 13); $bi = 0;
    for ($i = 1; $i < 4; $i++) if (intdiv($nt[$i], 13) === $led && $nt[$i] > $nt[$bi]) $bi = $i;
    $w = ($g['play']['leader'] + $bi) % 4;
    $r = $w === 1 ? true : forced($nh, $w, [], 1, $memo);
    printf("  %-4s : %s  (%.1f s)\n", W::cardShort($c), $r ? 'la défense PEUT faire chuter la misère' : 'misère imbattable', microtime(true) - $t0);
}

// Coup par coup : à quel moment la défense a-t-elle perdu la possibilité de battre la misère ?
echo "\nSuivi de la donne réelle :\n";
$memo = [];
$state = function (int $n, int $k) use ($d3) {
    $g = etat($d3, $n, $k);
    return [array_map(function ($h) { return B::mask($h); }, $g['hands']), $g['play']['leader'], array_map(function ($x) { return $x['card']; }, $g['play']['trick']), $g];
};
$names = ['Sud', 'Ouest', 'Nord', 'Est'];
$prev = null;
for ($n = 2; $n <= 13; $n++) for ($k = 0; $k < 4; $k++) {
    [$hh, $l, $tt, $gg] = $state($n, $k);
    $ok = forced($hh, $l, $tt, 1, $memo);
    if ($prev === true && !$ok) {
        $pn = $k === 0 ? $n - 1 : $n; $pk = $k === 0 ? 3 : $k - 1;
        [$l0, $cs] = $d3['plis'][$pn - 1];
        printf("  Pli %d : %s joue %s → la misère devient imbattable.\n", $pn, $names[($l0 + $pk) % 4], $cs[$pk]);
    }
    $prev = $ok;
    if (!$ok) break 2;
}
