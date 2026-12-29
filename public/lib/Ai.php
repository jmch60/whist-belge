<?php
/**
 * Intelligence artificielle du jeu de whist.
 *
 * - Heuristiques de jeu de la carte inspirées des conseils de joueurs confirmés
 *   (faire tomber les atouts puis s'arrêter, 2e main basse / 3e main haute, rejouer la
 *   couleur du partenaire, singleton pour couper, défausse, misère : passer sous
 *   la carte gagnante, se débarrasser des cartes dangereuses…). Voir docs/STRATEGIE.md.
 * - Monte-Carlo à information parfaite (PIMC) — on distribue
 *   au hasard les cartes inconnues (en respectant les absences constatées et les
 *   annonces), on joue la fin de donne avec les heuristiques et on garde la carte
 *   qui rapporte le plus de points en moyenne.
 * - Enchères : estimation des levées (formule + simulations), puis espérance de
 *   points d'après le barème officiel.
 */

require_once __DIR__ . '/Engine.php';

final class B
{
    /** @var int[] */ static $LO = [];
    /** @var int[] */ static $HI = [];
    /** @var int[] */ static $POP = [];
    const ALL = (1 << 52) - 1;

    static function init(): void
    {
        if (self::$POP) return;
        self::$LO[0] = -1; self::$HI[0] = -1; self::$POP[0] = 0;
        for ($x = 1; $x < 8192; $x++) {
            $lo = 0; while (!($x >> $lo & 1)) $lo++;
            $hi = 12; while (!($x >> $hi & 1)) $hi--;
            self::$LO[$x] = $lo; self::$HI[$x] = $hi;
            self::$POP[$x] = self::$POP[$x >> 1] + ($x & 1);
        }
    }

    static function sb(int $m, int $s): int { return ($m >> (13 * $s)) & 8191; }
    static function pop(int $m): int { return self::$POP[$m & 8191] + self::$POP[($m >> 13) & 8191] + self::$POP[($m >> 26) & 8191] + self::$POP[($m >> 39) & 8191]; }
    static function mask(array $cards): int { $m = 0; foreach ($cards as $c) $m |= 1 << $c; return $m; }
    static function cards(int $m): array
    {
        $r = [];
        for ($s = 0; $s < 4; $s++) { $x = ($m >> (13 * $s)) & 8191; while ($x) { $r[] = 13 * $s + self::$LO[$x]; $x &= $x - 1; } }
        return $r;
    }
    /** Le rang $r est-il maître (aucune carte plus haute dehors) ? */
    static function isTop(int $r, int $outSuit): bool { return ($outSuit >> ($r + 1)) === 0; }
    /** Carte la plus basse équivalente à $r (aucune carte dehors entre les deux). */
    static function lowEq(int $mine, int $out, int $r): int
    {
        $best = $r;
        for ($k = $r - 1; $k >= 0; $k--) {
            if ($out >> $k & 1) break;
            if ($mine >> $k & 1) $best = $k;
        }
        return $best;
    }
}
B::init();

/** État de jeu compact (masques de bits) utilisé pour les simulations. */
final class Sim
{
    public $hands = [0, 0, 0, 0];
    public $played = 0;
    public $playedBy = [0, 0, 0, 0]; // cartes déjà jouées par chaque siège (entrée du réseau de neurones)
    public $trick = [];     // [[seat, card], …]
    public $leader = 0;
    public $tricks = [0, 0, 0, 0];
    public $voids = [0, 0, 0, 0]; // bits de couleurs absentes
    public $trump = -1;
    public $code = 'E8';
    public $decl = [];
    public $isDecl = [false, false, false, false];
    public $team = [0, 0, 0, 0];  // 1 = camp déclarant, 0 = défense (misère : chaque déclarant a son propre camp)
    public $mis = false;
    public $exposedSeats = [];
    public $exposed = false;
    public $discard = [-1, -1, -1, -1];
    public $leadSuits = [0, 0, 0, 0];
    // Appels (conventions entre partenaires) : couleurs demandées et refusées par chaque joueur
    public $asked = [0, 0, 0, 0];    // par l'entame
    public $askedD = [0, 0, 0, 0];   // par la première défausse
    public $refused = [0, 0, 0, 0];
    public $called = 0;     // bits : joueurs ayant déjà fait leur appel d'entame
    public $proposed = [-1, -1, -1, -1]; // couleur proposée aux enchères par chaque joueur (-1 : aucune)
    public $trumpRounds = 0; // nombre de plis entamés à l'atout
    /** L'appel par l'entame ne vaut qu'après au moins un tour d'atout (désactivable pour les duels). */
    public static $callAfterTrump = true;
    public $discarded = 0;  // bits : joueurs ayant déjà défaussé
    public $done = 0;      // plis terminés
    public $total = 13;

    function setContract(string $code, int $trump, array $decl): void
    {
        $this->code = $code; $this->trump = $trump; $this->decl = $decl;
        $this->mis = in_array($code, W::MIS, true);
        for ($s = 0; $s < 4; $s++) {
            $this->isDecl[$s] = in_array($s, $decl, true);
            $this->team[$s] = $this->isDecl[$s] ? ($this->mis ? 10 + $s : 1) : 0;
        }
        $this->exposedSeats = $code === 'GMT' ? $decl : [];
    }

    function turn(): int { return ($this->leader + count($this->trick)) % 4; }

    function legal(int $p): int
    {
        $h = $this->hands[$p];
        if (!$this->trick) return $h;
        $led = intdiv($this->trick[0][1], 13);
        $f = $h & (8191 << (13 * $led));
        return $f ?: $h;
    }

    /** Cartes que $p ne voit pas (en main des autres ou écartées). */
    function outFor(int $p): int
    {
        $o = B::ALL & ~$this->hands[$p] & ~$this->played;
        if ($this->discard[$p] >= 0) $o &= ~(1 << $this->discard[$p]);
        return $o;
    }

    /** Main possible de $q vue par $p. */
    function possible(int $q, int $p, int $out): int
    {
        if ($this->exposed && in_array($q, $this->exposedSeats, true)) return $this->hands[$q];
        $m = $out;
        if ($this->exposed) foreach ($this->exposedSeats as $e) if ($e !== $p && $e !== $q) $m &= ~$this->hands[$e];
        $v = $this->voids[$q];
        for ($s = 0; $s < 4; $s++) if ($v >> $s & 1) $m &= ~(8191 << (13 * $s));
        return $m;
    }

    function winning(): array
    {
        $led = intdiv($this->trick[0][1], 13);
        $b = $this->trick[0];
        for ($i = 1, $n = count($this->trick); $i < $n; $i++) {
            $c = $this->trick[$i][1]; $cs = intdiv($c, 13); $bs = intdiv($b[1], 13);
            if ($cs === $bs) { if ($c > $b[1]) $b = $this->trick[$i]; }
            elseif ($cs === $this->trump && $bs !== $this->trump) $b = $this->trick[$i];
        }
        return [$b[1], $b[0]];
    }

    function play(int $p, int $c): void
    {
        $this->noteSignal($p, $c);
        if ($this->trick) {
            $led = intdiv($this->trick[0][1], 13);
            if (intdiv($c, 13) !== $led) $this->voids[$p] |= 1 << $led;
        } else {
            $this->leadSuits[$p] |= 1 << intdiv($c, 13);
        }
        $this->hands[$p] &= ~(1 << $c);
        $this->played |= 1 << $c;
        $this->playedBy[$p] |= 1 << $c;
        $this->trick[] = [$p, $c];
        if (count($this->trick) === 4) {
            [, $w] = $this->winning();
            $this->tricks[$w]++;
            $this->leader = $w;
            $this->trick = [];
            $this->done++;
            if ($this->code === 'GMT') $this->exposed = true;
        }
    }

    function finished(): bool { return $this->done >= $this->total; }

    /**
     * Note les appels faits par $p en jouant $c (à appeler avant d'ajouter la carte au pli) :
     * - une fois l'atout joué au moins une fois, la première carte non maîtresse qu'il entame dans une autre couleur
     *   demande au partenaire de rejouer cette couleur (il y tient le Roi, ou il veut y couper) — sauf s'il répond
     *   lui-même à l'appel de son partenaire ; avant tout tour d'atout, une entame n'est pas un appel ;
     * - sa première défausse : petite carte (2 à 7) = « je veux cette couleur », grosse = « je n'en veux pas ».
     */
    function noteSignal(int $p, int $c): void
    {
        if ($this->mis) return;
        $s = intdiv($c, 13); $r = $c % 13;
        if (!$this->trick) {
            if ($s === $this->trump) { $this->trumpRounds++; return; }
            if ($this->called >> $p & 1) return;
            if (self::$callAfterTrump && $this->trump >= 0 && $this->trumpRounds === 0) return;
            for ($t = 0; $t < 4; $t++) if ($t !== $p && $this->team[$t] === $this->team[$p] && (($this->asked[$t] | $this->askedD[$t]) >> $s & 1)) return;
            if (B::sb(B::ALL & ~$this->played, $s) >> ($r + 1)) { $this->asked[$p] |= 1 << $s; $this->called |= 1 << $p; }
            return;
        }
        $led = intdiv($this->trick[0][1], 13);
        if ($s === $led || $s === $this->trump || ($this->discarded >> $p & 1)) return;
        $this->discarded |= 1 << $p;
        if ($r <= 5) $this->askedD[$p] |= 1 << $s; else $this->refused[$p] |= 1 << $s;
    }
}

final class Heur
{
    /** Raison de la dernière décision (pour les conseils affichés au joueur). */
    public static $why = '';
    /** Le dernier coup relève d'un principe ferme (faire tomber les atouts) : la simulation ne peut que choisir une autre carte de la même couleur. */
    public static $firm = false;
    public static $firmOn = true;
    /** Le dernier coup est imposé (As en 2e main quand un adversaire joue en dernier) : aucune simulation ne le remplace. */
    public static $lock = false;
    /** Le dernier coup prend le pli avec une carte qui ne peut pas être battue : le réseau ne propose pas de jouer petit à la place. */
    public static $take = false;
    /** Règle « carte maîtresse en deuxième main sur entame adverse à l'atout » (désactivable pour les duels). */
    public static $cashTopSecond = true;
    /** … aussi sans atout (sinon : seulement dans les contrats à l'atout). */
    public static $cashAllContracts = true;
    /** … et seulement si la carte entamée est au moins de ce rang (0 = toutes, 7 = le 9). */
    public static $cashMinLed = 0;
    /** Appels entre partenaires (bits, désactivables pour les duels) : 1 = répondre aux appels, 2 = tenir compte des
     *  refus et des couleurs déjà jouées par le partenaire à l'entame, 4 = appeler par la première défausse. */
    public static $conv = 7;
    /** Variantes de l'appel par la défausse (duels) : appeler aussi avec un Roi gardé ; défausser gros pour refuser. */
    public static $sigKing = true;
    public static $sigRefuse = true;
    public static $readD = true;
    /** Contrat à deux : faire tomber les atouts dès qu'on a la main, même avec des atouts courts (désactivable pour les duels). */
    public static $drawAll = true;
    /** Tenir compte des couleurs proposées aux enchères pour choisir l'entame. */
    public static $bidAware = true;
    /** Contrat à deux : le partenaire du proposeur, sans l'atout maître, fait tomber les atouts en jouant un petit. */
    public static $smallTr = true;
    /** Déclarant : plis qu'on peut encore perdre en dessous desquels on prend toujours avec sa carte maîtresse en 2e main
     *  (2 = au plus deux plis de marge ; -99 désactive, pour les duels). */
    public static $budgetCash = 2;

    static function card(int $s, int $r): int { return 13 * $s + $r; }

    static function choose(Sim $g, int $p): int
    {
        self::$firm = false; self::$lock = false; self::$take = false;
        $legal = $g->legal($p);
        if (B::pop($legal) === 1) { self::$why = 'Carte obligatoire.'; return B::cards($legal)[0]; }
        if ($g->mis) {
            if ($g->isDecl[$p]) {
                // piccolo (1 pli) et piccolissimo (2 plis) : on cherche à faire ses plis tant qu'il en manque
                if ($g->tricks[$p] < W::misTarget($g->code)) return self::piccoloTake($g, $p, $legal);
                return self::misDecl($g, $p, $legal);
            }
            return self::misDef($g, $p, $legal);
        }
        return self::positive($g, $p, $legal);
    }

    // ------------------------------------------------------- contrats positifs

    static function positive(Sim $g, int $p, int $legal): int
    {
        $out = $g->outFor($p);
        $tr = $g->trump;
        $pos = count($g->trick);
        if ($pos === 0) return self::lead($g, $p, $legal, $out);
        $led = intdiv($g->trick[0][1], 13);
        [$wc, $ws] = $g->winning();
        $mate = $g->team[$ws] === $g->team[$p];
        $in = B::sb($legal, $led);
        if ($in) {
            if ($mate && self::winnerSafe($g, $p, $wc, $ws, $out, $pos)) {
                self::$why = 'Votre partenaire remporte le pli : jouez petit.';
                return self::card($led, B::$LO[$in]);
            }
            if (intdiv($wc, 13) !== $led) { self::$why = 'Le pli est coupé : fournissez votre plus petite carte.'; return self::card($led, B::$LO[$in]); }
            $wr = $wc % 13;
            $beat = $in & ~((2 << $wr) - 1);
            if (!$beat) { self::$why = 'Vous ne pouvez pas gagner ce pli : gardez vos bonnes cartes.'; return self::card($led, B::$LO[$in]); }
            $outS = B::sb($out, $led);
            if ($pos === 3) {
                self::$why = $mate ? 'Dernier à jouer : jouez petit.' : 'Dernier à jouer : prenez le pli au plus juste.';
                self::$take = !$mate;
                return $mate ? self::card($led, B::$LO[$in]) : self::card($led, B::$LO[$beat]);
            }
            if ($pos === 1) {
                $ledR = $g->trick[0][1] % 13;
                $mateAfter = false;
                for ($i = $pos + 1; $i < 4; $i++) if ($g->team[($g->leader + $i) % 4] === $g->team[$p]) $mateAfter = true;
                $hi = B::$HI[$beat];
                // carte maîtresse en deuxième main : on la joue si aucun partenaire ne suit, si la couleur est
                // presque épuisée, ou — à l'atout — quand un adversaire entame : il cherche peut-être une coupe,
                // et l'As gardé pourrait être coupé plus tard (« deuxième main basse » ne vaut pas ici)
                $oppLead = $g->team[$g->trick[0][0]] !== $g->team[$p];
                // partenaire en 3e position mais adversaire en 4e : celui-ci pourra toujours dépasser le partenaire,
                // on encaisse donc sa carte maîtresse ; on ne joue petit que si un partenaire termine le pli
                $lastMate = $g->team[($g->leader + 3) % 4] === $g->team[$p];
                // déclarant qui ne peut plus perdre qu'un pli (ou plus aucun) : aucune impasse, on prend avec sa carte maîtresse
                if ($g->isDecl[$p] && B::isTop($hi, $outS) && self::safeCard($g, $p, self::card($led, $hi), $out, $pos)) {
                    $won = 0;
                    foreach ($g->decl as $d) $won += $g->tricks[$d];
                    if ($g->total - W::target($g->code) - ($g->done - $won) <= self::$budgetCash) {
                        self::$lock = true;
                        self::$why = 'Le contrat n\'a presque plus de marge : pas d\'impasse, prenez avec votre carte maîtresse.';
                        return self::card($led, B::lowEq($in, $outS, $hi));
                    }
                }
                $cash = !$mateAfter || B::pop($outS) <= 4 || (self::$cashTopSecond && !$lastMate && (self::$cashAllContracts || $tr >= 0) && $g->trick[0][1] % 13 >= self::$cashMinLed);
                if (B::isTop($hi, $outS) && self::safeCard($g, $p, self::card($led, $hi), $out, $pos) && $cash) {
                    self::$why = 'Vous tenez la carte maîtresse : encaissez ce pli.';
                    self::$take = true;
                    if ($mateAfter && !$lastMate) { // pas d'impasse quand un adversaire joue en dernier
                        self::$lock = true;
                        self::$why = 'Un adversaire joue en dernier : ne tentez pas d\'impasse, prenez avec votre carte maîtresse.';
                    }
                    return self::card($led, B::lowEq($in, $outS, $hi));
                }
                if ($ledR >= 9 && !$mate) {
                    self::$why = 'On couvre un honneur par un honneur.';
                    return self::card($led, B::$LO[$beat]);
                }
                self::$why = 'Deuxième main basse : on joue petit.';
                return self::card($led, B::$LO[$in]);
            }
            // troisième main
            $x = $beat;
            while ($x) {
                $r = B::$LO[$x]; $x &= $x - 1;
                if (self::safeCard($g, $p, self::card($led, $r), $out, $pos)) {
                    self::$why = 'Troisième main : prenez avec la plus petite carte sûre.';
                    self::$take = true;
                    return self::card($led, $r);
                }
            }
            if ($mate) { self::$why = 'Votre partenaire mène : jouez petit.'; return self::card($led, B::$LO[$in]); }
            self::$why = 'Troisième main haute : forcez les honneurs adverses.';
            return self::card($led, B::lowEq($in, $outS, B::$HI[$beat]));
        }
        // absence dans la couleur demandée
        if ($mate && self::winnerSafe($g, $p, $wc, $ws, $out, $pos)) {
            self::$why = 'Votre partenaire gagne le pli : défaussez une petite carte.';
            return self::discard($g, $p, $legal, $out);
        }
        if ($tr >= 0 && $led !== $tr && ($t = B::sb($legal, $tr))) {
            $min = intdiv($wc, 13) === $tr ? $wc % 13 + 1 : 0;
            $cand = $t & ~((1 << $min) - 1);
            if ($cand) {
                $x = $cand;
                while ($x) {
                    $r = B::$LO[$x]; $x &= $x - 1;
                    if (self::safeCard($g, $p, self::card($tr, $r), $out, $pos)) { self::$why = 'Coupez avec le plus petit atout suffisant.'; return self::card($tr, $r); }
                }
                if (!$mate) { self::$why = 'Coupez !'; return self::card($tr, B::$LO[$cand]); }
            }
        }
        self::$why = 'Défaussez la carte la moins utile.';
        return self::discard($g, $p, $legal, $out);
    }

    static function canBeat(Sim $g, int $p, int $q, int $wc, int $led, int $out): bool
    {
        $ph = $g->possible($q, $p, $out);
        $tr = $g->trump;
        $ledBits = B::sb($ph, $led);
        if (intdiv($wc, 13) === $led) {
            if ($ledBits >> ($wc % 13 + 1)) return true;
            if (!$ledBits && $tr >= 0 && $led !== $tr && B::sb($ph, $tr)) return true;
            return false;
        }
        return !$ledBits && (B::sb($ph, $tr) >> ($wc % 13 + 1)) !== 0;
    }

    static function winnerSafe(Sim $g, int $p, int $wc, int $ws, int $out, int $pos): bool
    {
        $led = intdiv($g->trick[0][1], 13);
        for ($i = $pos + 1; $i < 4; $i++) {
            $q = ($g->leader + $i) % 4;
            if ($g->team[$q] === $g->team[$ws]) continue;
            if (self::canBeat($g, $p, $q, $wc, $led, $out)) return false;
        }
        return true;
    }

    /** La carte $c jouée maintenant par $p gagnerait-elle sûrement le pli ? */
    static function safeCard(Sim $g, int $p, int $c, int $out, int $pos): bool
    {
        if ($g->trick) {
            [$wc] = $g->winning();
            $led = intdiv($g->trick[0][1], 13);
            $cs = intdiv($c, 13); $ws = intdiv($wc, 13);
            if ($cs === $ws) { if ($c < $wc) return false; }
            elseif (!($cs === $g->trump)) return false;
        } else {
            $led = intdiv($c, 13);
        }
        for ($i = $pos + 1; $i < 4; $i++) {
            $q = ($g->leader + $i) % 4;
            if ($g->team[$q] === $g->team[$p]) continue;
            if (self::canBeat($g, $p, $q, $c, $led, $out)) return false;
        }
        return true;
    }

    static function ruffRisk(Sim $g, int $p, int $s, int $out): bool
    {
        $tr = $g->trump;
        if ($tr < 0 || $s === $tr) return false;
        for ($q = 0; $q < 4; $q++) {
            if ($q === $p || $g->team[$q] === $g->team[$p]) continue;
            $ph = $g->possible($q, $p, $out);
            if (!B::sb($ph, $s) && B::sb($ph, $tr)) return true;
        }
        return false;
    }

    static function lead(Sim $g, int $p, int $hand, int $out): int
    {
        $tr = $g->trump;
        $decl = $g->isDecl[$p];
        $oppTrump = false;
        if ($tr >= 0) for ($q = 0; $q < 4; $q++) if ($g->team[$q] !== $g->team[$p] && B::sb($g->possible($q, $p, $out), $tr)) $oppTrump = true;
        // 1. Le camp déclarant fait tomber les atouts (puis s'arrête : ne pas vider les atouts du partenaire)
        if ($tr >= 0 && $decl && ($my = B::sb($hand, $tr)) && $oppTrump) {
            $o = B::sb($out, $tr);
            $nMy = B::$POP[$my]; $nO = B::$POP[$o];
            $top = B::isTop(B::$HI[$my], $o);
            $playedTr = B::$POP[B::sb($g->played, $tr)];
            $solo = count($g->decl) === 1;
            $go = $solo ? ($nMy >= $nO || ($top && $nMy >= 3)) : ($playedTr < 8 && (self::$drawAll || $top || $nMy >= 3));
            if ($go) {
                self::$firm = !$solo;
                $hi = B::$HI[$my];
                // partenaire de celui qui a proposé, sans l'atout maître : petit atout vers la force du partenaire —
                // les adversaires doivent monter, sinon le partenaire prend avec un petit atout
                if (self::$smallTr && !$solo && !$top && $g->proposed[$p] !== $tr) {
                    self::$why = 'Jouez un petit atout vers votre partenaire : les adversaires doivent monter, sinon il prend avec une petite carte.';
                    return self::card($tr, B::$LO[$my]);
                }
                if ($top || $hi >= 9) { self::$why = 'Faites tomber les atouts pour protéger vos couleurs.'; return self::card($tr, B::lowEq($my, $o, $hi)); }
                if (self::$drawAll && !$solo && $nMy <= 2) { self::$why = 'Contrat à deux : faites tomber les atouts, en commençant par le plus gros des vôtres.'; return self::card($tr, $hi); }
                self::$why = 'Faites tomber les atouts en commençant petit.';
                return self::card($tr, B::$LO[$my]);
            }
        }
        // 2. Répondre à l'appel du partenaire (ou, sans conventions, rejouer la couleur qu'il a entamée), avant
        // d'encaisser ses propres cartes maîtresses — sauf si un adversaire risque de couper
        // (les appels d'abord, puis les autres couleurs qu'il a entamées)
        $kinds = self::$conv & 1 ? ['asked'] : [];
        if (self::$conv & 4 && self::$readD) $kinds[] = 'askedD';
        $kinds[] = 'leadSuits';
        foreach ($kinds as $kind)
        for ($t = 0; $t < 4; $t++) {
            if ($t === $p || $g->team[$t] !== $g->team[$p]) continue;
            $want = $g->$kind[$t];
            for ($s = 0; $s < 4; $s++) {
                if ($s === $tr || !($want >> $s & 1)) continue;
                // inutile si le partenaire n'a plus ni la couleur ni d'atout pour couper
                if (($g->voids[$t] >> $s & 1) && ($tr < 0 || ($g->voids[$t] >> $tr & 1))) continue;
                $m = B::sb($hand, $s);
                if (!$m || self::ruffRisk($g, $p, $s, $out)) continue;
                if ($kind !== 'leadSuits') self::$firm = true; // répondre à un appel : ni le réseau ni les simulations ne changent de couleur
                self::$why = $kind !== 'leadSuits' ? 'Votre partenaire a appelé ' . W::SUIT_NAMES[$s] . ' : rejouez cette couleur.' : 'Rejouez la couleur de votre partenaire.';
                $hi = B::$HI[$m];
                return self::card($s, B::isTop($hi, B::sb($out, $s)) ? $hi : B::$LO[$m]);
            }
        }
        // 3. Encaisser les cartes maîtresses qui ne risquent pas d'être coupées
        $best = -1; $bestLen = -1;
        for ($s = 0; $s < 4; $s++) {
            if ($s === $tr) continue;
            $m = B::sb($hand, $s);
            if (!$m) continue;
            $hi = B::$HI[$m];
            if (B::isTop($hi, B::sb($out, $s)) && !self::ruffRisk($g, $p, $s, $out)) {
                if (B::$POP[$m] > $bestLen) { $bestLen = B::$POP[$m]; $best = self::card($s, $hi); }
            }
        }
        // Le partenaire a-t-il encore de l'atout ? Si les adversaires n'en ont plus, jouer atout
        // ne ferait que vider celui du partenaire : on garde les atouts pour couper.
        $mateTrump = false;
        if ($tr >= 0) for ($t = 0; $t < 4; $t++) if ($t !== $p && $g->team[$t] === $g->team[$p] && B::sb($g->possible($t, $p, $out), $tr)) $mateTrump = true;
        $onlyTrumps = $tr >= 0 && ($hand & ~(8191 << (13 * $tr))) === 0;
        if ($tr >= 0 && !$oppTrump && ($my = B::sb($hand, $tr)) && B::isTop(B::$HI[$my], B::sb($out, $tr)) && $best < 0 && (!$mateTrump || $onlyTrumps)) {
            $best = self::card($tr, B::$HI[$my]);
        }
        if ($best >= 0) { self::$why = 'Encaissez votre carte maîtresse.'; return $best; }
        // 2 bis. Adversaires sans atout : faire couper le partenaire dans une couleur où il est absent
        if ($tr >= 0 && !$oppTrump && $mateTrump && !$onlyTrumps) {
            for ($t = 0; $t < 4; $t++) {
                if ($t === $p || $g->team[$t] !== $g->team[$p]) continue;
                $ph = $g->possible($t, $p, $out);
                for ($s = 0; $s < 4; $s++) {
                    if ($s === $tr || !($m = B::sb($hand, $s)) || B::sb($ph, $s)) continue;
                    self::$why = 'Les adversaires n\'ont plus d\'atout : faites couper votre partenaire plutôt que de vider ses atouts.';
                    return self::card($s, B::$LO[$m]);
                }
            }
        }
        // 4. En défense, un singleton pour couper ensuite
        if (!$decl && $tr >= 0 && B::sb($hand, $tr)) {
            for ($s = 0; $s < 4; $s++) {
                if ($s === $tr) continue;
                $m = B::sb($hand, $s);
                if (B::$POP[$m] === 1 && !B::isTop(B::$HI[$m], B::sb($out, $s))) { self::$why = 'Entamez votre singleton pour pouvoir couper.'; return self::card($s, B::$HI[$m]); }
            }
        }
        // 5. Choisir la meilleure couleur d'entame
        $bestS = -1; $bestSc = -999; $bestSeq = false;
        for ($s = 0; $s < 4; $s++) {
            $m = B::sb($hand, $s);
            if (!$m) continue;
            $o = B::sb($out, $s);
            $len = B::$POP[$m];
            $sc = $len;
            if ($s === $tr) $sc -= $decl ? 2 : 6;
            if ($s === $tr && !$oppTrump && $mateTrump) $sc -= 8; // ne pas faire tomber les atouts du partenaire
            $hi = B::$HI[$m];
            $seq = $hi >= 9 && B::lowEq($m, $o, $hi) < $hi;
            if ($seq) $sc += 3;
            if (self::ruffRisk($g, $p, $s, $out)) $sc -= 4;
            for ($t = 0; $t < 4; $t++) {
                if ($t === $p || $g->team[$t] !== $g->team[$p] || $tr < 0 || $s === $tr) continue;
                $ph = $g->possible($t, $p, $out);
                if (!B::sb($ph, $s) && B::sb($ph, $tr)) $sc += 4;
            }
            if ($len <= 2 && ($hi === 10 || $hi === 11) && !B::isTop($hi, $o)) $sc -= 3;
            if (!$o) $sc -= 1;
            if (self::$bidAware && $s !== $tr) for ($t = 0; $t < 4; $t++) {
                if ($t === $p || $g->proposed[$t] !== $s) continue;
                $sc += $g->team[$t] === $g->team[$p] ? 3 : -6; // couleur forte du partenaire, ou longue d'un adversaire
            }
            if (self::$conv & 2) for ($t = 0; $t < 4; $t++) {
                if ($t === $p || $g->team[$t] !== $g->team[$p]) continue;
                if (self::$conv & 4 && $g->refused[$t] >> $s & 1) $sc -= 4; // le partenaire n'en veut pas
                elseif ($g->leadSuits[$t] >> $s & 1) $sc += 2; // il l'a déjà jouée
            }
            if ($sc > $bestSc) { $bestSc = $sc; $bestS = $s; $bestSeq = $seq; }
        }
        $m = B::sb($hand, $bestS);
        self::$why = $bestSeq ? 'Entamez la tête de votre séquence.' : 'Entamez petit dans votre longue couleur.';
        return self::card($bestS, $bestSeq ? B::$HI[$m] : B::$LO[$m]);
    }

    static function discard(Sim $g, int $p, int $legal, int $out): int
    {
        if (self::$conv & 4 && !($g->discarded >> $p & 1) && ($c = self::signalDiscard($g, $p, $legal, $out)) >= 0) return $c;
        $tr = $g->trump;
        $haveTr = $tr >= 0 && B::sb($legal, $tr);
        $best = -1; $bestSc = 1e9;
        for ($s = 0; $s < 4; $s++) {
            $m = B::sb($legal, $s);
            if (!$m) continue;
            $lo = B::$LO[$m];
            $o = B::sb($out, $s);
            $sc = $lo;
            if (B::isTop($lo, $o)) $sc += 50;
            if ($s === $tr) $sc += 30;
            $n = B::$POP[$m];
            if ($n === 1 && $haveTr && $s !== $tr) $sc -= 4;
            if ($n === 2 && B::$HI[$m] >= 10 && !B::isTop(B::$HI[$m], $o)) $sc += 6;
            if ($sc < $bestSc) { $bestSc = $sc; $best = self::card($s, $lo); }
        }
        return $best;
    }

    /**
     * Première défausse = appel : une petite carte (2 à 7) de la couleur que l'on veut voir rejouer (on y tient la
     * carte maîtresse, ou le Roi bien gardé) ; à défaut, une grosse carte (8 à Valet) d'une couleur dont on ne veut
     * pas. Retourne -1 si aucune défausse ne transmet un message clair sans rien coûter.
     */
    static function signalDiscard(Sim $g, int $p, int $legal, int $out): int
    {
        $tr = $g->trump;
        // avec de l'atout, se défaire d'un singleton pour couper ensuite passe avant l'appel
        if ($tr >= 0 && B::sb($legal, $tr)) for ($s = 0; $s < 4; $s++) {
            $m = B::sb($legal, $s);
            if ($s !== $tr && B::$POP[$m] === 1 && !B::isTop(B::$LO[$m], B::sb($out, $s))) return -1;
        }
        $best = -1; $bestSc = 0;
        for ($s = 0; $s < 4; $s++) {
            if ($s === $tr) continue;
            $m = B::sb($legal, $s); $n = B::$POP[$m];
            if ($n < 2) continue;
            $lo = B::$LO[$m]; $hi = B::$HI[$m]; $o = B::sb($out, $s);
            if ($lo > 5 || B::isTop($lo, $o)) continue;
            if (B::isTop($hi, $o)) $sc = 10 + $n;                                          // carte maîtresse
            elseif (self::$sigKing && $n >= 3 && B::isTop($hi, $o & ~(1 << B::$HI[$o]))) $sc = 6 + $n;     // Roi (2e carte) gardé
            else continue;
            if ($sc > $bestSc) { $bestSc = $sc; $best = self::card($s, $lo); }
        }
        if ($best >= 0) { self::$why = 'Appel : défaussez une petite carte de la couleur que votre partenaire doit rejouer.'; return $best; }
        if (!self::$sigRefuse) return -1;
        for ($s = 0; $s < 4; $s++) {
            if ($s === $tr) continue;
            $m = B::sb($legal, $s);
            if (!$m) continue;
            $hi = B::$HI[$m];
            if ($hi < 6 || $hi > 9 || B::isTop($hi, B::sb($out, $s))) continue;
            if ($hi > $bestSc) { $bestSc = $hi; $best = self::card($s, $hi); }
        }
        if ($best >= 0) self::$why = 'Défaussez une grosse carte : votre partenaire saura que vous ne voulez pas cette couleur.';
        return $best;
    }

    // ------------------------------------------------------------- misères

    /** Danger d'une carte pour un joueur de misère (plus c'est haut, plus il faut s'en débarrasser). */
    static function danger(int $c, int $hand, int $out): float
    {
        $s = intdiv($c, 13); $r = $c % 13;
        $o = B::sb($out, $s); $m = B::sb($hand, $s);
        $below = B::$POP[$o & ((1 << $r) - 1)];
        $above = B::$POP[$o >> ($r + 1)];
        $myBelow = B::$POP[$m & ((1 << $r) - 1)];
        return $below - 1.2 * $above - 0.8 * $myBelow + $r * 0.15;
    }

    static function misDecl(Sim $g, int $p, int $legal): int
    {
        $out = $g->outFor($p);
        $hand = $g->hands[$p];
        if (!$g->trick) {
            $best = -1; $bestSc = -1e9;
            for ($s = 0; $s < 4; $s++) {
                $m = B::sb($legal, $s);
                if (!$m) continue;
                $lo = B::$LO[$m];
                $o = B::sb($out, $s);
                $below = B::$POP[$o & ((1 << $lo) - 1)];
                $above = B::$POP[$o >> ($lo + 1)];
                $sc = $above === 0 ? -100 : $above - 3 * $below;
                for ($q = 0; $q < 4; $q++) if ($q !== $p && ($g->voids[$q] >> $s & 1)) $sc -= 2;
                if ($sc > $bestSc) { $bestSc = $sc; $best = self::card($s, $lo); }
            }
            self::$why = 'Misère : entamez la carte la plus basse, là où les autres ont des cartes plus fortes.';
            return $best;
        }
        $led = intdiv($g->trick[0][1], 13);
        [$wc] = $g->winning();
        $in = B::sb($legal, $led);
        if ($in) {
            $below = $in & ((1 << ($wc % 13)) - 1);
            if ($below) { self::$why = 'Misère : passez sous la carte gagnante avec la plus forte possible.'; return self::card($led, B::$HI[$below]); }
            if (count($g->trick) === 3) { self::$why = 'Pli perdu de toute façon : débarrassez-vous de votre plus grosse carte.'; return self::card($led, B::$HI[$in]); }
            self::$why = 'Jouez votre plus petite carte en espérant être dépassé.';
            return self::card($led, B::$LO[$in]);
        }
        self::$why = 'Défaussez votre carte la plus dangereuse.';
        return self::mostDangerous($legal, $hand, $out);
    }

    static function mostDangerous(int $legal, int $hand, int $out): int
    {
        $best = -1; $bd = -1e9;
        foreach (B::cards($legal) as $c) { $d = self::danger($c, $hand, $out); if ($d > $bd) { $bd = $d; $best = $c; } }
        return $best;
    }

    static function piccoloTake(Sim $g, int $p, int $legal): int
    {
        $out = $g->outFor($p);
        $name = W::LABEL[$g->code];
        if (!$g->trick) {
            // entamer une carte maîtresse dangereuse pour faire le pli qui manque
            $best = -1; $bd = -1e9;
            for ($s = 0; $s < 4; $s++) {
                $m = B::sb($legal, $s);
                if (!$m) continue;
                $hi = B::$HI[$m];
                if (B::isTop($hi, B::sb($out, $s)) && B::sb($out, $s)) {
                    $d = self::danger(self::card($s, $hi), $g->hands[$p], $out);
                    if ($d > $bd) { $bd = $d; $best = self::card($s, $hi); }
                }
            }
            if ($best >= 0 && $g->done < 9) { self::$why = "$name : faites le pli qui vous manque avec une carte dangereuse."; return $best; }
            return self::misDecl($g, $p, $legal);
        }
        $led = intdiv($g->trick[0][1], 13);
        [$wc] = $g->winning();
        $in = B::sb($legal, $led);
        if ($in) {
            $hi = B::$HI[$in];
            if ($hi > $wc % 13 && (count($g->trick) === 3 || B::isTop($hi, B::sb($out, $led)))) {
                self::$why = "$name : prenez ce pli avec votre plus grosse carte.";
                return self::card($led, $hi);
            }
            return self::misDecl($g, $p, $legal);
        }
        self::$why = 'Défaussez votre carte la plus dangereuse.';
        return self::mostDangerous($legal, $g->hands[$p], $out);
    }

    /** Défense contre misère / piccolo : forcer le déclarant à prendre des plis. */
    static function misDef(Sim $g, int $p, int $legal): int
    {
        $out = $g->outFor($p);
        $force = []; $block = [];
        // piccolo / piccolissimo : empêcher le déclarant d'atteindre son nombre de plis, puis le forcer à le dépasser
        $need = W::misTarget($g->code);
        foreach ($g->decl as $d) {
            if ($g->tricks[$d] < $need) $block[] = $d;
            elseif ($g->tricks[$d] === $need) $force[] = $d;
        }
        $pos = count($g->trick);
        if ($pos === 0) {
            if (!$force && $block) {
                $m = 0; $bs = 0;
                for ($s = 0; $s < 4; $s++) if (B::$POP[B::sb($legal, $s)] > B::$POP[$m]) { $m = B::sb($legal, $s); $bs = $s; }
                self::$why = 'Empêchez le joueur de ' . W::LABEL[$g->code] . ' de faire ses plis.';
                return self::card($bs, B::$HI[$m]);
            }
            $best = -1; $bestSc = -1e9;
            for ($s = 0; $s < 4; $s++) {
                $m = B::sb($legal, $s);
                if (!$m) continue;
                $lo = B::$LO[$m];
                $o = B::sb($out, $s);
                $sc = 0;
                foreach ($force as $t) {
                    if ($g->exposed && in_array($t, $g->exposedSeats, true)) {
                        $th = B::sb($g->hands[$t], $s);
                        if (!$th) { $sc -= 6; continue; }
                        $sc += B::$LO[$th] > $lo ? 8 + B::$LO[$th] - $lo : -2 * B::$POP[$th & ((1 << $lo) - 1)];
                    } else {
                        if ($g->voids[$t] >> $s & 1) { $sc -= 6; continue; }
                        $sc += B::$POP[$o >> ($lo + 1)] * 0.6 - B::$POP[$o & ((1 << $lo) - 1)] * 1.5;
                    }
                }
                $sc -= $lo * 0.2;
                if ($sc > $bestSc) { $bestSc = $sc; $best = self::card($s, $lo); }
            }
            self::$why = 'Contre une misère : entamez petit pour obliger le déclarant à passer au-dessus.';
            return $best;
        }
        $led = intdiv($g->trick[0][1], 13);
        [$wc, $ws] = $g->winning();
        $in = B::sb($legal, $led);
        $targetWinning = in_array($ws, $force, true);
        $targetLater = false; $blockLater = false;
        for ($i = $pos + 1; $i < 4; $i++) {
            $q = ($g->leader + $i) % 4;
            if (in_array($q, $force, true)) $targetLater = true;
            if (in_array($q, $block, true)) $blockLater = true;
        }
        if (in_array($ws, $block, true)) {
            // le joueur de piccolo va faire son pli : le dépasser
            if ($in && ($beat = $in & ~((2 << ($wc % 13)) - 1))) { self::$why = 'Dépassez le joueur de ' . W::LABEL[$g->code] . '.'; return self::card($led, B::$LO[$beat]); }
        }
        if ($in) {
            if ($targetWinning) {
                $below = $in & ((1 << ($wc % 13)) - 1);
                if ($below) { self::$why = 'Laissez le déclarant gagner ce pli : passez dessous.'; return self::card($led, B::$HI[$below]); }
                return self::card($led, B::$HI[$in]);
            }
            if ($targetLater) { self::$why = 'Jouez petit : le déclarant devra passer au-dessus.'; return self::card($led, B::$LO[$in]); }
            if ($blockLater) return self::card($led, B::$HI[$in]);
            self::$why = 'Débarrassez-vous de vos grosses cartes, gardez les petites pour entamer.';
            return self::card($led, B::$HI[$in]);
        }
        // défausse : garder les cartes qui peuvent encore forcer le déclarant
        self::$why = 'Défaussez une carte inutile contre la misère, gardez les petites qui forcent le déclarant.';
        return self::misDefDiscard($g, $p, $legal, $out, $force ?: $block);
    }

    /**
     * Défausse contre une misère : chaque carte vaut par le nombre de cartes du déclarant
     * qu'elle peut obliger à passer au-dessus (bonus si elle est plus basse que toutes ses cartes
     * de la couleur). On jette la moins utile ; à égalité, la plus haute.
     */
    static function misDefDiscard(Sim $g, int $p, int $legal, int $out, array $targets): int
    {
        $best = -1; $bestU = 1e9;
        foreach (B::cards($legal) as $c) {
            $s = intdiv($c, 13); $r = $c % 13;
            $u = 0.0;
            foreach ($targets as $t) {
                if ($g->exposed && in_array($t, $g->exposedSeats, true)) {
                    $th = B::sb($g->hands[$t], $s);
                    if (!$th) continue;                       // déclarant absent : la couleur ne le force pas
                    $u += 2 * B::$POP[$th >> ($r + 1)];
                    if (B::$LO[$th] > $r) $u += 3;           // plus basse que toutes ses cartes
                } else {
                    if ($g->voids[$t] >> $s & 1) continue;
                    $o = B::sb($out, $s);
                    $u += 0.5 * B::$POP[$o >> ($r + 1)] - 0.3 * B::$POP[$o & ((1 << $r) - 1)];
                    if (!($o & ((1 << $r) - 1))) $u += 1.5;   // plus basse carte encore dehors
                }
            }
            $u -= $r * 0.01; // à utilité égale, se débarrasser de la plus haute
            if ($u < $bestU) { $bestU = $u; $best = $c; }
        }
        return $best;
    }
}

/** Interface entre l'état de partie (Engine) et l'IA. */
final class Ai
{
    /** Construit une Sim depuis l'état réel (toutes les mains connues). */
    static function simFromGame(array $g): Sim
    {
        $s = new Sim();
        $c = $g['contract'];
        $s->setContract($c['code'], $c['trump'], $c['declarers']);
        for ($q = 0; $q < 4; $q++) $s->hands[$q] = B::mask($g['hands'][$q]);
        $pl = $g['play'];
        // on rejoue les cartes dans l'ordre pour retrouver les appels de chacun
        $seq = [];
        foreach ($pl['history'] as $t) foreach ($t['cards'] as $i => $card) $seq[] = [($t['leader'] + $i) % 4, $card, $i === 0];
        foreach ($pl['trick'] as $i => $x) $seq[] = [$x['seat'], $x['card'], $i === 0];
        foreach ($seq as [$q, $card, $first]) {
            if ($first) $s->trick = [];
            $s->noteSignal($q, $card);
            $s->played |= 1 << $card; $s->playedBy[$q] |= 1 << $card; $s->trick[] = [$q, $card];
        }
        if (!$pl['trick']) $s->trick = [];
        $s->leader = $pl['trick'] ? $pl['trick'][0]['seat'] : $pl['turn'];
        $s->tricks = $pl['tricks'];
        for ($q = 0; $q < 4; $q++) { $v = 0; for ($k = 0; $k < 4; $k++) if ($pl['voids'][$q][$k]) $v |= 1 << $k; $s->voids[$q] = $v; }
        $s->exposed = $pl['exposed'];
        $s->discard = array_map(function ($d) { return $d === null ? -1 : (int)$d; }, $g['discards']);
        foreach ($pl['history'] as $t) $s->leadSuits[$t['leader']] |= 1 << intdiv($t['cards'][0], 13);
        $s->done = count($pl['history']);
        if (isset($g['auction']['proposed'])) $s->proposed = array_map('intval', $g['auction']['proposed']);
        $s->total = $c['code'] === 'PM' ? 12 : 13;
        return $s;
    }

    /** Longueur minimale d'atout plausible pour un déclarant, d'après l'annonce. */
    static function minTrumps(array $c, int $seat): int
    {
        if ($c['trump'] < 0) return 0;
        $code = $c['code'];
        if ($code[0] === 'E') return $c['declarers'][0] === $seat ? 4 : 1;
        if ($code[0] === 'S') return 4;
        if (strpos($code, 'AB') === 0) return $code === 'AB9' ? 5 : 6;
        if ($code === 'PC' || $code === 'GC') return 6;
        return 0;
    }

    /** Redistribue au hasard les cartes inconnues de $p en respectant absences et annonces. */
    static function determinize(Sim $base, int $p, array $g): Sim
    {
        $out = $base->outFor($p);
        $known = 0;
        if ($base->exposed) foreach ($base->exposedSeats as $e) if ($e !== $p) $known |= $base->hands[$e];
        $pool = B::cards($out & ~$known);
        $need = [0, 0, 0, 0];
        for ($q = 0; $q < 4; $q++) {
            if ($q === $p || ($base->exposed && in_array($q, $base->exposedSeats, true))) continue;
            $need[$q] = B::pop($base->hands[$q]);
        }
        $sinkNeed = count($pool) - array_sum($need);
        $c = $g['contract'];
        $minTr = [0, 0, 0, 0];
        $trPlayed = [0, 0, 0, 0];
        if ($c['trump'] >= 0) {
            foreach ($c['declarers'] as $d) if ($d !== $p) $minTr[$d] = self::minTrumps($c, $d);
            foreach ($g['play']['history'] as $t) foreach ($t['cards'] as $i => $card) if (intdiv($card, 13) === $c['trump']) $trPlayed[($t['leader'] + $i) % 4]++;
            foreach ($g['play']['trick'] as $x) if (intdiv($x['card'], 13) === $c['trump']) $trPlayed[$x['seat']]++;
        }
        $bestHands = null;
        for ($try = 0; $try < 25; $try++) {
            shuffle($pool);
            $hands = [0, 0, 0, 0];
            $rem = $need; $sink = $sinkNeed; $ok = true;
            // les cartes contraintes d'abord (couleurs où certains sont absents)
            usort($pool, function ($a, $b) use ($base) {
                $va = 0; $vb = 0;
                for ($q = 0; $q < 4; $q++) { $va += $base->voids[$q] >> intdiv($a, 13) & 1; $vb += $base->voids[$q] >> intdiv($b, 13) & 1; }
                return $vb <=> $va;
            });
            foreach ($pool as $card) {
                $su = intdiv($card, 13);
                $tot = $sink; $el = [];
                for ($q = 0; $q < 4; $q++) if ($rem[$q] > 0 && !($base->voids[$q] >> $su & 1)) { $el[] = $q; $tot += $rem[$q]; }
                if ($tot <= 0) { $ok = false; break; }
                $r = random_int(1, $tot);
                $dest = -1;
                foreach ($el as $q) { $r -= $rem[$q]; if ($r <= 0) { $dest = $q; break; } }
                if ($dest < 0) { $sink--; continue; }
                $hands[$dest] |= 1 << $card; $rem[$dest]--;
            }
            if (!$ok) continue;
            $bestHands = $hands;
            $plaus = true;
            if ($c['trump'] >= 0) for ($q = 0; $q < 4; $q++) if ($minTr[$q] && B::$POP[B::sb($hands[$q], $c['trump'])] + $trPlayed[$q] < $minTr[$q]) $plaus = false;
            // qui a proposé une couleur (autre que l'atout) en a au moins quatre
            for ($q = 0; $q < 4 && $plaus; $q++) {
                $su = $base->proposed[$q];
                if ($q === $p || $su < 0 || $su === $c['trump'] || $need[$q] === 0) continue;
                if (B::$POP[B::sb($hands[$q] | $base->playedBy[$q], $su)] < 4) $plaus = false;
            }
            if ($plaus) break;
        }
        $s = clone $base;
        if ($bestHands === null) { // repli : ignorer les contraintes
            shuffle($pool); $bestHands = [0, 0, 0, 0]; $i = 0;
            for ($q = 0; $q < 4; $q++) for ($k = 0; $k < $need[$q]; $k++) $bestHands[$q] |= 1 << $pool[$i++];
        }
        for ($q = 0; $q < 4; $q++) {
            if ($q !== $p && $need[$q] > 0) $s->hands[$q] = $bestHands[$q];
            if ($q !== $p) $s->discard[$q] = -1;
        }
        return $s;
    }

    static function rollout(Sim $s): void
    {
        while (!$s->finished()) {
            $q = $s->turn();
            if (!$s->hands[$q]) break;
            $s->play($q, Heur::choose($s, $q));
        }
    }

    static function scoreFor(Sim $s, array $contract, int $p): int
    {
        return W::score($contract, $s->tricks)['deltas'][$p];
    }

    /** Choix d'une carte pour le siège $p. Retourne [carte, explication]. */
    /**
     * Paramètres des enchères (réglés par duels duplicate, voir tools/tune).
     * need* : plis estimés exigés ; *Slope : plis de plus par niveau au-dessus de 8 ; thr* : probabilité de
     * réussite exigée ; *Bonus : préférence pour les contrats à deux ; passEv : valeur de « passer ».
     */
    public static $BP = [
        'propNeed' => 4.0, 'propNeed2' => 3.6, 'propSlope' => 0.9, 'partnerExp' => 2.5, 'propBonus' => 3.0,
        // accNeed : 1,6 au lieu de 1,4 (le plus fort en duel) — pas d'emballage avec un apport trop léger, pour −0,1 point par donne
        'accNeed' => 1.6, 'accSlope' => 0.9, 'propAssumed' => 5.3, 'accBonus' => 2.0, 'pairShift' => -0.3,
        'passEv' => 0.5, 'keepEv' => 1.5, 'waitNeed' => 3.0, 'soloBias' => 0.0,
        'thrPM' => 0.62, 'thrPCSM' => 0.62, 'thrPIC' => 0.62, 'thrGM' => 0.6, 'thrGMT' => 0.8, 'misPen' => 1.0,
        // jeu blanc (option) : valeur de l'annonce, qui fait rejouer une main sans figure en friche
        'blancEv' => 3.0,
        'thrAB' => 0.62, 'thrSlam' => 0.8,
        // règles de l'école de whist belge (1 = appliquée) : piccolo interdit avec deux prises (As-Roi ou deux As),
        // pas de misère ni de piccolo à l'ouverture, plis maîtres visibles = contrat sûr (abondances, chelems)
        'picStrict' => 1, 'noMisOpen' => 1, 'sureFloor' => 1,
        // misère : un As ou un Roi est une carte dangereuse, sauf dans une couleur longue où il est accompagné d'au moins
        // quatre cartes plus basses dont le 2 ; l'écart de la petite misère en supprime une, la grande misère n'en tolère aucune
        'misHonor' => 1,
        // plis sûrs exigés (méthode de l'école belge, voir sureForBid) : pour proposer, et pour emballer (plis d'appoint) ;
        // 0 = pas d'exigence
        'propSure' => 0, 'accSure' => 0,
    ];

    /** Styles d'annonce : audacieuse = réglage par défaut (le plus fort en duel) ; prudente = seuils de l'école belge
     *  (environ 5 plis sûrs pour proposer, 3 plis d'appoint pour emballer). */
    const STYLES = ['audacieuse' => [], 'prudente' => ['propSure' => 4.5, 'accSure' => 2.5]];
    private static $bpBase = null;
    static function useStyle(string $style): void
    {
        if (self::$bpBase === null) self::$bpBase = self::$BP;
        self::$BP = array_merge(self::$bpBase, self::STYLES[$style] ?? []);
    }

    /** Valeur moyenne (en points) de chaque carte lors du dernier calcul Monte-Carlo, ou null. */
    public static $lastVals = null;
    /** Option « réseau de neurones » : dans les emballages, solos et trous, le coup de départ (que les simulations
     *  vérifient) vient du réseau entraîné (lib/nn-carte.bin) plutôt que des règles de jeu. */
    public static $useNet = false;
    /** Confiance accordée au coup du réseau : la simulation ne le remplace que si son avantage dépasse ce multiple du seuil habituel. */
    public static $netTrust = 1.0;
    /** Quand la règle prend le pli avec une carte imbattable, le réseau ne la remplace pas (les simulations le peuvent encore). */
    public static $netTake = true;
    /** Défausse du réseau : jamais un honneur quand une petite carte de la même couleur peut partir à sa place. */
    public static $netHonour = true;
    /** Défense, à l'entame : pas de petit atout proposé par le réseau à la place du coup des règles. */
    public static $netDefTrump = true;
    /** Coup que la règle de jeu aurait choisi lors du dernier appel. */
    public static $lastHeur = -1;

    static function chooseCard(array $g, int $p, string $level = 'expert', ?int $samplesOverride = null, float $budget = 0.8): array
    {
        self::$lastVals = null;
        $legal = Engine::legalCards($g['hands'][$p], $g['play']['trick']);
        if (count($legal) === 1) return [$legal[0], 'Carte obligatoire.'];
        $base = self::simFromGame($g);
        // l'heuristique n'utilise que la main de $p et les informations publiques
        $h = Heur::choose($base, $p);
        $firm = Heur::$firm && Heur::$firmOn;
        $why = Heur::$why;
        if (Heur::$lock && Heur::$firmOn) { self::$lastHeur = $h; return [$h, $why]; }
        $k = $g['contract']['code'];
        if (self::$useNet && !$firm && !(Heur::$take && self::$netTake) && ($k[0] === 'E' || $k[0] === 'S' || W::isTrou($k)) && class_exists('Nn') && Nn::loaded()) {
            $nh = Nn::chooseSim($base, $p);
            // défausse : le réseau choisit la couleur, mais on ne jette pas un honneur (Valet ou plus) quand on a
            // plus petit dans la même couleur — on garde la plus forte des petites cartes, comme le ferait un joueur
            $tk = $base->trick;
            if (self::$netHonour && $tk && $nh % 13 >= 9 && intdiv($nh, 13) !== intdiv($tk[0][1], 13) && intdiv($nh, 13) !== $base->trump) {
                $small = array_filter($g['hands'][$p], function ($c) use ($nh) { return intdiv($c, 13) === intdiv($nh, 13) && $c % 13 < 9; });
                if ($small) $nh = max($small);
            }
            // en défense, à l'entame : le réseau ne remplace pas le coup des règles par un petit atout (les défenseurs
            // n'ont pas à faire tomber les atouts du camp déclarant)
            if (self::$netDefTrump && !$tk && !$base->isDecl[$p] && $base->trump >= 0 && intdiv($nh, 13) === $base->trump && $nh % 13 < 9 && intdiv($h, 13) !== $base->trump) $nh = $h;
            if ($nh !== $h) { $h = $nh; $why = 'Coup proposé par le réseau de neurones.'; }
            $trust = self::$netTrust;
        }
        self::$lastHeur = $h;
        if ($level === 'facile') {
            if (random_int(1, 100) <= 22) return [$legal[array_rand($legal)], ''];
            return [$h, $why];
        }
        if ($level === 'normal') return [$h, $why];
        $n = count($legal);
        // Mêmes tirages pour toutes les cartes : on compare chaque carte au coup heuristique
        // donne par donne (différences appariées), ce qui élimine l'essentiel du bruit.
        $samples = $samplesOverride ?? ($n <= 3 ? 160 : 120);
        $vals = array_fill_keys($legal, []);
        $deadline = microtime(true) + $budget;
        $done = 0;
        for ($i = 0; $i < $samples; $i++) {
            $w = self::determinize($base, $p, $g);
            foreach ($legal as $card) {
                $s = clone $w;
                $s->play($p, $card);
                self::rollout($s);
                $vals[$card][] = self::scoreFor($s, $g['contract'], $p);
            }
            $done++;
            if (microtime(true) > $deadline && $done >= 24) break;
        }
        // La simulation ne contredit la règle de jeu que si l'avantage est net (≥ 1,5 point en moyenne)
        // et significatif (plus de 3 écarts-types) : sinon on garde le coup classique, plus naturel
        // et moins exposé aux défauts des fins de donne simulées.
        $best = $h; $bestGain = 0.0;
        // gain minimal exigé : 1,5 point, ou 5 % de l'écart de points en jeu (misère sur table : ±72)
        $trust = $trust ?? 1.0;
        $minGain = max(1.5, 0.05 * (max($vals[$h]) - min($vals[$h]))) * $trust;
        foreach ($legal as $card) {
            if ($card === $h) continue;
            if ($firm && intdiv($card, 13) !== intdiv($h, 13)) continue; // faire tomber les atouts : seul le choix de l'atout est discuté
            $d = [];
            for ($i = 0; $i < $done; $i++) $d[] = $vals[$card][$i] - $vals[$h][$i];
            $mean = array_sum($d) / $done;
            $var = 0.0;
            foreach ($d as $x) $var += ($x - $mean) ** 2;
            $se = sqrt($var / max(1, $done - 1) / $done);
            if ($mean >= $minGain && $mean > 3.0 * $trust * $se && $mean > $bestGain) { $bestGain = $mean; $best = $card; }
        }
        self::$lastVals = [];
        foreach ($legal as $card) self::$lastVals[$card] = array_sum($vals[$card]) / $done;
        if ($best !== $h) $why = sprintf('Les simulations montrent que cette carte rapporte nettement plus (+%.1f point en moyenne) que le coup classique.', $bestGain);
        return [$best, $why];
    }

    // ================================================================= enchères

    /** Estimation rapide des levées avec l'atout $tr pour un joueur seul (ou proposeur). */
    static function formulaTricks(array $hand, int $tr, bool $partner = false): float
    {
        $by = [[], [], [], []];
        foreach ($hand as $c) $by[intdiv($c, 13)][] = $c % 13;
        $t = 0.0;
        $trLen = $tr >= 0 ? count($by[$tr]) : 0;
        for ($s = 0; $s < 4; $s++) {
            $r = $by[$s]; rsort($r);
            $len = count($r);
            $has = function ($x) use ($r) { return in_array($x, $r, true); };
            if ($s === $tr) {
                $h = ($has(12) ? 1 : 0) + ($has(11) ? ($len >= 2 ? 0.9 : 0.3) : 0) + ($has(10) ? ($len >= 3 ? 0.7 : 0.2) : 0) + ($has(9) ? ($len >= 4 ? 0.45 : 0.1) : 0);
                $t += $h + max(0, $len - 3) * 0.85;
                if ($len >= 4 && !$partner) $t += 0.2;
            } else {
                if ($has(12)) $t += $len >= 7 ? 0.7 : 1.0;
                if ($has(11)) $t += $len >= 2 ? ($has(12) ? 0.85 : 0.55) : 0.15;
                if ($has(10) && $len >= 3) $t += ($has(11) || $has(12)) ? 0.4 : 0.2;
                if ($tr < 0 && $len >= 5) $t += ($len - 4) * (($has(12) || $has(11)) ? 0.8 : 0.4);
                if ($tr >= 0 && $trLen >= 2) {
                    $spare = $trLen - ($partner ? 1 : 3);
                    if ($len === 0) $t += min(1.6, max(0, $spare) * 0.8 + ($partner ? 0.6 : 0));
                    elseif ($len === 1) $t += min(0.8, max(0, $spare) * 0.4 + ($partner ? 0.3 : 0));
                }
            }
        }
        return $t;
    }

    /** Simulations : distribution de levées / taux de réussite pour différents contrats. */
    static function evaluateHand(array $g, int $p): array
    {
        $hand = $g['hands'][$p];
        $hm = B::mask($hand);
        $leader = ($g['dealer'] + 1) % 4;
        $res = ['trick' => [], 'mis' => [], 'f' => [], 'fp' => []];
        for ($tr = -1; $tr < 4; $tr++) {
            $res['f'][$tr] = self::formulaTricks($hand, $tr);
            $res['fp'][$tr] = self::formulaTricks($hand, $tr, true);
        }
        $deadline = microtime(true) + 2.0;
        $rest = B::cards(B::ALL & ~$hm);
        $deal = function () use ($rest, $p, $hm) {
            $r = $rest; shuffle($r);
            $h = [0, 0, 0, 0]; $h[$p] = $hm; $i = 0;
            for ($q = 0; $q < 4; $q++) if ($q !== $p) { for ($k = 0; $k < 13; $k++) $h[$q] |= 1 << $r[$i++]; }
            return $h;
        };
        // contrats à l'atout (seul contre trois)
        for ($tr = -1; $tr < 4; $tr++) {
            $len = $tr >= 0 ? count(array_filter($hand, function ($c) use ($tr) { return intdiv($c, 13) === $tr; })) : 0;
            $dist = array_fill(0, 14, 0);
            if (($tr >= 0 && $len < 5 && $res['f'][$tr] < 5.5) || ($tr < 0 && $res['f'][-1] < 7)) { $res['trick'][$tr] = null; continue; }
            $n = $tr < 0 ? 8 : 12;
            for ($i = 0; $i < $n && microtime(true) < $deadline; $i++) {
                $s = new Sim();
                $s->setContract($tr < 0 ? 'PC' : 'AB9', $tr, [$p]);
                $s->hands = $deal();
                $s->leader = $p;
                self::rollout($s);
                $dist[$s->tricks[$p]]++;
            }
            $res['trick'][$tr] = $dist;
        }
        // misères
        $highs = 0;
        foreach ($hand as $c) if ($c % 13 >= 10) $highs++;
        $codes = ['GM', 'PM', 'PIC', 'GMT'];
        if (Engine::opt($g, 'piccolissimo')) $codes[] = 'PCSM';
        foreach ($codes as $code) {
            if ($highs >= 5 && W::misTarget($code) === 0) { $res['mis'][$code] = 0.0; continue; }
            $ok = 0; $n = 0;
            for ($i = 0; $i < 24 && microtime(true) < $deadline; $i++) {
                $s = new Sim();
                $s->setContract($code, -1, [$p]);
                $s->hands = $deal();
                $s->leader = $leader;
                // défense « lucide » : les défenseurs voient la main du déclarant (estimation prudente)
                $s->exposedSeats = [$p];
                $s->exposed = true;
                if ($code === 'PM') {
                    $s->total = 12;
                    for ($q = 0; $q < 4; $q++) {
                        $out = B::ALL & ~$s->hands[$q];
                        $d = $q === $p ? Heur::mostDangerous($s->hands[$q], $s->hands[$q], $out) : self::highestCard($s->hands[$q]);
                        $s->hands[$q] &= ~(1 << $d); $s->discard[$q] = $d;
                    }
                }
                self::rollout($s);
                $n++;
                if ($s->tricks[$p] === W::misTarget($code)) $ok++;
            }
            $res['mis'][$code] = $n ? $ok / $n : 0.0;
        }
        return $res;
    }

    /**
     * Garde-fous des misères, d'après l'expérience des joueurs :
     * - une couleur dont la plus petite carte est le 5 ou plus est dangereuse : interdite en grande
     *   misère, tolérée en petite misère seulement si c'est un singleton (on l'écarte), et une seule
     *   au piccolo (c'est le pli qu'on fera) ;
     * - une série de trois cartes ou plus dans une couleur sans le 2 est risquée : pénalité.
     * @return array{0:bool,1:float,2:string} [autorisée, pénalité de probabilité, raison]
     */
    static function misereCheck(array $hand, string $code): array
    {
        $by = [[], [], [], []];
        foreach ($hand as $c) $by[intdiv($c, 13)][] = $c % 13;
        $highLow = 0; $highLowSingle = 0; $pen = 0.0; $why = [];
        for ($s = 0; $s < 4; $s++) {
            $r = $by[$s];
            if (!$r) continue;
            sort($r);
            $L = count($r);
            if ($r[0] >= 3) { $highLow++; if ($L === 1) $highLowSingle++; }          // plus petite carte : 5 ou plus
            if ($L >= 3 && $r[0] >= 1) $pen += ($code === 'GMT' ? 0.15 : ($code === 'PIC' || $code === 'PCSM' ? 0.08 : 0.12)) + 0.03 * ($L - 3); // série sans le 2
            elseif ($L >= 2 && $r[0] === 2) $pen += 0.05;                             // couleur qui commence au 4
        }
        $allowed = true;
        if ($code === 'GM' || $code === 'GMT') $allowed = $highLow === 0;
        elseif ($code === 'PM') $allowed = $highLow === 0 || ($highLow === 1 && $highLowSingle === 1);
        elseif ($code === 'PIC') $allowed = $highLow <= 1;
        elseif ($code === 'PCSM') $allowed = $highLow <= 2; // ce sont les deux plis qu'on fera
        $why = $allowed ? '' : 'une couleur sans carte plus basse que le 5';
        if ($allowed && W::misTarget($code) === 0 && self::$BP['misHonor']) {
            $danger = 0;
            $seuil = $code === 'GMT' ? 10 : 11; // jeu étalé : la Dame aussi devient une cible
            for ($s = 0; $s < 4; $s++) foreach ($by[$s] as $x) {
                if ($x < $seuil) continue;
                $plusBasses = count(array_filter($by[$s], function ($y) use ($seuil) { return $y < $seuil; }));
                if (!(in_array(0, $by[$s], true) && $plusBasses >= 4)) $danger++;
            }
            if ($danger > ($code === 'PM' ? 1 : 0)) { $allowed = false; $why = 'des As ou des Rois mal accompagnés, que l\'écart ne peut pas tous supprimer'; }
        }
        if ($allowed && $code === 'PIC' && self::$BP['picStrict']) {
            // le piccolo demande exactement un pli : deux As, ou As-Roi dans une couleur, c'est deux prises probables
            $aces = 0; $ak = false;
            for ($s = 0; $s < 4; $s++) { $has = array_flip($by[$s]); if (isset($has[12])) { $aces++; if (isset($has[11])) $ak = true; } }
            if ($aces >= 2 || $ak) { $allowed = false; $why = 'deux cartes prenantes (deux As ou As-Roi)'; }
        }
        if ($allowed && $code === 'PCSM' && self::$BP['picStrict']) {
            // le piccolissimo demande exactement deux plis : trois As, c'est trois prises probables
            $aces = 0;
            for ($s = 0; $s < 4; $s++) if (in_array(12, $by[$s], true)) $aces++;
            if ($aces >= 3) { $allowed = false; $why = 'trois cartes prenantes (trois As)'; }
        }
        return [$allowed, $pen, $why];
    }

    /**
     * Plis maîtres visibles (méthode de l'école belge) : dans chaque couleur, les honneurs qui se suivent depuis l'As ;
     * à l'atout, toute la longueur si ces honneurs suffisent à faire tomber tous les atouts adverses.
     */
    static function sureTricks(array $hand, int $tr): int
    {
        $by = [[], [], [], []];
        foreach ($hand as $c) $by[intdiv($c, 13)][] = $c % 13;
        $t = 0;
        for ($s = 0; $s < 4; $s++) {
            $r = $by[$s]; rsort($r);
            $top = 0; foreach ($r as $i => $x) { if ($x !== 12 - $i) break; $top++; }
            if ($s === $tr && $top >= 13 - count($r)) $t += count($r);
            else $t += $top;
        }
        return $t;
    }

    /**
     * Assez d'atouts (au moins 4) pour que les plis maîtres visibles tiennent : sans atout ou presque, les adversaires
     * coupent ces plis (mains très groupées, fréquentes après une friche).
     */
    static function trumpControl(array $hand, int $tr): bool
    {
        $n = 0;
        foreach ($hand as $c) if (intdiv($c, 13) === $tr) $n++;
        return $n >= 4;
    }

    /**
     * Plis sûrs pour une annonce à l'atout $tr : plis maîtres visibles (sureTricks), plus la valeur des coupes
     * quand on a assez d'atouts (chicane : 1 pli, singleton : un demi), au plus deux plis de coupes.
     * $appoint : main de l'emballeur, à qui il suffit de deux atouts pour couper.
     */
    static function sureForBid(array $hand, int $tr, bool $appoint = false): float
    {
        $len = [0, 0, 0, 0];
        foreach ($hand as $c) $len[intdiv($c, 13)]++;
        $t = self::sureTricks($hand, $tr);
        $ruff = 0.0;
        if ($len[$tr] >= ($appoint ? 2 : 4)) for ($s = 0; $s < 4; $s++) {
            if ($s === $tr) continue;
            if ($len[$s] === 0) $ruff += 1.0; elseif ($len[$s] === 1) $ruff += 0.5;
        }
        return $t + min(2.0, $ruff);
    }

    static function highestCard(int $m): int
    {
        $best = -1;
        foreach (B::cards($m) as $c) if ($best < 0 || $c % 13 > $best % 13) $best = $c;
        return $best;
    }

    /** Probabilité qu'une paire (formules f + fp) réalise $k plis — calibrée par tools/calibrate.php. */
    static function pairProb(float $f, float $fp, int $k): float
    {
        $mean = 4.6 + 0.55 * ($f + $fp) + self::$BP['pairShift'];
        return 1 / (1 + exp(-1.6 * ($mean - $k + 0.5)));
    }

    static function probAtLeast(?array $dist, float $formula, int $n): float
    {
        $mean = 1 + 0.8 * $formula;
        $pf = 1 / (1 + exp(-1.5 * ($mean - $n + 0.5)));
        if (!$dist || array_sum($dist) === 0) return $pf;
        $tot = array_sum($dist); $ok = 0;
        for ($k = $n; $k <= 13; $k++) $ok += $dist[$k];
        return 0.6 * ($ok / $tot) + 0.4 * $pf;
    }

    /** Choix d'une enchère : [id option, explication]. */
    static function chooseBid(array &$g, int $p, string $level = 'expert'): array
    {
        $opts = Engine::bidOptions($g, $p);
        if (count($opts) === 1) return ['pass', 'Seule possibilité.'];
        $key = 'eval' . $p;
        if (!isset($g['ai'][$key])) $g['ai'][$key] = self::evaluateHand($g, $p);
        $ev = $g['ai'][$key];
        $hand = $g['hands'][$p];
        $len = [0, 0, 0, 0];
        foreach ($hand as $c) $len[intdiv($c, 13)]++;
        $a = $g['auction'];
        $passes = 0; foreach ($a['passed'] as $x) if ($x) $passes++;
        $noise = $level === 'facile' ? (random_int(-10, 10) / 10) : 0.0;
        $risk = $level === 'facile' ? 0.08 : 0.0;
        $P = self::$BP;
        $best = 'pass'; $bestEv = $P['passEv']; $why = 'Votre jeu ne justifie aucune annonce : passez.';
        $partnerExp = $P['partnerExp'];
        foreach ($opts as $o) {
            $id = $o['id']; $pp = explode(':', $id);
            $e = -999.0; $w = '';
            switch ($pp[0]) {
                case 'prop':
                    $su = (int)$pp[1];
                    $k = Engine::minEmb($su, Engine::topValue($a['items']));
                    $mine = $ev['f'][$su] + $noise;
                    $need = $passes >= 2 ? $P['propNeed2'] : $P['propNeed'];
                    $sure = self::sureForBid($hand, $su);
                    if ($len[$su] >= 4 && $mine >= $need + ($k - 8) * $P['propSlope'] && $sure >= $P['propSure'] + ($k - 8)) {
                        $pr = self::pairProb($mine, $partnerExp, $k);
                        $e = $pr * W::embScore($k, $k) + (1 - $pr) * W::embScore($k, $k - 2) + $P['propBonus'];
                        $w = sprintf('Vous valez environ %.1f plis à %s : proposez cette couleur.', $mine, W::SUIT_NAMES[$su]);
                    }
                    break;
                case 'acc':
                    $i = Engine::itemOf($a['items'], (int)$pp[1]);
                    $su = $a['items'][$i]['suit'];
                    $k = max(Engine::minEmb($su, Engine::topValue($a['items'], $i)), W::target($a['items'][$i]['code']));
                    $mine = $ev['fp'][$su] + $noise;
                    $hasTr = false; foreach ($g['hands'][$p] as $c) if (intdiv($c, 13) === $su) $hasTr = true;
                    $sure = self::sureForBid($g['hands'][$p], $su, true);
                    if ($hasTr && $mine >= $P['accNeed'] + ($k - 8) * $P['accSlope'] && $sure >= $P['accSure'] + ($k - 8)) { // jamais d'emballage sans atout
                        $pr = self::pairProb($P['propAssumed'], $mine, $k);
                        $e = $pr * W::embScore($k, $k) + (1 - $pr) * W::embScore($k, $k - 2) + $P['accBonus'];
                        $w = sprintf('Vous apportez environ %.1f plis à la proposition : emballez.', $mine);
                    }
                    break;
                case 'raise':
                    $k = (int)$pp[1];
                    $mine = $ev['fp'][$a['items'][Engine::itemOf($a['items'], $p)]['suit']] + $noise;
                    $pr = self::pairProb($P['propAssumed'], $mine, $k);
                    $e = $pr * W::embScore($k, $k) + (1 - $pr) * W::embScore($k, $k - 2);
                    $w = 'Votre camp peut viser ' . $k . ' plis : montez.';
                    break;
                case 'keep':
                    $e = $P['keepEv']; $w = 'Gardez votre proposition : un partenaire peut encore vous emballer.';
                    break;
                case 'blanc':
                    // une main sans figure ne fait rien à l'atout : on la fait rejouer, sauf si une misère la valorise mieux
                    $e = $P['blancEv']; $w = 'Aucune figure et au plus un as : annoncez le jeu blanc pour rejouer la donne en friche.';
                    break;
                case 'wait':
                    $bestP = max($ev['fp']);
                    if ($bestP >= $P['waitNeed']) { $e = 1.0; $w = 'Bon jeu de soutien : attendez une proposition pour emballer.'; }
                    break;
                case 'solo':
                    $n = (int)$pp[1]; $su = (int)$pp[2];
                    $pr = self::probAtLeast($ev['trick'][$su] ?? null, $ev['f'][$su] + $noise, $n) + $risk + $P['soloBias'];
                    [$win] = W::soloScore($n, $n); [$lose] = W::soloScore($n, $n - 2);
                    $e = $pr * $win + (1 - $pr) * $lose;
                    $w = sprintf('Personne ne vous emballe, mais vous pouvez faire %d plis seul (≈ %d %%).', $n, round($pr * 100));
                    break;
                case 'join':
                case 'sp':
                    $code = $pp[0] === 'join' ? $a['items'][Engine::topIndex($a['items'])]['code'] : $pp[1];
                    $su = isset($pp[2]) ? (int)$pp[2] : -1;
                    if (in_array($code, W::MIS, true)) {
                        // on n'ouvre pas la parole avec une misère : on répond à une couleur annoncée
                        if ($P['noMisOpen'] && $pp[0] === 'sp' && !in_array(true, array_map(function ($x) { return $x >= 0; }, $a['proposed']), true)) break;
                        [$okMis, $pen, $whyNot] = self::misereCheck($hand, $code);
                        $pr = $ev['mis'][$code] + $risk - $P['misPen'] * $pen;
                        $thr = $P['thr' . $code];
                        if ($okMis && $pr >= $thr) {
                            $W = W::MISPTS[$code][0];
                            $e = $W * (2 * $pr - 1);
                            $w = sprintf('Votre main est faite pour la %s (réussite estimée %d %%).', W::LABEL[$code], round(min(1, $pr) * 100));
                        }
                    } else {
                        $n = W::target($code);
                        $pr = self::probAtLeast($ev['trick'][$su] ?? null, $ev['f'][$su] + $noise, $n) + $risk;
                        // plis maîtres visibles en nombre suffisant, avec l'entame : le contrat est imparable
                        // (à condition d'avoir assez d'atouts : sinon les adversaires coupent ces plis « sûrs »)
                        if ($P['sureFloor'] && $su >= 0 && self::sureTricks($hand, $su) >= $n && self::trumpControl($hand, $su)) $pr = max($pr, 0.99);
                        $thr = $n >= 12 ? $P['thrSlam'] : $P['thrAB'];
                        if ($pr >= $thr) {
                            [$win, $lose] = W::FIXED[$code];
                            $e = $pr * $win + (1 - $pr) * $lose;
                            $w = sprintf('%s : vous pouvez faire %d plis seul (≈ %d %%).', W::contractLabel($code, $su), $n, round(min(1, $pr) * 100));
                        }
                    }
                    break;
            }
            if ($e > $bestEv) { $bestEv = $e; $best = $id; $why = $w; }
        }
        return [$best, $why];
    }

    static function chooseDiscard(array $g, int $p): int
    {
        $hm = B::mask($g['hands'][$p]);
        $out = B::ALL & ~$hm;
        if (in_array($p, $g['contract']['declarers'], true)) return Heur::mostDangerous($hm, $hm, $out);
        return self::highestCard($hm);
    }

    /**
     * Bili : les 4 cartes données au donneur (un adversaire probable) — les plus basses, prises de préférence dans les
     * couleurs longues pour garder ses couleurs courtes (coupes) et ses honneurs.
     */
    static function chooseBiliGive(array $g, int $p): array
    {
        $hand = $g['hands'][$p];
        $len = [0, 0, 0, 0];
        foreach ($hand as $c) $len[intdiv($c, 13)]++;
        usort($hand, function ($a, $b) use ($len) {
            return [$a % 13, -$len[intdiv($a, 13)]] <=> [$b % 13, -$len[intdiv($b, 13)]];
        });
        return array_slice($hand, 0, 4);
    }

    static function chooseTrump(array $g, int $p): int
    {
        $best = 0; $bv = -1;
        for ($s = 0; $s < 4; $s++) { $v = self::formulaTricks($g['hands'][$p], $s); if ($v > $bv) { $bv = $v; $best = $s; } }
        return $best;
    }

    /** Fait jouer le siège $p (bot ou joueur absent). Retourne true si une action a été jouée. */
    static function act(array &$g, int $p, string $level): bool
    {
        switch ($g['phase']) {
            case 'bidding':
                if ($g['auction']['turn'] !== $p) return false;
                [$id] = self::chooseBid($g, $p, $level);
                return Engine::applyBid($g, $p, $id) || Engine::applyBid($g, $p, 'pass');
            case 'discard':
                if ($g['discards'][$p] !== null) return false;
                return Engine::applyDiscard($g, $p, self::chooseDiscard($g, $p));
            case 'bili':
                if ($p === $g['dealer'] || $g['bili']['gives'][$p] !== null) return false;
                return Engine::applyBiliGive($g, $p, self::chooseBiliGive($g, $p));
            case 'trump':
                if ($g['contract']['leader'] !== $p) return false;
                return Engine::applyTrump($g, $p, self::chooseTrump($g, $p));
            case 'playing':
                if ($g['play']['turn'] !== $p) return false;
                [$card] = self::chooseCard($g, $p, $level);
                return Engine::applyPlay($g, $p, $card);
        }
        return false;
    }

    /** Conseil pour un joueur humain. */
    static function hint(array $g, int $p): ?array
    {
        switch ($g['phase']) {
            case 'bidding':
                if ($g['auction']['turn'] !== $p) return null;
                [$id, $why] = self::chooseBid($g, $p, 'expert');
                return ['type' => 'bid', 'id' => $id, 'why' => $why];
            case 'discard':
                $c = self::chooseDiscard($g, $p);
                return ['type' => 'card', 'card' => $c, 'why' => in_array($p, $g['contract']['declarers'], true) ? 'Écartez votre carte la plus dangereuse.' : 'Écartez une grosse carte : gardez les petites pour forcer le déclarant.'];
            case 'bili':
                if ($p === $g['dealer']) return null;
                return ['type' => 'bili', 'cards' => self::chooseBiliGive($g, $p), 'why' => 'Donnez vos plus petites cartes, prises dans vos couleurs longues : gardez vos honneurs et vos couleurs courtes.'];
            case 'trump':
                $s = self::chooseTrump($g, $p);
                return ['type' => 'trump', 'suit' => $s, 'why' => 'Choisissez votre couleur la plus longue et la plus forte.'];
            case 'playing':
                if ($g['play']['turn'] !== $p) return null;
                [$c, $why] = self::chooseCard($g, $p, 'expert');
                return ['type' => 'card', 'card' => $c, 'why' => $why ?: 'Cette carte est la plus prometteuse.'];
        }
        return null;
    }
}
