"""Réglage automatique des paramètres d'enchères par duels duplicate (recherche paramètre par paramètre).

Pour chaque paramètre, on essaie un cran au-dessus puis un cran en dessous de la valeur courante ;
on ne garde le changement que s'il gagne nettement (plus de 2 intervalles de confiance et au moins 0,03 pt/donne).
Usage : python tools/tune/tune.py [--deals 24000] [--passes 1] [--start réglage.json]
Le meilleur réglage trouvé est écrit dans tools/tune/best.json au fil de l'eau ; le journal dans tools/tune/tune.log.
"""
import argparse
import json
import os
import re
import subprocess
import sys
import time

ap = argparse.ArgumentParser()
ap.add_argument('--deals', type=int, default=24000)
ap.add_argument('--passes', type=int, default=1)
ap.add_argument('--start', default=None)
args = ap.parse_args()

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(os.path.dirname(here))
py = sys.executable
STEPS = [  # paramètre, cran
    ('propNeed', 0.4), ('propNeed2', 0.4), ('accNeed', 0.4), ('propAssumed', 0.5), ('pairShift', 0.3),
    ('partnerExp', 0.5), ('propBonus', 2.0), ('accBonus', 2.0), ('passEv', 1.0), ('propSlope', 0.2), ('accSlope', 0.2),
    ('thrPM', 0.05), ('thrGM', 0.05), ('thrPIC', 0.05), ('thrGMT', 0.05), ('misPen', 0.5),
    ('thrAB', 0.05), ('thrSlam', 0.05), ('soloBias', 0.05), ('keepEv', 1.0), ('waitNeed', 0.5),
]
cur = json.load(open(args.start)) if args.start else {}
log = open(os.path.join(here, 'tune.log'), 'a', encoding='utf-8')


def say(msg):
    line = time.strftime('%H:%M:%S ') + msg
    print(line, flush=True)
    log.write(line + '\n')
    log.flush()


def duel(a, b):
    out = subprocess.run([py, os.path.join(here, 'bid-par.py'), json.dumps(a), json.dumps(b), str(args.deals), '--quiet'],
                         capture_output=True, text=True, cwd=root).stdout
    m = re.search(r'A − B : ([+-][\d.]+) point par donne \(± ([\d.]+)\)', out)
    return float(m.group(1)), float(m.group(2))


php_defaults = json.loads(subprocess.run(['php', '-r', 'require "public/lib/Ai.php"; echo json_encode(Ai::$BP);'],
                                         capture_output=True, text=True, cwd=root).stdout)
say(f'départ : {json.dumps(cur)} — {args.deals} donnes par essai')
total = 0.0
for ps in range(args.passes):
    for name, step in STEPS:
        base = cur.get(name, php_defaults[name])
        for sign in (+1, -1):
            trial = dict(cur)
            trial[name] = round(base + sign * step, 4)
            gain, ci = duel(trial, cur)
            ok = gain > 2 * ci and gain >= 0.03
            say(f'{name} {base} → {trial[name]} : {gain:+.3f} ± {ci:.3f} {"ADOPTÉ" if ok else ""}')
            if ok:
                cur = trial
                total += gain
                json.dump(cur, open(os.path.join(here, 'best.json'), 'w'), indent=1)
                break
say(f'fin : gain cumulé estimé {total:+.3f} pt/donne, réglage {json.dumps(cur)}')
