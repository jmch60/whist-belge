<?php
/**
 * Réseau de neurones pour le jeu de la carte.
 *
 * - Nn::encode() décrit une position du point de vue d'un joueur (uniquement ce qu'il sait) ;
 *   le même encodage sert à l'entraînement (tools/nn) et au jeu.
 * - Nn::choose() choisit une carte avec le réseau entraîné (lib/nn-carte.bin), sans simulation.
 *
 * Les couleurs sont « canonisées » : l'atout devient la couleur 0, les autres suivent dans l'ordre,
 * ce qui permet au réseau d'apprendre une seule fois ce qui vaut pour les quatre atouts.
 */

require_once __DIR__ . '/Ai.php';

final class Nn
{
    // 0-672 : position brute (versions 3 et suivantes) ; 673-855 : repères de joueur déduits de la position (version 5) ;
    // 856-1167 : qui peut encore détenir chaque carte (version 6) ; 1168-1231 : enchères et appels.
    // Un réseau ne lit que ses premières entrées : un réseau plus ancien ignore simplement le reste.
    /** Version du réseau livré dans lib/nn-carte.bin (affichée dans l'interface). v8 : appris avec les garde-fous de l'IA. */
    const VERSION = 'v8';
    const DIM = 1232;
    const BASE = 673, DERIVED = 856, HOLDERS = 1168;
    const KINDS = ['E' => 0, 'S' => 1, 'TROU' => 2, 'TROUR' => 2, 'AB' => 3, 'SLAM' => 4, 'PM' => 5, 'PIC' => 6, 'PCSM' => 6, 'GM' => 7, 'GMT' => 8];

    /** @var array|null couches [[in, out, poids (in×out), biais]] */
    private static $layers = null;

    static function kind(string $code): int
    {
        if (isset(self::KINDS[$code])) return self::KINDS[$code];
        if ($code[0] === 'E') return 0;
        if ($code[0] === 'S') return 1;
        if (strpos($code, 'AB') === 0) return 3;
        return 4; // PC, GC
    }

    /** Permutation des couleurs : couleur réelle → couleur canonique (atout en 0). */
    static function suitMap(int $trump): array
    {
        if ($trump < 0) return [0, 1, 2, 3];
        $m = [];
        $k = 1;
        for ($s = 0; $s < 4; $s++) $m[$s] = $s === $trump ? 0 : $k++;
        return $m;
    }

    /** Masque de cartes réelles → liste d'indices canoniques. */
    private static function canon(int $mask, array $map): array
    {
        $r = [];
        for ($s = 0; $s < 4; $s++) {
            $x = ($mask >> (13 * $s)) & 8191;
            while ($x) { $r[] = $map[$s] * 13 + B::$LO[$x]; $x &= $x - 1; }
        }
        return $r;
    }

    /**
     * Encode la position pour le joueur $p : tableau creux [indice => valeur].
     * Positions relatives : 0 = soi, 1 = gauche, 2 = en face, 3 = droite.
     */
    static function encode(Sim $g, int $p): array
    {
        $map = self::suitMap($g->trump);
        $f = [];
        foreach (self::canon($g->hands[$p], $map) as $c) $f[$c] = 1.0;                        // 0 : sa main
        for ($r = 0; $r < 4; $r++) {
            $q = ($p + $r) % 4;
            foreach (self::canon($g->playedBy[$q], $map) as $c) $f[52 + 52 * $r + $c] = 1.0;   // 52 : cartes jouées
            if ($r > 0 && $g->exposed && in_array($q, $g->exposedSeats, true))
                foreach (self::canon($g->hands[$q], $map) as $c) $f[468 + 52 * ($r - 1) + $c] = 1.0; // 468 : main étalée
            for ($s = 0; $s < 4; $s++) if ($g->voids[$q] >> $s & 1) $f[624 + 4 * $r + $map[$s]] = 1.0; // 624 : absences
            if ($g->isDecl[$q]) $f[650 + $r] = 1.0;                                                // 650 : déclarants
            if ($g->team[$q] === $g->team[$p]) $f[654 + $r] = 1.0;                                 // 654 : même camp
            if ($g->tricks[$q]) $f[658 + $r] = $g->tricks[$q] / 13;                                // 658 : plis gagnés
        }
        foreach ($g->trick as [$q, $c]) {                                                          // 260 : pli en cours
            $r = ($q - $p + 4) % 4;
            $f[260 + 52 * $r + $map[intdiv($c, 13)] * 13 + $c % 13] = 1.0;
        }
        $f[640 + self::kind($g->code)] = 1.0;                                                      // 640 : contrat
        if ($g->trump >= 0) $f[649] = 1.0;
        $f[662] = W::target($g->code) / 13;
        $f[663] = $g->done / 13;
        $mine = 0;
        for ($q = 0; $q < 4; $q++) if ($g->team[$q] === $g->team[$p]) $mine += $g->tricks[$q];
        $f[664] = $mine / 13;
        $f[665 + count($g->trick)] = 1.0;                                                          // 665 : place dans le pli
        if ($g->trick) $f[669 + $map[intdiv($g->trick[0][1], 13)]] = 1.0;                          // 669 : couleur demandée
        for ($r = 0; $r < 4; $r++) {                                                               // depuis la version 4 :
            $q = ($p + $r) % 4;
            if ($g->proposed[$q] >= 0) $f[1168 + 4 * $r + $map[$g->proposed[$q]]] = 1.0;             // 1168 : couleur proposée aux enchères
            for ($s = 0; $s < 4; $s++) {
                if ($g->asked[$q] >> $s & 1) $f[1184 + 4 * $r + $map[$s]] = 1.0;                     // 1184 : appel par l'entame
                if ($g->askedD[$q] >> $s & 1) $f[1200 + 4 * $r + $map[$s]] = 1.0;                    // 1200 : appel par la défausse
                if ($g->refused[$q] >> $s & 1) $f[1216 + 4 * $r + $map[$s]] = 1.0;                   // 1216 : refus par la défausse
            }
        }
        return $f + self::derive($f);
    }

    /**
     * Repères de joueur déduits de la seule position brute (entrées 0-672), pour que le réseau n'ait pas à les
     * redécouvrir : cartes maîtresses, cartes encore dehors, qui peut couper, qui mène le pli, plis à faire.
     * Sert aussi à convertir les anciennes données (tools/nn/derive-data.php).
     */
    static function derive(array $f): array
    {
        $H = 0; $P = 0; $X = 0; $T = []; $V = [0, 0, 0, 0]; $led = -1;
        foreach ($f as $i => $v) {
            if ($i < 52) $H |= 1 << $i;
            elseif ($i < 260) $P |= 1 << (($i - 52) % 52);
            elseif ($i < 468) $T[intdiv($i - 260, 52)] = ($i - 260) % 52;
            elseif ($i < 624) $X |= 1 << (($i - 468) % 52);
            elseif ($i < 640) $V[intdiv($i - 624, 4)] |= 1 << (($i - 624) % 4);
            elseif ($i >= 669 && $i < 673) $led = $i - 669;
        }
        $trumpOn = isset($f[649]);
        $O = B::ALL & ~$H & ~$P; // cartes ni dans ma main ni jouées (main étalée comprise)
        $d = [];
        for ($s = 0; $s < 4; $s++) {
            $o = B::sb($O, $s); $h = B::sb($H, $s);
            if ($o) $d[725 + $s] = B::$POP[$o] / 13;                                               // 725 : cartes encore dehors
            if ($h) $d[729 + $s] = B::$POP[$h] / 13;                                               // 729 : longueur de ma couleur
            $x = $h;
            while ($x) {
                $r = B::$LO[$x]; $x &= $x - 1;
                $above = B::$POP[$o >> ($r + 1)];
                if ($above === 0) $d[673 + 13 * $s + $r] = 1.0;                                    // 673 : carte maîtresse
                else $d[745 + 13 * $s + $r] = $above / 13;                                         // 745 : cartes plus fortes dehors
            }
        }
        if ($trumpOn && B::sb($O, 0)) for ($r = 1; $r < 4; $r++) {                                // 733 : peut couper la couleur
            if ($V[$r] & 1) continue;
            for ($s = 1; $s < 4; $s++) if ($V[$r] >> $s & 1) $d[733 + 4 * ($r - 1) + $s] = 1.0;
        }
        if ($T) {                                                                                  // 797 : qui mène le pli
            $bw = -1; $bc = -1;
            foreach ($T as $r => $c) {
                $cs = intdiv($c, 13);
                if ($bc < 0) $better = true;
                else {
                    $bs = intdiv($bc, 13);
                    if ($trumpOn && $cs === 0) $better = $bs !== 0 || $c > $bc;
                    elseif ($cs === $led && !($trumpOn && $bs === 0)) $better = $bs !== $led || $c > $bc;
                    else $better = false;
                }
                if ($better) { $bc = $c; $bw = $r; }
            }
            $d[797 + $bw] = 1.0;
            if (isset($f[654 + $bw])) $d[801] = 1.0;                                               // 801 : mon camp mène
            $bs = intdiv($bc, 13);
            $x = $H;
            while ($x) {                                                                           // 802 : carte qui prendrait la main
                $c = self::lowBit($x); $x &= $x - 1;
                $cs = intdiv($c, 13);
                if (($cs === $bs && $c > $bc) || ($trumpOn && $cs === 0 && $bs !== 0)) $d[802 + $c] = 1.0;
            }
        }
        // 856 : tel joueur peut encore détenir telle carte (absences et mains étalées) ; 1012 : il est le seul à pouvoir
        $Xr = [0, 0, 0, 0];
        foreach ($f as $i => $v) if ($i >= 468 && $i < 624) $Xr[1 + intdiv($i - 468, 52)] |= 1 << (($i - 468) % 52);
        $U = $O & ~$X; // cartes dont on ignore le détenteur
        for ($c = 0; $c < 52; $c++) {
            if (!($O >> $c & 1)) continue;
            $s = intdiv($c, 13); $who = [];
            for ($r = 1; $r < 4; $r++) {
                if ($Xr[$r] >> $c & 1) $who[] = $r;                                   // carte visible dans sa main étalée
                elseif (($U >> $c & 1) && !($V[$r] >> $s & 1) && !$Xr[$r]) $who[] = $r; // main cachée, pas absent de la couleur
            }
            foreach ($who as $r) $d[856 + 52 * ($r - 1) + $c] = 1.0;
            if (count($who) === 1 && !isset($f[645])) $d[1012 + 52 * ($who[0] - 1) + $c] = 1.0; // pas en petite misère : la carte peut être écartée
        }
        $target = round(($f[662] ?? 0) * 13); $mine = round(($f[664] ?? 0) * 13); $done = round(($f[663] ?? 0) * 13);
        if ($target > 0) {
            if ($target > $mine) $d[854] = ($target - $mine) / 13;                                  // 854 : plis qu'il nous faut encore
            $opp = 14 - $target - ($done - $mine);
            if ($opp > 0) $d[855] = $opp / 13;                                                     // 855 : plis qu'il faut aux adversaires
        }
        return $d;
    }

    private static function lowBit(int $x): int
    {
        for ($s = 0; $s < 4; $s++) { $m = ($x >> (13 * $s)) & 8191; if ($m) return 13 * $s + B::$LO[$m]; }
        return -1;
    }

    /** Carte réelle → indice canonique, et inversement. */
    static function toCanon(int $c, array $map): int { return $map[intdiv($c, 13)] * 13 + $c % 13; }

    static function loaded(): bool { return self::load(); }

    private static function load(): bool
    {
        if (self::$layers !== null) return (bool)self::$layers;
        $file = getenv('NN_FILE') ?: __DIR__ . '/nn-carte.bin';
        if (!is_file($file)) { self::$layers = []; return false; }
        $raw = file_get_contents($file);
        $n = unpack('V', $raw, 0)[1];
        $pos = 4;
        self::$layers = [];
        for ($i = 0; $i < $n; $i++) {
            $hdr = unpack('Vin/Vout', substr($raw, $pos, 8));
            $in = $hdr['in']; $out = $hdr['out'];
            $pos += 8;
            $w = array_values(unpack('g' . ($in * $out), substr($raw, $pos, 4 * $in * $out)));
            $pos += 4 * $in * $out;
            $b = array_values(unpack('g' . $out, substr($raw, $pos, 4 * $out)));
            $pos += 4 * $out;
            self::$layers[] = [$in, $out, $w, $b];
        }
        return true;
    }

    /** Sorties du réseau (52 valeurs canoniques) pour une entrée creuse. */
    static function forward(array $x): array
    {
        self::load();
        $L = self::$layers;
        // première couche : somme des lignes des entrées actives (entrée creuse)
        [$in, $out, $w, $b] = $L[0];
        $h = $b;
        foreach ($x as $i => $v) {
            if ($i >= $in) continue; // entrée inconnue d'un réseau plus ancien
            $o = $i * $out;
            for ($j = 0; $j < $out; $j++) $h[$j] += $v * $w[$o + $j];
        }
        for ($k = 1, $n = count($L); $k < $n; $k++) {
            foreach ($h as $j => $v) if ($v < 0) $h[$j] = 0.0; // ReLU
            [$in, $out, $w, $b] = $L[$k];
            $y = $b;
            for ($i = 0; $i < $in; $i++) {
                $v = $h[$i];
                if ($v == 0.0) continue;
                $o = $i * $out;
                for ($j = 0; $j < $out; $j++) $y[$j] += $v * $w[$o + $j];
            }
            $h = $y;
        }
        return $h;
    }

    /** Choix d'une carte par le réseau seul. */
    static function chooseSim(Sim $g, int $p): int
    {
        $legal = B::cards($g->legal($p));
        if (count($legal) === 1 || !self::load() || !self::$layers) return count($legal) === 1 ? $legal[0] : Heur::choose($g, $p);
        $q = self::forward(self::encode($g, $p));
        $map = self::suitMap($g->trump);
        $best = $legal[0]; $bv = -INF;
        foreach ($legal as $c) { $v = $q[self::toCanon($c, $map)]; if ($v > $bv) { $bv = $v; $best = $c; } }
        return $best;
    }
}
