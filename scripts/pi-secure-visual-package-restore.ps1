# Reproduce a QA candidate at an explicitly selected new path. Never modifies production.
param(
    [Parameter(Mandatory=$true)][string]$Destination,
    [Parameter(Mandatory=$true)][string]$Python,
    [Parameter(Mandatory=$true)][string]$Micromamba,
    [Parameter(Mandatory=$true)][string]$PinnedModelDirectory
)
$ErrorActionPreference='Stop'
$Repo=Split-Path $PSScriptRoot -Parent
$Evidence=Join-Path $Repo 'qualification/core-completion-20261205/visual-secure-package'
$Destination=[IO.Path]::GetFullPath($Destination)
if(Test-Path -LiteralPath $Destination){throw 'PI_PACKAGE_DESTINATION_EXISTS_HOLD'}
$pin=Get-Content "$Evidence/micromamba-provenance.json" -Raw|ConvertFrom-Json
if((Get-FileHash -LiteralPath $Micromamba -Algorithm SHA256).Hash.ToLower() -cne $pin.sha256){throw 'PI_SOLVER_HASH_HOLD'}
$q=Get-Content "$Repo/qualification/core-completion-20261205/windows/qualification.json" -Raw|ConvertFrom-Json
foreach($model in $q.models){
    if((Get-FileHash -LiteralPath (Join-Path $PinnedModelDirectory $model.name) -Algorithm SHA256).Hash -cne $model.sha256){throw 'PI_MODEL_HASH_HOLD'}
}
if((Get-FileHash -LiteralPath (Join-Path $PinnedModelDirectory 'configs/tsv') -Algorithm SHA256).Hash -cne '59D079BB75D8B3D7C839A3564580CB559E362C93A9D70F234E421C0C3E767E04'){throw 'PI_MODEL_CONFIG_HOLD'}
$version=& $Python -I -B -c 'import platform;print(platform.python_version())'
if($LASTEXITCODE -or $version -cne '3.14.7'){throw 'PI_PYTHON_VERSION_HOLD'}
New-Item -ItemType Directory -Path $Destination | Out-Null
# Verify SHA256 before linking packages or executing package installation hooks.
& $Micromamba create --download-only -y -r "$Destination/solver-root" -p "$Destination/native" --file "$Evidence/native-win64-explicit.lock"
if($LASTEXITCODE){throw 'PI_NATIVE_PACKAGE_DOWNLOAD_HOLD'}
$packages=Get-Content "$Evidence/native-package-manifest.json" -Raw|ConvertFrom-Json
foreach($package in $packages){
    $uri=[Uri]$package.url
    $archive=Join-Path "$Destination/solver-root/pkgs/https" ($uri.Host+$uri.AbsolutePath)
    if((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLower() -cne $package.sha256){throw 'PI_NATIVE_ARCHIVE_SHA256_HOLD'}
}
& $Micromamba create --offline -y -r "$Destination/solver-root" -p "$Destination/native" --file "$Evidence/native-win64-explicit.lock"
if($LASTEXITCODE){throw 'PI_NATIVE_PACKAGE_RESTORE_HOLD'}
& $Python -I -B -m venv "$Destination/venv"
if($LASTEXITCODE){throw 'PI_VENV_RESTORE_HOLD'}
& "$Destination/venv/Scripts/python.exe" -I -B -m pip --isolated --disable-pip-version-check install --index-url https://pypi.org/simple --only-binary=:all: --require-hashes --no-deps -r "$Repo/qualification/core-completion-20261205/windows/requirements-win-amd64-py314-candidate.lock"
if($LASTEXITCODE){throw 'PI_WHEEL_RESTORE_HOLD'}
Copy-Item -LiteralPath $PinnedModelDirectory -Destination "$Destination/tessdata" -Recurse
Write-Output 'PI_QA_PACKAGE_RESTORED=OCR_CANDIDATE_ONLY'
Write-Output 'PI_RENDERER_SECURITY=EXTERNAL_PACKAGE_SECURITY_HOLD'
# Bind paths through constructor or subprocess-only PI_VISUAL_PYTHON,
# PI_VISUAL_TESSERACT, PI_VISUAL_PDFTOPPM and TESSDATA_PREFIX after renderer approval.
