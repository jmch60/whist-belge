# Whist belge (whist à la couleur)

Le **whist belge** à annonces, aussi appelé **whist à la couleur** (*kleurenwiezen* en néerlandais, *colour whist* en anglais), jouable dans le navigateur. Créé par **Jean-Marc Charette** ([LZCreation](https://github.com/jmch60)).

On y joue :

- **contre l'ordinateur** : trois IA, qui jouent toujours au mieux de leurs possibilités ;
- **entre amis** : une table partagée par un code de 5 caractères, les places libres étant tenues par l'IA ;
- sur ordinateur, tablette et téléphone.

Toutes les annonces du règlement sont gérées : emballage 8 à 13 plis, seul 6/7/8, petite misère, piccolo, grande misère, misère sur table, trou, abondance 9/10/11, petit et grand chelem. Le barème de points officiel est appliqué, y compris quand plusieurs joueurs jouent la même misère.

Règles optionnelles, au choix de l'hôte (menu Options) : **piccolissimo** (exactement 2 plis, sans atout), **trou royal** (4 as, bouché par le roi de cœur, 10 plis à deux), **jeu blanc** (aucune figure et au plus un as : la donne est rejouée en friche) et, quand tout le monde passe, **friche** (jeux empilés sans mélanger, même donneur) ou **bili** (17 cartes aux trois autres joueurs, une au donneur, qui reçoit ensuite 4 cartes de chacun), ou les deux en alternance.

À la fin de chaque donne, et à tout moment depuis la feuille de marque, on peut **revoir la donne** : les quatre mains d'origine, les 13 plis dans l'ordre (entame, carte gagnante, coupes) et les annonces.

Les IA jouent la carte avec un réseau de neurones qui propose chaque coup et des simulations qui le vérifient. Elles annoncent de façon audacieuse (par défaut, la plus forte) ou prudente (seuils de l'école belge) ; le style choisi est affiché en haut de l'écran. Les règles du jeu sont intégrées.

## Installation

Le jeu tourne sur un hébergement web classique (PHP 7.4 ou plus récent et Apache), sans base de données ni tâche planifiée : il suffit de copier **le contenu du dossier `public/`** dans un dossier de votre site.

Pour l'essayer sur votre ordinateur, avec PHP installé, lancez depuis la racine du projet :

```bash
# macOS, Linux
php -S localhost:8765 -t public
# Windows
php -d extension_dir=ext -d extension=mbstring -d extension=pdo_sqlite -S localhost:8765 -t public
```

Puis ouvrez <http://localhost:8765>.

**Le guide pas à pas est dans [docs/INSTALLATION.md](docs/INSTALLATION.md)** : installation de PHP, mise en place sur un hébergement, comptes, e-mails, mise à jour, sauvegarde et problèmes fréquents.

## Comptes et statistiques

L'inscription est facultative. Un joueur inscrit joue sous son pseudo (marqué ✓ à table) et retrouve ses statistiques : bilan, résultats par contrat, historique des parties avec revue des donnes, et classement public (joueurs ayant joué au moins 20 donnes, chacun peut s'en retirer). Un e-mail facultatif permet de recevoir un lien de réinitialisation du mot de passe (l'[adresse du site doit être réglée](docs/INSTALLATION.md#envoi-des-e-mails)). Un joueur peut supprimer son compte à tout moment.

## Mise en ligne automatisée

`pwsh tools/deployer.ps1 -Simulation` affiche ce qui serait envoyé, `pwsh tools/deployer.ps1` envoie le contenu de `public/` par FTP. Les données des joueurs (tables, archive des parties, base des comptes) ne sont jamais envoyées, et rien n'est supprimé sur le serveur. Le dossier distant et l'emplacement des identifiants se règlent dans un fichier local `deploy.local.json`, non versionné (voir l'aide en tête du script). S'ils existent à la racine du projet, `site.local.php`, `smtp.local.php` et `admin.local.php` sont envoyés dans `data/comptes/` sous les noms `site.php`, `smtp.php` et `admin.php`.

## Fonctionnement technique

| Élément | Rôle |
|---|---|
| `public/index.html`, `assets/js/app.js`, `assets/css/style.css` | Interface (JavaScript sans dépendance). Elle interroge le serveur environ une fois par seconde et anime les cartes jouées. |
| `public/api.php` | API JSON : création et rejoindre une table, état de la partie, actions. |
| `public/lib/Engine.php` | Moteur de règles : donne, enchères, jeu de la carte, fin anticipée, points. |
| `public/lib/Ai.php` | Intelligence artificielle : heuristiques de jeu, simulations Monte-Carlo, évaluation des mains pour les enchères. |
| `public/lib/Nn.php`, `public/lib/nn-carte.bin` | Réseau de neurones du jeu de la carte : il propose le coup de départ que les simulations vérifient (à force égale avec les règles de jeu, il n'est plus proposé comme option). |
| `public/lib/Comptes.php`, `public/data/comptes/` | Comptes facultatifs (pseudo, mot de passe, e-mail facultatif) et statistiques, dans une base SQLite. Mots de passe hachés (bcrypt), session par cookie HttpOnly dont la base ne garde que l'empreinte, requêtes préparées, tentatives limitées. La base porte un nom aléatoire et l'accès direct au dossier est bloqué. Nécessite l'extension PHP `pdo_sqlite` (présente chez la plupart des hébergeurs) ; sans elle, le jeu fonctionne sans comptes. |
| `public/data/rooms/` | Une table = un fichier (verrouillé pendant chaque requête). L'accès direct est bloqué. |
| `public/data/archive/` | Donnes terminées où au moins un humain a joué, une ligne JSON par donne et un fichier par mois. Seul le type des places (humain ou IA) est conservé, jamais les prénoms. L'accès direct est bloqué. Ces données servent à étudier le jeu humain. |

Le serveur est seul à connaître les cartes de chacun : un joueur ne reçoit que sa main et les informations publiques. Les IA jouent pendant les requêtes des joueurs, ce qui évite d'avoir besoin d'un processus permanent.

Si un joueur humain ne donne plus de nouvelles pendant 45 secondes, l'IA joue à sa place jusqu'à son retour.

Pour le débogage, **Ctrl+Maj+R** pendant une partie montre les mains des quatre joueurs. Ça ne marche que si vous êtes le seul humain à la table, pour éviter toute triche en partie à plusieurs.

### Outils de développement (`tools/`)

- `php tools/selfplay.php 200 expert` : fait jouer 4 IA sur 200 donnes, vérifie la cohérence et affiche les statistiques des contrats et les temps de réflexion.
- `php tools/test-rules.php` : vérifie le barème et les scénarios d'enchères (192 tests).
- `php tools/calibrate-mis.php 150` : compare le taux de réussite estimé des misères au résultat réel face à la défense de l'IA.
- `php tools/analyse-coup.php` : rejoue des positions tirées de parties réelles et montre le choix de l'IA (règle de jeu et simulations).
- `php tools/dd-misere.php` : analyse à cartes ouvertes d'une misère (la défense pouvait-elle la battre, et à quel coup l'a-t-elle laissée passer ?).
- `php tools/calibrate.php 3000` : calibre les formules d'estimation des plis utilisées pour les enchères.
- `python tools/test-comptes.py` : teste le serveur de comptes en local, une fois le jeu lancé en local (inscription, connexion, refus des injections, limitation des essais, statistiques) avec un compte de test généré au hasard.
- `php tools/examen.php` : fait passer aux IA (règles et réseau) un examen de situations corrigées : annonces, défense, jeu de la carte.
- `python tools/tune/bid-par.py '<réglage A>' '<réglage B>' 24000 [--jeu rapide --filtre]` : duel duplicate entre deux réglages d'enchères (paramètres JSON différant de `Ai::$BP`).
- `python tools/tune/tune.py` : réglage automatique des paramètres d'enchères, paramètre par paramètre, par duels duplicate.
- `python tools/nn/duel-par.py expert heur 3600` : duel duplicate entre deux façons de jouer la carte ; `tools/nn/` contient aussi l'essai de réseau de neurones (génération de données, entraînement PyTorch).
- `node tools/extract-cards.js <Svg-cards-2.0.svg> public/assets/cards` : régénère les 52 cartes à partir du jeu SVG d'origine.

## Intelligence artificielle

Voir [docs/STRATEGIE.md](docs/STRATEGIE.md) : les conseils de jeu recueillis et la manière dont ils sont appliqués par l'IA.

## Crédits et licences

- Conception et réalisation : © 2026 Jean-Marc Charette (LZCreation). Le jeu est distribué sous [licence MIT](LICENSE) ; les éléments ci-dessous gardent leur propre licence.
- Cartes « portrait français » : [SVG-cards 2.0.1](https://svg-cards.sourceforge.net/) © 2005 David Bellot, licence LGPL 2.1 ou ultérieure ([texte complet](public/assets/cards/LGPL-2.1.txt)). Les cartes ont été découpées en fichiers individuels avec des indices français (R, D, V). Voir `public/assets/cards/LICENSE.txt`.
- Cartes « portrait anglais » : domaine public, dédicace [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/). Voir `public/assets/cards2/LICENSE.txt`.
- Le dos des cartes est une création originale.
- Fonds de table : images créées pour ce jeu avec ChatGPT et Gemini.
- Sons des cartes : [Casino Audio](https://kenney.nl/assets/casino-audio) de Kenney, domaine public (CC0 1.0). Voir `public/assets/sounds/LICENSE.txt`.
