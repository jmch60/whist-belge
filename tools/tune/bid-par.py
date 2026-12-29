"""Duel duplicate d'enchères en parallèle (voir bid-duel.php).

Usage : python tools/tune/bid-par.py '<réglage A JSON>' '<réglage B JSON>' <donnes> [--proc 36] [--jeu normal] [--filtre]
Affiche l'écart moyen A − B en points par donne (± intervalle à 95 %) et les contrats annoncés par chacun.
"""
import argparse
import json
import math
import os
import subprocess
from concurrent.futures import ThreadPoolExecutor

ap = argparse.ArgumentParser()
ap.add_argument('a')
ap.add_argument('b')
ap.add_argument('deals', type=int)
ap.add_argument('--proc', type=int, default=36)
ap.add_argument('--jeu', default='normal')
ap.add_argument('--quiet', action='store_true')
ap.add_argument('--filtre', action='store_true', help='ne joue la carte que si les enchères diffèrent')
args = ap.parse_args()

root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
per = math.ceil(args.deals / args.proc)


def run(_):
    out = subprocess.run(['php', os.path.join(root, 'tools', 'tune', 'bid-duel.php'), str(per), args.a, args.b, args.jeu] + (['filtre'] if args.filtre else []),
                         capture_output=True, text=True, cwd=root)
    return json.loads(out.stdout.strip().splitlines()[-1])


def duel():
    with ThreadPoolExecutor(args.proc) as ex:
        res = list(ex.map(run, range(args.proc)))
    n = sum(r['n'] for r in res)
    s = sum(r['sum'] for r in res)
    sq = sum(r['sq'] for r in res)
    mean = s / n
    ci = 1.96 * math.sqrt(max(0.0, sq / n - mean * mean)) / math.sqrt(n)
    return res, n, mean, ci, sum(r['diff'] for r in res)


res, n, mean, ci, diff = duel()
if not args.quiet:
    for side in 'AB':
        agg = {}
        for r in res:
            for k, (c, p) in (r['stats'].get(side) or {}).items():
                a = agg.setdefault(k, [0, 0])
                a[0] += c
                a[1] += p
        print(f'  réglage {side} : ' + ', '.join(f'{k} {c} ({p / c:+.1f})' for k, (c, p) in sorted(agg.items(), key=lambda x: -x[1][0])))
print(f'A − B : {mean:+.3f} point par donne (± {ci:.3f}) sur {n} donnes, contrat différent dans {diff / n:.1%} des cas')
