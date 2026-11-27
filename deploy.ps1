# Copie l'application sur le serveur et (re)lance le conteneur Docker.
# La configuration (serveur cible, port, calendrier…) est lue dans le fichier .env.
# Usage : .\deploy.ps1            (ou .\deploy.ps1 -Target user@192.168.1.10)
param([string]$Target = "", [string]$Dir = "planning-calendar")

Set-Location $PSScriptRoot

function Assert-Ok([string]$step) {
    if ($LASTEXITCODE -ne 0) { Write-Error "Échec : $step (code $LASTEXITCODE)"; exit 1 }
}

if (-not (Test-Path ".env")) {
    Write-Error "Fichier .env absent : copie .env.example en .env et remplis-le."
    exit 1
}
$cfg = @{}
foreach ($line in Get-Content ".env" -Encoding UTF8) {
    if ($line -match '^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$') { $cfg[$Matches[1]] = $Matches[2] }
}
if (-not $Target) { $Target = $cfg["DEPLOY_TARGET"] }
if (-not $Target) {
    Write-Error "Serveur cible inconnu : renseigne DEPLOY_TARGET dans .env (ex. user@192.168.1.10)."
    exit 1
}
if (-not (Test-Path "config/service-account.json")) {
    Write-Warning "config/service-account.json absent : la page fonctionnera mais ne pourra pas écrire dans l'agenda."
}

ssh $Target "mkdir -p ~/$Dir/config"
Assert-Ok "création du dossier"
scp -q -r Dockerfile docker-compose.yml .env src "${Target}:~/$Dir/"
Assert-Ok "copie des fichiers"
if (Test-Path "config/service-account.json") {
    scp -q config/service-account.json "${Target}:~/$Dir/config/"
    Assert-Ok "copie de la clé Google"
}

# "sudo docker" si l'utilisateur n'est pas dans le groupe docker.
# Pas de guillemets doubles ici : PowerShell 5.1 les retire en les passant à ssh.
$remote = 'cd ~/{0} && S=sudo; docker ps >/dev/null 2>&1 && S=; $S docker compose up -d --build --quiet-pull 2>&1 && $S docker ps --filter name=planning-calendar' -f $Dir
ssh $Target $remote
Assert-Ok "docker compose"

$port = if ($cfg["PORT"]) { $cfg["PORT"] } else { "4444" }
$hostOnly = $Target.Split("@")[-1]
Write-Host "OK -> http://${hostOnly}:$port"
