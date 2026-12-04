#requires -Version 5.1
[CmdletBinding()]
param([switch]$Apply,[Parameter(Mandatory=$true)][string]$Stage,[Parameter(Mandatory=$true)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ArchiveSha256,[string]$FixtureRoot='', [string]$FixtureStage='', [ValidateRange(0,6)][int]$InjectFailureAfter=0)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
$root='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
$stage=[IO.Path]::GetFullPath($Stage).TrimEnd('\')
$app=Join-Path $stage 'app'
$php='C:\Users\fajar\.config\herd-lite\bin\php.exe'
$launcher='D:\Research\PlanningIntelligence\PI_UNIFIED_LAUNCHER_R74_20261111\BUKA-PI-HIDDEN.vbs'
$oldLockPin='15caf2d606c8caf0f88c1711582976be1fbeb2b0cc8e748ea5b40947741bc393'
$oldJsonPin='9dba87bd9eeb6d65d9a983bcc0b4f3f02401f0edf3e26470a710024bfa227e98'
$lockHash='0981e00b8a93fa491cb05df77afb915da78ef94bff77da94d03c341e8153bbd4'
$jsonHash='9dba87bd9eeb6d65d9a983bcc0b4f3f02401f0edf3e26470a710024bfa227e98'
$fixtureMode=[bool]$FixtureRoot
if($fixtureMode){
 if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_SEC_FIXTURE_ONLY_HOLD'}
 $fixture=[IO.Path]::GetFullPath($FixtureRoot).TrimEnd('\')
 $stage=[IO.Path]::GetFullPath($FixtureStage).TrimEnd('\')
 if(-not $fixture.StartsWith([IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $stage.StartsWith($fixture+'\staging\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_SEC_FIXTURE_SCOPE_HOLD'}
 $root=Join-Path $fixture 'laravel';$app=Join-Path $stage 'app'
 $php=(Get-Command php.exe).Source;$launcher=Join-Path $fixture 'launcher.fixture'
}elseif($FixtureStage -or $InjectFailureAfter -or $stage -notmatch '^D:\\Research\\PlanningIntelligence\\PI_SECURITY_STAGING\\[a-f0-9]{32}$'){throw 'PI_SEC_OWNER_SCOPE_HOLD'}

$pins=@{'framework'=$ArchiveSha256.ToLowerInvariant()}
function Sha($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function SafePath($p){
 while($p){
  $i=Get-Item -LiteralPath $p -Force
  if($i.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
  $parent=Split-Path $p -Parent
  if($parent -eq $p){break};$p=$parent
 }
}
function Inventory($dir){
 SafePath $dir
 $m=@{};$q=New-Object 'System.Collections.Generic.Queue[string]'
 $q.Enqueue($dir);$count=0
 while($q.Count){
  foreach($f in Get-ChildItem -LiteralPath ($q.Dequeue()) -Force){
   if($f.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
   if($f.PSIsContainer){$q.Enqueue($f.FullName)}
   else{
    $m[$f.FullName.Substring($dir.Length+1).Replace('\','/')]=Sha $f.FullName
    $count++
    if($count % 500 -eq 0){Write-Host "PI_SEC_INVENTORY_PROGRESS=$count"}
   }
  }
 }
 return ,$m
}
function Equal($a,$b){
 if($a.Count -ne $b.Count){throw 'PI_SEC_COUNT_DRIFT'}
 foreach($k in $a.Keys){if(-not $b.ContainsKey($k) -or $a[$k] -cne $b[$k]){throw "PI_SEC_FILE_DRIFT:$k"}}
}
function Assert-Stopped{
 if($fixtureMode){return}
 if(@(Get-NetTCPConnection -State Listen -ErrorAction Stop|Where-Object {$_.LocalPort -eq 8820}).Count){throw 'PI_SEC_RUNTIME_LISTENING_HOLD'}
 $procs=@(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='php-cgi.exe'")
 foreach($p in $procs){
  if($null -eq $p.CommandLine){throw 'PI_SEC_UNINSPECTABLE_PHP_PROCESS_HOLD'}
  if($p.CommandLine.IndexOf($root,[StringComparison]::OrdinalIgnoreCase) -ge 0 -or $p.CommandLine -match '(^|\D)8820(\D|$)'){throw 'PI_SEC_RUNTIME_PROCESS_HOLD'}
 }
}
foreach($p in @($root,$app,$php,$launcher,(Join-Path $root 'composer.json'),(Join-Path $root 'composer.lock'),(Join-Path $app 'composer.lock'))){SafePath $p}
if((Sha (Join-Path $app 'composer.lock')) -cne $lockHash){throw 'PI_SEC_LOCK_HASH_HOLD'}
if((Sha (Join-Path $root 'composer.json')) -cne $oldJsonPin -or (Sha (Join-Path $root 'composer.lock')) -cne $oldLockPin -or (Sha (Join-Path $app 'composer.json')) -cne $jsonHash){throw 'PI_SEC_COMPOSER_BASELINE_OR_TARGET_HOLD'}
$old=Get-Content -LiteralPath (Join-Path $root 'composer.lock') -Raw|ConvertFrom-Json
$new=Get-Content -LiteralPath (Join-Path $app 'composer.lock') -Raw|ConvertFrom-Json
$a=@($old.packages)+@($old.'packages-dev');$b=@($new.packages)+@($new.'packages-dev')
if($a.Count -ne 122 -or $b.Count -ne 122){throw 'PI_SEC_LOCK_COUNT_HOLD'}
$targets=@('laravel/framework')
foreach($p in $a){
 $other=@($b|Where-Object {$_.name -ceq $p.name})
 if($other.Count -ne 1){throw 'PI_SEC_LOCK_NAME_HOLD'}
 if($targets -cnotcontains $p.name -and ($p.version -cne $other[0].version -or $p.source.reference -cne $other[0].source.reference)){throw 'PI_SEC_UNRELATED_LOCK_DRIFT'}
 if($p.name -ceq 'laravel/framework' -and ($p.version -cne 'v13.43.0' -or $other[0].version -cne 'v13.44.1' -or $other[0].source.reference -cne '8a8c4a84852869e13190d89f9da873cd9a70f14c')){throw 'PI_SEC_FRAMEWORK_REFERENCE_HOLD'}
}
$installed=Get-Content -LiteralPath (Join-Path $app 'vendor\composer\installed.json') -Raw|ConvertFrom-Json
if(@($installed.packages).Count -ne 122){throw 'PI_SEC_INSTALLED_COUNT_HOLD'}
foreach($p in $b){
 $other=@($installed.packages|Where-Object {$_.name -ceq $p.name})
 if($other.Count -ne 1 -or $other[0].version -cne $p.version -or $other[0].source.reference -cne $p.source.reference){throw 'PI_SEC_INSTALLED_REFERENCE_HOLD'}
}
Write-Host 'PI_SEC_LOCK_AND_METADATA=PASS'
Add-Type -AssemblyName System.IO.Compression.FileSystem
$before=Inventory (Join-Path $root 'vendor')
$after=Inventory (Join-Path $app 'vendor')
$unchangedOld=@{};$unchangedNew=@{}
foreach($pair in @(@($before,$unchangedOld),@($after,$unchangedNew))){
 foreach($k in $pair[0].Keys){
  if($k -match '^composer/' -or $k -eq 'autoload.php' -or $k -match '^laravel/framework/'){continue}
  $pair[1][$k]=$pair[0][$k]
 }
}
Equal $unchangedOld $unchangedNew
foreach($n in $pins.Keys){
 $zip=Join-Path $stage ('payload\'+$n+'.zip')
 SafePath $zip
 if((Sha $zip) -cne $pins[$n]){throw 'PI_SEC_ZIP_HASH_HOLD'}
 $z=[IO.Compression.ZipFile]::OpenRead($zip)
 $expected=@{};$h=[Security.Cryptography.SHA256]::Create()
 try{
  foreach($e in $z.Entries){
   if($e.FullName.EndsWith('/')){continue}
   if($e.FullName -match '(^/|\\|:|(^|/)\.\.?(/|$))' -or $e.FullName.IndexOf('/') -lt 1){throw 'PI_SEC_ZIP_PATH_HOLD'}
   $rel=$e.FullName.Substring($e.FullName.IndexOf('/')+1)
   $stream=$e.Open()
   try{$expected[$rel]=[BitConverter]::ToString($h.ComputeHash($stream)).Replace('-','').ToLowerInvariant()}finally{$stream.Dispose()}
  }
 }finally{$h.Dispose();$z.Dispose()}
 $actual=@{};$prefix='laravel/'+$n+'/'
 foreach($k in $after.Keys){if($k.StartsWith($prefix,[StringComparison]::Ordinal)){$actual[$k.Substring($prefix.Length)]=$after[$k]}}
 Equal $expected $actual
 Write-Host "PI_SEC_PACKAGE_BYTES_VERIFIED=$n"
}
# Reject stale application class maps: source used to generate them must match.
foreach($rel in @('app','database\factories','database\seeders','tests')){
 $source=Join-Path $root $rel;$copy=Join-Path $app $rel
 if(Test-Path -LiteralPath $source){Equal (Inventory $source) (Inventory $copy)}
 elseif(Test-Path -LiteralPath $copy){throw 'PI_SEC_CLASSMAP_SOURCE_DRIFT'}
}
foreach($f in Get-ChildItem -LiteralPath (Join-Path $app 'vendor\composer') -Filter 'autoload*.php' -File){
 if(([IO.File]::ReadAllText($f.FullName)).IndexOf($stage,[StringComparison]::OrdinalIgnoreCase) -ge 0){throw 'PI_SEC_ABSOLUTE_STAGE_PATH_HOLD'}
}
Write-Host 'PI_SEC_CUTOVER_PREFLIGHT=PASS'
if(-not $Apply){Write-Output 'PI_SEC_RUNTIME_CHANGE=NONE';return}
if(-not $fixtureMode){
 $answer=Read-Host 'Type YES to authorize framework-only cutover (PI must already be closed; no automatic stop or restart)'
 if($answer -cne 'YES'){throw 'PI_SEC_OWNER_AUTHORIZATION_HOLD'}
}
Assert-Stopped
$protected=@{}
foreach($p in @((Join-Path $root '.env'),(Join-Path $root 'database\database.sqlite'),$launcher)){
 SafePath $p;$protected[$p]=Sha $p
}
$db=Join-Path $root 'database\database.sqlite'
foreach($suffix in @('-wal','-shm','-journal')){if(Test-Path -LiteralPath ($db+$suffix)){throw 'PI_SEC_SQLITE_SIDECAR_HOLD'}}
$oldLock=Sha (Join-Path $root 'composer.lock')
$oldJson=Sha (Join-Path $root 'composer.json')
$txn=Join-Path $stage ('cutover-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $txn|Out-Null
$backup=Join-Path $txn 'backup';$next=Join-Path $txn 'next'
New-Item -ItemType Directory -Path $backup,$next|Out-Null
Write-Host 'PI_SEC_PREPARING_VENDOR_COPY'
Copy-Item -LiteralPath (Join-Path $app 'vendor') -Destination (Join-Path $next 'vendor') -Recurse
Copy-Item -LiteralPath (Join-Path $app 'composer.lock') -Destination (Join-Path $next 'composer.lock')
Copy-Item -LiteralPath (Join-Path $app 'composer.json') -Destination (Join-Path $next 'composer.json')
Copy-Item -LiteralPath $db -Destination (Join-Path $backup 'database.sqlite')
if((Sha (Join-Path $backup 'database.sqlite')) -cne $protected[$db]){throw 'PI_SEC_DATABASE_BACKUP_HOLD'}
if((Sha (Join-Path $next 'composer.json')) -cne $jsonHash -or (Sha (Join-Path $next 'composer.lock')) -cne $lockHash){throw 'PI_SEC_PREPARED_HASH_HOLD'}
Equal $after (Inventory (Join-Path $next 'vendor'))
Equal $before (Inventory (Join-Path $root 'vendor'))
if((Sha (Join-Path $root 'composer.lock')) -cne $oldLock -or (Sha (Join-Path $root 'composer.json')) -cne $oldJson){throw 'PI_SEC_BASELINE_LOCK_DRIFT'}
foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_SEC_PROTECTED_DRIFT'}}
foreach($suffix in @('-wal','-shm','-journal')){if(Test-Path -LiteralPath ($db+$suffix)){throw 'PI_SEC_SQLITE_SIDECAR_HOLD'}}
Assert-Stopped
$journal=Join-Path $txn 'journal.txt'
function Mark($s){[IO.File]::AppendAllText($journal,$s+[Environment]::NewLine);Write-Host "PI_SEC_TRANSACTION=$s"}
$oldMoved=$false;$newMoved=$false;$lockMoved=$false;$lockNew=$false;$jsonMoved=$false;$jsonNew=$false
function Inject($n){if($InjectFailureAfter -eq $n){throw 'PI_SEC_TEST_INJECTED_FAILURE'}}
try{
 [IO.File]::WriteAllText((Join-Path $txn 'baseline.json'),(@{vendor=$before;lock=$oldLock;composer_json=$oldJson}|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
 Mark 'PREPARED'
 Move-Item -LiteralPath (Join-Path $root 'vendor') -Destination (Join-Path $backup 'vendor')
 $oldMoved=$true;Mark 'OLD_VENDOR_BACKED_UP';Inject 1
 Move-Item -LiteralPath (Join-Path $next 'vendor') -Destination (Join-Path $root 'vendor')
 $newMoved=$true;Mark 'NEW_VENDOR_ACTIVE';Inject 2
 Move-Item -LiteralPath (Join-Path $root 'composer.lock') -Destination (Join-Path $backup 'composer.lock')
 $lockMoved=$true;Mark 'OLD_LOCK_BACKED_UP';Inject 3
 Move-Item -LiteralPath (Join-Path $next 'composer.lock') -Destination (Join-Path $root 'composer.lock')
 $lockNew=$true;Mark 'NEW_LOCK_ACTIVE';Inject 4
 Move-Item -LiteralPath (Join-Path $root 'composer.json') -Destination (Join-Path $backup 'composer.json')
 $jsonMoved=$true;Mark 'OLD_JSON_BACKED_UP';Inject 5
 Move-Item -LiteralPath (Join-Path $next 'composer.json') -Destination (Join-Path $root 'composer.json')
 $jsonNew=$true;Mark 'NEW_JSON_ACTIVE';Inject 6
 Equal $after (Inventory (Join-Path $root 'vendor'))
 if((Sha (Join-Path $root 'composer.lock')) -cne $lockHash -or (Sha (Join-Path $root 'composer.json')) -cne $jsonHash){throw 'PI_SEC_APPLIED_LOCK_HOLD'}
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_SEC_PROTECTED_DRIFT'}}
 Assert-Stopped
 # Autoload smoke test only; does not bootstrap Laravel or write a database.
 $probe=Join-Path $txn 'probe.php'
 $code=@'
<?php
require $argv[1].'/vendor/autoload.php';
if (\Composer\InstalledVersions::getPrettyVersion('laravel/framework') !== 'v13.44.1') exit(2);
if (!class_exists(\Symfony\Component\HttpFoundation\Request::class) || !class_exists(\Illuminate\Foundation\Application::class)) exit(3);
echo "PI_SEC_AUTOLOAD_SMOKE=PASS\n";
'@
 [IO.File]::WriteAllText($probe,$code,[Text.UTF8Encoding]::new($false))
 $output=@(& $php $probe $root)
 if($LASTEXITCODE -ne 0 -or $output -notcontains 'PI_SEC_AUTOLOAD_SMOKE=PASS'){throw 'PI_SEC_AUTOLOAD_SMOKE_HOLD'}
 $output|Write-Output
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_SEC_PROTECTED_DRIFT'}}
 Mark 'COMMITTED_PENDING_HTTP'
 Write-Output "PI_SEC_BACKUP=$backup"
 Write-Output 'PI_SEC_PROTECTED_CUTOVER=PASS'
 Write-Output 'PI_SEC_OPERATIONAL_ACCEPTANCE=PENDING_RESTART'
}catch{
 $reason=$_.Exception.Message
 if($jsonNew){Move-Item -LiteralPath (Join-Path $root 'composer.json') -Destination (Join-Path $next 'composer.json')}
 if($jsonMoved){Move-Item -LiteralPath (Join-Path $backup 'composer.json') -Destination (Join-Path $root 'composer.json')}
 if($lockNew){Move-Item -LiteralPath (Join-Path $root 'composer.lock') -Destination (Join-Path $next 'composer.lock')}
 if($lockMoved){Move-Item -LiteralPath (Join-Path $backup 'composer.lock') -Destination (Join-Path $root 'composer.lock')}
 if($newMoved){Move-Item -LiteralPath (Join-Path $root 'vendor') -Destination (Join-Path $next 'vendor')}
 if($oldMoved){Move-Item -LiteralPath (Join-Path $backup 'vendor') -Destination (Join-Path $root 'vendor')}
 Equal $before (Inventory (Join-Path $root 'vendor'))
 if((Sha (Join-Path $root 'composer.lock')) -cne $oldLock -or (Sha (Join-Path $root 'composer.json')) -cne $oldJson){throw 'PI_SEC_ROLLBACK_LOCK_HOLD'}
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_SEC_ROLLBACK_PROTECTED_HOLD'}}
 Mark 'ROLLED_BACK'
 if($fixtureMode -and $reason -ceq 'PI_SEC_TEST_INJECTED_FAILURE'){Write-Output "PI_SEC_FRAMEWORK_ROLLBACK_$InjectFailureAfter=PASS";return}
 throw $reason
}
