#requires -Version 5.1
[CmdletBinding()]
param(
 [Parameter(Mandatory=$true)][string]$Payload,
 [string]$StageParent='D:\Research\PlanningIntelligence\PI_SECURITY_STAGING',
 [string]$CiFixtureRoot=''
)
Set-StrictMode -Version 2
$ErrorActionPreference='Stop'
$root='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
$ci=$CiFixtureRoot -ne ''
if($ci){
 if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_SEC_CI_FIXTURE_FORBIDDEN'}
 $tmp=[IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\')
 $fixture=[IO.Path]::GetFullPath($CiFixtureRoot).TrimEnd('\')
 if(-not $fixture.StartsWith($tmp+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_SEC_CI_SCOPE_HOLD'}
 $root=Join-Path $fixture 'laravel'
 $StageParent=Join-Path $fixture 'staging'
}
$outer='9a49351acd489142e11eea547687523772ebd7925b461866540baaaba0a7635f'
$pins=[ordered]@{
 'composer.lock'='765234ec24730ef195e6169b3679ebf0b45d5a73dd9354de430894dd53b3cddc'
 'http-foundation.zip'='9db90649b827c6e38cb4f74cb8f2418126bd610e65e3a9cdf5f629ccb4af63cf'
 'http-kernel.zip'='f529a9939f1600c3e3a194c6ecc0af4b599887ad409b9efe49c4ec02265b0626'
 'mailer.zip'='0341c9342db65e3bee71657d6a9776e189602909cd2f01966789986e56426e3c'
 'routing.zip'='7103fc078dfe90c7ddcd7d495ade384e601736daa91fd7928596799787657fef'
}
$names=@('http-foundation','http-kernel','mailer','routing')
function Sha($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Assert-NoReparse($p){
 $item=Get-Item -LiteralPath $p -Force
 if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
}
function Inventory($p){
 Assert-NoReparse $p
 $map=@{}
 $queue=New-Object 'System.Collections.Generic.Queue[string]'
 $queue.Enqueue($p)
 while($queue.Count){
  $dir=$queue.Dequeue()
  foreach($item in Get-ChildItem -LiteralPath $dir -Force){
   if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_SEC_REPARSE_HOLD'}
   if($item.PSIsContainer){$queue.Enqueue($item.FullName)}
   else{$rel=$item.FullName.Substring($p.Length+1).Replace('\','/');$map[$rel]=Sha $item.FullName}
  }
 }
 return ,$map
}
function Assert-Map($a,$b){
 if($a.Count -ne $b.Count){throw 'PI_SEC_FILE_COUNT_DRIFT'}
 foreach($k in $a.Keys){if(-not $b.ContainsKey($k) -or $a[$k] -cne $b[$k]){throw "PI_SEC_FILE_DRIFT:$k"}}
}
function Expand-PinnedZip($zip,$target,[bool]$strip){
 Add-Type -AssemblyName System.IO.Compression.FileSystem
 $z=[IO.Compression.ZipFile]::OpenRead($zip)
 try{
  $seen=@{};$roots=@{};$total=[long]0
  foreach($e in $z.Entries){
   $n=$e.FullName
   if($n -match '(^/|\\|:|(^|/)\.\.?(/|$))'){throw 'PI_SEC_UNSAFE_ZIP_PATH'}
   $parts=$n.Split('/')
   if($strip){$roots[$parts[0]]=1}
   if($n.EndsWith('/')){continue}
   if($strip){if($parts.Count -lt 2){throw 'PI_SEC_ZIP_ROOT_HOLD'};$n=($parts[1..($parts.Count-1)] -join '/')}
   if($n -match '(^|/)(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|/|$)' -or $n -match '[<>|?*"]' -or $seen.ContainsKey($n)){throw 'PI_SEC_ZIP_NAME_HOLD'}
   $seen[$n]=1;$total+=$e.Length
   if($total -gt 100000000 -or $seen.Count -gt 20000){throw 'PI_SEC_ZIP_BOUND_HOLD'}
   $dest=[IO.Path]::GetFullPath((Join-Path $target $n))
   if(-not $dest.StartsWith($target+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_SEC_ZIP_ESCAPE_HOLD'}
   New-Item -ItemType Directory -Path (Split-Path $dest -Parent) -Force|Out-Null
   [IO.Compression.ZipFileExtensions]::ExtractToFile($e,$dest,$false)
  }
  if($strip -and $roots.Count -ne 1){throw 'PI_SEC_ZIP_ROOT_HOLD'}
 }finally{$z.Dispose()}
}
if((Sha $Payload) -cne $outer){throw 'PI_SEC_PAYLOAD_HASH_HOLD'}
$StageParent=[IO.Path]::GetFullPath($StageParent).TrimEnd('\')
if(-not $ci -and $StageParent -ine 'D:\Research\PlanningIntelligence\PI_SECURITY_STAGING'){throw 'PI_SEC_STAGE_SCOPE_HOLD'}
$ancestor=$root
while($ancestor){Assert-NoReparse $ancestor;$parent=Split-Path $ancestor -Parent;if($parent -eq $ancestor){break};$ancestor=$parent}
foreach($p in @($root,(Join-Path $root 'vendor'),(Join-Path $root 'vendor\composer'),(Join-Path $root 'vendor\symfony'))){Assert-NoReparse $p}
$base=Get-Content -LiteralPath (Join-Path $root 'composer.lock') -Raw|ConvertFrom-Json
$stage=Join-Path $StageParent ([guid]::NewGuid().ToString('N'))
if(Test-Path -LiteralPath $StageParent){Assert-NoReparse $StageParent}
New-Item -ItemType Directory -Path $stage -Force|Out-Null
Assert-NoReparse $StageParent
Assert-NoReparse $stage
$payloadDir=Join-Path $stage 'payload'
New-Item -ItemType Directory -Path $payloadDir|Out-Null
Expand-PinnedZip $Payload $payloadDir $false
foreach($n in $pins.Keys){if((Sha (Join-Path $payloadDir $n)) -cne $pins[$n]){throw "PI_SEC_INNER_HASH_HOLD:$n"}}
$new=Get-Content -LiteralPath (Join-Path $payloadDir 'composer.lock') -Raw|ConvertFrom-Json
$a=@($base.packages)+@($base.'packages-dev')
$b=@($new.packages)+@($new.'packages-dev')
if($a.Count -ne 119 -or $b.Count -ne 119){throw 'PI_SEC_LOCK_COUNT_HOLD'}
$targets=@($names|ForEach-Object {'symfony/'+$_})
foreach($p in $a){
 $q=@($b|Where-Object {$_.name -ceq $p.name})
 if($q.Count -ne 1){throw 'PI_SEC_LOCK_IDENTITY_HOLD'}
 if($targets -cnotcontains $p.name){
  if(($p|ConvertTo-Json -Depth 40 -Compress) -cne ($q[0]|ConvertTo-Json -Depth 40 -Compress)){throw "PI_SEC_UNRELATED_LOCK_DRIFT:$($p.name)"}
 }elseif($q[0].version -cne 'v8.1.12' -or $p.version -cnotin @('v8.1.10','v8.1.11','v8.1.12')){throw 'PI_SEC_TARGET_VERSION_HOLD'}
}
$oldInventory=Inventory (Join-Path $root 'vendor')
foreach($n in $names){
 $target=Join-Path $stage ('packages\'+$n)
 New-Item -ItemType Directory -Path $target -Force|Out-Null
 Expand-PinnedZip (Join-Path $payloadDir ($n+'.zip')) $target $true
 $files=Inventory $target
 $expected=@{'http-foundation'=120;'http-kernel'=182;'mailer'=68;'routing'=79}[$n]
 if($files.Count -ne $expected){throw "PI_SEC_EXTRACTED_FILE_COUNT_HOLD:$n"}
 Write-Output "PI_SEC_STAGED_PACKAGE=${n}:$($files.Count)"
}
Assert-Map $oldInventory (Inventory (Join-Path $root 'vendor'))
Write-Output "PI_SEC_STAGE=$stage"
Write-Output 'PI_SEC_STAGE_PAYLOAD=PASS'
Write-Output 'PI_SEC_RUNTIME_VENDOR_UNCHANGED=PASS'
Write-Output 'PI_SEC_DEPLOYMENT=NOT_PERFORMED'
