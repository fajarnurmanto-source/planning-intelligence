# PI local deterministic benchmark runner V1. Run only from a reviewed local copy.
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)]
    [ValidatePattern('^[a-f0-9]{40}$')]
    [string]$ApprovedCommit
)
$ErrorActionPreference='Stop'
$qa='D:\Research\PlanningIntelligence\CORE_W1_QA_69d4f31a017242299c96bfc3ac5e6558'
$source=Join-Path $qa 'source'
$php='C:\Users\fajar\.config\herd-lite\bin\php.exe'
$pdf=Join-Path $qa 'corpus\YOG-DINSOS-RENJA-2026.pdf'
$sha='481D43113D477786304C14E7482E67DFE56FF6C04B2C970E21542E1EDBC3D368'
$branch='codex/pi-core-w1-document-intelligence'
foreach($p in @($qa,$source,$php,$pdf)){
    if(!(Test-Path -LiteralPath $p)){throw 'PI_RUNNER_PATH_HOLD'}
}
# Refuse reparse points in the QA directory ancestry.
$d=Get-Item -LiteralPath $source
while($d){
    if($d.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_RUNNER_REPARSE_HOLD'}
    $d=$d.Parent
}
Push-Location -LiteralPath $source
try{
    $remote=git remote get-url origin
    if($LASTEXITCODE -ne 0 -or $remote -notin @('https://github.com/fajarnurmanto-source/planning-intelligence','https://github.com/fajarnurmanto-source/planning-intelligence.git')){throw 'PI_RUNNER_REMOTE_HOLD'}
    $dirty=git status --porcelain --untracked-files=no
    if($LASTEXITCODE -ne 0 -or $dirty){throw 'PI_RUNNER_TRACKED_DRIFT_HOLD'}
    git -c core.hooksPath=NUL fetch --no-tags origin $branch
    if($LASTEXITCODE -ne 0){throw 'PI_RUNNER_FETCH_HOLD'}
    git merge-base --is-ancestor $ApprovedCommit FETCH_HEAD
    if($LASTEXITCODE -ne 0){throw 'PI_RUNNER_COMMIT_SCOPE_HOLD'}
    git -c core.hooksPath=NUL checkout --detach $ApprovedCommit
    if($LASTEXITCODE -ne 0 -or (git rev-parse HEAD).Trim() -ne $ApprovedCommit){throw 'PI_RUNNER_CHECKOUT_HOLD'}
    if((Get-FileHash -LiteralPath $pdf -Algorithm SHA256).Hash -ne $sha){throw 'PI_RUNNER_SOURCE_HASH_HOLD'}
    $modules=@(& $php -m)
    foreach($ext in @('dom','libxml','mbstring')){
        if($modules -notcontains $ext){throw "PI_RUNNER_EXTENSION_HOLD:$ext"}
    }
    if(!(Test-Path -LiteralPath 'laravel\vendor\autoload.php')){throw 'PI_RUNNER_AUTOLOAD_HOLD'}
    # Never import arbitrary shell commands, run migrations, or accept a remote job descriptor.
    # Reviewed PHP and its dependencies still execute with the current OS user's rights.
    $stamp=Get-Date -Format 'yyyyMMdd-HHmmss-fff'
    $out=Join-Path $qa "runner-receipt-$stamp.json"
    $err=Join-Path $qa "runner-stderr-$stamp.log"
    $raw=& $php 'scripts\pi-coordinate-benchmark.php' $pdf $sha 141 2> $err
    $exitCode=$LASTEXITCODE
    $raw | Set-Content -LiteralPath $out -Encoding UTF8
    if($exitCode -ne 0){throw "PI_RUNNER_BENCHMARK_HOLD:$exitCode"}
    $r=Get-Content -LiteralPath $out -Raw | ConvertFrom-Json
    if($r.schema -ne 'PI_COORDINATE_BENCHMARK_V1' -or $r.source_sha256 -ne $sha -or $r.physical_pages -ne 141 -or $r.word_count -ne 43571 -or ($r.mapped_words+$r.held_words) -ne $r.word_count -or $r.numeric_admission -ne 0 -or $r.production_admission -ne 'DENIED'){throw 'PI_RUNNER_RECEIPT_CONTRACT_HOLD'}
    $summary=[ordered]@{schema='PI_LOCAL_RUNNER_SUMMARY_V1';commit=$ApprovedCommit;source_sha256=$sha;physical_pages=$r.physical_pages;word_count=$r.word_count;mapped_words=$r.mapped_words;held_words=$r.held_words;candidate_money_cells=$r.candidate_money_cells;baseline_count_guard=($r.mapped_words -ge 4837 -and $r.candidate_money_cells -ge 156);semantic_accuracy=$r.semantic_accuracy;numeric_admission=0;production_admission='DENIED';receipt_sha256=(Get-FileHash -LiteralPath $out -Algorithm SHA256).Hash}
    $summary | ConvertTo-Json -Depth 5
    Write-Host "PI_LOCAL_RECEIPT=$out"
    if(!$summary.baseline_count_guard){throw 'PI_RUNNER_BASELINE_COUNT_HOLD'}
    Write-Host 'PI_LOCAL_RUNNER=EXECUTED'
}finally{Pop-Location}
