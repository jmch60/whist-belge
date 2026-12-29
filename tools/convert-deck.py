"""Convertit un jeu de cartes SVG (fichiers « 2 of clubs.svg », « queen of hearts.svg »…)
au format du jeu : nommage S2…H14, marge blanche avec liseré gris, proportions 1 : 1,4462
(identiques au jeu classique) et tracés allégés (coordonnées arrondies au centième).

Usage : python tools/convert-deck.py <dossier source> <dossier destination>
"""
import os
import re
import sys

src, dst = sys.argv[1], sys.argv[2]
os.makedirs(dst, exist_ok=True)

SUITS = {'spades': 'S', 'clubs': 'C', 'diamonds': 'D', 'hearts': 'H'}
RANKS = {str(n): n for n in range(2, 11)}
RANKS.update({'jack': 11, 'queen': 12, 'king': 13, 'ace': 14})
RATIO = 1.4462


def round_path(m):
    d = re.sub(r'-?\d+\.\d{3,}', lambda x: ('%.2f' % float(x.group(0))).rstrip('0').rstrip('.'), m.group(2))
    return m.group(1) + d + '"'


total_in = total_out = 0
for folder, letter in SUITS.items():
    for name in os.listdir(os.path.join(src, folder)):
        m = re.match(r'(\w+) of \w+\.svg$', name)
        if not m or m.group(1) not in RANKS:
            continue
        path = os.path.join(src, folder, name)
        s = open(path, encoding='utf-8').read()
        total_in += len(s)
        vb = [float(x) for x in re.search(r'viewBox="([^"]+)"', s).group(1).split()]
        w, h = vb[2], vb[3]
        inner = s[s.index('>', s.index('<svg')) + 1: s.rindex('</svg>')]
        inner = re.sub(r'(\sd=")([^"]*)"', round_path, inner)
        inner = re.sub(r'\s(serif:id|id)="[^"]*"', '', inner)
        inner = re.sub(r'>\s+<', '><', inner).strip()
        # marge : 1,6 % sur les côtés, le reste en haut et en bas pour retrouver les proportions
        mx = w * 0.016
        W = w + 2 * mx
        H = W * RATIO
        my = (H - h) / 2
        k = W / 179.4  # même épaisseur de liseré et même arrondi que le jeu classique
        pad = ('<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="%.1f" fill="#fff" stroke="#a8a8a8" stroke-width="%.1f"/>'
               % (-mx + 0.6 * k, -my + 0.6 * k, W - 1.2 * k, H - 1.2 * k, 11.5 * k, 1.2 * k))
        out = ('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" '
               'viewBox="%.1f %.1f %.1f %.1f" width="179.4" height="259.46" '
               'style="fill-rule:evenodd;clip-rule:evenodd;stroke-linejoin:round;stroke-miterlimit:2">%s%s</svg>'
               % (-mx, -my, W, H, pad, inner))
        total_out += len(out)
        open(os.path.join(dst, '%s%d.svg' % (letter, RANKS[m.group(1)])), 'w', encoding='utf-8').write(out)

print('%d Ko -> %d Ko' % (total_in // 1024, total_out // 1024))
