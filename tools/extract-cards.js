// Découpe Svg-cards-2.0.svg (David Bellot, LGPL) en 52 fichiers SVG autonomes.
// Usage : node tools/extract-cards.js <source.svg> <dossier_sortie>
'use strict';
const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(process.argv[2], 'utf8');
const outDir = process.argv[3];
fs.mkdirSync(outDir, { recursive: true });

// --- mini parseur XML (suffisant pour ce fichier bien formé) ---
function parse(xml) {
  const root = { tag: '#root', attrs: '', children: [], parent: null };
  let cur = root;
  const re = /<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<!DOCTYPE[^>]*>|<\/([\w:-]+)\s*>|<([\w:-]+)((?:\s+[\w:-]+\s*=\s*"[^"]*")*)\s*(\/?)>|([^<]+)/g;
  let m;
  while ((m = re.exec(xml))) {
    if (m[1]) { cur = cur.parent; continue; }
    if (m[2]) {
      const node = { tag: m[2], attrs: m[3] || '', children: [], parent: cur };
      const id = /\sid="([^"]*)"/.exec(node.attrs);
      if (id) node.id = id[1];
      cur.children.push(node);
      if (!m[4]) cur = node;
      continue;
    }
    if (m[5] !== undefined && m[0][0] !== '<') {
      cur.children.push({ tag: '#text', text: m[5], parent: cur });
    }
  }
  return root;
}

const root = parse(src);
const byId = {};
(function index(n) {
  if (n.id) byId[n.id] = n;
  (n.children || []).forEach(index);
})(root);

function serialize(n) {
  if (n.tag === '#text') return n.text;
  // Remplace les <switch> multilingues par la version française
  if (n.tag === 'switch') {
    const kids = n.children.filter(c => c.tag !== '#text');
    const fr = kids.find(c => /systemLanguage="[^"]*fr/.test(c.attrs)) || kids[0];
    return serialize({ ...fr, attrs: fr.attrs.replace(/\s*systemLanguage="[^"]*"/, '') });
  }
  const inner = n.children.map(serialize).join('');
  return inner.length ? `<${n.tag}${n.attrs}>${inner}</${n.tag}>` : `<${n.tag}${n.attrs}/>`;
}

function refsOf(n, acc) {
  if (n.attrs) {
    let r; const re = /(?:href="#|url\(#)([^")]+)/g;
    while ((r = re.exec(n.attrs))) acc.add(r[1]);
  }
  (n.children || []).forEach(c => refsOf(c, acc));
  return acc;
}

function topAncestor(n) {
  // ancêtre direct enfant de <defs> ou de la racine <svg>
  let x = n;
  while (x.parent && x.parent.tag !== 'defs' && x.parent.tag !== 'svg') x = x.parent;
  return x;
}

function contains(a, b) { for (let x = b; x; x = x.parent) if (x === a) return true; return false; }

function buildCard(id, outName) {
  const card = byId[id];
  if (!card) throw new Error('id manquant ' + id);
  // as de trèfle : on retire la couronne de laurier autour du symbole central
  card.children = card.children.filter(c => !(c.tag === 'use' && /href="#laurel"/.test(c.attrs)));
  const needed = new Set();
  const queue = [...refsOf(card, new Set())];
  const seen = new Set();
  while (queue.length) {
    const rid = queue.shift();
    if (seen.has(rid)) continue; seen.add(rid);
    const el = byId[rid];
    if (!el || contains(card, el)) continue;
    const top = topAncestor(el);
    if (!needed.has(top)) { needed.add(top); refsOf(top, new Set()).forEach(x => queue.push(x)); }
  }
  // supprime les ancêtres inclus dans d'autres éléments retenus
  const list = [...needed].filter(n => ![...needed].some(o => o !== n && contains(o, n)));
  const base = card.children.find(c => c.tag === 'use' && /href="#base"/.test(c.attrs));
  const bx = parseFloat(/\sx="([^"]*)"/.exec(base.attrs)[1]);
  const by = parseFloat(/\sy="([^"]*)"/.exec(base.attrs)[1]);
  // marge blanche autour de la carte (proportions conservées : 179.4 x 259.46)
  const MX = 5, MY = 7.23;
  const x0 = bx - 1.4 - MX, y0 = by - 236.65 - MY, W = 169.4 + 2 * MX, H = 245.0 + 2 * MY;
  const vb = [x0, y0, W, H].map(v => +v.toFixed(3)).join(' ');
  // fond blanc avec un liseré gris fin sur le bord extérieur (le contour noir d'origine est supprimé)
  const pad = `<rect x="${(x0 + 0.6).toFixed(3)}" y="${(y0 + 0.6).toFixed(3)}" width="${(W - 1.2).toFixed(3)}" height="${(H - 1.2).toFixed(3)}" rx="11.5" fill="#fff" stroke="#a8a8a8" stroke-width="1.2"/>`;
  const svg = `<?xml version="1.0" encoding="UTF-8"?>\n<!-- SVG-cards 2.0.1 (C) 2005 David Bellot - LGPL 2.1+ -->\n` +
    `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="${vb}" width="${W.toFixed(1)}" height="${H.toFixed(1)}">` +
    `<defs>${list.map(serialize).join('')}</defs>${pad}${serialize(card)}</svg>`;
  fs.writeFileSync(path.join(outDir, outName), svg.replace(/\n\s+/g, '\n')
    .replace('fill:#FFFFFF;stroke:#000000;stroke-width:2.5', 'fill:#FFFFFF;stroke:none'));
  return svg.length;
}

const suits = { spade: 'S', club: 'C', diamond: 'D', heart: 'H' };
let total = 0;
for (const [sv, sl] of Object.entries(suits)) {
  for (let r = 1; r <= 10; r++) total += buildCard(`${sv}_${r}`, `${sl}${r === 1 ? 14 : r}.svg`);
  total += buildCard(`jack_${sv}`, `${sl}11.svg`);
  total += buildCard(`queen_${sv}`, `${sl}12.svg`);
  total += buildCard(`king_${sv}`, `${sl}13.svg`);
}
console.log('52 cartes extraites,', Math.round(total / 1024), 'Ko');
