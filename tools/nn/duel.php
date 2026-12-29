<?php
// Duel « duplicate » entre deux façons de jouer la carte (enchères identiques, faites par l'IA actuelle) :
// chaque donne est jouée deux fois en échangeant les places des deux joueurs comparés, ce qui gomme la chance.
// Usage : php tools/nn/duel.php <donnes> <jeuA> <jeuB>   (jeux : heur | heur0 | sansappel | appelN | ancien | atout0 | enchere0 | expert | rapide | reseau)
// Sortie (une ligne JSON) : somme des écarts A − B en points, somme des carrés, nombre de donnes.
require __DIR__ . '/../../public/lib/Nn.php';

$N = (int)($argv[1] ?? 10);
$A = $argv[2] ?? 'reseau';
$Bp = $argv[3] ?? 'heur';

function joue(array $g, int $p, string $pol): int
{
    switch ($pol) {
        case 'heur': [$c] = Ai::chooseCard($g, $p, 'normal'); return $c;
        case 'heur0': Heur::$cashTopSecond = false; [$c] = Ai::chooseCard($g, $p, 'normal'); Heur::$cashTopSecond = true; return $c; // version précédente de la règle
        case 'sansappel': Heur::$conv = 0; [$c] = Ai::chooseCard($g, $p, 'normal'); Heur::$conv = 7; return $c; // sans conventions d'appel
        case 'ancien': Heur::$drawAll = false; Heur::$bidAware = false; [$c] = Ai::chooseCard($g, $p, 'normal'); Heur::$drawAll = true; Heur::$bidAware = true; return $c;
        case 'atout0': Heur::$drawAll = false; [$c] = Ai::chooseCard($g, $p, 'normal'); Heur::$drawAll = true; return $c;
        case 'enchere0': Heur::$bidAware = false; [$c] = Ai::chooseCard($g, $p, 'normal'); Heur::$bidAware = true; return $c;
        case 'petitatout0': Heur::$smallTr = false; [$c] = Ai::chooseCard($g, $p, 'normal'); Heur::$smallTr = true; return $c;
        case 'expert0': Heur::$firmOn = false; [$c] = Ai::chooseCard($g, $p, 'expert'); Heur::$firmOn = true; return $c;
        case 'expertnn': Ai::$useNet = true; [$c] = Ai::chooseCard($g, $p, 'expert'); Ai::$useNet = false; return $c; // experte, réseau en coup de départ
        case 'expertnn2': case 'expertnn4': // réseau en coup de départ, simulations moins promptes à le remplacer
            Ai::$useNet = true; Ai::$netTrust = $pol === 'expertnn2' ? 2.0 : 4.0;
            [$c] = Ai::chooseCard($g, $p, 'expert'); Ai::$useNet = false; Ai::$netTrust = 1.0; return $c;
        case 'appeltot': Sim::$callAfterTrump = false; [$c] = Ai::chooseCard($g, $p, 'normal'); Sim::$callAfterTrump = true; return $c; // ancienne lecture : appel dès la première entame
        case 'expert': [$c] = Ai::chooseCard($g, $p, 'expert'); return $c;
        case 'dt0': case 'dt1': // entame d'un petit atout en défense proposée par le réseau
            Ai::$netDefTrump = $pol === 'dt1'; Ai::$useNet = true;
            [$c] = Ai::chooseCard($g, $p, 'expert', 40, 10.0); Ai::$netDefTrump = true; Ai::$useNet = false; return $c;
        case 'hon0': case 'hon1': // défausse d'honneur proposée par le réseau
            Ai::$netHonour = $pol === 'hon1'; Ai::$useNet = true;
            [$c] = Ai::chooseCard($g, $p, 'expert', 40, 10.0); Ai::$netHonour = true; Ai::$useNet = false; return $c;
        case 'take0': case 'take1': // le réseau peut-il remplacer une prise sûre par un petit ?
            Ai::$netTake = $pol === 'take1'; Ai::$useNet = true;
            [$c] = Ai::chooseCard($g, $p, 'expert', 40, 10.0); Ai::$netTake = true; Ai::$useNet = false; return $c;
        case 'bud0': case 'bud1': case 'bud2': // marge de plis du déclarant (prise obligatoire avec la carte maîtresse en 2e main)
            Heur::$budgetCash = $pol === 'bud0' ? -99 : (int)$pol[3]; Ai::$useNet = true;
            [$c] = Ai::chooseCard($g, $p, 'expert', 40, 10.0); Heur::$budgetCash = 2; Ai::$useNet = false; return $c;
        case 'rapide': [$c] = Ai::chooseCard($g, $p, 'expert', 40, 10.0); return $c;
        case 'reseau': return Nn::chooseSim(Ai::simFromGame($g), $p);
        case 'hybride': // réseau pour les emballages, solos et trous ; règles de jeu pour les misères et abondances
            $k = $g['contract']['code'];
            if ($k[0] === 'E' || $k[0] === 'S' || $k === 'TROU') return Nn::chooseSim(Ai::simFromGame($g), $p);
            [$c] = Ai::chooseCard($g, $p, 'normal'); return $c;
    }
    if (preg_match('/^appel(\d)(k0)?(r0)?(d0)?$/', $pol, $mm)) { // appels partiels (k0 : pas d'appel avec un Roi, r0 : pas de refus)
        Heur::$conv = (int)$mm[1]; Heur::$sigKing = empty($mm[2]); Heur::$sigRefuse = empty($mm[3]); Heur::$readD = empty($mm[4]);
        [$c] = Ai::chooseCard($g, $p, 'normal');
        Heur::$conv = 7; Heur::$sigKing = true; Heur::$sigRefuse = true; Heur::$readD = true;
        return $c;
    }
    throw new Exception("jeu inconnu $pol");
}

$sum = 0.0; $sq = 0.0; $n = 0; $t0 = microtime(true); $byKind = [];
while ($n < $N) {
    $g = ['dealer' => random_int(0, 3), 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
    Engine::newDeal($g);
    $guard = 0;
    while (in_array($g['phase'], ['bidding', 'discard', 'trump'], true) && $guard++ < 200) {
        if ($g['phase'] === 'discard') { for ($s = 0; $s < 4; $s++) if ($g['discards'][$s] === null) Ai::act($g, $s, 'expert'); continue; }
        Ai::act($g, Engine::actor($g), 'expert');
    }
    if ($g['phase'] !== 'playing') continue;
    $tot = ['A' => 0, 'B' => 0];
    foreach ([['A', 'B', 'A', 'B'], ['B', 'A', 'B', 'A']] as $who) {
        $h = $g;
        while ($h['phase'] === 'playing') {
            $p = $h['play']['turn'];
            $pol = $who[$p] === 'A' ? $A : $Bp;
            Engine::applyPlay($h, $p, joue($h, $p, $pol));
        }
        for ($s = 0; $s < 4; $s++) $tot[$who[$s]] += $h['result']['deltas'][$s];
    }
    $d = ($tot['A'] - $tot['B']) / 2; // écart moyen par passage
    $sum += $d; $sq += $d * $d; $n++;
    $k = $g['contract']['code']; $k = $k[0] === 'E' ? 'Emballage' : ($k[0] === 'S' ? 'Seul' : (strpos($k, 'AB') === 0 ? 'Abondance' : $k));
    $byKind[$k] = [($byKind[$k][0] ?? 0) + $d, ($byKind[$k][1] ?? 0) + 1];
}
echo json_encode(['A' => $A, 'B' => $Bp, 'n' => $n, 'sum' => $sum, 'sq' => $sq, 'k' => $byKind, 's' => round(microtime(true) - $t0, 1)]), "\n";
