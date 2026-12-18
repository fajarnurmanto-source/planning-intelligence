$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$statePath = Join-Path $root 'storage\app\pi_launcher_state.json'
if (-not (Test-Path -LiteralPath $statePath)) { exit 0 }
$state = Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json
$process = Get-Process -Id ([int]$state.pid) -ErrorAction SilentlyContinue
if ($null -ne $process -and $process.ProcessName -eq 'php' -and $process.Path -eq $state.executable) {
    Stop-Process -Id $process.Id
}
Remove-Item -LiteralPath $statePath -Force
