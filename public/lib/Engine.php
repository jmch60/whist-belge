<?php
/**
 * Whist — moteur de règles (règlement officiel du whist à annonces).
 *
 * Cartes : entier 0..51 = couleur*13 + rang ; rang 0 = 2 … 12 = As.
 * Couleurs (ordre des enchères, de la plus basse à la plus haute) :
 *   0 = Pique, 1 = Trèfle, 2 = Carreau, 3 = Cœur.
 * Sièges 0..3 dans le sens horaire.
 */

final class W
{
    const SUIT_NAMES = ['Pique', 'Trèfle', 'Carreau', 'Cœur'];
    const SUIT_SYM = ['♠', '♣', '♦', '♥'];
    const RANK_NAMES = ['2', '3', '4', '5', '6', '7', '8', '9', '10', 'Valet', 'Dame', 'Roi', 'As'];

    /** Rang de chaque contrat dans l'échelle des enchères (règlement officiel, du plus bas au plus haut). */
    const RANK = [
        'E8' => 1, 'E9' => 2, 'S6' => 3, 'E10' => 4, 'S7' => 5, 'E11' => 6, 'PM' => 7, 'S8' => 8, 'PCSM' => 9,
        'E12' => 10, 'PIC' => 11, 'E13' => 12, 'TROU' => 13, 'TROUR' => 13, 'BLANC' => 14, 'AB9' => 15, 'GM' => 16,
        'AB10' => 17, 'AB11' => 18, 'GMT' => 19, 'PC' => 20, 'GC' => 21,
    ];
    const EMB = [8 => 'E8', 9 => 'E9', 10 => 'E10', 11 => 'E11', 12 => 'E12', 13 => 'E13'];
    const SOLO = [6 => 'S6', 7 => 'S7', 8 => 'S8'];
    const MIS = ['PM', 'PCSM', 'PIC', 'GM', 'GMT'];
    /** Points fixes [réussi, chuté (déclarant), chuté (chaque adversaire)] */
    const FIXED = ['AB9' => [30, -30, 20], 'AB10' => [45, -45, 30], 'AB11' => [60, -60, 40], 'PC' => [100, -100, 66], 'GC' => [150, -150, 100]];
    /** Misères : [gain/perte du joueur, gain de chaque adversaire par joueur chuté] */
    const MISPTS = ['PM' => [18, 12], 'PCSM' => [24, 16], 'PIC' => [30, 20], 'GM' => [36, 24], 'GMT' => [72, 48]];

    const LABEL = [
        'PM' => 'Petite misère', 'PCSM' => 'Piccolissimo', 'PIC' => 'Piccolo', 'GM' => 'Grande misère', 'GMT' => 'Grande misère sur table',
        'TROU' => 'Trou', 'TROUR' => 'Trou royal', 'BLANC' => 'Jeu blanc', 'PC' => 'Petit chelem', 'GC' => 'Grand chelem',
    ];
    /** Règles optionnelles de la table (réglées par l'hôte) ; passe : que faire quand tout le monde passe. */
    const OPTS = ['piccolissimo' => false, 'trouRoyal' => false, 'jeuBlanc' => false, 'passe' => 'none'];

    /** Plis exigés d'un joueur de misère : 1 au piccolo, 2 au piccolissimo, 0 sinon. */
    static function misTarget(string $code): int { return $code === 'PIC' ? 1 : ($code === 'PCSM' ? 2 : 0); }
    static function isTrou(string $code): bool { return $code === 'TROU' || $code === 'TROUR'; }

    /** Options de table nettoyées (valeurs inconnues ignorées). */
    static function cleanOpts($in): array
    {
        $o = self::OPTS;
        if (!is_array($in)) return $o;
        foreach (['piccolissimo', 'trouRoyal', 'jeuBlanc'] as $k) if (isset($in[$k])) $o[$k] = !empty($in[$k]);
        if (in_array($in['passe'] ?? '', ['none', 'friche', 'bili', 'alterne'], true)) $o['passe'] = $in['passe'];
        return $o;
    }

    static function suit(int $c): int { return intdiv($c, 13); }
    static function rank(int $c): int { return $c % 13; }
    static function cardName(int $c): string { return self::RANK_NAMES[$c % 13] . ' de ' . self::SUIT_NAMES[intdiv($c, 13)]; }
    static function cardShort(int $c): string
    {
        $r = ['2', '3', '4', '5', '6', '7', '8', '9', '10', 'V', 'D', 'R', 'A'][$c % 13];
        return $r . self::SUIT_SYM[intdiv($c, 13)];
    }

    static function target(string $code): int
    {
        if ($code[0] === 'E') return (int)substr($code, 1);
        if ($code[0] === 'S') return (int)substr($code, 1);
        if (strpos($code, 'AB') === 0) return (int)substr($code, 2);
        switch ($code) {
            case 'TROU': return 9;
            case 'TROUR': return 10;
            case 'PC': return 12;
            case 'GC': return 13;
            case 'PIC': return 1;
            case 'PCSM': return 2;
            default: return 0;
        }
    }

    static function value(string $code, int $suit): int { return self::RANK[$code] * 10 + ($suit + 1); }

    static function contractLabel(string $code, int $suit): string
    {
        $s = $suit >= 0 ? ' ' . self::SUIT_SYM[$suit] : '';
        if ($code[0] === 'E') return 'Emballage ' . substr($code, 1) . ' plis' . $s;
        if ($code[0] === 'S') return 'Seul ' . substr($code, 1) . ' plis' . $s;
        if (strpos($code, 'AB') === 0) return 'Abondance ' . substr($code, 2) . $s;
        if ($code === 'PC' || $code === 'GC') return self::LABEL[$code] . ($suit >= 0 ? $s : ' sans atout');
        return self::LABEL[$code] ?? $code;
    }

    // ------------------------------------------------------------------ points

    static function embScore(int $k, int $t): int
    {
        $win = [8 => 7, 9 => 10, 10 => 13, 11 => 16, 12 => 22, 13 => 30][$k];
        $lose = [8 => 10, 9 => 13, 10 => 16, 11 => 19, 12 => 25, 13 => 33][$k];
        if ($t >= $k) return $t === 13 ? 30 : $win + 3 * ($t - $k);
        return -($lose + 3 * ($k - 1 - $t));
    }

    /** @return array{0:int,1:int} [points du joueur, points de chaque adversaire] */
    static function soloScore(int $n, int $t): array
    {
        if ($t >= $n) {
            $w = [6 => 12, 7 => 15, 8 => 21][$n] + 3 * ($t - $n);
            return [min($w, $n === 8 ? 21 : 18), 0];
        }
        $j = [6 => 15, 7 => 18, 8 => 24][$n] + 3 * ($n - 1 - $t);
        $a = [6 => 10, 7 => 12, 8 => 16][$n] + 2 * ($n - 1 - $t);
        return [-$j, $a];
    }

    /**
     * Calcule les points de la donne.
     * @return array{deltas:int[], success:bool[], text:string}
     */
    static function score(array $contract, array $tricks): array
    {
        $code = $contract['code'];
        $decl = $contract['declarers'];
        $d = [0, 0, 0, 0];
        $succ = [];
        $isDecl = function ($s) use ($decl) { return in_array($s, $decl, true); };
        if (in_array($code, self::MIS, true)) {
            [$w, $y] = self::MISPTS[$code];
            $losers = 0;
            foreach ($decl as $s) {
                $ok = $tricks[$s] === self::misTarget($code);
                $succ[$s] = $ok;
                $d[$s] = $ok ? $w : -$w;
                if (!$ok) $losers++;
            }
            for ($s = 0; $s < 4; $s++) if (!$isDecl($s)) $d[$s] = $y * $losers;
            $ok = $losers === 0;
        } else {
            $t = 0;
            foreach ($decl as $s) $t += $tricks[$s];
            $target = self::target($code);
            $ok = $t >= $target;
            if ($code[0] === 'E') {
                $p = self::embScore($target, $t);
                for ($s = 0; $s < 4; $s++) $d[$s] = $isDecl($s) ? $p : ($ok ? 0 : -$p);
            } elseif ($code[0] === 'S') {
                [$j, $a] = self::soloScore($target, $t);
                for ($s = 0; $s < 4; $s++) $d[$s] = $isDecl($s) ? $j : ($ok ? 0 : $a);
            } elseif (self::isTrou($code)) {
                for ($s = 0; $s < 4; $s++) $d[$s] = $isDecl($s) ? ($ok ? ($t === 13 ? 30 : 15) : 0) : ($ok ? 0 : 15);
            } else {
                [$w, $l, $a] = self::FIXED[$code];
                for ($s = 0; $s < 4; $s++) $d[$s] = $isDecl($s) ? ($ok ? $w : $l) : ($ok ? 0 : $a);
            }
            foreach ($decl as $s) $succ[$s] = $ok;
        }
        return ['deltas' => $d, 'success' => $succ, 'ok' => $ok];
    }
}

final class Engine
{
    // =================================================================== donne

    /** Nouvelle donne ; $preset permet d'imposer les quatre mains (exercices, tests). */
    /**
     * Mélange « humain » : on ramasse les plis de la donne précédente dans l'ordre où ils ont été joués (puis les cartes
     * restées en main), on mélange quatre fois à la française et on coupe. Les cartes restent en partie groupées, comme
     * à une vraie table. Renvoie null s'il n'y a pas de donne précédente.
     */
    static function humanDeck(array $g): ?array
    {
        if (empty($g['origHands'])) return null;
        $pile = [];
        foreach ($g['play']['history'] ?? [] as $t) foreach ($t['cards'] as $c) $pile[] = $c;
        foreach ($g['play']['trick'] ?? [] as $x) $pile[] = $x['card'];
        // cartes encore en main (donne arrêtée avant la fin, ou tout le monde a passé) : chaque main est posée telle quelle
        for ($s = 0; $s < 4; $s++) foreach ($g['play'] ? ($g['hands'][$s] ?? []) : $g['origHands'][$s] as $c) if (!in_array($c, $pile, true)) $pile[] = $c;
        if (count($pile) !== 52) return null;
        for ($r = 0; $r < 4; $r++) {
            // mélange à la française : on fait glisser de petits paquets du dessus du jeu, l'un sur l'autre,
            // dans l'autre main (l'ordre des paquets s'inverse, l'ordre des cartes dans chaque paquet reste)
            $new = [];
            while ($pile) {
                $n = min(count($pile), random_int(3, 9));
                $new = array_merge(array_slice($pile, 0, $n), $new);
                $pile = array_slice($pile, $n);
            }
            $pile = $new;
        }
        $cut = random_int(12, 40); // on fait couper
        return array_merge(array_slice($pile, $cut), array_slice($pile, 0, $cut));
    }

    /**
     * Friche (et bili) : chacun range son jeu, on empile les jeux sans mélanger, en commençant par le joueur à gauche du
     * donneur, et on coupe. Renvoie null si les mains de la donne précédente ne sont pas connues.
     */
    static function frichePile(array $g): ?array
    {
        if (empty($g['origHands'])) return null;
        $pile = [];
        for ($k = 1; $k <= 4; $k++) {
            $h = $g['origHands'][($g['dealer'] + $k) % 4];
            sort($h);
            foreach ($h as $c) $pile[] = $c;
        }
        if (count(array_unique($pile)) !== 52) return null;
        $cut = random_int(12, 40);
        return array_merge(array_slice($pile, $cut), array_slice($pile, 0, $cut));
    }

    static function opt(array $g, string $k)
    {
        return $g['opts'][$k] ?? W::OPTS[$k];
    }

    static function newDeal(array &$g, ?array $preset = null): void
    {
        // règles optionnelles changées par l'hôte en cours de partie : elles valent à partir de cette donne
        if (isset($g['nextOpts'])) { $g['opts'] = $g['nextOpts']; unset($g['nextOpts']); }
        // friche ou bili demandés par la donne précédente : même donneur, jeux empilés sans mélanger
        $mode = $g['redeal'] ?? null;
        $g['redeal'] = null;
        $deck = $mode ? self::frichePile($g) : null;
        if (!$deck && ($g['melange'] ?? '') === 'humain') $deck = self::humanDeck($g);
        if (!$deck) { $deck = range(0, 51); for ($i = 51; $i > 0; $i--) { $j = random_int(0, $i); [$deck[$i], $deck[$j]] = [$deck[$j], $deck[$i]]; } }
        $hands = [[], [], [], []];
        $p = 0;
        if ($mode === 'bili') {
            // bili : 17 cartes à chacun des trois autres joueurs (paquets 4-5-4-4), une seule au donneur
            foreach ([4, 5, 4, 4] as $pack) {
                for ($k = 1; $k <= 3; $k++) {
                    $seat = ($g['dealer'] + $k) % 4;
                    for ($x = 0; $x < $pack; $x++) $hands[$seat][] = $deck[$p++];
                }
            }
            $hands[$g['dealer']][] = $deck[$p++];
        } else {
            // distribution 4-5-4 en commençant à gauche du donneur
            foreach ([4, 5, 4] as $pack) {
                for ($k = 0; $k < 4; $k++) {
                    $seat = ($g['dealer'] + 1 + $k) % 4;
                    for ($x = 0; $x < $pack; $x++) $hands[$seat][] = $deck[$p++];
                }
            }
        }
        if ($preset !== null) $hands = $preset;
        foreach ($hands as &$h) sort($h);
        unset($h);
        $g['dealNo'] = ($g['dealNo'] ?? 0) + 1;
        $g['hands'] = $hands;
        $g['origHands'] = $hands;
        $g['mode'] = $mode; // null, 'friche' ou 'bili' : comment cette donne a été faite
        $g['contract'] = null;
        $g['play'] = null;
        $g['result'] = null;
        $g['discards'] = [null, null, null, null];
        $g['bili'] = null;
        $g['ai'] = [];
        $g['ready'] = [false, false, false, false];
        $g['auction'] = self::emptyAuction($g);
        self::event($g, ['t' => 'deal', 'dealer' => $g['dealer'], 'no' => $g['dealNo'], 'mode' => $mode]);
        if ($mode === 'bili' && $preset === null) {
            // chacun des trois autres écarte 4 cartes en faveur du donneur avant les annonces
            $g['bili'] = ['gives' => [null, null, null, null]];
            $g['phase'] = 'bili';
            return;
        }
        self::startAuction($g);
    }

    static function emptyAuction(array $g): array
    {
        return [
            'turn' => ($g['dealer'] + 1) % 4,
            'items' => [],
            'passed' => [false, false, false, false],
            'waiting' => [false, false, false, false],
            'proposed' => [-1, -1, -1, -1], // couleur proposée (une seule proposition par joueur)
            'free' => [false, false, false, false], // proposeur libéré : peut jouer seul
            'acted' => 0,
            'history' => [],
            'bubble' => [null, null, null, null],
            'trou' => null,
            'trouOk' => false, // le détenteur du trou a confirmé « Jouer le trou »
        ];
    }

    /** Ouvre les annonces ; le trou (3 as) et, en option, le trou royal (4 as) s'annoncent d'office — jamais au bili. */
    static function startAuction(array &$g): void
    {
        $g['phase'] = 'bidding';
        $hands = $g['hands'];
        $first = ($g['dealer'] + 1) % 4;
        $a = self::emptyAuction($g);
        $bili = ($g['mode'] ?? null) === 'bili';
        for ($s = 0; $s < 4 && !$bili; $s++) {
            $aces = 0;
            foreach ($hands[$s] as $c) if ($c % 13 === 12) $aces++;
            $partner = -1; $code = null;
            if ($aces === 3) {
                // trou : le détenteur du 4e as est le partenaire
                for ($q = 0; $q < 4; $q++) if ($q !== $s) foreach ($hands[$q] as $c) if ($c % 13 === 12) $partner = $q;
                $code = 'TROU';
            } elseif ($aces === 4 && self::opt($g, 'trouRoyal')) {
                // trou royal : bouché par le roi de cœur, ou à défaut de carreau, de trèfle, de pique
                foreach ([3, 2, 1, 0] as $su) {
                    $king = 13 * $su + 11;
                    for ($q = 0; $q < 4; $q++) if ($q !== $s && in_array($king, $hands[$q], true)) $partner = $q;
                    if ($partner >= 0) break;
                }
                if ($partner >= 0) $code = 'TROUR';
            }
            if ($code) {
                $text = $code === 'TROUR' ? 'Trou royal !' : 'Trou !';
                $a['trou'] = ['seat' => $s, 'partner' => $partner, 'code' => $code];
                $a['items'][] = ['kind' => 'trou', 'code' => $code, 'suit' => -1, 'seats' => [], 'v' => W::value($code, -1)];
                $a['history'][] = ['seat' => $s, 'text' => $text];
                $a['bubble'][$s] = $text;
            }
        }
        $g['auction'] = $a;
        // le trou s'annonce une fois les cartes distribuées
        if ($a['trou']) self::event($g, ['t' => 'bid', 'seat' => $a['trou']['seat'], 'text' => $a['trou']['code'] === 'TROUR' ? 'Trou royal !' : 'Trou !']);
    }

    /** Bili : le joueur $s (pas le donneur) écarte 4 cartes en faveur du donneur. */
    static function applyBiliGive(array &$g, int $s, array $cards): bool
    {
        if ($g['phase'] !== 'bili' || $s === $g['dealer'] || $g['bili']['gives'][$s] !== null) return false;
        $cards = array_values(array_unique(array_map('intval', $cards)));
        if (count($cards) !== 4) return false;
        foreach ($cards as $c) if (!in_array($c, $g['hands'][$s], true)) return false;
        $g['hands'][$s] = array_values(array_diff($g['hands'][$s], $cards));
        $g['bili']['gives'][$s] = $cards;
        self::event($g, ['t' => 'biligive', 'seat' => $s]);
        for ($q = 0; $q < 4; $q++) if ($q !== $g['dealer'] && $g['bili']['gives'][$q] === null) return true;
        // les trois écarts sont faits : le donneur a ses 13 cartes, les annonces commencent
        for ($q = 0; $q < 4; $q++) if ($q !== $g['dealer']) foreach ($g['bili']['gives'][$q] as $c) $g['hands'][$g['dealer']][] = $c;
        foreach ($g['hands'] as &$h) sort($h);
        unset($h);
        $g['origHands'] = $g['hands'];
        self::startAuction($g);
        return true;
    }

    /** Après « tout le monde passe » (ou un jeu blanc) : friche ou bili avec le même donneur, sinon donne suivante. */
    static function afterAllPass(array &$g): void
    {
        if (!empty($g['redeal'])) self::newDeal($g);
        else self::nextDeal($g);
    }

    /** Jeu blanc : aucune figure (Valet, Dame, Roi) et au plus un As. */
    static function blancHand(array $hand): bool
    {
        $aces = 0;
        foreach ($hand as $c) {
            $r = $c % 13;
            if ($r >= 9 && $r <= 11) return false;
            if ($r === 12) $aces++;
        }
        return $aces <= 1;
    }

    static function event(array &$g, array $e): void
    {
        $g['evSeq'] = ($g['evSeq'] ?? 0) + 1;
        $e['id'] = $g['evSeq'];
        $g['events'][] = $e;
        if (count($g['events']) > 120) $g['events'] = array_slice($g['events'], -100);
    }

    static function hasSuit(array $hand, int $suit): bool
    {
        foreach ($hand as $c) if (intdiv($c, 13) === $suit) return true;
        return false;
    }

    // ================================================================ enchères

    /**
     * Enchère la plus forte. Une proposition non emballée n'engage personne : elle n'entre
     * pas dans la comparaison (sauf $withProps, pour l'affichage). Exemple : ♥ proposé puis ♣
     * proposé, ♣ peut être emballé à 8 plis tant que ♥ ne l'est pas.
     */
    static function topIndex(array $items, int $exclude = -1, bool $withProps = false): int
    {
        $best = -1; $bv = -1;
        foreach ($items as $i => $it) {
            if ($i === $exclude || (!$withProps && $it['kind'] === 'prop')) continue;
            if ($it['v'] > $bv) { $bv = $it['v']; $best = $i; }
        }
        return $best;
    }

    static function topValue(array $items, int $exclude = -1): int
    {
        $i = self::topIndex($items, $exclude);
        return $i < 0 ? 0 : $items[$i]['v'];
    }

    static function itemOf(array $items, int $seat): int
    {
        foreach ($items as $i => $it) if (in_array($seat, $it['seats'], true)) return $i;
        return -1;
    }

    static function needsToAct(array $a, int $s): bool
    {
        if ($a['passed'][$s]) return false;
        // le trou est annoncé d'office, mais son détenteur garde la parole à son tour : il confirme (« Jouer le trou ») ou
        // annonce plus haut ; une fois confirmé, il ne reparle que si quelqu'un annonce plus haut
        if (self::trouHolder($a, $s)) return empty($a['trouOk']);
        $i = self::itemOf($a['items'], $s);
        if ($i < 0) return true;
        $it = $a['items'][$i];
        if ($it['kind'] === 'prop') return true;
        $top = self::topIndex($a['items']);
        if ($it['kind'] === 'pair') return $it['seats'][1] === $s && $i !== $top;
        return $i !== $top;
    }

    /** Un autre joueur (que $s) pourrait-il encore emballer ? */
    /**
     * Un autre joueur que $s pourrait-il encore emballer une proposition en $suit ?
     * Un joueur libre le peut ; un joueur qui a déjà proposé aussi, à condition de monter
     * de couleur (sa couleur doit être inférieure à $suit).
     */
    static function someoneCanAccept(array $a, int $s, int $suit): bool
    {
        for ($q = 0; $q < 4; $q++) {
            if ($q === $s || $a['passed'][$q]) continue;
            $i = self::itemOf($a['items'], $q);
            if ($i >= 0) {
                $it = $a['items'][$i];
                if ($it['kind'] === 'prop' && $it['suit'] < $suit) return true;
                continue;
            }
            if ($a['proposed'][$q] < 0 || $a['proposed'][$q] < $suit) return true;
        }
        return false;
    }

    /** La proposition $i peut-elle encore être emballée par un autre joueur (libre, ou proposeur de couleur inférieure) ? */
    static function propAcceptable(array $a, int $i): bool
    {
        $it = $a['items'][$i];
        $ps = $it['seats'][0];
        $su = $it['suit'];
        for ($q = 0; $q < 4; $q++) {
            if ($q === $ps || $a['passed'][$q]) continue;
            $j = self::itemOf($a['items'], $q);
            if ($j >= 0) {
                if ($a['items'][$j]['kind'] === 'prop' && $a['items'][$j]['suit'] < $su) return true;
                continue;
            }
            if ($a['proposed'][$q] < $su) return true; // -1 si le joueur n'a rien proposé
        }
        return false;
    }

    static function minEmb(int $suit, int $top): int
    {
        foreach (W::EMB as $k => $code) if (W::value($code, $suit) > $top) return $k;
        return 0;
    }

    /** Options légales d'enchère pour le joueur au tour. Chaque option : id, label, group, desc. */
    static function bidOptions(array $g, int $s): array
    {
        $a = $g['auction'];
        $hand = $g['hands'][$s];
        $items = $a['items'];
        $top = self::topValue($items);
        $opts = [];
        $add = function (string $id, string $label, string $group, string $desc = '') use (&$opts) {
            $opts[] = ['id' => $id, 'label' => $label, 'group' => $group, 'desc' => $desc];
        };
        $topIt = self::topIndex($items);
        $trouMine = self::trouHolder($a, $s);
        $royal = $a['trou'] && ($a['trou']['code'] ?? 'TROU') === 'TROUR';
        $add('pass', $trouMine ? ($royal ? 'Jouer le trou royal' : 'Jouer le trou') : 'Passer', 'main', $trouMine
            ? ($royal
                ? 'Vous avez les 4 as : le trou royal est annoncé. Le détenteur du roi de cœur (ou, si vous l\'avez, du roi de carreau, de trèfle, de pique) sera votre partenaire et choisira l\'atout ; il faut 10 plis à deux.'
                : 'Vous avez 3 as : le trou est annoncé. Le détenteur du 4e as sera votre partenaire et choisira l\'atout ; il faut 9 plis à deux.')
            : 'Vous ne prenez aucun engagement pour cette donne.');
        $mine = self::itemOf($items, $s);
        $myItem = $mine >= 0 ? $items[$mine] : null;
        // contre une misère, on ne joue plus à deux : seul un solo (8 plis) ou un contrat supérieur la bat
        $vsMisere = $topIt >= 0 && $items[$topIt]['kind'] === 'mis';

        $acceptOpts = function (int $minSuit) use ($items, $hand, $s, $add, $vsMisere) {
            if ($vsMisere) return;
            foreach ($items as $i => $it) {
                if ($it['kind'] !== 'prop' || $it['seats'][0] === $s || $it['suit'] <= $minSuit) continue;
                if (!self::hasSuit($hand, $it['suit'])) continue;
                $k = self::minEmb($it['suit'], self::topValue($items, $i));
                if ($k === 0) continue; // aucun emballage ne bat l'annonce la plus forte (abondance, grande misère…)
                $k = max($k, W::target($it['code']));
                if ($k < 8 || $k > 13) continue;
                $add('acc:' . $it['seats'][0], 'Emballer ' . W::SUIT_SYM[$it['suit']] . ($k > 8 ? " ($k plis)" : ''), 'main',
                    "Vous devenez le partenaire de la proposition en " . W::SUIT_NAMES[$it['suit']] . " : ensemble vous devez réussir $k plis.");
            }
        };

        if ($a['waiting'][$s]) {
            $acceptOpts(-1);
            return $opts;
        }
        if ($myItem && $myItem['kind'] === 'pair') {
            // partenaire surenchéri : peut seulement monter le nombre de plis
            $k = self::minEmb($myItem['suit'], self::topValue($items, $mine));
            if ($k >= 8 && !$vsMisere) $add("raise:$k", "Monter à $k plis " . W::SUIT_SYM[$myItem['suit']], 'main', "Vous maintenez l'emballage en vous engageant à $k plis à deux.");
            return $opts;
        }
        $picco = self::opt($g, 'piccolissimo');
        $specials = function (bool $allowSoloRaise) use ($top, $add, $myItem, $picco) {
            foreach (W::MIS as $code) {
                if ($code === 'PCSM' && !$picco) continue;
                $v = W::value($code, -1);
                if ($v > $top) $add("sp:$code", W::LABEL[$code], 'mis', self::desc($code));
            }
            foreach ([9, 10, 11] as $n) for ($su = 3; $su >= 0; $su--) {
                if ($myItem && strpos($myItem['code'], 'AB') === 0 && $myItem['suit'] !== $su) continue;
                $code = "AB$n";
                if (W::value($code, $su) > $top) $add("sp:$code:$su", "Abondance $n " . W::SUIT_SYM[$su], 'ab', self::desc($code));
            }
            foreach (['PC', 'GC'] as $code) for ($su = 3; $su >= -1; $su--) {
                if (W::value($code, $su) > $top) $add("sp:$code:$su", W::contractLabel($code, $su), 'slam', self::desc($code));
            }
        };
        if ($myItem && $myItem['kind'] === 'prop') {
            $su0 = $myItem['suit'];
            $add('keep', 'Maintenir ' . W::SUIT_SYM[$su0], 'main', 'Vous gardez votre proposition : un autre joueur peut encore l\'emballer.');
            $acceptOpts($su0);
            foreach (W::SOLO as $n => $code) if (W::value($code, $su0) > $top) {
                $add("solo:$n:$su0", "Seul $n plis " . W::SUIT_SYM[$su0], 'solo', self::desc($code)); break;
            }
            $specials(false);
            return $opts;
        }
        if ($myItem && ($myItem['kind'] === 'solo' || $myItem['kind'] === 'mis' || $myItem['kind'] === 'blanc')) {
            if ($myItem['code'][0] === 'S') {
                foreach (W::SOLO as $n => $code) if (W::value($code, $myItem['suit']) > $top)
                    $add("solo:$n:" . $myItem['suit'], "Seul $n plis " . W::SUIT_SYM[$myItem['suit']], 'main', self::desc($code));
            }
            $specials(true);
            return $opts;
        }
        // joueur libre (jamais engagé) ou proposeur libéré
        $topIt = self::topIndex($items);
        // jeu blanc (option) : aucune figure et au plus un as ; la donne est rejouée en friche, sauf abondance ou mieux
        if (self::opt($g, 'jeuBlanc') && ($g['mode'] ?? null) !== 'bili' && !$myItem && W::value('BLANC', -1) > $top && self::blancHand($hand))
            $add('blanc', 'Jeu blanc', 'main', 'Vous n\'avez aucune figure et au plus un as : la donne est rejouée en friche (mêmes jeux empilés, sans mélanger), sauf si quelqu\'un annonce une abondance ou mieux.');
        if ($topIt >= 0 && $items[$topIt]['kind'] === 'mis' && !in_array($s, $items[$topIt]['seats'], true)) {
            $code = $items[$topIt]['code'];
            $add("join", W::LABEL[$code] . ' aussi', 'mis', 'Vous jouez aussi la ' . W::LABEL[$code] . ', chacun pour soi.');
        }
        $soloSuits = []; // couleurs qu'on proposerait, mais que personne ne pourrait emballer : on y joue seul d'emblée
        if ($a['proposed'][$s] < 0 && !$a['free'][$s]) {
            if ($s === ($g['dealer'] + 1) % 4 && $a['acted'] === 0 && !$a['trou'])
                $add('wait', 'Attendre', 'main', "Vous ne proposez rien pour l'instant mais vous pourrez emballer une proposition plus tard.");
            if (!$vsMisere) {
                for ($su = 3; $su >= 0; $su--) {
                    if (!self::hasSuit($hand, $su)) continue;
                    // une couleur déjà proposée (ou emballée) ne peut qu'être emballée, pas reproposée
                    $taken = false;
                    foreach ($items as $it) if (($it['kind'] === 'prop' || $it['kind'] === 'pair') && $it['suit'] === $su) $taken = true;
                    if ($taken) continue;
                    if (!self::someoneCanAccept($a, $s, $su)) { if ($topIt >= 0) $soloSuits[] = $su; continue; }
                    $k = self::minEmb($su, $top);
                    if ($k < 8) continue;
                    $add("prop:$su", 'Proposer ' . W::SUIT_SYM[$su] . ($k > 8 ? " ($k plis)" : ''), 'main',
                        "Vous cherchez un partenaire pour réussir $k plis à deux, atout " . W::SUIT_NAMES[$su] . '.');
                }
            }
        }
        $acceptOpts($a['proposed'][$s]);
        // seul : contre une misère (seul 8), un joueur qui n'a encore rien annoncé le peut dans la couleur de son choix ;
        // sinon seulement dans une couleur qu'il annoncerait sans que personne ne puisse l'emballer
        if ($a['proposed'][$s] < 0 && !$a['free'][$s] && ($vsMisere || $soloSuits)) {
            for ($su = 3; $su >= 0; $su--) foreach (W::SOLO as $n => $code) {
                if (!$vsMisere && !in_array($su, $soloSuits, true)) break;
                if (W::value($code, $su) > $top) { $add("solo:$n:$su", "Seul $n plis " . W::SUIT_SYM[$su], 'solo', self::desc($code)); break; }
            }
        }
        if ($a['free'][$s] && ($su = $a['proposed'][$s]) >= 0) {
            // seul : uniquement dans la couleur qu'on avait proposée
            foreach (W::SOLO as $n => $code) {
                if (W::value($code, $su) > $top) { $add("solo:$n:$su", "Seul $n plis " . W::SUIT_SYM[$su], 'solo', self::desc($code)); break; }
            }
        }
        $specials(false);
        return $opts;
    }

    /** Le joueur $s est-il le détenteur des 3 as d'un trou encore en jeu ? */
    static function trouHolder(array $a, int $s): bool
    {
        if (!$a['trou'] || $a['trou']['seat'] !== $s) return false;
        $t = self::topIndex($a['items']);
        return $t >= 0 && $a['items'][$t]['kind'] === 'trou';
    }

    static function desc(string $code): string
    {
        $d = [
            'PM' => 'Ne faire aucun pli. Chaque joueur écarte d\'abord une carte (12 plis joués). Sans atout.',
            'PIC' => 'Faire exactement 1 pli, ni plus ni moins. Sans atout.',
            'PCSM' => 'Faire exactement 2 plis, ni plus ni moins. Sans atout.',
            'GM' => 'Ne faire aucun pli sur 13. Sans atout.',
            'GMT' => 'Ne faire aucun pli, cartes étalées sur la table après le premier pli.',
            'AB9' => 'Faire 9 plis seul contre trois. Vous choisissez l\'atout et entamez.',
            'AB10' => 'Faire 10 plis seul contre trois. Vous choisissez l\'atout et entamez.',
            'AB11' => 'Faire 11 plis seul contre trois. Vous choisissez l\'atout et entamez.',
            'PC' => 'Faire 12 plis seul. Vous entamez.',
            'GC' => 'Faire les 13 plis seul. Vous entamez.',
            'S6' => 'Faire 6 plis seul contre trois, dans l\'atout de votre choix.',
            'S7' => 'Faire 7 plis seul contre trois, dans l\'atout de votre choix.',
            'S8' => 'Faire 8 plis seul contre trois, dans l\'atout de votre choix.',
        ];
        return $d[$code] ?? '';
    }

    static function bidText(array $g, int $s, string $id): string
    {
        $p = explode(':', $id);
        $a = $g['auction'];
        switch ($p[0]) {
            case 'pass':
                if (self::trouHolder($a, $s)) return ($a['trou']['code'] ?? 'TROU') === 'TROUR' ? 'Je joue le trou royal' : 'Je joue le trou';
                return 'Passe'; // après un trou, « Passe » suffit : on sait ce qu'on laisse jouer
            case 'wait': return 'J\'attends';
            case 'blanc': return 'Jeu blanc';
            case 'keep':
                $i = self::itemOf($a['items'], $s);
                return 'Je maintiens ' . ($i >= 0 ? W::SUIT_SYM[$a['items'][$i]['suit']] : '');
            case 'prop':
                $k = self::minEmb((int)$p[1], self::topValue($a['items']));
                return 'Je propose ' . W::SUIT_SYM[(int)$p[1]] . ($k > 8 ? " ($k)" : '');
            case 'acc':
                $i = self::itemOf($a['items'], (int)$p[1]);
                return 'J\'emballe ' . ($i >= 0 ? W::SUIT_SYM[$a['items'][$i]['suit']] : '');
            case 'raise': return "Je monte à {$p[1]}";
            case 'solo': return "Seul {$p[1]} " . W::SUIT_SYM[(int)$p[2]];
            case 'join':
                $t = self::topIndex($a['items']);
                return W::LABEL[$a['items'][$t]['code']] . ' aussi';
            case 'sp': return W::contractLabel($p[1], isset($p[2]) ? (int)$p[2] : -1);
        }
        return $id;
    }

    static function applyBid(array &$g, int $s, string $id): bool
    {
        $a = &$g['auction'];
        if ($g['phase'] !== 'bidding' || $a['turn'] !== $s) return false;
        $legal = false;
        foreach (self::bidOptions($g, $s) as $o) if ($o['id'] === $id) { $legal = true; break; }
        if (!$legal) return false;
        $text = self::bidText($g, $s, $id);
        $p = explode(':', $id);
        $items = &$a['items'];
        $mine = self::itemOf($items, $s);
        $removeMine = function () use (&$items, &$mine, $s) {
            if ($mine < 0) return;
            $seats = array_values(array_filter($items[$mine]['seats'], function ($x) use ($s) { return $x !== $s; }));
            if ($seats) $items[$mine]['seats'] = $seats;
            else array_splice($items, $mine, 1);
            $mine = -1;
        };
        switch ($p[0]) {
            case 'pass':
                if (self::trouHolder($a, $s)) {
                    // « Jouer le trou » : le détenteur confirme ; il reparlera si quelqu'un annonce plus haut
                    $a['trouOk'] = true;
                    break;
                }
                if ($mine >= 0 && $items[$mine]['kind'] === 'pair') {
                    $prop = $items[$mine]['seats'][0];
                    array_splice($items, $mine, 1);
                    $a['free'][$prop] = true;
                } else {
                    $removeMine();
                }
                $a['passed'][$s] = true;
                $a['waiting'][$s] = false;
                break;
            case 'wait':
                $a['waiting'][$s] = true;
                break;
            case 'prop':
                $su = (int)$p[1];
                $k = self::minEmb($su, self::topValue($items));
                $items[] = ['kind' => 'prop', 'code' => W::EMB[$k], 'suit' => $su, 'seats' => [$s], 'v' => W::value(W::EMB[$k], $su)];
                $a['proposed'][$s] = $su;
                break;
            case 'keep':
                $a['keeps'][$s] = ($a['keeps'][$s] ?? 0) + 1;
                break;
            case 'acc':
                // un proposeur qui emballe une couleur supérieure abandonne sa propre proposition
                if ($mine >= 0 && $items[$mine]['kind'] === 'prop') { array_splice($items, $mine, 1); $mine = -1; }
                $ps = (int)$p[1];
                $i = self::itemOf($items, $ps);
                $su = $items[$i]['suit'];
                $k = max(self::minEmb($su, self::topValue($items, $i)), W::target($items[$i]['code']));
                $items[$i] = ['kind' => 'pair', 'code' => W::EMB[$k], 'suit' => $su, 'seats' => [$ps, $s], 'v' => W::value(W::EMB[$k], $su)];
                $a['waiting'][$s] = false;
                $a['free'][$s] = false;
                break;
            case 'raise':
                $k = (int)$p[1];
                $items[$mine]['code'] = W::EMB[$k];
                $items[$mine]['v'] = W::value(W::EMB[$k], $items[$mine]['suit']);
                break;
            case 'solo':
                $n = (int)$p[1]; $su = (int)$p[2];
                $removeMine();
                $items[] = ['kind' => 'solo', 'code' => W::SOLO[$n], 'suit' => $su, 'seats' => [$s], 'v' => W::value(W::SOLO[$n], $su)];
                $a['free'][$s] = false;
                break;
            case 'join':
                $t = self::topIndex($items);
                $items[$t]['seats'][] = $s;
                $a['free'][$s] = false;
                break;
            case 'blanc':
                $removeMine();
                $items[] = ['kind' => 'blanc', 'code' => 'BLANC', 'suit' => -1, 'seats' => [$s], 'v' => W::value('BLANC', -1)];
                $a['free'][$s] = false;
                break;
            case 'sp':
                $code = $p[1]; $su = isset($p[2]) ? (int)$p[2] : -1;
                $removeMine();
                $kind = in_array($code, W::MIS, true) ? 'mis' : 'solo';
                $items[] = ['kind' => $kind, 'code' => $code, 'suit' => $su, 'seats' => [$s], 'v' => W::value($code, $su)];
                $a['free'][$s] = false;
                break;
        }
        unset($items);
        $a['acted']++;
        $a['history'][] = ['seat' => $s, 'text' => $text];
        $a['bubble'][$s] = $text;
        unset($a);
        self::event($g, ['t' => 'bid', 'seat' => $s, 'text' => $text]);
        self::advanceAuction($g, $s);
        return true;
    }

    static function advanceAuction(array &$g, int $from): void
    {
        $a = &$g['auction'];
        for ($k = 1; $k <= 4; $k++) {
            $q = ($from + $k) % 4;
            if (!self::needsToAct($a, $q)) continue;
            // la proposition non emballée expire quand le tour revient au proposeur,
            // sauf si quelqu'un peut encore l'emballer : il peut alors la maintenir
            $i = self::itemOf($a['items'], $q);
            if ($i >= 0 && $a['items'][$i]['kind'] === 'prop' && (!self::propAcceptable($a, $i) || ($a['keeps'][$q] ?? 0) >= 2)) {
                $su = $a['items'][$i]['suit'];
                array_splice($a['items'], $i, 1);
                $a['free'][$q] = true;
                $a['history'][] = ['seat' => $q, 'text' => 'Personne n\'emballe ' . W::SUIT_SYM[$su], 'sys' => true];
            }
            if (!self::needsToAct($a, $q)) continue;
            $a['turn'] = $q;
            // il a attendu et plus personne ne propose : « Passer » est son seul choix, inutile de le lui demander
            if (!empty($a['waiting'][$q]) && count(self::bidOptions($g, $q)) === 1) { unset($a); self::applyBid($g, $q, 'pass'); }
            return;
        }
        unset($a);
        self::finishAuction($g);
    }

    static function finishAuction(array &$g): void
    {
        $a = $g['auction'];
        $t = self::topIndex($a['items']);
        if ($t < 0 || $a['items'][$t]['code'] === 'BLANC') {
            // tout le monde passe : friche ou bili si l'option le prévoit ; jeu blanc : toujours la friche
            $blanc = $t >= 0 ? $a['items'][$t]['seats'][0] : -1;
            $passe = self::opt($g, 'passe');
            if ($passe === 'alterne' && $blanc < 0) {
                // friche et bili une fois sur deux (en commençant par la friche) ; le jeu blanc ne compte pas
                $passe = ($g['passeCount'] ?? 0) % 2 ? 'bili' : 'friche';
                $g['passeCount'] = ($g['passeCount'] ?? 0) + 1;
            }
            $g['redeal'] = $blanc >= 0 ? 'friche' : ($passe === 'none' ? null : $passe);
            self::event($g, ['t' => 'allpass', 'redeal' => $g['redeal'], 'blanc' => $blanc]);
            $g['phase'] = 'allpass';
            $g['allpassAt'] = microtime(true);
            return;
        }
        $it = $a['items'][$t];
        $code = $it['code'];
        $c = ['code' => $code, 'suit' => $it['suit'], 'trump' => $it['suit'], 'declarers' => $it['seats'], 'target' => W::target($code)];
        $leader = ($g['dealer'] + 1) % 4;
        if (W::isTrou($code)) {
            $c['declarers'] = [$a['trou']['seat'], $a['trou']['partner']];
            $c['trump'] = -1;
            $leader = $a['trou']['partner'];
        } elseif (in_array($code, W::MIS, true)) {
            $c['trump'] = -1;
        } elseif (strpos($code, 'AB') === 0 || $code === 'PC' || $code === 'GC') {
            $leader = $it['seats'][0];
        }
        $c['label'] = W::contractLabel($code, W::isTrou($code) ? -1 : $it['suit']);
        $c['leader'] = $leader;
        $g['contract'] = $c;
        $g['play'] = [
            'leader' => $leader, 'turn' => $leader, 'trick' => [], 'tricks' => [0, 0, 0, 0],
            'history' => [], 'last' => null, 'exposed' => false, 'voids' => [[0, 0, 0, 0], [0, 0, 0, 0], [0, 0, 0, 0], [0, 0, 0, 0]],
        ];
        self::event($g, ['t' => 'contract', 'label' => $c['label'], 'declarers' => $c['declarers']]);
        if (W::isTrou($code)) {
            $g['phase'] = 'trump';
        } elseif ($code === 'PM') {
            $g['phase'] = 'discard';
        } else {
            $g['phase'] = 'playing';
        }
    }

    // ============================================================ phases spéciales

    static function applyDiscard(array &$g, int $s, int $card): bool
    {
        if ($g['phase'] !== 'discard' || $g['discards'][$s] !== null) return false;
        $i = array_search($card, $g['hands'][$s], true);
        if ($i === false) return false;
        array_splice($g['hands'][$s], $i, 1);
        $g['discards'][$s] = $card;
        self::event($g, ['t' => 'discard', 'seat' => $s]);
        foreach ($g['discards'] as $d) if ($d === null) return true;
        $g['phase'] = 'playing';
        return true;
    }

    static function applyTrump(array &$g, int $s, int $suit): bool
    {
        if ($g['phase'] !== 'trump' || $g['contract']['leader'] !== $s || $suit < 0 || $suit > 3) return false;
        $g['contract']['trump'] = $suit;
        $g['contract']['suit'] = $suit;
        $g['contract']['label'] = W::LABEL[$g['contract']['code']] . ' ' . W::SUIT_SYM[$suit];
        $g['phase'] = 'playing';
        self::event($g, ['t' => 'trump', 'seat' => $s, 'suit' => $suit, 'text' => 'Atout ' . W::SUIT_SYM[$suit]]);
        return true;
    }

    // ===================================================================== jeu

    static function legalCards(array $hand, array $trick): array
    {
        if (!$trick) return $hand;
        $led = intdiv($trick[0]['card'], 13);
        $f = array_values(array_filter($hand, function ($c) use ($led) { return intdiv($c, 13) === $led; }));
        return $f ?: $hand;
    }

    static function trickWinner(array $trick, int $trump): int
    {
        $led = intdiv($trick[0]['card'], 13);
        $best = 0;
        for ($i = 1; $i < count($trick); $i++) {
            $c = $trick[$i]['card']; $b = $trick[$best]['card'];
            $cs = intdiv($c, 13); $bs = intdiv($b, 13);
            if ($cs === $bs) { if ($c > $b) $best = $i; }
            elseif ($cs === $trump && $bs !== $trump) $best = $i;
        }
        return $trick[$best]['seat'];
    }

    static function applyPlay(array &$g, int $s, int $card): bool
    {
        if ($g['phase'] !== 'playing') return false;
        $pl = &$g['play'];
        if ($pl['turn'] !== $s) return false;
        if (!in_array($card, self::legalCards($g['hands'][$s], $pl['trick']), true)) return false;
        $i = array_search($card, $g['hands'][$s], true);
        array_splice($g['hands'][$s], $i, 1);
        if ($pl['trick']) {
            $led = intdiv($pl['trick'][0]['card'], 13);
            if (intdiv($card, 13) !== $led) $pl['voids'][$s][$led] = 1;
        }
        $pl['trick'][] = ['seat' => $s, 'card' => $card];
        self::event($g, ['t' => 'play', 'seat' => $s, 'card' => $card]);
        if (count($pl['trick']) < 4) {
            $pl['turn'] = ($s + 1) % 4;
            return true;
        }
        $w = self::trickWinner($pl['trick'], $g['contract']['trump']);
        $pl['tricks'][$w]++;
        $pl['history'][] = ['leader' => $pl['trick'][0]['seat'], 'cards' => array_map(function ($x) { return $x['card']; }, $pl['trick']), 'winner' => $w];
        $pl['last'] = ['trick' => $pl['trick'], 'winner' => $w];
        $pl['trick'] = [];
        $pl['leader'] = $w;
        $pl['turn'] = $w;
        $pl['trickAt'] = microtime(true);
        self::event($g, ['t' => 'trick', 'winner' => $w]);
        if ($g['contract']['code'] === 'GMT' && !$pl['exposed']) {
            $pl['exposed'] = true;
            self::event($g, ['t' => 'expose', 'seats' => $g['contract']['declarers']]);
        }
        unset($pl);
        if (self::isDecided($g)) self::endDeal($g);
        return true;
    }

    /** Fin anticipée quand le résultat ne peut plus changer (misères, abondances, chelems, trou). */
    static function isDecided(array $g): bool
    {
        $c = $g['contract'];
        $t = $g['play']['tricks'];
        $left = count($g['hands'][0]);
        if ($left === 0) return true;
        $code = $c['code'];
        if (in_array($code, W::MIS, true)) {
            // un joueur de misère n'est fixé que lorsqu'il a dépassé le nombre de plis exigé (0, 1 ou 2)
            foreach ($c['declarers'] as $s) if ($t[$s] <= W::misTarget($code)) return false;
            return true;
        }
        if ($code[0] === 'E' || $code[0] === 'S') return false;
        $mine = 0;
        foreach ($c['declarers'] as $s) $mine += $t[$s];
        $done = 13 - $left - $mine; // plis des adversaires
        // trou : on continue tant que les 13 plis (trou double) restent possibles
        if (W::isTrou($code)) return $done > 13 - $c['target'] || ($done > 0 && $mine >= $c['target']);
        return $mine >= $c['target'] || $done > 13 - $c['target'];
    }

    static function endDeal(array &$g): void
    {
        $tricks = $g['play']['tricks'];
        $r = W::score($g['contract'], $tricks);
        for ($s = 0; $s < 4; $s++) $g['scores'][$s] += $r['deltas'][$s];
        $c = $g['contract'];
        $g['result'] = [
            'label' => $c['label'], 'declarers' => $c['declarers'], 'tricks' => $tricks,
            'deltas' => $r['deltas'], 'ok' => $r['ok'], 'success' => $r['success'],
            'early' => count($g['hands'][0]) > 0,
        ];
        $g['history'][] = [
            'no' => $g['dealNo'], 'dealer' => $g['dealer'], 'label' => $c['label'], 'declarers' => $c['declarers'],
            'tricks' => $tricks, 'deltas' => $r['deltas'], 'ok' => $r['ok'], 'scores' => $g['scores'],
        ];
        $g['archive'][] = self::dealRecord($g);
        if (count($g['archive']) > 80) $g['archive'] = array_slice($g['archive'], -80);
        $g['phase'] = 'end';
        $g['ready'] = [false, false, false, false];
        self::event($g, ['t' => 'end', 'ok' => $r['ok']]);
    }

    /** Enregistrement complet d'une donne terminée : mains, annonces, plis dans l'ordre, points. */
    static function dealRecord(array $g): array
    {
        $c = $g['contract'];
        $r = $g['result'];
        return [
            'no' => $g['dealNo'], 'dealer' => $g['dealer'], 'label' => $c['label'], 'code' => $c['code'], 'mode' => $g['mode'] ?? null,
            'trump' => $c['trump'], 'declarers' => $c['declarers'], 'target' => $c['target'], 'leader' => $c['leader'],
            'hands' => $g['origHands'], 'discards' => $g['discards'],
            'auction' => array_values(array_filter($g['auction']['history'], function ($h) { return empty($h['sys']); })),
            'tricks' => array_map(function ($t) { return ['l' => $t['leader'], 'c' => $t['cards'], 'w' => $t['winner']]; }, $g['play']['history']),
            'won' => $r['tricks'], 'deltas' => $r['deltas'], 'ok' => $r['ok'], 'success' => $r['success'], 'early' => $r['early'],
        ];
    }

    /** Donne n° $no si elle est terminée (null sinon). */
    static function findDeal(array $g, int $no): ?array
    {
        foreach ($g['archive'] ?? [] as $d) if ($d['no'] === $no) return $d;
        // tables créées avant l'archivage : seule la dernière donne terminée est disponible
        if (($g['dealNo'] ?? 0) === $no && $g['phase'] === 'end') return self::dealRecord($g);
        return null;
    }

    static function nextDeal(array &$g): void
    {
        $g['dealer'] = ($g['dealer'] + 1) % 4;
        self::newDeal($g);
    }

    // ============================================================ vue joueur

    /** Siège qui doit agir (-1 si personne / plusieurs). */
    static function actor(array $g): int
    {
        switch ($g['phase']) {
            case 'bidding': return $g['auction']['turn'];
            case 'trump': return $g['contract']['leader'];
            case 'playing': return $g['play']['turn'];
        }
        return -1;
    }

    static function view(array $g, int $me): array
    {
        $v = [
            'phase' => $g['phase'], 'dealer' => $g['dealer'] ?? 0, 'dealNo' => $g['dealNo'] ?? 0,
            'scores' => $g['scores'] ?? [0, 0, 0, 0], 'history' => $g['history'] ?? [],
            'me' => $me, 'actor' => isset($g['hands']) ? self::actor($g) : -1,
        ];
        if (!isset($g['hands']) || $g['phase'] === 'lobby') return $v;
        $v['hand'] = $me >= 0 ? $g['hands'][$me] : [];
        $v['counts'] = array_map('count', $g['hands']);
        $v['mode'] = $g['mode'] ?? null;
        $v['opts'] = $g['opts'] ?? W::OPTS;
        if ($g['phase'] === 'bili') $v['bili'] = ['given' => array_map(function ($x) { return $x !== null; }, $g['bili']['gives'])];
        $a = $g['auction'];
        $v['auction'] = [
            'history' => array_slice($a['history'], -40),
            'bubble' => $a['bubble'],
            'passed' => $a['passed'],
            'turn' => $a['turn'],
            'trou' => $a['trou'] ? $a['trou']['seat'] : -1,
            'trouCode' => $a['trou'] ? ($a['trou']['code'] ?? 'TROU') : null,
        ];
        if ($g['phase'] === 'bidding') {
            $t = self::topIndex($a['items']);
            if ($t < 0) $t = self::topIndex($a['items'], -1, true);
            $v['auction']['top'] = $t >= 0 ? ['label' => W::contractLabel($a['items'][$t]['code'], $a['items'][$t]['suit']) . ($a['items'][$t]['kind'] === 'prop' ? ' (proposition)' : ''), 'seats' => $a['items'][$t]['seats']] : null;
            if ($me >= 0 && $a['turn'] === $me) $v['options'] = self::bidOptions($g, $me);
        }
        if ($g['contract']) {
            $c = $g['contract'];
            $v['contract'] = ['code' => $c['code'], 'label' => $c['label'], 'trump' => $c['trump'], 'declarers' => $c['declarers'], 'target' => $c['target'], 'leader' => $c['leader']];
        }
        if ($g['phase'] === 'discard') {
            $v['discarded'] = array_map(function ($d) { return $d !== null; }, $g['discards']);
        }
        if ($g['play']) {
            $p = $g['play'];
            $v['play'] = ['trick' => $p['trick'], 'tricks' => $p['tricks'], 'turn' => $p['turn'], 'last' => $p['last'], 'leader' => $p['leader'], 'count' => count($p['history']),
                'hist' => array_map(function ($t) { return ['l' => $t['leader'], 'c' => $t['cards'], 'w' => $t['winner']]; }, $p['history'])];
            if ($g['phase'] === 'playing' && $me >= 0 && $p['turn'] === $me) $v['legal'] = self::legalCards($g['hands'][$me], $p['trick']);
            if ($p['exposed']) {
                $ex = [];
                foreach ($g['contract']['declarers'] as $d) if ($d !== $me) $ex[$d] = $g['hands'][$d];
                $v['exposed'] = (object)$ex;
            }
        }
        if ($g['phase'] === 'end') {
            $v['result'] = $g['result'];
            $v['allHands'] = $g['origHands'];
            $v['remaining'] = $g['hands'];
            $v['discards'] = $g['discards'];
            $v['ready'] = $g['ready'];
        }
        return $v;
    }
}
