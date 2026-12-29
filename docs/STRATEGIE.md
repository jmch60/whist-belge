# Stratégie et intelligence artificielle

Ce document rassemble les conseils de jeu pour le whist belge (whist à la couleur) trouvés lors de la recherche et explique comment l'IA les applique.

## 1. Conseils recueillis

### Enchères

| Conseil | Source |
|---|---|
| Pour proposer une couleur, pas besoin d'As-Roi-Dame d'atout. Cinq atouts avec Roi-Dame-Valet, plus un As et un Roi à côté, suffisent. | Sporza (conseils d'un champion belge) |
| En 3ᵉ position après deux passes, quatre atouts peuvent suffire : le donneur, qui parle après, a souvent du jeu. | Sporza |
| Celui qui propose peut compter sur environ trois plis de son partenaire. | Sporza |
| Proposer sans force à l'atout est risqué : les adversaires supposent que vous avez beaucoup d'atouts. | Sporza |
| Misère : une couleur absente est idéale ; ce sont les « trous » qui comptent (2-3-9-10 est bon, 2-3-As-Roi est mauvais). | Sporza |
| Abondance : il faut une longue couleur ; comme les plis en plus ne rapportent rien, annoncez directement le bon niveau. | pagat.com |
| Compter atouts et cartes hautes, sans sous-estimer la longueur d'une couleur. N'annoncer qu'avec un plan clair (qualité d'atout, reprises de main). | leukstebordspellen.nl |
| Les propositions et emballages renseignent sur les forces de chacun : s'en servir au jeu de la carte. | pagat.com |

### Jeu de la carte

| Conseil | Source |
|---|---|
| Le camp déclarant qui entame joue atout ; un 2ᵉ tour est possible, mais il faut s'arrêter vers 8 atouts tombés, sinon on vide les atouts de son partenaire. | Sporza |
| Sans le plus gros atout, entamer son plus gros atout plutôt qu'un petit. | Sporza |
| Si un seul adversaire peut encore fournir à l'atout, un seul tour suffit (chaque tour coûte deux atouts contre un). | Sporza |
| Compter les atouts joués ; suivre ses couleurs fortes et celles du partenaire. | Sporza |
| Un joueur sans atout défausse une petite carte de sa couleur forte (signal pour le partenaire). | Sporza |
| Après les atouts, jouer sa couleur forte ; avec V-10-9-3, entamer le Valet. | Sporza |
| 2ᵉ main basse, 3ᵉ main haute ; couvrir un honneur par un honneur ; jouer la plus basse de cartes équivalentes. | guides de whist et de bridge (rarepike.com, kwbridge.com) |
| Encaisser ses cartes maîtresses une fois les atouts adverses tombés ; affranchir une longue couleur. | rarepike.com |
| Rejouer la couleur du partenaire ; ne pas ouvrir de nouvelles couleurs sans raison. | rarepike.com |
| En défense, couper les tentatives d'affranchissement adverses ; entamer un singleton pour couper. | rarepike.com |
| En contrat à deux, entamer sans risque et rejouer vers les couleurs fortes présumées du partenaire. | leukstebordspellen.nl |

### Misères (synthèse de principes classiques)

- **Déclarant** : passer sous la carte gagnante avec la plus forte carte possible, garder les petites cartes et défausser d'abord les cartes dangereuses.
- **Défenseurs** : entamer petit dans les couleurs où le déclarant a des cartes, pour l'obliger à passer au-dessus. Garder ses petites cartes et défausser ses grosses. Quand le déclarant mène le pli, rester en dessous.
- **Misère sur table** : la main du déclarant étant visible, viser les couleurs où sa plus petite carte dépasse la vôtre.
- **Piccolo** : faire son unique pli tôt, avec une carte dangereuse, puis jouer comme en misère.
- **Avant d'annoncer une misère** (retour de joueurs) : une couleur dont la plus petite carte est le 5 ou plus est hasardeuse, tout comme une série de trois cartes ou plus sans le 2. L'IA refuse la grande misère dans le premier cas (la petite misère seulement si c'est un singleton, qu'elle écarte) et pénalise le second.

## 2. Mise en œuvre dans l'IA (`public/lib/Ai.php`)

### Jeu de la carte : heuristiques (`Heur`)

Chaque décision n'utilise que la main du joueur et les informations publiques : cartes jouées, absences constatées dans une couleur, main étalée en misère sur table. L'IA ne triche jamais.

- **Entame du camp déclarant** : faire tomber les atouts tant que des adversaires peuvent en avoir, puis s'arrêter (au-delà de 8 atouts tombés en contrat à deux). Entamer l'atout maître, ou à défaut le plus gros honneur, ou un petit atout. En contrat à deux, c'est prioritaire dès qu'on a la main, même avec deux petits atouts. Le partenaire de celui qui a proposé, sans l'atout maître, entame un **petit** atout vers la force de son partenaire : les adversaires doivent monter, sinon le proposeur prend avec une petite carte (conseil de joueur ; neutre en duel entre IA) : avant cette règle, le partenaire de l'emballage ne faisait tomber les atouts qu'avec l'atout maître ou au moins trois atouts (+0,05 point par donne en duel). Les appels ne viennent qu'ensuite.
- **Couleurs annoncées** : on évite d'entamer une couleur qu'un adversaire a proposée aux enchères (il y est long), on favorise celle que son partenaire a proposée. En simulation, qui a proposé une couleur en a au moins quatre.
- **Encaisser** les cartes maîtresses qui ne risquent pas d'être coupées.
- **Adversaires sans atout** : on ne joue plus atout tant que le partenaire en a encore, car on ne ferait que vider ses atouts. On le fait plutôt couper dans une couleur où il est absent.
- **Appels entre partenaires** (conventions courantes, demandées par des joueurs) :
  - une fois l'atout joué au moins une fois (« hors atout » : après un ou deux tours d'atout), la première carte non maîtresse qu'un joueur entame dans une autre couleur demande à son partenaire de rejouer la couleur (il y tient le Roi, ou il veut y couper). Avant tout tour d'atout, une entame n'est pas un appel : l'école de whist belge y verrait au contraire un « faux renom » quand il s'agit d'un petit singleton. Rejouer la couleur appelée par le partenaire n'est pas un nouvel appel ; entamer une carte maîtresse non plus ;
  - la première défausse appelle aussi : petite carte (2 à 7) = « je veux cette couleur » ; grosse carte (8 à Valet) = « pas celle-ci ». L'IA appelle ainsi dans une couleur où elle tient la carte maîtresse ou le Roi gardé, sauf si elle doit d'abord se défaire d'un singleton pour couper ;
  - quand elle prend la main, l'IA rejoue d'abord la couleur appelée par son partenaire, puis les autres couleurs qu'il a jouées ; elle évite les couleurs qu'il a refusées Répondre à un appel est une règle ferme : ni le réseau de neurones (qui ne voit pas les appels) ni les simulations ne peuvent changer de couleur.
  Les appels sont notés pour chaque joueur, humain ou IA, à partir des cartes jouées : l'IA comprend donc aussi les appels du joueur humain. En duel entre IA, ils ne changent pas la force de jeu (−0,02 ± 0,03 point par donne sur 72 000 donnes) ; leur intérêt est de rendre le jeu de l'IA lisible pour un partenaire humain.
- **Rejouer la couleur du partenaire** ; en défense, entamer un singleton quand on a de l'atout.
- **Choix de la couleur d'entame** : longueur, tête de séquence, et on évite les couleurs où un adversaire coupe et les honneurs secs.
- **2ᵉ main basse**, sauf pour encaisser une carte maîtresse sûre ou couvrir un honneur. **Pas d'impasse quand un adversaire joue en dernier** : derrière l'entame, avec la carte maîtresse, on la joue dès que le 4ᵉ joueur est un adversaire, quelle que soit la carte entamée (il pourrait toujours dépasser le partenaire). C'est une règle ferme que les simulations ne peuvent pas remplacer. On ne joue petit que si son partenaire termine le pli.
- **3ᵉ main** : plus petite carte gagnante sûre, sinon troisième main haute.
- **4ᵉ main** : prendre au plus juste, ou jouer petit si le partenaire gagne.
- **Couper** avec le plus petit atout suffisant, sans jamais couper un pli déjà gagné par le partenaire.
- **Défausse** : la carte la moins utile ; on garde ses cartes maîtresses et les honneurs gardés, et on crée une chicane quand on a de l'atout.
- **Misère et piccolo** : les règles de la section 1, avec un « indice de danger » par carte (cartes adverses plus basses et plus hautes, cartes basses de soutien).

### Monte-Carlo (PIMC) au-dessus des heuristiques

Pour chaque carte jouable, l'IA :

1. distribue au hasard les cartes inconnues entre les autres joueurs, en respectant les absences constatées, le nombre de cartes de chacun et la vraisemblance des annonces (un déclarant en abondance a au moins 5 ou 6 atouts, celui qui propose au moins 4…) ;
2. joue la fin de la donne avec les heuristiques ci-dessus pour les quatre joueurs ;
3. calcule les points obtenus avec le barème officiel.

Elle répète ce tirage jusqu'à 160 fois, dans un budget d'environ 0,8 seconde. Toutes les cartes sont jouées sur les mêmes tirages, ce qui permet de les comparer donne par donne au coup que donnent les heuristiques.

La simulation ne contredit ce coup classique que si son avantage est net (au moins 1,5 point en moyenne) et statistiquement solide (plus de 3 écarts-types). Sans ce garde-fou, de petits écarts dus au hasard des tirages, ou aux faiblesses des fins de donne simulées, faisaient jouer des coups étranges : refuser de prendre avec l'As en troisième main, ou faire une impasse au Valet en tenant As-Roi. Faire tomber les atouts en contrat à deux est en outre une règle ferme : la simulation peut choisir quel atout jouer, mais pas une autre couleur. Les fins de donne simulées à cartes ouvertes préféraient parfois, à tort, une autre entame (constaté sur une partie réelle ; neutre en duel). Le Monte-Carlo garde la main là où il apporte vraiment quelque chose : fins de donne, piccolo, défense contre misère.

### Enchères

- **Formule d'estimation des plis** pour chaque atout possible : honneurs, longueur d'atout, coupes possibles avec les couleurs courtes, longues couleurs sans atout. Elle a été calibrée sur des milliers de donnes simulées (`tools/calibrate.php`).
- **Simulations** de la main avec des mains adverses tirées au hasard, pour l'abondance, le chelem et les quatre misères (taux de réussite estimé).
- Chaque annonce possible reçoit une **espérance de points** (probabilité de réussite × gain, plus probabilité d'échec × perte, selon le barème). L'IA choisit la meilleure annonce si elle dépasse le seuil de prudence ; sinon elle passe.
- **Seuils** : on propose avec environ 4 plis estimés et au moins 4 atouts (3,6 plis après deux passes), on emballe avec environ 1,4 pli d'appoint. Pour une misère, il faut un taux de réussite simulé de 60 à 62 % (80 % pour la misère sur table) ; pour une abondance, environ 62 %.
- Il n'y a pas de niveau de difficulté : les IA jouent toujours au maximum de leurs possibilités.

### Règles tirées des exercices de l'école de whist belge

Nos IA ont passé les cas concrets du centre d'entraînement de whist-belgique.be compatibles avec nos règles (annonces, défense). Quatre règles en sont issues, chacune mesurée en duel d'annonces :

- **Piccolo** : interdit avec deux cartes prenantes (deux As, ou As-Roi dans une couleur). Effet nul en duel.
- **Pas de misère ni de piccolo à l'ouverture** : on attend qu'une couleur soit annoncée. −0,08 point par donne entre IA (des misères perdues quand tout le monde passe), gardé pour son réalisme.
- **Plis maîtres visibles** : les honneurs qui se suivent depuis l'As, et toute la longueur d'atout quand ils font tomber tous les atouts adverses. Quand ils atteignent le contrat d'une abondance ou d'un chelem, celui-ci est jugé sûr. Effet nul en duel, mais l'IA n'annonce plus une Abondance 10 avec onze plis maîtres.
- **Misère et cartes dangereuses** : un As ou un Roi est dangereux, sauf dans une couleur où il est accompagné d'au moins quatre cartes plus basses dont le 2 (précision d'un joueur). En misère étalée, la Dame aussi. L'écart de la petite misère en supprime une ; la grande misère n'en tolère aucune. −0,02 point par donne entre IA.

Sur 142 cas, les IA donnent la réponse jugée parfaite 76 fois et une réponse acceptable 4 fois ; 26 fois, elles choisissent une autre annonce de nos règles, souvent meilleure (grande misère sur table d'une main imprenable, solo du proposeur). Les 16 erreurs restantes portent presque toutes sur le seuil de la proposition et de l'emballage : l'école demande environ 5 plis sûrs pour proposer et 3 pour emballer, notre IA s'engage avec moins.

D'où deux **styles d'annonce**, au choix pour chaque table :

- **Audacieuses** (par défaut, car plus fortes en duel) : le réglage par duels décrit ci-dessous.
- **Prudentes** : en plus, il faut environ 5 plis sûrs pour proposer et 3 plis d'appoint pour emballer, comptés comme à l'école (honneurs qui se suivent depuis l'As, atouts quand ils font tomber ceux des adversaires, un peu de valeur pour les coupes). Avec ce style, les IA donnent la réponse parfaite à 96 cas sur 122 du questionnaire et ne commettent plus d'erreur ; mais face au style audacieux elles perdent 2,4 points par donne en duel (3,1 avec simulations), car elles laissent beaucoup de contrats à l'adversaire. Des seuils intermédiaires coûtent presque autant (−1,9 à −2,1).

### Réglage par duels duplicate (`tools/tune`)

Les paramètres des enchères (`Ai::$BP`) ont été réglés par duels « duplicate » : chaque donne est jouée deux fois, un réglage tenant les places Nord-Sud puis Est-Ouest, ce qui gomme presque toute la chance. On essaie pour chaque paramètre un cran au-dessus et un cran en dessous, et l'on ne garde un changement que s'il gagne nettement (24 000 donnes par essai).

Premier passage, trois changements retenus :

| Paramètre | Avant | Après | Gain mesuré |
|---|---|---|---|
| `accNeed` (plis d'appoint pour emballer) | 1,8 | 1,4 | +0,21 pt/donne |
| `partnerExp` (plis supposés chez le partenaire quand on propose) | 3,0 | 2,5 | +0,14 pt/donne |
| `propAssumed` (plis supposés chez celui qui propose, pour emballer) | 4,8 | 5,3 | +0,11 pt/donne |

Ensemble, ils rapportent +0,62 ± 0,05 point par donne sur 72 000 donnes avec le jeu heuristique, et +0,51 ± 0,10 avec le jeu Monte-Carlo, contre l'ancien réglage. En clair, l'IA emballe plus volontiers.

Le réglage proposait aussi d'alléger de moitié la pénalité des misères (couleurs sans le 2), ce qui fait annoncer environ 50 % de petites misères en plus. Le gain tombe de +0,17 à +0,05 point par donne quand la défense joue en Monte-Carlo : il dépend surtout de la faiblesse de la défense. Ce changement n'a pas été retenu. Les autres paramètres (seuils des misères et des abondances, préférence pour le solo, etc.) sont déjà à leur optimum, à la précision des mesures près.

### Réseau de neurones (`tools/nn`, option du jeu)

Le réseau apprend à imiter l'IA experte : pour chaque position, il prédit la valeur de chaque carte calculée par les simulations. Il reçoit les mains, les cartes jouées par chacun, le pli en cours et le contrat (673 entrées, couleurs renumérotées pour que l'atout soit toujours la première). Depuis la version 5, il reçoit aussi des repères de joueur calculés pour lui (`Nn::derive`, 183 entrées). Il ne voit pas encore les enchères ni les appels.

| Version | Données | Résultat contre les règles de jeu seules |
|---|---|---|
| 1 et 2 | 9 000 à 40 000 positions | −1,8 point par donne |
| 3 (512 neurones) | 4 millions de positions (100 000 donnes, une nuit de calcul) | −0,03 ± 0,09 ; +0,24 ± 0,05 en ne l'utilisant que pour les emballages, solos et trous |
| 4 (enchères et appels en entrée, contrats rares privilégiés) | 2,8 millions | −0,36 ± 0,08 ; jeu mixte −0,17 ± 0,05 (abandonnée) |
| 5 (repères de joueur : cartes maîtresses, cartes dehors, qui peut couper, qui mène le pli, plis à faire) | 6,9 millions (données v3 et v4 converties) | jeu mixte **+0,73 ± 0,07** ; sans les repères, mêmes données : +0,25 ± 0,07 |
| 6 (+ qui peut encore détenir chaque carte) | 6,9 millions | jeu mixte +0,42 ± 0,07 (abandonnée : trop d'entrées) |
| 7c (format de la v5) | 10,8 millions (dont 4 millions produits par l'IA actuelle, avec appels et règles fermes) | jeu mixte **+0,81 ± 0,07** ; dans l'IA experte : +0,05 ± 0,11 contre l'IA experte habituelle (12 000 donnes) |

Faire davantage confiance au réseau dans l'IA experte (les simulations ne le remplacent que si leur avantage est deux ou quatre fois plus net) coûte −0,09 ± 0,13 et −0,31 ± 0,13 point par donne : les simulations le corrigent à bon escient.

La version 7c, en service dans le jeu, est meilleure que les règles dans les emballages, trous et solos (la version 3 aussi, dans une moindre mesure), mais nettement moins bonne dans les misères et abondances, plus rares dans ses données. Dans le jeu, l'IA experte s'en sert toujours comme coup de départ pour les emballages, solos et trous (le choix n'est plus proposé aux joueurs, les deux coups de départ étant à force égale) ; les simulations le vérifient comme elles vérifient les règles, et faire tomber les atouts reste une règle ferme.

### Calibration et statistiques d'auto-jeu

Les simulations d'enchères pour les misères supposent une défense qui voit la main du déclarant, ce qui donne une estimation prudente. Face à la défense de l'IA, les taux réels concordent avec les taux simulés (`tools/calibrate-mis.php`).

Résultats sur 80 donnes d'auto-jeu : emballages réussis dans 97 % des cas, trous dans 84 %, « seul 6 » dans 60 %. La plupart des misères annoncées passent. Environ 5 % des donnes se terminent par « tout le monde passe ». Une décision de jeu prend en moyenne 20 ms (100 ms au maximum), une enchère environ 10 ms.

## 3. Sources

- Sporza, « 5 gouden tips waarmee je nooit meer op je donder krijgt bij het wiezen » : <https://sporza.be/nl/2020/03/07/10-gouden-tips-waarmee-je-altijd-wint-bij-het-wiezen/>
- pagat.com, variante belge du whist à annonces : <https://www.pagat.com/boston/kleurenwiezen.html>
- pagat.com, Solo Whist : <https://www.pagat.com/boston/solowhist.html>
- Rarepike, Whist Strategy Guide : <https://rarepike.com/whist/strategy/>
- Rarepike, Whist Partnership Strategy : <https://rarepike.com/whist/partnership-strategy/>
- Leukste Bordspellen, Wiezen spelregels & tips : <https://www.leukstebordspellen.nl/spelregels/wiezen-spelregels/>
- Wikibooks, Kaartspel/Wiezen : <https://nl.wikibooks.org/wiki/Kaartspel/Wiezen>
- Wikipedia : <https://en.wikipedia.org/wiki/Colour_whist>
- Règlement officiel et barème des points.
