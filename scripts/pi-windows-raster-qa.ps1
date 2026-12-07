# Isolated qualification of existing Windows QA dependencies and one pinned PDF.
# No installation, runtime startup, Laravel bootstrap, protected source change,
# global environment changes or external acquisition.
param(
    [Parameter(Mandatory=$true)][ValidatePattern('^[a-f0-9]{40}$')][string]$ExpectedHead,
    [Parameter(Mandatory=$true)][string]$OwnerLaravel,
    [string]$SourcePdf
)
$ErrorActionPreference='Stop'
$Repo=Split-Path $PSScriptRoot -Parent
$head=([string](git -C $Repo rev-parse HEAD)).Trim()
if($LASTEXITCODE -ne 0 -or $head -cne $ExpectedHead){throw 'PI_QA_HEAD_HOLD'}
# Tracked worktree must be clean. No clean/reset/stash of user files.
$dirty=@(git -C $Repo status --porcelain --untracked-files=no)
if($LASTEXITCODE -ne 0 -or $dirty.Count -ne 0){throw 'PI_QA_TRACKED_DRIFT_HOLD'}
$QA=Join-Path $env:TEMP 'pi-document-windows-qa-20261205'
$Py=Join-Path $QA 'venv\Scripts\python3.exe'
$Tess='C:\Program Files\Tesseract-OCR\tesseract.exe'
$Data=Join-Path $QA 'tessdata'
$PHP=Join-Path $env:USERPROFILE '.config\herd-lite\bin\php.exe'
$Auto=Join-Path $OwnerLaravel 'vendor\autoload.php'
$ref=Get-Content -LiteralPath (Join-Path $Repo 'docs\acceptance\pi-gunungkidul-scanned-table-visual-reference-v1.json') -Raw | ConvertFrom-Json
$q=Get-Content -LiteralPath (Join-Path $Repo 'qualification\core-completion-20261205\windows\qualification.json') -Raw | ConvertFrom-Json
$pins=@{}
$pins[$Py]='9B7BFFC26240463C965A2A2A5FADA1D8E741C21C25CD2E977728C339B82D9977'
$pins[$Tess]='C66F0F12ED76F6AA455DAC97684BBC86756D6A732380BEE09122454CFDA3F420'
$pins[$PHP]='AF0B3747753D2C1DB2C9709B10BF714F49820366810772BC417AEBD30CCAE8D9'
$pins[$Auto]='DE5508135F6ED4C1C9DE7B0AACBA909D65C50037E31ED5AAFD0C62DE4CA915D5'
$pins[(Join-Path $Data 'configs\tsv')]='59D079BB75D8B3D7C839A3564580CB559E362C93A9D70F234E421C0C3E767E04'
foreach($m in $q.models){$pins[(Join-Path $Data $m.name)]=$m.sha256}
foreach($p in $pins.Keys){
    if(-not (Test-Path -LiteralPath $p -PathType Leaf)){throw "PI_QA_FILE_MISSING=$p"}
    if((Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash -cne $pins[$p]){throw "PI_QA_FILE_HASH_HOLD=$p"}
}
# Existing public source only; never search the owner archive or download.
if(-not $SourcePdf){
    $files=@(Get-ChildItem -LiteralPath $QA -File -Filter '*.pdf' | Select-Object -First 21)
    if($files.Count -gt 20){throw 'PI_QA_SOURCE_SEARCH_LIMIT_HOLD'}
    $matches=@($files | Where-Object {$_.Length -le 80MB -and (Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash -ceq $ref.source_sha256})
    if($matches.Count -ne 1){throw 'PI_QA_PINNED_PDF_MISSING_OR_AMBIGUOUS: supply -SourcePdf for the existing pinned original'}
    $SourcePdf=$matches[0].FullName
}
$source=Get-Item -LiteralPath $SourcePdf
if($source.PSIsContainer -or $source.Length -gt 80MB -or
    (Get-FileHash -LiteralPath $source.FullName -Algorithm SHA256).Hash -cne $ref.source_sha256){throw 'PI_QA_PDF_HASH_HOLD'}
$oldPath=$env:PATH;$oldData=$env:TESSDATA_PREFIX
try{
    $env:PATH="$(Split-Path $Py);$(Split-Path $Tess);$oldPath"
    $env:TESSDATA_PREFIX=$Data
    $raw=& $Py -B (Join-Path $PSScriptRoot 'pi-visual-runtime-probe.py') --php $PHP --autoload $Auto --require-worker-binding
    if($LASTEXITCODE -ne 0){$raw;throw 'PI_QA_DEPENDENCY_HOLD'}
    $probe=($raw -join [Environment]::NewLine)|ConvertFrom-Json
    if($probe.php_binding.state -ne 'PHP_PATH_BINDING_MATCH' -or $probe.holds.Count -ne 0){throw 'PI_QA_BINDING_HOLD'}
    $expected=@{pdftoppm='0C7853D56BC7A0679417B2F84D58608C1C381C4EC712B07C8E4E29D36582F67E';pdfimages='BE80837821A99CBFCBB2F3FCF4F81D575993BFD09EA96DB4837067A204A23088';pdftotext='EEDB0417A5A70EAE7901151CB1A8902D7890187C4BD0535CA54E2C3924584DB5'}
    foreach($k in $expected.Keys){if($probe.engines.$k.sha256 -cne $expected[$k]){throw "PI_QA_POPPLER_PIN_HOLD=$k"}}
    if($probe.packages.cv2.distribution_version -ne '4.10.0.84' -or $probe.packages.numpy.distribution_version -ne '2.3.5' -or $probe.packages.PIL.distribution_version -ne '12.3.0'){throw 'PI_QA_PACKAGE_VERSION_HOLD'}
    $r=& $PHP (Join-Path $PSScriptRoot 'pi-raster-table.php') "--qa-autoload=$Auto" $source.FullName $ref.source_sha256 83 $ref.expected_physical_pages --cell-view
    if($LASTEXITCODE -ne 0){throw 'PI_QA_RASTER_ENGINE_HOLD'}
    $r=($r -join [Environment]::NewLine)|ConvertFrom-Json
    $sample=@($ref.samples|Where-Object {$_.physical_page -eq 83})[0]
    $pairs=@($r.target_pairs.pairs)
    $exact=0
    for($i=0;$i -lt [Math]::Min($pairs.Count,$sample.selected_target_rows.Count);$i++){
        $a=$pairs[$i];$e=$sample.selected_target_rows[$i]
        if($a.unit_raw -ieq $e.unit -and [string]$a.raw -ceq [string]$e.raw -and $a.state -eq 'TARGET_POSITION_CANDIDATE'){$exact++}
    }
    if($r.source_sha256 -cne $ref.source_sha256 -or $r.page -ne 83 -or $r.numeric_admission -ne 0 -or $r.production_admission -cne 'DENIED'){throw 'PI_QA_RASTER_EVIDENCE_HOLD'}
    if((Get-FileHash -LiteralPath $source.FullName -Algorithm SHA256).Hash -cne $ref.source_sha256){throw 'PI_QA_SOURCE_DRIFT_HOLD'}
    [ordered]@{source_head=$head;scope='ISOLATED_CLI_SELECTED_P83_ONLY';source_sha256=$r.source_sha256;page=83;expected=$sample.selected_target_rows.Count;actual_count=$pairs.Count;exact=$exact;word_count=$r.word_count;mapped_words=$r.mapped_words;held_words=$r.held_words;raw_raster_sha256=$r.raster_sha256;renderer=$probe.engines.pdftoppm.version;state=$(if($exact -eq 6 -and $pairs.Count -eq 6){'EXACT_SELECTED_SCOPE_PASS'}else{'SELECTED_SCOPE_HOLD'});numeric_admission=0;production_admission='DENIED';worker='NOT_ASSESSED';package_security='NOT_ASSESSED'}|ConvertTo-Json -Depth 5
}finally{
    $env:PATH=$oldPath;$env:TESSDATA_PREFIX=$oldData
    Write-Output 'PI_PROCESS_ENVIRONMENT=RESTORED'
    Write-Output 'PI_PROTECTED_RUNTIME_MUTATION=NONE'
}
