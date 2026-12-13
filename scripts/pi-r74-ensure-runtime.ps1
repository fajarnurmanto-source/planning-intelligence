#requires -Version 5.1
<#
R74 existing unified launcher helper (source candidate, no independent app).
Audited owner entry: BUKA-PI-HIDDEN.vbs -> BUKA-PI-LARAVEL-HIDDEN.cmd.
R74 main origin: 127.0.0.1:8820 (confirmed in original CMD).
Never change main DB, .env, APP_KEY, users, shortcut or QA ports.
Audit (default) does not start a process. Ensure is opt-in via guarded in-place
upgrade of the EXISTING R74 CMD, not via another desktop shortcut.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string] $AppRoot,
    [Parameter(Mandatory=$true)][ValidateRange(1024,65535)][int] $Port,
    [ValidateSet('Audit','Ensure')][string] $Mode = 'Audit',
    [string] $PhpExe,
    [switch] $EnableDocumentWorker,
    [switch] $EnableSegmentedArchive,
    [string] $UnifiedPython,
    [string] $IsolatedEngineRoot,
    [string] $ProbeRelativePath = 'regulatory-genealogy-r74.js'
)
Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$Root = [IO.Path]::GetFullPath($AppRoot).TrimEnd('\','/')
$Origin = 'http://127.0.0.1:' + $Port
$ProbeFile = Join-Path (Join-Path $Root 'public') $ProbeRelativePath
$ProbeUri = $Origin + '/' + $ProbeRelativePath
$script:EngineBinding = ''

function Get-Listeners {
    return @(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)
}
function Test-ExactAsset {
    # HTTP 200 alone is not an identity test. Compare response bytes to
    # the exact public asset in the designated original Laravel directory.
    if (-not (Test-Path -LiteralPath $ProbeFile -PathType Leaf)) { return $false }
    try {
        $r = Invoke-WebRequest -Uri $ProbeUri -UseBasicParsing -TimeoutSec 2 -ErrorAction Stop
        if ($r.StatusCode -ne 200) { return $false }
        $local = (Get-FileHash -LiteralPath $ProbeFile -Algorithm SHA256).Hash
        $hash = [Security.Cryptography.SHA256]::Create()
        try {
            $body = $r.RawContentStream.ToArray()
            $remote = [BitConverter]::ToString($hash.ComputeHash($body)).Replace('-','')
        } finally { $hash.Dispose() }
        return [string]::Equals($local,$remote,[StringComparison]::OrdinalIgnoreCase)
    } catch { return $false }
}
function Test-OwnedOrigin {
    $listeners = @(Get-Listeners)
    if ($listeners.Count -eq 0) { return $false }
    foreach ($listener in $listeners) {
        if ($listener.LocalAddress -ne '127.0.0.1') {
            throw 'PI_R74_UNEXPECTED_NON_LOOPBACK_LISTENER'
        }
        $p = Get-CimInstance Win32_Process -Filter ('ProcessId=' + $listener.OwningProcess) -ErrorAction Stop
        if ($null -eq $p -or -not $p.CommandLine) {
            throw 'PI_R74_LISTENER_OWNER_NOT_READABLE'
        }
        $line = [string]$p.CommandLine
        # The child of "php artisan serve" normally runs php -S with an
        # absolute path to Laravel's vendor server.php within app root.
        if ($line.IndexOf($Root,[StringComparison]::OrdinalIgnoreCase) -lt 0 -or
            $line -notmatch '(?i)(php|php\.exe)' -or
            ($line -notmatch '(?i)(artisan|server\.php| -S )')) {
            throw 'PI_R74_UNRECOGNIZED_PORT_OWNER'
        }
    }
    if (-not (Test-ExactAsset)) {
        throw 'PI_R74_PROBE_HASH_OR_HEALTH_MISMATCH'
    }
    return $true
}
function Assert-SourceReady {
    foreach ($relative in @('artisan','vendor\autoload.php','public\index.php',
            'public\regulatory-genealogy-r74.js','.env')) {
        if (-not (Test-Path -LiteralPath (Join-Path $Root $relative) -PathType Leaf)) {
            throw ('PI_R74_REQUIRED_SOURCE_MISSING=' + $relative)
        }
    }
    $envText = Get-Content -LiteralPath (Join-Path $Root '.env') -Raw
    if ($envText -notmatch '(?m)^APP_KEY=\S+') {
        throw 'PI_R74_APP_KEY_MISSING'
    }
    $m = [regex]::Match($envText,'(?m)^APP_URL=(.+)$')
    if (-not $m.Success) { throw 'PI_R74_APP_URL_MISSING' }
    $appUrl = $m.Groups[1].Value.Trim().Trim('"',"'").TrimEnd('/')
    if ($appUrl -ne $Origin) { throw 'PI_R74_APP_URL_REQUIRES_SEPARATE_REVIEW' }
    if (-not $PhpExe) {
        $php = Get-Command php.exe -ErrorAction SilentlyContinue
        if ($null -eq $php) { throw 'PI_R74_PHP_EXE_MISSING' }
        $script:PhpExe = [string]$php.Source
    }
    if (-not (Test-Path -LiteralPath $PhpExe -PathType Leaf)) {
        throw 'PI_R74_PHP_EXE_NOT_FOUND'
    }
}
function Enable-DocumentWorkerEnvironment {
    if (-not $EnableDocumentWorker) { return }
    if ($IsolatedEngineRoot) {
        $engine = [IO.Path]::GetFullPath($IsolatedEngineRoot).TrimEnd('\','/')
        if ((Split-Path -Leaf $engine) -notmatch '^PI_DOCUMENT_ENGINE_20261209_[a-f0-9]{32}$') { throw 'PI_ENGINE_ROOT_SCOPE_HOLD' }
        $python = Join-Path $engine 'venv\Scripts\python.exe'
        $receiptPath = Join-Path $engine 'model-qualification-receipt.json'
        $provisionPath = Join-Path $engine 'provision-receipt.json'
        $adapter = Join-Path $Root 'scripts\pi-unified-pdf.py'
        foreach ($path in @($engine,$python,$receiptPath,$provisionPath,$adapter,(Join-Path $engine 'cache'),(Join-Path $engine 'temp'))) {
            $item = Get-Item -LiteralPath $path -ErrorAction Stop
            while ($null -ne $item) {
                if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'PI_ENGINE_REPARSE_HOLD' }
                $item = if ($item -is [IO.FileInfo]) { $item.Directory } else { $item.Parent }
            }
        }
        $receipt = Get-Content -LiteralPath $receiptPath -Raw | ConvertFrom-Json
        # Canonical Git blob c84e6bff030516724b80c21e80dcbf4fdadc1915, exact LF/CRLF pins.
        $adapterActual = (Get-FileHash -LiteralPath $adapter -Algorithm SHA256).Hash.ToLowerInvariant()
        $adapterQualified = ([string]$receipt.adapter_sha256).ToLowerInvariant()
        $lf = '54e4bb5667ada3945ba1a739a278703ee991fd1152243378b635d1be00b2a0d4'
        $crlf = 'f6bce141dce3938930d2c9546f642239e48ac7ba28a3e029af59b5a42185e697'
        $adapterExact = $adapterActual -eq $adapterQualified
        $adapterPair = (($adapterActual -eq $lf -and $adapterQualified -eq $crlf) -or ($adapterActual -eq $crlf -and $adapterQualified -eq $lf))
        if (-not ($adapterExact -or $adapterPair)) { throw ('PI_ENGINE_ADAPTER_HASH_HOLD qualified='+$adapterQualified+' installed='+$adapterActual) }
        if ($adapterPair) { Write-Output 'PI_ENGINE_ADAPTER_BINDING=CANONICAL_LINE_ENDING_PAIR' }
        if ($receipt.state -ne 'LOCAL_PUBLIC_MODEL_QUALIFICATION_PASS' -or $receipt.root -ne $engine -or
            $receipt.python -ne $python -or $receipt.python_sha256 -ne (Get-FileHash -LiteralPath $python -Algorithm SHA256).Hash -or
            $receipt.provision_receipt_sha256 -ne (Get-FileHash -LiteralPath $provisionPath -Algorithm SHA256).Hash -or
            $receipt.mineru_model_source -ne 'local' -or $receipt.docling_hf_offline_replay -ne 'PASS' -or
            $receipt.small_backend -ne 'onnx' -or $receipt.vlm_engine -ne 'llama-cpp') { throw 'PI_ENGINE_QUALIFICATION_RECEIPT_HOLD' }
        if ($UnifiedPython -and [IO.Path]::GetFullPath($UnifiedPython) -ne $python) { throw 'PI_ENGINE_PYTHON_BINDING_HOLD' }
        $script:UnifiedPython = $python
        $script:EngineBinding = (Get-FileHash -LiteralPath $receiptPath -Algorithm SHA256).Hash.ToLowerInvariant()
        # Process-scoped cache and offline settings; no machine or user-wide writes.
        $env:MINERU_HOME = Join-Path $engine 'cache\mineru'
        $env:HF_HOME = Join-Path $engine 'cache\huggingface'
        $env:MODELSCOPE_CACHE = Join-Path $engine 'cache\modelscope'
        $env:XDG_CACHE_HOME = Join-Path $engine 'cache'
        $env:TORCH_HOME = Join-Path $engine 'cache\torch'
        $env:MINERU_MODEL_SOURCE = 'local'
        $env:MINERU_MODEL_SMALL_BACKEND = 'onnx'
        $env:MINERU_MODEL_VLM_ENGINE = 'llama-cpp'
        $env:HF_HUB_OFFLINE = '1'
        $env:TRANSFORMERS_OFFLINE = '1'
        $env:HF_HUB_DISABLE_TELEMETRY = '1'
        $env:MINERU_TELEMETRY_DISABLED = '1'
        $env:CUDA_VISIBLE_DEVICES = ''
        $env:OMP_NUM_THREADS = '4'
        $env:MKL_NUM_THREADS = '4'
        foreach ($name in @('MINERU_CONFIG','MINERU_MODEL_VLM_SERVER_URL','MINERU_MODEL_VLM_API_KEY','MINERU_LLM_API_KEY','MINERU_API_URL','MINERU_API_KEY','DOCLING_ARTIFACTS_PATH','HF_TOKEN','HUGGING_FACE_HUB_TOKEN')) {
            [Environment]::SetEnvironmentVariable($name,$null,'Process')
        }
        $env:TEMP = Join-Path $engine 'temp'
        $env:TMP = $env:TEMP
        $env:TMPDIR = $env:TEMP
        Write-Output 'PI_ISOLATED_ENGINE_BINDING=QUALIFIED_RECEIPT_MATCH'
    }
    if (-not $UnifiedPython -or -not (Test-Path -LiteralPath $UnifiedPython -PathType Leaf)) {
        throw 'PI_DOCUMENT_WORKER_PYTHON_REQUIRED'
    }
    $script:UnifiedPython = [IO.Path]::GetFullPath($UnifiedPython)
    foreach ($relative in @('scripts\pi-unified-pdf.py','scripts\pi-pdf-window.py','app\Services\Pi\Development\UnifiedPdfWorker.php')) {
        if (-not (Test-Path -LiteralPath (Join-Path $Root $relative) -PathType Leaf)) { throw ('PI_DOCUMENT_WORKER_SOURCE_MISSING=' + $relative) }
    }
    $env:PI_UNIFIED_PDF = 'true'
    $env:PI_UNIFIED_LOCAL_WORKER = 'true'
    $env:PI_UNIFIED_ADAPTIVE_BATCH = 'true'
    $env:PI_UNIFIED_PYTHON = $UnifiedPython
    if ($EnableSegmentedArchive) {
        $env:PI_UNIFIED_NATIVE_TEXT_INDEX = 'true'
        $env:PI_PERSISTENT_CATALOGUE = 'true'
        $env:PI_SEGMENTED_FINAL_ARCHIVE = 'true'
    }
}
function Assert-EngineBinding([string]$CommandLine) {
    if ($script:EngineBinding -and $CommandLine -notmatch ('(?i)(?:^|\s)pi_engine_binding=' + [regex]::Escape($script:EngineBinding) + '(?:\s|$)')) {
        throw 'PI_ISOLATED_ENGINE_RESTART_REQUIRED_BINDING_MISMATCH'
    }
}
function Test-DocumentWorkerCapability {
    # An exact static asset establishes origin identity, not dynamic Laravel readiness.
    # Retry only bounded transient transport failures; preserve real HTTP errors.
    for ($attempt=1; $attempt -le 4; $attempt++) {
        try {
            $r = Invoke-RestMethod -Uri ($Origin + '/api/auth/setup-status') -Headers @{Accept='application/json'} -TimeoutSec 5 -ErrorAction Stop
            $enabled = ($null -ne $r -and $null -ne $r.PSObject.Properties['document_worker_enabled'] -and $r.document_worker_enabled -eq $true)
            if ($EnableSegmentedArchive) { $enabled = $enabled -and $null -ne $r.PSObject.Properties['large_pdf_upload_limit_bytes'] -and $r.large_pdf_upload_limit_bytes -eq 67108864 }
            if (-not $enabled) { Write-Warning 'PI_DOCUMENT_WORKER_HTTP_FLAG_FALSE_OR_MISSING' }
            return $enabled
        } catch {
            $ex = $_.Exception
            $status = $null
            if ($ex -is [System.Net.WebException] -and $null -ne $ex.Response -and $ex.Response -is [System.Net.HttpWebResponse]) {
                $status = [int]$ex.Response.StatusCode
            } elseif ($ex.PSObject.Properties['Response'] -and $null -ne $ex.Response -and $ex.Response.PSObject.Properties['StatusCode']) {
                $status = [int]$ex.Response.StatusCode
            }
            if ($null -ne $status) {
                Write-Warning ('PI_DOCUMENT_WORKER_HTTP_STATUS=' + $status)
                if ($status -notin @(502,503,504)) { return $false }
            } else {
                Write-Warning ('PI_DOCUMENT_WORKER_HTTP_TRANSPORT=' + $ex.GetType().Name)
            }
            if ($attempt -lt 4) { Start-Sleep -Milliseconds (250 * $attempt) }
        }
    }
    return $false
}
function Ensure-DocumentWorker {
    if (-not $EnableDocumentWorker) { return }
    $artisan = Join-Path $Root 'artisan'
    $expected = '"' + $artisan + '"'
    $workers = @(Get-CimInstance Win32_Process -ErrorAction Stop | Where-Object {
        $_.ExecutablePath -and $_.CommandLine -and
        [string]::Equals([string]$_.ExecutablePath,[IO.Path]::GetFullPath($PhpExe),[StringComparison]::OrdinalIgnoreCase) -and
        ($_.CommandLine.IndexOf($expected,[StringComparison]::OrdinalIgnoreCase) -ge 0 -or
         $_.CommandLine.IndexOf($artisan + ' pi:pdf-worker',[StringComparison]::OrdinalIgnoreCase) -ge 0) -and
        $_.CommandLine -match '(?i)\s+pi:pdf-worker(?:\s|$)' -and $_.CommandLine -notmatch '(?i)\s--once(?:\s|$)'
    })
    if ($workers.Count -gt 1) { throw 'PI_DOCUMENT_WORKER_MULTIPLE_OWNED_PROCESSES' }
    if ($workers.Count -eq 1 -and $EnableSegmentedArchive -and $workers[0].CommandLine -notmatch '(?i)upload_max_filesize=64M') { throw 'PI_SEGMENTED_EXISTING_WORKER_RESTART_REQUIRED' }
    if ($workers.Count -eq 1) { Assert-EngineBinding ([string]$workers[0].CommandLine); Write-Output ('PI_DOCUMENT_WORKER=REUSED PID=' + $workers[0].ProcessId); return }
    $logDir = Join-Path $env:LOCALAPPDATA 'PlanningIntelligence\Runtime'
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    $token = [guid]::NewGuid().ToString('N')
    $stdout = Join-Path $logDir ('pdf-worker-' + $token + '.out.log')
    $stderr = Join-Path $logDir ('pdf-worker-' + $token + '.err.log')
    $args = @('-d','variables_order=EGPCS','-d','memory_limit=512M')
    if ($EnableSegmentedArchive) { $args += @('-d','upload_max_filesize=64M','-d','post_max_size=80M') }
    if ($script:EngineBinding) { $args += @('-d',('pi_engine_binding='+$script:EngineBinding)) }
    $args += @($expected,'pi:pdf-worker')
    $worker = Start-Process -FilePath $PhpExe -ArgumentList $args -WorkingDirectory $Root -WindowStyle Hidden -PassThru -RedirectStandardOutput $stdout -RedirectStandardError $stderr
    for ($i=0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 250
        if ($worker.HasExited) { throw 'PI_DOCUMENT_WORKER_START_FAILED_INSPECT_LOGS' }
        if ((Test-Path -LiteralPath $stdout) -and (Get-Content -LiteralPath $stdout -Raw) -match 'PI_PDF_WORKER_READY') {
            Write-Output ('PI_DOCUMENT_WORKER=STARTED PID=' + $worker.Id)
            return
        }
    }
    throw 'PI_DOCUMENT_WORKER_READINESS_NOT_CONFIRMED'
}
if (-not (Test-Path -LiteralPath $Root -PathType Container)) {
    throw 'PI_R74_ORIGINAL_APP_ROOT_MISSING'
}
Write-Output ('PI_R74_MODE=' + $Mode)
Write-Output ('PI_R74_ORIGIN=' + $Origin)
if ($Mode -eq 'Audit') {
    $listeners = @(Get-Listeners)
    Write-Output ('PI_R74_LISTENERS=' + $listeners.Count)
    if ($listeners.Count) {
        Write-Output ('PI_R74_ORIGIN_VERIFIED=' + (Test-OwnedOrigin))
    } else { Write-Output 'PI_R74_SERVER_ABSENT=YES' }
    Write-Output 'PI_R74_AUDIT_MUTATION=NONE'
    return
}
if ($EnableSegmentedArchive -and -not $EnableDocumentWorker) { throw 'PI_SEGMENTED_REQUIRES_DOCUMENT_WORKER' }
if ($IsolatedEngineRoot -and -not $EnableDocumentWorker) { throw 'PI_ISOLATED_ENGINE_REQUIRES_DOCUMENT_WORKER' }
$mutex = [System.Threading.Mutex]::new($false,('Local\PI_R74_ORIGIN_' + $Port))
$locked = $false
# Restore only variables this helper sets; children retain their own snapshot.
$originalProcessEnv = @{}
foreach ($name in @('PI_UNIFIED_PDF','PI_UNIFIED_LOCAL_WORKER','PI_UNIFIED_ADAPTIVE_BATCH','PI_UNIFIED_PYTHON','PI_UNIFIED_NATIVE_TEXT_INDEX','PI_PERSISTENT_CATALOGUE','PI_SEGMENTED_FINAL_ARCHIVE','PHP_INI_SCAN_DIR','MINERU_HOME','HF_HOME','MODELSCOPE_CACHE','XDG_CACHE_HOME','TORCH_HOME','MINERU_MODEL_SOURCE','MINERU_MODEL_SMALL_BACKEND','MINERU_MODEL_VLM_ENGINE','HF_HUB_OFFLINE','TRANSFORMERS_OFFLINE','HF_HUB_DISABLE_TELEMETRY','MINERU_TELEMETRY_DISABLED','CUDA_VISIBLE_DEVICES','OMP_NUM_THREADS','MKL_NUM_THREADS','MINERU_CONFIG','MINERU_MODEL_VLM_SERVER_URL','MINERU_MODEL_VLM_API_KEY','MINERU_LLM_API_KEY','MINERU_API_URL','MINERU_API_KEY','DOCLING_ARTIFACTS_PATH','HF_TOKEN','HUGGING_FACE_HUB_TOKEN','TEMP','TMP','TMPDIR')) {
    $originalProcessEnv[$name] = [Environment]::GetEnvironmentVariable($name,'Process')
}
try {
    $locked = $mutex.WaitOne(15000)
    if (-not $locked) { throw 'PI_R74_START_LOCK_TIMEOUT' }
    if (Test-OwnedOrigin) {
        Write-Output 'PI_R74_RUNTIME=REUSED'
        if ($EnableDocumentWorker) {
            Assert-SourceReady
            Enable-DocumentWorkerEnvironment
            if ($script:EngineBinding) {
                foreach ($listener in @(Get-Listeners)) {
                    $owner = Get-CimInstance Win32_Process -Filter ('ProcessId=' + $listener.OwningProcess) -ErrorAction Stop
                    Assert-EngineBinding ([string]$owner.CommandLine)
                }
            }
            if (Test-DocumentWorkerCapability) {
                Ensure-DocumentWorker
            } else {
                Write-Output 'PI_DOCUMENT_WORKER_EXISTING_HTTP_ENV_UNVERIFIED=RESTART_REQUIRED_FOR_ACTIVATION'
            }
        }
        return
    }
    Assert-SourceReady
    Enable-DocumentWorkerEnvironment
    $logDir = Join-Path $env:LOCALAPPDATA 'PlanningIntelligence\Runtime'
    if (-not (Test-Path -LiteralPath $logDir -PathType Container)) {
        New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    }
    $token = [guid]::NewGuid().ToString('N')
    $stdout = Join-Path $logDir ('r74-' + $token + '.out.log')
    $stderr = Join-Path $logDir ('r74-' + $token + '.err.log')
    # Absolute artisan path links the PHP process chain back to app root.
    $artisan = Join-Path $Root 'artisan'
    # PI-local PHP upload profile; do not edit the shared Herd PHP ini.
    $iniDir = Join-Path $PSScriptRoot 'PI-PHP-INI'
    if (-not (Test-Path -LiteralPath $iniDir -PathType Container)) {
        New-Item -ItemType Directory -Path $iniDir -Force | Out-Null
    }
    $ini = Join-Path $iniDir '99-pi-document-upload.ini'
    $profile = "upload_max_filesize=20M`r`npost_max_size=32M`r`n"
    if (-not (Test-Path -LiteralPath $ini)) {
        [IO.File]::WriteAllText($ini,$profile,[Text.Encoding]::ASCII)
    }
    elseif ([IO.File]::ReadAllText($ini) -cne $profile) {
        throw 'PI_UPLOAD_PROFILE_DRIFT_HOLD'
    }
    $env:PHP_INI_SCAN_DIR = [string]$env:PHP_INI_SCAN_DIR + ';' + $iniDir
    # Opt-in worker mode uses the same PHP built-in HTTP server and Laravel
    # router directly: artisan serve's child did not retain effective storage
    # configuration on Windows. Keep PHP -d options on the actual HTTP process.
    # The established non-worker launch path remains unchanged.
    $workingDirectory = $Root
    if ($EnableDocumentWorker) {
        $public = Join-Path $Root 'public'
        $router = Join-Path $Root 'server.php'
        if (-not (Test-Path -LiteralPath $router -PathType Leaf)) {
            $router = Join-Path $Root 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
        }
        if (-not (Test-Path -LiteralPath $router -PathType Leaf)) { throw 'PI_DOCUMENT_WORKER_LARAVEL_ROUTER_MISSING' }
        $uploadSize = if ($EnableSegmentedArchive) { '64M' } else { '20M' }
        $postSize = if ($EnableSegmentedArchive) { '80M' } else { '32M' }
        $args = @('-d','variables_order=EGPCS','-d',('upload_max_filesize='+$uploadSize),'-d',('post_max_size='+$postSize))
        if ($script:EngineBinding) { $args += @('-d',('pi_engine_binding='+$script:EngineBinding)) }
        $args += @('-S',('127.0.0.1:' + $Port),'-t',('"' + $public + '"'),('"' + $router + '"'))
        $workingDirectory = $public
    } else {
        $args = @('-d','variables_order=EGPCS',('"' + $artisan + '"'),'serve','--no-reload','--host=127.0.0.1',('--port=' + $Port))
    }
    $process = Start-Process -FilePath $PhpExe -ArgumentList $args -WorkingDirectory $workingDirectory -WindowStyle Hidden -PassThru -RedirectStandardOutput $stdout -RedirectStandardError $stderr
    for ($i=0; $i -lt 60; $i++) {
        Start-Sleep -Milliseconds 500
        if (Test-ExactAsset) {
            if (-not (Test-OwnedOrigin)) { throw 'PI_R74_ORIGIN_OWNERSHIP_FAILED' }
            Write-Output 'PI_R74_RUNTIME=STARTED'
            Write-Output ('PI_R74_START_PID=' + $process.Id)
            if ($EnableDocumentWorker -and -not (Test-DocumentWorkerCapability)) { throw 'PI_DOCUMENT_WORKER_HTTP_CAPABILITY_MISSING' }
            Ensure-DocumentWorker
            return
        }
        if ($process.HasExited) { break }
    }
    throw 'PI_R74_START_FAILED_INSPECT_LOCALAPPDATA_LOGS'
} finally {
    foreach ($name in $originalProcessEnv.Keys) {
        [Environment]::SetEnvironmentVariable($name,$originalProcessEnv[$name],'Process')
    }
    if ($locked) { $mutex.ReleaseMutex() }
    $mutex.Dispose()
}
