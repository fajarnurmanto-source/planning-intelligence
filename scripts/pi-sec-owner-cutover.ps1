#requires -Version 5.1
[CmdletBinding()]
param([switch]$Apply)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
$root='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
$stage='D:\Research\PlanningIntelligence\PI_SECURITY_STAGING\ba3a115723d34dd9b8a73ba56e42af2d'
$app=Join-Path $stage 'app'
$php='C:\Users\fajar\.config\herd-lite\bin\php.exe'
$launcher='D:\Research\PlanningIntelligence\PI_UNIFIED_LAUNCHER_R74_20261111\BUKA-PI-HIDDEN.vbs'
$lockHash='765234ec24730ef195e6169b3679ebf0b45d5a73dd9354de430894dd53b3cddc'
$pins=@{
 'http-foundation'='9db90649b827c6e38cb4f74cb8f2418126bd610e65e3a9cdf5f629ccb4af63cf'
 'http-kernel'='f529a9939f1600c3e3a194c6ecc0af4b599887ad409b9efe49c4ec02265b0626'
 'mailer'='0341c9342db65e3bee71657d6a9776e189602909cd2f01966789986e56426e3c'
 'routing'='7103fc078dfe90c7ddcd7d495ade384e601736daa91fd7928596799787657fef'
}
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
 if(@(Get-NetTCPConnection -State Listen -ErrorAction Stop|Where-Object {$_.LocalPort -eq 8820}).Count){throw 'PI_SEC_RUNTIME_LISTENING_HOLD'}
 $procs=@(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='php-cgi.exe'")
 foreach($p in $procs){
  if($null -eq $p.CommandLine){throw 'PI_SEC_UNINSPECTABLE_PHP_PROCESS_HOLD'}
  if($p.CommandLine.IndexOf($root,[StringComparison]::OrdinalIgnoreCase) -ge 0 -or $p.CommandLine -match '(^|\D)8820(\D|$)'){throw 'PI_SEC_RUNTIME_PROCESS_HOLD'}
 }
}
foreach($p in @($root,$app,$php,$launcher,(Join-Path $root 'composer.json'),(Join-Path $root 'composer.lock'),(Join-Path $app 'composer.lock'))){SafePath $p}
if((Sha (Join-Path $app 'composer.lock')) -cne $lockHash){throw 'PI_SEC_LOCK_HASH_HOLD'}
if((Sha (Join-Path $root 'composer.json')) -cne (Sha (Join-Path $app 'composer.json'))){throw 'PI_SEC_COMPOSER_JSON_DRIFT'}
$old=Get-Content -LiteralPath (Join-Path $root 'composer.lock') -Raw|ConvertFrom-Json
$new=Get-Content -LiteralPath (Join-Path $app 'composer.lock') -Raw|ConvertFrom-Json
$a=@($old.packages)+@($old.'packages-dev');$b=@($new.packages)+@($new.'packages-dev')
if($a.Count -ne 119 -or $b.Count -ne 119){throw 'PI_SEC_LOCK_COUNT_HOLD'}
$targets=@($pins.Keys|ForEach-Object {'symfony/'+$_})
foreach($p in $a){
 $other=@($b|Where-Object {$_.name -ceq $p.name})
 if($other.Count -ne 1){throw 'PI_SEC_LOCK_NAME_HOLD'}
 if($targets -cnotcontains $p.name -and ($p|ConvertTo-Json -Depth 50 -Compress) -cne ($other[0]|ConvertTo-Json -Depth 50 -Compress)){throw 'PI_SEC_UNRELATED_LOCK_DRIFT'}
}
$installed=Get-Content -LiteralPath (Join-Path $app 'vendor\composer\installed.json') -Raw|ConvertFrom-Json
if(@($installed.packages).Count -ne 119){throw 'PI_SEC_INSTALLED_COUNT_HOLD'}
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
  if($k -match '^composer/' -or $k -eq 'autoload.php' -or $k -match '^symfony/(http-foundation|http-kernel|mailer|routing)/'){continue}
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
   $rel=$e.FullName.Substring($e.FullName.IndexOf('/')+1)
   $stream=$e.Open()
   try{$expected[$rel]=[BitConverter]::ToString($h.ComputeHash($stream)).Replace('-','').ToLowerInvariant()}finally{$stream.Dispose()}
  }
 }finally{$h.Dispose();$z.Dispose()}
 $actual=@{};$prefix='symfony/'+$n+'/'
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
Assert-Stopped
$protected=@{}
foreach($p in @((Join-Path $root '.env'),(Join-Path $root 'database\database.sqlite'),(Join-Path $root 'composer.json'),$launcher)){
 SafePath $p;$protected[$p]=Sha $p
}
$oldLock=Sha (Join-Path $root 'composer.lock')
$txn=Join-Path $stage ('cutover-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $txn|Out-Null
$backup=Join-Path $txn 'backup';$next=Join-Path $txn 'next'
New-Item -ItemType Directory -Path $backup,$next|Out-Null
Write-Host 'PI_SEC_PREPARING_VENDOR_COPY'
Copy-Item -LiteralPath (Join-Path $app 'vendor') -Destination (Join-Path $next 'vendor') -Recurse
Copy-Item -LiteralPath (Join-Path $app 'composer.lock') -Destination (Join-Path $next 'composer.lock')
Equal $after (Inventory (Join-Path $next 'vendor'))
Equal $before (Inventory (Join-Path $root 'vendor'))
if((Sha (Join-Path $root 'composer.lock')) -cne $oldLock){throw 'PI_SEC_BASELINE_LOCK_DRIFT'}
Assert-Stopped
$journal=Join-Path $txn 'journal.txt'
function Mark($s){[IO.File]::AppendAllText($journal,$s+[Environment]::NewLine);Write-Host "PI_SEC_TRANSACTION=$s"}
$oldMoved=$false;$newMoved=$false;$lockMoved=$false;$lockNew=$false
try{
 [IO.File]::WriteAllText((Join-Path $txn 'baseline.json'),(@{vendor=$before;lock=$oldLock}|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
 Mark 'PREPARED'
 Move-Item -LiteralPath (Join-Path $root 'vendor') -Destination (Join-Path $backup 'vendor')
 $oldMoved=$true;Mark 'OLD_VENDOR_BACKED_UP'
 Move-Item -LiteralPath (Join-Path $next 'vendor') -Destination (Join-Path $root 'vendor')
 $newMoved=$true;Mark 'NEW_VENDOR_ACTIVE'
 Move-Item -LiteralPath (Join-Path $root 'composer.lock') -Destination (Join-Path $backup 'composer.lock')
 $lockMoved=$true;Mark 'OLD_LOCK_BACKED_UP'
 Move-Item -LiteralPath (Join-Path $next 'composer.lock') -Destination (Join-Path $root 'composer.lock')
 $lockNew=$true;Mark 'NEW_LOCK_ACTIVE'
 Equal $after (Inventory (Join-Path $root 'vendor'))
 if((Sha (Join-Path $root 'composer.lock')) -cne $lockHash){throw 'PI_SEC_APPLIED_LOCK_HOLD'}
 foreach($p in $protected.Keys){if((Sha $p) -cne $protected[$p]){throw 'PI_SEC_PROTECTED_DRIFT'}}
 Assert-Stopped
 # Autoload smoke test only; does not bootstrap Laravel or write a database.
 $probe=Join-Path $txn 'probe.php'
 $code=@'
<?php
require $argv[1].'/vendor/autoload.php';
foreach (['http-foundation','http-kernel','mailer','routing'] as $n) {
 if (\Composer\InstalledVersions::getPrettyVersion('symfony/'.$n) !== 'v8.1.12') exit(2);
}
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
 if($lockNew){Move-Item -LiteralPath (Join-Path $root 'composer.lock') -Destination (Join-Path $next 'composer.lock')}
 if($lockMoved){Move-Item -LiteralPath (Join-Path $backup 'composer.lock') -Destination (Join-Path $root 'composer.lock')}
 if($newMoved){Move-Item -LiteralPath (Join-Path $root 'vendor') -Destination (Join-Path $next 'vendor')}
 if($oldMoved){Move-Item -LiteralPath (Join-Path $backup 'vendor') -Destination (Join-Path $root 'vendor')}
 Equal $before (Inventory (Join-Path $root 'vendor'))
 if((Sha (Join-Path $root 'composer.lock')) -cne $oldLock){throw 'PI_SEC_ROLLBACK_LOCK_HOLD'}
 Mark 'ROLLED_BACK'
 throw $reason
}
