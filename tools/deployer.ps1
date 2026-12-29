<#
.SYNOPSIS
    Met en ligne le jeu (contenu de public/) par FTP, sans jamais toucher aux données des joueurs.

.DESCRIPTION
    Envoie le code du jeu vers le dossier distant indiqué dans deploy.local.json (fichier local, non versionné).
    Ne sont JAMAIS envoyés : les tables (data/rooms/*.php), l'archive des parties (data/archive/) et la base
    des comptes (data/comptes/). Rien n'est supprimé sur le serveur.
    Les images, sons et poids du réseau déjà présents avec la même taille ne sont pas renvoyés.

    deploy.local.json (à la racine du projet) :
      { "env": "chemin/vers/.env", "dossierDistant": "/chemin/du/jeu/sur/le/serveur", "sansTls": false }
    Le fichier .env contient les identifiants FTP (« server: … », « user: … », « password: … » ou HOST=…, USER=…, PASS=…).

.EXAMPLE
    pwsh tools/deployer.ps1 -Simulation    # affiche ce qui serait envoyé
    pwsh tools/deployer.ps1                # envoie
#>
param(
    [switch]$Simulation,
    # renvoie aussi les fichiers lourds déjà présents sur le serveur
    [switch]$Tout
)
$ErrorActionPreference = 'Stop'
$racine = Split-Path -Parent $PSScriptRoot
$cfgFichier = Join-Path $racine 'deploy.local.json'
if (-not (Test-Path $cfgFichier)) { throw "Fichier deploy.local.json introuvable à la racine du projet (voir l'aide du script)." }
$cfg = Get-Content $cfgFichier -Raw | ConvertFrom-Json
$envFichier = if ([System.IO.Path]::IsPathRooted($cfg.env)) { $cfg.env } else { Join-Path $racine $cfg.env }
if (-not (Test-Path $envFichier)) { throw "Fichier d'identifiants introuvable : $envFichier" }

# ------------------------------------------------------------ identifiants
$alias = @{ 'host' = 'HOST'; 'server' = 'HOST'; 'serveur' = 'HOST'; 'lzc_ftp_host' = 'HOST'; 'user' = 'USER'; 'utilisateur' = 'USER'; 'login' = 'USER'; 'lzc_ftp_user' = 'USER';
    'pass' = 'PASS'; 'password' = 'PASS'; 'motdepasse' = 'PASS'; 'mot_de_passe' = 'PASS'; 'lzc_ftp_pass' = 'PASS' }
$conf = @{}
foreach ($ligne in [System.IO.File]::ReadAllLines($envFichier)) {
    $m = [regex]::Match($ligne.Trim(), '^([^:=#]+?)\s*[:=]\s*(.*)$')
    if (-not $m.Success) { continue }
    $cle = $m.Groups[1].Value.Trim().ToLowerInvariant() -replace '\s+', '_'
    if ($alias.ContainsKey($cle)) { $conf[$alias[$cle]] = $m.Groups[2].Value.Trim().Trim('"').Trim("'") }
}
foreach ($c in 'HOST', 'USER', 'PASS') { if (-not $conf[$c]) { throw "Identifiant manquant dans le fichier .env : $c" } }
$hote = ($conf['HOST'] -replace '^ftps?://', '').TrimEnd('/')
$cred = New-Object System.Net.NetworkCredential($conf['USER'], $conf['PASS'])
$tls = -not $cfg.sansTls
$distant = '/' + ($cfg.dossierDistant.Trim('/'))

function Uri([string]$chemin) { [Uri]("ftp://$hote" + (($chemin -split '/' | ForEach-Object { [Uri]::EscapeDataString($_) }) -join '/')) }
function Req([string]$chemin, [string]$methode) {
    $r = [System.Net.FtpWebRequest]::Create((Uri $chemin)); $r.Method = $methode; $r.Credentials = $cred
    $r.EnableSsl = $tls; $r.UseBinary = $true; $r.UsePassive = $true; $r.KeepAlive = $false; $r.Timeout = 30000; $r
}
function Lister([string]$chemin) {
    $tailles = @{}
    try {
        $rep = (Req $chemin ([System.Net.WebRequestMethods+Ftp]::ListDirectoryDetails)).GetResponse()
        $texte = (New-Object System.IO.StreamReader($rep.GetResponseStream())).ReadToEnd(); $rep.Close()
        foreach ($l in $texte -split "`r?`n") {
            if ($l -match '^-[rwxstST\-]{9}\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\S+\s+\S+\s+\S+\s+(.+)$') { $tailles[$Matches[2]] = [long]$Matches[1] }
        }
    } catch { }
    $tailles
}
function Dossier([string]$chemin) {
    try { (Req $chemin ([System.Net.WebRequestMethods+Ftp]::MakeDirectory)).GetResponse().Close() }
    catch [System.Net.WebException] { $r = $_.Exception.Response; if (-not $r -or $r.StatusCode -ne [System.Net.FtpStatusCode]::ActionNotTakenFileUnavailable) { throw } }
}
function Envoyer([string]$local, [string]$chemin) {
    $req = Req $chemin ([System.Net.WebRequestMethods+Ftp]::UploadFile)
    $octets = [System.IO.File]::ReadAllBytes($local); $req.ContentLength = $octets.Length
    $f = $req.GetRequestStream(); $f.Write($octets, 0, $octets.Length); $f.Close(); $req.GetResponse().Close()
}

# ------------------------------------------------------------ fichiers à envoyer
$source = Join-Path $racine 'public'
# fichiers lourds qui ne changent pas sans changer de taille (le réseau, lui, est toujours renvoyé)
$lourds = '.png', '.jpg', '.jpeg', '.webp', '.svg', '.mp3', '.woff2'
$fichiers = Get-ChildItem -Path $source -Recurse -File | ForEach-Object {
    $rel = $_.FullName.Substring($source.Length + 1).Replace('\', '/')
    # données des joueurs : jamais envoyées
    if ($rel -like 'data/archive/*' -or $rel -like 'data/comptes/*') { return }
    if ($rel -like 'data/rooms/*' -and $_.Name -ne 'index.html') { return }
    [pscustomobject]@{ Local = $_.FullName; Rel = $rel; Taille = $_.Length; Lourd = $lourds -contains $_.Extension.ToLower() }
}
Write-Host ("{0} fichier(s) du jeu vers {1}{2}{3}" -f $fichiers.Count, $hote, $distant, $(if ($tls) { '' } else { ' (FTP sans chiffrement)' })) -ForegroundColor Green
if ($Simulation) { Write-Host 'SIMULATION : rien ne sera envoyé.' -ForegroundColor Yellow }

$dossiers = $fichiers | ForEach-Object { Split-Path $_.Rel -Parent } | Where-Object { $_ } | ForEach-Object { $_.Replace('\', '/') } | Sort-Object -Unique { ($_ -split '/').Count }, { $_ }
$listes = @{}
$envoyes = 0; $sautes = 0
# empreintes des fichiers lourds déjà envoyés (fichier local non versionné) : une image modifiée sans changer
# de taille est quand même renvoyée
$etatF = Join-Path $racine 'deploy.local.state.json'
$etat = @{}
if (Test-Path $etatF) { (Get-Content $etatF -Raw | ConvertFrom-Json).PSObject.Properties | ForEach-Object { $etat[$_.Name] = $_.Value } }
foreach ($d in @('') + $dossiers) {
    $cheminD = if ($d) { "$distant/$d" } else { $distant }
    if ($d -and -not $Simulation) { Dossier $cheminD }
    $listes[$d] = Lister $cheminD
}
foreach ($f in $fichiers) {
    $d = (Split-Path $f.Rel -Parent).Replace('\', '/'); $nom = Split-Path $f.Rel -Leaf
    $emp = if ($f.Lourd) { (Get-FileHash $f.Local -Algorithm SHA1).Hash } else { $null }
    if ($f.Lourd -and -not $Tout -and $listes[$d] -and $listes[$d][$nom] -eq $f.Taille -and $etat[$f.Rel] -eq $emp) { $sautes++; continue }
    if ($emp -and -not $Simulation) { $etat[$f.Rel] = $emp }
    Write-Host "  $($f.Rel)"
    if (-not $Simulation) { Envoyer $f.Local "$distant/$($f.Rel)" }
    $envoyes++
}
# adresse publique du jeu, pour les liens des e-mails : fichier local non versionné, envoyé dans le dossier protégé
$site = Join-Path $racine 'site.local.php'
if (Test-Path $site) {
    Write-Host '  data/comptes/site.php (adresse du site pour les liens des e-mails)'
    if (-not $Simulation) { Dossier "$distant/data"; Dossier "$distant/data/comptes"; Envoyer $site "$distant/data/comptes/site.php" }
} else { Write-Host '  site.local.php absent : sans data/comptes/site.php sur le serveur, aucun e-mail ne sera envoyé (voir docs/INSTALLATION.md)' -ForegroundColor Yellow }
# administrateurs du site : fichier local non versionné, envoyé dans le dossier protégé
$adm = Join-Path $racine 'admin.local.php'
if (Test-Path $adm) {
    Write-Host '  data/comptes/admin.php (administrateurs du site)'
    if (-not $Simulation) { Dossier "$distant/data"; Dossier "$distant/data/comptes"; Envoyer $adm "$distant/data/comptes/admin.php" }
}
# configuration SMTP (identifiants de la boîte d'envoi) : fichier local non versionné, envoyé dans le dossier protégé
$smtp = Join-Path $racine 'smtp.local.php'
if (Test-Path $smtp) {
    if ((Get-Content $smtp -Raw) -match "'motdepasse'\s*=>\s*'(METTEZ[^']*)?'") { Write-Host '  smtp.local.php : mot de passe pas encore renseigné, fichier non envoyé' -ForegroundColor Yellow }
    else {
        Write-Host '  data/comptes/smtp.php (configuration d''envoi des e-mails)'
        if (-not $Simulation) { Dossier "$distant/data"; Dossier "$distant/data/comptes"; Envoyer $smtp "$distant/data/comptes/smtp.php" }
    }
}
if (-not $Simulation) { $etat | ConvertTo-Json | Set-Content -Path $etatF -Encoding utf8 }
Write-Host ("Terminé : {0} envoyé(s), {1} fichier(s) lourd(s) déjà à jour. Données des joueurs non touchées." -f $envoyes, $sautes) -ForegroundColor Green
