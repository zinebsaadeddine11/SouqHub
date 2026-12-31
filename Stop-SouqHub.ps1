$ErrorActionPreference = 'Stop'
$statePath = Join-Path $PSScriptRoot '.souqhub-processes.json'
if (-not (Test-Path -LiteralPath $statePath)) { Write-Host 'No SouqHub startup record found.'; exit 0 }
$records = Get-Content -Raw -LiteralPath $statePath | ConvertFrom-Json
foreach ($record in $records) {
    $process = Get-Process -Id ([int]$record.id) -ErrorAction SilentlyContinue
    $expectedStart = ([DateTime]$record.started).ToUniversalTime()
    if ($process -and $process.StartTime.ToUniversalTime().Ticks -eq $expectedStart.Ticks) { taskkill /PID $process.Id /T /F | Out-Null }
}
Remove-Item -LiteralPath $statePath
Write-Host 'Stopped the local app processes. Docker services remain available.'
