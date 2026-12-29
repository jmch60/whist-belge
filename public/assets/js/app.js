/* Whist — client */
'use strict';
(() => {
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => [...el.querySelectorAll(s)];
  const SYM = ['♠', '♣', '♦', '♥'];
  const LET = 'SCDH';
  const SUIT_NAME = ['Pique', 'Trèfle', 'Carreau', 'Cœur'];
  const isRed = s => s === 2 || s === 3;
  const ASSET_V = '?v=13'; // à incrémenter quand les images changent (cache navigateur)
  // jeux de cartes disponibles (choix mémorisé dans le navigateur)
  const DECKS = { fr: 'cards', en: 'cards2' };
  let deck = (() => { try { const d = JSON.parse(localStorage.getItem('whist.deck')); return DECKS[d] ? d : 'fr'; } catch { return 'fr'; } })();
  const cardSrc = c => `assets/${DECKS[deck]}/${LET[Math.floor(c / 13)]}${c % 13 + 2}.svg${ASSET_V}`;
  let backColor = (() => { try { const b = JSON.parse(sessionStorage.getItem('whist.back')); return ['bleu', 'vert', 'noir', 'violet'].includes(b) ? b : ''; } catch { return ''; } })();
  const backSrc = b => `assets/cards/back${b ? '-' + b : ''}.svg` + ASSET_V;
  let BACK = backSrc(backColor);
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const suitHtml = t => esc(t).replace(/[♥♦]/g, m => `<span class="s-r">${m}</span>`).replace(/[♠♣]/g, m => `<span class="s-b">${m}</span>`);

  const store = {
    get(k, d = null) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch { return d; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch { } },
    del(k) { try { localStorage.removeItem(k); } catch { } },
  };
  // La session de jeu est propre à l'onglet : un rechargement ramène à la table,
  // une nouvelle visite arrive sur l'accueil sans « partie à reprendre ».
  const tabStore = {
    get(k) { try { const v = sessionStorage.getItem(k); return v === null ? null : JSON.parse(v); } catch { return null; } },
    set(k, v) { try { sessionStorage.setItem(k, JSON.stringify(v)); } catch { } },
    del(k) { try { sessionStorage.removeItem(k); } catch { } },
  };
  // jetons des tables rejointes, pour retrouver sa place en rouvrant un lien d'invitation
  const tokenFor = code => (store.get('whist.tokens', {}) || {})[code] || '';
  function rememberToken(code, token) {
    const t = store.get('whist.tokens', {}) || {};
    t[code] = token;
    const keys = Object.keys(t);
    while (keys.length > 10) delete t[keys.shift()];
    store.set('whist.tokens', t);
  }
  function forgetToken(code) { const t = store.get('whist.tokens', {}) || {}; delete t[code]; store.set('whist.tokens', t); }

  // ------------------------------------------------------------- état client
  store.del('whist.session'); // ancienne session conservée d'une visite à l'autre : abandonnée
  let S = tabStore.get('whist.session'); // {code, token, seat}
  let R = null;          // dernière réponse complète du serveur
  let V = null;          // vue de jeu affichée
  let pending = null;    // vue reçue en attente (pendant les animations)
  let version = 0, lastEv = 0, first = true;
  const queue = [];
  let animating = false, pollTimer = null, busy = false, polling = false;
  let reveal = false;   // débogage : mains des quatre joueurs visibles (Ctrl+Maj+R)
  let lastActor = -2, resultShownFor = -1;
  let sound = store.get('whist.sound', true);

  // dealCtx : le temps d'afficher une donne de l'historique, ses noms et la place du joueur remplacent ceux de la table
  let dealCtx = null;
  const me = () => (dealCtx ? dealCtx.me : (R && R.seat >= 0 ? R.seat : 0));
  const posOf = seat => (seat - me() + 4) % 4;
  const nameOf = seat => (dealCtx ? dealCtx.names[seat] : (R && R.seats[seat] ? R.seats[seat].name : '?')) || '?';

  // ------------------------------------------------------------------- API
  async function api(action, data = {}) {
    const body = Object.assign({ code: S ? S.code : '', token: S ? S.token : '' }, data, { action });
    const res = await fetch('api.php?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    let j;
    try { j = await res.json(); } catch { const e = new Error('Réponse invalide du serveur.'); e.status = res.status; throw e; }
    if (!res.ok || j.error) { const e = new Error(j.error || 'Erreur'); e.status = res.status; throw e; }
    return j;
  }

  function schedule(ms) { clearTimeout(pollTimer); pollTimer = setTimeout(poll, ms); }

  async function poll() {
    if (!S || polling) return;
    polling = true;
    let next = 1000;
    try {
      const r = await api('state', { v: version, since: lastEv, reveal: reveal ? 1 : 0, rtc: rtcSeen });
      handle(r);
      const solo = R && R.mode === 'solo';
      if (R && R.status === 'lobby') next = 1500;
      else if (V && V.actor === me() && solo) next = 2500;
      else if (V && V.phase === 'end' && solo) next = 2500;
      else next = 900;
      if (r.wait > 0) next = Math.min(next, Math.max(120, r.wait * 1000 + 60));
      if (voiceBusy()) next = Math.min(next, 300); // mise en relation vocale en cours : on relève les messages plus souvent
      if (document.hidden) next = Math.max(next, 2500);
    } catch (e) {
      if (e.status === 404 || e.status === 403) { clearSession(); toHome(e.message); polling = false; return; }
      next = 2500;
    }
    polling = false;
    schedule(next);
  }

  function handle(r) {
    if (r.rtc && r.rtc.length) voiceSignals(r.rtc);
    if (r.same) return;
    version = r.version;
    R = r;
    const prud = r.style === 'prudente', mix = r.style === 'mixte';
    const aiv = r.aiv ? ' · ' + esc(r.aiv) : '';
    $('#aiTag').innerHTML = `<span class="lbl">IA ${mix ? 'panachée' : prud ? 'prudente' : 'audacieuse'}${aiv}</span><span class="sh">IA ${mix ? 'pan.' : prud ? 'prud.' : 'aud.'}${aiv}</span>`;
    $('#aiTag').title = (mix ? 'Annonces panachées : chaque IA est prudente ou audacieuse, tirée au sort et tenue secrète'
      : prud ? 'Annonces prudentes : environ 5 plis sûrs pour proposer, 3 pour emballer (école belge)' : 'Annonces audacieuses : le réglage le plus fort en duel')
      + (r.aiv ? `
Version de l'IA (réseau de neurones) : ${r.aiv}` : '');
    $('#aiTag').classList.toggle('net', prud);
    renderChat(r);
    voiceSync();
    if (r.status === 'lobby') { renderLobby(); show('lobby'); return; }
    show('game');
    if (first) {
      first = false;
      lastEv = r.evSeq || 0;
      V = r.game;
      preload();
      renderAll();
      // partie qui commence : on montre aussi la première distribution
      // (le trou, annoncé d'office, ne compte pas : il s'annonce juste après la distribution)
      const h = V && V.phase === 'bidding' && V.auction ? V.auction.history : null;
      const trou = h && h.length === 1 && /^Trou/.test(h[0].text) ? h[0] : null;
      if (h && (!h.length || trou)) {
        pending = V;
        queue.push({ t: 'deal', no: V.dealNo, dealer: V.dealer });
        if (trou) queue.push({ t: 'bid', seat: trou.seat, text: trou.text });
        runQueue();
      }
      return;
    }
    const evs = (r.events || []).filter(e => e.id > lastEv);
    if (r.evSeq) lastEv = Math.max(lastEv, r.evSeq);
    pending = r.game;
    queue.push(...evs);
    runQueue();
  }

  async function runQueue() {
    if (animating) return;
    animating = true;
    while (queue.length) {
      const e = queue.shift();
      try { await animate(e); } catch (err) { console.error(err); }
    }
    animating = false;
    if (pending) { V = pending; pending = null; }
    renderAll();
  }

  // -------------------------------------------------------------- écrans
  function show(id) {
    for (const s of ['home', 'lobby', 'game']) $('#' + s).classList.toggle('hidden', s !== id);
    if (id !== 'game' && $('#marks')) $('#marks').innerHTML = '';
  }

  function toHome(msg) {
    clearTimeout(pollTimer);
    R = null; V = null; first = true; version = 0; lastEv = 0; queue.length = 0;
    closeModals();
    show('home');
    $('#homeErr').textContent = msg || '';
  }

  function setSession(s) { voiceStop(); rtcSeen = 0; chatSeen = null; S = s; tabStore.set('whist.session', s); rememberToken(s.code, s.token); first = true; version = 0; lastEv = 0; resultShownFor = -1; }
  function clearSession() { if (S) forgetToken(S.code); S = null; tabStore.del('whist.session'); }

  // ---------------------------------------------------------------- sons
  let actx = null;
  // sons enregistrés (assets/sounds) : paquet distribué, carte posée sur la table, mélange ; une prise au hasard. Le ramassage du pli est silencieux
  /** Misères (piccolo et piccolissimo compris) : chaque déclarant joue pour lui-même. */
  const MIS_CODES = ['PM', 'PCSM', 'PIC', 'GM', 'GMT'];
  /** Plis exigés d'un joueur de misère. */
  const misGoal = code => ({ PIC: 1, PCSM: 2 }[code] || 0);
  /** Règles optionnelles : sélection de cartes à donner au bili. */
  let biliSel = new Set();
  const SOUNDS = { deal: ['paquet1', 'paquet2', 'paquet3', 'paquet4'], play: ['carte1', 'carte2'], shuffle: ['melange'] };
  const bufs = {};
  function loadSounds() {
    if (!actx) return;
    for (const n of Object.values(SOUNDS).flat()) {
      if (n in bufs) continue;
      bufs[n] = null;
      fetch('assets/sounds/' + n + '.mp3' + ASSET_V)
        .then(r => r.arrayBuffer())
        .then(b => new Promise((ok, ko) => actx.decodeAudioData(b, ok, ko)))
        .then(buf => { bufs[n] = buf; })
        .catch(() => { });
    }
  }
  /** Prépare le son (appelé lors d'un clic : les navigateurs n'autorisent le son qu'après un geste du joueur). */
  function audioInit() {
    if (!sound) return;
    try { actx = actx || new (window.AudioContext || window.webkitAudioContext)(); if (actx.state === 'suspended') actx.resume(); loadSounds(); } catch { }
  }
  /** Joue un son enregistré ; renvoie sa durée (0 s'il n'est pas encore chargé). */
  const VOLUME = { shuffle: 0.45, deal: 0.16 }; // volume propre à certains sons (1 = plein volume du son enregistré)
  function playBuf(type, vary = true) {
    const l = (SOUNDS[type] || []).map(n => bufs[n]).filter(Boolean);
    if (!l.length) return 0;
    const src = actx.createBufferSource();
    src.buffer = l[Math.floor(Math.random() * l.length)];
    if (vary) src.playbackRate.value = 0.95 + Math.random() * 0.1; // léger naturel d'une carte à l'autre
    const g = actx.createGain(); g.gain.value = 0.9 * (VOLUME[type] ?? 1);
    src.connect(g).connect(actx.destination); src.start(actx.currentTime);
    return src.buffer.duration / src.playbackRate.value;
  }
  function sfx(type) {
    if (!sound) return;
    try {
      actx = actx || new (window.AudioContext || window.webkitAudioContext)();
      if (actx.state === 'suspended') actx.resume();
      loadSounds();
      const t = actx.currentTime;
      if (type === 'shuffle') return playBuf('shuffle', false);
      if (type === 'play' || type === 'deal') { if (playBuf(type)) return; type = 'card'; }
      if (type === 'card' || type === 'trick') {
        const n = type === 'trick' ? 2 : 1;
        for (let k = 0; k < n; k++) {
          const len = 0.07, buf = actx.createBuffer(1, actx.sampleRate * len, actx.sampleRate), d = buf.getChannelData(0);
          for (let i = 0; i < d.length; i++) d[i] = (Math.random() * 2 - 1) * Math.pow(1 - i / d.length, 3);
          const src = actx.createBufferSource(); src.buffer = buf;
          const f = actx.createBiquadFilter(); f.type = 'bandpass'; f.frequency.value = type === 'trick' ? 1200 : 2400; f.Q.value = 0.8;
          const g = actx.createGain(); g.gain.value = 0.35;
          src.connect(f).connect(g).connect(actx.destination); src.start(t + k * 0.07);
        }
      } else {
        const notes = type === 'win' ? [523, 659, 784, 1047] : type === 'lose' ? [392, 330, 262] : type === 'announce' ? [587, 880] : type === 'chat' ? [1175, 1568] : [880];
        notes.forEach((fr, i) => {
          const o = actx.createOscillator(), g = actx.createGain();
          o.type = 'sine'; o.frequency.value = fr;
          const st = t + i * 0.11;
          g.gain.setValueAtTime(0.0001, st); g.gain.exponentialRampToValueAtTime(type === 'turn' ? 0.08 : type === 'chat' ? 0.22 : 0.12, st + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, st + 0.35);
          o.connect(g).connect(actx.destination); o.start(st); o.stop(st + 0.4);
        });
      }
    } catch { }
  }

  // --------------------------------------------------------------- outils
  function toast(msg, ms = 2200) {
    const t = document.createElement('div');
    t.className = 'toast'; t.innerHTML = suitHtml(msg);
    $('#toasts').appendChild(t);
    setTimeout(() => { t.classList.add('out'); setTimeout(() => t.remove(), 450); }, ms);
  }

  function cardEl(c, back = false) {
    const d = document.createElement('div');
    d.className = 'card';
    const i = document.createElement('img');
    i.src = back ? BACK : cardSrc(c); i.alt = back ? 'carte' : cardName(c); i.draggable = false;
    d.appendChild(i);
    if (!back) d.dataset.card = c;
    return d;
  }
  function cardName(c) { return ['2', '3', '4', '5', '6', '7', '8', '9', '10', 'Valet', 'Dame', 'Roi', 'As'][c % 13] + ' de ' + SUIT_NAME[Math.floor(c / 13)]; }

  /** Change de jeu de cartes et redessine tout ce qui est affiché. */
  function setDeck(d) {
    if (!DECKS[d] || d === deck) return;
    deck = d;
    store.set('whist.deck', d);
    $$('.deck-select').forEach(s => { s.value = d; });
    preload();
    $('#hand').innerHTML = '';
    if (V && !animating) renderAll();
    if (!$('#m-deal').classList.contains('hidden')) renderDeal();
    if (!$('#m-last').classList.contains('hidden')) openLast();
  }

  // images gardées en mémoire, déjà décodées : une carte retournée s'affiche aussitôt, sans passer par le blanc
  const imgCache = new Map();
  function decoded(src) {
    let p = imgCache.get(src);
    if (!p) {
      const i = new Image(); i.src = src;
      p = (i.decode ? i.decode() : new Promise(r => { i.onload = r; })).catch(() => { }).then(() => i);
      imgCache.set(src, p);
    }
    return p;
  }
  /** Réglages : chaque liste déroulante devient une rangée de boutons (la liste reste, cachée, comme source de la valeur). */
  function segify(sel) {
    if (sel.dataset.seg) return;
    sel.dataset.seg = '1';
    const box = document.createElement('div'); box.className = 'seg pick';
    for (const o of sel.options) {
      const b = document.createElement('button'); b.type = 'button'; b.textContent = o.text; b.dataset.v = o.value;
      b.addEventListener('click', () => { if (sel.value !== o.value) { sel.value = o.value; sel.dispatchEvent(new Event('change')); } });
      box.appendChild(b);
    }
    sel.after(box); sel.hidden = true;
    const sync = () => box.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.v === sel.value));
    const d = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
    Object.defineProperty(sel, 'value', { get() { return d.get.call(sel); }, set(v) { d.set.call(sel, v); sync(); } });
    sel.addEventListener('change', sync);
    sync();
  }

  // fond de table (essai) : vert par défaut, ou une des images de assets/backgrounds
  const TABLES = { 'feutre-uni': 'motif', marqueterie1: 'motif', marqueterie2: 'motif', marqueterie3: 'motif',
    acajou: 'cadre', 'tapis-noyer': 'cadre', 'marbre-noir': 'cadre', 'panneau-acajou': 'cadre', 'acajou-dore': 'cadre', octogonale: 'cadre' };
  /** Couleur du dos des cartes : les mains adverses et les cartes en vol sont redessinées. */
  function setBack(b) {
    backColor = ['bleu', 'vert', 'noir', 'violet'].includes(b) ? b : '';
    store.set('whist.back', backColor);
    BACK = backSrc(backColor);
    $$('.back-select').forEach(s => { s.value = backColor; });
    decoded(BACK);
    if (V && !animating) renderAll();
  }
  /**
   * Aperçus : une liste devient une grille de vignettes cliquables (jeu de cartes, dos, table).
   * La liste reste, cachée, comme source de la valeur.
   */
  function tilify(sel) {
    if (sel.dataset.seg) return;
    sel.dataset.seg = '1';
    const box = document.createElement('div'); box.className = 'tiles tiles-' + sel.dataset.tiles;
    const pic = v => {
      if (sel.dataset.tiles === 'deck') return ['H13', 'S12', 'D11'].map(n => `<img src="assets/${DECKS[v]}/${n}.svg${ASSET_V}" alt="">`).join('');
      if (sel.dataset.tiles === 'back') return `<img src="${backSrc(v)}" alt="">`;
      return v ? `<span class="tbg" style="background-image:url('assets/backgrounds/${v}.webp${ASSET_V}')"></span>` : '<span class="tbg vert"></span>';
    };
    for (const o of sel.options) {
      const b = document.createElement('button'); b.type = 'button'; b.dataset.v = o.value; b.title = o.text;
      b.innerHTML = `<span class="pic">${pic(o.value)}</span><span class="nm">${esc(o.text)}</span>`;
      b.addEventListener('click', () => { if (sel.value !== o.value) { sel.value = o.value; sel.dispatchEvent(new Event('change')); } });
      box.appendChild(b);
    }
    sel.after(box); sel.hidden = true;
    const sync = () => box.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.v === sel.value));
    const d = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
    Object.defineProperty(sel, 'value', { get() { return d.get.call(sel); }, set(v) { d.set.call(sel, v); sync(); } });
    sel.addEventListener('change', sync);
    sync();
  }
  /** Fenêtre des options : vitesse et annonces de la table en cours (hôte seulement), ou des prochaines parties. */
  function openOptions() {
    const inGame = !!(S && R), host = inGame && R.seat === R.host;
    $('#optSpeed').value = inGame ? R.speed : store.get('whist.speed', 'normal');
    $('#optStyle').value = inGame ? (R.style || 'audacieuse') : store.get('whist.style', 'audacieuse');
    $('#optMelange').value = inGame ? (R.melange || '') : store.get('whist.melange', '');
    const ro = Object.assign({ piccolissimo: false, trouRoyal: false, jeuBlanc: false, passe: 'none' }, inGame ? (R.opts || {}) : store.get('whist.opts', {}));
    $('#optPcsm').value = ro.piccolissimo ? '1' : '0';
    $('#optRoyal').value = ro.trouRoyal ? '1' : '0';
    $('#optBlanc').value = ro.jeuBlanc ? '1' : '0';
    $('#optPasse').value = ro.passe;
    $$('#optGame, #optStyle, #optMelange, #optPcsm, #optRoyal, #optBlanc, #optPasse').forEach(e => { const l = e.closest('label') || e; l.classList.toggle('hidden', inGame && !host); });
    $('#optNote').classList.toggle('hidden', !(inGame && !host));
    openModal('m-options');
  }
  // mode assisté : explications et consignes dans la fenêtre des annonces
  function setAssist(on) {
    store.set('whist.assist', !!on);
    document.documentElement.classList.toggle('assist', !!on);
    $$('.assist-select').forEach(s => { s.value = on ? '1' : '0'; });
  }
  function setTable(t) {
    if (!TABLES[t]) t = 'feutre-uni'; // fond par défaut
    store.set('whist.table', t);
    const h = document.documentElement;
    if (t) { h.dataset.table = TABLES[t]; h.style.setProperty('--table-img', `url("${new URL(`assets/backgrounds/${t}.webp${ASSET_V}`, location.href).href}")`); }
    else { delete h.dataset.table; h.style.removeProperty('--table-img'); }
    $$('.table-select').forEach(s => { s.value = t; });
    layout(); // une table encadrée réduit la surface de jeu
    if (V && !animating) renderAll();
  }

  function preload() {
    for (let c = 0; c < 52; c++) decoded(cardSrc(c));
    decoded(BACK);
  }

  /** Largeur des cartes de la main de Sud (plus grandes sur téléphone). */
  function handWidth() {
    const p = document.createElement('div');
    p.style.cssText = 'position:absolute;visibility:hidden;width:var(--hand-w, var(--card-w))';
    document.body.appendChild(p);
    const w = p.offsetWidth; p.remove();
    return w || cardWidth();
  }
  function cardWidth() {
    const p = document.createElement('div');
    p.style.cssText = 'position:absolute;visibility:hidden;width:var(--card-w)';
    document.body.appendChild(p);
    const w = p.offsetWidth; p.remove();
    return w || 90;
  }

  /** Fait voler une carte d'un rectangle à un autre. */
  function fly(c, back, from, to, ms = 300, opts = {}) {
    const el = cardEl(c, back);
    const cw = cardWidth(), ch = cw * 1.4462;
    $('#fx').appendChild(el);
    const sx = from.left + from.width / 2 - cw / 2, sy = from.top + from.height / 2 - ch / 2;
    const tx = to.left + to.width / 2 - cw / 2, ty = to.top + to.height / 2 - ch / 2;
    const s0 = opts.s0 ?? (from.width / cw || 1), s1 = opts.s1 ?? (to.width / cw || 1);
    const a = el.animate([
      { transform: `translate(${sx}px,${sy}px) scale(${s0}) rotate(${opts.r0 || 0}deg)`, opacity: opts.o0 ?? 1 },
      { transform: `translate(${tx}px,${ty}px) scale(${s1}) rotate(${opts.r1 || 0}deg)`, opacity: opts.o1 ?? 1 },
    ], { duration: document.hidden ? 1 : ms, easing: 'cubic-bezier(.25,.8,.3,1)', fill: 'forwards' });
    // garde-fou : les animations sont suspendues quand l'onglet est masqué
    return Promise.race([a.finished.catch(() => { }), sleep(ms + 150)]).then(() => el);
  }

  /**
   * Distribution réaliste : le donneur distribue par paquets de 4, 5 puis 4 cartes en commençant à sa gauche.
   * Chaque paquet atterrit en éventail, face cachée, devant la main du joueur, puis rejoint sa main :
   * pour le joueur, les cartes s'y rangent en se retournant face visible.
   */
  async function dealAnimation(e, view) {
    // la donne se déroule plus lentement que le reste du jeu, pour qu'on la suive bien
    const f = 1.5 * ({ lent: 1.3, normal: 1, rapide: .65 }[R && R.speed] || 1);
    const cw = cardWidth(), ch = cw * 1.4462;
    const d = $('.seat.pos' + posOf(e.dealer) + ' .badge');
    const t = $('#trick').getBoundingClientRect();
    const dr = d ? d.getBoundingClientRect() : t;
    const tc = { x: t.left + t.width / 2, y: t.top + t.height / 2 };
    // le paquet part du centre de la table, légèrement décalé vers le donneur
    const deckAt = { x: (tc.x * 2 + dr.left + dr.width / 2) / 3 - cw / 2, y: (tc.y * 2 + dr.top + dr.height / 2) / 3 - ch / 2, s: .5, r: 0 };
    const mine = view && view.hand ? [...view.hand].sort(() => Math.random() - .5) : []; // ordre de réception
    // les faces de la main doivent être prêtes avant de se retourner (au plus une seconde d'attente)
    await Promise.race([Promise.all([BACK, ...mine.map(cardSrc)].map(decoded)), sleep(1000)]);
    const got = [], counts = [0, 0, 0, 0];
    V = Object.assign({}, V, { hand: [], counts: [0, 0, 0, 0] });
    renderHand(V, false, true);
    for (let p = 1; p < 4; p++) setOppCount(p, 0);
    const T = (st, fx = 1) => `translate(${st.x}px,${st.y}px) rotate(${st.r}deg) scale(${st.s * fx},${st.s})`;
    const move = (el, frames, ms) => {
      const a = el.animate(frames, { duration: document.hidden ? 1 : ms, easing: 'cubic-bezier(.25,.8,.3,1)', fill: 'forwards' });
      // garde-fou : les animations sont suspendues quand l'onglet est masqué
      return Promise.race([a.finished.catch(() => { }), sleep(ms + 150)]);
    };
    const flyer = () => { const el = cardEl(0, true); el.style.transform = T(deckAt); $('#fx').appendChild(el); return el; };
    // éventail d'atterrissage : devant la main, tourné vers son joueur
    const landing = (pos, n) => {
      const r = seatRect(pos), hc = { x: r.left + r.width / 2, y: r.top + r.height / 2 };
      const k = pos === 0 ? .5 : .42, s = pos === 0 ? .78 : .55;
      const c = { x: hc.x + (tc.x - hc.x) * k, y: hc.y + (tc.y - hc.y) * k };
      const base = [0, 90, 180, -90][pos], step = cw * s * .36;
      return Array.from({ length: n }, (_, i) => {
        const o = i - (n - 1) / 2, along = o * step, arc = o * o * 1.6;
        const [dx, dy] = pos === 0 ? [along, arc] : pos === 2 ? [-along, -arc] : pos === 1 ? [-arc, along] : [arc, -along];
        return { x: c.x + dx - cw / 2, y: c.y + dy - ch / 2, s, r: base + o * 6 };
      });
    };
    const jobs = [];
    let t0 = 0;
    // bili : 17 cartes à chacun des trois autres (paquets 4-5-4-4), une seule au donneur
    const packets = [];
    if (e.mode === 'bili') {
      for (const pack of [4, 5, 4, 4]) for (let k = 1; k <= 3; k++) packets.push([(e.dealer + k) % 4, pack]);
      packets.push([e.dealer, 1]);
    } else for (const pack of [4, 5, 4]) for (let k = 0; k < 4; k++) packets.push([(e.dealer + 1 + k) % 4, pack]);
    for (const [seat, pack] of packets) {
      const pos = posOf(seat);
      jobs.push(sleep(t0).then(async () => {
        const spots = landing(pos, pack), els = [];
        sfx('deal'); // un paquet distribué
        // 1. le paquet arrive d'un bloc, cartes empilées, puis s'ouvre en éventail
        const mid = spots[(pack - 1) >> 1], stack = { x: mid.x, y: mid.y, s: mid.s, r: [0, 90, 180, -90][pos] };
        await Promise.all(spots.map((sp, x) => {
          const el = flyer(); els[x] = el;
          const st = Object.assign({}, stack, { x: stack.x + x * .6, y: stack.y - x * .6 }); // épaisseur du paquet
          return move(el, [{ transform: T(deckAt) }, { transform: T(st), offset: .72 }, { transform: T(sp) }], 380 * f);
        }));
        await sleep(170 * f);
        if (pos === 0 && mine.length) {
          // 2a. le joueur : les cartes rejoignent sa main en se retournant face visible
          const cards = mine.splice(0, pack);
          got.push(...cards);
          renderHand(Object.assign({}, V, { hand: got.slice() }), false, true);
          const hes = cards.map(c => { const he = $(`#hand .card[data-card="${c}"]`); if (he) he.style.visibility = 'hidden'; return he; });
          await Promise.all(cards.map((c, x) => sleep(x * 60 * f).then(async () => {
            const he = hes[x], el = els[x], sp = spots[x];
            if (!he) { el.remove(); return; }
            const hr = he.getBoundingClientRect();
            const to = { x: hr.left + hr.width / 2 - cw / 2, y: hr.top + hr.height / 2 - ch / 2, s: he.offsetWidth / cw || 1, r: parseFloat(he.style.getPropertyValue('--rot')) || 0 };
            const mid = { x: (sp.x + to.x) / 2, y: (sp.y + to.y) / 2 - 18, s: (sp.s + to.s) / 2, r: (sp.r + to.r) / 2 };
            const ms = 420 * f;
            setTimeout(() => { el.querySelector('img').src = cardSrc(c); }, document.hidden ? 0 : ms / 2);
            await move(el, [{ transform: T(sp) }, { transform: T(mid, 0), offset: .5 }, { transform: T(to) }], ms);
            he.style.visibility = '';
            el.remove();
          })));
        } else {
          // 2b. les autres joueurs : l'éventail glisse dans leur main, face cachée
          const r = seatRect(pos);
          const to = { x: r.left + r.width / 2 - cw / 2, y: r.top + r.height / 2 - ch / 2, s: pos === 0 ? .9 : .52, r: [0, 90, 180, -90][pos] };
          // 2b. … une à une
          await Promise.all(els.map((el, x) => sleep(x * 70 * f).then(() => move(el, [{ transform: T(spots[x]), opacity: 1 }, { transform: T(to), opacity: .5 }], 260 * f))));
          els.forEach(el => el.remove());
          if (pos !== 0) setOppCount(pos, counts[pos] += pack);
        }
      }));
      t0 += 420 * f; // paquet suivant, pendant que celui-ci rejoint la main
    }
    await Promise.all(jobs);
    if (!view) return;
    await sleep(380 * f);
    V = Object.assign({}, V, { hand: view.hand, counts: view.counts });
    renderHand(V); // la main se classe : les cartes glissent à leur place
    await sleep(420);
    renderSeats(V, true);
  }
  function setOppCount(pos, n) {
    const h = $(`.seat.pos${pos} .opp-hand`);
    if (h) h.replaceWith(oppFan(n, pos));
  }

  function seatRect(pos) {
    const s = $(`.seat.pos${pos}`);
    const h = pos === 0 ? $('#hand') : (s.querySelector('.opp-hand') && s.querySelector('.opp-hand').offsetParent ? s.querySelector('.opp-hand') : s.querySelector('.badge'));
    return (h || s).getBoundingClientRect();
  }
  const slotEl = pos => $(`#trick .slot.pos${pos}`);

  // ------------------------------------------------------------ animations
  async function animate(e) {
    const view = pending || V;
    switch (e.t) {
      case 'deal': {
        clearSlots();
        closeModal('m-result');
        $('#panel').classList.add('hidden');
        promptEl().innerHTML = '';
        // enchères vidées pendant la donne : les annonces (dont le trou, d'office) arrivent ensuite, avec leurs propres événements
        if (view && view.dealNo === e.no) { V = Object.assign({}, view, { play: null, contract: null, phase: 'bidding', auction: null }); renderSeats(V); renderBanner(V); }
        renderJournal({ phase: 'bidding' }); // journal vidé : il ne montre plus que la nouvelle donne
        toast(`Donne n° ${e.no} · ${nameOf(e.dealer)} distribue${e.mode === 'bili' ? ' (bili)' : e.mode === 'friche' ? ' (friche)' : ''}`, 1800);
        // noms des joueurs masqués pendant la distribution (le jeton du donneur reste) ; ils réapparaissent ensuite
        $('#game').classList.add('dealing');
        // bruit du mélange juste avant de distribuer (attendu un instant s'il se charge encore)
        if (sound) {
          audioInit();
          for (let k = 0; k < 8 && !bufs.melange; k++) await sleep(60);
          const d = sfx('shuffle') || 0;
          await sleep(Math.min(1400, d * 1000));
        }
        try { await dealAnimation(e, view && view.dealNo === e.no ? view : null); }
        finally { $('#game').classList.remove('dealing'); }
        return;
      }
      case 'bid': {
        appendAuction(e.seat, e.text);
        // son des cartes réservé aux cartes : une annonce sonne (sauf « Passe »), qu'elle vienne de vous ou d'une IA
        if (e.seat === me()) { showBubble(e.seat, e.text, true); if (!/^Passe/.test(e.text)) sfx('announce'); await sleep(150); return; }
        await announce(e.seat, e.text);
        showBubble(e.seat, e.text, true);
        await sleep(120);
        return;
      }
      case 'contract': {
        const names = e.declarers.map(nameOf).join(' & ');
        for (let p = 0; p < 4; p++) hideBubble(p);
        centerMsg(`<b>${esc(names)}</b><br>${suitHtml(e.label)}`, 1500);
        await sleep(1300);
        return;
      }
      case 'trump': toast(`${nameOf(e.seat)} choisit l'atout ${SYM[e.suit]}`); await sleep(500); return;
      case 'allpass': {
        const head = e.blanc >= 0 ? `${esc(nameOf(e.blanc))} : jeu blanc !` : 'Tout le monde passe.';
        const next = e.redeal === 'bili' ? 'Bili : même donneur, jeux empilés sans mélanger…'
          : e.redeal === 'friche' ? 'Friche : même donneur, jeux empilés sans mélanger…' : 'Nouvelle donne…';
        centerMsg(head + '<br>' + next, 2200); await sleep(1900); return;
      }
      case 'biligive': if (e.seat !== me()) toast(`${nameOf(e.seat)} a donné ses 4 cartes`, 1400); return;
      case 'expose': toast(`${e.seats.map(nameOf).join(' & ')} étale son jeu sur la table`, 2600); return;
      case 'discard': return;
      case 'play': {
        const pos = posOf(e.seat);
        const slot = slotEl(pos);
        if (slot.dataset.card === String(e.card)) return; // déjà joué (coup optimiste)
        let from;
        if (pos === 0) {
          const ce = $(`#hand .card[data-card="${e.card}"]`);
          from = ce ? ce.getBoundingClientRect() : $('#hand').getBoundingClientRect();
          if (ce) ce.remove();
        } else {
          from = seatRect(pos);
          removeOppCard(pos);
        }
        sfx('play');
        const [to, r1] = slotTarget(pos, e.card);
        const el = await fly(e.card, false, from, to, 300, { r0: pos === 1 ? 90 : pos === 3 ? -90 : 0, s0: pos === 0 ? 1 : .55, r1 });
        setSlot(pos, e.card);
        el.remove();
        if ($$('#trick .slot .card').length < 4) setTurn((e.seat + 1) % 4);
        else setTurn(-1);
        await sleep(40);
        return;
      }
      case 'trick': {
        await sleep(700);
        const wpos = posOf(e.winner);
        await sleep(250);
        const to = $(`.seat.pos${wpos} .badge`).getBoundingClientRect();
        const jobs = [];
        for (let p = 0; p < 4; p++) {
          const s = slotEl(p);
          if (!s.dataset.card) continue;
          const r = s.getBoundingClientRect();
          const c = +s.dataset.card;
          s.innerHTML = ''; delete s.dataset.card;
          jobs.push(fly(c, false, r, to, 380, { s1: .3, o1: 0 }).then(el => el.remove()));
        }
        await Promise.all(jobs);
        bumpTricks(e.winner);
        setTurn(e.winner);
        return;
      }
      case 'end': {
        await sleep(300);
        return;
      }
    }
  }

  // cartes du pli : chacune tombe avec un petit décalage et un angle propres (tirés de la carte et de la donne, donc
  // stables d'un affichage à l'autre) ; la carte jouée la dernière recouvre les précédentes
  let slotZ = 0;
  function jitter(c) {
    let h = (Math.imul(c + 1, 2654435761) ^ Math.imul((V && V.dealNo) || 0, 40503)) >>> 0;
    const u = () => { h = Math.imul(h ^ (h >>> 15), 2246822507) >>> 0; h = Math.imul(h ^ (h >>> 13), 3266489909) >>> 0; return ((h >>> 0) % 1000) / 1000 - .5; };
    const cw = cardWidth();
    return { r: u() * 18, dx: u() * cw * .16, dy: u() * cw * .16 };
  }
  function clearSlots() { slotZ = 0; for (let p = 0; p < 4; p++) { const s = slotEl(p); s.innerHTML = ''; delete s.dataset.card; s.classList.remove('win'); s.style.zIndex = ''; } }
  function setSlot(pos, c) {
    const s = slotEl(pos), j = jitter(c), el = cardEl(c);
    s.innerHTML = ''; el.style.transform = `translate(${j.dx}px,${j.dy}px) rotate(${j.r}deg)`;
    s.appendChild(el); s.dataset.card = c; s.style.zIndex = ++slotZ;
  }
  /** Rectangle d'arrivée d'une carte dans le pli (avec son décalage) et options d'angle pour fly(). */
  function slotTarget(pos, c) {
    const r = slotEl(pos).getBoundingClientRect(), j = jitter(c);
    return [{ left: r.left + j.dx, top: r.top + j.dy, width: r.width, height: r.height }, j.r];
  }
  function removeOppCard(pos) {
    const h = $(`.seat.pos${pos} .opp-hand .fan`);
    if (h && h.lastElementChild) h.lastElementChild.remove();
    const ex = $(`.seat.pos${pos} .exposed`);
    if (ex && ex.lastElementChild) ex.lastElementChild.remove();
  }
  function setTurn(seat) {
    for (let p = 0; p < 4; p++) {
      const s = (me() + p) % 4, b = $(`.seat.pos${p} .badge`);
      if (!b) continue;
      b.classList.toggle('turn', s === seat);
    }
  }
  function bumpTricks(seat) {
    const t = $(`.seat.pos${posOf(seat)} .tr`);
    if (t) { t.textContent = (+t.textContent || 0) + 1; t.classList.add('on'); }
  }
  function showBubble(seat, text, fresh = false) {
    const s = $(`.seat.pos${posOf(seat)}`);
    hideBubble(posOf(seat));
    const b = document.createElement('div');
    b.className = 'bubble' + (/^Passe/.test(text) ? ' pass' : '') + (fresh ? ' fresh' : '');
    b.innerHTML = suitHtml(text);
    s.appendChild(b);
  }
  /** Annonce d'un adversaire : elle surgit de son badge, s'affiche en grand au centre, puis y retourne. */
  async function announce(seat, text) {
    const pass = /^Passe/.test(text);
    const f = { lent: 1.4, normal: 1, rapide: .6 }[R && R.speed] || 1;
    const el = document.createElement('div');
    el.className = 'announce' + (pass ? ' pass' : '');
    el.innerHTML = `<div class="an-who">${esc(nameOf(seat))}</div><div class="an-what">${suitHtml(text)}</div>`;
    $('#fx').appendChild(el);
    const t = $('#table').getBoundingClientRect();
    const badge = $(`.seat.pos${posOf(seat)} .badge`);
    const b = badge ? badge.getBoundingClientRect() : t;
    const w = el.offsetWidth, h = el.offsetHeight;
    const bx = b.left + b.width / 2 - w / 2, by = b.top + b.height / 2 - h / 2;
    // la bulle s'arrête aux deux tiers du chemin vers le centre de la table
    const cx = bx + (t.left + t.width / 2 - w / 2 - bx) * 2 / 3, cy = by + (t.top + t.height * .42 - h / 2 - by) * 2 / 3;
    if (!pass) sfx('announce');
    const dur = (pass ? 1500 : 2300) * f;
    const at = `translate(${cx}px,${cy}px)`;
    const a = el.animate([
      { transform: `translate(${bx}px,${by}px) scale(.25)`, opacity: 0 },
      { transform: `${at} scale(1.1)`, opacity: 1, offset: .16 },
      { transform: `${at} scale(1)`, opacity: 1, offset: .24 },
      { transform: `${at} scale(1)`, opacity: 1, offset: .84 },
      { transform: `translate(${bx}px,${by}px) scale(.3)`, opacity: 0 },
    ], { duration: document.hidden ? 1 : dur, easing: 'ease-in-out', fill: 'forwards' });
    await Promise.race([a.finished.catch(() => { }), sleep(dur + 150)]);
    el.remove();
  }
  function hideBubble(pos) { const b = $(`.seat.pos${pos} .bubble`); if (b) b.remove(); }
  function appendAuction(seat, text) {
    const list = $('#jAuction');
    const empty = list.querySelector('.empty'); if (empty) empty.remove();
    const l = document.createElement('div'); l.className = 'l';
    l.innerHTML = `<b>${esc(nameOf(seat))}</b><span>${suitHtml(text)}</span>`;
    list.appendChild(l);
  }
  let cmTimer = null;
  function centerMsg(html, ms) {
    clearTimeout(cmTimer);
    $('#centerMsg').innerHTML = `<div class="msg">${html}</div>`;
    cmTimer = setTimeout(() => { $('#centerMsg').innerHTML = ''; }, ms);
  }

  // --------------------------------------------------------------- rendu
  function renderAll() {
    if (!V || !R) return;
    renderScore(V);
    renderSeats(V);
    renderBanner(V);
    renderJournal(V);
    renderTrickView(V);
    renderHand(V);
    renderPanel(V);
    renderResult(V);
    const actor = V.actor;
    if (actor === me() && lastActor !== me() && ['bidding', 'playing', 'trump'].includes(V.phase)) sfx('turn');
    lastActor = actor;
  }

  function sortHand(hand, trump) {
    let order = [0, 3, 1, 2]; // toujours ♠ ♥ ♣ ♦ : la main ne se réorganise pas quand l'atout est connu
    // trois couleurs seulement : on alterne rouge et noire (la couleur en double aux deux bouts)
    const has = order.filter(s => hand.some(c => Math.floor(c / 13) === s));
    if (has.length === 3) {
      const red = has.filter(s => s >= 2), blk = has.filter(s => s < 2);
      order = red.length === 2 ? [red[0], blk[0], red[1]] : [blk[0], red[0], blk[1]];
    }
    return [...hand].sort((a, b) => {
      const sa = order.indexOf(Math.floor(a / 13)), sb = order.indexOf(Math.floor(b / 13));
      return sa !== sb ? sa - sb : b - a;
    });
  }

  function renderHand(v, fanIn = false, keepOrder = false) {
    const zone = $('#hand');
    const trump = v.contract ? v.contract.trump : -1;
    const hand = keepOrder ? (v.hand || []) : sortHand(v.hand || [], trump);
    const W = zone.clientWidth, cw = handWidth();
    const n = hand.length;
    // téléphone : deux rangées au-delà de huit cartes (la première moitié derrière, la seconde devant)
    const two = $('#game').hasAttribute('data-phone') && n > 8, per = two ? Math.ceil(n / 2) : n;
    const rowOf = i => (two && i >= per ? 1 : 0), idx = i => (rowOf(i) ? i - per : i), cnt = r => (r ? n - per : per);
    const stepOf = m => (m > 1 ? Math.min(cw * 0.64, (W - 16 - cw) / (m - 1)) : 0);
    const startOf = m => (W - (cw + stepOf(m) * (m - 1))) / 2;
    const existing = new Map($$('.card', zone).map(el => [el.dataset.card, el]));
    const myTurnPlay = v.phase === 'playing' && v.actor === me();
    const legal = new Set(v.legal || []);
    const canDiscard = v.phase === 'discard' && v.discarded && !v.discarded[me()];
    const canBili = canBiliGive(v);
    if (!canBili) biliSel = new Set();
    hand.forEach((c, i) => {
      let el = existing.get(String(c));
      if (el) existing.delete(String(c));
      else { el = cardEl(c); el.addEventListener('click', () => onCardClick(+el.dataset.card)); zone.appendChild(el); }
      const rw = rowOf(i), m = cnt(rw), j = idx(i);
      const mid = (m - 1) / 2, off = j - mid;
      const rot = off * (m > 8 ? 1.5 : two ? 1.6 : 2.2);
      const y = (off * off - mid * mid) * (two ? .3 : .5) - (two && !rw ? cw * 1.4462 * .5 : 0);
      el.style.left = (startOf(m) + j * stepOf(m)) + 'px';
      el.style.zIndex = i + 1;
      el.style.setProperty('--rot', rot + 'deg');
      const playable = (myTurnPlay && legal.has(c)) || canDiscard || canBili;
      el.classList.toggle('play', playable);
      el.classList.toggle('dim', myTurnPlay && !legal.has(c));
      el.style.transform = `translateY(${(playable && myTurnPlay ? -8 : 0) + (canBili && biliSel.has(c) ? -26 : 0) + y}px) rotate(${rot}deg)`;
      el.title = cardName(c);
      if (fanIn) el.animate([{ opacity: 0, transform: `translateY(60px) rotate(0deg)` }, { opacity: 1 }], { duration: 320, delay: i * 25, easing: 'ease-out', fill: 'backwards' });
    });
    existing.forEach(el => el.remove());
    layoutMarks(v);
    const pr = promptEl();
    let msg = '';
    if (myTurnPlay) {
      const tr = v.play && v.play.trick;
      if (tr && tr.length) {
        const led = Math.floor(tr[0].card / 13);
        msg = (v.hand || []).some(c => Math.floor(c / 13) === led) ? `À vous : fournissez ${SYM[led]}` : 'À vous : coupez ou défaussez';
      } else msg = 'À vous d\'entamer';
    } else if (canDiscard) msg = 'Cliquez sur la carte à écarter (face cachée)';
    else if (canBili) msg = `Bili : choisissez 4 cartes pour ${nameOf(v.dealer)} (${biliSel.size} / 4)`;
    else if (v.phase === 'bili') msg = me() === v.dealer ? 'Bili : les autres joueurs vous donnent 4 cartes chacun…' : 'Bili : en attente des autres joueurs…';
    pr.innerHTML = msg ? `<span>${suitHtml(msg)}</span>` : '';
  }

  /** L'indication « À vous… » s'affiche à côté du badge de Sud, juste au-dessus de sa main. */
  /** La consigne du joueur (« À vous… ») : en bas à droite de la table, à l'opposé de l'encart des annonces. */
  function promptEl() {
    let p = $('#table > .prompt');
    if (!p) { p = document.createElement('div'); p.className = 'prompt'; $('#table').appendChild(p); }
    return p;
  }

  function renderSeats(v, keepBubbles = false) {
    const c = v.contract;
    for (let pos = 0; pos < 4; pos++) {
      const seat = (me() + pos) % 4;
      const box = $(`.seat.pos${pos}`);
      const info = R.seats[seat] || { name: '?', type: 'open' };
      const decl = c && c.declarers.includes(seat);
      // rôle détaillé en info-bulle : le badge reste sur une seule ligne
      let role = info.type === 'bot' ? 'intelligence artificielle' : (seat === me() ? 'vous' : 'joueur');
      if (info.away) role = 'absent, l\'IA joue à sa place';
      else if (c && v.phase !== 'bidding') role = decl ? 'déclarant' : 'défense';
      else if (v.phase === 'bidding' && v.auction && v.auction.passed[seat]) role = 'a passé';
      const passed = v.phase === 'bidding' && v.auction && v.auction.passed[seat];
      const tricks = v.play ? v.play.tricks[seat] : 0;
      const bubble = keepBubbles ? box.querySelector('.bubble') : null;
      const prompt = pos === 0 ? box.querySelector('.prompt') : null;
      box.innerHTML = '';
      const b = document.createElement('div');
      const isDecl = decl && v.phase !== 'bidding';
      b.className = 'badge' + (isDecl ? ' decl' : '') + (seat === v.actor ? ' turn' : '') + (info.away ? ' away' : '') + (passed ? ' passed' : '');
      b.title = `${info.name || '?'} : ${role}${seat === v.dealer ? ', donneur' : ''}`;
      b.innerHTML = `${isDecl ? '<span class="star" title="Déclarant">★</span>' : ''}<span class="nm">${esc(info.name || '?')}</span>${info.inscrit ? '<span class="ins" title="Joueur inscrit">✓</span>' : ''}${info.type === 'bot' || info.away ? '<span class="ia">IA</span>' : ''}<span class="st"></span>${v.play ? `<span class="tr on" title="Plis gagnés">${tricks}</span>` : ''}`;
      if (pos !== 0) {
        const ex = (v.exposed && v.exposed[seat]) || (reveal && v.reveal && v.reveal[seat]);
        if (ex) {
          const e = document.createElement('div'); e.className = 'exposed';
          sortHand(ex, -1).forEach(cc => e.appendChild(cardEl(cc)));
          box.appendChild(b); box.appendChild(e);
        } else {
          box.appendChild(b); box.appendChild(oppFan(v.counts ? v.counts[seat] : 0, pos));
        }
      } else { box.appendChild(b); if (prompt) box.appendChild(prompt); }
      if (bubble) box.appendChild(bubble);
      else if (v.phase === 'bidding' && v.auction && v.auction.bubble[seat]) {
        const t = v.auction.bubble[seat];
        const bb = document.createElement('div'); bb.className = 'bubble' + (/^Passe/.test(t) ? ' pass' : ''); bb.innerHTML = suitHtml(t);
        bb.style.animation = 'none';
        box.appendChild(bb);
      }
    }
    layoutMarks(v);
  }

  /**
   * Repères posés sur la table, mesurés sur la position réelle des cartes : rectangle de couleur derrière les mains
   * des joueurs sous contrat, et jeton « D » devant la main du donneur.
   */
  let marksRaf = 0;
  const flashed = new Set(); // tapis de contrat déjà mis en valeur (donne:siège)
  function layoutMarks(v) {
    cancelAnimationFrame(marksRaf);
    marksRaf = requestAnimationFrame(() => {
      v = v || V;
      let layer = $('#marks');
      if (!layer) { layer = document.createElement('div'); layer.id = 'marks'; }
      if (layer.parentNode !== $('#board')) $('#board').prepend(layer); // sous les cartes, au-dessus du fond de la table
      layer.innerHTML = '';
      if (!v || !R || !$('#game') || $('#game').classList.contains('hidden')) return;
      const handBox = pos => {
        const cards = pos === 0 ? $$('#hand .card') : $$(`.seat.pos${pos} .opp-hand .card, .seat.pos${pos} .exposed .card`);
        const rs = cards.map(c => c.getBoundingClientRect()).filter(r => r.width > 0);
        if (!rs.length) return null;
        return { left: Math.min(...rs.map(r => r.left)), top: Math.min(...rs.map(r => r.top)), right: Math.max(...rs.map(r => r.right)), bottom: Math.max(...rs.map(r => r.bottom)) };
      };
      for (let pos = 0; pos < 4; pos++) {
        const seat = (me() + pos) % 4;
        const box = handBox(pos);
        const cls = declClass(v, seat);
        if (false && cls && box) { // tapis des joueurs sous contrat : remplacé par le fond bordeaux de leur badge
          const m = pos === 0 ? 14 : 10, f = document.createElement('div');
          f.className = 'decl-frame ' + cls;
          Object.assign(f.style, { left: box.left - m + 'px', top: box.top - m + 'px', width: box.right - box.left + 2 * m + 'px', height: box.bottom - box.top + 2 * m + 'px' });
          if (pos === 0) f.classList.add('mine');
          const key = v.dealNo + ':' + seat;
          if (!flashed.has(key)) { flashed.add(key); f.classList.add('flash'); }
          layer.appendChild(f);
        }
        if (seat === v.dealer) {
          const d = document.createElement('div');
          d.className = 'dealer-btn'; d.textContent = 'D'; d.title = 'Donneur';
          // contre le badge du joueur, qui ne bouge pas pendant la donne : le jeton reste à sa place
          const ref = $(`.seat.pos${pos} .badge`).getBoundingClientRect(), S = 30, g = 8, cy = ref.top + (ref.height - S) / 2;
          const at = [
            [ref.left - S - g, cy],                                  // Sud : à gauche du badge
            [ref.left + (ref.width - S) / 2, ref.top - S - g],       // Ouest : au-dessus du badge
            [ref.left - S - g, cy],                                  // Nord : à gauche du badge
            [ref.left + (ref.width - S) / 2, ref.top - S - g],       // Est : au-dessus du badge
          ][pos];
          Object.assign(d.style, { left: at[0] + 'px', top: at[1] + 'px' });
          layer.appendChild(d);
        }
      }
    });
  }

  /** Couleur du fond de la main d'un joueur sous contrat : jaune ; en cas de misères simultanées, jaune puis bleu (puis vert). */
  function declClass(v, seat) {
    const c = v && v.contract;
    if (!c || v.phase === 'bidding' || !c.declarers.includes(seat)) return '';
    const mis = MIS_CODES.includes(c.code);
    const i = mis ? c.declarers.indexOf(seat) : 0;
    return ['decl-a', 'decl-b', 'decl-c', 'decl-c'][i];
  }

  /** Main adverse en éventail : construite comme la main du Sud puis tournée vers le centre
   *  (Nord : 180°, Ouest : 90°, Est : -90° — les cartes d'Est et d'Ouest sont donc en paysage). */
  function oppFan(n, pos) {
    const ow = cardWidth() * .52, oh = ow * 1.4462;
    const step = ow * .27, sp = ow * .45, fw = ow + step * Math.max(0, n - 1) + 2 * sp, fh = oh * 1.12;
    const outer = document.createElement('div'); outer.className = 'opp-hand';
    const fan = document.createElement('div'); fan.className = 'fan';
    fan.style.width = fw + 'px'; fan.style.height = fh + 'px';
    for (let i = 0; i < n; i++) {
      const ce = cardEl(0, true);
      ce.style.left = (sp + i * step) + 'px';
      ce.style.transform = `rotate(${(i - (n - 1) / 2) * 2.6}deg)`;
      fan.appendChild(ce);
    }
    const side = pos !== 2;
    // place réservée pour une main complète : le badge du joueur (et le jeton du donneur) ne bougent pas pendant la donne
    const fwMax = ow + step * 12 + 2 * sp;
    const W = side ? fh : Math.max(fw, fwMax), H = side ? Math.max(fw, fwMax) : fh;
    outer.style.width = W + 'px'; outer.style.height = H + 'px';
    fan.style.left = (W - fw) / 2 + 'px'; fan.style.top = (H - fh) / 2 + 'px';
    fan.style.transform = `rotate(${pos === 2 ? 180 : pos === 1 ? 90 : -90}deg)`;
    outer.appendChild(fan);
    return outer;
  }

  function renderTrickView(v) {
    clearSlots();
    if (v.phase !== 'playing' || !v.play) return;
    for (const t of v.play.trick) setSlot(posOf(t.seat), t.card);
  }

  function renderBanner(v) {
    const bn = $('#banner');
    if (!v.phase || v.phase === 'lobby') { bn.classList.add('hidden'); return; }
    bn.classList.remove('hidden');
    const c = v.contract;
    if (!c || v.phase === 'bidding' || v.phase === 'allpass' || v.phase === 'bili') {
      const top = v.auction && v.auction.top;
      const mode = v.mode === 'bili' ? ' · bili' : v.mode === 'friche' ? ' · friche' : '';
      const t2 = v.phase === 'bili' ? 'Chacun donne 4 cartes à ' + esc(nameOf(v.dealer))
        : top ? 'Plus forte : ' + suitHtml(top.label) + (top.seats.length ? ' · ' + esc(top.seats.map(nameOf).join(' & ')) : '') : 'Donneur : ' + esc(nameOf(v.dealer)) + mode;
      bn.innerHTML = `<div class="trump na">?</div><div><div class="t1">${v.phase === 'bili' ? 'Bili' : 'Annonces'}</div><div class="t2">${t2}</div></div>`;
      return;
    }
    const mis = MIS_CODES.includes(c.code);
    const tr = c.trump;
    const box = tr >= 0 ? `<div class="trump ${isRed(tr) ? 'red' : 'blk'}" title="Atout ${SUIT_NAME[tr]}">${SYM[tr]}</div>` : `<div class="trump na">${c.code === 'TROU' || c.code === 'TROUR' ? '?' : 'SA'}</div>`;
    const names = c.declarers.map(nameOf).join(' & ');
    let t2 = esc(names), prog = '';
    if (v.play) {
      if (mis) {
        t2 += ' · ' + c.declarers.map(d => `${esc(nameOf(d))} : ${v.play.tricks[d]} pli${v.play.tricks[d] > 1 ? 's' : ''}`).join(', ');
        t2 += ` (objectif : ${misGoal(c.code)})`;
      } else {
        const got = c.declarers.reduce((s, d) => s + v.play.tricks[d], 0);
        t2 += ` · ${got} / ${c.target} plis`;
        prog = '<div class="prog">' + Array.from({ length: 13 }, (_, i) => `<i class="${i < got ? 'on' : ''} ${i < c.target ? 'need' : ''}"></i>`).join('') + '</div>';
      }
    }
    if (v.phase === 'trump') t2 = esc(nameOf(c.leader)) + (c.code === 'TROUR' ? ' (roi)' : ' (4ᵉ as)') + ' choisit l\'atout…';
    bn.innerHTML = `${box}<div><div class="t1">${suitHtml(c.label)}</div><div class="t2">${t2}</div>${prog}</div>`;
  }

  // ------------------------------------------------- journal (panneau de droite)
  let journalPref = store.get('whist.journal', null); // null : ouvert d'office sur grand écran
  const journalOn = () => true; // le journal et la discussion sont toujours affichés, de part et d'autre de la table
  // ------------------------------------------------------------ conversation vocale (WebRTC, d'un navigateur à l'autre)
  // Le son ne passe pas par le serveur : celui-ci ne transmet que les messages de mise en relation. Chaque paire de
  // joueurs au micro ouvert est reliée ; la place la plus basse fait l'offre.
  let rtcSeen = 0, micStream = null;
  const peers = {}; // place -> { pc, audio, pending: [] }
  const ICE = [{ urls: 'stun:stun.l.google.com:19302' }, { urls: 'stun:stun1.l.google.com:19302' }];
  // liaison en cours d'établissement (au plus 20 s ; au-delà on abandonne et on réessaiera au prochain état)
  const voiceBusy = () => Object.entries(peers).some(([s, p]) => {
    if (['connected', 'completed'].includes(p.pc.iceConnectionState)) return false;
    if (Date.now() - p.t > 20000) { voiceClose(+s); return false; }
    return true;
  });
  function voiceUi() {
    const humans = R ? R.seats.filter(st => st.type === 'human').length : 0;
    const b = $('#btnVoice');
    b.classList.remove('hidden'); // toujours là : seul face aux IA, il sert à tester son micro avec la jauge
    b.classList.toggle('on', !!micStream);
    b.title = micStream ? 'Micro ouvert : cliquer pour le couper' : 'Parler aux autres joueurs (micro)';
  }
  function peerFor(seat) {
    if (peers[seat]) return peers[seat];
    const pc = new RTCPeerConnection({ iceServers: ICE });
    const audio = new Audio(); audio.autoplay = true;
    const p = peers[seat] = { pc, audio, pending: [], t: Date.now() };
    micStream.getTracks().forEach(t => pc.addTrack(t, micStream));
    pc.ontrack = e => { audio.srcObject = e.streams[0]; audio.play().catch(() => { }); };
    pc.onicecandidate = e => { if (e.candidate) api('rtc', { to: seat, k: 'ice', d: e.candidate.toJSON() }).catch(() => { }); };
    pc.oniceconnectionstatechange = () => { if (pc.iceConnectionState === 'failed') { voiceClose(seat); toast('Liaison vocale impossible avec ' + nameOf(seat) + '.'); } };
    return p;
  }
  function voiceClose(seat) {
    const p = peers[seat]; if (!p) return;
    try { p.pc.close(); } catch { } p.audio.srcObject = null; delete peers[seat];
  }
  /** Après chaque état de la table : se relier aux joueurs au micro ouvert, se défaire de ceux qui l'ont fermé. */
  async function voiceSync() {
    voiceUi();
    if (!micStream || !R) return;
    for (let s = 0; s < 4; s++) {
      if (s === me()) continue;
      const on = R.seats[s] && R.seats[s].voice;
      if (!on) { voiceClose(s); continue; }
      if (!peers[s] && me() < s) { // la place la plus basse fait l'offre
        const p = peerFor(s);
        const o = await p.pc.createOffer(); await p.pc.setLocalDescription(o);
        api('rtc', { to: s, k: 'offer', d: { type: o.type, sdp: o.sdp } }).catch(() => { });
      }
    }
  }
  async function voiceSignals(list) {
    for (const m of list) {
      rtcSeen = Math.max(rtcSeen, m.id);
      if (!micStream) continue;
      try {
        if (m.k === 'offer') {
          voiceClose(m.from);
          const p = peerFor(m.from);
          await p.pc.setRemoteDescription(m.d);
          for (const c of p.pending.splice(0)) await p.pc.addIceCandidate(c);
          const a = await p.pc.createAnswer(); await p.pc.setLocalDescription(a);
          api('rtc', { to: m.from, k: 'answer', d: { type: a.type, sdp: a.sdp } }).catch(() => { });
        } else if (m.k === 'answer' && peers[m.from]) {
          await peers[m.from].pc.setRemoteDescription(m.d);
          for (const c of peers[m.from].pending.splice(0)) await peers[m.from].pc.addIceCandidate(c);
        } else if (m.k === 'ice' && peers[m.from]) {
          const p = peers[m.from];
          if (p.pc.remoteDescription) await p.pc.addIceCandidate(m.d); else p.pending.push(m.d);
        }
      } catch (e) { console.warn('voix', e); }
    }
  }
  async function voiceStart() {
    if (!navigator.mediaDevices || !window.RTCPeerConnection) { toast('Ce navigateur ne permet pas la conversation vocale.'); return; }
    try { micStream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } }); }
    catch { toast('Micro refusé ou indisponible.'); return; }
    micMeter(micStream);
    await api('rtc', { kind: 'voice', on: 1 }).catch(() => { });
    const seul = !R || R.seats.filter(st => st.type === 'human').length < 2;
    toast(seul ? 'Micro ouvert : la jauge montre le son capté (aucun autre joueur humain à cette table).' : 'Micro ouvert : les joueurs au micro ouvert vous entendent.');
    voiceUi(); setTimeout(poll, 60);
  }
  /** Jauge du micro : niveau du son réellement capté (et donc transmis), mis à jour à chaque image. */
  let meterRaf = 0;
  function micMeter(stream) {
    cancelAnimationFrame(meterRaf);
    const bar = $('#micLevel i');
    if (!stream) { $('#micLevel').classList.add('hidden'); bar.style.width = '0'; return; }
    try {
      actx = actx || new (window.AudioContext || window.webkitAudioContext)();
      if (actx.state === 'suspended') actx.resume();
      const an = actx.createAnalyser(); an.fftSize = 512;
      actx.createMediaStreamSource(stream).connect(an); // vers l'analyseur seulement : on ne s'entend pas soi-même
      const buf = new Uint8Array(an.fftSize);
      $('#micLevel').classList.remove('hidden');
      const step = () => {
        if (!micStream) return;
        an.getByteTimeDomainData(buf);
        let sum = 0; for (const x of buf) { const v = (x - 128) / 128; sum += v * v; }
        const lvl = Math.min(1, Math.sqrt(sum / buf.length) * 4); // voix normale vers la moitié de la jauge
        bar.style.width = Math.round(lvl * 100) + '%';
        bar.classList.toggle('hot', lvl > .9);
        meterRaf = requestAnimationFrame(step);
      };
      step();
    } catch { }
  }
  function voiceStop() {
    micMeter(null);
    Object.keys(peers).forEach(s => voiceClose(+s));
    if (micStream) { micStream.getTracks().forEach(t => t.stop()); micStream = null; if (S) api('rtc', { kind: 'voice', on: 0 }).catch(() => { }); }
    if (R) voiceUi();
  }

  // ------------------------------------------------------------ discussion de table
  let chatSeen = null; // n° du dernier message déjà affiché (null : pas encore chargé)
  function renderChat(r) {
    const msgs = r.chat || [];
    $('#jChat').classList.remove('hidden');
    const list = $('#chatList');
    const lastId = msgs.length ? msgs[msgs.length - 1].id : 0;
    if (list.dataset.last === String(lastId) && list.childElementCount) return;
    const atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 30;
    list.innerHTML = msgs.length
      ? msgs.map(m => `<div class="m${m.seat === me() ? ' me' : ''}"><b>${esc(m.name || nameOf(m.seat))}</b>${esc(m.text)}</div>`).join('')
      : '<div class="empty">Aucun message. Écrivez ici aux autres joueurs de la table.</div>';
    list.dataset.last = lastId;
    if (atBottom || chatSeen === null) list.scrollTop = list.scrollHeight;
    const fresh = chatSeen === null ? [] : msgs.filter(m => m.id > chatSeen && m.seat !== me());
    chatSeen = lastId;
    if (fresh.length) sfx('chat'); // petit signal à chaque message reçu
    // journal fermé : le message s'affiche un instant et le bouton du journal le signale
    if (fresh.length && false) {
      $('#btnLog').classList.add('unread');
      fresh.slice(-2).forEach(m => toast(`💬 <b>${esc(m.name)}</b> : ${esc(m.text)}`, 4500));
    }
  }
  async function sendChat(ev) {
    ev.preventDefault();
    const i = $('#chatIn'), t = i.value.trim();
    if (!t || !S) return;
    i.value = '';
    try { await api('act', { kind: 'chat', text: t }); sfx('chat'); setTimeout(poll, 60); } // signal aussi à l'envoi
    catch (e) { i.value = t; toast(e.status === 409 ? 'Un message par seconde au plus.' : (e.message || 'Message non envoyé')); }
  }

  /**
   * Mise en page : la partie se joue sur une table carrée, aussi grande que possible.
   * wide : barre et journal à gauche, discussion à droite ; side : un seul panneau à gauche (écran peu large) ;
   * tall : écran en hauteur (téléphone tenu droit) : barre en haut, table, puis journal et discussion côte à côte.
   */
  function layout() {
    const w = innerWidth, h = innerHeight, gm = $('#game'), r0 = document.documentElement.style;
    r0.removeProperty('--hand-w');
    let mode, bs, side = 0;
    const small = h < 520 || w < 600; // téléphone
    // téléphone : seulement tenu droit (en largeur, on demande de le tourner)
    document.getElementById('rotateMsg').classList.toggle('hidden', !(small && w > h));
    const phone = small && w <= h;
    if (small && w > h) { mode = 'side'; side = w - h; bs = h; }
    else if (phone) {
      // la main de Sud sort de la table : en dessous, sur deux rangées, des cartes assez grandes pour que huit tiennent sur la largeur
      mode = 'tall';
      const hw = Math.floor(Math.min(84, (w - 16) / (1 + 7 * .64)));
      r0.setProperty('--hand-w', hw + 'px');
      bs = Math.min(w, h - 50 - (hw * 1.4462 * 1.5 + 16) - 120);
    }
    // les panneaux prennent toute la place laissée par la table
    else if (w - h >= 440) { mode = 'wide'; side = Math.floor((w - h) / 2); bs = h; }
    else if (w - h >= 220) { mode = 'side'; side = w - h; bs = h; }
    else { mode = 'tall'; bs = Math.min(w, h - (w < 600 ? 50 : 56) - Math.max(150, h * .2)); }
    bs = Math.max(260, Math.floor(bs));
    // table encadrée : le cadre occupe le bord du plateau (plus fin sur un petit écran)
    const fr = document.documentElement.dataset.table === 'cadre' ? (bs < 600 ? .045 : .085) : 0;
    const inner = bs * (1 - 2 * fr);
    const cw = Math.round(Math.max(30, Math.min(116, inner * (bs < 600 ? .11 : .102))));
    const r = document.documentElement.style;
    r.setProperty('--fr', fr); r.setProperty('--bs', bs + 'px'); r.setProperty('--side', side + 'px'); r.setProperty('--card-w', cw + 'px');
    if (gm) {
      gm.dataset.layout = mode; gm.toggleAttribute('data-small', small); gm.toggleAttribute('data-phone', phone);
      // téléphone tenu droit : la main sous la table, l'encart du contrat en tête du journal
      const hz = $('#handZone'), bn = $('#banner');
      if (phone && hz.parentNode.id === 'board') gm.insertBefore(hz, $('#sideR'));
      if (!phone && hz.parentNode.id !== 'board') $('#board').insertBefore(hz, $('#panel'));
      if (phone && bn.parentNode.id !== 'journal') $('#journal').prepend(bn);
      if (!phone && bn.parentNode.id !== 'table') $('#table').prepend(bn);
    }
  }

  function applyJournal() {
    layout();
    const on = journalOn();
    if (on) $('#btnLog').classList.remove('unread');
    $('#journal').classList.toggle('hidden', !on);
    $('#game').classList.toggle('journal-open', on);
    $('#btnLog').classList.toggle('on', on);
  }
  function toggleJournal(force) {
    journalPref = typeof force === 'boolean' ? force : !journalOn();
    store.set('whist.journal', journalPref);
    applyJournal();
    $$('[data-tmode]').forEach(b => b.classList.toggle('on', b.dataset.tmode === trickMode));
    if (V && !animating) renderAll();
  }

  function renderJournal(v) {
    const h = (v.auction && v.auction.history) || [];
    // annonces : tableau à fine grille dorée, un joueur par ligne (nom sur une seule ligne)
    $('#jAuction').innerHTML = h.length ? '<table class="jauc">' + h.map(x => x.sys
      ? `<tr class="sys"><td colspan="2">${suitHtml(x.text)}</td></tr>`
      : `<tr><td class="nm">${esc(nameOf(x.seat))}</td><td>${suitHtml(x.text)}</td></tr>`).join('') + '</table>'
      : '<div class="l sys empty"><span>Aucune annonce</span></div>';
    const hist = (v.play && v.play.hist) || [];
    const cur = v.phase === 'playing' && v.play ? v.play.trick : [];
    const box = $('#jTricks');
    if (!hist.length && !cur.length) { box.innerHTML = '<div class="l sys"><span>Aucun pli joué</span></div>'; return; }
    let list = hist.map(t => ({ l: t.l, c: t.c, w: t.w }));
    if (cur.length) list.push({ l: cur[0].seat, c: cur.map(x => x.card), w: -1 });
    list = list.slice(-1); // seulement le dernier pli (ou le pli en cours), comme à une vraie table
    box.innerHTML = trickListHtml(list, {
      trump: v.contract ? v.contract.trump : -1, declarers: v.contract ? v.contract.declarers : [],
      isMis: v.contract && MIS_CODES.includes(v.contract.code), compact: true,
    });
    const j = $('#journal'); j.scrollTop = j.scrollHeight;
  }

  function renderScore(v) {
    const sb = $('#scorebar');
    sb.innerHTML = '';
    for (let k = 0; k < 4; k++) {
      const seat = (me() + k) % 4;
      const d = document.createElement('div');
      d.className = 'sc' + (seat === me() ? ' me' : '');
      d.innerHTML = `${esc((nameOf(seat) || '').slice(0, 8))}<b>${v.scores[seat]}</b>`;
      sb.appendChild(d);
    }
  }

  function optLabel(o) { return suitHtml(o.label); }
  /** Bili : le joueur doit-il encore choisir ses 4 cartes pour le donneur ? */
  function canBiliGive(v) { return v.phase === 'bili' && v.bili && me() !== v.dealer && !v.bili.given[me()]; }

  function renderPanel(v) {
    const p = $('#panel');
    if (v.phase === 'bidding' && v.options && v.actor === me()) {
      const key = 'bid-' + v.dealNo + '-' + (v.auction.history.length);
      if (p.dataset.key === key && !p.classList.contains('hidden')) return;
      p.dataset.key = key;
      const top = v.auction.top;
      const main = v.options.filter(o => o.group === 'main' || o.group === 'solo');
      const spec = v.options.filter(o => !['main', 'solo'].includes(o.group));
      const btn = o => `<button class="opt ${o.id === 'pass' ? 'pass' : ''} ${o.group !== 'main' && o.group !== 'solo' ? 'small' : ''}" data-id="${esc(o.id)}" data-desc="${esc(o.desc)}">${optLabel(o)}</button>`;
      const grp = (g, t) => { const l = spec.filter(o => o.group === g); return l.length ? `<div class="grp"><div class="opts">${l.map(btn).join('')}</div></div>` : ''; };
      // abondances et chelems : une ligne par contrat, un bouton par couleur
      const SUIT_BTN = { '3': '♥', '2': '♦', '1': '♣', '0': '♠', '-1': 'SA' };
      const grpSuits = (g, t) => {
        const l = spec.filter(o => o.group === g);
        if (!l.length) return '';
        const rows = [];
        for (const o of l) {
          const [, code, su] = o.id.split(':');
          let r = rows.find(x => x.code === code);
          if (!r) { r = { code, label: o.label.replace(/\s*(sans atout|[♥♦♣♠])$/, ''), opts: [] }; rows.push(r); }
          r.opts.push({ o, su });
        }
        return `<div class="grp">${rows.map(r => `<div class="srow-opt"><span class="sl">${esc(r.label)}</span><div class="opts">${r.opts.map(({ o, su }) =>
          `<button class="opt suit ${su === '-1' ? 'sa' : ''}" data-id="${esc(o.id)}" data-desc="${esc(o.label + ' — ' + o.desc)}" title="${esc(o.label)}">${suitHtml(SUIT_BTN[su])}</button>`).join('')}</div></div>`).join('')}</div>`;
      };
      const touch = matchMedia('(hover: none)').matches;
      // une ligne par type d'annonce, « Passer » toujours en haut à droite
      const levelOf = o => { const m = /\((\d+)(?: plis)?\)/.exec(o.label); return m ? m[1] : null; };
      const symOf = o => (o.label.match(/[♥♦♣♠]/) || [''])[0];
      const ob = (o, inner, cls = '') => `<button class="opt ${cls}" data-id="${esc(o.id)}" data-desc="${esc(o.desc)}" title="${esc(o.label)}">${inner}</button>`;
      const big = (o, sub) => ob(o, `<span class="big">${suitHtml(symOf(o))}</span><small>${sub}</small>`, 'suitbig');
      const props = main.filter(o => o.id.startsWith('prop:')).map(o => big(o, (levelOf(o) || 8) + ' plis'));
      const accs = main.filter(o => o.id.startsWith('acc:')).map(o => big(o, 'avec ' + esc(nameOf(+o.id.split(':')[1])) + ' · ' + (levelOf(o) || 8) + ' plis'));
      const solos = main.filter(o => o.id.startsWith('solo:')).map(o => big(o, o.id.split(':')[1] + ' plis seul'));
      const raises = main.filter(o => o.id.startsWith('raise:')).map(o => big(o, o.id.split(':')[1] + ' plis à deux'));
      const others = main.filter(o => o.id === 'keep' || o.id === 'wait' || o.id === 'blanc').map(o => ob(o, optLabel(o)));
      const pass = main.find(o => o.id === 'pass');
      const brow = (label, arr) => arr.length ? `<div class="brow"><div class="bl">${label}</div><div class="opts">${arr.join('')}</div></div>` : '';
      const rows = brow('Proposer', props) + brow('Emballer', accs) + brow('Monter', raises) + brow('Jouer seul', solos) + brow('Autres choix', others);
      const trouSeat = v.auction.trou;
      const royal = v.auction.trouCode === 'TROUR';
      const trouNote = trouSeat >= 0 && top && /^Trou/.test(top.label)
        ? `<div class="cur trou-note">${trouSeat === me()
          ? (royal ? 'Vous avez les 4 as : le trou royal est annoncé d\'office. « Jouer le trou royal » le confirme ; vous pouvez aussi annoncer plus haut.'
            : 'Vous avez 3 as : le trou est annoncé d\'office. « Jouer le trou » le confirme ; vous pouvez aussi annoncer plus haut.')
          : esc(nameOf(trouSeat)) + (royal ? ' a les 4 as (trou royal) : passez pour jouer le trou royal, ou annoncez plus haut.' : ' a 3 as (trou) : passez pour jouer le trou, ou annoncez plus haut.')}</div>` : '';
      p.innerHTML = `<div class="panel-row"><h3>À vous de parler</h3>${pass ? ob(pass, esc(pass.label), 'pass' + (pass.label !== 'Passer' ? ' trou' : '')) : ''}</div>${trouNote}
        <div class="cur">${top ? 'Annonce la plus forte : <b>' + suitHtml(top.label) + '</b>' + (top.seats.length ? ' (' + esc(top.seats.map(nameOf).join(' & ')) + ')' : '') : 'Aucune annonce pour l\'instant.'}</div>
        ${rows || '<div class="cur">Aucune proposition possible : passez ou choisissez un contrat spécial.</div>'}
        ${spec.length ? `<div class="spec"><div class="spec-t">Contrats spéciaux <small>seul contre les trois autres</small></div>${grp('mis', 'Misères')}${grpSuits('ab', 'Abondances')}${grpSuits('slam', 'Chelems')}</div>` : ''}
        <div class="desc">${touch ? 'Les règles et le détail des annonces sont dans le menu.' : 'Survolez une annonce pour voir son explication.'}</div>`;
      $$('.opt', p).forEach(b => {
        b.addEventListener('click', () => doBid(b.dataset.id));
        const d = () => { $('.desc', p).textContent = b.dataset.desc || ''; };
        b.addEventListener('mouseenter', d); b.addEventListener('focus', d);
      });
      p.classList.remove('hidden');
      return;
    }
    if (canBiliGive(v)) {
      const key = 'bili-' + v.dealNo + '-' + [...biliSel].join(',');
      if (p.dataset.key === key && !p.classList.contains('hidden')) return;
      p.dataset.key = key;
      const n = biliSel.size;
      p.innerHTML = `<h3>Bili : donnez 4 cartes à ${esc(nameOf(v.dealer))}</h3>
        <div class="cur">Cliquez sur 4 cartes de votre main (${n} / 4), puis validez. ${esc(nameOf(v.dealer))} n'a reçu qu'une carte et complète sa main avec les vôtres.</div>
        <div class="opts"><button class="opt" id="biliGo" ${n === 4 ? '' : 'disabled'}>Donner ces 4 cartes</button></div>`;
      $('#biliGo', p).addEventListener('click', async () => {
        if (biliSel.size !== 4) return;
        const cards = [...biliSel];
        p.classList.add('hidden');
        if (await doAct({ kind: 'bili', cards })) biliSel = new Set();
        else { p.dataset.key = ''; renderPanel(V); }
      });
      p.classList.remove('hidden');
      return;
    }
    if (v.phase === 'trump' && v.contract && v.contract.leader === me()) {
      const key = 'trump-' + v.dealNo;
      if (p.dataset.key === key && !p.classList.contains('hidden')) return;
      p.dataset.key = key;
      const royal = v.contract.code === 'TROUR';
      p.innerHTML = `<h3>${royal ? 'Trou royal : vous avez le roi qui bouche' : 'Trou : vous avez le 4ᵉ as'}</h3><div class="cur">Vous êtes le partenaire de ${esc(nameOf(v.contract.declarers[0]))}. Choisissez l'atout, puis entamez. Objectif : ${royal ? 10 : 9} plis à deux.</div>
        <div class="opts">${[3, 2, 1, 0].map(s => `<button class="opt" data-suit="${s}" style="font-size:22px;padding:8px 22px"><span class="${isRed(s) ? 's-r' : 's-b'}">${SYM[s]}</span> <span style="font-size:15px">${SUIT_NAME[s]}</span></button>`).join('')}</div>`;
      $$('.opt', p).forEach(b => b.addEventListener('click', () => doAct({ kind: 'trump', suit: +b.dataset.suit })));
      p.classList.remove('hidden');
      return;
    }
    p.classList.add('hidden');
    p.dataset.key = '';
  }

  function renderResult(v) {
    if (v.phase !== 'end' || !v.result) { closeModal('m-result'); return; }
    const r = v.result;
    if (resultShownFor !== v.dealNo) {
      resultShownFor = v.dealNo;
      const mine = r.deltas[me()];
      if (mine) sfx(mine > 0 ? 'win' : 'lose');
    }
    const mis = ['Petite misère', 'Piccolissimo', 'Piccolo', 'Grande misère', 'Grande misère sur table'].includes(r.label);
    const names = r.declarers.map(nameOf).join(' & ');
    const got = r.declarers.reduce((s, d) => s + r.tricks[d], 0);
    let detail = '';
    if (mis) detail = r.declarers.map(d => `${esc(nameOf(d))} : ${r.tricks[d]} pli${r.tricks[d] > 1 ? 's' : ''} ${r.success[d] ? '✓' : '✗'}`).join(' · ');
    else detail = `${esc(names)} : ${got} pli${got > 1 ? 's' : ''}`;
    let rows = '';
    for (let k = 0; k < 4; k++) {
      const s = (me() + k) % 4, d = r.deltas[s];
      rows += `<tr><td>${esc(nameOf(s))}${r.declarers.includes(s) ? ' ★' : ''}</td><td>${r.tricks[s]}</td><td class="${d > 0 ? 'pos' : d < 0 ? 'neg' : ''}">${d > 0 ? '+' : ''}${d}</td><td><b>${v.scores[s]}</b></td></tr>`;
    }
    $('#resultBody').innerHTML = `<div class="result-head"><div class="big ${r.ok ? 'ok' : 'ko'}">${r.ok ? '✓' : '✗'}</div>
      <div><h2 style="margin:0">${r.ok ? 'Contrat réussi' : 'Contrat perdu'}</h2><div>${suitHtml(r.label)} · ${detail}</div></div></div>
      ${r.early ? '<p style="opacity:.75;font-size:14px">Le résultat étant acquis, la donne a été arrêtée.</p>' : ''}
      <table class="pts"><tr><th>Joueur</th><th>Plis</th><th>Donne</th><th>Total</th></tr>${rows}</table>`;
    const ready = v.ready && v.ready[me()];
    const nb = $('#btnNext');
    nb.disabled = !!ready;
    nb.textContent = ready ? 'En attente des autres joueurs…' : 'Donne suivante ▶';
    openModal('m-result');
  }

  // ------------------------------------------------------------- actions
  async function doAct(data) {
    if (busy) return false;
    busy = true;
    try {
      await api('act', data);
      setTimeout(poll, 60);
      return true;
    } catch (e) {
      toast(e.message || 'Action impossible');
      return false;
    } finally { busy = false; }
  }

  async function doBid(id) {
    $('#panel').classList.add('hidden');
    const ok = await doAct({ kind: 'bid', id });
    if (!ok) { $('#panel').dataset.key = ''; renderPanel(V); }
  }

  async function onCardClick(c) {
    if (!V || busy) return;
    if (canBiliGive(V)) {
      // bili : on choisit (ou on retire) une carte ; 4 au plus
      if (biliSel.has(c)) biliSel.delete(c);
      else if (biliSel.size < 4) biliSel.add(c);
      else { toast('Vous avez déjà choisi 4 cartes : cliquez sur l\'une d\'elles pour la retirer.'); return; }
      renderHand(V); renderPanel(V);
      return;
    }
    if (V.phase === 'discard' && V.discarded && !V.discarded[me()]) {
      const el = $(`#hand .card[data-card="${c}"]`);
      if (el) el.animate([{ transform: el.style.transform }, { transform: 'translateY(-80px)', opacity: 0 }], { duration: 300, fill: 'forwards' });
      await doAct({ kind: 'discard', card: c });
      return;
    }
    if (V.phase !== 'playing' || V.actor !== me() || !(V.legal || []).includes(c)) {
      if (V.phase === 'playing' && V.actor === me()) toast('Vous devez fournir la couleur demandée.');
      return;
    }
    // coup optimiste : la carte part tout de suite au centre
    const el = $(`#hand .card[data-card="${c}"]`);
    const slot = slotEl(0);
    promptEl().innerHTML = '';
    V = Object.assign({}, V, { actor: -1, legal: [], hand: V.hand.filter(x => x !== c) });
    if (el) {
      const r = el.getBoundingClientRect();
      el.remove();
      sfx('play');
      slot.dataset.card = c;
      const [to, r1] = slotTarget(0, c);
      fly(c, false, r, to, 240, { r1 }).then(f => { if (slot.dataset.card === String(c)) setSlot(0, c); f.remove(); });
    }
    renderHand(V);
    renderSeats(V);
    const ok = await doAct({ kind: 'play', card: c });
    if (!ok) { clearSlots(); version = 0; poll(); }
  }

  // ------------------------------------------------------------- modales
  function openModal(id) { $('#' + id).classList.remove('hidden'); }
  function closeModal(id) { $('#' + id).classList.add('hidden'); }
  /** Demande de confirmation dans la page (les boîtes du navigateur restent cachées en plein écran). */
  function askConfirm(text, yes = 'Confirmer') {
    return new Promise(done => {
      const m = $('#m-confirm');
      $('#confirmMsg').textContent = text;
      $('#confirmYes').textContent = yes;
      const end = ok => { m.classList.add('hidden'); m.removeEventListener('click', onBg); document.removeEventListener('keydown', onKey, true); done(ok); };
      const onBg = e => { if (e.target === m) end(false); };
      const onKey = e => { if (e.key === 'Escape') { e.stopPropagation(); end(false); } };
      $('#confirmYes').onclick = () => end(true);
      $('#confirmNo').onclick = () => end(false);
      m.addEventListener('click', onBg);
      document.addEventListener('keydown', onKey, true);
      m.classList.remove('hidden');
      $('#confirmNo').focus();
    });
  }
  function closeModals() { $$('.modal').forEach(m => { if (m.id !== 'm-result') m.classList.add('hidden'); }); }

  function openScores() {
    if (!V || !R) return;
    const h = V.history || [];
    const head = [0, 1, 2, 3].map(s => `<th>${esc(nameOf(s))}</th>`).join('');
    let rows = h.map(x => `<tr><td>${x.no}</td><td style="text-align:left">${suitHtml(x.label)}<br><small style="opacity:.7">${esc(x.declarers.map(nameOf).join(' & '))} · ${x.ok ? 'réussi' : 'perdu'}</small></td>` +
      [0, 1, 2, 3].map(s => { const d = x.deltas[s]; return `<td><span class="${d > 0 ? 'pos' : d < 0 ? 'neg' : ''}">${d > 0 ? '+' : ''}${d}</span><br><small style="opacity:.7">${x.scores[s]}</small></td>`; }).join('') +
      `<td><button class="btn small-btn" data-deal="${x.no}">Revoir</button></td></tr>`).reverse().join('');
    if (!rows) rows = `<tr><td colspan="7" style="text-align:center;opacity:.7">Aucune donne terminée pour l'instant.</td></tr>`;
    $('#scoresBody').innerHTML = `<table class="pts"><tr><th>N°</th><th style="text-align:left">Contrat</th>${head}<th></th></tr>
      <tr><td></td><td style="text-align:left"><b>Total</b></td>${[0, 1, 2, 3].map(s => `<td><b>${V.scores[s]}</b></td>`).join('')}<td></td></tr>${rows}</table>`;
    openModal('m-scores');
  }

  // ------------------------------------------------- visionneuse de donne
  const RANK_TXT = ['2', '3', '4', '5', '6', '7', '8', '9', '10', 'V', 'D', 'R', 'A'];
  const chip = (c, cls = '') => `<span class="cc ${isRed(Math.floor(c / 13)) ? 'r' : 'b'} ${cls}" title="${cardName(c)}">${RANK_TXT[c % 13]}${SYM[Math.floor(c / 13)]}</span>`;
  const miniCard = (c, cls = '') => `<div class="card jc ${cls}" title="${cardName(c)}"><img src="${cardSrc(c)}" alt="${cardName(c)}"></div>`;
  let trickMode = store.get('whist.trickmode', 'cards');
  const trickModeBtns = () => `<span class="seg"><button class="${trickMode === 'cards' ? 'on' : ''}" data-tmode="cards">Cartes</button><button class="${trickMode === 'text' ? 'on' : ''}" data-tmode="text">Texte</button></span>`;
  /** Liste des plis, chaque pli dans l'ordre où les cartes ont été jouées (l'entame en premier). */
  function trickListHtml(tricks, o) {
    let cum = 0;
    const items = tricks.map((t, i) => {
      const led = Math.floor(t.c[0] / 13);
      if (t.w >= 0 && o.declarers.includes(t.w)) cum++;
      const cells = t.c.map((c, j) => {
        const s = (t.l + j) % 4, su = Math.floor(c / 13);
        const cls = [s === t.w ? 'win' : '', su !== led ? (su === o.trump ? 'ruff' : 'off') : ''].join(' ');
        return trickMode === 'text'
          ? `<span class="tt"><b>${esc(nameOf(s))}</b>${chip(c, cls)}</span>`
          : `<div class="tkc ${cls}">${miniCard(c, cls)}<span class="who">${esc(nameOf(s))}</span></div>`;
      }).join(trickMode === 'text' ? '<span class="arr">›</span>' : '');
      const w = t.w >= 0
        ? `<div class="tk-w"><b>${esc(nameOf(t.w))}</b>${o.isMis ? '' : `<small>${o.compact ? '' : 'camp déclarant : '}${cum}</small>`}</div>`
        : '<div class="tk-w"><small>en cours</small></div>';
      return `<div class="tk ${trickMode} ${t.w < 0 ? 'cur' : ''}"><div class="tk-n">${i + 1}</div><div class="tk-c">${cells}</div>${w}</div>`;
    }).join('');
    return `<div class="tklist ${o.two ? 'two' : ''}" style="--rows:${Math.ceil(tricks.length / 2)}">${items}</div>`;
  }
  let dealCache = null, dealTab = 'hands';
  const bigScreen = () => innerWidth >= 1280 && innerHeight >= 700;
  const dealMode = () => store.get('whist.dealmode', null) || (bigScreen() ? 'cards' : 'text');

  async function openDeal(no) {
    try {
      const { deal } = await api('deal', { no });
      dealCache = deal; dealTab = 'hands';
      renderDeal();
      openModal('m-deal');
    } catch (e) { toast(e.message); }
  }

  function renderDeal() {
    if (!dealCache) return;
    dealCtx = dealCache.names ? { names: dealCache.names, me: dealCache.me || 0 } : null;
    try { renderDealInner(); } finally { dealCtx = null; }
  }
  function renderDealInner() {
    const d = dealCache;
    const played = new Set();
    d.tricks.forEach(t => t.c.forEach(c => played.add(c)));
    const disc = new Set((d.discards || []).filter(x => x !== null && x !== undefined));
    const isMis = MIS_CODES.includes(d.code);
    const order = [0, 3, 1, 2]; // même ordre que la main en jeu
    const mode = dealTab === 'hands' ? dealMode() : 'text';
    const handBox = (seat, area) => {
      const h = d.hands[seat];
      const rows = order.map(su => {
        const cs = h.filter(c => Math.floor(c / 13) === su).sort((a, b) => b - a);
        const rk = cs.length ? cs.map(c => {
          const cls = disc.has(c) ? 'disc' : (!played.has(c) ? 'np' : '');
          const t = cardName(c) + (disc.has(c) ? ' (écartée)' : !played.has(c) ? ' (non jouée)' : '');
          return `<span class="rk ${cls}" title="${t}">${RANK_TXT[c % 13]}</span>`;
        }).join('') : '<span class="void">—</span>';
        return `<div class="hrow ${su === d.trump ? 'trump' : ''}"><span class="sy ${isRed(su) ? 'r' : 'b'}">${SYM[su]}</span><span class="rks">${rk}</span></div>`;
      }).join('');
      const decl = d.declarers.includes(seat);
      return `<div class="hbox ${decl ? 'decl' : ''}" style="grid-area:${area}">
        <div class="hname"><span>${esc(nameOf(seat))}${decl ? ' ★' : ''}${seat === d.dealer ? ' <small class="dl">donneur</small>' : ''}</span><span class="hw">${d.won[seat]} pli${d.won[seat] > 1 ? 's' : ''}</span></div>${rows}</div>`;
    };
    // mode « cartes » : une couleur par ligne, cartes entières
    const handCards = (seat, area) => {
      const h = d.hands[seat];
      const rows = order.map(su => {
        const cs = h.filter(c => Math.floor(c / 13) === su).sort((a, b) => b - a);
        const imgs = cs.length ? cs.map(c => {
          const cls = disc.has(c) ? 'disc' : (!played.has(c) ? 'np' : '');
          const t = cardName(c) + (disc.has(c) ? ' (écartée)' : !played.has(c) ? ' (non jouée)' : '');
          return `<div class="card ${cls}" title="${t}"><img src="${cardSrc(c)}" alt="${t}"></div>`;
        }).join('') : '<span class="void">—</span>';
        return `<div class="srow ${su === d.trump ? 'trump' : ''}"><span class="sy ${isRed(su) ? 'r' : 'b'}">${SYM[su]}</span><div class="sg">${imgs}</div></div>`;
      }).join('');
      const decl = d.declarers.includes(seat);
      return `<div class="hbox cards ${decl ? 'decl' : ''}" style="grid-area:${area}">
        <div class="hname"><span>${esc(nameOf(seat))}${decl ? ' ★' : ''}${seat === d.dealer ? ' <small class="dl">donneur</small>' : ''}</span><span class="hw">${d.won[seat]} pli${d.won[seat] > 1 ? 's' : ''}</span></div>${rows}</div>`;
    };
    const areas = ['bottom', 'left', 'top', 'right'];
    const anyNp = d.hands.some(h => h.some(c => !played.has(c) && !disc.has(c)));
    const got = d.declarers.reduce((a, s) => a + d.won[s], 0);
    const center = `<div class="dg-center">
        <div class="dg-trump ${d.trump >= 0 ? (isRed(d.trump) ? 'r' : 'b') : 'na'}">${d.trump >= 0 ? SYM[d.trump] : 'SA'}</div>
        <div class="dg-label">${suitHtml(d.label)}</div>
        <div class="dg-res ${d.ok ? 'ok' : 'ko'}">${d.ok ? '✓ Réussi' : '✗ Perdu'}${isMis ? '' : ` · ${got} / ${d.target} plis`}</div></div>`;
    let body = '';
    if (dealTab === 'hands') {
      const leg = ['★ déclarant'];
      if (d.trump >= 0) leg.push("la ligne d'atout est surlignée");
      if (disc.size) leg.push(mode === 'cards' ? 'carte grisée = carte écartée' : '<span class="rk disc">barré</span> = carte écartée');
      if (anyNp) leg.push(mode === 'cards' ? 'carte entourée d\'or = non jouée (donne arrêtée)' : '<span class="rk np">souligné</span> = carte non jouée (donne arrêtée)');
      if (mode === 'cards') {
        // Disposition en quinconce : Ouest et Est décalés d'une demi-hauteur entre Nord et Sud,
        // la hauteur totale vaut donc deux mains. Taille des cartes : la plus grande qui tient
        // en hauteur (2 mains de 4 lignes) et en largeur (la plus longue couleur dans un tiers).
        const modalW = Math.min(1400, innerWidth - 32) - 50;
        const handH = (innerHeight - 32 - 48 - 170) / 2;
        const wH = ((handH - 52) / 4 - 8) / 1.4462;
        const longest = Math.max(5, ...d.hands.map(h => Math.max(...[0, 1, 2, 3].map(su => h.filter(c => Math.floor(c / 13) === su).length))));
        const wW = ((modalW - 32) / 3 - 62) / longest - 3;
        const dcw = Math.max(30, Math.min(64, Math.floor(Math.min(wH, wW))));
        body = `<div class="dg-info"><div class="dg-trump sm ${d.trump >= 0 ? (isRed(d.trump) ? 'r' : 'b') : 'na'}">${d.trump >= 0 ? SYM[d.trump] : 'SA'}</div>
            <div><div class="dg-label">${suitHtml(d.label)}</div><div class="dg-res ${d.ok ? 'ok' : 'ko'}">${d.ok ? '✓ Réussi' : '✗ Perdu'}${isMis ? '' : ` · ${got} / ${d.target} plis`}</div></div></div>
          <div class="diagram3" style="--dcw:${dcw}px">${[0, 1, 2, 3].map(k => handCards((me() + k) % 4, areas[k])).join('')}</div>
          <p class="legend">${leg.join(' · ')}</p>`;
      } else {
        body = `<div class="diagram">${[0, 1, 2, 3].map(k => handBox((me() + k) % 4, areas[k])).join('')}${center}</div>
          <p class="legend">${leg.join(' · ')}</p>`;
      }
    } else if (dealTab === 'tricks') {
      body = `<div class="tk-tools">${trickModeBtns()}<span class="tk-note">Cartes dans l'ordre du jeu, l'entame en premier.</span></div>
        ${trickListHtml(d.tricks, { trump: d.trump, declarers: d.declarers, isMis, two: innerWidth >= 980 })}
        <p class="legend"><span class="lg win"></span> gagnante · <span class="lg ruff"></span> coupe · <span class="lg off"></span> défausse</p>`;
    } else {
      body = `<div class="auc">${(d.auction || []).map(a => `<div class="al"><b>${esc(nameOf(a.seat))}</b><span>${suitHtml(a.text)}</span></div>`).join('') || '<p>Aucune annonce.</p>'}</div>`;
    }
    const tabs = [['hands', 'Les mains'], ['tricks', 'Les plis'], ['auction', 'Les annonces']];
    $('#dealBody').innerHTML = `<h2>Donne n° ${d.no}</h2>
      <div class="tabs">${tabs.map(([k, l]) => `<button class="tab ${dealTab === k ? 'on' : ''}" data-dtab="${k}">${l}</button>`).join('')}
      ${dealTab === 'hands' ? `<span class="tabs-sep"></span><button class="tab ${mode === 'cards' ? 'on' : ''}" data-dmode="cards">Cartes</button><button class="tab ${mode === 'text' ? 'on' : ''}" data-dmode="text">Texte</button>` : ''}</div>${body}`;
    $('#m-deal .box').classList.toggle('xwide', mode === 'cards');
  }

  function openLast() {
    const last = V && V.play && V.play.last;
    if (!last) { toast('Aucun pli n\'a encore été joué.'); return; }
    $('#lastBody').innerHTML = `<div class="last-trick">${last.trick.map(t => `<div class="lt ${t.seat === last.winner ? 'w' : ''}"><div class="card"><img src="${cardSrc(t.card)}" alt=""></div>${esc(nameOf(t.seat))}</div>`).join('')}</div>
      <p style="text-align:center">Pli remporté par <b>${esc(nameOf(last.winner))}</b></p>`;
    openModal('m-last');
  }

  // --------------------------------------------------------------- salon
  function renderLobby() {
    $('#lobbyCode').textContent = R.code;
    const host = R.seat === R.host;
    const list = $('#seatList');
    list.innerHTML = '';
    R.seats.forEach((s, i) => {
      const row = document.createElement('div'); row.className = 'seat-row';
      const label = s.type === 'open' ? '<i style="opacity:.6">Place libre</i>' : esc(s.name);
      const tag = [i === R.host ? 'Hôte' : '', s.type === 'bot' ? 'Intelligence artificielle' : '', i === R.seat ? 'vous' : ''].filter(Boolean).join(' · ');
      let btn = '';
      if (host && i !== R.seat) {
        if (s.type === 'open') btn = `<button class="btn" data-seat="${i}" data-k="seat">Mettre une IA</button>`;
        else if (s.type === 'bot') btn = `<button class="btn" data-seat="${i}" data-k="seat">Libérer</button>`;
        else btn = `<button class="btn" data-seat="${i}" data-k="kick">Remplacer par l'IA</button>`;
      }
      row.innerHTML = `<div class="av">${s.type === 'bot' ? '🤖' : s.type === 'open' ? '·' : esc(s.name[0] || '?')}</div><div class="nm">${label}<small>${tag}</small></div>${btn}`;
      list.appendChild(row);
    });
    $$('button[data-seat]', list).forEach(b => b.addEventListener('click', () => doAct({ kind: b.dataset.k, seat: +b.dataset.seat })));
    $('#hostSettings').classList.toggle('hidden', !host);
    $('#btnStart').classList.toggle('hidden', !host);
    $('#lobbyWait').classList.toggle('hidden', host);
    $('#lSpeed').value = R.speed;
    $('#lStyle').value = R.style || 'audacieuse';
  }

  function inviteLink() { return location.origin + location.pathname + '?t=' + (S ? S.code : ''); }
  async function copyInvite() {
    const link = inviteLink();
    try { await navigator.clipboard.writeText(link); toast('Lien copié : ' + link, 3000); }
    catch { prompt('Copiez ce lien :', link); }
  }

  // ------------------------------------------------------------- accueil
  function myName() {
    const n = $('#name').value.trim();
    store.set('whist.name', n);
    return n; // vide : le serveur nomme l'hôte « Sud »
  }

  // ------------------------------------------------------------ plein écran
  // demandé au lancement d'une partie (clic du joueur) ; le bouton de la barre l'active ou le quitte
  let fullPref = store.get('whist.full', true);
  const canFull = () => !!document.documentElement.requestFullscreen;
  function goFull() {
    if (!fullPref || !canFull() || document.fullscreenElement) return;
    document.documentElement.requestFullscreen({ navigationUI: 'hide' }).catch(() => { });
  }
  function toggleFull() {
    if (document.fullscreenElement) { fullPref = false; document.exitFullscreen().catch(() => { }); }
    else { fullPref = true; goFull(); }
    store.set('whist.full', fullPref);
  }

  async function create(mode) {
    goFull(); audioInit();
    $('#homeErr').textContent = '';
    try {
      const r = await api('create', { mode, name: myName(), speed: store.get('whist.speed', 'normal'), style: store.get('whist.style', 'audacieuse'), melange: store.get('whist.melange', ''), opts: store.get('whist.opts', {}) });
      setSession({ code: r.code, token: r.token, seat: r.seat });
      history.replaceState(null, '', location.pathname);
      poll();
    } catch (e) { $('#homeErr').textContent = e.message; }
  }

  async function join(code) {
    goFull(); audioInit();
    $('#homeErr').textContent = '';
    code = (code || '').trim().toUpperCase();
    if (!/^[A-Z2-9]{5}$/.test(code)) { $('#homeErr').textContent = 'Le code comporte 5 caractères.'; return; }
    try {
      const prev = S && S.code === code ? S.token : tokenFor(code);
      const r = await api('join', { code, name: myName(), token: prev });
      setSession({ code: r.code, token: r.token, seat: r.seat });
      history.replaceState(null, '', location.pathname);
      poll();
    } catch (e) { $('#homeErr').textContent = e.message; }
  }

  // ------------------------------------------------------------ liaisons
  function bind() {
    $('#name').value = store.get('whist.name', '') || '';
    $('#btnSolo').addEventListener('click', () => create('solo'));
    $('#btnFriends').addEventListener('click', () => create('friends'));
    $('#btnJoin').addEventListener('click', () => join($('#joinCode').value));
    $('#joinCode').addEventListener('keydown', e => { if (e.key === 'Enter') join($('#joinCode').value); });
    $('#btnCopy').addEventListener('click', copyInvite);
    $('#btnInvite').addEventListener('click', copyInvite);
    $('#btnStart').addEventListener('click', () => doAct({ kind: 'start' }));
    $$('.table-select').forEach(sel => sel.addEventListener('change', () => setTable(sel.value)));
    $$('.assist-select').forEach(sel => sel.addEventListener('change', () => setAssist(sel.value === '1')));
    setAssist(store.get('whist.assist', false));
    setTable(store.get('whist.table', 'feutre-uni'));
    $$('#lobby select, #m-options select:not([data-tiles])').forEach(segify);
    $('#lSpeed').addEventListener('change', e => doAct({ kind: 'settings', speed: e.target.value }));
    const inTable = () => !!(S && R && R.seat === R.host);
    $('#optSpeed').addEventListener('change', e => { store.set('whist.speed', e.target.value); if (inTable()) doAct({ kind: 'settings', speed: e.target.value }); });
    $('#optStyle').addEventListener('change', e => { store.set('whist.style', e.target.value); if (inTable()) doAct({ kind: 'settings', style: e.target.value }); });
    $('#optMelange').addEventListener('change', e => { store.set('whist.melange', e.target.value); if (inTable()) doAct({ kind: 'settings', melange: e.target.value }); });
    // règles optionnelles : gardées pour les prochaines parties, appliquées à la table en cours par l'hôte (dès la donne suivante)
    const readOpts = () => ({ piccolissimo: $('#optPcsm').value === '1', trouRoyal: $('#optRoyal').value === '1', jeuBlanc: $('#optBlanc').value === '1', passe: $('#optPasse').value });
    $$('#optPcsm, #optRoyal, #optBlanc, #optPasse').forEach(sel => sel.addEventListener('change', () => {
      const o = readOpts();
      store.set('whist.opts', o);
      if (inTable()) doAct({ kind: 'settings', opts: o });
    }));
    $$('.back-select').forEach(sel => { sel.value = backColor; sel.addEventListener('change', () => setBack(sel.value)); });
    $$('select[data-tiles]').forEach(tilify);
    $('#lStyle').addEventListener('change', e => doAct({ kind: 'settings', style: e.target.value }));

    // panaché : en quittant la table, on découvre le style de chaque IA
    const showStyles = l => {
      $('#infoTitle').textContent = 'Le style de chaque IA';
      $('#infoBody').innerHTML = '<div class="auc">' + l.map(x => `<div class="al"><b>${esc(x.name)}</b><span>${x.style === 'prudente' ? 'Prudente' : 'Audacieuse'}</span></div>`).join('') + '</div>';
      openModal('m-info');
    };
    const leave = async () => {
      voiceStop();
      let r = null;
      try { r = await api('leave'); } catch { }
      clearSession(); toHome('');
      if (r && r.styles && r.styles.length) showStyles(r.styles);
    };
    $('#btnStyles').addEventListener('click', async () => {
      if (!(await askConfirm('Dévoiler le style de chaque IA ? Le secret du panaché sera levé pour vous.', 'Dévoiler'))) return;
      try { const r = await api('styles'); closeModals(); showStyles(r.styles || []); } catch (e) { toast(e.message || 'Impossible pour le moment'); }
    });
    $('#btnLeaveLobby').addEventListener('click', leave);
    $('#btnQuit').addEventListener('click', async () => { if (await askConfirm('Quitter la table ? Une IA prendra votre place.', 'Quitter')) leave(); });
    // fin de donne : quitter plutôt que lancer la suivante
    $('#btnResQuit').addEventListener('click', async () => { if (await askConfirm('Quitter la table et revenir à l\'accueil ?', 'Quitter')) { closeModal('m-result'); leave(); } });
    $('#btnMenu').addEventListener('click', () => {
      $('#btnStyles').classList.toggle('hidden', !(R && R.style === 'mixte'));
      if (R) $('#inviteCode').textContent = 'Code : ' + R.code;
      $('#menuInfo').textContent = R ? `Table ${R.code} · donne n° ${V ? V.dealNo : '-'}` : '';
      openModal('m-menu');
    });
    $('#scorebar').addEventListener('click', openScores);
    $('#btnLast').addEventListener('click', openLast);
    $('#btnLog').addEventListener('click', () => toggleJournal());
    $('#btnJournalClose').addEventListener('click', () => toggleJournal(false));
    $('#game').addEventListener('pointerdown', audioInit);
    if (canFull()) {
      $('#btnFull').addEventListener('click', toggleFull);
      document.addEventListener('fullscreenchange', () => $('#btnFull').classList.toggle('on', !!document.fullscreenElement));
      // partie reprise ou rejointe par un lien : le plein écran attend le premier clic sur la table
      $('#game').addEventListener('pointerdown', goFull);
    } else $('#btnFull').classList.add('hidden');
    $('#chatForm').addEventListener('submit', sendChat);
    $('#btnVoice').addEventListener('click', () => { if (micStream) voiceStop(); else voiceStart(); });
    applyJournal();
    const snd = () => { $('#btnSound').style.opacity = sound ? 1 : .45; $('#btnSound').title = sound ? 'Son activé' : 'Son coupé'; };
    snd();
    $$('.deck-select').forEach(sel => {
      sel.value = deck;
      sel.addEventListener('change', () => setDeck(sel.value));
    });
    $('#btnSound').addEventListener('click', () => { sound = !sound; store.set('whist.sound', sound); snd(); if (sound) sfx('turn'); });
    $('#btnNext').addEventListener('click', async () => { $('#btnNext').disabled = true; await doAct({ kind: 'ready' }); });
    $('#btnHands').addEventListener('click', () => { if (V) openDeal(V.dealNo); });
    document.addEventListener('click', e => {
      const tm = e.target.closest('[data-tmode]');
      if (tm) { trickMode = tm.dataset.tmode; store.set('whist.trickmode', trickMode); if (V) renderJournal(V); if (!$('#m-deal').classList.contains('hidden')) renderDeal(); $$('[data-tmode]').forEach(b => b.classList.toggle('on', b.dataset.tmode === trickMode)); return; }
      const dm = e.target.closest('[data-dmode]');
      if (dm) { store.set('whist.dealmode', dm.dataset.dmode); renderDeal(); return; }
      const dt = e.target.closest('[data-dtab]');
      if (dt) { dealTab = dt.dataset.dtab; renderDeal(); return; }
      const dd = e.target.closest('[data-deal]');
      if (dd) { openDeal(+dd.dataset.deal); return; }
      const o = e.target.closest('[data-open]');
      if (o) {
        const id = o.dataset.open;
        if (id === 'scores') { closeModals(); openScores(); } else if (id === 'options') { closeModals(); openOptions(); } else { closeModals(); openModal('m-' + id); }
        return;
      }
      if (e.target.closest('[data-close]') || (e.target.classList.contains('modal') && e.target.id !== 'm-result')) {
        const m = e.target.closest('.modal'); if (m) m.classList.add('hidden');
      }
    });
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape') closeModals();
      // débogage : Ctrl+Maj+R montre les mains des quatre joueurs (seulement seul face aux IA)
      if (e.ctrlKey && e.shiftKey && e.code === 'KeyR' && S) {
        e.preventDefault();
        reveal = !reveal;
        if (reveal && R && R.seats.some((st, i) => i !== me() && st.type !== 'bot')) { reveal = false; toast('Mains visibles seulement quand vous jouez seul contre les IA.'); return; }
        toast(reveal ? 'Débogage : mains des quatre joueurs visibles' : 'Mains cachées');
        version = 0; poll();
      }
    });
    let rt = null;
    window.addEventListener('resize', () => { clearTimeout(rt); rt = setTimeout(() => { applyJournal(); if (V && !animating) renderAll(); if (!$('#m-deal').classList.contains('hidden')) renderDeal(); }, 120); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden && S && R) poll(); });
  }


  // ---------------------------------------------------------------- comptes (facultatifs)
  let MOI = null, cptDispo = true;
  const fam = { 'Emballage': '🤝', 'Seul': '🧍', 'Trou': '🕳', 'Petite misère': '🍂', 'Piccolo': '1', 'Grande misère': '🍁', 'Grande misère sur table': '👁', 'Abondance': '🌾', 'Petit chelem': '★', 'Grand chelem': '★★' };
  const pct = (a, b) => b ? Math.round(100 * a / b) + ' %' : '—';
  const dateFr = t => new Date(t * 1000).toLocaleDateString('fr-BE', { day: 'numeric', month: 'short', year: 'numeric' });

  async function cptCharger() {
    try { const r = await api('compte_moi'); MOI = r.moi; cptDispo = true; } catch (e) { MOI = null; cptDispo = e.status !== 503 ? true : false; }
    cptAfficher();
  }
  function cptAfficher() {
    const bar = $('#cptBar');
    if (!cptDispo) { bar.innerHTML = ''; return; }
    if (MOI) {
      bar.innerHTML = `<div class="who-head"><div><b>${esc(MOI.pseudo)}</b></div></div>
        <div class="who-btns"><button class="btn" id="cbStats">Mes statistiques</button><button class="btn" id="cbProfil">Profil</button>${MOI.admin ? '<button class="btn" id="cbAdmin">Administration</button>' : ''}<button class="link" id="cbOut">Se déconnecter</button></div>`;
      if (MOI.admin) $('#cbAdmin').addEventListener('click', () => ouvrirAdmin('stats'));
      $('#cbStats').addEventListener('click', () => ouvrirStats('bilan'));
      $('#cbProfil').addEventListener('click', ouvrirProfil);
      $('#cbOut').addEventListener('click', async () => { try { await api('compte_deconnexion'); } catch { } MOI = null; cptAfficher(); toast('Vous êtes déconnecté.'); });
    } else {
      bar.innerHTML = `<div class="who-head"><div><b>Compte joueur</b></div></div>
        <div class="who-btns"><button class="btn" id="cbIn">Se connecter</button><button class="btn" id="cbNew">Créer un compte</button></div>`;
      $('#cbIn').addEventListener('click', () => ouvrirCompte('connexion'));
      $('#cbNew').addEventListener('click', () => ouvrirCompte('inscription'));
    }
    $('#nameBox').classList.toggle('hidden', !!MOI);
    const ms = $('#btnMenuStats'); if (ms) ms.classList.toggle('hidden', !MOI);
  }
  // ------------------------------------------------------------ administration (réservée aux administrateurs du site)
  let adminTab = 'stats';
  const dateFrC = t => t ? new Date(t * 1000).toLocaleDateString('fr-BE', { day: '2-digit', month: '2-digit', year: '2-digit' }) : '–';
  async function ouvrirAdmin(t) {
    adminTab = t || adminTab;
    $$('[data-atab]').forEach(b => b.classList.toggle('on', b.dataset.atab === adminTab));
    $('#adminBody').innerHTML = '<p style="opacity:.7">Chargement…</p>';
    openModal('m-admin');
    try {
      const pc = (a, b) => (+b ? Math.round(100 * a / b) + ' %' : '–');
      if (adminTab === 'inscrits') {
        const { inscrits } = await api('admin_inscrits');
        $('#adminBody').innerHTML = `<p style="opacity:.8">${inscrits.length} inscrit${inscrits.length > 1 ? 's' : ''}.
          « Réussite » : contrats réussis quand il les joue ; « Défense » : contrats adverses battus quand il défend.</p>
          <div class="adm-scroll"><table class="jauc adm"><tr><th>Pseudo</th><th>E-mail</th><th>Inscrit le</th><th>Vu le</th><th>Parties</th><th>Première</th><th>Dernière</th>
          <th>Donnes</th><th>Points</th><th>Moy./donne</th><th>Réussite</th><th>Défense</th><th>Classement</th></tr>` +
          inscrits.map(j => `<tr><td class="nm">${esc(j.pseudo)}</td><td>${j.email ? esc(j.email) + (+j.email_ok ? ' ✓' : ' <small>(non confirmée)</small>') : '–'}</td>
            <td>${dateFrC(+j.cree)}</td><td>${dateFrC(+j.vu)}</td><td>${+j.parties}</td><td>${dateFrC(+j.premiere)}</td><td>${dateFrC(+j.dernier)}</td>
            <td>${+j.donnes}</td><td>${+j.points}</td><td>${+j.donnes ? (j.points / j.donnes).toFixed(2) : '–'}</td>
            <td>${pc(j.reussies, j.annonces)} <small>(${+j.annonces || 0})</small></td><td>${pc(j.battus, j.defenses)} <small>(${+j.defenses || 0})</small></td>
            <td>${+j.classement ? 'oui' : 'non'}</td></tr>`).join('') + '</table></div>';
      } else if (adminTab === 'parties') {
        const { parties } = await api('admin_parties');
        const heure = t => new Date(t * 1000).toLocaleString('fr-BE', { day: '2-digit', month: '2-digit', year: '2-digit', hour: '2-digit', minute: '2-digit' });
        $('#adminBody').innerHTML = `<p style="opacity:.8">Les ${parties.length} dernières parties jouées par au moins un inscrit.</p>
          <div class="adm-scroll"><table class="jauc adm"><tr><th>Début</th><th>Fin</th><th>Donnes</th><th>Joueurs</th></tr>` +
          parties.map(p => `<tr><td>${heure(p.debut)}</td><td>${heure(p.fin)}</td><td>${p.donnes}</td>
            <td>${p.joueurs.map(x => x.type === 'inscrit' ? `<b>${esc(x.nom)}</b>` : `<small>${esc(x.nom)}</small>`).join(', ')}</td></tr>`).join('') + '</table></div>';
      } else {
        const { stats: s } = await api('admin_stats');
        const pct = (a, b) => (b ? Math.round(100 * a / b) + ' %' : '–');
        // les 30 derniers jours, y compris ceux sans partie
        const jours = [];
        for (let k = 29; k >= 0; k--) {
          const d = new Date(Date.now() - k * 864e5), key = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
          jours.push([key, s.parJour[key] || 0]);
        }
        const max = Math.max(1, ...jours.map(x => x[1]));
        $('#adminBody').innerHTML = `<div class="adm-kpi">
            <div><b>${s.donnes}</b><span>donnes jouées (avec au moins un humain)</span></div>
            <div><b>${s.solo}</b><span>seul contre les IA</span></div><div><b>${s.aPlusieurs}</b><span>à plusieurs humains</span></div>
            <div><b>${s.inscrits}</b><span>inscrits (${s.confirmes} e-mails confirmés)</span></div><div><b>${s.actifs7j}</b><span>inscrits venus ces 7 jours</span></div>
            <div><b>${s.ouvertes.length}</b><span>tables actives en ce moment</span></div></div>
          <h3>Donnes par jour (30 derniers jours)</h3>
          <div class="adm-bars">${jours.map(([d, n]) => `<div title="${d} : ${n}"><i style="height:${Math.round(100 * n / max)}%"></i><small>${d.slice(8)}</small></div>`).join('') || '<p style="opacity:.7">Aucune donne.</p>'}</div>
          <h3>Contrats</h3>
          <table class="jauc adm"><tr><th>Contrat</th><th>Donnes</th><th>Joués par un humain</th><th>réussis</th><th>Joués par l'IA</th><th>réussis</th></tr>` +
          Object.entries(s.contrats).map(([k, c]) => `<tr><td class="nm">${esc(k)}</td><td>${c.n}</td><td>${c.h || 0}</td><td>${pct(c.hok || 0, c.h)}</td><td>${c.ia || 0}</td><td>${pct(c.iaok || 0, c.ia)}</td></tr>`).join('') + `</table>
          <h3>Tables actives</h3>` + (s.ouvertes.length ? '<table class="jauc adm"><tr><th>Mode</th><th>État</th><th>Humains</th><th>Donne</th></tr>' +
            s.ouvertes.map(o => `<tr><td>${o.mode === 'solo' ? 'contre l\'IA' : 'entre amis'}</td><td>${o.statut === 'lobby' ? 'salon' : 'en jeu'}</td><td>${esc(o.humains.join(', '))}</td><td>${o.donne || '–'}</td></tr>`).join('') + '</table>'
            : '<p style="opacity:.7">Aucune table active.</p>');
      }
    } catch (e) { $('#adminBody').innerHTML = `<p class="err">${esc(e.message || 'Erreur')}</p>`; }
  }
  function cptOnglet(t) {
    $$('[data-ctab]').forEach(b => b.classList.toggle('on', b.dataset.ctab === t));
    $$('[data-ctab-panel]').forEach(f => f.classList.toggle('hidden', f.dataset.ctabPanel !== t));
    $('#cptMsg').textContent = '';
  }
  function ouvrirCompte(t) { cptOnglet(t); openModal('m-compte'); setTimeout(() => { const f = $(`[data-ctab-panel="${t}"] input`); if (f) f.focus(); }, 50); }
  const msg = (id, t, ok = false) => { const m = $('#' + id); m.textContent = t; m.classList.toggle('ok', ok); };

  async function cptSoumettre(form, action, data, msgId, apres) {
    const b = form.querySelector('button[type=submit]'); b.disabled = true;
    try { const r = await api(action, data); apres(r); }
    catch (e) { msg(msgId, e.message); }
    finally { b.disabled = false; }
  }

  function ouvrirProfil() {
    if (!MOI) return ouvrirCompte('connexion');
    $('#pPseudo').textContent = MOI.pseudo;
    $('#pEmail').value = MOI.email || '';
    $('#pClassement').checked = !!MOI.classement;
    etatEmail();
    ['pActuel', 'pNouveau', 'pNouveau2', 'sMdp'].forEach(i => $('#' + i).value = '');
    msg('profilMsg', '');
    openModal('m-profil');
  }

  function etatEmail() {
    const e = $('#pEtat');
    if (!MOI || !MOI.email) { e.innerHTML = ''; return; }
    e.innerHTML = MOI.email_ok ? '<span class="ok">✓ Adresse confirmée</span>'
      : '<span class="att">Adresse non confirmée : ouvrez le lien reçu par e-mail.</span> <button type="button" class="link" id="pRenvoi">Renvoyer le lien</button>';
    const r = $('#pRenvoi');
    if (r) r.addEventListener('click', async () => { try { await api('compte_renvoyer'); msg('profilMsg', 'Lien de confirmation renvoyé à ' + MOI.email + '.', true); } catch (er) { msg('profilMsg', er.message); } });
  }

  let statsTab = 'bilan';
  async function ouvrirStats(t) { statsTab = t; openModal('m-stats'); await statsRendre(); }
  async function statsRendre() {
    $$('[data-stab]').forEach(b => b.classList.toggle('on', b.dataset.stab === statsTab));
    const body = $('#statsBody');
    body.innerHTML = '<p class="cpt-intro">Chargement…</p>';
    if (statsTab !== 'classement' && !MOI) { body.innerHTML = '<p class="cpt-intro">Connectez-vous pour voir vos statistiques.</p>'; return; }
    try {
      if (statsTab === 'bilan' || statsTab === 'contrats') {
        const { stats } = await api('compte_stats');
        const g = stats.general;
        if (statsTab === 'bilan') {
          body.innerHTML = g.donnes ? `<div class="kpis">
            <div><b>${g.parties}</b><span>parties</span></div><div><b>${g.donnes}</b><span>donnes jouées</span></div>
            <div><b>${g.points > 0 ? '+' : ''}${g.points}</b><span>points cumulés</span></div><div><b>${(g.points / g.donnes).toFixed(2)}</b><span>points par donne</span></div>
            <div><b>${pct(g.reussies, g.annonces)}</b><span>contrats réussis (${g.annonces} annoncés)</span></div>
            <div><b>${pct(g.chutes, g.defenses)}</b><span>contrats adverses perdus en défense</span></div></div>`
            : '<p class="cpt-intro">Aucune donne enregistrée pour l\'instant : jouez une partie en étant connecté.</p>';
        } else {
          body.innerHTML = stats.parContrat.length ? `<table class="tbl"><tr><th>Contrat annoncé</th><th>Nombre</th><th>Réussis</th><th>Points par contrat</th></tr>${stats.parContrat.map(c =>
            `<tr><td>${fam[c.famille] || ''} ${esc(c.famille)}</td><td>${c.n}</td><td>${pct(c.reussies, c.n)}</td><td>${(c.points / c.n).toFixed(1)}</td></tr>`).join('')}</table>`
            : '<p class="cpt-intro">Vous n\'avez encore annoncé aucun contrat.</p>';
        }
      } else if (statsTab === 'historique') {
        const { historique } = await api('compte_historique');
        body.innerHTML = historique.length ? historique.map((p, i) => {
          const qui = p.places.map(x => esc(x.nom)).join(' · ');
          return `<details class="hist"><summary><b>${dateFr(p.fin)}</b> · ${p.donnes} donne${p.donnes > 1 ? 's' : ''} · <span class="${p.points >= 0 ? 'pos' : 'neg'}">${p.points > 0 ? '+' : ''}${p.points}</span><small>${qui}</small></summary>
            <div class="hist-l">${p.liste.map(d => `<button class="btn sm" data-hdeal="${d.id}">n° ${d.no} · ${esc(d.label || '')} · ${d.points > 0 ? '+' : ''}${d.points}</button>`).join('')}</div></details>`;
        }).join('') : '<p class="cpt-intro">Aucune partie enregistrée pour l\'instant.</p>';
        $$('[data-hdeal]', body).forEach(b => b.addEventListener('click', async () => {
          try { const { deal } = await api('compte_donne', { id: +b.dataset.hdeal }); dealCache = deal; dealTab = 'hands'; renderDeal(); openModal('m-deal'); } catch (e) { toast(e.message); }
        }));
      } else {
        const { classement } = await api('compte_classement');
        body.innerHTML = classement.length ? `<p class="cpt-intro">Joueurs inscrits ayant joué au moins 20 donnes, classés par points par donne.</p>
          <table class="tbl"><tr><th>#</th><th>Pseudo</th><th>Donnes</th><th>Points par donne</th><th>Contrats réussis</th></tr>${classement.map((c, i) =>
          `<tr class="${MOI && c.pseudo === MOI.pseudo ? 'moi' : ''}"><td>${i + 1}</td><td>${esc(c.pseudo)}</td><td>${c.donnes}</td><td>${(+c.moyenne).toFixed(2)}</td><td>${pct(+c.reussies, +c.annonces)}</td></tr>`).join('')}</table>`
          : '<p class="cpt-intro">Le classement s\'affichera dès qu\'un joueur inscrit aura joué 20 donnes.</p>';
      }
    } catch (e) { body.innerHTML = `<p class="cpt-intro">${esc(e.message)}</p>`; }
  }

  function bindComptes() {
    $$('[data-ctab]').forEach(b => b.addEventListener('click', () => cptOnglet(b.dataset.ctab)));
    $$('[data-stab]').forEach(b => b.addEventListener('click', () => { statsTab = b.dataset.stab; statsRendre(); }));
    $$('[data-atab]').forEach(b => b.addEventListener('click', () => ouvrirAdmin(b.dataset.atab)));
    $('#btnMenuStats').addEventListener('click', () => { closeModals(); ouvrirStats('bilan'); });
    $('#lnkRank').addEventListener('click', () => ouvrirStats('classement'));
    const fin = r => { MOI = r.moi; closeModals(); cptAfficher(); toast(`Bienvenue, ${MOI.pseudo} !`); };
    $('#fConnexion').addEventListener('submit', e => { e.preventDefault(); cptSoumettre(e.target, 'compte_connexion', { pseudo: $('#cPseudo').value, motdepasse: $('#cMdp').value }, 'cptMsg', r => { $('#cMdp').value = ''; fin(r); }); });
    const pareils = (a, b, m) => { if ($('#' + a).value !== $('#' + b).value) { msg(m, 'Les deux mots de passe ne sont pas identiques.'); $('#' + b).focus(); return false; } return true; };
    $$('[data-eye]').forEach(b => b.addEventListener('click', () => {
      const i = $('#' + b.dataset.eye), voir = i.type === 'password';
      i.type = voir ? 'text' : 'password';
      b.classList.toggle('on', voir); b.title = voir ? 'Masquer le mot de passe' : 'Afficher le mot de passe';
      // le champ de confirmation suit le champ principal
      const c = $('#' + b.dataset.eye + '2'); if (c) { c.type = i.type; const bc = $(`[data-eye="${c.id}"]`); if (bc) bc.classList.toggle('on', voir); }
    }));
    $('#fInscription').addEventListener('submit', e => { e.preventDefault(); if (!pareils('iMdp', 'iMdp2', 'cptMsg')) return; cptSoumettre(e.target, 'compte_inscription', { pseudo: $('#iPseudo').value, motdepasse: $('#iMdp').value, email: $('#iEmail').value }, 'cptMsg', r => { $('#iMdp').value = $('#iMdp2').value = ''; fin(r); if (r.moi.email) setTimeout(() => toast(r.moi.lien_envoye ? 'Un lien de confirmation vient d\'être envoyé à ' + r.moi.email + '.' : 'Compte créé, mais l\'e-mail de confirmation n\'a pas pu être envoyé.', 5000), 2300); }); });
    $('#fOubli').addEventListener('submit', e => { e.preventDefault(); cptSoumettre(e.target, 'compte_reinit_demande', { qui: $('#oQui').value }, 'cptMsg', () => msg('cptMsg', 'Si un compte avec e-mail correspond, un lien vient d\'être envoyé.', true)); });
    $('#fProfil').addEventListener('submit', e => { e.preventDefault(); cptSoumettre(e.target, 'compte_profil', { email: $('#pEmail').value, classement: $('#pClassement').checked ? 1 : 0 }, 'profilMsg', r => { const avant = MOI.email; MOI = r.moi; etatEmail(); msg('profilMsg', !MOI.email || MOI.email === avant ? 'Profil enregistré.' : MOI.lien_envoye ? 'Profil enregistré. Un lien de confirmation vient d\'être envoyé à ' + MOI.email + '.' : 'Profil enregistré, mais l\'e-mail de confirmation n\'a pas pu être envoyé.', true); }); });
    $('#fMdp').addEventListener('submit', e => { e.preventDefault(); if (!pareils('pNouveau', 'pNouveau2', 'profilMsg')) return; cptSoumettre(e.target, 'compte_profil', { actuel: $('#pActuel').value, nouveau: $('#pNouveau').value }, 'profilMsg', r => { MOI = r.moi; $('#pActuel').value = $('#pNouveau').value = $('#pNouveau2').value = ''; msg('profilMsg', 'Mot de passe changé.', true); }); });
    $('#fSupprimer').addEventListener('submit', async e => {
      e.preventDefault();
      const f = e.target;
      if (!(await askConfirm('Supprimer définitivement votre compte et vos statistiques ?', 'Supprimer'))) return;
      cptSoumettre(f, 'compte_supprimer', { motdepasse: $('#sMdp').value }, 'profilMsg', () => { MOI = null; closeModals(); cptAfficher(); toast('Votre compte a été supprimé.'); });
    });
    $('#fReinit').addEventListener('submit', e => {
      e.preventDefault();
      if (!pareils('rMdp', 'rMdp2', 'reinitMsg')) return;
      const jeton = new URLSearchParams(location.search).get('reinit');
      cptSoumettre(e.target, 'compte_reinit', { jeton, motdepasse: $('#rMdp').value }, 'reinitMsg', r => { history.replaceState(null, '', location.pathname); fin(r); });
    });
    if (new URLSearchParams(location.search).get('reinit')) openModal('m-reinit');
    const conf = new URLSearchParams(location.search).get('confirmer');
    if (conf) {
      history.replaceState(null, '', location.pathname);
      api('compte_confirmer', { jeton: conf }).then(r => { if (r.moi) { MOI = r.moi; cptAfficher(); } toast(`Adresse e-mail confirmée pour ${r.pseudo}. Merci !`, 5000); })
        .catch(e => toast(e.message, 5000));
    }
    cptCharger();
  }

  function boot() {
    bind();
    bindComptes();
    const t = new URLSearchParams(location.search).get('t');
    if (t) {
      const code = t.toUpperCase();
      $('#joinCode').value = code;
      if (S && S.code === code) { poll(); return; }
      if (tokenFor(code)) { join(code); return; } // on retrouve sa place à cette table
      show('home');
      $('#homeErr').textContent = '';
      $('#name').focus();
      toast('Entrez votre prénom puis cliquez sur « Rejoindre ».', 4000);
      return;
    }
    if (S) { poll(); return; } // rechargement de la page en pleine partie
    show('home');
  }
  boot();
})();
