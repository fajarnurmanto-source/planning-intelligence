#requires -Version 5.1
<#
CI-only fixture. Synthetic original accepted W3C files, no 8820, credentials, or
real user files. Exercises preflight, injected rollback, apply and drift HOLD.
#>
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){
 throw 'PI_APR_CUTOVER_CI_FIXTURE_ONLY'
}
$executorRepo=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$repo=Join-Path $env:RUNNER_TEMP ('pi-apr-release-'+[guid]::NewGuid().ToString('N'))
$release='49d07c955add998d40693f5d4139a3fe0268def1'
& git -C $executorRepo worktree add --detach $repo $release
if($LASTEXITCODE -ne 0){throw 'PI_APR_CUTOVER_CI_RELEASE_CHECKOUT_HOLD'}
$git=(Get-Command git.exe -ErrorAction Stop).Source
$head=([string](& $git -C $repo rev-parse HEAD)).Trim().ToLowerInvariant()
if($LASTEXITCODE -ne 0){throw 'PI_APR_CUTOVER_CI_SOURCE_COMMIT_UNKNOWN'}
$baseline='a71bac9836654ecc9f313b19f7142ea7bc0aa0c8'
$fixture=Join-Path $env:RUNNER_TEMP ('pi-apr-fixture-'+[guid]::NewGuid().ToString('N'))
$root=Join-Path $fixture 'laravel'
$launcher=Join-Path $fixture 'launcher'
New-Item -ItemType Directory -Path $root,$launcher -Force | Out-Null
[IO.File]::WriteAllText((Join-Path $launcher 'BUKA-PI-HIDDEN.vbs'),'CI synthetic launcher, not executable')
function Save-Baseline([string]$relative){
 $target=Join-Path $root $relative
 New-Item -ItemType Directory -Path (Split-Path $target -Parent) -Force|Out-Null
 $gitPath='laravel/'+$relative.Replace([char]92,[char]47)
 $psi=New-Object Diagnostics.ProcessStartInfo
 $psi.FileName=$git
 $psi.Arguments='-C "'+$repo+'" show "'+$baseline+':'+$gitPath+'"'
 $psi.UseShellExecute=$false
 $psi.RedirectStandardOutput=$true
 $psi.CreateNoWindow=$true
 $p=[Diagnostics.Process]::Start($psi)
 if($null -eq $p){throw 'PI_APR_CUTOVER_CI_GIT_BASELINE_PROCESS_FAILED'}
 $memory=New-Object IO.MemoryStream
 try {
  $p.StandardOutput.BaseStream.CopyTo($memory)
  $p.WaitForExit()
  if($p.ExitCode -ne 0 -or $memory.Length -eq 0){throw 'PI_APR_CUTOVER_CI_BASELINE_BLOB_FAILED'}
  [IO.File]::WriteAllBytes($target,$memory.ToArray())
 }finally{$memory.Dispose();$p.Dispose()}
}
$replace=@(
 'app\Services\Pi\Development\CloudSemanticCandidateProvider.php',
 'app\Services\Pi\Development\R89SemanticRegulatoryAnalysis.php',
 'app\Services\Pi\Regulatory\NormativeVersionTimeline.php',
 'app\Services\Pi\Regulatory\R82NationalEvidencePipeline.php',
 'app\Services\Pi\Regulatory\R82ProvisionTextScanner.php',
 'app\Services\Pi\Regulatory\RegulatoryGenealogyGraph.php',
 'app\Services\Pi\Regulatory\RegulatoryTaxonomyRegistry.php',
 'public\development-case-r85.html',
 'public\index.html',
 'public\institution-home.css',
 'public\institution-home.js',
 'public\native-annex-r106.js',
 'public\official-sources-r100.js',
 'public\pi-auth-shell.js',
 'public\pi-ia-r69e.css',
 'public\regulatory-planning-r88.js',
 'routes\console.php',
 'routes\web.php'
)
$add=@(
 'app\Http\Controllers\Api\HybridPrimaryLegalController.php',
 'app\Jobs\AcquirePinnedRegulation.php',
 'app\Services\Pi\Development\AdaptivePlanningTableEvidence.php',
 'app\Services\Pi\Development\DocumentLayoutReconstructor.php',
 'app\Services\Pi\Development\DocumentStructureProfile.php',
 'app\Services\Pi\Development\FiscalContextDiagnostics.php',
 'app\Services\Pi\Development\FiscalOrganizationContext.php',
 'app\Services\Pi\Development\FiscalRecordReconstruction.php',
 'app\Services\Pi\Development\FullDocumentInventory.php',
 'app\Services\Pi\Development\MultilineFiscalTableReconstructor.php',
 'app\Services\Pi\Development\PlanningFiscalEvidenceCrosswalk.php',
 'app\Services\Pi\Development\PlanningHeaderColumnEvidence.php',
 'app\Services\Pi\Development\PlanningNomenclatureEvidence.php',
 'app\Services\Pi\Development\PlanningPageProfile.php',
 'app\Services\Pi\Development\PlanningSemanticCandidates.php',
 'app\Services\Pi\Development\RegulatoryAnnexBenchmarkProfile.php',
 'app\Services\Pi\Development\SemanticProviderRecovery.php',
 'app\Services\Pi\Regulatory\HriaDelegationBenchmark.php',
 'app\Services\Pi\Regulatory\HriaNegativeControls.php',
 'app\Services\Pi\Regulatory\HybridPrimaryLegalAnalysis.php',
 'app\Services\Pi\Regulatory\HybridPrimaryLegalReasoner.php',
 'app\Services\Pi\Regulatory\RegulatoryAcquisitionRetryPolicy.php',
 'app\Services\Pi\Regulatory\RegulatoryAlternativeSourceDiscovery.php',
 'app\Services\Pi\Regulatory\RegulatoryFreshnessAssessment.php',
 'app\Services\Pi\Regulatory\RegulatoryFreshnessObserver.php',
 'app\Services\Pi\Regulatory\RegulatoryManifestationIntake.php',
 'app\Services\Pi\Regulatory\ResilientRegulatoryAcquisition.php',
 'config\pi_rai.php',
 'resources\pi\hria-delegation-reference.json',
 'resources\pi\rai-source-registry.json',
 'resources\pi\rdi02-planning-sources.json',
 'resources\pi\rf03-rkpd-series-metadata.json',
 'resources\pi\rf03-rkpd-series-source-queue.json',
 'resources\pi\rf04-annex-benchmark-queue.json',
 'resources\pi\rf04-primary-acquisition.json',
 'resources\pi\rf04-scoped-relation-metadata.json',
 'app\Services\Pi\Development\PrimaryPdfCandidateIntake.php',
 'resources\pi\official-bpk-pdf-mirrors-r103.json'
)
$guard=@(
 'artisan',
 '.env',
 'database\database.sqlite',
 'composer.json',
 'composer.lock',
 'config\pi.php',
 'bootstrap\app.php',
 'app\Providers\AppServiceProvider.php',
 'public\login.html',
 'public\login.js',
 'public\overview-r69c.json',
 'public\favicon.ico',
 'public\robots.txt',
 'public\uu12-2011-r70a.pdf'
)
foreach($rel in $replace){Save-Baseline $rel}
foreach($rel in $guard){
 $dest=Join-Path $root $rel
 New-Item -ItemType Directory -Path (Split-Path $dest -Parent) -Force|Out-Null
 if($rel -in @('.env','database\database.sqlite','public\overview-r69c.json','public\favicon.ico','public\robots.txt','public\uu12-2011-r70a.pdf')){
  [IO.File]::WriteAllText($dest,'SYNTHETIC CI ONLY / NO REAL USER DATA')
 }else{
  Copy-Item -LiteralPath (Join-Path (Join-Path $repo 'laravel') $rel) -Destination $dest -ErrorAction Stop
 }
}
$before=@{}
foreach($rel in @($replace)+@($guard)){
 $before[$rel]=(Get-FileHash -LiteralPath (Join-Path $root $rel) -Algorithm SHA256).Hash
}
$script=Join-Path $PSScriptRoot 'pi-apr-integrated-cutover.ps1'
foreach($checked in @($script,(Join-Path $PSScriptRoot 'pi-apr-tinker-contract.ps1'))){
 $tokens=$null;$errors=$null
 [Management.Automation.Language.Parser]::ParseFile($checked,[ref]$tokens,[ref]$errors)|Out-Null
 if($errors.Count -ne 0){$errors|Format-List;throw 'PI_APR_CUTOVER_CI_PS51_SYNTAX_FAIL'}
}
$code=[IO.File]::ReadAllText($script)
foreach($marker in @('PI_APR_CUTOVER_PREWRITE_TINKER=PASS','PI_APR_CUTOVER_POSTWRITE_TINKER=PASS','PI_APR_CUTOVER_AUTO_ROLLBACK=RESTORED_OLD_CODE_VERIFIED','PI_APR_CUTOVER_READ_ONLY_PREFLIGHT=PASS')){
 if([regex]::Matches($code,[regex]::Escape($marker)).Count -ne 1){throw ('PI_APR_CUTOVER_CI_STRUCTURE_HOLD='+$marker)}
}
if([regex]::Matches($code,'Invoke-PiAprTinkerProbe -Php').Count -ne 2){throw 'PI_APR_CUTOVER_CI_PROBE_COUNT_HOLD'}
Write-Host 'PI_APR_CUTOVER_WINDOWS_POWERSHELL51_SYNTAX=PASS'
$argsFixed=@{CandidateRepo=$repo;ExpectedCommit=$head;CiFixtureRoot=$fixture}
$pre=@(& $script @argsFixed)
if($pre -notcontains 'PI_APR_CUTOVER_READ_ONLY_PREFLIGHT=PASS' -or
   $pre -notcontains 'PI_APR_CUTOVER_ALLOWLIST=56' -or
   $pre -notcontains 'PI_APR_CUTOVER_FILES_TO_CHANGE=56'){
 throw ('PI_APR_CUTOVER_CI_PREFLIGHT_FAILED '+($pre -join ';'))
}
Write-Host 'PI_APR_CUTOVER_WINDOWS_EXACT_56_READ_ONLY_PREFLIGHT=PASS'
$failed=''
try {
 & $script @argsFixed -Apply -CiFailAfterSecondWrite|Out-Null
}catch {$failed=[string]$_.Exception.Message}
if($failed -notmatch 'PI_APR_CUTOVER_CUTOVER_ABORTED=PI_APR_CUTOVER_CI_INJECTED_ROLLBACK'){
 throw ('PI_APR_CUTOVER_CI_INJECTED_ROLLBACK_FAILED='+$failed)
}
foreach($rel in @($replace)+@($guard)){
 $sha=(Get-FileHash -LiteralPath (Join-Path $root $rel) -Algorithm SHA256).Hash
 if($sha -cne $before[$rel]){throw ('PI_APR_CUTOVER_CI_ROLLBACK_DID_NOT_RESTORE='+$rel)}
}
foreach($rel in $add){
 if(Test-Path -LiteralPath (Join-Path $root $rel)){
  throw ('PI_APR_CUTOVER_CI_ROLLBACK_LEFT_NEW_FILE='+$rel)
 }
}
Write-Host 'PI_APR_CUTOVER_WINDOWS_FAULT_INJECTION_ROLLBACK=PASS'
# Inject failure after all additions and one replacement, and verify restoration.
$failed=''
try{& $script @argsFixed -Apply -CiFailAfterWrite 39|Out-Null}catch{$failed=[string]$_.Exception.Message}
if($failed -notmatch 'PI_APR_CUTOVER_CUTOVER_ABORTED=PI_APR_CUTOVER_CI_INJECTED_ROLLBACK'){throw ('PI_APR_CUTOVER_MIXED_ROLLBACK_HOLD='+$failed)}
foreach($rel in @($replace)+@($guard)){if((Get-FileHash -LiteralPath (Join-Path $root $rel)).Hash -cne $before[$rel]){throw ('PI_APR_CUTOVER_MIXED_ROLLBACK_HASH_HOLD='+$rel)}}
foreach($rel in $add){if(Test-Path -LiteralPath (Join-Path $root $rel)){throw ('PI_APR_CUTOVER_MIXED_ROLLBACK_ADD_HOLD='+$rel)}}
Write-Host 'PI_APR_CUTOVER_WINDOWS_MIXED_ROLLBACK=PASS'
$applied=@(& $script @argsFixed -Apply)
if($applied -notcontains 'PI_APR_CUTOVER_CODE_CUTOVER=APPLIED_VERIFIED' -or
   $applied -notcontains 'PI_APR_CUTOVER_SQLITE_ENV_APPKEY_LAUNCHER=UNCHANGED'){
 throw ('PI_APR_CUTOVER_CI_APPLY_FAILED '+($applied -join ';'))
}
foreach($rel in @($replace)+@($add)){
 $source=Join-Path (Join-Path $repo 'laravel') $rel
 $dest=Join-Path $root $rel
 if((Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash -cne
    (Get-FileHash -LiteralPath $dest -Algorithm SHA256).Hash){
  throw ('PI_APR_CUTOVER_CI_FINAL_SOURCE_SHA_DIFFERENT='+$rel)
 }
}
foreach($rel in $guard){
 if((Get-FileHash -LiteralPath (Join-Path $root $rel) -Algorithm SHA256).Hash -cne $before[$rel]){
  throw ('PI_APR_CUTOVER_CI_APPLY_CHANGED_PROTECTED='+$rel)
 }
}
$again=@(& $script @argsFixed -Apply)
if($again -notcontains 'PI_APR_CUTOVER_CUTOVER=NO_CHANGE_ALREADY_MATCHED'){
 throw 'PI_APR_CUTOVER_CI_SECOND_APPLY_NOT_IDEMPOTENT'
}
Write-Host 'PI_APR_CUTOVER_WINDOWS_APPLY_SOURCE_SHA_AND_IDEMPOTENCE=PASS'
$target=Join-Path $root 'public\development-case-r85.html'
[IO.File]::AppendAllText($target,([string][char]10)+'UNKNOWN CI LOCAL DRIFT')
$driftSha=(Get-FileHash $target -Algorithm SHA256).Hash
$reason=''
try{& $script @argsFixed -Apply|Out-Null}catch{$reason=[string]$_.Exception.Message}
if($reason -notmatch 'PI_APR_CUTOVER_UNKNOWN_LOCAL_DRIFT_HOLD' -or
   (Get-FileHash $target -Algorithm SHA256).Hash -cne $driftSha){
 throw 'PI_APR_CUTOVER_CI_UNREVIEWED_DRIFT_NOT_REJECTED'
}
Write-Host 'PI_APR_CUTOVER_WINDOWS_UNKNOWN_LOCAL_DRIFT=HOLD_NO_OVERWRITE'

# Real Tinker invocation uses the same validator and exact release checkout.
. (Join-Path $PSScriptRoot 'pi-apr-tinker-contract.ps1')
$good='PI_R108_W3C_TINKER_CASE_SIX_RELATIONS_GATES=PASS'
if(@(Assert-PiAprTinkerResult -ExitCode 0 -Lines @($good)) -notcontains 'PI_APR_CUTOVER_TINKER_CASE_SIX_RELATIONS_GATES=PASS'){throw 'PI_APR_TINKER_SHARED_CONTRACT_HOLD'}
foreach($case in @(
 @{Code=0;Lines=@('PI_APR_CUTOVER_TINKER_CASE_SIX_RELATIONS_GATES=PASS')},
 @{Code=1;Lines=@($good)},
 @{Code=0;Lines=@($good,$good)},
 @{Code=0;Lines=@('PI_R108_W3C_TINKER_HOLD_EDGE_E06')},
 @{Code=0;Lines=@($good,'PI_R108_W3C_TINKER_HOLD_EDGE_E06')}
)){
 $rejected=$false
 try{Assert-PiAprTinkerResult -ExitCode $case.Code -Lines $case.Lines|Out-Null}catch{$rejected=$true}
 if(-not $rejected){throw 'PI_APR_TINKER_NEGATIVE_CONTRACT_ACCEPTED'}
}
Write-Host 'PI_APR_TINKER_SHARED_CONTRACT_NEGATIVE_CONTROLS=PASS'
# Disposable CI dependencies only; no original machine, no real credentials.
$env:APP_ENV='testing'
$env:PI_R89_CLOUD_ENABLED='false'
$env:PI_REGULATORY_AUTO_ANCESTRY_ENABLED='false'
$env:CACHE_STORE='array'
$env:SESSION_DRIVER='array'
$env:DB_CONNECTION='sqlite'
$env:DB_DATABASE=':memory:'
$env:QUEUE_CONNECTION='sync'
$env:APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
$php=(Get-Command php.exe -ErrorAction Stop).Source
$platformProbe=Join-Path $PSScriptRoot 'pi-apr-platform-readonly.php'
& $php -l $platformProbe
if($LASTEXITCODE -ne 0){throw 'PI_APR_PLATFORM_PHP_SYNTAX_HOLD'}
Assert-PiAprPlatform -Php $php -Lock (Join-Path $repo 'laravel\composer.lock') -Mode ci
# Missing extension negative control, with a synthetic lock only.
$fakeLock=Join-Path $fixture 'apr-platform-negative.json'
[IO.File]::WriteAllText($fakeLock,'{"packages":[],"packages-dev":[],"platform":{"ext-pi_apr_missing_fixture":"*"}}')
$negative=@(& $php $platformProbe $fakeLock ci)
if($LASTEXITCODE -ne 1 -or $negative -cnotcontains 'PI_APR_PLATFORM_MISSING_EXTENSION=pi_apr_missing_fixture' -or $negative -cnotcontains 'PI_APR_PLATFORM_EXTENSION_PRESENCE=HOLD'){throw 'PI_APR_PLATFORM_MISSING_EXTENSION_NEGATIVE_HOLD'}
Write-Host 'PI_APR_PLATFORM_MISSING_EXTENSION_NEGATIVE=PASS'
. (Join-Path $PSScriptRoot 'pi-apr-laravel-prerequisites.ps1')
& (Join-Path $PSScriptRoot 'pi-apr-prerequisites-negative-controls.ps1') -FixtureRoot $fixture
$lockBefore=(Get-FileHash -LiteralPath (Join-Path $repo 'laravel\composer.lock')).Hash
$runtimeReceipt=Invoke-PiAprLaravelPrerequisites -AppRoot (Join-Path $repo 'laravel') -IsolatedRoot $env:RUNNER_TEMP -Repair
Assert-PiAprLaravelReceipt $runtimeReceipt
$runtimeReceipt|ConvertTo-Json -Depth 5|Set-Content -LiteralPath (Join-Path $fixture 'laravel-prerequisites.json')
Write-Host 'PI_APR_LARAVEL_RUNTIME_DIRECTORIES=PASS'
$workDir='--working-dir='+(Join-Path $repo 'laravel')
$oldPreference=$ErrorActionPreference
try{
 $ErrorActionPreference='Continue'
 & composer install $workDir --prefer-dist --no-interaction --no-progress
 $composerExit=$LASTEXITCODE
}finally{$ErrorActionPreference=$oldPreference}
if($composerExit -ne 0){throw 'PI_APR_TINKER_CI_DEPENDENCIES_HOLD'}
# Verify actual installed versions and extensions through Composer, no ignores.
$oldPreference=$ErrorActionPreference
try{
 $ErrorActionPreference='Continue'
 & composer check-platform-reqs $workDir
 $platformExit=$LASTEXITCODE
}finally{$ErrorActionPreference=$oldPreference}
if($platformExit -ne 0){throw 'PI_APR_TINKER_COMPOSER_PLATFORM_HOLD'}
Write-Host 'PI_APR_TINKER_COMPOSER_PLATFORM=PASS'
if((Get-FileHash -LiteralPath (Join-Path $repo 'laravel\composer.lock')).Hash -cne $lockBefore){throw 'PI_APR_COMPOSER_LOCK_CHANGED_HOLD'}
Push-Location -LiteralPath (Join-Path $repo 'laravel')
try{
 & $php artisan package:discover --ansi
 if($LASTEXITCODE -ne 0){throw 'PI_APR_PACKAGE_DISCOVERY_HOLD'}
 & $php artisan --version
 if($LASTEXITCODE -ne 0){throw 'PI_APR_AUTOLOAD_HOLD'}
}finally{Pop-Location}
Write-Host 'PI_APR_LOCKED_INSTALL_DISCOVERY_AUTOLOAD=PASS'
$result=@(Invoke-PiAprTinkerProbe -Php $php -AppRoot (Join-Path $repo 'laravel') -Probe (Join-Path $repo 'scripts\pi-r108-wave3c-tinker-readonly.php'))
if($result -notcontains 'PI_APR_CUTOVER_TINKER_CASE_SIX_RELATIONS_GATES=PASS'){throw 'PI_APR_TINKER_REAL_WINDOWS_HOLD'}
Write-Host 'PI_APR_TINKER_REAL_WINDOWS_RELEASE_CONTRACT=PASS'


# Regression for observed owner failure: sibling Laravel absolute cache paths
# inherited from the shell. Use exact real Tinker and restore process overrides.
$cacheNames=@('APP_CONFIG_CACHE','APP_EVENTS_CACHE','APP_PACKAGES_CACHE','APP_ROUTES_CACHE','APP_SERVICES_CACHE','APP_BASE_PATH','LARAVEL_STORAGE_PATH')
$oldCache=@{}
$foreign=Join-Path $fixture 'Sibling Application\runtime\laravel\bootstrap-cache'
try{
 foreach($name in $cacheNames){
  $oldCache[$name]=[Environment]::GetEnvironmentVariable($name,'Process')
  [Environment]::SetEnvironmentVariable($name,(Join-Path $foreign ($name+'.php')),'Process')
 }
 $recovered=@(Invoke-PiAprTinkerProbe -Php $php -AppRoot (Join-Path $repo 'laravel') -Probe (Join-Path $repo 'scripts\pi-r108-wave3c-tinker-readonly.php'))
 if($recovered -notcontains 'PI_APR_CUTOVER_TINKER_CASE_SIX_RELATIONS_GATES=PASS' -or $recovered -notcontains 'PI_APR_TINKER_PROCESS_OVERRIDES_ISOLATED=7'){throw 'PI_APR_TINKER_FOREIGN_CACHE_RECOVERY_HOLD'}
 foreach($name in $cacheNames){
  if([Environment]::GetEnvironmentVariable($name,'Process') -cne (Join-Path $foreign ($name+'.php'))){throw 'PI_APR_TINKER_ENV_RESTORE_HOLD'}
 }
 if(Test-Path -LiteralPath $foreign){throw 'PI_APR_TINKER_FOREIGN_DIRECTORY_CREATED_HOLD'}
 $badProbe=Join-Path $fixture 'pi-tinker-negative-domain.php'
 [IO.File]::WriteAllText($badProbe,'<?php throw new \RuntimeException("PI_R108_W3C_TINKER_HOLD_CASE");')
 $reason=''
 try{Invoke-PiAprTinkerProbe -Php $php -AppRoot (Join-Path $repo 'laravel') -Probe $badProbe|Out-Null}catch{$reason=$_.Exception.Message}
 if($reason -cne 'PI_APR_TINKER_DOMAIN_HOLD=PI_R108_W3C_TINKER_HOLD_CASE'){throw 'PI_APR_TINKER_DOMAIN_NEGATIVE_AFTER_ISOLATION_HOLD'}
 foreach($name in $cacheNames){
  if([Environment]::GetEnvironmentVariable($name,'Process') -cne (Join-Path $foreign ($name+'.php'))){throw 'PI_APR_TINKER_ENV_RESTORE_AFTER_FAILURE_HOLD'}
 }
 $reason=''
 try{Assert-PiAprTinkerResult -ExitCode 1 -Lines @('In PackageManifest.php line 179:','The synthetic directory must be present and writable.')|Out-Null}catch{$reason=$_.Exception.Message}
 if($reason -cne 'PI_APR_TINKER_PACKAGE_CACHE_DIRECTORY_HOLD'){throw 'PI_APR_TINKER_CLASSIFICATION_HOLD'}
 Write-Host 'PI_APR_TINKER_FOREIGN_CACHE_ISOLATION_RESTORE_NEGATIVES=PASS'
}finally{
 foreach($name in $oldCache.Keys){[Environment]::SetEnvironmentVariable($name,$oldCache[$name],'Process')}
}

# A deliberately rejected native Tinker invocation may leave LASTEXITCODE=1
# even after its exception is correctly handled. Requalify the real positive
# path after restoring the baseline environment; do not mask a failed test.
foreach($name in $cacheNames){
 if([Environment]::GetEnvironmentVariable($name,'Process') -cne $oldCache[$name]){throw 'PI_APR_TINKER_FIXTURE_BASELINE_ENV_RESTORE_HOLD'}
}
$finalResult=@(Invoke-PiAprTinkerProbe -Php $php -AppRoot (Join-Path $repo 'laravel') -Probe (Join-Path $repo 'scripts\pi-r108-wave3c-tinker-readonly.php'))
if($finalResult -notcontains 'PI_APR_CUTOVER_TINKER_CASE_SIX_RELATIONS_GATES=PASS' -or $LASTEXITCODE -ne 0){throw 'PI_APR_TINKER_FINAL_POSITIVE_REQUALIFICATION_HOLD'}
Write-Host 'PI_APR_TINKER_FINAL_POSITIVE_AFTER_NEGATIVES=PASS'
