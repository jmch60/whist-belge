"""Entraîne le réseau du jeu de la carte à partir des positions générées par gen-data.php.

Le réseau prédit, pour chaque carte, sa valeur relative (en points, centrée sur la moyenne des cartes
jouables) calculée par le Monte-Carlo de l'IA actuelle. Il joue ensuite la carte de plus grande valeur.

Usage : python tools/nn/train.py <données.jsonl> [<autres.jsonl> ...] --out public/lib/nn-carte.bin
"""
import argparse
import json
import struct
import time

import numpy as np
import torch
import torch.nn as nn

DIM, NOUT = 737, 52  # 673 jusqu'à la version 3 du réseau
ap = argparse.ArgumentParser()
ap.add_argument('files', nargs='+')
ap.add_argument('--out', default='public/lib/nn-carte.bin')
ap.add_argument('--hidden', type=int, default=256)
ap.add_argument('--epochs', type=int, default=30)
ap.add_argument('--scale', type=float, default=10.0)  # points → unités du réseau
ap.add_argument('--ce', type=float, default=0.0)      # poids de la perte « meilleur coup » (entropie croisée)
ap.add_argument('--dropout', type=float, default=0.0)
ap.add_argument('--dim', type=int, default=DIM, help='673 : format de la version 3 (sans enchères ni appels)')
args = ap.parse_args()
DIM = args.dim

# ------------------------------------------------------------------ données
# lecture en flux, directement dans les tableaux (entrées en demi-précision : des millions de positions tiennent en mémoire)
N = 0
for fn in args.files:
    with open(fn, encoding='utf-8') as f:
        N += sum(1 for l in f if l.strip())
X = np.zeros((N, DIM), dtype=np.float16)
V = np.zeros((N, NOUT), dtype=np.float32)
M = np.zeros((N, NOUT), dtype=np.float32)
H = np.zeros(N, dtype=np.int64)
i = 0
for fn in args.files:
    with open(fn, encoding='utf-8') as f:
        for l in f:
            if not l.strip():
                continue
            r = json.loads(l)
            X[i, [a for a in r['a'] if a < DIM]] = 1.0
            for j, v in r['d']:
                if j < DIM: X[i, j] = v
            for c, v in r['v']:
                V[i, c] = v / args.scale
                M[i, c] = 1.0
            H[i] = r['h']
            i += 1
print(f'{N} positions')

dev = 'cuda' if torch.cuda.is_available() else 'cpu'
X, V, M, H = map(lambda a: torch.from_numpy(a).to(dev), (X, V, M, H))
perm = torch.randperm(N, device=dev)
nval = max(1000, N // 10)
iv, it = perm[:nval], perm[nval:]


def centered(t, m):
    mean = (t * m).sum(1, keepdim=True) / m.sum(1, keepdim=True)
    return (t - mean) * m


model = nn.Sequential(nn.Linear(DIM, args.hidden), nn.ReLU(), nn.Dropout(args.dropout),
                      nn.Linear(args.hidden, args.hidden), nn.ReLU(), nn.Dropout(args.dropout),
                      nn.Linear(args.hidden, NOUT)).to(dev)
BEST = torch.where(M > 0, V, torch.full_like(V, -1e9)).argmax(1)
opt = torch.optim.AdamW(model.parameters(), lr=1e-3, weight_decay=1e-4)
sched = torch.optim.lr_scheduler.CosineAnnealingLR(opt, args.epochs)


def evaluate(idx):
    """Erreur, accord avec le meilleur coup Monte-Carlo, et « regret » moyen en points."""
    model.eval()
    with torch.no_grad():
        q = torch.cat([model(X[idx[k:k + 65536]].float()) for k in range(0, len(idx), 65536)])
        m, v = M[idx], V[idx]
        loss = ((centered(q, m) - centered(v, m)) ** 2).sum() / m.sum()
        neg = torch.full_like(q, -1e9)
        pick = torch.where(m > 0, q, neg).argmax(1)
        best = torch.where(m > 0, v, neg).argmax(1)
        vmax = v.gather(1, best[:, None])[:, 0]
        regret = (vmax - v.gather(1, pick[:, None])[:, 0]).mean() * args.scale
        hregret = (vmax - v.gather(1, H[idx][:, None])[:, 0]).mean() * args.scale
        return loss.item(), (pick == best).float().mean().item(), regret.item(), hregret.item()


bs = 2048
t0 = time.time()
best_reg, best_state = 1e9, None
for ep in range(args.epochs):
    model.train()
    sh = it[torch.randperm(len(it), device=dev)]
    for k in range(0, len(sh), bs):
        b = sh[k:k + bs]
        q = model(X[b].float())
        loss = ((centered(q, M[b]) - centered(V[b], M[b])) ** 2).sum() / M[b].sum()
        if args.ce > 0:
            logits = torch.where(M[b] > 0, q * 4, torch.full_like(q, -1e9))
            loss = loss + args.ce * nn.functional.cross_entropy(logits, BEST[b])
        opt.zero_grad()
        loss.backward()
        opt.step()
    sched.step()
    if ep % 5 == 4 or ep == args.epochs - 1:
        l, acc, reg, hreg = evaluate(iv)
        print(f'époque {ep + 1:3d}  erreur {l:.4f}  accord {acc:.1%}  regret réseau {reg:.3f} pt  '
              f'(règles de jeu : {hreg:.3f} pt)  {time.time() - t0:.0f} s', flush=True)
        if reg < best_reg:  # on garde la meilleure époque sur les positions de contrôle
            best_reg, best_state = reg, {k: t.clone() for k, t in model.state_dict().items()}
model.load_state_dict(best_state)
print(f'meilleure époque : regret {best_reg:.3f} pt')

# ------------------------------------------------------------------ export pour PHP
layers = [m for m in model if isinstance(m, nn.Linear)]
with open(args.out, 'wb') as f:
    f.write(struct.pack('<I', len(layers)))
    for lin in layers:
        w = lin.weight.detach().cpu().numpy().T.astype('<f4')  # [entrée][sortie]
        b = lin.bias.detach().cpu().numpy().astype('<f4')
        f.write(struct.pack('<II', w.shape[0], w.shape[1]))
        f.write(w.tobytes())
        f.write(b.tobytes())
print('poids écrits dans', args.out)
