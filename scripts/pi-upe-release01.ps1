#requires -Version 5.1
[CmdletBinding()]
param([switch]$Apply,[switch]$SelfTest)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
$repo='C:\Users\fajar\.codex\worktrees\pi-r87-lean-runtime\PI_GITHUB_BRIDGE_20261108'
$root='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
$commit='e5b5e8e9678842cf9ce521031eeaa23c845ff939'
$base='http://127.0.0.1:8820'
$git=(Get-Command git.exe).Source
$files=[ordered]@{
 'pi-auth-shell.js'=@('9d4f56126d56cefe3449ea076de16d55d9a73197','fecef7efe1726dc7ca5c8f30a5e1325e4fe42155')
 'pi-ia-r69e.js'=@('d8a22954ee5e99e2a07a09ffd0f95fd221e277f0','fbb15b49f0c05a602d2949a4795a1f44d104a415')
 'pi-ia-r69e.css'=@('642b11986ed13794ec24b003765e6a42b578b273','4d26dea96eaa5f65ab8088d6dbf2603ab78daf38')
 'planner-workflow-r108.js'=@('3f9a09b30d945ec4fd5a410d6ecbdcf2648c00de','7a846efc3beedce9f7f240b9c929fb3046ab7035')
 'native-annex-r106.js'=@('5f5861de3514aed727ace6071589f012a104f499','bb33154992ff5a917f19f612b3817fd0adff3f00')
 'development-case-r85.js'=@('f3d4bebe34ee9c6bde1e4c2dd3db1e408da4f5f8','2aa4cd7ca93d95897bc20464ea5fcad097494490')
 'development-case-r85.css'=@('8ae4b891bc5c6b71b89dad5ea8ac36170e519a7c','0020028cf7e5f898f3e3049dd5dbe305c2b0a3fd')
}
$ownerRaw=@{
 'pi-ia-r69e.js'='a76e25905a307943317c515b6c263b94f89afa64'
 'pi-ia-r69e.css'='cfa9854e253a6d25863b3d9d8597b978ddbf2118'
 'planner-workflow-r108.js'='df1873cc13aa0739f80d556b70b253a483630a04'
 'native-annex-r106.js'='905b654a887502d39911daeeef3add2e11bfc51e'
 'development-case-r85.js'='5275077a1ac2b876c33a44e35ecf02546e174f07'
}
function SafePath($p){
 while($p){
  $i=Get-Item -LiteralPath $p -Force
  if($i.Attributes -band [IO.FileAttributes]::ReparsePoint){throw "PI_UPE_REPARSE_HOLD:$p"}
  $parent=Split-Path $p -Parent
  if($parent -eq $p){break};$p=$parent
 }
}
function Blob($p){
 $h=(& $git hash-object --no-filters -- $p).Trim()
 if($LASTEXITCODE -ne 0){throw 'PI_UPE_HASH_HOLD'}
 return $h
}
function ExportBlob($object,$target){
 $info=New-Object Diagnostics.ProcessStartInfo
 $info.FileName=$git;$info.Arguments=('-C "{0}" show "{1}"' -f $repo,$object)
 $info.UseShellExecute=$false;$info.RedirectStandardOutput=$true;$info.CreateNoWindow=$true
 $p=[Diagnostics.Process]::Start($info);$s=[IO.File]::Create($target)
 try{$p.StandardOutput.BaseStream.CopyTo($s);$p.WaitForExit();if($p.ExitCode -ne 0){throw 'PI_UPE_EXPORT_HOLD'}}
 finally{$s.Dispose();$p.Dispose()}
}
function ReplaceAsset($source,$target){
 $next=Join-Path (Split-Path $target -Parent) ('.'+[IO.Path]::GetFileName($target)+'.'+[guid]::NewGuid().ToString('N')+'.tmp')
 try{
  Copy-Item -LiteralPath $source -Destination $next
  # Windows PowerShell 5.1 may bind a null string argument as an empty
  # path. Use a real same-directory backup path for the atomic replacement.
  $swapBackup=$next+'.previous'
  [IO.File]::Replace($next,$target,$swapBackup)
  # The protected transaction backup remains authoritative. The additional
  # swap backup is retained if cleanup fails; do not misreport replacement.
  try{Remove-Item -LiteralPath $swapBackup -ErrorAction Stop}catch{Write-Warning "PI_UPE_SWAP_BACKUP_RETAINED:$swapBackup"}
 }finally{if(Test-Path -LiteralPath $next){Remove-Item -LiteralPath $next}}
}
function RestoreAssets($changed,$public,$backup,$original,$files){
 $issues=New-Object 'System.Collections.Generic.List[string]'
 foreach($n in $changed){
  try{
   $target=Join-Path $public $n
   $old=Join-Path $backup $n
   if((Blob $old) -cne $original[$n]){throw "BACKUP_DRIFT:$n"}
   if((Blob $target) -cne $files[$n][1]){throw "CONCURRENT_DRIFT:$n"}
   ReplaceAsset $old $target
   if((Blob $target) -cne $original[$n]){throw "RESTORE_HASH:$n"}
  }catch{$issues.Add($_.Exception.Message)}
 }
 if($issues.Count){throw ('PI_UPE_ROLLBACK_HOLD:' + ($issues -join ';'))}
}
if($SelfTest){
 if($Apply){throw 'PI_UPE_TEST_AND_APPLY_MUTUALLY_EXCLUSIVE'}
 $test=Join-Path ([IO.Path]::GetTempPath()) ('PI_UPE_SELFTEST_'+[guid]::NewGuid().ToString('N'))
 New-Item -ItemType Directory -Path $test|Out-Null
 try{
  $public=Join-Path $test 'public';$backup=Join-Path $test 'backup';$candidate=Join-Path $test 'candidate'
  New-Item -ItemType Directory -Path $public,$backup,$candidate|Out-Null
  $pins=[ordered]@{};$original=@{}
  $utf8=New-Object Text.UTF8Encoding($false,$true)
  foreach($n in @('a.js','b.css','c.js')){
   [IO.File]::WriteAllText((Join-Path $public $n),('original '+$n+[char]13+[char]10),$utf8)
   [IO.File]::WriteAllText((Join-Path $candidate $n),('candidate '+$n+[char]10),$utf8)
   Copy-Item -LiteralPath (Join-Path $public $n) -Destination (Join-Path $backup $n)
   $original[$n]=Blob (Join-Path $public $n)
   $pins[$n]=@($original[$n],(Blob (Join-Path $candidate $n)))
  }
  foreach($count in @(1,2,3)){
   $changed=New-Object 'System.Collections.Generic.List[string]'
   foreach($n in (@($pins.Keys)|Select-Object -First $count)){
    ReplaceAsset (Join-Path $candidate $n) (Join-Path $public $n)
    if((Blob (Join-Path $public $n)) -cne $pins[$n][1]){throw 'TEST_REPLACE_HOLD'}
    $changed.Add($n)
   }
   RestoreAssets $changed $public $backup $original $pins
   foreach($n in $pins.Keys){if((Blob (Join-Path $public $n)) -cne $original[$n]){throw 'TEST_ROLLBACK_HOLD'}}
   Write-Host "PI_UPE_ROLLBACK_MATRIX_CASE=$count PASS"
  }
  Write-Output 'PI_UPE_ROLLBACK_MATRIX=3/3_PASS'
 }finally{Remove-Item -LiteralPath $test -Recurse -Force}
 return
}
SafePath $root;SafePath $repo;SafePath (Join-Path $root 'public')
$remote=(& $git -C $repo remote get-url origin).Trim()
if($remote -cnotin @('https://github.com/fajarnurmanto-source/planning-intelligence','https://github.com/fajarnurmanto-source/planning-intelligence.git','git@github.com:fajarnurmanto-source/planning-intelligence.git')){throw 'PI_UPE_REMOTE_HOLD'}
$lock=Join-Path $root 'composer.lock'
if((Get-FileHash -LiteralPath $lock -Algorithm SHA256).Hash -ine '765234ec24730ef195e6169b3679ebf0b45d5a73dd9354de430894dd53b3cddc'){throw 'PI_UPE_SECURITY_LOCK_HOLD'}
$node=(Get-Command node.exe -ErrorAction Stop).Source
$original=@{}
foreach($n in $files.Keys){
 $target=Join-Path $root ('public\'+$n);SafePath $target
 $original[$n]=Blob $target
 if($original[$n] -cnotin $files[$n]){
  if(-not $ownerRaw.ContainsKey($n) -or $original[$n] -cne $ownerRaw[$n]){throw "PI_UPE_BASELINE_DRIFT:$n"}
  $tmp=[IO.Path]::GetTempFileName()
  try{
   $utf8=New-Object Text.UTF8Encoding($false,$true)
   $bytes=[IO.File]::ReadAllBytes($target)
   $text=$utf8.GetString($bytes)
   [IO.File]::WriteAllText($tmp,$text.Replace([string][char]13+[char]10,[string][char]10),$utf8)
   if((Blob $tmp) -cne $files[$n][0]){throw "PI_UPE_NORMALIZED_BASELINE_HOLD:$n"}
  }finally{Remove-Item -LiteralPath $tmp}
  Write-Host "PI_UPE_CRLF_RECONCILED=$n"
 }
 Write-Host "PI_UPE_BASELINE_VERIFIED=$n"
}
& $git -C $repo -c core.hooksPath=NUL -c fetch.recurseSubmodules=false fetch --no-tags --no-recurse-submodules origin $commit
if($LASTEXITCODE -ne 0){throw 'PI_UPE_FETCH_HOLD'}
$txn=Join-Path (Split-Path $root -Parent) ('PI_UPE_RELEASE01_'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $txn|Out-Null
$backup=Join-Path $txn 'backup';$candidate=Join-Path $txn 'candidate';$live=Join-Path $txn 'http'
New-Item -ItemType Directory -Path $backup,$candidate,$live|Out-Null
foreach($n in $files.Keys){
 $target=Join-Path $root ('public\'+$n);$c=Join-Path $candidate $n
 ExportBlob ($commit+':laravel/public/'+$n) $c
 if((Blob $c) -cne $files[$n][1]){throw "PI_UPE_CANDIDATE_HASH_HOLD:$n"}
 if($n.EndsWith('.js')){& $node --check $c;if($LASTEXITCODE -ne 0){throw "PI_UPE_SYNTAX_HOLD:$n"}}
 Copy-Item -LiteralPath $target -Destination (Join-Path $backup $n)
 if((Blob (Join-Path $backup $n)) -cne $original[$n]){throw 'PI_UPE_BACKUP_HASH_HOLD'}
}
Write-Host 'PI_UPE_PREFLIGHT=PASS'
Write-Host "PI_UPE_BACKUP=$backup"
if(-not $Apply){Write-Output 'PI_UPE_RUNTIME_CHANGE=NONE';return}
$journal=Join-Path $txn 'journal.txt'
[IO.File]::WriteAllText((Join-Path $txn 'baseline.json'),($original|ConvertTo-Json))
$changed=New-Object 'System.Collections.Generic.List[string]'
try{
 foreach($n in $files.Keys){
  $target=Join-Path $root ('public\'+$n)
  if((Blob $target) -cne $original[$n]){throw "PI_UPE_CONCURRENT_DRIFT:$n"}
  if($original[$n] -ceq $files[$n][1]){continue}
  [IO.File]::AppendAllText($journal,"REPLACE $n"+[Environment]::NewLine)
  ReplaceAsset (Join-Path $candidate $n) $target
  $changed.Add($n)
 }
 foreach($n in $files.Keys){
  if((Blob (Join-Path $root ('public\'+$n))) -cne $files[$n][1]){throw "PI_UPE_DISK_HOLD:$n"}
  $download=Join-Path $live $n
  Invoke-WebRequest -Uri ($base+'/'+$n+'?v='+$commit) -UseBasicParsing -Headers @{'Cache-Control'='no-cache'} -TimeoutSec 20 -OutFile $download
  if((Blob $download) -cne $files[$n][1]){throw "PI_UPE_HTTP_ASSET_HOLD:$n"}
  Write-Host "PI_UPE_LIVE_ASSET_VERIFIED=$n"
 }
 $login=Invoke-WebRequest -Uri "$base/login.html" -UseBasicParsing -TimeoutSec 15
 if($login.StatusCode -ne 200){throw 'PI_UPE_LOGIN_HOLD'}
 if((Get-FileHash -LiteralPath $lock -Algorithm SHA256).Hash -ine '765234ec24730ef195e6169b3679ebf0b45d5a73dd9354de430894dd53b3cddc'){throw 'PI_UPE_SECURITY_LOCK_DRIFT'}
 [IO.File]::AppendAllText($journal,"COMMITTED"+[Environment]::NewLine)
 Write-Output 'PI_UPE_RUNTIME_ASSETS=7/7_PASS'
 Write-Output 'PI_UPE_LOGIN_HTTP=200'
 Write-Output 'PI_UPE_SECURITY_LOCK=UNCHANGED'
 Write-Output 'PI_UPE_DEPLOYMENT=PASS'
}catch{
 $reason=$_.Exception.Message
 RestoreAssets $changed (Join-Path $root 'public') $backup $original $files
 [IO.File]::AppendAllText($journal,"ROLLED_BACK"+[Environment]::NewLine)
 Write-Host 'PI_UPE_ROLLBACK=PASS'
 throw $reason
}
