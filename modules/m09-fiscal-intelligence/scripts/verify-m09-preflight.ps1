<#
.SYNOPSIS
    Read-only Preflight Checker untuk Paket M09 (Fiscal Intelligence) - PI
.DESCRIPTION
    Memeriksa integritas paket (SHA256SUMS.txt), baseline M07, keberadaan folder Laravel,
    guardrail CB22-v1.0 / Operational Hold, status git (read-only), dan opsional probe HTTP
    ke http://127.0.0.1:8820 tanpa mengubah file inti, .env, APP_KEY, DB, atau histori git.
#>

[CmdletBinding()]
param(
    [string]$ProjectRoot = "D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0",
    [string]$PackageDir  = "",
    [switch]$SkipRuntimeProbe,
    [string]$OutputJson  = ""
)

$ErrorActionPreference = "Stop"

if ([string]::IsNullOrWhiteSpace($PackageDir)) {
    $ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
    $PackageDir = Split-Path -Parent $ScriptDir
}

function Write-Utf8NoBom([string]$Path, [string]$Text) {
    $Parent = Split-Path -Parent $Path
    if (-not [string]::IsNullOrWhiteSpace($Parent) -and -not (Test-Path $Parent)) {
        New-Item -ItemType Directory -Path $Parent -Force | Out-Null
    }
    $Enc = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Text, $Enc)
}

function Test-Sha256Sums([string]$RootDir) {
    $SumsPath = Join-Path $RootDir "SHA256SUMS.txt"
    $Result = [ordered]@{
        sums_file_exists = (Test-Path $SumsPath)
        total_checked    = 0
        mismatches       = @()
        missing          = @()
        ok               = $false
    }
    if (-not $Result.sums_file_exists) {
        return $Result
    }
    $Lines = Get-Content -Path $SumsPath -Encoding UTF8
    foreach ($Line in $Lines) {
        $Trim = $Line.Trim()
        if ([string]::IsNullOrWhiteSpace($Trim) -or $Trim.StartsWith("#")) { continue }
        if ($Trim -match "^([a-fA-F0-9]{64})\s+\*?(.+)$") {
            $ExpectedHash = $Matches[1].ToLower()
            $RelPath = $Matches[2].Trim() -replace "/", "\"
            $FullPath = Join-Path $RootDir $RelPath
            $Result.total_checked++
            if (-not (Test-Path $FullPath)) {
                $Result.missing += $RelPath
            } else {
                $ActualHash = (Get-FileHash -Path $FullPath -Algorithm SHA256).Hash.ToLower()
                if ($ActualHash -ne $ExpectedHash) {
                    $Result.mismatches += [ordered]@{
                        file     = $RelPath
                        expected = $ExpectedHash
                        actual   = $ActualHash
                    }
                }
            }
        }
    }
    $Result.ok = ($Result.total_checked -gt 0 -and $Result.missing.Count -eq 0 -and $Result.mismatches.Count -eq 0)
    return $Result
}

$ManifestPath = Join-Path $PackageDir "m09-manifest.json"
if (-not (Test-Path $ManifestPath)) {
    throw "Manifes M09 tidak ditemukan: $ManifestPath"
}
$Manifest = Get-Content -Path $ManifestPath -Raw -Encoding UTF8 | ConvertFrom-Json

$LaravelDir    = Join-Path $ProjectRoot $Manifest.baseline.laravel_subdir
$M07Recovery   = $Manifest.baseline.protected_m07.recovery_dir
$M07Receipt    = Join-Path $ProjectRoot ($Manifest.baseline.protected_m07.observed_receipt -replace "/", "\")
$EnvPath       = Join-Path $LaravelDir ".env"

$SumsCheck = Test-Sha256Sums -RootDir $PackageDir

# Metadata-only check on .env (never reads or prints secret contents)
$EnvMeta = [ordered]@{
    exists = (Test-Path $EnvPath)
    length = $null
    last_write_utc = $null
}
if ($EnvMeta.exists) {
    $Fi = Get-Item -Path $EnvPath
    $EnvMeta.length = $Fi.Length
    $EnvMeta.last_write_utc = $Fi.LastWriteTimeUtc.ToString("o")
}

# Read-only git head/status check (never mutates git state)
$GitInfo = [ordered]@{
    available = $false
    head      = $null
    dirty     = $null
}
$GitCmd = Get-Command git -ErrorAction SilentlyContinue
if ($GitCmd -and (Test-Path (Join-Path $ProjectRoot ".git"))) {
    try {
        $GitInfo.available = $true
        $GitHead = & git -C $ProjectRoot rev-parse HEAD 2>$null
        if ($LASTEXITCODE -eq 0) { $GitInfo.head = ($GitHead | Out-String).Trim() }
        $GitPorcelain = & git -C $ProjectRoot status --porcelain 2>$null
        if ($LASTEXITCODE -eq 0) {
            $GitInfo.dirty = (-not [string]::IsNullOrWhiteSpace(($GitPorcelain | Out-String)))
        }
    } catch {
        $GitInfo.available = $false
    }
}

# Optional read-only HTTP GET probe to local runtime
$RuntimeProbe = [ordered]@{
    skipped     = [bool]$SkipRuntimeProbe
    url         = $Manifest.baseline.runtime_url
    reachable   = $null
    status_code = $null
}
if (-not $SkipRuntimeProbe) {
    try {
        $Resp = Invoke-WebRequest -Uri $Manifest.baseline.runtime_url -Method GET -TimeoutSec 4 -UseBasicParsing -ErrorAction Stop
        $RuntimeProbe.reachable = $true
        $RuntimeProbe.status_code = [int]$Resp.StatusCode
    } catch {
        $RuntimeProbe.reachable = $false
        if ($_.Exception.Response -and $_.Exception.Response.StatusCode) {
            $RuntimeProbe.status_code = [int]$_.Exception.Response.StatusCode
        }
    }
}

# Strict Guard Validation
$GuardErrors = @()
if ($Manifest.module -ne "M09") { $GuardErrors += "module harus 'M09'" }
if ($Manifest.status -ne "BLOCKED") { $GuardErrors += "status harus 'BLOCKED'" }
if ($Manifest.operational_status -ne "OPERATIONAL_HOLD") { $GuardErrors += "operational_status harus 'OPERATIONAL_HOLD'" }
if ($Manifest.frozen_protocol -ne "CB22-v1.0") { $GuardErrors += "frozen_protocol harus 'CB22-v1.0'" }
if ($Manifest.canonical_config_ref -ne "CB22_9") { $GuardErrors += "canonical_config_ref harus 'CB22_9'" }
if ($Manifest.counted_gate -ne "CLOSED") { $GuardErrors += "counted_gate harus 'CLOSED'" }
if ($Manifest.guards.numeric_admission -ne 0) { $GuardErrors += "numeric_admission harus 0" }
if ($Manifest.guards.production_admission -ne "DENIED") { $GuardErrors += "production_admission harus 'DENIED'" }
if ($Manifest.guards.allow_db_migration -eq $true) { $GuardErrors += "allow_db_migration harus false" }
if ($Manifest.guards.allow_db_reset -eq $true) { $GuardErrors += "allow_db_reset harus false" }
if ($Manifest.guards.allow_app_key_mutation -eq $true) { $GuardErrors += "allow_app_key_mutation harus false" }
if ($Manifest.guards.allow_scheduler -eq $true) { $GuardErrors += "allow_scheduler harus false" }
if ($Manifest.guards.allow_paid_apis -eq $true) { $GuardErrors += "allow_paid_apis harus false" }
if ($Manifest.guards.allow_destructive_git -eq $true) { $GuardErrors += "allow_destructive_git harus false" }
if ($Manifest.guards.allow_retroactive_authorization -eq $true) { $GuardErrors += "allow_retroactive_authorization harus false" }

$PathsOk = (Test-Path $ProjectRoot) -and (Test-Path $LaravelDir) -and (Test-Path $M07Recovery)
$PreflightPass = $PathsOk -and $SumsCheck.ok -and ($GuardErrors.Count -eq 0)

$Report = [ordered]@{
    module               = "M09"
    check_type           = "PREFLIGHT_READ_ONLY"
    timestamp_iso        = (Get-Date -Format "o")
    preflight_pass       = $PreflightPass
    project_root         = $ProjectRoot
    project_root_exists  = (Test-Path $ProjectRoot)
    laravel_dir_exists   = (Test-Path $LaravelDir)
    m07_recovery_exists  = (Test-Path $M07Recovery)
    m07_receipt_exists   = (Test-Path $M07Receipt)
    env_metadata_only    = $EnvMeta
    git_read_only        = $GitInfo
    runtime_probe        = $RuntimeProbe
    package_sha256sums   = $SumsCheck
    guard_errors         = $GuardErrors
    numeric_admission    = 0
    production_admission = "DENIED"
    operational_status   = "OPERATIONAL_HOLD"
    counted_gate         = "CLOSED"
    frozen_protocol      = "CB22-v1.0"
}

$JsonText = $Report | ConvertTo-Json -Depth 6
if (-not [string]::IsNullOrWhiteSpace($OutputJson)) {
    Write-Utf8NoBom -Path $OutputJson -Text ($JsonText + "`n")
}
Write-Output $JsonText

if (-not $PreflightPass) {
    exit 2
}
exit 0
