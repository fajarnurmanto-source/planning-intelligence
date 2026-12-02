# Reviewed, manually initiated QA runner. Not an OS sandbox.
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)]
    [ValidatePattern('^[a-f0-9]{40}$')]
    [string]$ApprovedCommit,
    [Parameter(Mandatory=$true)]
    [ValidatePattern('^[A-Fa-f0-9]{64}$')]
    [string]$ApprovedPhpSha256
)
$ErrorActionPreference='Stop'
$qa='D:\Research\PlanningIntelligence\CORE_W1_QA_69d4f31a017242299c96bfc3ac5e6558'
$source=Join-Path $qa 'source'
$php='C:\Users\fajar\.config\herd-lite\bin\php.exe'
$pdf=Join-Path $qa 'corpus\YOG-DINSOS-RENJA-2026.pdf'
$sha='481D43113D477786304C14E7482E67DFE56FF6C04B2C970E21542E1EDBC3D368'
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
$principal=New-Object Security.Principal.WindowsPrincipal($identity)
if($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'PI_RUNNER_ELEVATED_HOLD'}
foreach($p in @($source,$pdf,$php)){
    if(!(Test-Path -LiteralPath $p)){throw 'PI_RUNNER_PATH_HOLD'}
    $d=Get-Item -LiteralPath $p
    while($d){
        if($d.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_RUNNER_REPARSE_HOLD'}
        if($d -is [IO.FileInfo]){$d=$d.Directory}else{$d=$d.Parent}
    }
}
if((Get-FileHash -LiteralPath $php -Algorithm SHA256).Hash -ne $ApprovedPhpSha256){throw 'PI_RUNNER_PHP_HASH_HOLD'}
# No network fetch or checkout in this runner. Operator stages and reviews the commit.
Push-Location -LiteralPath $source
try{
    $head=git rev-parse HEAD
    if($LASTEXITCODE -ne 0 -or $head -ne $ApprovedCommit){throw 'PI_RUNNER_COMMIT_HOLD'}
    $dirty=git status --porcelain --untracked-files=no
    if($LASTEXITCODE -ne 0 -or $dirty){throw 'PI_RUNNER_TRACKED_DRIFT_HOLD'}
    if((Get-FileHash -LiteralPath $pdf -Algorithm SHA256).Hash -ne $sha){throw 'PI_RUNNER_SOURCE_HASH_HOLD'}
    foreach($p in @('laravel\.env','laravel\bootstrap\cache\config.php')){
        if(Test-Path -LiteralPath $p){throw 'PI_RUNNER_CONFIG_HOLD'}
    }
    if(!(Test-Path -LiteralPath 'laravel\vendor\autoload.php' -PathType Leaf)){throw 'PI_RUNNER_AUTOLOAD_HOLD'}
    $stamp=Get-Date -Format 'yyyyMMdd-HHmmss-fff'
    $out=Join-Path $qa "runner-receipt-$stamp.json"
    $err=Join-Path $qa "runner-stderr-$stamp.log"
    # Child process receives an allowlist, not the parent environment.
    $psi=New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName=$php
    $psi.WorkingDirectory=$source
    $psi.Arguments='"scripts\pi-coordinate-benchmark.php" "'+$pdf+'" '+$sha+' 141'
    $psi.UseShellExecute=$false
    $psi.CreateNoWindow=$true
    $psi.RedirectStandardOutput=$true
    $psi.RedirectStandardError=$true
    $psi.EnvironmentVariables.Clear()
    foreach($name in @('SystemRoot','WINDIR','SystemDrive','TEMP','TMP','USERPROFILE','LOCALAPPDATA','ProgramFiles','ProgramFiles(x86)')){
        $v=[Environment]::GetEnvironmentVariable($name,'Process')
        if($v){$psi.EnvironmentVariables[$name]=$v}
    }
    $psi.EnvironmentVariables['PATH']="$env:SystemRoot\System32;$env:SystemRoot"
    foreach($pair in @{APP_ENV='testing';APP_DEBUG='false';DB_CONNECTION='sqlite';DB_DATABASE=':memory:';CACHE_STORE='array';SESSION_DRIVER='array';QUEUE_CONNECTION='sync';PI_R89_CLOUD_ENABLED='false';PI_JDIH_BPK_SEARCH_ENABLED='false';PI_REGULATORY_AUTO_ANCESTRY_ENABLED='false'}.GetEnumerator()){
        $psi.EnvironmentVariables[$pair.Key]=$pair.Value
    }
    $proc=New-Object System.Diagnostics.Process
    $proc.StartInfo=$psi
    try{
        if(!$proc.Start()){throw 'PI_RUNNER_START_HOLD'}
        $stdout=$proc.StandardOutput.ReadToEndAsync()
        $stderr=$proc.StandardError.ReadToEndAsync()
        if(!$proc.WaitForExit(600000)){
            $proc.Kill()
            throw 'PI_RUNNER_TIMEOUT_HOLD'
        }
        $raw=$stdout.GetAwaiter().GetResult()
        $errorText=$stderr.GetAwaiter().GetResult()
        $raw | Set-Content -LiteralPath $out -Encoding UTF8
        $errorText | Set-Content -LiteralPath $err -Encoding UTF8
        if($proc.ExitCode -ne 0){throw "PI_RUNNER_BENCHMARK_HOLD:$($proc.ExitCode)"}
    }finally{$proc.Dispose()}
    $r=Get-Content -LiteralPath $out -Raw | ConvertFrom-Json
    if($r.schema -ne 'PI_COORDINATE_BENCHMARK_V1' -or $r.source_sha256 -ne $sha -or $r.physical_pages -ne 141 -or $r.word_count -ne 43571 -or ($r.mapped_words+$r.held_words) -ne $r.word_count -or $r.numeric_admission -ne 0 -or $r.production_admission -ne 'DENIED'){throw 'PI_RUNNER_RECEIPT_CONTRACT_HOLD'}
    if((Get-FileHash -LiteralPath $pdf -Algorithm SHA256).Hash -ne $sha){throw 'PI_RUNNER_SOURCE_DRIFT_HOLD'}
    $summary=[ordered]@{schema='PI_LOCAL_RUNNER_SUMMARY_V1';commit=$ApprovedCommit;source_sha256=$sha;physical_pages=$r.physical_pages;word_count=$r.word_count;mapped_words=$r.mapped_words;held_words=$r.held_words;candidate_money_cells=$r.candidate_money_cells;baseline_count_guard=($r.mapped_words -ge 4837 -and $r.candidate_money_cells -ge 156);semantic_accuracy=$r.semantic_accuracy;numeric_admission=0;production_admission='DENIED';receipt_sha256=(Get-FileHash -LiteralPath $out -Algorithm SHA256).Hash}
    $summary | ConvertTo-Json -Depth 5
    Write-Host "PI_LOCAL_RECEIPT=$out"
    if(!$summary.baseline_count_guard){throw 'PI_RUNNER_BASELINE_COUNT_HOLD'}
    Write-Host 'PI_LOCAL_RUNNER=EXECUTED'
}finally{Pop-Location}
