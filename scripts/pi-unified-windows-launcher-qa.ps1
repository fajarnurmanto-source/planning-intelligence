#requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$AppRoot,[Parameter(Mandatory=$true)][string]$Python,[switch]$RealInference,[string]$IsolatedEngineRoot)
$ErrorActionPreference='Stop'
Set-StrictMode -Version 2
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_OS -ne 'Windows' -or $env:APP_ENV -ne 'testing') { throw 'CI_ONLY' }
$root=[IO.Path]::GetFullPath($AppRoot)
$temp=[IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')+'\'
if (-not [IO.Path]::GetFullPath($env:DB_DATABASE).StartsWith($temp,[StringComparison]::OrdinalIgnoreCase)) { throw 'CI_DB_OUTSIDE_TEMP' }
$port=19893
if (@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue).Count) { throw 'CI_PORT_OCCUPIED' }
$helper=Join-Path $PSScriptRoot 'pi-r74-ensure-runtime.ps1'
$php=(Get-Command php.exe -ErrorAction Stop).Source
$owned=@()
function Invoke-Launcher {
    $opts=@{}
    if ($IsolatedEngineRoot) { $opts.IsolatedEngineRoot=$IsolatedEngineRoot }
    $out=@(& $helper -AppRoot $root -Port $port -Mode Ensure -PhpExe $php -EnableDocumentWorker -EnableSegmentedArchive -UnifiedPython $Python @opts)
    if ($IsolatedEngineRoot -and $out -notcontains 'PI_ISOLATED_ENGINE_BINDING=QUALIFIED_RECEIPT_MATCH') { throw 'CI_ISOLATED_BINDING_MARKER_MISSING' }
    $out | ForEach-Object { Write-Host $_ }
    return $out
}
function Read-Pid([string[]]$lines,[string]$prefix) {
    $line=@($lines | Where-Object { $_ -match ('^'+[regex]::Escape($prefix)+'\d+$') })
    if ($line.Count -ne 1) { throw ('PID_MARKER_MISSING='+$prefix) }
    return [int]($line[0].Substring($prefix.Length))
}
function Assert-OwnPhp([int]$id,[string]$pattern) {
    $p=Get-CimInstance Win32_Process -Filter ('ProcessId='+$id) -ErrorAction Stop
    if (!$p -or !$p.CommandLine -or $p.CommandLine.IndexOf($root,[StringComparison]::OrdinalIgnoreCase) -lt 0 -or $p.CommandLine -notmatch $pattern -or
        ![string]::Equals($p.ExecutablePath,$php,[StringComparison]::OrdinalIgnoreCase)) { throw 'CI_PID_OWNERSHIP_MISMATCH' }
}
try {
    $first=Invoke-Launcher
    $server=Read-Pid $first 'PI_R74_START_PID='
    $worker=Read-Pid $first 'PI_DOCUMENT_WORKER=STARTED PID='
    $owned+=@($server,$worker)
    $listener=@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction Stop)
    if ($listener.Count -ne 1) { throw 'CI_LISTENER_COUNT' }
    $listenerId=[int]$listener[0].OwningProcess;$owned+=$listenerId
    if ($server -ne $listenerId) { throw 'HTTP_DIRECT_PROCESS_IDENTITY_MISMATCH' }
    Assert-OwnPhp $server ' -S .*server\.php'
    Assert-OwnPhp $worker 'artisan.*pi:pdf-worker'
    Assert-OwnPhp $listenerId 'server\.php'
    if ($IsolatedEngineRoot) {
        $binding=(Get-FileHash -LiteralPath (Join-Path $IsolatedEngineRoot 'model-qualification-receipt.json') -Algorithm SHA256).Hash.ToLowerInvariant()
        foreach ($pidValue in @($server,$worker)) { Assert-OwnPhp $pidValue ('pi_engine_binding='+$binding+'\s') }
        Write-Output 'PI_CI_ISOLATED_PROCESS_BINDING=PASS'
    }
    $headers=@{Accept='application/json';Origin="http://127.0.0.1:$port";Referer="http://127.0.0.1:$port/login.html"}
    $cap=Invoke-RestMethod -Uri "http://127.0.0.1:$port/api/auth/setup-status" -Headers $headers -SessionVariable session -TimeoutSec 10
    if ($cap.large_pdf_upload_limit_bytes -ne 67108864) { throw 'LARGE_PDF_HTTP_CAPABILITY_MISSING' }
    if ($cap.document_worker_enabled -ne $true -or $cap.needs_setup -ne $false) { throw 'WORKER_CAPABILITY_OR_DB_NOT_ACTIVE' }
    $headers['X-CSRF-TOKEN']=$cap.csrf
    $login=Invoke-RestMethod -Uri "http://127.0.0.1:$port/api/auth/login" -Method Post -WebSession $session -Headers $headers -ContentType 'application/json' -Body (@{username='r93_ci_operator';password='R93-CI-Only-Password-Not-A-User-Secret!'}|ConvertTo-Json -Compress) -TimeoutSec 10
    if ($login.status -ne 'AUTHENTICATED' -or $login.user.tenant_id -ne 'ID-DIY-YOG') { throw 'CI_HTTP_LOGIN_FAILED' }
    $auth=Invoke-RestMethod -Uri "http://127.0.0.1:$port/api/auth/session" -Headers $headers -WebSession $session -TimeoutSec 10
    if ($auth.status -ne 'AUTHENTICATED' -or $auth.username -ne 'r93_ci_operator') { throw 'CI_HTTP_SESSION_NOT_PERSISTED' }
    $configuredSessions=Join-Path $env:LARAVEL_STORAGE_PATH 'framework/sessions'
    if (@(Get-ChildItem -LiteralPath $configuredSessions -File -ErrorAction Stop | Where-Object {$_.Name -ne '.gitignore'}).Count -lt 1) { throw 'CI_CONFIGURED_SESSION_PATH_UNUSED' }
    $defaultSessions=Join-Path $root 'storage/framework/sessions'
    if ((Test-Path -LiteralPath $defaultSessions) -and @(Get-ChildItem -LiteralPath $defaultSessions -File | Where-Object {$_.Name -ne '.gitignore'}).Count) { throw 'CI_DEFAULT_SESSION_PATH_USED' }
    Write-Output 'PI_WINDOWS_HTTP_SESSION_STORAGE=PASS'
    $second=Invoke-Launcher
    if ((Read-Pid $second 'PI_DOCUMENT_WORKER=REUSED PID=') -ne $worker) { throw 'WORKER_NOT_REUSED' }
    # Deliberately stop only the worker started by this disposable CI launcher.
    Assert-OwnPhp $worker 'artisan.*pi:pdf-worker'
    Stop-Process -Id $worker -Force
    Wait-Process -Id $worker -Timeout 10 -ErrorAction SilentlyContinue
    $third=Invoke-Launcher
    $recovered=Read-Pid $third 'PI_DOCUMENT_WORKER=STARTED PID=';$owned+=$recovered
    if ($recovered -eq $worker) { throw 'WORKER_NOT_RECOVERED' }
    Assert-OwnPhp $recovered 'artisan.*pi:pdf-worker'
    if ($IsolatedEngineRoot) { Assert-OwnPhp $recovered ('pi_engine_binding='+$binding+'\s') }
    $current=@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction Stop)
    if ($current.Count -ne 1 -or $current[0].OwningProcess -ne $listenerId) { throw 'HTTP_RESTARTED_UNEXPECTEDLY' }
    if ($RealInference) {
        & $Python (Join-Path $PSScriptRoot 'pi-unified-windows-inference-qa.py')
        if ($LASTEXITCODE -ne 0) { throw 'CI_REAL_WINDOWS_INFERENCE_FAILED' }
        $after=@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction Stop)
        if ($after.Count -ne 1 -or $after[0].OwningProcess -ne $listenerId) { throw 'CI_HTTP_CHANGED_DURING_INFERENCE' }
        Assert-OwnPhp $recovered 'artisan.*pi:pdf-worker'
    }
    $audit=@(& $helper -AppRoot $root -Port $port -Mode Audit -PhpExe $php)
    if ($audit -notcontains 'PI_R74_AUDIT_MUTATION=NONE') { throw 'AUDIT_MISSING' }
    Write-Output ('PI_WINDOWS_WORKER_LIFECYCLE='+(@{state='PASS';http_preserved=$true;http_storage_verified=$true;authenticated_session_verified=$true;worker_reused=$true;worker_recovered=$true;original_worker_pid=$worker;recovered_worker_pid=$recovered;listener_pid=$listenerId;scope= $(if ($RealInference) {'isolated Windows runner; actual daemon inference'} else {'isolated Windows runner; no inference'})} | ConvertTo-Json -Compress))
} finally {
    foreach ($id in ($owned | Select-Object -Unique)) {
        $p=Get-CimInstance Win32_Process -Filter ('ProcessId='+$id) -ErrorAction SilentlyContinue
        if ($p -and $p.CommandLine -and $p.CommandLine.IndexOf($root,[StringComparison]::OrdinalIgnoreCase) -ge 0 -and
            [string]::Equals($p.ExecutablePath,$php,[StringComparison]::OrdinalIgnoreCase)) {
            Stop-Process -Id $id -Force -ErrorAction SilentlyContinue
        }
    }
}
