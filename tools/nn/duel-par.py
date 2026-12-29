"""Lance un duel duplicate sur plusieurs processus PHP et agrège le résultat.

Usage : python tools/nn/duel-par.py <jeuA> <jeuB> <donnes au total> [--proc 36] [--nn fichier.bin]
Affiche l'écart moyen A − B en points par donne, avec un intervalle de confiance à 95 %.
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
ap.add_argument('--nn', default=None)
args = ap.parse_args()

root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
env = dict(os.environ)
if args.nn:
    env['NN_FILE'] = os.path.abspath(args.nn)
per = math.ceil(args.deals / args.proc)
# compilateur JIT de PHP : simulations environ trois fois plus rapides, décisions identiques
JIT = ['-d', 'zend_extension=opcache', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=function', '-d', 'opcache.jit_buffer_size=256M']


def run(_):
    out = subprocess.run(['php', *JIT, os.path.join(root, 'tools', 'nn', 'duel.php'), str(per), args.a, args.b],
                         capture_output=True, text=True, env=env, cwd=root)
    return json.loads(out.stdout.strip().splitlines()[-1])


with ThreadPoolExecutor(args.proc) as ex:
    res = list(ex.map(run, range(args.proc)))
n = sum(r['n'] for r in res)
s = sum(r['sum'] for r in res)
sq = sum(r['sq'] for r in res)
mean = s / n
sd = math.sqrt(max(0.0, sq / n - mean * mean))
ci = 1.96 * sd / math.sqrt(n)
kinds = {}
for r in res:
    for k, (v, c) in (r.get('k') or {}).items():
        kinds.setdefault(k, [0.0, 0])
        kinds[k][0] += v
        kinds[k][1] += c
for k, (v, c) in sorted(kinds.items(), key=lambda x: -x[1][1]):
    print(f'  {k:10s} {c:5d} donnes  {v / c:+.2f} pt/donne  (contribution {v / n:+.2f})')
print(f'{args.a} contre {args.b} : {mean:+.2f} point par donne (± {ci:.2f}, {n} donnes en duplicate, '
      f'{max(r["s"] for r in res):.0f} s)')
