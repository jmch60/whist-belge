# Installation

Le jeu est fait de simples fichiers : pas de base de données à créer, rien à compiler. Il lui faut seulement **PHP 7.4 ou plus récent** (développé et testé avec PHP 8.3) et son extension `mbstring`. L'extension `pdo_sqlite` est facultative : elle active les comptes des joueurs.

- [Essayer le jeu sur son ordinateur](#essayer-le-jeu-sur-son-ordinateur)
- [L'installer sur un hébergement web](#linstaller-sur-un-hébergement-web)
- [Réglages facultatifs](#réglages-facultatifs)
- [Mettre à jour et sauvegarder](#mettre-à-jour-et-sauvegarder)
- [En cas de problème](#en-cas-de-problème)

## Essayer le jeu sur son ordinateur

**1. Télécharger le jeu.** Sur la page GitHub du projet, bouton **Code**, puis **Download ZIP**. Décompressez l'archive.

**2. Installer PHP**, s'il ne l'est pas déjà :

| Système | Commande |
|---|---|
| Windows | `winget install PHP.PHP.8.3` |
| macOS (avec Homebrew) | `brew install php` |
| Debian, Ubuntu | `sudo apt install php-cli php-mbstring php-sqlite3` |

**3. Lancer le jeu.** Ouvrez un terminal dans le dossier décompressé (celui qui contient `README.md`), puis tapez :

Sous Windows :

```powershell
php -d extension_dir=ext -d extension=mbstring -d extension=pdo_sqlite -S localhost:8765 -t public
```

Sous macOS et Linux :

```bash
php -S localhost:8765 -t public
```

**4. Jouer.** Ouvrez <http://localhost:8765> dans votre navigateur. Pour arrêter, faites **Ctrl+C** dans le terminal.

Cette méthode convient pour essayer le jeu ou le modifier. Pour jouer avec des amis, installez-le sur un hébergement web : le serveur intégré de PHP ne protège pas les dossiers internes.

## L'installer sur un hébergement web

Un hébergement mutualisé classique suffit (PHP et Apache).

1. Copiez **le contenu du dossier `public/`** dans un dossier de votre site, par FTP ou SFTP, par exemple `www/whist/`. Les autres dossiers ne servent qu'au développement.
2. Vérifiez que les fichiers `.htaccess` ont bien été copiés : certains logiciels FTP masquent les fichiers dont le nom commence par un point. Ils interdisent l'accès direct aux dossiers `lib/` et `data/`.
3. Vérifiez que PHP peut écrire dans le dossier `data/` et ses sous-dossiers. C'est le cas par défaut sur la plupart des hébergements.
4. Ouvrez l'adresse du dossier dans un navigateur, par exemple `https://www.exemple.fr/whist/`, et lancez une partie contre l'ordinateur.
5. Vérifiez la protection : l'adresse `https://www.exemple.fr/whist/data/` doit répondre « accès interdit » (erreur 403).

Pour jouer entre amis, choisissez **Créer une table entre amis** et donnez-leur le code affiché. Le micro ne fonctionne que si le site est en `https`.

### Avec Nginx

Nginx ignore les fichiers `.htaccess`. Interdisez vous-même les deux dossiers internes, en plaçant cette règle avant celle qui traite les fichiers PHP (exemple à adapter à votre dossier) :

```nginx
location ~ ^/whist/(lib|data)/ { deny all; }
```

## Réglages facultatifs

### Comptes des joueurs

Rien à faire : si l'extension `pdo_sqlite` est présente, la base est créée toute seule dans `data/comptes/` à la première utilisation. Sans elle, on joue en invité.

### Envoi des e-mails

Un joueur peut indiquer son adresse pour réinitialiser un mot de passe oublié. Le jeu lui envoie alors un lien.

**1. Indiquez l'adresse de votre site (obligatoire).** Créez le fichier `data/comptes/site.php` avec l'adresse complète du jeu :

```php
<?php
if (!defined('WHIST')) { http_response_code(404); exit; }
return ['adresse' => 'https://www.exemple.fr/whist/'];
```

Sans ce fichier, aucun e-mail n'est envoyé. Le jeu ne devine pas son adresse, car celle qu'annonce une requête peut être falsifiée pour envoyer un joueur vers un faux site. Seule exception : un essai sur votre ordinateur, à l'adresse `localhost`.

**2. Choisissez la boîte d'envoi (facultatif).** Par défaut, le jeu utilise la fonction `mail()` de l'hébergement. Pour passer par votre propre boîte, créez le fichier `data/comptes/smtp.php` :

```php
<?php
if (!defined('WHIST')) { http_response_code(404); exit; }
return [
    'hote'        => 'smtp.exemple.fr',
    'port'        => 465,               // 465 (SSL) ou 587 (STARTTLS)
    'utilisateur' => 'jeu@exemple.fr',
    'motdepasse'  => 'votre-mot-de-passe',
    'de'          => 'jeu@exemple.fr',
];
```

Ce fichier contient un mot de passe : ne le publiez jamais. Il demande aussi l'extension PHP `openssl`.

### Administrateur

Un administrateur voit les statistiques du site et la liste des inscrits. Créez d'abord un compte dans le jeu, puis le fichier `data/comptes/admin.php` avec son pseudo :

```php
<?php
if (!defined('WHIST')) { http_response_code(404); exit; }
return ['VotrePseudo'];
```

## Mettre à jour et sauvegarder

- **Mettre à jour :** remplacez tous les fichiers du jeu, **sauf le dossier `data/`**, qui contient les parties et les comptes.
- **Sauvegarder :** copiez le dossier `data/`, de préférence quand personne ne joue.
- Les tables inactives depuis plus de 3 jours sont supprimées automatiquement.

## En cas de problème

| Ce que vous voyez | À vérifier |
|---|---|
| La page s'affiche, mais aucune partie ne démarre | L'extension `mbstring` est-elle active ? PHP peut-il écrire dans `data/rooms/` ? |
| « Les comptes ne sont pas disponibles sur ce serveur » | L'extension `pdo_sqlite` n'est pas active. Le jeu fonctionne sans comptes. |
| Erreur 500 dès l'ouverture de la page | L'hébergeur refuse peut-être une ligne du fichier `.htaccess`, par exemple `Options -Indexes`. |
| « Micro refusé ou indisponible » | Le site est-il en `https` ? Le navigateur a-t-il l'autorisation d'utiliser le micro ? |
| « L'envoi d'e-mails n'est pas encore réglé sur ce site » | Créez le fichier `data/comptes/site.php` ([explications](#envoi-des-e-mails)). |
| Les e-mails n'arrivent pas | Regardez les indésirables, puis le journal `data/comptes/envois.log`. |
| Pas de son | Vérifiez le bouton du son en haut de l'écran, puis touchez la table : les navigateurs attendent un premier geste. |
