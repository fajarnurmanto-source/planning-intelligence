#requires -Version 5.1
# Actual Windows transaction fixture. Never accesses owner8820 or original data.
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_APR_INTEGRATED_FIXTURE_CI_ONLY'}
. (Join-Path $PSScriptRoot 'pi-apr-integrated-release-contract.ps1')
$executor=(Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$executorPin=([string](& git -C $executor rev-parse HEAD)).Trim()
# Rehearse the immutable November release payload, not a later product tree.
# Current Document Intelligence source has its own exact 48-file package rehearsal.
$pin='70449645eaf18ed27d2e14f0fd41c280c28be981'
$source=Join-Path $env:RUNNER_TEMP ('pi-integrated-release-'+[guid]::NewGuid().ToString('N'))
& git -C $executor worktree add --detach $source $pin
if($LASTEXITCODE -ne 0){throw 'PI_APR_INTEGRATED_FIXTURE_CHECKOUT_HOLD'}
$manifestPath=Join-Path $source 'docs\acceptance\pi-integrated-release-manifest-20261128.json'
$manifestSha=(Get-FileHash -LiteralPath $manifestPath -Algorithm SHA256).Hash
$contract=Get-PiAprIntegratedRelease -Repo $source -Commit $pin -ExpectedManifestSha $manifestSha
$executorTree=([string](& git -C $executor rev-parse ($executorPin+':laravel'))).Trim()
if($LASTEXITCODE -ne 0){throw 'PI_APR_INTEGRATED_FIXTURE_EXECUTOR_TREE_HOLD'}
if($executorTree -cne $contract.Manifest.candidate_laravel_tree){
 try{
  Get-PiAprIntegratedRelease -Repo $executor -Commit $executorPin -ExpectedManifestSha $manifestSha|Out-Null
  throw 'PI_APR_INTEGRATED_FIXTURE_NEW_TREE_ACCEPTED'
 }catch{if($_.Exception.Message -cne 'PI_APR_INTEGRATED_PRODUCT_TREE_DRIFT_HOLD'){throw}}
 Write-Output 'PI_APR_INTEGRATED_LATER_PRODUCT_TREE_REJECTED=PASS'
}
$fixture=Join-Path $env:RUNNER_TEMP ('pi-integrated-fixture-'+[guid]::NewGuid().ToString('N'))
$root=Join-Path $fixture 'laravel';$launcher=Join-Path $fixture 'launcher'
New-Item -ItemType Directory -Path $root,$launcher -Force|Out-Null
[IO.File]::WriteAllText((Join-Path $launcher 'BUKA-PI-HIDDEN.vbs'),'SYNTHETIC ONLY')
$before=@{}
foreach($row in @($contract.Manifest.files)){
 if($row.operation -cne 'REPLACE'){continue}
 $bytes=Read-PiAprGitBlob $source $row.before_ref ('laravel/'+$row.path)
 $text=[Text.UTF8Encoding]::new($false,$true).GetString($bytes).TrimStart([char]0xFEFF)
 if($row.before_line_endings -ceq 'CRLF'){$text=$text -replace '\r?\n',"`r`n"}
 elseif($row.before_line_endings -ceq 'LF'){$text=$text -replace '\r\n',"`n"}
 elseif($row.before_line_endings -ceq 'MIXED'){
  $parts=($text -replace '\r\n',"`n").Split([char]10)
  for($i=0;$i -lt $parts.Length;$i++){if(@($row.before_crlf_lines) -contains ($i+1)){$parts[$i]+=[char]13}}
  $text=$parts -join "`n"
 }else{throw 'PI_APR_INTEGRATED_FIXTURE_LINE_ENDINGS_HOLD'}
 if($row.before_utf8_bom){$text=([string][char]0xFEFF)+$text}
 $target=Join-Path $root $row.path
 New-Item -ItemType Directory -Path (Split-Path $target -Parent) -Force|Out-Null
 [IO.File]::WriteAllText($target,$text,[Text.UTF8Encoding]::new($false))
 $before[$row.path]=(Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash
 if($before[$row.path] -cne $row.before_sha256){throw ('PI_APR_INTEGRATED_FIXTURE_BEFORE_PIN_HOLD='+$row.path)}
}
$guard=@('artisan','.env','database/database.sqlite','composer.json','composer.lock','config/pi.php','bootstrap/app.php','app/Providers/AppServiceProvider.php','public/overview-r69c.json','public/favicon.ico','public/robots.txt','public/uu12-2011-r70a.pdf')
foreach($rel in $guard){
 $target=Join-Path $root $rel
 New-Item -ItemType Directory -Path (Split-Path $target -Parent) -Force|Out-Null
 [IO.File]::WriteAllText($target,'SYNTHETIC PROTECTED FILE')
 $before[$rel]=(Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash
}
$script=Join-Path $PSScriptRoot 'pi-apr-integrated-cutover.ps1'
$params=@{CandidateRepo=$source;ExpectedCommit=$pin;ReleaseProfile='IntegratedCandidate';ReleaseManifestSha256=$manifestSha;CiFixtureRoot=$fixture}
function Assert-BeforeRestored {
 foreach($rel in $before.Keys){if((Get-FileHash -LiteralPath (Join-Path $root $rel)).Hash -cne $before[$rel]){throw ('PI_APR_INTEGRATED_ROLLBACK_HASH_HOLD='+$rel)}}
 foreach($row in @($contract.Manifest.files|Where-Object {$_.operation -ceq 'ADD'})){if(Test-Path -LiteralPath (Join-Path $root $row.path)){throw 'PI_APR_INTEGRATED_ROLLBACK_ADDITION_HOLD'}}
}
$preview=@(& $script @params)
if($preview -notcontains ('PI_APR_CUTOVER_ALLOWLIST='+$contract.Manifest.file_count) -or $preview -notcontains ('PI_APR_CUTOVER_FILES_TO_CHANGE='+$contract.Manifest.file_count)){throw 'PI_APR_INTEGRATED_FIXTURE_SCOPE_HOLD'}
try{& $script @params -Apply -CiFailAfterWrite 2|Out-Null;throw 'PI_APR_INTEGRATED_FIXTURE_NO_INJECTED_FAILURE'}catch{if($_.Exception.Message -notmatch 'CUTOVER_ABORTED=PI_APR_CUTOVER_CI_INJECTED_ROLLBACK'){throw}}
Assert-BeforeRestored
$replacementFault=@($contract.Add).Count+1
try{& $script @params -Apply -CiFailAfterWrite $replacementFault|Out-Null;throw 'PI_APR_INTEGRATED_FIXTURE_NO_REPLACEMENT_FAILURE'}catch{if($_.Exception.Message -notmatch 'CUTOVER_ABORTED=PI_APR_CUTOVER_CI_INJECTED_ROLLBACK'){throw}}
Assert-BeforeRestored
$applied=@(& $script @params -Apply)
if($applied -notcontains 'PI_APR_CUTOVER_CODE_CUTOVER=APPLIED_VERIFIED'){throw 'PI_APR_INTEGRATED_FIXTURE_APPLY_HOLD'}
foreach($row in @($contract.Manifest.files)){
 if((Get-FileHash (Join-Path $root $row.path)).Hash -cne (Get-FileHash (Join-Path (Join-Path $source 'laravel') $row.path)).Hash){throw 'PI_APR_INTEGRATED_FIXTURE_APPLIED_HASH_HOLD'}
}
foreach($rel in $guard){if((Get-FileHash (Join-Path $root $rel)).Hash -cne $before[$rel]){throw 'PI_APR_INTEGRATED_FIXTURE_PROTECTED_DRIFT_HOLD'}}
if(@(& $script @params -Apply) -notcontains 'PI_APR_CUTOVER_CUTOVER=NO_CHANGE_ALREADY_MATCHED'){throw 'PI_APR_INTEGRATED_FIXTURE_IDEMPOTENCE_HOLD'}
$firstReplace=@($contract.Manifest.files|Where-Object {$_.operation -ceq 'REPLACE'})[0]
[IO.File]::AppendAllText((Join-Path $root $firstReplace.path),'UNKNOWN DRIFT')
try{& $script @params -Apply|Out-Null;throw 'PI_APR_INTEGRATED_FIXTURE_DRIFT_ACCEPTED'}catch{if($_.Exception.Message -notmatch 'UNKNOWN_LOCAL_DRIFT_HOLD'){throw}}
Copy-Item -LiteralPath (Join-Path (Join-Path $source 'laravel') $firstReplace.path) -Destination (Join-Path $root $firstReplace.path) -Force
$firstAdd=@($contract.Manifest.files|Where-Object {$_.operation -ceq 'ADD'})[0]
$addTarget=Join-Path $root $firstAdd.path
$text=[IO.File]::ReadAllText($addTarget,[Text.UTF8Encoding]::new($false,$true))
if($text.Contains("`r`n")){$text=$text.Replace("`r`n","`n")}else{$text=$text.Replace("`n","`r`n")}
[IO.File]::WriteAllText($addTarget,$text,[Text.UTF8Encoding]::new($false))
try{& $script @params -Apply|Out-Null;throw 'PI_APR_INTEGRATED_FIXTURE_ADD_BYTE_COLLISION_ACCEPTED'}catch{if($_.Exception.Message -notmatch 'UNKNOWN_LOCAL_DRIFT_HOLD'){throw}}
Write-Output 'PI_APR_INTEGRATED_ADDITION_BYTE_COLLISION=PASS'
$badParams=$params.Clone();$badParams.ReleaseManifestSha256=('0'*64)
try{& $script @badParams|Out-Null;throw 'PI_APR_INTEGRATED_FIXTURE_BAD_MANIFEST_ACCEPTED'}catch{if($_.Exception.Message -notmatch 'INTEGRATED_MANIFEST_SHA_HOLD'){throw}}
[IO.File]::AppendAllText($manifestPath,' ')
try{& $script @params|Out-Null;throw 'PI_APR_INTEGRATED_FIXTURE_MUTATED_MANIFEST_ACCEPTED'}catch{if($_.Exception.Message -notmatch 'INTEGRATED_MANIFEST_SHA_HOLD'){throw}}
Write-Output ('PI_APR_INTEGRATED_EXACT_SCOPE='+$contract.Manifest.file_count)
Write-Output 'PI_APR_INTEGRATED_ROLLBACK_APPLY_IDEMPOTENCE_DRIFT_MANIFEST=PASS'
Write-Output 'PI_APR_INTEGRATED_ORIGINAL_RUNTIME=NOT_ACCESSED'
