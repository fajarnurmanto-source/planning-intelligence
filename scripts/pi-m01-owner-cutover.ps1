#requires -Version 5.1
[CmdletBinding()]
param([switch]$Apply,[Parameter(Mandatory=$true)][string]$Stage,[Parameter(Mandatory=$true)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ArchiveManifestSha,[string]$FixtureRoot='', [ValidateRange(0,24)][int]$InjectFailureAfter=0)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
$root='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
$stage=[IO.Path]::GetFullPath($Stage).TrimEnd('\')
$app=Join-Path $stage 'app'
$php='C:\Users\fajar\.config\herd-lite\bin\php.exe'
$launcher='D:\Research\PlanningIntelligence\PI_UNIFIED_LAUNCHER_R74_20261111\BUKA-PI-HIDDEN.vbs'
$oldLockPin='3d5fba5cd2948e024a8992ff5432587fddc70c78b86cf501d90bfc1de7a2df6b'
$oldJsonPin='e4dc51cb1a988f06021f74fda0ff53f0897c43a5e13d43a9abcbf7e8d9a63d23'
$lockHash='15caf2d606c8caf0f88c1711582976be1fbeb2b0cc8e748ea5b40947741bc393'
$jsonHash='9dba87bd9eeb6d65d9a983bcc0b4f3f02401f0edf3e26470a710024bfa227e98'
$fixtureMode=[bool]$FixtureRoot
if($fixtureMode){
 if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_M01_FIXTURE_ONLY_HOLD'}
 $fixture=[IO.Path]::GetFullPath($FixtureRoot).TrimEnd('\')
 if(-not $fixture.StartsWith([IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $stage.StartsWith($fixture+'\staging\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_M01_FIXTURE_SCOPE_HOLD'}
 $root=Join-Path $fixture 'laravel';$app=Join-Path $stage 'app'
 $php=(Get-Command php.exe).Source;$launcher=Join-Path $fixture 'launcher.fixture'
}else{
 if($InjectFailureAfter -or $stage -notmatch '^D:\\Research\\PlanningIntelligence\\PI_M01_STAGING\\[a-f0-9]{32}$'){throw 'PI_M01_OWNER_SCOPE_HOLD'}
}

$pins=@{}
function Sha($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function SafePath($p){
 while($p){
  $i=Get-Item -LiteralPath $p -Force
  if($i.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_M01_REPARSE_HOLD'}
  $parent=Split-Path $p -Parent
  if($parent -eq $p){break};$p=$parent
 }
}
function SafeExistingParents($p){
 while($p){
  if(Test-Path -LiteralPath $p){if((Get-Item -LiteralPath $p -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_M01_REPARSE_HOLD'}}
  $parent=Split-Path $p -Parent;if($parent -eq $p){break};$p=$parent
 }
}
function Inventory($dir){
 SafePath $dir
 $m=@{};$q=New-Object 'System.Collections.Generic.Queue[string]'
 $q.Enqueue($dir);$count=0
 while($q.Count){
  foreach($f in Get-ChildItem -LiteralPath ($q.Dequeue()) -Force){
   if($f.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_M01_REPARSE_HOLD'}
   if($f.PSIsContainer){$q.Enqueue($f.FullName)}
   else{
    $m[$f.FullName.Substring($dir.Length+1).Replace('\','/')]=Sha $f.FullName
    $count++
    if($count % 500 -eq 0){Write-Host "PI_M01_INVENTORY_PROGRESS=$count"}
   }
  }
 }
 return ,$m
}
function Equal($a,$b){
 if($a.Count -ne $b.Count){throw 'PI_M01_COUNT_DRIFT'}
 foreach($k in $a.Keys){if(-not $b.ContainsKey($k) -or $a[$k] -cne $b[$k]){throw "PI_M01_FILE_DRIFT:$k"}}
}
function Assert-Stopped{
 if($fixtureMode){return}
 if(@(Get-NetTCPConnection -State Listen -ErrorAction Stop|Where-Object {$_.LocalPort -eq 8820}).Count){throw 'PI_M01_RUNTIME_LISTENING_HOLD'}
 $procs=@(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='php-cgi.exe'")
 foreach($p in $procs){
  if($null -eq $p.CommandLine){throw 'PI_M01_UNINSPECTABLE_PHP_PROCESS_HOLD'}
  if($p.CommandLine.IndexOf($root,[StringComparison]::OrdinalIgnoreCase) -ge 0 -or $p.CommandLine -match '(^|\D)8820(\D|$)'){throw 'PI_M01_RUNTIME_PROCESS_HOLD'}
 }
}
foreach($p in @($root,$app,$php,$launcher,(Join-Path $root 'composer.json'),(Join-Path $root 'composer.lock'),(Join-Path $app 'composer.lock'))){SafePath $p}
$mp=Join-Path $stage 'manifest.json';SafePath $mp
if((Sha $mp) -cne '6b8f0f9ba6bd2c4d993551bb3c3592121a20a349810bf93697bb554bb944db2f'){throw 'PI_M01_MANIFEST_HOLD'}
$m=Get-Content -LiteralPath $mp -Raw|ConvertFrom-Json
if($m.source_commit -cne 'a99cd6081e133d4e4050f3919b62a01ab90ba4d1' -or $m.files.Count -ne 18){throw 'PI_M01_SCOPE_HOLD'}
$am=Join-Path $stage 'payload\archives.json';SafePath $am
if((Sha $am) -ine $ArchiveManifestSha){throw 'PI_M01_ARCHIVES_MANIFEST_HOLD'}
$archives=Get-Content -LiteralPath $am -Raw|ConvertFrom-Json
$names=@('spatie/crawler','spatie/robots-txt','symfony/dom-crawler')
if(@($archives).Count -ne 3){throw 'PI_M01_ARCHIVES_COUNT_HOLD'}
foreach($n in $names){
 $ar=@($archives|Where-Object {$_.name -ceq $n})
 if($ar.Count -ne 1 -or $ar[0].file -cne ($n.Replace('/','-')+'.zip') -or $ar[0].reference -cne $m.added_packages.$n.reference -or $ar[0].dist_url -cne $m.added_packages.$n.dist_url){throw 'PI_M01_ARCHIVES_SCOPE_HOLD'}
 $pins[$n]=$ar[0].sha256
}
$original=@{}
function CheckBaseline {
 foreach($f in $m.files){
  if($f.path -notmatch '^(app/|config/|resources/pi/|routes/console\.php$|composer\.(json|lock)$)' -or $f.path -match '\\|:|(^|/)\.\.?(/|$)'){throw 'PI_M01_OVERLAY_PATH_HOLD'}
  $dst=Join-Path $root $f.path;$src=Join-Path $app $f.path;SafeExistingParents $dst;SafePath $src
  if((Sha $src) -cne $f.target_sha256){throw "PI_M01_STAGE_FILE_HOLD:$($f.path)"}
  if($f.operation -ceq 'create'){if(Test-Path -LiteralPath $dst){throw "PI_M01_CREATE_EXISTS_HOLD:$($f.path)"}}
  elseif($f.operation -ceq 'replace'){
   if(-not (Test-Path -LiteralPath $dst -PathType Leaf) -or @($f.baseline_allowed_exact_eol_sha256) -inotcontains (Sha $dst)){throw "PI_M01_BASELINE_FILE_HOLD:$($f.path)"}
   if($original.ContainsKey($f.path) -and $original[$f.path] -cne (Sha $dst)){throw 'PI_M01_BASELINE_DRIFT'}
   $original[$f.path]=Sha $dst
  }else{throw 'PI_M01_OPERATION_HOLD'}
 }
}
CheckBaseline
if((Sha (Join-Path $app 'composer.lock')) -cne $lockHash){throw 'PI_M01_LOCK_HASH_HOLD'}
if((Sha (Join-Path $root 'composer.json')) -cne $oldJsonPin -or (Sha (Join-Path $root 'composer.lock')) -cne $oldLockPin -or (Sha (Join-Path $app 'composer.json')) -cne $jsonHash){throw 'PI_M01_COMPOSER_BASELINE_OR_TARGET_HOLD'}
$old=Get-Content -LiteralPath (Join-Path $root 'composer.lock') -Raw|ConvertFrom-Json
$new=Get-Content -LiteralPath (Join-Path $app 'composer.lock') -Raw|ConvertFrom-Json
$a=@($old.packages)+@($old.'packages-dev');$b=@($new.packages)+@($new.'packages-dev')
if($a.Count -ne 119 -or $b.Count -ne 122){throw 'PI_M01_LOCK_COUNT_HOLD'}
foreach($p in $a){
 $other=@($b|Where-Object {$_.name -ceq $p.name})
 if($other.Count -ne 1 -or $p.version -cne $other[0].version -or $p.source.reference -cne $other[0].source.reference){throw 'PI_M01_UNRELATED_PACKAGE_DRIFT'}
}
$added=@($b|Where-Object {$a.name -cnotcontains $_.name})
if($added.Count -ne 3){throw 'PI_M01_ADDED_PACKAGE_COUNT_HOLD'}
foreach($p in $added){if($names -cnotcontains $p.name -or $p.source.reference -cne $m.added_packages.($p.name).reference){throw 'PI_M01_ADDED_PACKAGE_SCOPE_HOLD'}}

$installed=Get-Content -LiteralPath (Join-Path $app 'vendor\composer\installed.json') -Raw|ConvertFrom-Json
if(@($installed.packages).Count -ne 122){throw 'PI_M01_INSTALLED_COUNT_HOLD'}
foreach($p in $b){
 $other=@($installed.packages|Where-Object {$_.name -ceq $p.name})
 if($other.Count -ne 1 -or $other[0].version -cne $p.version -or $other[0].source.reference -cne $p.source.reference){throw 'PI_M01_INSTALLED_REFERENCE_HOLD'}
}
Write-Host 'PI_M01_LOCK_AND_METADATA=PASS'
Add-Type -AssemblyName System.IO.Compression.FileSystem
$before=Inventory (Join-Path $root 'vendor')
$after=Inventory (Join-Path $app 'vendor')
$unchangedOld=@{};$unchangedNew=@{}
foreach($pair in @(@($before,$unchangedOld),@($after,$unchangedNew))){
 foreach($k in $pair[0].Keys){
  if($k -match '^composer/' -or $k -eq 'autoload.php' -or $k -match '^(spatie/(crawler|robots-txt)|symfony/dom-crawler)/'){continue}
  $pair[1][$k]=$pair[0][$k]
 }
}
Equal $unchangedOld $unchangedNew
foreach($n in $pins.Keys){
 $zip=Join-Path $stage ('payload\'+$n.Replace('/','-')+'.zip')
 SafePath $zip
 if((Sha $zip) -cne $pins[$n]){throw 'PI_M01_ZIP_HASH_HOLD'}
 $z=[IO.Compression.ZipFile]::OpenRead($zip)
 $expected=@{};$h=[Security.Cryptography.SHA256]::Create()
 try{
  foreach($e in $z.Entries){
   if($e.FullName.EndsWith('/')){continue}
   if($e.FullName -match '(^/|\\|:|(^|/)\.\.?(/|$))' -or $e.FullName.IndexOf('/') -lt 1){throw 'PI_M01_ZIP_PATH_HOLD'}
   $rel=$e.FullName.Substring($e.FullName.IndexOf('/')+1)
   $stream=$e.Open()
   try{if($expected.ContainsKey($rel)){throw 'PI_M01_ZIP_DUPLICATE_HOLD'};$expected[$rel]=[BitConverter]::ToString($h.ComputeHash($stream)).Replace('-','').ToLowerInvariant()}finally{$stream.Dispose()}
  }
 }finally{$h.Dispose();$z.Dispose()}
 $actual=@{};$prefix=$n+'/'
 foreach($k in $after.Keys){if($k.StartsWith($prefix,[StringComparison]::Ordinal)){$actual[$k.Substring($prefix.Length)]=$after[$k]}}
 Equal $expected $actual
 Write-Host "PI_M01_PACKAGE_BYTES_VERIFIED=$n"
}
# Reject stale application class maps: source used to generate them must match.
foreach($rel in @('app','database\factories','database\seeders','tests')){
 $source=Join-Path $root $rel;$copy=Join-Path $app $rel
 if(Test-Path -LiteralPath $source){
  $expected=Inventory $source
  if($rel -ceq 'app'){foreach($f in $m.files){if($f.path.StartsWith('app/')){$expected[$f.path.Substring(4)]=$f.target_sha256}}}
  Equal $expected (Inventory $copy)
 }
 elseif(Test-Path -LiteralPath $copy){throw 'PI_M01_CLASSMAP_SOURCE_DRIFT'}
}
foreach($f in Get-ChildItem -LiteralPath (Join-Path $app 'vendor\composer') -Filter 'autoload*.php' -File){
 if(([IO.File]::ReadAllText($f.FullName)).IndexOf($stage,[StringComparison]::OrdinalIgnoreCase) -ge 0){throw 'PI_M01_ABSOLUTE_STAGE_PATH_HOLD'}
}
Write-Host 'PI_M01_CUTOVER_PREFLIGHT=PASS'
if(-not $Apply){Write-Output 'PI_M01_RUNTIME_CHANGE=NONE';return}
if(-not $fixtureMode){
 $answer=Read-Host 'Type YES to authorize M01-only cutover (PI must already be closed; no automatic stop or restart)'
 if($answer -cne 'YES'){throw 'PI_M01_OWNER_AUTHORIZATION_HOLD'}
}
Assert-Stopped
$protected=@{}
foreach($p in @((Join-Path $root '.env'),(Join-Path $root 'database\database.sqlite'),$launcher,(Join-Path $root 'routes\web.php'),(Join-Path $root 'bootstrap\app.php'),(Join-Path $root 'public\index.php'))){
 SafePath $p;$protected[$p]=Sha $p
}
$db=Join-Path $root 'database\database.sqlite'
foreach($suffix in @('-wal','-shm','-journal')){if(Test-Path -LiteralPath ($db+$suffix)){throw 'PI_M01_SQLITE_SIDECAR_HOLD'}}
$oldLock=Sha (Join-Path $root 'composer.lock')
$oldJson=Sha (Join-Path $root 'composer.json')
$txn=Join-Path $stage ('cutover-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $txn|Out-Null
$backup=Join-Path $txn 'backup';$next=Join-Path $txn 'next'
New-Item -ItemType Directory -Path $backup,$next|Out-Null
Write-Host 'PI_M01_PREPARING_VENDOR_COPY'
Copy-Item -LiteralPath (Join-Path $app 'vendor') -Destination (Join-Path $next 'vendor') -Recurse
foreach($f in $m.files){
 $src=Join-Path $app $f.path;$dst=Join-Path (Join-Path $next 'files') $f.path
 New-Item -ItemType Directory -Path (Split-Path $dst -Parent) -Force|Out-Null
 Copy-Item -LiteralPath $src -Destination $dst
 if((Sha $dst) -cne $f.target_sha256){throw 'PI_M01_PREPARED_FILE_HOLD'}
}
Copy-Item -LiteralPath $db -Destination (Join-Path $backup 'database.sqlite')
if((Sha (Join-Path $backup 'database.sqlite')) -cne $protected[$db]){throw 'PI_M01_DATABASE_BACKUP_HOLD'}

Equal $after (Inventory (Join-Path $next 'vendor'))
Equal $before (Inventory (Join-Path $root 'vendor'))
if((Sha (Join-Path $root 'composer.lock')) -cne $oldLock -or (Sha (Join-Path $root 'composer.json')) -cne $oldJson){throw 'PI_M01_BASELINE_LOCK_DRIFT'}
foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_M01_PROTECTED_DRIFT'}}
foreach($suffix in @('-wal','-shm','-journal')){if(Test-Path -LiteralPath ($db+$suffix)){throw 'PI_M01_SQLITE_SIDECAR_HOLD'}}
CheckBaseline
Assert-Stopped
$journal=Join-Path $txn 'journal.txt'
function Mark($s){[IO.File]::AppendAllText($journal,$s+[Environment]::NewLine);Write-Host "PI_M01_TRANSACTION=$s"}
$oldMoved=$false;$newMoved=$false;$moves=New-Object 'System.Collections.Generic.List[object]';$dirs=New-Object 'System.Collections.Generic.List[string]';$boundary=0
function NewParents([string]$p){
 $missing=New-Object 'System.Collections.Generic.Stack[string]'
 while(-not (Test-Path -LiteralPath $p)){ $missing.Push($p);$p=Split-Path $p -Parent }
 SafePath $p
 while($missing.Count){$d=$missing.Pop();New-Item -ItemType Directory -Path $d|Out-Null;$dirs.Add($d)}
}
function Inject($n){if($InjectFailureAfter -eq $n){throw 'PI_M01_TEST_INJECTED_FAILURE'}}
try{
 [IO.File]::WriteAllText((Join-Path $txn 'baseline.json'),(@{vendor=$before;files=$original;protected=$protected;manifest_sha256=(Sha $mp)}|ConvertTo-Json -Depth 6),[Text.UTF8Encoding]::new($false))
 Mark 'PREPARED'
 Move-Item -LiteralPath (Join-Path $root 'vendor') -Destination (Join-Path $backup 'vendor')
 $oldMoved=$true;Mark 'OLD_VENDOR_BACKED_UP';$boundary++;Inject $boundary
 Move-Item -LiteralPath (Join-Path $next 'vendor') -Destination (Join-Path $root 'vendor')
 $newMoved=$true;Mark 'NEW_VENDOR_ACTIVE';$boundary++;Inject $boundary
 foreach($f in $m.files){
  $dst=Join-Path $root $f.path;$src=Join-Path (Join-Path $next 'files') $f.path;$old=Join-Path (Join-Path $backup 'files') $f.path
  $entry=@{path=$f.path;dst=$dst;src=$src;old=$old;backed=$false;active=$false};$moves.Add($entry)
  if($f.operation -ceq 'replace'){
   if((Sha $dst) -cne $original[$f.path]){throw 'PI_M01_PRE_MOVE_DRIFT'}
   New-Item -ItemType Directory -Path (Split-Path $old -Parent) -Force|Out-Null
   Move-Item -LiteralPath $dst -Destination $old
   $entry.backed=$true;Mark ("OLD_FILE_BACKED_UP:"+$f.path);$boundary++;Inject $boundary
  }else{if(Test-Path -LiteralPath $dst){throw 'PI_M01_UNEXPECTED_FILE_HOLD'}}
  NewParents (Split-Path $dst -Parent)
  Move-Item -LiteralPath $src -Destination $dst
  $entry.active=$true;Mark ("NEW_FILE_ACTIVE:"+$f.path);$boundary++;Inject $boundary
 }
 if($boundary -ne 24){throw 'PI_M01_TRANSACTION_BOUNDARY_COUNT_HOLD'}
 Equal $after (Inventory (Join-Path $root 'vendor'))
 foreach($f in $m.files){if((Sha (Join-Path $root $f.path)) -cne $f.target_sha256){throw 'PI_M01_APPLIED_OVERLAY_HOLD'}}
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_M01_PROTECTED_DRIFT'}}
 Assert-Stopped
 $probe=Join-Path $txn 'probe.php'
 $code=@'
<?php
require $argv[1].'/vendor/autoload.php';
if (\Composer\InstalledVersions::getPrettyVersion('laravel/framework') !== 'v13.43.0') exit(2);
foreach (['spatie/crawler','spatie/robots-txt','symfony/dom-crawler'] as $name) if (!\Composer\InstalledVersions::isInstalled($name)) exit(3);
foreach ([\App\Services\Pi\Discovery\PublicationDiscoveryService::class,\App\Jobs\Pi\DiscoverOfficialPublications::class,\App\Services\Pi\Development\DocumentEvidenceBenchmark::class,\Symfony\Component\DomCrawler\Crawler::class] as $class) if (!class_exists($class)) exit(4);
echo "PI_M01_AUTOLOAD_SMOKE=PASS\n";
'@
 [IO.File]::WriteAllText($probe,$code,[Text.UTF8Encoding]::new($false))
 $output=@(& $php $probe $root)
 if($LASTEXITCODE -ne 0 -or $output -notcontains 'PI_M01_AUTOLOAD_SMOKE=PASS'){throw 'PI_M01_AUTOLOAD_SMOKE_HOLD'}
 $output|Write-Output
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_M01_PROTECTED_DRIFT'}}
 Mark 'COMMITTED_PENDING_HTTP'
 Write-Output "PI_M01_BACKUP=$backup"
 Write-Output 'PI_M01_PROTECTED_CUTOVER=PASS'
 Write-Output 'PI_M01_OPERATIONAL_ACCEPTANCE=PENDING_RESTART'
}catch{
 $reason=$_.Exception.Message
 for($i=$moves.Count-1;$i -ge 0;$i--){
  $entry=$moves[$i]
  if($entry.active){Move-Item -LiteralPath $entry.dst -Destination $entry.src}
  if($entry.backed){Move-Item -LiteralPath $entry.old -Destination $entry.dst}
 }
 if($newMoved){Move-Item -LiteralPath (Join-Path $root 'vendor') -Destination (Join-Path $next 'vendor')}
 if($oldMoved){Move-Item -LiteralPath (Join-Path $backup 'vendor') -Destination (Join-Path $root 'vendor')}
 for($i=$dirs.Count-1;$i -ge 0;$i--){if(@(Get-ChildItem -LiteralPath $dirs[$i] -Force).Count -eq 0){Remove-Item -LiteralPath $dirs[$i]}}
 Equal $before (Inventory (Join-Path $root 'vendor'))
 CheckBaseline
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_M01_ROLLBACK_PROTECTED_HOLD'}}
 Mark 'ROLLED_BACK'
 if($fixtureMode -and $reason -ceq 'PI_M01_TEST_INJECTED_FAILURE'){Write-Output "PI_M01_ROLLBACK_$InjectFailureAfter=PASS";return}
 throw $reason
}
