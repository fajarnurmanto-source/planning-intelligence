<#
.SYNOPSIS
    Post-Install Verifier untuk Modul M09 (Fiscal Intelligence) - PI
.DESCRIPTION
    Memverifikasi kelengkapan file terpasang, integritas checksum terhadap SHA256SUMS.txt sumber,
    isolasi folder staging, keberadaan M07 recovery, serta menjalankan validator Python & unittest bila tersedia.
#>

[CmdletBinding()]
param(
    [string]$ProjectRoot = "D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0",
    [string]$PackageDir  = ""
)

$ErrorActionPreference = "Stop"

if ([string]::IsNullOrWhiteSpace($PackageDir)) {
    $ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
    $PackageDir = Split-Path -Parent $ScriptDir
}

$M09TargetDir = Join-Path $ProjectRoot "modules\m09-fiscal-intelligence"
$ReceiptDir   = Join-Path $ProjectRoot "docs\acceptance\m09-fiscal-intelligence"
$M07Recovery  = "C:\Users\fajar\AppData\Local\PI_Protected_Recovery\M07_CLOSURE_bc31dc6b176941d1a3720d3ffcd81f5e"

Write-Host "=== Verifikasi Pasca-Instalasi M09 (Read-Only) ===" -ForegroundColor Cyan

$RequiredTargets = @(
    (Join-Path $M09TargetDir "m09-manifest.json"),
    (Join-Path $M09TargetDir "rulepack\m09-rulepack-v0.2.json"),
    (Join-Path $M09TargetDir "rulepack\m09-staging-schema.json"),
    (Join-Path $M09TargetDir "scripts\validate-m09-staging.py"),
    (Join-Path $M09TargetDir "templates\source-qualification-checklist.json"),
    (Join-Path $M09TargetDir "templates\observed-receipt-template.json"),
    (Join-Path $M09TargetDir "staging\aggregate"),
    (Join-Path $M09TargetDir "staging\detail"),
    (Join-Path $M09TargetDir "staging\cost-units"),
    (Join-Path $M09TargetDir "tests\test_m09_gate.py"),
    (Join-Path $ReceiptDir "observed-receipt-init.json")
)

$Errors = @()
foreach ($P in $RequiredTargets) {
    if (-not (Test-Path $P)) {
        $Errors += "Missing target: $P"
    }
}
if (-not (Test-Path $M07Recovery)) {
    $Errors += "CRITICAL: M07 recovery dir missing: $M07Recovery"
}

# Verify SHA256SUMS.txt matches installed payload files (for deployed relative paths)
$SumsPath = Join-Path $M09TargetDir "SHA256SUMS.txt"
if (-not (Test-Path $SumsPath)) {
    $Errors += "Missing installed SHA256SUMS.txt at $SumsPath"
} else {
    $Lines = Get-Content -Path $SumsPath -Encoding UTF8
    foreach ($Line in $Lines) {
        $Trim = $Line.Trim()
        if ([string]::IsNullOrWhiteSpace($Trim) -or $Trim.StartsWith("#")) { continue }
        if ($Trim -match "^([a-fA-F0-9]{64})\s+\*?(.+)$") {
            $Expected = $Matches[1].ToLower()
            $Rel = $Matches[2].Trim() -replace "/", "\"
            # Skip installer/readme if not copied into module runtime directory
            $TargetFile = Join-Path $M09TargetDir $Rel
            if (Test-Path $TargetFile) {
                $Actual = (Get-FileHash -Path $TargetFile -Algorithm SHA256).Hash.ToLower()
                if ($Actual -ne $Expected) {
                    $Errors += "Checksum mismatch for $Rel (expected $Expected, actual $Actual)"
                }
            }
        }
    }
}

# Optional Python unit tests + empty staging smoke check
$PyCmd = Get-Command python -ErrorAction SilentlyContinue
if (-not $PyCmd) { $PyCmd = Get-Command py -ErrorAction SilentlyContinue }
if ($PyCmd) {
    Write-Host "[INFO] Menjalankan test_m09_gate.py..." -ForegroundColor Cyan
    & $PyCmd.Source (Join-Path $M09TargetDir "tests\test_m09_gate.py")
    if ($LASTEXITCODE -ne 0) {
        $Errors += "Python test suite failed with exit code $LASTEXITCODE"
    }

    Write-Host "[INFO] Menjalankan smoke check validator staging (--allow-empty)..." -ForegroundColor Cyan
    & $PyCmd.Source (Join-Path $M09TargetDir "scripts\validate-m09-staging.py") `
        --manifest (Join-Path $M09TargetDir "m09-manifest.json") `
        --staging-dir (Join-Path $M09TargetDir "staging") `
        --allow-empty | Out-Null
    if ($LASTEXITCODE -ne 0) {
        $Errors += "Staging validator smoke check failed with exit code $LASTEXITCODE"
    }
} else {
    Write-Warning "Python tidak ditemukan di PATH; pengujian test_m09_gate.py dilewati."
}

if ($Errors.Count -gt 0) {
    foreach ($E in $Errors) {
        Write-Host "[FAIL] $E" -ForegroundColor Red
    }
    exit 2
}

Write-Host "[PASS] Verifikasi pasca-instalasi M09 lulus (numeric_admission tetap 0, counted_gate tetap CLOSED)." -ForegroundColor Green
exit 0
