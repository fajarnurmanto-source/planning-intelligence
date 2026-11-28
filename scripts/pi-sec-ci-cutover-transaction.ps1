#requires -Version 5.1
# Disposable cutover transaction test. No owner runtime operation is exposed.
[CmdletBinding()]
param(
 [Parameter(Mandatory=$true)][string]$FixtureRoot,
 [Parameter(Mandatory=$true)][string]$StageApp,
 [ValidateRange(0,3)][int]$InjectFailureAfter=0
)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_SEC_CI_ONLY_HOLD'}
$tmp=[IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')
$fixture=[IO.Path]::GetFullPath($FixtureRoot).TrimEnd('\')
$StageApp=[IO.Path]::GetFullPath($StageApp).TrimEnd('\')
if(-not $fixture.StartsWith($tmp+'\',[StringComparison]::OrdinalIgnoreCase) -or -not $StageApp.StartsWith($fixture+'\staging\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_SEC_CUTOVER_SCOPE_HOLD'}
$root=Join-Path $fixture 'laravel'
function Inventory($root){
 $map=@{}
 $q=New-Object 'System.Collections.Generic.Queue[string]'
 $q.Enqueue($root)
 while($q.Count){
  $dir=$q.Dequeue()
  $obj=Get-Item -LiteralPath $dir -Force
  if($obj.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
  foreach($f in Get-ChildItem -LiteralPath $dir -Force){
   if($f.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
   if($f.PSIsContainer){$q.Enqueue($f.FullName)}
   else{$map[$f.FullName.Substring($root.Length+1).Replace('\','/')]=(Get-FileHash -LiteralPath $f.FullName -Algorithm SHA256).Hash}
  }
 }
 return ,$map
}
function Assert-Equal($a,$b){
 if($a.Count -ne $b.Count){throw 'PI_SEC_CUTOVER_COUNT_HOLD'}
 foreach($k in $a.Keys){if(-not $b.ContainsKey($k) -or $a[$k] -cne $b[$k]){throw "PI_SEC_CUTOVER_DRIFT:$k"}}
}
# Copy only a fixture; no production credentials or DB.
$test=Join-Path $fixture ('transaction-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $test|Out-Null
$live=Join-Path $test 'live'
New-Item -ItemType Directory -Path $live|Out-Null
foreach($n in @('vendor','composer.lock','composer.json')){
 Copy-Item -LiteralPath (Join-Path $root $n) -Destination (Join-Path $live $n) -Recurse
}
[IO.File]::WriteAllText((Join-Path $live '.env'),'SYNTHETIC_ONLY')
[IO.File]::WriteAllText((Join-Path $live 'database.fixture'),'DO_NOT_CHANGE')
$before=Inventory $live
$stagedVendor=Inventory (Join-Path $StageApp 'vendor')
$stagedLock=(Get-FileHash -LiteralPath (Join-Path $StageApp 'composer.lock') -Algorithm SHA256).Hash
if($stagedLock -ine '765234ec24730ef195e6169b3679ebf0b45d5a73dd9354de430894dd53b3cddc'){throw 'PI_SEC_STAGE_LOCK_HOLD'}
$next=Join-Path $test 'next'
$backup=Join-Path $test 'backup'
New-Item -ItemType Directory -Path $next,$backup|Out-Null
Copy-Item -LiteralPath (Join-Path $StageApp 'vendor') -Destination (Join-Path $next 'vendor') -Recurse
Copy-Item -LiteralPath (Join-Path $StageApp 'composer.lock') -Destination (Join-Path $next 'composer.lock')
Assert-Equal $stagedVendor (Inventory (Join-Path $next 'vendor'))
$journal=Join-Path $test 'journal.txt'
function Mark($s){[IO.File]::AppendAllText($journal,$s+[Environment]::NewLine)}
$oldMoved=$false;$newMoved=$false;$lockMoved=$false;$lockNew=$false
try{
 Mark 'PREPARED'
 Move-Item -LiteralPath (Join-Path $live 'vendor') -Destination (Join-Path $backup 'vendor')
 $oldMoved=$true;Mark 'OLD_VENDOR_BACKED_UP'
 if($InjectFailureAfter -eq 1){throw 'PI_SEC_TEST_INJECTED_FAILURE'}
 Move-Item -LiteralPath (Join-Path $next 'vendor') -Destination (Join-Path $live 'vendor')
 $newMoved=$true;Mark 'NEW_VENDOR_ACTIVE'
 if($InjectFailureAfter -eq 2){throw 'PI_SEC_TEST_INJECTED_FAILURE'}
 Move-Item -LiteralPath (Join-Path $live 'composer.lock') -Destination (Join-Path $backup 'composer.lock')
 $lockMoved=$true
 Move-Item -LiteralPath (Join-Path $next 'composer.lock') -Destination (Join-Path $live 'composer.lock')
 $lockNew=$true;Mark 'NEW_LOCK_ACTIVE'
 if($InjectFailureAfter -eq 3){throw 'PI_SEC_TEST_INJECTED_FAILURE'}
 Assert-Equal $stagedVendor (Inventory (Join-Path $live 'vendor'))
 $now=Inventory $live
 foreach($k in @('composer.json','.env','database.fixture')){if($now[$k] -cne $before[$k]){throw 'PI_SEC_PROTECTED_DRIFT'}}
 if($now['composer.lock'] -cne $stagedLock){throw 'PI_SEC_APPLIED_LOCK_HOLD'}
 Mark 'COMMITTED'
 Write-Output 'PI_SEC_FIXTURE_CUTOVER=PASS'
}catch{
 $reason=$_.Exception.Message
 if($lockNew){Move-Item -LiteralPath (Join-Path $live 'composer.lock') -Destination (Join-Path $next 'composer.lock')}
 if($lockMoved){Move-Item -LiteralPath (Join-Path $backup 'composer.lock') -Destination (Join-Path $live 'composer.lock')}
 if($newMoved){Move-Item -LiteralPath (Join-Path $live 'vendor') -Destination (Join-Path $next 'vendor')}
 if($oldMoved){Move-Item -LiteralPath (Join-Path $backup 'vendor') -Destination (Join-Path $live 'vendor')}
 Assert-Equal $before (Inventory $live)
 Mark 'ROLLED_BACK'
 if($reason -cne 'PI_SEC_TEST_INJECTED_FAILURE'){throw}
 Write-Output "PI_SEC_FIXTURE_ROLLBACK_$InjectFailureAfter=PASS"
}
