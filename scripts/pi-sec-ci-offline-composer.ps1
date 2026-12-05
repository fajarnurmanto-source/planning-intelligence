#requires -Version 5.1
# Offline Composer synchronization in a disposable staging directory only.
[CmdletBinding()]
param(
 [Parameter(Mandatory=$true)][string]$FixtureRoot,
 [Parameter(Mandatory=$true)][string]$Stage,
 [Parameter(Mandatory=$true)][string]$Php,
 [Parameter(Mandatory=$true)][string]$ComposerPhar,
 [switch]$InjectFailure
)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_SEC_CI_ONLY_HOLD'}
$tmp=[IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')
$fixture=[IO.Path]::GetFullPath($FixtureRoot).TrimEnd('\')
$Stage=[IO.Path]::GetFullPath($Stage).TrimEnd('\')
if(-not $fixture.StartsWith($tmp+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $Stage.StartsWith($fixture+'\staging\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_SEC_SCOPE_HOLD'}
$root=Join-Path $fixture 'laravel'
$work=Join-Path $Stage 'app'
if(Test-Path -LiteralPath $work){throw 'PI_SEC_DIRTY_STAGE_HOLD'}
function Hash($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash}
function Inventory($root){
 $map=@{}
 $q=New-Object 'System.Collections.Generic.Queue[string]'
 $q.Enqueue($root)
 while($q.Count){
  $dir=$q.Dequeue()
  foreach($f in Get-ChildItem -LiteralPath $dir -Force){
   if($f.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
   if($f.PSIsContainer){$q.Enqueue($f.FullName)}
   else{$map[$f.FullName.Substring($root.Length+1).Replace('\','/')]=Hash $f.FullName}
  }
 }
 return ,$map
}
function Equal($a,$b){
 if($a.Count -ne $b.Count){throw 'PI_SEC_INVENTORY_COUNT_HOLD'}
 foreach($k in $a.Keys){if(-not $b.ContainsKey($k) -or $a[$k] -cne $b[$k]){throw "PI_SEC_INVENTORY_DRIFT:$k"}}
}
$names=@('http-foundation','http-kernel','mailer','routing')
$before=Inventory (Join-Path $root 'vendor')
$lockBefore=Hash (Join-Path $root 'composer.lock')
New-Item -ItemType Directory -Path $work|Out-Null
try{
 foreach($name in @('composer.json','vendor','app','database','tests')){
  Copy-Item -LiteralPath (Join-Path $root $name) -Destination (Join-Path $work $name) -Recurse
 }
 # Prove the copy contains installed metadata before invoking Composer.
 Equal $before (Inventory (Join-Path $work 'vendor'))
 $installedPath=Join-Path $work 'vendor\composer\installed.json'
 if(-not (Test-Path -LiteralPath $installedPath -PathType Leaf)){throw 'PI_SEC_BASELINE_METADATA_MISSING'}
 # This fixture contains synthetic source only; never copy owner database or .env.
 Copy-Item -LiteralPath (Join-Path $Stage 'payload\composer.lock') -Destination (Join-Path $work 'composer.lock')
 $cache=Join-Path $Stage 'cache'
 $composerHome=Join-Path $Stage 'composer-home'
 New-Item -ItemType Directory -Path $cache,$composerHome|Out-Null
 $lock=Get-Content -LiteralPath (Join-Path $work 'composer.lock') -Raw|ConvertFrom-Json
 foreach($n in $names){
  $p=@($lock.packages|Where-Object {$_.name -ceq ('symfony/'+$n)})[0]
  $sha=[Security.Cryptography.SHA1]::Create()
  try{$key=[BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($p.dist.url))).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
  $d=Join-Path $cache ('files\symfony\'+$n)
  New-Item -ItemType Directory -Path $d -Force|Out-Null
  Copy-Item -LiteralPath (Join-Path $Stage ('payload\'+$n+'.zip')) -Destination (Join-Path $d ($key+'.zip'))
 }
 $saved=@{}
 $vars=@{COMPOSER_HOME=$composerHome;COMPOSER_CACHE_DIR=$cache;COMPOSER_DISABLE_NETWORK='1';COMPOSER_NO_INTERACTION='1';COMPOSER=$null;COMPOSER_VENDOR_DIR=(Join-Path $work 'vendor');COMPOSER_AUTH=$null}
 Push-Location -LiteralPath $work
 try{
  foreach($k in $vars.Keys){$saved[$k]=[Environment]::GetEnvironmentVariable($k,'Process');[Environment]::SetEnvironmentVariable($k,$vars[$k],'Process')}
  # Explicit working directory and vendor path defeat inherited runner Composer configuration.
  $plan=@(& $Php $ComposerPhar --working-dir=$work --no-plugins --no-scripts install --prefer-dist --no-interaction --dry-run 2>&1)
  $rc=$LASTEXITCODE
  $plan|ForEach-Object {Write-Host $_}
  if($rc -ne 0 -or ($plan -join "`n") -notmatch '0 installs, 4 updates, 0 removals'){throw 'PI_SEC_OFFLINE_PLAN_SCOPE_HOLD'}
  & $Php $ComposerPhar --working-dir=$work --no-plugins --no-scripts install --prefer-dist --no-interaction --no-progress --no-autoloader
  if($LASTEXITCODE -ne 0){throw 'PI_SEC_OFFLINE_INSTALL_HOLD'}
  & $Php $ComposerPhar --working-dir=$work --no-plugins --no-scripts dump-autoload --optimize
  if($LASTEXITCODE -ne 0){throw 'PI_SEC_AUTOLOAD_HOLD'}
 }finally{
  foreach($k in $saved.Keys){[Environment]::SetEnvironmentVariable($k,$saved[$k],'Process')}
  Pop-Location
 }
 foreach($n in $names){Equal (Inventory (Join-Path $Stage ('packages\'+$n))) (Inventory (Join-Path $work ('vendor\symfony\'+$n)))}
 $after=Inventory (Join-Path $work 'vendor')
 $outsideBefore=@{};$outsideAfter=@{}
 foreach($pair in @(@($before,$outsideBefore),@($after,$outsideAfter))){
  foreach($k in $pair[0].Keys){
   if($k -match '^composer/' -or $k -eq 'autoload.php' -or $k -match '^symfony/(http-foundation|http-kernel|mailer|routing)/'){continue}
   $pair[1][$k]=$pair[0][$k]
  }
 }
 Equal $outsideBefore $outsideAfter
 $installed=Get-Content -LiteralPath (Join-Path $work 'vendor\composer\installed.json') -Raw|ConvertFrom-Json
 foreach($n in $names){
  $p=@($installed.packages|Where-Object {$_.name -ceq ('symfony/'+$n)})
  if($p.Count -ne 1 -or $p[0].version -cne 'v8.1.12'){throw 'PI_SEC_INSTALLED_METADATA_HOLD'}
 }
 if($InjectFailure){throw 'PI_SEC_INJECTED_FAILURE'}
 Write-Output 'PI_SEC_OFFLINE_COMPOSER=PASS'
 Write-Output 'PI_SEC_OTHER_VENDOR_FILES=UNCHANGED'
 Write-Output "PI_SEC_STAGED_APP=$work"
}finally{
 Equal $before (Inventory (Join-Path $root 'vendor'))
 if((Hash (Join-Path $root 'composer.lock')) -cne $lockBefore){throw 'PI_SEC_BASELINE_LOCK_CHANGED'}
 Write-Output 'PI_SEC_FIXTURE_BASELINE_UNCHANGED=PASS'
}
