<?php
// Coups écartés par les garde-fous de l'IA (partagé par gen-data.php et les mesures).
/** Coups que les garde-fous de l'IA écartent : cartes => true. */
function interdits(Sim $sim, int $p, array $hand, array $legal): array
{
    $h = Heur::choose($sim, $p);
    $out = [];
    $tk = $sim->trick;
    foreach ($legal as $c) {
        if ($c === $h) continue;
        if (Heur::$lock || Heur::$take) { $out[$c] = true; continue; }
        $su = intdiv($c, 13);
        if ($tk && $c % 13 >= 9 && $su !== intdiv($tk[0][1], 13) && $su !== $sim->trump
            && array_filter($hand, function ($x) use ($su) { return intdiv($x, 13) === $su && $x % 13 < 9; })) $out[$c] = true;
        if (!$tk && !$sim->isDecl[$p] && $sim->trump >= 0 && $su === $sim->trump && $c % 13 < 9 && intdiv($h, 13) !== $sim->trump) $out[$c] = true;
    }
    return $out;
}
