<?php
// Tests du moteur : barème officiel et scénarios d'enchères. Usage : php tools/test-rules.php
require __DIR__ . '/../public/lib/Engine.php';
$fail = 0; $n = 0;
function eq($got, $exp, string $what): void
{
    global $fail, $n; $n++;
    if ($got !== $exp) { $fail++; echo "ÉCHEC $what : obtenu " . json_encode($got) . ", attendu " . json_encode($exp) . "\n"; }
}

// --- Barème (valeurs du tableau officiel, colonne par colonne)
$emb = [
    8 => [1 => -28, 7 => -10, 8 => 7, 9 => 10, 12 => 19, 13 => 30],
    9 => [1 => -34, 8 => -13, 9 => 10, 12 => 19, 13 => 30],
    10 => [1 => -40, 9 => -16, 10 => 13, 12 => 19, 13 => 30],
    11 => [1 => -46, 10 => -19, 11 => 16, 12 => 19, 13 => 30],
    12 => [1 => -55, 11 => -25, 12 => 22, 13 => 30],
    13 => [1 => -66, 12 => -33, 13 => 30],
];
foreach ($emb as $k => $rows) foreach ($rows as $t => $v) eq(W::embScore($k, $t), $v, "Emballage $k avec $t plis");
$solo = [
    6 => [1 => [-27, 18], 5 => [-15, 10], 6 => [12, 0], 7 => [15, 0], 8 => [18, 0], 11 => [18, 0]],
    7 => [1 => [-33, 22], 6 => [-18, 12], 7 => [15, 0], 8 => [18, 0]],
    8 => [1 => [-42, 28], 7 => [-24, 16], 8 => [21, 0], 12 => [21, 0]],
];
foreach ($solo as $k => $rows) foreach ($rows as $t => $v) eq(W::soloScore($k, $t), $v, "Seul $k avec $t plis");

$c = ['code' => 'PM', 'declarers' => [0, 1]];
eq(W::score($c, [0, 2, 5, 5])['deltas'], [18, -18, 12, 12], 'Petite misère à deux, un chuté');
$c = ['code' => 'GMT', 'declarers' => [0, 1, 2]];
eq(W::score($c, [1, 1, 1, 10])['deltas'], [-72, -72, -72, 144], 'Misère sur table à trois, tous chutés');
$c = ['code' => 'PIC', 'declarers' => [2]];
eq(W::score($c, [4, 4, 1, 4])['deltas'], [0, 0, 30, 0], 'Piccolo réussi');
eq(W::score($c, [4, 3, 2, 4])['deltas'], [20, 20, -30, 20], 'Piccolo chuté');
$c = ['code' => 'TROU', 'declarers' => [0, 2]];
eq(W::score($c, [5, 0, 4, 4])['deltas'], [15, 0, 15, 0], 'Trou réussi');
eq(W::score($c, [8, 0, 5, 0])['deltas'], [30, 0, 30, 0], 'Trou 13 plis');
eq(W::score($c, [4, 4, 4, 1])['deltas'], [0, 15, 0, 15], 'Trou chuté');
$c = ['code' => 'AB10', 'declarers' => [3]];
eq(W::score($c, [1, 1, 1, 10])['deltas'], [0, 0, 0, 45], 'Abondance 10 réussie');
eq(W::score($c, [2, 1, 1, 9])['deltas'], [30, 30, 30, -45], 'Abondance 10 chutée');
$c = ['code' => 'E9', 'declarers' => [1, 3]];
eq(W::score($c, [3, 4, 2, 4])['deltas'], [13, -13, 13, -13], 'Emballage 9 chuté (8 plis)');

// --- Enchères
function deal(int $dealer, ?array $hands = null): array
{
    $g = ['dealer' => $dealer, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
    do { Engine::newDeal($g); } while (!$hands && $g['auction']['trou']);
    if ($hands) { $g['hands'] = $hands; }
    return $g;
}
function ids(array $g, int $s): array { return array_column(Engine::bidOptions($g, $s), 'id'); }

// Demande + emballage
$g = deal(3);
$g['hands'] = [range(39, 51), range(26, 38), range(13, 25), range(0, 12)]; // mains unicolores (sans trou)
$g['hands'][1][0] = 40; $g['hands'][0][1] = 26; // le joueur 1 a un cœur
eq(Engine::applyBid($g, 0, 'prop:3'), true, 'Siège 0 demande cœur');
eq(in_array('acc:0', ids($g, 1), true), true, 'Siège 1 peut emballer');
eq(in_array('prop:3', ids($g, 1), true), false, 'Siège 1 ne peut pas reproposer la couleur déjà proposée');
Engine::applyBid($g, 1, 'acc:0');
eq($g['auction']['turn'], 2, 'Tour au siège 2');
Engine::applyBid($g, 2, 'pass');
Engine::applyBid($g, 3, 'pass');
eq($g['phase'], 'playing', 'Fin des enchères');
eq($g['contract']['code'] . '/' . $g['contract']['trump'], 'E8/3', 'Contrat emballage 8 cœur');
eq($g['contract']['declarers'], [0, 1], 'Déclarants 0 et 1');
eq($g['contract']['leader'], 0, 'Entame : gauche du donneur');

// Demande non emballée → seul
$g = deal(3);
$g['hands'] = [[], [], [], []];
for ($c = 0; $c < 52; $c++) $g['hands'][$c % 4][] = $c; // mains fixes : chacun a les quatre couleurs
Engine::applyBid($g, 0, 'prop:0');
Engine::applyBid($g, 1, 'pass'); Engine::applyBid($g, 2, 'pass'); Engine::applyBid($g, 3, 'pass');
eq($g['auction']['turn'], 0, 'Le proposeur non emballé reparle');
eq(in_array('solo:6:0', ids($g, 0), true) && !in_array('solo:6:3', ids($g, 0), true), true, 'Il peut jouer seul 6, dans sa couleur seulement');
eq(in_array('prop:3', ids($g, 0), true), false, 'Il ne peut plus proposer');
Engine::applyBid($g, 0, 'pass');
eq($g['phase'], 'allpass', 'Tout le monde passe');

// Surenchère : misère au-dessus d'un emballage, le partenaire peut monter à 12
$g = deal(3);
$g['hands'] = [range(39, 51), range(26, 38), range(13, 25), range(0, 12)];
$g['hands'][1][0] = 40; $g['hands'][0][1] = 26;
Engine::applyBid($g, 0, 'prop:3');
Engine::applyBid($g, 1, 'acc:0');
Engine::applyBid($g, 2, 'sp:PM');
Engine::applyBid($g, 3, 'pass');
eq($g['auction']['turn'], 1, 'Le partenaire surenchéri doit répondre');
eq(ids($g, 1), ['pass'], 'Contre une misère, il ne peut pas monter à deux : il passe');
Engine::applyBid($g, 1, 'pass');
eq($g['auction']['turn'], 0, 'Le proposeur libéré reparle');
eq(in_array('solo:8:3', ids($g, 0), true), true, 'Il peut jouer seul 8 (au-dessus de la petite misère)');
Engine::applyBid($g, 0, 'pass');
eq($g['contract']['code'], 'PM', 'Petite misère jouée');
eq($g['phase'], 'discard', 'Phase d\'écart');

// Proposer une couleur que seul un autre proposeur peut emballer (en montant de couleur)
$g = deal(0);
$g['hands'] = [[], [], [], []];
for ($c = 0; $c < 52; $c++) $g['hands'][$c % 4][] = $c; // chacun a les quatre couleurs et un as
Engine::applyBid($g, 1, 'prop:3');   // Ouest propose ♥
Engine::applyBid($g, 2, 'prop:0');   // Nord propose ♠ (9 plis)
Engine::applyBid($g, 3, 'pass');     // Est passe
$o = ids($g, 0);
eq(in_array('prop:1', $o, true), true, 'Sud peut proposer ♣ : Nord (♠) peut encore l’emballer');
eq(in_array('prop:2', $o, true), true, 'Sud peut proposer ♦ : Nord (♠) peut encore l’emballer');
eq(in_array('acc:1', $o, true) && in_array('acc:2', $o, true), true, 'Sud peut aussi emballer ♥ ou ♠');

// Proposition encore emballable : le proposeur la maintient, l'autre proposeur l'emballe en montant de couleur
$g = deal(3);
$g['hands'] = [[], [], [], []];
for ($c = 0; $c < 52; $c++) $g['hands'][$c % 4][] = $c;
Engine::applyBid($g, 0, 'prop:3');   // Sud propose ♥
Engine::applyBid($g, 1, 'prop:1');   // Ouest propose ♣ (9)
Engine::applyBid($g, 2, 'pass');
Engine::applyBid($g, 3, 'pass');
eq($g['auction']['turn'], 0, 'La parole revient à Sud');
$o = ids($g, 0);
eq(in_array('keep', $o, true), true, 'Sud peut maintenir ♥ (Ouest peut encore l’emballer)');
eq(in_array('solo:6:3', $o, true) && !in_array('solo:6:1', $o, true) && !in_array('solo:6:2', $o, true), true, 'Seul : uniquement dans la couleur proposée');
Engine::applyBid($g, 0, 'keep');
eq($g['auction']['turn'], 1, 'Puis la parole passe à Ouest');
$o = ids($g, 1);
eq(in_array('acc:0', $o, true), true, 'Ouest peut emballer le ♥ de Sud');
eq(in_array('solo:6:1', $o, true) && !in_array('solo:6:3', $o, true), true, 'Ouest ne peut jouer seul qu’à ♣');
Engine::applyBid($g, 1, 'acc:0');
eq($g['phase'] . ' ' . $g['contract']['code'] . ' ' . json_encode($g['contract']['declarers']), 'playing E8 [0,1]', 'Emballage 8 ♥ Sud + Ouest');

// Une proposition non emballée n'engage pas : ♣ proposé après ♥ reste à 8 plis
$g = deal(3);
$g['hands'] = [[], [], [], []];
for ($c = 0; $c < 52; $c++) $g['hands'][$c % 4][] = $c;
Engine::applyBid($g, 0, 'prop:3');   // Sud propose ♥
eq(in_array('prop:1', ids($g, 1), true) && Engine::bidText($g, 1, 'prop:1') === 'Je propose ♣', true, 'Ouest propose ♣ sans monter à 9');
Engine::applyBid($g, 1, 'prop:1');
Engine::applyBid($g, 2, 'acc:1');    // Nord emballe ♣ à 8
eq($g['auction']['items'][Engine::itemOf($g['auction']['items'], 2)]['code'], 'E8', 'Emballage ♣ à 8 plis');
eq(in_array('acc:0', ids($g, 3), true), true, 'Est peut encore emballer le ♥ de Sud à 8 (♥ > ♣)');
Engine::applyBid($g, 3, 'acc:0');
eq($g['auction']['items'][Engine::itemOf($g['auction']['items'], 3)]['code'], 'E8', 'Emballage ♥ à 8 plis');
eq($g['auction']['turn'], 2, 'Nord, partenaire de ♣, doit répondre');
eq(ids($g, 2), ['pass', 'raise:9'], 'Nord peut monter à 9 ♣ ou passer');

// Contre une misère : plus de contrat à deux, seulement un solo 8 ou mieux
$g = deal(3);
$g['hands'] = [[], [], [], []];
for ($c = 0; $c < 52; $c++) $g['hands'][$c % 4][] = $c;
Engine::applyBid($g, 0, 'prop:3');   // Sud propose ♥
Engine::applyBid($g, 1, 'acc:0');    // Ouest emballe
Engine::applyBid($g, 2, 'sp:PM');    // Nord : petite misère
Engine::applyBid($g, 3, 'pass');
eq(ids($g, 1), ['pass'], 'Le partenaire ne peut plus monter contre la misère');
Engine::applyBid($g, 1, 'pass');
$o = ids($g, 0);
eq(in_array('solo:8:3', $o, true), true, 'Le proposeur peut jouer seul 8 contre la misère');
eq(count(array_filter($o, function ($x) { return strpos($x, 'prop:') === 0 || strpos($x, 'acc:') === 0; })), 0, 'Aucune proposition ni emballage contre la misère');

// Contre une petite misère, un joueur qui n'a rien annoncé peut jouer seul 8 dans la couleur de son choix
$g = deal(3);
$g['hands'] = [[], [], [], []];
for ($c = 0; $c < 52; $c++) $g['hands'][$c % 4][] = $c;
Engine::applyBid($g, 0, 'sp:PM');    // Sud : petite misère
$o = ids($g, 1);
eq(count(array_intersect(['solo:8:0', 'solo:8:1', 'solo:8:2', 'solo:8:3'], $o)), 4, 'Ouest peut jouer seul 8 dans les quatre couleurs');
eq(count(array_filter($o, function ($x) { return strpos($x, 'prop:') === 0 || strpos($x, 'solo:6') === 0 || strpos($x, 'solo:7') === 0; })), 0, 'Ni proposition, ni seul 6 ou 7');
Engine::applyBid($g, 1, 'solo:8:2');
eq(in_array('sp:PIC', ids($g, 2), true) && !in_array('solo:8:3', ids($g, 2), true), true, 'Après un seul 8 ♦, Nord peut annoncer piccolo (mais plus seul 8)');

// Trou : le détenteur des 3 as « joue le trou »
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
Engine::newDeal($g);
$g['auction']['trou'] = ['seat' => 0, 'partner' => 1];
$g['auction']['items'] = [['kind' => 'trou', 'code' => 'TROU', 'suit' => -1, 'seats' => [], 'v' => W::value('TROU', -1)]];
$lbl = array_column(Engine::bidOptions($g, 0), 'label', 'id');
eq($lbl['pass'], 'Jouer le trou', 'Le détenteur des 3 as voit « Jouer le trou »');
eq(Engine::bidText($g, 0, 'pass'), 'Je joue le trou', 'Annonce « Je joue le trou »');
eq(array_column(Engine::bidOptions($g, 1), 'label', 'id')['pass'], 'Passer', 'Les autres joueurs passent');

// Plusieurs misères
$g = deal(3);
Engine::applyBid($g, 0, 'sp:GM');
eq(in_array('join', ids($g, 1), true), true, 'Le suivant peut jouer la même misère');
Engine::applyBid($g, 1, 'join');
Engine::applyBid($g, 2, 'pass'); Engine::applyBid($g, 3, 'pass');
eq($g['contract']['declarers'], [0, 1], 'Deux joueurs en grande misère');

// Trou
$h = [[12, 25, 38, 0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [51, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24], [26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 10], [39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 11]];
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
Engine::newDeal($g);
$g['hands'] = $h;
// recalcul manuel du trou sur ces mains
$g['auction']['trou'] = ['seat' => 0, 'partner' => 1];
$g['auction']['items'] = [['kind' => 'trou', 'code' => 'TROU', 'suit' => -1, 'seats' => [], 'v' => W::value('TROU', -1)]];
eq(in_array('prop:3', ids($g, 0), true), false, 'Pas de demande au-dessus du trou');
eq(in_array('sp:AB9:3', ids($g, 0), true), true, 'Abondance possible au-dessus du trou');
eq([Engine::bidText($g, 0, 'pass'), Engine::bidText($g, 1, 'pass')], ['Je joue le trou', 'Passe'], 'Paroles du tour de trou');
for ($s = 0; $s < 4; $s++) Engine::applyBid($g, $s, 'pass');
eq($g['phase'], 'trump', 'Le 4e as choisit l\'atout');
eq($g['contract']['leader'], 1, 'Le partenaire (4e as) entame');
Engine::applyTrump($g, 1, 2);
eq($g['contract']['trump'], 2, 'Atout carreau');


// Le détenteur du trou garde la parole à son tour, même donneur (dernier à parler) et même si tous les autres passent
$h = [[12, 25, 38, 0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [51, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24], [26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 10], [39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 11]];
$g = ['dealer' => 0, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
Engine::newDeal($g, $h);
eq([$g['auction']['trou']['seat'], $g['auction']['turn']], [0, 1], 'Trou de Sud, donneur : Ouest parle en premier');
for ($s = 1; $s <= 3; $s++) Engine::applyBid($g, $s, 'pass');
eq([$g['phase'], $g['auction']['turn']], ['bidding', 0], 'Tous les autres passent : Sud est consulté');
eq(in_array('sp:AB9:0', ids($g, 0), true), true, 'Sud peut annoncer plus haut que le trou');
Engine::applyBid($g, 0, 'pass');
eq([$g['phase'], $g['contract']['code']], ['trump', 'TROU'], 'Sud confirme : on joue le trou');
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
Engine::newDeal($g, $h);
eq($g['auction']['turn'], 0, 'Trou de Sud, premier à parler : il est consulté d\'abord');
Engine::applyBid($g, 0, 'pass');
Engine::applyBid($g, 1, 'sp:AB9:1');
eq($g['auction']['turn'] !== 0 || $g['phase'] !== 'bidding', true, 'Après sa confirmation, Sud ne reparle que si on annonce plus haut');
Engine::applyBid($g, 2, 'pass'); Engine::applyBid($g, 3, 'pass');
eq([$g['phase'], $g['auction']['turn']], ['bidding', 0], 'Abondance au-dessus du trou : Sud reprend la parole');
Engine::applyBid($g, 0, 'pass');
eq($g['contract']['code'], 'AB9', 'Sud passe : l\'abondance est jouée');

// Jeu : fournir la couleur
eq(Engine::legalCards([0, 1, 14], [['seat' => 0, 'card' => 20]]), [14], 'Obligation de fournir');
eq(Engine::legalCards([0, 1], [['seat' => 0, 'card' => 20]]), [0, 1], 'Défausse libre si absent');
eq(Engine::trickWinner([['seat' => 0, 'card' => 25], ['seat' => 1, 'card' => 0], ['seat' => 2, 'card' => 24], ['seat' => 3, 'card' => 13]], 0), 1, 'L\'atout gagne');
eq(Engine::trickWinner([['seat' => 0, 'card' => 20], ['seat' => 1, 'card' => 51], ['seat' => 2, 'card' => 24], ['seat' => 3, 'card' => 13]], -1), 2, 'Plus forte de la couleur demandée');

// Appels entre partenaires (atout pique ; Nord-Sud déclarants, Ouest-Est en défense)
require_once __DIR__ . '/../public/lib/Ai.php';
$sim = new Sim();
$sim->setContract('E8', 0, [0, 2]);
$sim->hands = [B::mask([26, 27, 28]), B::mask([42, 25, 14, 47]), B::mask([30, 46, 1]), B::mask([43, 44, 48, 31])];
$sim->leader = 1;
$sim->play(1, 42); // 5 de cœur avant tout tour d'atout : ce n'est pas encore un appel
eq($sim->asked[1], 0, "Avant tout tour d'atout, une entame n'est pas un appel");
$sim->called = 0; $sim->hands[1] |= 1 << 42; $sim->played &= ~(1 << 42); $sim->playedBy[1] = 0;
$sim->trumpRounds = 1; // un tour d'atout a été joué
$sim->trick = []; $sim->leader = 1;
$sim->play(1, 25); // As de trèfle : carte maîtresse, pas un appel
eq($sim->asked[1], 0, 'Entamer une carte maîtresse n\'est pas un appel');
$sim->trick = []; $sim->leader = 1;
$sim->play(1, 42); // 5 de cœur : première carte non maîtresse entamée
eq($sim->asked[1], 1 << 3, 'La première carte non maîtresse entamée appelle sa couleur');
$sim->trick = []; $sim->leader = 3;
$sim->play(3, 43); // le partenaire rejoue cœur : il répond, il n'appelle pas
eq($sim->asked[3], 0, 'Rejouer la couleur appelée n\'est pas un appel');
$sim->trick = []; $sim->leader = 0;
$sim->play(0, 26); $sim->play(1, 14); $sim->play(2, 46); // carreau entamé : Ouest défausse le 3 de trèfle, Nord le 9 de cœur
eq([$sim->askedD[1], $sim->refused[2]], [1 << 1, 1 << 3], 'Première défausse : petite = je veux, grosse = je refuse');
$sim = new Sim();
$sim->setContract('E8', 0, [0, 2]);
$sim->hands = [B::mask(range(0, 12)), B::mask(array_merge([42], range(13, 24))), B::mask(range(26, 38)), B::mask([39, 40, 41, 43, 44, 45, 46, 47, 48, 49, 50, 51, 25])];
$sim->asked[1] = 1 << 3;
eq(intdiv(Heur::choose($sim, 3), 13), 3, 'L\'IA rejoue la couleur appelée par son partenaire');

$sim = new Sim(); // emballage carreau d'Ouest et Nord : Nord, avec deux petits atouts, reprend la main
$sim->setContract('E8', 2, [1, 2]);
$sim->hands = [B::mask([33, 32, 11, 10, 5, 4, 3, 2, 22, 20, 13, 51, 50]), B::mask([38, 37, 36, 34, 35, 12, 8, 25, 24, 18, 17, 43, 42]),
    B::mask([30, 27, 0, 7, 6, 23, 21, 19, 15, 14, 44, 41, 40]), B::mask([29, 28, 26, 31, 1, 9, 16, 49, 48, 47, 46, 45, 39])];
$sim->leader = 2; $sim->proposed = [0, 2, -1, -1];
eq(intdiv(Heur::choose($sim, 2), 13), 2, 'Contrat à deux : on fait tomber les atouts même avec deux petits atouts');
$sim->hands[2] &= ~B::mask([30, 27]); $sim->hands[0] &= ~B::mask([33]); $sim->hands[3] &= ~B::mask([29, 28, 26, 31]); $sim->played |= B::mask([30, 27, 33, 29, 28, 26, 31]);
eq(intdiv(Heur::choose($sim, 2), 13) !== 0, true, 'On n\'entame pas la couleur proposée par un adversaire');

// --- Règles optionnelles : piccolissimo, trou royal, jeu blanc, friche, bili
$c = ['code' => 'PCSM', 'declarers' => [1]];
eq(W::score($c, [4, 2, 4, 3])['deltas'], [0, 24, 0, 0], 'Piccolissimo réussi (2 plis)');
eq(W::score($c, [3, 3, 4, 3])['deltas'], [16, -24, 16, 16], 'Piccolissimo chuté (3 plis)');
eq(W::score($c, [5, 1, 4, 3])['deltas'], [16, -24, 16, 16], 'Piccolissimo chuté (1 pli)');
$c = ['code' => 'TROUR', 'declarers' => [0, 2]];
eq(W::score($c, [6, 0, 4, 3])['deltas'], [15, 0, 15, 0], 'Trou royal réussi (10 plis)');
eq(W::score($c, [5, 0, 4, 4])['deltas'], [0, 15, 0, 15], 'Trou royal chuté (9 plis)');
eq(W::score($c, [8, 0, 5, 0])['deltas'], [30, 0, 30, 0], 'Trou royal 13 plis');
eq(W::value('PCSM', -1) > W::value('S8', 3) && W::value('PCSM', -1) < W::value('E12', 0), true, 'Piccolissimo : juste après le seul 8');
eq(W::value('BLANC', -1) > W::value('TROU', -1) && W::value('BLANC', -1) < W::value('AB9', 0), true, 'Jeu blanc : battu par l\'abondance 9 et au-delà');
$g = ['dealer' => 0, 'hands' => [[], [], [], []], 'play' => ['tricks' => [2, 3, 4, 2]], 'contract' => ['code' => 'PCSM', 'declarers' => [0], 'target' => 2]];
$g['hands'][0] = [1, 2]; // 11 plis joués
eq(Engine::isDecided($g), false, 'Piccolissimo à 2 plis : on continue');
$g['play']['tricks'] = [3, 2, 4, 2];
eq(Engine::isDecided($g), true, 'Piccolissimo à 3 plis : chuté, donne arrêtée');

// Piccolissimo seulement si la table l'a activé
$g = deal(3);
eq(in_array('sp:PCSM', ids($g, 0), true), false, 'Piccolissimo absent par défaut');
$g['opts'] = W::cleanOpts(['piccolissimo' => true]);
eq(in_array('sp:PCSM', ids($g, 0), true), true, 'Piccolissimo proposé quand l\'option est active');

// Trou royal : 4 as, bouché par le roi de cœur (ou de carreau si le joueur a aussi celui de cœur)
$h = [[12, 25, 38, 51, 0, 1, 2, 3, 4, 5, 6, 7, 8], [9, 10, 11, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22],
      [50, 23, 24, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35], [36, 37, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49]];
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => []];
Engine::newDeal($g, $h);
eq($g['auction']['trou'], null, 'Sans l\'option, 4 as ne font pas de trou');
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'opts' => W::cleanOpts(['trouRoyal' => true])];
Engine::newDeal($g, $h);
eq([$g['auction']['trou']['code'], $g['auction']['trou']['partner']], ['TROUR', 2], 'Trou royal : bouché par le roi de cœur');
eq(Engine::bidText($g, 0, 'pass'), 'Je joue le trou royal', 'Annonce « Je joue le trou royal »');
for ($s = 0; $s < 4; $s++) if ($g['phase'] === 'bidding') Engine::applyBid($g, $g['auction']['turn'], 'pass');
eq([$g['phase'], $g['contract']['code'], $g['contract']['target'], $g['contract']['leader']], ['trump', 'TROUR', 10, 2], 'Trou royal : 10 plis, le roi choisit l\'atout');
$h2 = $h; $h2[0][4] = 50; $h2[2][0] = 0; sort($h2[0]); sort($h2[2]); // Sud a aussi le roi de cœur ; Ouest a le roi de carreau (37)
$h2[3] = array_values(array_diff($h2[3], [37])); $h2[3][] = 11; $h2[1] = array_values(array_diff($h2[1], [11])); $h2[1][] = 37;
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'opts' => W::cleanOpts(['trouRoyal' => true])];
Engine::newDeal($g, $h2);
eq($g['auction']['trou']['partner'], 1, 'Trou royal : roi de carreau si le joueur a le roi de cœur');

// Jeu blanc : aucune figure, au plus un as
eq(Engine::blancHand([12, 0, 1, 2, 3, 4, 5, 6, 7, 8, 13, 14, 15]), true, 'Jeu blanc : un as, aucune figure');
eq(Engine::blancHand([12, 25, 1, 2, 3, 4, 5, 6, 7, 8, 13, 14, 15]), false, 'Pas de jeu blanc avec deux as');
eq(Engine::blancHand([9, 0, 1, 2, 3, 4, 5, 6, 7, 8, 13, 14, 15]), false, 'Pas de jeu blanc avec un valet');
$hb = [[0, 1, 2, 3, 4, 5, 6, 7, 8, 13, 14, 15, 16], [9, 10, 11, 12, 17, 18, 19, 20, 21, 22, 23, 24, 25],
       [26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38], [39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 51]];
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'opts' => W::cleanOpts(['jeuBlanc' => true])];
Engine::newDeal($g, $hb);
eq(in_array('blanc', ids($g, 0), true), true, 'Sud peut annoncer « Jeu blanc »');
eq(in_array('blanc', ids($g, 1), true), false, 'Ouest (figures) ne le peut pas');
Engine::applyBid($g, 0, 'blanc');
$o = ids($g, 1);
eq([in_array('prop:0', $o, true), in_array('sp:AB9:0', $o, true), in_array('sp:PM', $o, true)], [false, true, false], 'Après un jeu blanc : seulement abondance ou mieux');
for ($s = 1; $s < 4; $s++) Engine::applyBid($g, $s, 'pass');
eq([$g['phase'], $g['redeal']], ['allpass', 'friche'], 'Jeu blanc : la donne est rejouée en friche');
$prev = $g['origHands'];
Engine::afterAllPass($g);
eq([$g['dealer'], $g['mode'], $g['phase']], [3, 'friche', 'bidding'], 'Friche : même donneur, nouvelles annonces');
$all = array_merge(...$g['hands']); sort($all);
eq([array_map('count', $g['hands']), $all], [[13, 13, 13, 13], range(0, 51)], 'Friche : 13 cartes chacun, jeu complet');

// Tous passent : friche ou bili selon l'option
$g = deal(3);
$g['opts'] = W::cleanOpts(['passe' => 'friche']);
for ($s = 0; $s < 4; $s++) Engine::applyBid($g, $g['auction']['turn'], 'pass');
eq([$g['phase'], $g['redeal']], ['allpass', 'friche'], 'Tous passent : friche');
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'opts' => W::cleanOpts(['passe' => 'bili', 'jeuBlanc' => true])];
Engine::newDeal($g, $hb);
for ($s = 0; $s < 4; $s++) Engine::applyBid($g, $g['auction']['turn'], 'pass');
eq($g['redeal'], 'bili', 'Tous passent : bili');
Engine::afterAllPass($g);
eq([$g['dealer'], $g['phase'], array_map('count', $g['hands'])], [3, 'bili', [17, 17, 17, 1]], 'Bili : 17 cartes aux autres, une au donneur');
eq(Engine::applyBiliGive($g, 3, []), false, 'Le donneur ne donne rien');
eq(Engine::applyBiliGive($g, 0, array_slice($g['hands'][0], 0, 3)), false, 'Il faut donner 4 cartes');
eq(Engine::applyBiliGive($g, 0, array_slice($g['hands'][0], 0, 4)), true, 'Sud donne 4 cartes');
Engine::applyBiliGive($g, 1, array_slice($g['hands'][1], 0, 4));
Engine::applyBiliGive($g, 2, array_slice($g['hands'][2], 0, 4));
eq([$g['phase'], array_map('count', $g['hands']), $g['origHands'] === $g['hands']], ['bidding', [13, 13, 13, 13], true], 'Bili : 13 cartes chacun, les annonces commencent');
$blanc = false;
for ($s = 0; $s < 4; $s++) if (Engine::blancHand($g['hands'][$s])) $blanc = true;
eq($g['auction']['trou'], null, 'Bili : pas de trou');
$g['hands'][0] = $hb[0];
eq(in_array('blanc', ids($g, 0), true), false, 'Bili : pas de jeu blanc');

// Friche / bili en alternance (le jeu blanc ne compte pas)
$g = ['dealer' => 3, 'scores' => [0, 0, 0, 0], 'history' => [], 'events' => [], 'opts' => W::cleanOpts(['passe' => 'alterne', 'jeuBlanc' => true])];
$suite = [];
for ($k = 0; $k < 3; $k++) {
    do { Engine::newDeal($g, $k === 1 ? $hb : null); } while ($k !== 1 && $g['auction']['trou']); // sans trou : tout le monde peut passer
    if ($k === 1) Engine::applyBid($g, 0, 'blanc');
    for ($s = 0; $s < 4 && $g['phase'] === 'bidding'; $s++) Engine::applyBid($g, $g['auction']['turn'], 'pass');
    $suite[] = $g['redeal'];
    $g['redeal'] = null;
}
eq($suite, ['friche', 'friche', 'bili'], 'Alternance : friche, (jeu blanc : friche), puis bili');


// Réglages des enchères de l'IA : aucun paramètre manquant (une ligne mal commentée en avait fait disparaître trois)
foreach (['propNeed', 'propNeed2', 'propSlope', 'partnerExp', 'propBonus', 'accNeed', 'accSlope', 'propAssumed', 'accBonus', 'pairShift',
    'passEv', 'keepEv', 'waitNeed', 'soloBias', 'thrPM', 'thrPCSM', 'thrPIC', 'thrGM', 'thrGMT', 'misPen', 'thrAB', 'thrSlam', 'blancEv',
    'picStrict', 'noMisOpen', 'sureFloor', 'misHonor', 'propSure', 'accSure'] as $k)
    eq(isset(Ai::$BP[$k]) && is_numeric(Ai::$BP[$k]), true, "Paramètre d'enchères $k");
// Une IA qui a attendu répond à une proposition sans erreur
$ok = 0;
for ($i = 0; $i < 20 && $ok < 3; $i++) {
    $g = deal(1);
    if ($g['auction']['turn'] !== 2 || !Engine::applyBid($g, 2, 'wait') || !Engine::applyBid($g, 3, 'pass') || !Engine::applyBid($g, 0, 'pass')) continue;
    $su = intdiv($g['hands'][1][0], 13);
    if (!Engine::applyBid($g, 1, "prop:$su")) continue;
    eq(Ai::act($g, 2, 'normal'), true, 'Nord (qui a attendu) répond à la proposition');
    $ok++;
}
eq($ok > 0, true, 'Scénario « attendre puis emballer » testé');

echo $fail ? "$fail échec(s) sur $n tests\n" : "OK : $n tests réussis\n";
exit($fail ? 1 : 0);
