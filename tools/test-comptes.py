# Test du serveur de comptes en local (localhost uniquement), avec un compte de test généré au hasard.
# Usage : lancer le serveur local (voir docs/INSTALLATION.md), puis :
#   python tools/test-comptes.py [fichier où noter les comptes de test]
# Le fichier par défaut, .claude/comptes-test.txt, n'est pas versionné. Si le jeu est servi à une autre adresse locale,
# l'indiquer dans la variable d'environnement WHIST_API (par exemple http://localhost:8765/public/api.php).
import http.cookiejar, json, os, secrets, sys, time, urllib.request, urllib.error

B = os.environ.get('WHIST_API', 'http://localhost:8765/api.php')
jar = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))


def api(action, **d):
    d['action'] = action
    req = urllib.request.Request(B + '?action=' + action, json.dumps(d).encode(), {'Content-Type': 'application/json'})
    try:
        r = op.open(req)
        return r.status, json.load(r)
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b'{}')


pseudo = 'Testeur' + secrets.token_hex(3)
mdp = secrets.token_urlsafe(12)
notes = sys.argv[1] if len(sys.argv) > 1 else '.claude/comptes-test.txt'
os.makedirs(os.path.dirname(notes) or '.', exist_ok=True)
open(notes, 'a', encoding='utf-8').write(f'{pseudo} {mdp}\n')  # identifiants de test, fichier local non versionné
ok = lambda c, m: print(('OK   ' if c else 'ÉCHEC') + ' ' + m)

c, r = api('compte_inscription', pseudo=pseudo, motdepasse=mdp, email='')
ok(c == 200 and r['moi']['pseudo'] == pseudo, f'inscription ({c})')
ok(any(k.name == 'whist_session' and k.has_nonstandard_attr('HttpOnly') for k in jar), 'cookie de session HttpOnly')
c, r = api('compte_inscription', pseudo=pseudo.upper(), motdepasse=mdp)
ok(c == 409, f'pseudo déjà pris, insensible à la casse ({c})')
c, r = api('compte_inscription', pseudo="x' OR 1=1 --", motdepasse=mdp)
ok(c == 400, f'pseudo avec caractères d\'injection refusé ({c})')
c, r = api('compte_inscription', pseudo='Court' + secrets.token_hex(2), motdepasse='abc')
ok(c == 400, f'mot de passe trop court refusé ({c})')
c, r = api('compte_deconnexion'); c, r = api('compte_moi')
ok(r.get('moi') is None, 'déconnexion')
c, r = api('compte_connexion', pseudo=pseudo, motdepasse='mauvais-mot-de-passe')
ok(c == 401, f'mauvais mot de passe refusé ({c})')
c, r = api('compte_connexion', pseudo="' OR '1'='1", motdepasse="' OR '1'='1")
ok(c == 401, f'injection SQL à la connexion sans effet ({c})')
c, r = api('compte_connexion', pseudo=pseudo, motdepasse=mdp)
ok(c == 200, f'connexion ({c})')

# deux donnes jouées avec le compte
c, r = api('create', mode='solo', name='peu importe', speed='rapide')
C, T = r['code'], r['token']
c, s = api('state', code=C, token=T, v=0)
ok(s['seats'][0]['name'] == pseudo and s['seats'][0]['inscrit'], 'le siège porte le pseudo du compte')
fin = time.time() + 240; vues = set()
while time.time() < fin and len(vues) < 2:
    c, s = api('state', code=C, token=T, v=0); g = s['game']
    if g['phase'] == 'end':
        vues.add(g['dealNo']); api('act', code=C, token=T, kind='ready')
    elif g.get('actor') == 0:
        if g['phase'] == 'bidding': api('act', code=C, token=T, kind='bid', id='pass')
        elif g['phase'] == 'playing': api('act', code=C, token=T, kind='play', card=g['legal'][0])
        elif g['phase'] == 'trump': api('act', code=C, token=T, kind='trump', suit=0)
    elif g['phase'] == 'discard' and g['hand'] and not (g.get('discarded') or [0])[0]:
        api('act', code=C, token=T, kind='discard', card=g['hand'][0])
    time.sleep(0.05)
api('state', code=C, token=T, v=0)
c, r = api('compte_stats')
ok(c == 200 and r['stats']['general']['donnes'] >= 1, f"statistiques : {r.get('stats', {}).get('general')}")
c, h = api('compte_historique')
ok(c == 200 and h['historique'], f"historique : {len(h.get('historique', []))} partie(s)")
if h.get('historique'):
    did = h['historique'][0]['liste'][0]['id']
    c, d = api('compte_donne', id=did)
    ok(c == 200 and d['deal']['names'][0] == pseudo, 'revoir une donne de l\'historique')
c, r = api('compte_classement'); ok(c == 200, 'classement accessible')
api('leave', code=C, token=T)

# un autre visiteur ne peut pas lire la donne d'un joueur
jar2 = http.cookiejar.CookieJar(); op2 = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar2))
req = urllib.request.Request(B + '?action=compte_donne', json.dumps({'action': 'compte_donne', 'id': 1}).encode(), {'Content-Type': 'application/json'})
try: op2.open(req); ok(False, 'donne protégée')
except urllib.error.HTTPError as e: ok(e.code == 401, f'donne d\'un autre joueur protégée ({e.code})')

# limitation des tentatives
codes = [api('compte_connexion', pseudo=pseudo, motdepasse='faux' + str(i))[0] for i in range(10)]
ok(429 in codes, f'blocage après trop d\'essais ({codes})')

# confirmation de l'adresse e-mail (le lien est créé directement dans la base de test, faute d'envoi d'e-mail en local)
import subprocess
api('compte_deconnexion')
pseudo2 = 'Conf' + secrets.token_hex(3); mdp2 = secrets.token_urlsafe(12)
open(notes, 'a', encoding='utf-8').write(f'{pseudo2} {mdp2}\n')
c, r = api('compte_inscription', pseudo=pseudo2, motdepasse=mdp2, email=f'{pseudo2.lower()}@example.invalid')
ok(c == 200 and r['moi']['email_ok'] == 0, f'inscription avec e-mail : adresse non confirmée ({c})')
c, r = api('compte_renvoyer'); ok(c in (200, 503), f'renvoi du lien, ou échec signalé faute de serveur d\'e-mails en local ({c})')
tok = secrets.token_hex(32)
php = ("define('WHIST',1); require 'public/lib/Comptes.php'; $db=Comptes::db(); $j=$db->query(\"SELECT id,email FROM joueurs WHERE pseudo='" + pseudo2 + "'\")->fetch();"
       "$db->prepare('INSERT INTO confirmations (jeton, joueur, email, expire) VALUES (?,?,?,?)')->execute([hash('sha256','" + tok + "'),$j['id'],$j['email'],time()+3600]);")
subprocess.run(['php', '-d', 'extension=pdo_sqlite', '-r', php], check=True)
c, r = api('compte_confirmer', jeton='0' * 64); ok(c == 400, f'faux lien refusé ({c})')
c, r = api('compte_confirmer', jeton=tok); ok(c == 200 and r['moi']['email_ok'] == 1, f'confirmation ({c})')
c, r = api('compte_confirmer', jeton=tok); ok(c == 400, f'lien à usage unique ({c})')
c, r = api('compte_profil', email=f'autre{pseudo2.lower()}@example.invalid'); ok(c == 200 and r['moi']['email_ok'] == 0, 'nouvelle adresse à reconfirmer')
c, r = api('compte_reinit_demande', qui=pseudo2); ok(c == 200, 'demande de réinitialisation : même réponse, sans envoi tant que non confirmée')
