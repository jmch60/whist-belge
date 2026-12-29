<?php
// Analyse de coups de l'IA sur des donnes reconstituées (d'après des captures de parties réelles) :
// coup heuristique, moyennes Monte-Carlo par carte, et choix final sur 20 essais.
// Usage : php tools/analyse-coup.php
require __DIR__ . '/../public/lib/Ai.php';

function c(string $s): int
{
    $suit = ['♠' => 0, '♣' => 1, '♦' => 2, '♥' => 3][mb_substr($s, -1)];
    $r = ['2' => 0, '3' => 1, '4' => 2, '5' => 3, '6' => 4, '7' => 5, '8' => 6, '9' => 7, '10' => 8, 'V' => 9, 'D' => 10, 'R' => 11, 'A' => 12][mb_substr($s, 0, -1)];
    return $suit * 13 + $r;
}

/** État juste avant la carte $k (0..3) du pli $n (1..13). Plis : [entameur, [cartes dans l'ordre du jeu]]. */
function etat(array $donne, int $n, int $k): array
{
    $hands = [[], [], [], []];
    foreach ($donne['plis'] as [$l, $cs]) foreach ($cs as $i => $x) $hands[($l + $i) % 4][] = c($x);
    $first = $donne['plis'][0][0];
    $g = ['dealer' => ($first + 3) % 4, 'hands' => $hands, 'origHands' => $hands, 'discards' => [null, null, null, null], 'phase' => 'playing',
        'contract' => $donne['contrat'] + ['label' => $donne['contrat']['code'], 'leader' => $first, 'suit' => $donne['contrat']['trump']]];
    $g['play'] = ['leader' => $first, 'turn' => $first, 'trick' => [], 'tricks' => [0, 0, 0, 0], 'history' => [], 'last' => null, 'exposed' => false, 'voids' => array_fill(0, 4, [0, 0, 0, 0])];
    foreach ($donne['plis'] as $t => [$l, $cs]) foreach ($cs as $i => $x) {
        if ($t === $n - 1 && $i === $k) return $g;
        Engine::applyPlay($g, ($l + $i) % 4, c($x));
    }
    return $g;
}

function analyse(array $donne, int $n, int $k, string $titre): void
{
    $g = etat($donne, $n, $k);
    $p = $g['play']['turn'];
    echo "\n== $titre\n";
    $base = Ai::simFromGame($g);
    $h = Heur::choose($base, $p);
    echo 'Heuristique : ' . W::cardShort($h) . ' — ' . Heur::$why . "\n";
    $picks = [];
    for ($i = 0; $i < 20; $i++) { [$cc] = Ai::chooseCard($g, $p, 'expert'); $picks[W::cardShort($cc)] = ($picks[W::cardShort($cc)] ?? 0) + 1; }
    echo '  Choix final sur 20 essais : ' . json_encode($picks, JSON_UNESCAPED_UNICODE) . "\n";
}

// Donne 1 — Sud (0) et Est (3) en Emballage 8 ♥
$d1 = ['contrat' => ['code' => 'E8', 'trump' => 3, 'declarers' => [0, 3], 'target' => 8], 'plis' => [
    [3, ['R♥', '2♥', '7♥', '8♥']], [3, ['A♥', '3♥', '9♥', '10♥']], [3, ['D♦', '4♦', '2♦', '7♦']],
    [3, ['V♦', 'R♦', 'A♦', '9♦']], [1, ['10♦', '3♠', '3♦', 'V♥']], [0, ['2♣', '5♣', 'V♣', 'D♣']],
    [3, ['10♣', '3♣', '6♣', 'R♣']], [2, ['A♣', '7♣', '4♣', '8♣']], [2, ['R♠', '8♠', '2♠', 'V♠']],
    [2, ['5♠', '10♠', '4♠', 'A♠']], [1, ['5♦', '6♠', '4♥', '9♣']], [3, ['5♥', 'D♥', '6♦', '7♠']],
    [0, ['9♠', '8♦', 'D♠', '6♥']],
]];
analyse($d1, 3, 2, 'Donne 1, pli 3 : Est entame D♦, Sud 4♦ — Ouest (A♦…) ?');
analyse($d1, 6, 2, 'Donne 1, pli 6 : Sud entame 2♣, Ouest 5♣ — Nord (A♣ R♣ V♣) ?');

// Donne 2 — Sud (0) et Est (3) à l'atout ♥ ; les deux adversaires ne fournissent plus à l'atout depuis le pli 6
$d2 = ['contrat' => ['code' => 'E8', 'trump' => 3, 'declarers' => [0, 3], 'target' => 8], 'plis' => [
    [2, ['V♣', '4♥', '2♣', '3♣']], [3, ['V♥', 'A♥', '3♥', '6♥']], [0, ['A♣', '5♣', '4♣', '3♦']],
    [0, ['R♣', '7♣', '10♣', '4♠']], [0, ['D♣', '5♥', '2♦', '7♥']], [3, ['D♥', '2♥', '2♠', '4♦']],
    [3, ['A♦', '3♠', '6♦', '8♦']], [3, ['R♥', '8♥', '7♦', '6♠']], [3, ['5♦', '10♥', '10♦', '9♦']],
    [0, ['9♣', '9♠', '7♠', 'D♦']], [0, ['8♣', 'R♠', '8♠', 'V♠']], [0, ['6♣', 'R♦', '10♠', 'D♠']],
    [0, ['5♠', 'A♠', 'V♦', '9♥']],
]];
analyse($d2, 8, 0, 'Donne 2, pli 8 : Est entame (R♥ 9♥ D♦ 5♦ D♠ V♠), adversaires sans atout ?');

// Donne 3 — Ouest (1) en grande misère sur table, Sud (JM) donneur
$d3 = ['contrat' => ['code' => 'GMT', 'trump' => -1, 'declarers' => [1], 'target' => 0], 'plis' => [
    [1, ['3♣', '10♣', 'R♣', 'A♣']], [0, ['A♠', '8♠', 'R♠', 'V♠']], [0, ['D♠', '6♠', '9♠', '5♠']],
    [0, ['10♠', '4♠', '7♠', '2♣']], [0, ['D♣', '8♣', '9♣', 'V♣']], [0, ['3♥', '4♥', 'A♥', 'D♥']],
    [2, ['5♣', 'R♦', 'A♦', '4♣']], [2, ['8♦', '7♦', '6♦', '5♦']], [2, ['10♦', '2♦', '3♦', '9♦']],
    [2, ['2♠', '10♥', '5♥', '6♣']], [2, ['D♦', '9♥', '6♥', 'V♦']], [2, ['3♠', '8♥', '7♥', '7♣']],
    [2, ['R♥', '2♥', 'V♥', '4♦']],
]];
analyse($d3, 4, 3, 'Donne 3, pli 4 : misère sur table d\'Ouest, Est ne peut fournir à ♠ — que défausser ?');
