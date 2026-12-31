$ErrorActionPreference = 'Stop'
$project = $PSScriptRoot
$backend = Join-Path $project 'backend'
$php = Join-Path $project '.tools\php85\php.exe'
$composer = Join-Path $project '.tools\composer.phar'
if (-not (Test-Path -LiteralPath $php)) {
    $php = (Get-Command php.exe -ErrorAction Stop).Source
}
if (Test-Path -LiteralPath $composer) {
    $composerCommand = $php
    $composerArgs = @($composer)
} else {
    $composerCommand = (Get-Command composer -ErrorAction Stop).Source
    $composerArgs = @()
}
if (Test-Path -LiteralPath (Join-Path $project '.tools\php85\php.ini')) {
    $phpIni = Join-Path $project '.tools\php85\php.ini'
    $extensionDir = (Join-Path $project '.tools\php85\ext') -replace '\\','/'
    $ini = Get-Content -Raw -LiteralPath $phpIni
    $ini = [regex]::Replace($ini, '(?m)^extension_dir=.*$', ('extension_dir="' + $extensionDir + '"'))
    $certificateFile = Join-Path $project '.tools\php85\cacert.pem'
    if (-not (Test-Path -LiteralPath $certificateFile)) { Invoke-WebRequest -Uri 'https://curl.se/ca/cacert.pem' -OutFile $certificateFile }
    $certificateBundle = Get-Content -Raw -LiteralPath $certificateFile
    if ($certificateBundle -notmatch '-----BEGIN CERTIFICATE-----' -or $certificateBundle -notmatch '-----END CERTIFICATE-----') { throw 'The certificate bundle is invalid.' }
    $certificatePath = $certificateFile -replace '\\','/'
    foreach ($setting in @('curl.cainfo','openssl.cafile')) {
        $pattern = '(?m)^' + [regex]::Escape($setting) + '\s*=.*$'
        $line = $setting + '="' + $certificatePath + '"'
        if ($ini -match $pattern) { $ini = [regex]::Replace($ini,$pattern,$line) } else { $ini += "`r`n$line`r`n" }
    }
    Set-Content -LiteralPath $phpIni -Value $ini -Encoding utf8
    $env:PATH = (Join-Path $project '.tools\php85') + [IO.Path]::PathSeparator + $env:PATH
}
$envFile = Join-Path $backend '.env'
if (-not (Test-Path -LiteralPath $envFile)) { Copy-Item -LiteralPath (Join-Path $backend '.env.example') -Destination $envFile }
$environment = Get-Content -Raw -LiteralPath $envFile
foreach ($name in @('PAYMENT_WEBHOOK_SECRET','CARRIER_WEBHOOK_SECRET')) {
    if ($environment -match "(?m)^$name=\s*$") {
        $bytes = New-Object byte[] 32
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
        $value = ([BitConverter]::ToString($bytes)).Replace('-', '').ToLowerInvariant()
        $environment = [regex]::Replace($environment, "(?m)^$name=\s*$", "$name=$value")
    }
}
Set-Content -LiteralPath $envFile -Value $environment -Encoding utf8
Push-Location $project
try {
    docker compose up -d --wait --wait-timeout 180
    if ($LASTEXITCODE -ne 0) { throw 'Docker services did not start.' }
    Push-Location $backend
    try {
        & $composerCommand @composerArgs install --no-interaction
        if ($LASTEXITCODE -ne 0) { throw 'Composer installation failed.' }
        if ($environment -match '(?m)^APP_KEY=\s*$') { & $php artisan key:generate --force; if ($LASTEXITCODE -ne 0) { throw 'Key generation failed.' } }
        & $php artisan migrate --force
        if ($LASTEXITCODE -ne 0) { throw 'Database migration failed.' }
        & $php artisan db:seed --force
        if ($LASTEXITCODE -ne 0) { throw 'Demo seeding failed.' }
        & $php artisan scout:sync-index-settings
        if ($LASTEXITCODE -ne 0) { throw 'Search configuration failed.' }
        $env:SCOUT_QUEUE = 'false'
        try { & $php artisan scout:import 'App\Models\Variant'; if ($LASTEXITCODE -ne 0) { throw 'Search import failed.' } } finally { Remove-Item Env:SCOUT_QUEUE -ErrorAction SilentlyContinue }
    } finally { Pop-Location }
    Push-Location (Join-Path $project 'frontend')
    try { npm install; if ($LASTEXITCODE -ne 0) { throw 'Frontend installation failed.' } } finally { Pop-Location }
} finally { Pop-Location }
Write-Host 'Setup complete. Run .\Start-SouqHub.ps1 to start the local demo.'
