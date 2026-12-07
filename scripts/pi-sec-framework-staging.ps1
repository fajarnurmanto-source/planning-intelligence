#requires -Version 5.1
# Laravel framework-only offline staging, adapted from pi-sec-offline-staging.ps1.
# Never performs cutover or writes the owner database, launcher or application.
[CmdletBinding()]
param(
 [string]$FixtureRoot='',
 [Parameter(Mandatory=$true)][string]$Stage,
 [Parameter(Mandatory=$true)][string]$Php,
 [Parameter(Mandatory=$true)][string]$ComposerPhar,
 [Parameter(Mandatory=$true)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ArchiveSha256,
 [switch]$InjectFailure,
 [switch]$OwnerStage
)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
$Stage=[IO.Path]::GetFullPath($Stage).TrimEnd('\')
if($OwnerStage){
 if($FixtureRoot -or $InjectFailure){throw 'PI_SEC_OWNER_MODE_SCOPE_HOLD'}
 $root='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
 $prefix='D:\Research\PlanningIntelligence\PI_SECURITY_STAGING\'
 if(-not $Stage.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase) -or $Stage.Substring($prefix.Length) -cnotmatch '^[a-f0-9]{32}$'){throw 'PI_SEC_OWNER_STAGE_SCOPE_HOLD'}
 if($Php -ine 'C:\Users\fajar\.config\herd-lite\bin\php.exe'){throw 'PI_SEC_OWNER_PHP_HOLD'}
}else{
 if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_SEC_CI_ONLY_HOLD'}
 $tmp=[IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')
 $fixture=[IO.Path]::GetFullPath($FixtureRoot).TrimEnd('\')
 if(-not $fixture.StartsWith($tmp+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $Stage.StartsWith($fixture+'\staging\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_SEC_SCOPE_HOLD'}
 $root=Join-Path $fixture 'laravel'
}
foreach($start in @($root,$Stage)){
 $p=$start
 while($p){
  $item=Get-Item -LiteralPath $p -Force
  if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_PARENT_REPARSE_HOLD'}
  $parent=Split-Path $p -Parent
  if($parent -eq $p){break};$p=$parent
 }
}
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
$names=@('framework')
$baselineLock='15caf2d606c8caf0f88c1711582976be1fbeb2b0cc8e748ea5b40947741bc393'
$baselineJson='9dba87bd9eeb6d65d9a983bcc0b4f3f02401f0edf3e26470a710024bfa227e98'
$expectedHashes=@{
 'composer.json'='9dba87bd9eeb6d65d9a983bcc0b4f3f02401f0edf3e26470a710024bfa227e98'
 'composer.lock'='0981e00b8a93fa491cb05df77afb915da78ef94bff77da94d03c341e8153bbd4'
 'framework.zip'=$ArchiveSha256
}
if((Hash (Join-Path $root 'composer.lock')) -ine $baselineLock -or (Hash (Join-Path $root 'composer.json')) -ine $baselineJson){throw 'PI_SEC_FRAMEWORK_BASELINE_HOLD'}
foreach($n in $expectedHashes.Keys){
 $p=Join-Path $Stage ('payload\'+$n)
 if((Get-Item -LiteralPath $p -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_PAYLOAD_REPARSE_HOLD'}
 if((Hash $p) -ine $expectedHashes[$n]){throw 'PI_SEC_STAGED_PAYLOAD_DRIFT'}
}
foreach($p in @((Join-Path $Stage 'payload'),$Php,$ComposerPhar)){
 if((Get-Item -LiteralPath $p -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_PAYLOAD_REPARSE_HOLD'}
}
$beforeLock=Get-Content -LiteralPath (Join-Path $root 'composer.lock') -Raw|ConvertFrom-Json
$beforeInstalled=Get-Content -LiteralPath (Join-Path $root 'vendor\composer\installed.json') -Raw|ConvertFrom-Json
$beforePackages=@($beforeLock.packages)+@($beforeLock.'packages-dev')
if($beforePackages.Count -ne 122 -or @($beforeInstalled.packages).Count -ne 122){throw 'PI_SEC_BASELINE_PACKAGE_COUNT_HOLD'}
foreach($p in $beforePackages){
 $match=@($beforeInstalled.packages|Where-Object {$_.name -ceq $p.name})
 if($match.Count -ne 1 -or $match[0].version -cne $p.version -or $match[0].source.reference -cne $p.source.reference){throw 'PI_SEC_BASELINE_INSTALLED_REFERENCE_HOLD'}
}
# Compare the expected archive entries directly to staged vendor bytes; no second extraction.
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zip=[IO.Compression.ZipFile]::OpenRead((Join-Path $Stage 'payload\framework.zip'))
$expectedFiles=@{};$roots=@{};$total=[long]0;$digest=[Security.Cryptography.SHA256]::Create()
try{
 foreach($e in $zip.Entries){
  if($e.FullName.EndsWith('/')){continue}
  if($e.FullName -match '(^/|\\|:|(^|/)\.\.?(/|$))'){throw 'PI_SEC_ZIP_PATH_HOLD'}
  $parts=$e.FullName.Split('/');if($parts.Count -lt 2){throw 'PI_SEC_ZIP_ROOT_HOLD'};$roots[$parts[0]]=1
  $name=($parts[1..($parts.Count-1)] -join '/')
  if($expectedFiles.ContainsKey($name) -or $name -match '(^|/)(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|/|$)|[<>|?*"]'){throw 'PI_SEC_ZIP_NAME_HOLD'}
  $total+=$e.Length;if($total -gt 150000000 -or $expectedFiles.Count -ge 20000){throw 'PI_SEC_ZIP_BOUND_HOLD'}
  $stream=$e.Open();try{$expectedFiles[$name]=[BitConverter]::ToString($digest.ComputeHash($stream)).Replace('-','')}finally{$stream.Dispose()}
 }
 if($roots.Count -ne 1 -or $expectedFiles.Count -lt 1){throw 'PI_SEC_ZIP_ROOT_HOLD'}
}finally{$digest.Dispose();$zip.Dispose()}
$before=Inventory (Join-Path $root 'vendor')
$lockBefore=Hash (Join-Path $root 'composer.lock')
New-Item -ItemType Directory -Path $work|Out-Null
try{
 # Copy only PHP source directories required by root classmap; no owner database or .env.
 $copy=@('composer.json','vendor','app')
 if(-not $OwnerStage){$copy+=@('database','tests')}
 foreach($name in $copy){
  if($name -ne 'composer.json'){$null=Inventory (Join-Path $root $name)}
  Copy-Item -LiteralPath (Join-Path $root $name) -Destination (Join-Path $work $name) -Recurse
 }
 if($OwnerStage){
  foreach($rel in @('database\factories','database\seeders','tests')){
   $source=Join-Path $root $rel
   if(Test-Path -LiteralPath $source -PathType Container){
    $null=Inventory $source
    $dest=Join-Path $work $rel
    New-Item -ItemType Directory -Path (Split-Path $dest -Parent) -Force|Out-Null
    Copy-Item -LiteralPath $source -Destination $dest -Recurse
   }
  }
 }
 # Prove the copy contains installed metadata before invoking Composer.
 Equal $before (Inventory (Join-Path $work 'vendor'))
 $installedPath=Join-Path $work 'vendor\composer\installed.json'
 if(-not (Test-Path -LiteralPath $installedPath -PathType Leaf)){throw 'PI_SEC_BASELINE_METADATA_MISSING'}
 # This fixture contains synthetic source only; never copy owner database or .env.
 Copy-Item -LiteralPath (Join-Path $Stage 'payload\composer.lock') -Destination (Join-Path $work 'composer.lock')
 Copy-Item -LiteralPath (Join-Path $Stage 'payload\composer.json') -Destination (Join-Path $work 'composer.json') -Force
 $cache=Join-Path $Stage 'cache'
 $composerHome=Join-Path $Stage 'composer-home'
 New-Item -ItemType Directory -Path $cache,$composerHome|Out-Null
 $lock=Get-Content -LiteralPath (Join-Path $work 'composer.lock') -Raw|ConvertFrom-Json
 foreach($n in $names){
  $p=@($lock.packages|Where-Object {$_.name -ceq ('laravel/'+$n)})[0]
  $sha=[Security.Cryptography.SHA1]::Create()
  try{$key=[BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($p.dist.url))).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
  $d=Join-Path $cache ('files\laravel\'+$n)
  New-Item -ItemType Directory -Path $d -Force|Out-Null
  Copy-Item -LiteralPath (Join-Path $Stage ('payload\'+$n+'.zip')) -Destination (Join-Path $d ($key+'.zip'))
 }
 $saved=@{}
 $vars=@{COMPOSER_HOME=$composerHome;COMPOSER_CACHE_DIR=$cache;COMPOSER_DISABLE_NETWORK='1';COMPOSER_NO_INTERACTION='1';COMPOSER=$null;COMPOSER_VENDOR_DIR=(Join-Path $work 'vendor');COMPOSER_AUTH=$null;COMPOSER_NO_DEV=$null;COMPOSER_ROOT_VERSION=$null;COMPOSER_BIN_DIR=$null}
 Push-Location -LiteralPath $work
 try{
  foreach($k in $vars.Keys){$saved[$k]=[Environment]::GetEnvironmentVariable($k,'Process');[Environment]::SetEnvironmentVariable($k,$vars[$k],'Process')}
  # Capture native stdout/stderr as files, not PowerShell error records.
  # The process exit code, not stderr text, decides success.
  function Invoke-ScopedComposer([string]$Label,[string[]]$Arguments){
   $stdout=Join-Path $Stage ($Label+'.stdout.log')
   $stderr=Join-Path $Stage ($Label+'.stderr.log')
   $quoted=@($ComposerPhar)+@("--working-dir=$work",'--no-plugins','--no-scripts')+$Arguments
   $psi=New-Object Diagnostics.ProcessStartInfo
   $psi.FileName=$Php
   $psi.WorkingDirectory=$work
   $psi.Arguments=($quoted|ForEach-Object {'"'+$_+'"'}) -join ' '
   $psi.UseShellExecute=$false
   $psi.CreateNoWindow=$true
   $psi.RedirectStandardOutput=$true
   $psi.RedirectStandardError=$true
   $proc=[Diagnostics.Process]::Start($psi)
   try{
    $outTask=$proc.StandardOutput.ReadToEndAsync()
    $errTask=$proc.StandardError.ReadToEndAsync()
    if(-not $proc.WaitForExit(300000)){$proc.Kill();throw "PI_SEC_COMPOSER_TIMEOUT:$Label"}
    $out=$outTask.GetAwaiter().GetResult()
    $err=$errTask.GetAwaiter().GetResult()
    [IO.File]::WriteAllText($stdout,$out)
    [IO.File]::WriteAllText($stderr,$err)
    $combined=$out+[Environment]::NewLine+$err
    Write-Host $combined
    if($proc.ExitCode -ne 0){throw "PI_SEC_COMPOSER_EXIT_HOLD:${Label}:$($proc.ExitCode)"}
    return $combined
   }finally{$proc.Dispose()}
  }
  $plan=Invoke-ScopedComposer 'dry-run' @('install','--prefer-dist','--no-interaction','--dry-run')
  if($plan -notmatch '0 installs, 1 update, 0 removals'){throw 'PI_SEC_OFFLINE_PLAN_SCOPE_HOLD'}
  $null=Invoke-ScopedComposer 'install' @('install','--prefer-dist','--no-interaction','--no-progress','--no-autoloader')
  $null=Invoke-ScopedComposer 'autoload' @('dump-autoload','--optimize')
 }finally{
  foreach($k in $saved.Keys){[Environment]::SetEnvironmentVariable($k,$saved[$k],'Process')}
  Pop-Location
 }
 Equal $expectedFiles (Inventory (Join-Path $work 'vendor\laravel\framework'))
 $after=Inventory (Join-Path $work 'vendor')
 $outsideBefore=@{};$outsideAfter=@{}
 foreach($pair in @(@($before,$outsideBefore),@($after,$outsideAfter))){
  foreach($k in $pair[0].Keys){
   if($k -match '^composer/' -or $k -eq 'autoload.php' -or $k -match '^laravel/framework/'){continue}
   $pair[1][$k]=$pair[0][$k]
  }
 }
 Equal $outsideBefore $outsideAfter
 $installed=Get-Content -LiteralPath (Join-Path $work 'vendor\composer\installed.json') -Raw|ConvertFrom-Json
 foreach($n in $names){
  $p=@($installed.packages|Where-Object {$_.name -ceq ('laravel/'+$n)})
  if($p.Count -ne 1 -or $p[0].version -cne 'v13.44.1' -or $p[0].source.reference -cne '8a8c4a84852869e13190d89f9da873cd9a70f14c'){throw 'PI_SEC_INSTALLED_METADATA_HOLD'}
 }
 $targetLock=Get-Content -LiteralPath (Join-Path $work 'composer.lock') -Raw|ConvertFrom-Json
 $targetPackages=@($targetLock.packages)+@($targetLock.'packages-dev')
 if($targetPackages.Count -ne 122 -or @($installed.packages).Count -ne 122){throw 'PI_SEC_TARGET_PACKAGE_COUNT_HOLD'}
 foreach($p in $targetPackages){
  $match=@($installed.packages|Where-Object {$_.name -ceq $p.name})
  if($match.Count -ne 1 -or $match[0].version -cne $p.version -or $match[0].source.reference -cne $p.source.reference){throw 'PI_SEC_TARGET_INSTALLED_REFERENCE_HOLD'}
 }
 foreach($f in Get-ChildItem -LiteralPath (Join-Path $work 'vendor\composer') -Filter 'autoload*.php' -File){
  if(([IO.File]::ReadAllText($f.FullName)).IndexOf($Stage,[StringComparison]::OrdinalIgnoreCase) -ge 0){throw 'PI_SEC_ABSOLUTE_STAGE_PATH_HOLD'}
 }
 if((Hash (Join-Path $work 'composer.lock')) -ine $expectedHashes['composer.lock'] -or (Hash (Join-Path $work 'composer.json')) -ine $expectedHashes['composer.json']){throw 'PI_SEC_STAGED_COMPOSER_HASH_HOLD'}
 if($InjectFailure){throw 'PI_SEC_INJECTED_FAILURE'}
 Write-Output 'PI_SEC_FRAMEWORK_STAGING=PASS'
 Write-Output 'PI_SEC_PRODUCTION_MUTATION=NONE'
 Write-Output 'PI_SEC_OFFLINE_COMPOSER=PASS'
 Write-Output 'PI_SEC_OTHER_VENDOR_FILES=UNCHANGED'
 Write-Output "PI_SEC_STAGED_APP=$work"
}finally{
 Equal $before (Inventory (Join-Path $root 'vendor'))
 if((Hash (Join-Path $root 'composer.json')) -ine $baselineJson){throw 'PI_SEC_BASELINE_JSON_CHANGED'}
 if((Hash (Join-Path $root 'composer.lock')) -cne $lockBefore){throw 'PI_SEC_BASELINE_LOCK_CHANGED'}
 Write-Output 'PI_SEC_BASELINE_UNCHANGED=PASS'
}
