param([switch]$NoBrowser)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$health = 'http://127.0.0.1:8820/up'

try {
    $response = Invoke-WebRequest -Uri $health -UseBasicParsing -TimeoutSec 2
    if ($response.StatusCode -ne 200) { throw 'PI_HEALTH_NOT_OK' }
} catch {
    Start-Process -FilePath 'php' -ArgumentList @('artisan', 'serve', '--host=127.0.0.1', '--port=8820', '--no-reload') -WorkingDirectory $root -WindowStyle Hidden | Out-Null
    Start-Sleep -Seconds 2
    $response = Invoke-WebRequest -Uri $health -UseBasicParsing -TimeoutSec 5
    if ($response.StatusCode -ne 200) { throw 'PI_LARAVEL_START_FAILED' }
    $listener = Get-NetTCPConnection -LocalPort 8820 -State Listen | Select-Object -First 1
    $listenerProcess = Get-Process -Id $listener.OwningProcess
    if ($listenerProcess.ProcessName -ne 'php') { throw 'PI_LARAVEL_PROCESS_IDENTITY_INVALID' }
    $state = @{ schema = 'PI_LARAVEL_LAUNCHER_STATE_V1'; pid = $listenerProcess.Id; port = 8820; executable = $listenerProcess.Path; started_at = [DateTime]::UtcNow.ToString('o') } | ConvertTo-Json
    Set-Content -LiteralPath (Join-Path $root 'storage\app\pi_launcher_state.json') -Value $state -Encoding UTF8
}

if (-not $NoBrowser) {
    Start-Process 'http://127.0.0.1:8820/login.html'
}
