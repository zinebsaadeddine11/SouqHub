$ErrorActionPreference = 'Stop'
$project = $PSScriptRoot
$backend = Join-Path $project 'backend'
$php = Join-Path $project '.tools\php85\php.exe'
if (-not (Test-Path -LiteralPath $php)) { $php = (Get-Command php.exe -ErrorAction Stop).Source }
$statePath = Join-Path $project '.souqhub-processes.json'
if (-not (Test-Path -LiteralPath (Join-Path $backend '.env'))) { throw 'Run Setup-SouqHub.ps1 first.' }
if (Test-Path -LiteralPath $statePath) { throw 'A startup record already exists. Run Stop-SouqHub.ps1 first.' }
foreach ($port in @(8000,5173)) { if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) { throw "Port $port is already in use." } }
Push-Location $project
try { docker compose up -d --wait --wait-timeout 180; if ($LASTEXITCODE -ne 0) { throw 'Docker services did not start.' } } finally { Pop-Location }
$processes = @()
try {
    $processes += Start-Process -FilePath $php -ArgumentList @('artisan','serve','--host=127.0.0.1','--port=8000') -WorkingDirectory $backend -WindowStyle Hidden -PassThru
    $processes += Start-Process -FilePath $php -ArgumentList @('artisan','queue:work','--sleep=1','--tries=3') -WorkingDirectory $backend -WindowStyle Hidden -PassThru
    $processes += Start-Process -FilePath $php -ArgumentList @('artisan','schedule:work') -WorkingDirectory $backend -WindowStyle Hidden -PassThru
    $npm = (Get-Command npm.cmd -ErrorAction Stop).Source
    $processes += Start-Process -FilePath $npm -ArgumentList @('run','dev','--','--port','5173','--strictPort') -WorkingDirectory (Join-Path $project 'frontend') -WindowStyle Hidden -PassThru
    $processes | ForEach-Object { @{ id=$_.Id; started=$_.StartTime.ToUniversalTime().ToString('o') } } | ConvertTo-Json | Set-Content -LiteralPath $statePath -Encoding utf8
} catch {
    foreach ($process in $processes) { if (-not $process.HasExited) { taskkill /PID $process.Id /T /F | Out-Null } }
    throw
}
Write-Host 'Starting local services. Open http://localhost:5173 after a few seconds.'
