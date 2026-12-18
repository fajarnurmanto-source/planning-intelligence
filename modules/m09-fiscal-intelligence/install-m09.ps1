<#
.SYNOPSIS
    Modul Instalasi Aman v2.0 untuk Paket M09 (Fiscal Intelligence) - Planning Intelligence (PI)
.DESCRIPTION
    Menyiapkan ruang kerja terisolasi M09 secara idempotent dan fail-closed tanpa:
    - migrasi/reset database
    - mutasi .env, APP_KEY, atau kredensial
    - aktivasi scheduler / paid API / background monitoring
    - operasi git destruktif (reset/clean/pull/add-all)
    - perubahan arsip/receipt penutupan M01-M08 (khususnya M07)
    - pembukaan counted gate (tetap CLOSED, Operational Hold, protokol beku CB22-v1.0)
#>

[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string]$ProjectRoot = "D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0",
    [string]$PackageDir  = "",
    [switch]$VerifyOnly,
    [switch]$SkipRuntimeProbe,
    [switch]$Rollback
)

$ErrorActionPreference = "Stop"

if ([string]::IsNullOrWhiteSpace($PackageDir)) {
    $PackageDir = Split-Path -Parent $MyInvocation.MyCommand.Path
}

function Write-Utf8NoBom([string]$Path, [string]$Text) {
    $Parent = Split-Path -Parent $Path
    if (-not [string]::IsNullOrWhiteSpace($Parent) -and -not (Test-Path $Parent)) {
        New-Item -ItemType Directory -Path $Parent -Force | Out-Null
    }
    $Enc = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Text, $Enc)
}

function Get-FileMetadataOnly([string]$Path) {
    if (-not (Test-Path $Path)) {
        return [ordered]@{ exists = $false; length = $null; last_write_utc = $null }
    }
    $Item = Get-Item -Path $Path
    return [ordered]@{
        exists         = $true
        length         = $Item.Length
        last_write_utc = $Item.LastWriteTimeUtc.ToString("o")
    }
}

$Timestamp    = Get-Date -Format "yyyyMMdd_HHmmss"
$LaravelDir   = Join-Path $ProjectRoot "laravel"
$EnvPath      = Join-Path $LaravelDir ".env"
$M09TargetDir = Join-Path $ProjectRoot "modules\m09-fiscal-intelligence"
$ReceiptDir   = Join-Path $ProjectRoot "docs\acceptance\m09-fiscal-intelligence"
$RecoveryRoot = "C:\Users\fajar\AppData\Local\PI_Protected_Recovery"
$BackupBase   = Join-Path $RecoveryRoot "M09_INSTALL_BACKUP_$Timestamp"
$M07Recovery  = Join-Path $RecoveryRoot "M07_CLOSURE_bc31dc6b176941d1a3720d3ffcd81f5e"
$PreflightPs1 = Join-Path $PackageDir "scripts\verify-m09-preflight.ps1"
$VerifyPs1    = Join-Path $PackageDir "scripts\verify-m09-install.ps1"

# 1. Mode Rollback
if ($Rollback) {
    Write-Host "[ROLLBACK] Mencari snapshot backup M09 terbaru..." -ForegroundColor Yellow
    if (-not (Test-Path $RecoveryRoot)) {
        Write-Warning "Direktori recovery tidak ditemukan: $RecoveryRoot"
        exit 0
    }
    $LatestBackup = Get-ChildItem -Path $RecoveryRoot -Directory -Filter "M09_INSTALL_BACKUP_*" |
                    Sort-Object CreationTime -Descending | Select-Object -First 1
    if (-not $LatestBackup) {
        Write-Warning "Tidak ada snapshot M09_INSTALL_BACKUP_* yang ditemukan."
        exit 0
    }
    $MetaPath = Join-Path $LatestBackup.FullName "backup-meta.json"
    $HadExisting = $false
    if (Test-Path $MetaPath) {
        $Meta = Get-Content -Path $MetaPath -Raw -Encoding UTF8 | ConvertFrom-Json
        $HadExisting = [bool]$Meta.preexisting_m09_dir
    } else {
        $HadExisting = Test-Path (Join-Path $LatestBackup.FullName "m09-fiscal-intelligence")
    }

    if ($PSCmdlet.ShouldProcess($M09TargetDir, "Rollback dari $($LatestBackup.FullName)")) {
        if (Test-Path $M09TargetDir) {
            Remove-Item -Path $M09TargetDir -Recurse -Force
        }
        if ($HadExisting) {
            $SavedM09 = Join-Path $LatestBackup.FullName "m09-fiscal-intelligence"
            Copy-Item -Path $SavedM09 -Destination $M09TargetDir -Recurse -Force
            $Action = "RESTORED_PREVIOUS_M09_DIR"
            Write-Host "[ROLLBACK] Direktori M09 dipulihkan dari $($LatestBackup.FullName)" -ForegroundColor Green
        } else {
            $Action = "REMOVED_NEW_M09_DIR"
            Write-Host "[ROLLBACK] Direktori M09 dihapus bersih (sebelum instalasi tidak ada)." -ForegroundColor Green
        }
        if (-not (Test-Path $ReceiptDir)) {
            New-Item -ItemType Directory -Path $ReceiptDir -Force | Out-Null
        }
        $RollbackReceipt = [ordered]@{
            module             = "M09"
            action             = $Action
            timestamp_iso      = (Get-Date -Format "o")
            restored_from      = $LatestBackup.FullName
            m07_recovery_check = (Test-Path $M07Recovery)
            counted_gate       = "CLOSED"
            numeric_admission  = 0
        }
        Write-Utf8NoBom -Path (Join-Path $ReceiptDir "rollback-receipt-$Timestamp.json") -Text (($RollbackReceipt | ConvertTo-Json -Depth 4) + "`n")
    }
    exit 0
}

Write-Host "=== PI M09 (Fiscal Intelligence) Installer v2.0 ===" -ForegroundColor Cyan

# 2. Preflight Check (Wajib, Read-Only, Fail-Closed)
if (-not (Test-Path $PreflightPs1)) {
    throw "Script preflight tidak ditemukan: $PreflightPs1"
}
$PreflightArgs = @{
    ProjectRoot = $ProjectRoot
    PackageDir  = $PackageDir
}
if ($SkipRuntimeProbe) { $PreflightArgs.SkipRuntimeProbe = $true }
$PreflightJsonRaw = & $PreflightPs1 @PreflightArgs
$PreflightExit = $LASTEXITCODE
if ($PreflightExit -ne 0) {
    Write-Host $PreflightJsonRaw -ForegroundColor Red
    throw "Preflight GAGAL (fail-closed, exit $PreflightExit). Instalasi dibatalkan sebelum menyentuh sistem."
}
Write-Host "[OK] Preflight & verifikasi SHA256SUMS.txt lulus." -ForegroundColor Green

if ($VerifyOnly) {
    Write-Host "[INFO] Mode -VerifyOnly aktif; tidak ada perubahan file dilakukan." -ForegroundColor Yellow
    Write-Output $PreflightJsonRaw
    exit 0
}

# Rekam metadata .env sebelum instalasi (tanpa membaca isi rahasia)
$EnvBefore = Get-FileMetadataOnly -Path $EnvPath

$ManifestPath = Join-Path $PackageDir "m09-manifest.json"
$Manifest = Get-Content -Path $ManifestPath -Raw -Encoding UTF8 | ConvertFrom-Json

# 3. Backup Snapshot untuk Rollback Aman
$PreexistingM09 = Test-Path $M09TargetDir
if ($PSCmdlet.ShouldProcess($BackupBase, "Buat snapshot rollback M09")) {
    New-Item -ItemType Directory -Path $BackupBase -Force | Out-Null
    if ($PreexistingM09) {
        Copy-Item -Path $M09TargetDir -Destination (Join-Path $BackupBase "m09-fiscal-intelligence") -Recurse -Force
        Write-Host "[OK] Backup direktori M09 sebelumnya disimpan di $BackupBase" -ForegroundColor Green
    }
    $BackupMeta = [ordered]@{
        module              = "M09"
        timestamp_iso       = (Get-Date -Format "o")
        preexisting_m09_dir = $PreexistingM09
        audit_head_ref      = $Manifest.baseline.audit_head
        frozen_protocol     = $Manifest.frozen_protocol
    }
    Write-Utf8NoBom -Path (Join-Path $BackupBase "backup-meta.json") -Text (($BackupMeta | ConvertTo-Json -Depth 4) + "`n")
}

# 4. Buat Struktur Direktori Terisolasi M09
$SubDirs = @(
    $M09TargetDir,
    (Join-Path $M09TargetDir "rulepack"),
    (Join-Path $M09TargetDir "scripts"),
    (Join-Path $M09TargetDir "templates"),
    (Join-Path $M09TargetDir "staging\aggregate"),
    (Join-Path $M09TargetDir "staging\detail"),
    (Join-Path $M09TargetDir "staging\cost-units"),
    (Join-Path $M09TargetDir "tests"),
    $ReceiptDir
)
foreach ($Dir in $SubDirs) {
    if (-not (Test-Path $Dir)) {
        if ($PSCmdlet.ShouldProcess($Dir, "Buat direktori")) {
            New-Item -ItemType Directory -Path $Dir -Force | Out-Null
        }
    }
}

# 5. Salin Artefak Paket secara Terkontrol (Preserve existing staged data files!)
$CopyFiles = @(
    "m09-manifest.json",
    "SHA256SUMS.txt",
    "README.md",
    "rulepack\m09-rulepack-v0.2.json",
    "rulepack\m09-staging-schema.json",
    "scripts\validate-m09-staging.py",
    "scripts\verify-m09-preflight.ps1",
    "scripts\verify-m09-install.ps1",
    "templates\source-qualification-checklist.json",
    "templates\observed-receipt-template.json",
    "staging\aggregate\README.md",
    "staging\detail\README.md",
    "staging\cost-units\README.md",
    "tests\test_m09_gate.py"
)

foreach ($Rel in $CopyFiles) {
    $Src = Join-Path $PackageDir $Rel
    $Dst = Join-Path $M09TargetDir $Rel
    if (-not (Test-Path $Src)) {
        throw "File paket wajib hilang: $Src"
    }
    if ($PSCmdlet.ShouldProcess($Dst, "Salin $Rel")) {
        $DstParent = Split-Path -Parent $Dst
        if (-not (Test-Path $DstParent)) {
            New-Item -ItemType Directory -Path $DstParent -Force | Out-Null
        }
        Copy-Item -Path $Src -Destination $Dst -Force
    }
}

# 6. Verifikasi Metadata .env Tidak Berubah & Tulis Receipt Awal
$ReceiptPath = Join-Path $ReceiptDir "observed-receipt-init.json"
if ($PSCmdlet.ShouldProcess($ReceiptPath, "Tulis receipt observasi awal")) {
    $EnvAfter = Get-FileMetadataOnly -Path $EnvPath
    $EnvUntouched = (
        $EnvBefore.exists -eq $EnvAfter.exists -and
        $EnvBefore.length -eq $EnvAfter.length -and
        $EnvBefore.last_write_utc -eq $EnvAfter.last_write_utc
    )
    if (-not $EnvUntouched) {
        throw "PERINGATAN: Metadata .env berubah selama proses instalasi!"
    }

    $ManifestHash = (Get-FileHash -Path (Join-Path $M09TargetDir "m09-manifest.json") -Algorithm SHA256).Hash.ToLower()
    $SumsHash     = (Get-FileHash -Path (Join-Path $M09TargetDir "SHA256SUMS.txt") -Algorithm SHA256).Hash.ToLower()

    $InitReceipt = [ordered]@{
        module                  = "M09"
        package_version         = $Manifest.package_version
        stage                   = "INSTALLED_UNADMITTED_OPERATIONAL_HOLD"
        timestamp_iso           = (Get-Date -Format "o")
        audit_head_ref          = $Manifest.baseline.audit_head
        frozen_protocol         = $Manifest.frozen_protocol
        canonical_config_ref    = $Manifest.canonical_config_ref
        operational_status      = $Manifest.operational_status
        counted_gate            = $Manifest.counted_gate
        numeric_admission       = 0
        production_admission    = "DENIED"
        legal_applicability     = "NOT_ASSESSED"
        retroactive_auth        = $false
        manifest_sha256         = $ManifestHash
        package_sha256sums_hash = $SumsHash
        m07_recovery_intact     = (Test-Path $M07Recovery)
        env_metadata_untouched  = $EnvUntouched
        backup_location         = $BackupBase
        notes                   = "Ruang kerja M09 v2.0 terpasang secara lokal tanpa migrasi DB, tanpa mutasi APP_KEY/.env, tanpa scheduler, tanpa mutasi M01-M08."
    }
    Write-Utf8NoBom -Path $ReceiptPath -Text (($InitReceipt | ConvertTo-Json -Depth 5) + "`n")

    Write-Host "[OK] Receipt ditulis: $ReceiptPath" -ForegroundColor Green
    if (Test-Path $VerifyPs1) {
        & $VerifyPs1 -ProjectRoot $ProjectRoot -PackageDir $PackageDir
        if ($LASTEXITCODE -ne 0) {
            throw "Verifikasi pasca-instalasi GAGAL (exit $LASTEXITCODE). Jalankan .\install-m09.ps1 -Rollback bila diperlukan."
        }
    }
    Write-Host "[SELESAI] Instalasi M09 v2.0 selesai di $M09TargetDir (Status: OPERATIONAL_HOLD | Gate: CLOSED)" -ForegroundColor Cyan
}
