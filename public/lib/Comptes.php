<?php
/**
 * Comptes de joueurs (facultatifs) et statistiques, dans une base SQLite.
 *
 * Sécurité :
 * - la base est rangée dans data/comptes/ (accès web interdit par .htaccess), sous un nom de fichier aléatoire ;
 * - mots de passe hachés par password_hash (bcrypt), jamais stockés ni journalisés en clair ;
 * - session : jeton aléatoire de 256 bits dans un cookie HttpOnly, SameSite=Lax (Secure en HTTPS) ;
 *   la base n'en garde que l'empreinte SHA-256 ;
 * - toutes les requêtes sont préparées ; tentatives de connexion et demandes de réinitialisation limitées ;
 * - l'e-mail est facultatif et ne sert qu'à la réinitialisation du mot de passe.
 */
final class Comptes
{
    const COOKIE = 'whist_session';
    const DUREE_SESSION = 60 * 86400;
    const FAMILLES = ['E' => 'Emballage', 'S' => 'Seul', 'TROU' => 'Trou', 'TROUR' => 'Trou royal', 'PM' => 'Petite misère', 'PCSM' => 'Piccolissimo', 'PIC' => 'Piccolo',
        'GM' => 'Grande misère', 'GMT' => 'Grande misère sur table', 'AB' => 'Abondance', 'PC' => 'Petit chelem', 'GC' => 'Grand chelem'];

    private static $db = null;
    private static $moi = false;

    static function dossier(): string { return dirname(__DIR__) . '/data/comptes'; }

    static function db(): PDO
    {
        if (self::$db) return self::$db;
        $dir = self::dossier();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        foreach (['.htaccess' => "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n", 'index.html' => ''] as $f => $c)
            if (!is_file("$dir/$f")) @file_put_contents("$dir/$f", $c);
        // nom de fichier aléatoire, conservé dans un fichier PHP qui ne renvoie rien s'il est appelé par le web
        $cfg = "$dir/config.php";
        if (!is_file($cfg)) @file_put_contents($cfg, "<?php if (!defined('WHIST')) { http_response_code(404); exit; }\nreturn " . var_export(['base' => 'whist-' . bin2hex(random_bytes(12)) . '.sqlite'], true) . ";\n", LOCK_EX);
        if (!defined('WHIST')) define('WHIST', 1);
        $conf = require $cfg;
        $db = new PDO('sqlite:' . $dir . '/' . $conf['base'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 3000;');
        $db->exec("
            CREATE TABLE IF NOT EXISTS joueurs (id INTEGER PRIMARY KEY, pseudo TEXT NOT NULL UNIQUE COLLATE NOCASE, hash TEXT NOT NULL,
                email TEXT, classement INTEGER NOT NULL DEFAULT 1, cree INTEGER NOT NULL, vu INTEGER);
            CREATE TABLE IF NOT EXISTS sessions (jeton TEXT PRIMARY KEY, joueur INTEGER NOT NULL REFERENCES joueurs(id) ON DELETE CASCADE, expire INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS reinit (jeton TEXT PRIMARY KEY, joueur INTEGER NOT NULL REFERENCES joueurs(id) ON DELETE CASCADE, expire INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS tentatives (cle TEXT NOT NULL, t INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS tentatives_cle ON tentatives(cle, t);
            CREATE TABLE IF NOT EXISTS donnes (id INTEGER PRIMARY KEY, t INTEGER NOT NULL, partie TEXT NOT NULL, no INTEGER NOT NULL,
                label TEXT, record TEXT NOT NULL, places TEXT NOT NULL, UNIQUE(partie, no));
            CREATE TABLE IF NOT EXISTS participations (donne INTEGER NOT NULL REFERENCES donnes(id) ON DELETE CASCADE,
                joueur INTEGER NOT NULL REFERENCES joueurs(id) ON DELETE CASCADE, siege INTEGER NOT NULL, points INTEGER NOT NULL,
                declarant INTEGER NOT NULL, reussi INTEGER, famille TEXT NOT NULL, PRIMARY KEY (donne, joueur));
            CREATE INDEX IF NOT EXISTS participations_joueur ON participations(joueur);
            CREATE TABLE IF NOT EXISTS confirmations (jeton TEXT PRIMARY KEY, joueur INTEGER NOT NULL REFERENCES joueurs(id) ON DELETE CASCADE,
                email TEXT NOT NULL, expire INTEGER NOT NULL);
        ");
        $cols = array_column($db->query('PRAGMA table_info(joueurs)')->fetchAll(), 'name');
        if (!in_array('email_ok', $cols, true)) $db->exec('ALTER TABLE joueurs ADD COLUMN email_ok INTEGER NOT NULL DEFAULT 0');
        return self::$db = $db;
    }

    static function disponible(): bool { return class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true); }

    // ------------------------------------------------------------------ session

    /** Dossier public du jeu, d'après l'adresse demandée (et non le script : sur le site, l'API passe par un relais). */
    static function chemin(): string
    {
        $p = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $p = substr($p, -1) === '/' ? $p : str_replace('\\', '/', dirname($p));
        return rtrim($p, '/') . '/';
    }

    /**
     * Adresse de la page du jeu, pour les liens envoyés par e-mail. Elle est lue dans data/comptes/site.php
     * (jamais versionné), qui renvoie ['adresse' => 'https://www.exemple.fr/whist/'].
     * L'adresse annoncée par la requête (en-tête Host) peut être falsifiée : elle n'est acceptée que sur un ordinateur local.
     * Renvoie null si l'adresse n'est pas réglée : aucun lien n'est alors envoyé.
     */
    private static function lienJeu(): ?string
    {
        $f = self::dossier() . '/site.php';
        if (is_file($f)) {
            if (!defined('WHIST')) define('WHIST', 1);
            $c = require $f;
            $a = is_array($c) ? trim((string)($c['adresse'] ?? '')) : '';
            if (!preg_match('~^https?://[a-z0-9.\-]+(:\d+)?(/[^\s?#]*)?$~i', $a)) return null;
            return preg_match('~/[^/]+\.(html?|php)$~i', $a) ? $a : rtrim($a, '/') . '/index.html';
        }
        $hote = $_SERVER['HTTP_HOST'] ?? '';
        $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        return $local && preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/iD', $hote) ? "http://$hote" . self::chemin() . 'index.html' : null;
    }

    /** Note dans le journal d'envoi qu'un e-mail n'est pas parti, faute d'adresse du site. */
    private static function adresseManquante(string $sujet): void
    {
        @file_put_contents(self::dossier() . '/envois.log', date('c') . " | $sujet | NON ENVOYÉ : adresse du site absente ou invalide (à régler dans data/comptes/site.php)\n", FILE_APPEND | LOCK_EX);
    }
    private static function https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'); }

    private static function poserCookie(string $val, int $expire): void
    {
        setcookie(self::COOKIE, $val, ['expires' => $expire, 'path' => self::chemin(), 'httponly' => true, 'samesite' => 'Lax', 'secure' => self::https()]);
    }

    /** Joueur connecté (['id', 'pseudo', 'email', 'classement']) ou null. */
    static function moi(): ?array
    {
        if (self::$moi !== false) return self::$moi;
        self::$moi = null;
        $tok = $_COOKIE[self::COOKIE] ?? '';
        if (!self::disponible() || !preg_match('/^[a-f0-9]{64}$/', $tok)) return null;
        $q = self::db()->prepare('SELECT j.id, j.pseudo, j.email, j.email_ok, j.classement FROM sessions s JOIN joueurs j ON j.id = s.joueur WHERE s.jeton = ? AND s.expire > ?');
        $q->execute([hash('sha256', $tok), time()]);
        $j = $q->fetch();
        if ($j) { $j['id'] = (int)$j['id']; $j['classement'] = (int)$j['classement']; $j['email_ok'] = (int)$j['email_ok']; $j['admin'] = self::estAdmin($j) ? 1 : 0; self::$moi = $j; }
        return self::$moi;
    }

    private static function ouvrirSession(int $id): void
    {
        $tok = bin2hex(random_bytes(32));
        $db = self::db();
        $db->prepare('DELETE FROM sessions WHERE expire < ?')->execute([time()]);
        $db->prepare('INSERT INTO sessions (jeton, joueur, expire) VALUES (?, ?, ?)')->execute([hash('sha256', $tok), $id, time() + self::DUREE_SESSION]);
        $db->prepare('UPDATE joueurs SET vu = ? WHERE id = ?')->execute([time(), $id]);
        self::poserCookie($tok, time() + self::DUREE_SESSION);
        self::charger($id); // le cookie ne revient qu'à la requête suivante : on charge le joueur tout de suite
    }

    private static function charger(int $id): array
    {
        $q = self::db()->prepare('SELECT id, pseudo, email, email_ok, classement FROM joueurs WHERE id = ?');
        $q->execute([$id]);
        $j = $q->fetch();
        $j['id'] = (int)$j['id']; $j['classement'] = (int)$j['classement']; $j['email_ok'] = (int)$j['email_ok']; $j['admin'] = self::estAdmin($j) ? 1 : 0;
        return self::$moi = $j;
    }

    static function deconnecter(): void
    {
        $tok = $_COOKIE[self::COOKIE] ?? '';
        if ($tok !== '' && self::disponible()) self::db()->prepare('DELETE FROM sessions WHERE jeton = ?')->execute([hash('sha256', $tok)]);
        self::poserCookie('', time() - 3600);
        self::$moi = null;
    }

    // --------------------------------------------------------- limites d'essais

    private static function cleTentative(string $quoi): string { return hash('sha256', $quoi . '|' . ($_SERVER['REMOTE_ADDR'] ?? '')); }

    /** Lève une erreur si trop d'essais récents ; sinon enregistre celui-ci. */
    private static function limiter(array $cles, int $max, int $fenetre): void
    {
        $db = self::db();
        $db->prepare('DELETE FROM tentatives WHERE t < ?')->execute([time() - 86400]);
        foreach ($cles as $c) {
            $q = $db->prepare('SELECT COUNT(*) FROM tentatives WHERE cle = ? AND t > ?');
            $q->execute([$c, time() - $fenetre]);
            if ((int)$q->fetchColumn() >= $max) throw new RuntimeException('Trop de tentatives. Réessayez dans quelques minutes.', 429);
        }
        foreach ($cles as $c) $db->prepare('INSERT INTO tentatives (cle, t) VALUES (?, ?)')->execute([$c, time()]);
    }

    private static function effacerTentatives(array $cles): void
    {
        foreach ($cles as $c) self::db()->prepare('DELETE FROM tentatives WHERE cle = ?')->execute([$c]);
    }

    // ---------------------------------------------------------------- comptes

    static function pseudoValide(string $p): bool { return (bool)preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _.\-]{1,14}[\p{L}\p{N}]$/u', $p); }

    private static function verifierMotDePasse(string $m): void
    {
        if (mb_strlen($m) < 8) throw new RuntimeException('Le mot de passe doit faire au moins 8 caractères.', 400);
        if (strlen($m) > 72) throw new RuntimeException('Le mot de passe est trop long (72 octets au plus).', 400);
    }

    private static function verifierEmail(string $e): ?string
    {
        $e = trim($e);
        if ($e === '') return null;
        if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 120) throw new RuntimeException('Adresse e-mail invalide.', 400);
        return $e;
    }

    static function inscrire(string $pseudo, string $mdp, string $email): array
    {
        $pseudo = trim($pseudo);
        if (!self::pseudoValide($pseudo)) throw new RuntimeException('Pseudo invalide : 3 à 16 lettres, chiffres, espaces, points, tirets ou soulignés.', 400);
        self::verifierMotDePasse($mdp);
        $email = self::verifierEmail($email);
        self::limiter([self::cleTentative('inscription')], 10, 3600);
        $db = self::db();
        $q = $db->prepare('SELECT 1 FROM joueurs WHERE pseudo = ?');
        $q->execute([$pseudo]);
        if ($q->fetch()) throw new RuntimeException('Ce pseudo est déjà pris.', 409);
        $db->prepare('INSERT INTO joueurs (pseudo, hash, email, cree) VALUES (?, ?, ?, ?)')->execute([$pseudo, password_hash($mdp, PASSWORD_DEFAULT), $email, time()]);
        $id = (int)$db->lastInsertId();
        self::ouvrirSession($id);
        $envoye = $email ? self::envoyerConfirmation($id, $pseudo, $email) : null;
        return self::moi() + ['lien_envoye' => $envoye];
    }

    static function connecter(string $pseudo, string $mdp): array
    {
        $pseudo = trim($pseudo);
        $cles = [self::cleTentative('connexion'), hash('sha256', 'pseudo|' . mb_strtolower($pseudo))];
        self::limiter($cles, 8, 900);
        $q = self::db()->prepare('SELECT id, hash FROM joueurs WHERE pseudo = ?');
        $q->execute([$pseudo]);
        $j = $q->fetch();
        // même travail de hachage que le compte existe ou non (pas d'indice sur les pseudos inscrits)
        $ok = password_verify($mdp, $j ? $j['hash'] : '$2y$10$JZeeRh1v0JeVaUSJpm2CvuAMFwGHTedcnHdpwm1tYVvfEZcDXHOx6');
        if (!$j || !$ok) throw new RuntimeException('Pseudo ou mot de passe incorrect.', 401);
        if (password_needs_rehash($j['hash'], PASSWORD_DEFAULT))
            self::db()->prepare('UPDATE joueurs SET hash = ? WHERE id = ?')->execute([password_hash($mdp, PASSWORD_DEFAULT), $j['id']]);
        self::effacerTentatives($cles);
        self::ouvrirSession((int)$j['id']);
        return self::moi();
    }

    static function modifierProfil(array $in): array
    {
        $moi = self::moi();
        if (!$moi) throw new RuntimeException('Connectez-vous d\'abord.', 401);
        $db = self::db();
        $envoye = null;
        if (array_key_exists('email', $in)) {
            $email = self::verifierEmail((string)$in['email']);
            if ($email !== $moi['email']) {
                $db->prepare('UPDATE joueurs SET email = ?, email_ok = 0 WHERE id = ?')->execute([$email, $moi['id']]);
                $db->prepare('DELETE FROM confirmations WHERE joueur = ?')->execute([$moi['id']]);
                if ($email) $envoye = self::envoyerConfirmation($moi['id'], $moi['pseudo'], $email);
            }
        }
        if (array_key_exists('classement', $in)) $db->prepare('UPDATE joueurs SET classement = ? WHERE id = ?')->execute([$in['classement'] ? 1 : 0, $moi['id']]);
        if (!empty($in['nouveau'])) {
            $q = $db->prepare('SELECT hash FROM joueurs WHERE id = ?'); $q->execute([$moi['id']]);
            self::limiter([self::cleTentative('mdp')], 8, 900);
            if (!password_verify((string)($in['actuel'] ?? ''), $q->fetchColumn())) throw new RuntimeException('Mot de passe actuel incorrect.', 401);
            self::verifierMotDePasse((string)$in['nouveau']);
            $db->prepare('UPDATE joueurs SET hash = ? WHERE id = ?')->execute([password_hash((string)$in['nouveau'], PASSWORD_DEFAULT), $moi['id']]);
            $db->prepare('DELETE FROM sessions WHERE joueur = ?')->execute([$moi['id']]);
            self::ouvrirSession($moi['id']);
        }
        return self::charger($moi['id']) + ['lien_envoye' => $envoye];
    }

    /** Suppression définitive du compte et de ses statistiques (les donnes restent, sans lien avec lui). */
    static function supprimer(string $mdp): void
    {
        $moi = self::moi();
        if (!$moi) throw new RuntimeException('Connectez-vous d\'abord.', 401);
        $q = self::db()->prepare('SELECT hash FROM joueurs WHERE id = ?'); $q->execute([$moi['id']]);
        self::limiter([self::cleTentative('suppression')], 8, 900);
        if (!password_verify($mdp, $q->fetchColumn())) throw new RuntimeException('Mot de passe incorrect.', 401);
        self::db()->prepare('DELETE FROM joueurs WHERE id = ?')->execute([$moi['id']]);
        self::poserCookie('', time() - 3600);
        self::$moi = null;
    }

    // ------------------------------------------------- mot de passe oublié

    /** Envoie un lien de réinitialisation si un compte avec e-mail correspond (réponse identique sinon). */
    static function demanderReinit(string $qui): void
    {
        self::limiter([self::cleTentative('reinit')], 5, 3600);
        // vérifié avant de chercher le compte : la réponse ne dit rien sur les pseudos inscrits
        $page = self::lienJeu();
        if (!$page) {
            self::adresseManquante('Whist : nouveau mot de passe');
            throw new RuntimeException('L\'envoi d\'e-mails n\'est pas encore réglé sur ce site. Contactez son administrateur.', 503);
        }
        $qui = trim($qui);
        $q = self::db()->prepare('SELECT id, pseudo, email FROM joueurs WHERE (pseudo = ? OR email = ? COLLATE NOCASE) AND email IS NOT NULL AND email_ok = 1');
        $q->execute([$qui, $qui]);
        $j = $q->fetch();
        if (!$j) return;
        $tok = bin2hex(random_bytes(32));
        self::db()->prepare('DELETE FROM reinit WHERE joueur = ? OR expire < ?')->execute([$j['id'], time()]);
        self::db()->prepare('INSERT INTO reinit (jeton, joueur, expire) VALUES (?, ?, ?)')->execute([hash('sha256', $tok), $j['id'], time() + 3600]);
        $lien = $page . '?reinit=' . $tok;
        self::envoyer($j['email'], 'Whist : nouveau mot de passe', "Bonjour {$j['pseudo']},\n\nPour choisir un nouveau mot de passe pour le jeu de whist, ouvrez ce lien (valable une heure) :\n$lien\n\n"
            . "Si vous n'avez rien demandé, ignorez simplement ce message : votre mot de passe actuel reste valable.\n");
    }

    /**
     * Configuration SMTP facultative : data/comptes/smtp.php (jamais versionné), qui renvoie
     * ['hote' => 'smtp.exemple.fr', 'port' => 465, 'utilisateur' => 'adresse@domaine', 'motdepasse' => '…', 'de' => 'adresse@domaine'].
     * Sans elle, on utilise mail().
     */
    private static function smtpConfig(): ?array
    {
        $f = self::dossier() . '/smtp.php';
        if (!is_file($f)) return null;
        if (!defined('WHIST')) define('WHIST', 1);
        $c = require $f;
        return is_array($c) && !empty($c['hote']) && !empty($c['utilisateur']) && !empty($c['motdepasse']) && strpos($c['motdepasse'], 'METTEZ') === false ? $c : null;
    }

    /** Envoi par SMTP authentifié (SSL direct sur le port 465, ou STARTTLS sur 587). Lève une exception en cas d'échec. */
    /** Trace de la dernière conversation SMTP (réponses du serveur ; identifiants jamais notés). */
    private static $trace = [];

    /** Adresse masquée pour le journal : pre…enom(11)@exemple.fr */
    private static function masquer(string $a): string
    {
        [$l, $d] = array_pad(explode('@', $a, 2), 2, '');
        $n = mb_strlen($l);
        return ($n <= 4 ? mb_substr($l, 0, 1) . '…' : mb_substr($l, 0, 3) . '…' . mb_substr($l, -4)) . "($n)@$d";
    }

    private static function envoyerSmtp(array $c, string $a, string $sujet, string $corps): void
    {
        self::$trace = [];
        $port = (int)($c['port'] ?? 465);
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $s = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $c['hote'] . ':' . $port, $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new RuntimeException("connexion à {$c['hote']}:$port impossible ($es)");
        stream_set_timeout($s, 15);
        $lire = function () use ($s) { $r = ''; while (($l = fgets($s, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
        $cmd = function (string $ligne, array $attendus, string $quoi) use ($s, $lire) {
            if ($ligne !== '') fwrite($s, $ligne . "\r\n");
            $r = $lire();
            self::$trace[] = $quoi . ' → ' . trim(preg_replace('/\s+/', ' ', substr($r, 0, 160)));
            if (!in_array((int)substr($r, 0, 3), $attendus, true)) throw new RuntimeException("$quoi refusé : " . trim(substr($r, 0, 200)));
            return $r;
        };
        // nom annoncé au serveur : le domaine de l'adresse d'envoi (celui du serveur web peut différer derrière un relais)
        $moi = preg_replace('/[^a-z0-9.\-]/i', '', substr(strrchr($c['de'] ?? $c['utilisateur'], '@') ?: '@localhost', 1));
        self::$trace[] = "nom annoncé : $moi";
        $cmd('', [220], 'accueil');
        $cmd("EHLO $moi", [250], 'EHLO');
        if ($port !== 465) {
            $cmd('STARTTLS', [220], 'STARTTLS');
            if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('chiffrement TLS impossible');
            $cmd("EHLO $moi", [250], 'EHLO');
        }
        $cmd('AUTH LOGIN', [334], 'AUTH');
        $cmd(base64_encode($c['utilisateur']), [334], 'identifiant');
        $cmd(base64_encode($c['motdepasse']), [235], 'mot de passe');
        $de = $c['de'] ?? $c['utilisateur'];
        $cmd("MAIL FROM:<$de>", [250], 'expéditeur');
        $cmd("RCPT TO:<$a>", [250, 251], 'destinataire');
        $cmd('DATA', [354], 'DATA');
        $hdr = 'Date: ' . date('r') . "\r\nFrom: Whist <$de>\r\nTo: <$a>\r\nSubject: =?UTF-8?B?" . base64_encode($sujet) . "?=\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($de, '@'), 1) . ">\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
        $msg = $hdr . "\r\n" . chunk_split(base64_encode($corps), 76, "\r\n");
        fwrite($s, $msg . "\r\n.\r\n");
        $cmd('', [250], 'envoi');
        fwrite($s, "QUIT\r\n");
        fclose($s);
    }

    private static function envoyer(string $a, string $sujet, string $corps): bool
    {
        $dom = substr(strrchr($a, '@') ?: '', 1);
        $c = self::smtpConfig();
        // 'hote' => 'mail' : passer par les scripts e-mails de l'hébergement, avec l'adresse d'envoi configurée
        if ($c && $c['hote'] !== 'mail') {
            try {
                self::envoyerSmtp($c, $a, $sujet, $corps);
                // lien contenu dans le message, jeton masqué (pour vérifier l'adresse générée)
                if (preg_match('~https?://\S+~', $corps, $l)) self::$trace[] = 'lien : ' . preg_replace('/=[0-9a-f]{16,}/', '=…', $l[0]);
                @file_put_contents(self::dossier() . '/envois.log', date('c') . " | $sujet | " . self::masquer($a) . " | SMTP {$c['hote']} | accepté\n    " . implode("\n    ", self::$trace) . "\n", FILE_APPEND | LOCK_EX);
                return true;
            } catch (Throwable $e) {
                @file_put_contents(self::dossier() . '/envois.log', date('c') . " | $sujet | " . self::masquer($a) . " | SMTP {$c['hote']} | ÉCHEC : " . $e->getMessage() . "\n    " . implode("\n    ", self::$trace) . "\n", FILE_APPEND | LOCK_EX);
                return false;
            }
        }
        $hote = preg_replace('/^www\./i', '', (string)parse_url((string)self::lienJeu(), PHP_URL_HOST)) ?: 'localhost';
        $de = $c['de'] ?? "noreply@$hote";
        $entetes = "From: Whist <$de>\r\nReply-To: $de\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
        $err = '';
        set_error_handler(function ($n, $m) use (&$err) { $err = $m; return true; });
        // -f : adresse d'expéditeur de l'enveloppe, demandée par les serveurs d'envoi des hébergeurs mutualisés
        $ok = mail($a, '=?UTF-8?B?' . base64_encode($sujet) . '?=', $corps, $entetes, '-f' . $de);
        restore_error_handler();
        // journal d'envoi (dossier protégé) : jamais l'adresse complète, seulement son domaine
        $dom = substr(strrchr($a, '@') ?: '', 1);
        @file_put_contents(self::dossier() . '/envois.log', date('c') . " | $sujet | @$dom | de $de | " . ($ok ? 'accepté' : 'REFUSÉ') . ($err ? " | $err" : '') . "\n", FILE_APPEND | LOCK_EX);
        return $ok;
    }

    /** Lien de confirmation de l'adresse e-mail (valable 3 jours). Renvoie false si l'e-mail n'a pas pu partir. */
    private static function envoyerConfirmation(int $id, string $pseudo, string $email): bool
    {
        $page = self::lienJeu();
        if (!$page) { self::adresseManquante('Whist : confirmez votre adresse'); return false; }
        $tok = bin2hex(random_bytes(32));
        $db = self::db();
        $db->prepare('DELETE FROM confirmations WHERE joueur = ? OR expire < ?')->execute([$id, time()]);
        $db->prepare('INSERT INTO confirmations (jeton, joueur, email, expire) VALUES (?, ?, ?, ?)')->execute([hash('sha256', $tok), $id, $email, time() + 3 * 86400]);
        $lien = $page . '?confirmer=' . $tok;
        return self::envoyer($email, 'Whist : confirmez votre adresse', "Bonjour $pseudo,\n\nPour confirmer votre adresse e-mail sur le jeu de whist, ouvrez ce lien (valable trois jours) :\n$lien\n\n"
            . "Elle servira uniquement à vous envoyer un lien si vous oubliez votre mot de passe.\n"
            . "Si vous n'avez pas créé de compte, ignorez ce message : l'adresse ne sera pas utilisée.\n");
    }

    static function renvoyerConfirmation(): void
    {
        $moi = self::moi();
        if (!$moi) throw new RuntimeException('Connectez-vous d\'abord.', 401);
        if (!$moi['email']) throw new RuntimeException('Aucune adresse e-mail à confirmer.', 400);
        if ($moi['email_ok']) throw new RuntimeException('Votre adresse est déjà confirmée.', 400);
        self::limiter([self::cleTentative('confirmation')], 5, 3600);
        if (!self::envoyerConfirmation($moi['id'], $moi['pseudo'], $moi['email']))
            throw new RuntimeException('Le lien n\'a pas pu être envoyé. Contactez l\'administrateur du site.', 503);
    }

    /** Confirme l'adresse si le lien est valable et que l'adresse n'a pas changé depuis. */
    static function confirmer(string $tok): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $tok)) throw new RuntimeException('Lien de confirmation invalide ou expiré.', 400);
        self::limiter([self::cleTentative('confirmer')], 20, 900);
        $db = self::db();
        $q = $db->prepare('SELECT c.joueur, c.email, j.pseudo FROM confirmations c JOIN joueurs j ON j.id = c.joueur WHERE c.jeton = ? AND c.expire > ? AND j.email = c.email');
        $q->execute([hash('sha256', $tok), time()]);
        $c = $q->fetch();
        if (!$c) throw new RuntimeException('Lien de confirmation invalide ou expiré.', 400);
        $db->prepare('UPDATE joueurs SET email_ok = 1 WHERE id = ?')->execute([$c['joueur']]);
        $db->prepare('DELETE FROM confirmations WHERE joueur = ?')->execute([$c['joueur']]);
        if (self::$moi && self::$moi['id'] === (int)$c['joueur']) self::$moi['email_ok'] = 1;
        return $c['pseudo'];
    }

    static function reinitialiser(string $tok, string $mdp): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $tok)) throw new RuntimeException('Lien invalide ou expiré.', 400);
        self::limiter([self::cleTentative('reinit-jeton')], 10, 900);
        $db = self::db();
        $q = $db->prepare('SELECT joueur FROM reinit WHERE jeton = ? AND expire > ?');
        $q->execute([hash('sha256', $tok), time()]);
        $id = $q->fetchColumn();
        if (!$id) throw new RuntimeException('Lien invalide ou expiré.', 400);
        self::verifierMotDePasse($mdp);
        $db->prepare('UPDATE joueurs SET hash = ? WHERE id = ?')->execute([password_hash($mdp, PASSWORD_DEFAULT), $id]);
        $db->prepare('DELETE FROM reinit WHERE joueur = ?')->execute([$id]);
        $db->prepare('DELETE FROM sessions WHERE joueur = ?')->execute([$id]);
        self::ouvrirSession((int)$id);
        return self::moi();
    }

    /** Un invité ne peut pas prendre le pseudo d'un joueur inscrit. */
    static function pseudoReserve(string $nom): bool
    {
        if (!self::disponible()) return false;
        $q = self::db()->prepare('SELECT 1 FROM joueurs WHERE pseudo = ?');
        $q->execute([trim($nom)]);
        return (bool)$q->fetch();
    }

    // ------------------------------------------------------------ statistiques

    static function famille(string $code): string
    {
        if ($code[0] === 'E') return 'E';
        if ($code[0] === 'S') return 'S';
        if (strpos($code, 'AB') === 0) return 'AB';
        return $code;
    }

    /** Enregistre une donne terminée pour les joueurs inscrits assis à la table. */
    static function enregistrerDonne(array $room, array $d): void
    {
        $inscrits = [];
        foreach ($room['seats'] as $s => $st) if (!empty($st['compte'])) $inscrits[$s] = (int)$st['compte'];
        if (!$inscrits || empty($d['code'])) return;
        $places = [];
        foreach ($room['seats'] as $s => $st)
            $places[$s] = !empty($st['compte']) ? ['type' => 'inscrit', 'nom' => $st['name']] : ['type' => $st['type'] === 'bot' ? 'ia' : 'invite', 'nom' => $st['type'] === 'bot' ? 'IA' : 'Invité'];
        $db = self::db();
        $partie = $room['code'] . '-' . ($room['partie'] ?? $room['created']);
        $q = $db->prepare('INSERT OR IGNORE INTO donnes (t, partie, no, label, record, places) VALUES (?, ?, ?, ?, ?, ?)');
        $q->execute([time(), $partie, $d['no'], $d['label'] ?? '', json_encode($d, JSON_UNESCAPED_UNICODE), json_encode($places, JSON_UNESCAPED_UNICODE)]);
        if (!$q->rowCount()) return;
        $id = (int)$db->lastInsertId();
        $fam = self::famille($d['code']);
        foreach ($inscrits as $s => $j) {
            $decl = in_array($s, $d['declarers'], true);
            $reussi = $decl ? (int)(!empty($d['success'][$s]) || ($d['ok'] ?? false)) : (int)!($d['ok'] ?? true);
            $db->prepare('INSERT OR IGNORE INTO participations (donne, joueur, siege, points, declarant, reussi, famille) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $j, $s, (int)$d['deltas'][$s], $decl ? 1 : 0, $reussi, $fam]);
        }
    }

    static function statistiques(int $joueur): array
    {
        $db = self::db();
        $q = $db->prepare('SELECT COUNT(*) donnes, COALESCE(SUM(points), 0) points, COUNT(DISTINCT d.partie) parties,
            SUM(declarant) annonces, SUM(declarant * reussi) reussies, SUM(1 - declarant) defenses, SUM((1 - declarant) * reussi) chutes
            FROM participations p JOIN donnes d ON d.id = p.donne WHERE joueur = ?');
        $q->execute([$joueur]);
        $g = array_map('intval', $q->fetch());
        $q = $db->prepare('SELECT famille, COUNT(*) n, SUM(reussi) reussies, SUM(points) points FROM participations WHERE joueur = ? AND declarant = 1 GROUP BY famille ORDER BY n DESC');
        $q->execute([$joueur]);
        $parContrat = [];
        foreach ($q->fetchAll() as $r) $parContrat[] = ['famille' => self::FAMILLES[$r['famille']] ?? $r['famille'], 'n' => (int)$r['n'], 'reussies' => (int)$r['reussies'], 'points' => (int)$r['points']];
        return ['general' => $g, 'parContrat' => $parContrat];
    }

    static function historique(int $joueur): array
    {
        $q = self::db()->prepare('SELECT d.partie, MIN(d.t) debut, MAX(d.t) fin, COUNT(*) donnes, SUM(p.points) points, MAX(d.places) places
            FROM participations p JOIN donnes d ON d.id = p.donne WHERE p.joueur = ? GROUP BY d.partie ORDER BY fin DESC LIMIT 50');
        $q->execute([$joueur]);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $q2 = self::db()->prepare('SELECT d.id, d.no, d.label, p.points, p.declarant, p.reussi FROM participations p JOIN donnes d ON d.id = p.donne WHERE p.joueur = ? AND d.partie = ? ORDER BY d.no');
            $q2->execute([$joueur, $r['partie']]);
            $out[] = ['debut' => (int)$r['debut'], 'fin' => (int)$r['fin'], 'donnes' => (int)$r['donnes'], 'points' => (int)$r['points'],
                'places' => json_decode($r['places'], true), 'liste' => $q2->fetchAll()];
        }
        return $out;
    }

    /** Une donne de l'historique, seulement pour un joueur qui y a participé. */
    static function donne(int $joueur, int $id): ?array
    {
        $q = self::db()->prepare('SELECT d.record, d.places, p.siege FROM donnes d JOIN participations p ON p.donne = d.id WHERE d.id = ? AND p.joueur = ?');
        $q->execute([$id, $joueur]);
        $r = $q->fetch();
        if (!$r) return null;
        $d = json_decode($r['record'], true);
        $d['names'] = array_map(function ($p) { return $p['nom']; }, json_decode($r['places'], true));
        $d['me'] = (int)$r['siege'];
        return $d;
    }

    /** Administrateurs : pseudos listés dans data/comptes/admin.php (fichier du serveur, jamais versionné). */
    private static function admins(): array
    {
        static $a = null;
        if ($a !== null) return $a;
        $f = self::dossier() . '/admin.php';
        if (!is_file($f)) return $a = [];
        if (!defined('WHIST')) define('WHIST', 1);
        $l = require $f;
        return $a = is_array($l) ? array_map('mb_strtolower', $l) : [];
    }
    static function estAdmin(?array $j): bool { return $j && in_array(mb_strtolower($j['pseudo']), self::admins(), true); }

    /** Administration : tous les inscrits, avec leur activité. */
    static function adminInscrits(): array
    {
        $q = self::db()->query('SELECT j.pseudo, j.email, j.email_ok, j.classement, j.cree, j.vu, COUNT(p.donne) donnes, COALESCE(SUM(p.points), 0) points,
            COUNT(DISTINCT d.partie) parties, MIN(d.t) premiere, MAX(d.t) dernier,
            SUM(p.declarant) annonces, SUM(p.declarant * p.reussi) reussies, SUM(1 - p.declarant) defenses, SUM((1 - p.declarant) * p.reussi) battus
            FROM joueurs j LEFT JOIN participations p ON p.joueur = j.id LEFT JOIN donnes d ON d.id = p.donne GROUP BY j.id ORDER BY j.cree DESC');
        return $q->fetchAll();
    }

    /** Administration : les parties des inscrits, des plus récentes aux plus anciennes. */
    static function adminParties(): array
    {
        $q = self::db()->query('SELECT d.partie, MIN(d.t) debut, MAX(d.t) fin, COUNT(DISTINCT d.id) donnes, MAX(d.places) places
            FROM donnes d GROUP BY d.partie ORDER BY fin DESC LIMIT 300');
        $out = [];
        foreach ($q->fetchAll() as $r) {
            $pl = json_decode($r['places'], true) ?: [];
            $out[] = ['debut' => (int)$r['debut'], 'fin' => (int)$r['fin'], 'donnes' => (int)$r['donnes'],
                'joueurs' => array_values(array_map(function ($p) { return ['nom' => $p['nom'], 'type' => $p['type']]; }, $pl))];
        }
        return $out;
    }

    static function classement(): array
    {
        $q = self::db()->query('SELECT j.pseudo, COUNT(*) donnes, SUM(p.points) points, ROUND(1.0 * SUM(p.points) / COUNT(*), 2) moyenne,
            SUM(p.declarant) annonces, SUM(p.declarant * p.reussi) reussies
            FROM participations p JOIN joueurs j ON j.id = p.joueur WHERE j.classement = 1
            GROUP BY j.id HAVING COUNT(*) >= 20 ORDER BY moyenne DESC LIMIT 50');
        return $q->fetchAll();
    }
}
