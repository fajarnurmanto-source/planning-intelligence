#requires -Version 5.1
<#
Provider-side Windows operations; never called from a tenant HTTP request.
Default Drill provisions a DPAPI CurrentUser credential without prompting.
BackupTenant is called by the PI archive-lock bridge after explicit activation.
No owner .env, DB, launcher, global PATH, prune, or scheduled-task mutation.
#>
[CmdletBinding()]
param(
 [ValidateSet('Drill','BackupTenant')][string]$Mode='Drill',
 [string]$TenantRoot,
 [string]$RecoveryCertificate,
 [ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$RecoveryCertificateSha256,
 [string]$CiFixtureRoot
)
Set-StrictMode -Version 2.0
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
if($env:OS -ne 'Windows_NT'){throw 'PI_RESTIC_WINDOWS_REQUIRED'}
$ops='D:\Research\PlanningIntelligence\PI_OPERATIONS'
$package='D:\Research\PlanningIntelligence\PI_WORKER_20261206-221041'
$private='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel\storage\app\private'
$ci=$CiFixtureRoot -ne ''
if($ci){
 if($env:GITHUB_ACTIONS -cne 'true' -or -not $env:RUNNER_TEMP){throw 'PI_RESTIC_CI_SCOPE_HOLD'}
 $root=[IO.Path]::GetFullPath($CiFixtureRoot).TrimEnd('\','/')
 $tmp=[IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\','/')
 if(-not $root.StartsWith($tmp+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'PI_RESTIC_CI_SCOPE_HOLD'}
 $ops=Join-Path $root 'operations';$package=Join-Path $root 'package';$private=Join-Path $root 'private'
}
$exe=Join-Path $ops 'tools\restic\restic_0.20.0_windows_amd64.exe'
$repository=Join-Path $ops 'restic-repository'
$vault=Join-Path $ops 'restic-current-user.dpapi'
$binding=Join-Path $ops 'restic-repository-binding.json'
$escrow=Join-Path $ops 'restic-recovery.cms'
$lockPath=Join-Path $ops '.restic-operation.lock'
$pin='2683EB2B061F11568B9132AC0242F183BA4B3A0ED7630F1186A57E889C82A0E2'
$samplePin='BA65A1F5700187720A7F0712C1AD072168ED61DD81FA42B091410416C124C3CF'
$limit=[long]40GB
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$allowed=@($sid,'S-1-5-18','S-1-5-32-544')
function Safe-Path([string]$p){
 $p=[IO.Path]::GetFullPath($p)
 while($p){
  $item=Get-Item -LiteralPath $p -Force
  if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'PI_RESTIC_REPARSE_HOLD'}
  $parent=Split-Path $p -Parent
  if(-not $parent -or $parent -eq $p){break};$p=$parent
 }
}
function Assert-Private([string]$p,[bool]$protected){
 Safe-Path $p
 $acl=Get-Acl -LiteralPath $p
 if($protected -and -not $acl.AreAccessRulesProtected){throw 'PI_RESTIC_ACL_INHERITANCE_HOLD'}
 foreach($r in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
  if($r.AccessControlType -eq 'Allow' -and $allowed -notcontains $r.IdentityReference.Value){throw 'PI_RESTIC_ACL_PRINCIPAL_HOLD'}
 }
}
function Write-New([string]$p,[string]$content){
 if(Test-Path -LiteralPath $p){throw 'PI_RESTIC_IMMUTABLE_RECORD_EXISTS'}
 $stage=$p+'.stage-'+[guid]::NewGuid().ToString('N')
 $bytes=[Text.Encoding]::UTF8.GetBytes($content)
 $stream=[IO.File]::Open($stage,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
 try{$stream.Write($bytes,0,$bytes.Length);$stream.Flush($true)}finally{$stream.Dispose()}
 [IO.File]::Move($stage,$p)
}
function Invoke-Restic([string[]]$Arguments){
 # Output only when caller explicitly captures it; no command line password.
 $result=@(& $exe -r $repository --no-cache @Arguments)
 if($LASTEXITCODE -ne 0){throw "PI_RESTIC_COMMAND_HOLD:$LASTEXITCODE"}
 return $result
}
function Inventory([string]$root,[bool]$hashFiles,[bool]$excludeLocks=$false){
 Safe-Path $root
 $queue=New-Object 'System.Collections.Generic.Queue[string]'
 $queue.Enqueue($root);$rows=New-Object 'System.Collections.Generic.List[object]';$total=[long]0;$count=0
 while($queue.Count){
  foreach($f in Get-ChildItem -LiteralPath ($queue.Dequeue()) -Force){
   if(++$count -gt 50000 -or ($f.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'PI_RESTIC_INVENTORY_HOLD'}
   if($f.PSIsContainer){$queue.Enqueue($f.FullName);continue}
   # Only empty process mutex files are excluded, never durable retry JSON.
   if($excludeLocks -and ($f.Name -ceq '.capacity.lock' -or $f.Name -cmatch '^\.continuation-[a-f0-9]{64}\.json\.lock
   if($total -gt $limit){throw 'PI_RESTIC_CAPACITY_HOLD'}
   if($hashFiles){$rows.Add([pscustomobject]@{Path=$f.FullName.Substring($root.Length+1);Bytes=$f.Length;SHA256=(Get-FileHash -LiteralPath $f.FullName -Algorithm SHA256).Hash})}
  }
 }
 [pscustomobject]@{bytes=$total;rows=@($rows|Sort-Object Path);entries=$count}
}
function Assert-Equal($before,$after){
 if($before.bytes -ne $after.bytes -or $before.rows.Count -ne $after.rows.Count -or
    ($before.rows.Count -gt 0 -and @(Compare-Object $before.rows $after.rows -Property Path,Bytes,SHA256).Count -ne 0)){throw 'PI_RESTIC_RESTORE_HASH_HOLD'}
}
function Backup([string]$parent,[string]$leaf,[string]$tag){
 Push-Location -LiteralPath $parent
 try{
  $arguments=@('backup',$leaf,'--tag',$tag,'--json')
  if($tag -eq 'PI-TENANT-ARCHIVE'){$arguments+=@('--exclude','.capacity.lock','--exclude','.continuation-*.json.lock')}
  $lines=@(Invoke-Restic $arguments)
 }finally{Pop-Location}
 $summary=@($lines|ForEach-Object {$_|ConvertFrom-Json}|Where-Object {$_.message_type -eq 'summary'})
 if($summary.Count -ne 1 -or $summary[0].snapshot_id -notmatch '^[a-f0-9]{8,64}$'){throw 'PI_RESTIC_SNAPSHOT_HOLD'}
 return $summary[0].snapshot_id
}
function Assert-Headroom([long]$sourceBytes,[bool]$restore){
 $used=(Inventory $repository $false).bytes
 # Conservative local admission; not a kernel quota. No auto deletion.
 $reserve=$sourceBytes+[long]64MB
 if($used+$reserve -gt $limit){throw 'PI_RESTIC_REPOSITORY_BUDGET_HOLD'}
 $drive=New-Object IO.DriveInfo ([IO.Path]::GetPathRoot($ops))
 if($drive.AvailableFreeSpace -lt ($reserve+$sourceBytes*[int]$restore+[long]1GB)){throw 'PI_RESTIC_VOLUME_HEADROOM_HOLD'}
}
Assert-Private $ops $true;Assert-Private $repository $true
Safe-Path $exe
if((Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash -cne $pin){throw 'PI_RESTIC_BINARY_PIN_HOLD'}
if(Test-Path -LiteralPath $lockPath){Safe-Path $lockPath}
$lock=[IO.File]::Open($lockPath,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$names=@('RESTIC_PASSWORD','RESTIC_PASSWORD_FILE','RESTIC_PASSWORD_COMMAND','RESTIC_REPOSITORY','RESTIC_REPOSITORY_FILE')
$old=@{};$ptr=[IntPtr]::Zero;$secret=$null
try{
 foreach($n in $names){$old[$n]=[Environment]::GetEnvironmentVariable($n,'Process');[Environment]::SetEnvironmentVariable($n,$null,'Process')}
 $hasRepo=Test-Path -LiteralPath (Join-Path $repository 'config')
 if($hasRepo){Safe-Path (Join-Path $repository 'config')}
 if(Test-Path -LiteralPath $binding){
  Assert-Private $binding $false
  $b=Get-Content -LiteralPath $binding -Raw|ConvertFrom-Json
  if(-not $hasRepo -or $b.config_sha256 -cne (Get-FileHash -LiteralPath (Join-Path $repository 'config') -Algorithm SHA256).Hash -or -not (Test-Path -LiteralPath $vault) -or $b.vault_sha256 -cne (Get-FileHash -LiteralPath $vault -Algorithm SHA256).Hash){throw 'PI_RESTIC_REPOSITORY_BINDING_HOLD'}
 }
 if(Test-Path -LiteralPath $vault){
  Assert-Private $vault $false
  if((Get-Item -LiteralPath $vault).Length -gt 65536){throw 'PI_RESTIC_VAULT_SIZE_HOLD'}
  try{$secret=ConvertTo-SecureString (Get-Content -LiteralPath $vault -Raw).Trim()}catch{throw 'PI_RESTIC_DPAPI_IDENTITY_HOLD'}
 }else{
  if($Mode -ne 'Drill'){throw 'PI_RESTIC_PROVIDER_NOT_PROVISIONED_HOLD'}
  if($hasRepo -or @(Get-ChildItem -LiteralPath $repository -Force).Count -ne 0){throw 'PI_RESTIC_EXISTING_REPOSITORY_CREDENTIAL_HOLD'}
  $random=New-Object byte[] 32;$rng=[Security.Cryptography.RandomNumberGenerator]::Create()
  try{$rng.GetBytes($random);$secret=ConvertTo-SecureString ([Convert]::ToBase64String($random)) -AsPlainText -Force}
  finally{$rng.Dispose();[Array]::Clear($random,0,$random.Length)}
  Write-New $vault (ConvertFrom-SecureString $secret)
 }
 $ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
 $env:RESTIC_PASSWORD=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
 if($env:RESTIC_PASSWORD.Length -lt 32){throw 'PI_RESTIC_CREDENTIAL_CONTRACT_HOLD'}
 # Escrow is encrypted to an independently approved provider public cert.
 # Same-disk ciphertext alone does not close the independent recovery gate.
 if([bool]$RecoveryCertificate -ne [bool]$RecoveryCertificateSha256){throw 'PI_RESTIC_ESCROW_CERT_SCOPE_HOLD'}
 if($RecoveryCertificate){
  Safe-Path $RecoveryCertificate
  if((Get-FileHash -LiteralPath $RecoveryCertificate -Algorithm SHA256).Hash -ine $RecoveryCertificateSha256){throw 'PI_RESTIC_ESCROW_CERT_PIN_HOLD'}
  if(Test-Path -LiteralPath $escrow){throw 'PI_RESTIC_EXISTING_ESCROW_REVIEW_HOLD'}
  $cms=Protect-CmsMessage -To $RecoveryCertificate -Content $env:RESTIC_PASSWORD
  Write-New $escrow ($cms -join [Environment]::NewLine)
 }
 if(-not $hasRepo){
  if(@(Get-ChildItem -LiteralPath $repository -Force).Count -ne 0){throw 'PI_RESTIC_INCOMPLETE_INIT_HOLD'}
  $null=Invoke-Restic @('init')
 }
 # Verify access with the same durable credential on every invocation.
 $null=Invoke-Restic @('snapshots','--json')
 if(-not (Test-Path -LiteralPath $binding)){
  Write-New $binding (([ordered]@{config_sha256=(Get-FileHash -LiteralPath (Join-Path $repository 'config') -Algorithm SHA256).Hash;vault_sha256=(Get-FileHash -LiteralPath $vault -Algorithm SHA256).Hash}|ConvertTo-Json -Compress))
 }
 if($Mode -eq 'Drill'){
  $drill=Join-Path $ops ('AUTO_RECOVERY_DRILL_'+[guid]::NewGuid().ToString('N'))
  $source=Join-Path $drill 'evidence';$restore=Join-Path $drill 'restored'
  New-Item -ItemType Directory -Path $source,$restore|Out-Null
  $sample=Join-Path $package 'package\official.pdf';Safe-Path $sample
  if(-not $ci -and (Get-FileHash -LiteralPath $sample -Algorithm SHA256).Hash -cne $samplePin){throw 'PI_RESTIC_SAMPLE_PIN_HOLD'}
  foreach($pair in @(@($sample,'official.pdf'),@((Join-Path $package 'receipt\receipt.json'),'renderer-receipt.json'),@((Join-Path $ops 'receipts\clamav-scan.txt'),'clamav-scan.txt'),@((Join-Path $ops 'receipts\operational-tools.json'),'operational-tools.json'))){
   Safe-Path $pair[0];Copy-Item -LiteralPath $pair[0] -Destination (Join-Path $source $pair[1])
  }
  $before=Inventory $source $true
  if($before.rows.Count -ne 4){throw 'PI_RESTIC_DRILL_SCOPE_HOLD'}
  Assert-Headroom $before.bytes $true
  $snapshot=Backup $drill 'evidence' 'PI-OPERATIONAL-DRILL'
  $null=Invoke-Restic @('check','--read-data')
  $null=Invoke-Restic @('restore',$snapshot,'--target',$restore,'--verify')
  $dirs=@(Get-ChildItem -LiteralPath $restore -Directory -Recurse -Force|Where-Object {$_.Name -ceq 'evidence'})
  if($dirs.Count -eq 1){$restored=$dirs[0].FullName}
  elseif(Test-Path -LiteralPath (Join-Path $restore 'official.pdf')){$restored=$restore}
  else{throw 'PI_RESTIC_RESTORE_ROOT_HOLD'}
  Assert-Equal $before (Inventory $restored $true)
  $receipt=[ordered]@{state='PASS_LOCAL_ENCRYPTED_EXACT_RESTORE';snapshot=$snapshot;files=$before.rows.Count;bytes=$before.bytes;hash_parity='PASS';repository_check='PASS';scope=if($ci){'CI_SYNTHETIC'}else{'OWNER_REAL_SAMPLE'}}
 }else{
  # This mode is private, called only by the PHP capacity-lock bridge.
  # The bridge holds the existing tenant writer lock for the complete call.
  if(-not $TenantRoot){throw 'PI_RESTIC_TENANT_SCOPE_HOLD'}
  $p=[IO.Path]::GetFullPath($TenantRoot).TrimEnd('\','/')
  $parent=Join-Path $private 'document-evidence';$leaf=Split-Path $p -Leaf
  if((Split-Path $p -Parent) -ine $parent -or $leaf -cnotmatch '^[a-f0-9]{64}$'){throw 'PI_RESTIC_TENANT_SCOPE_HOLD'}
  Assert-Private $p $false
  $before=Inventory $p $true $true
  if(-not @($before.rows|Where-Object {$_.Path -ne '.capacity.lock'}).Count){throw 'PI_RESTIC_NO_ARCHIVE_EVIDENCE_HOLD'}
  Assert-Headroom $before.bytes $false
  $snapshot=Backup $parent $leaf 'PI-TENANT-ARCHIVE'
  Assert-Equal $before (Inventory $p $true $true)
  $null=Invoke-Restic @('check')
  $receipt=[ordered]@{state='TENANT_ARCHIVE_SNAPSHOT_OBSERVED';snapshot=$snapshot;files=$before.rows.Count;bytes=$before.bytes;source_inventory='STABLE_BEFORE_AFTER_EXCLUDING_EMPTY_PROCESS_MUTEXES';repository_check='PASS_METADATA';exact_snapshot_restore='NOT_RUN';scope='TENANT_ARCHIVE_ONLY_NOT_DB_OR_FULL_SYSTEM'}
 }
 $receipt.credential='DPAPI_CURRENT_USER_AUTOMATIC'
 $receipt.manual_password_input=$false
 $receipt.escrow=if(Test-Path -LiteralPath $escrow){'ENCRYPTED_LOCAL_ESCROW_EXISTS_OFF_DEVICE_CUSTODY_NOT_VERIFIED'}else{'PROVIDER_RECOVERY_CERTIFICATE_NOT_CONFIGURED'}
 $receipt.independent_dr='SAME_DISK_HOLD'
 $receipt.repository_budget='40_GIB_PRECHECK_NOT_OS_QUOTA'
 $receipt.production_admission='DENIED'
 $receipt.observed_at=[DateTime]::UtcNow.ToString('o')
 $receiptPath=Join-Path (Join-Path $ops 'receipts') ('restic-'+[guid]::NewGuid().ToString('N')+'.json')
 $json=$receipt|ConvertTo-Json -Depth 8
 Write-New $receiptPath $json
 Write-Output $json
}finally{
 if($ptr -ne [IntPtr]::Zero){[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)}
 if($null -ne $secret){$secret.Dispose()}
 foreach($n in $names){[Environment]::SetEnvironmentVariable($n,$old[$n],'Process')}
 $lock.Dispose()
}
)){
    if($f.Length -ne 0){throw 'PI_RESTIC_NONEMPTY_MUTEX_HOLD'};continue
   }
   $total+=[long]$f.Length
   if($total -gt $limit){throw 'PI_RESTIC_CAPACITY_HOLD'}
   if($hashFiles){$rows.Add([pscustomobject]@{Path=$f.FullName.Substring($root.Length+1);Bytes=$f.Length;SHA256=(Get-FileHash -LiteralPath $f.FullName -Algorithm SHA256).Hash})}
  }
 }
 [pscustomobject]@{bytes=$total;rows=@($rows|Sort-Object Path);entries=$count}
}
function Assert-Equal($before,$after){
 if($before.bytes -ne $after.bytes -or $before.rows.Count -ne $after.rows.Count -or
    ($before.rows.Count -gt 0 -and @(Compare-Object $before.rows $after.rows -Property Path,Bytes,SHA256).Count -ne 0)){throw 'PI_RESTIC_RESTORE_HASH_HOLD'}
}
function Backup([string]$parent,[string]$leaf,[string]$tag){
 Push-Location -LiteralPath $parent
 try{$lines=@(Invoke-Restic @('backup',$leaf,'--tag',$tag,'--json'))}finally{Pop-Location}
 $summary=@($lines|ForEach-Object {$_|ConvertFrom-Json}|Where-Object {$_.message_type -eq 'summary'})
 if($summary.Count -ne 1 -or $summary[0].snapshot_id -notmatch '^[a-f0-9]{8,64}$'){throw 'PI_RESTIC_SNAPSHOT_HOLD'}
 return $summary[0].snapshot_id
}
function Assert-Headroom([long]$sourceBytes,[bool]$restore){
 $used=(Inventory $repository $false).bytes
 # Conservative local admission; not a kernel quota. No auto deletion.
 $reserve=$sourceBytes+[long]64MB
 if($used+$reserve -gt $limit){throw 'PI_RESTIC_REPOSITORY_BUDGET_HOLD'}
 $drive=New-Object IO.DriveInfo ([IO.Path]::GetPathRoot($ops))
 if($drive.AvailableFreeSpace -lt ($reserve+$sourceBytes*[int]$restore+[long]1GB)){throw 'PI_RESTIC_VOLUME_HEADROOM_HOLD'}
}
Assert-Private $ops $true;Assert-Private $repository $true
Safe-Path $exe
if((Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash -cne $pin){throw 'PI_RESTIC_BINARY_PIN_HOLD'}
if(Test-Path -LiteralPath $lockPath){Safe-Path $lockPath}
$lock=[IO.File]::Open($lockPath,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
$names=@('RESTIC_PASSWORD','RESTIC_PASSWORD_FILE','RESTIC_PASSWORD_COMMAND','RESTIC_REPOSITORY','RESTIC_REPOSITORY_FILE')
$old=@{};$ptr=[IntPtr]::Zero;$secret=$null
try{
 foreach($n in $names){$old[$n]=[Environment]::GetEnvironmentVariable($n,'Process');[Environment]::SetEnvironmentVariable($n,$null,'Process')}
 $hasRepo=Test-Path -LiteralPath (Join-Path $repository 'config')
 if($hasRepo){Safe-Path (Join-Path $repository 'config')}
 if(Test-Path -LiteralPath $binding){
  Assert-Private $binding $false
  $b=Get-Content -LiteralPath $binding -Raw|ConvertFrom-Json
  if(-not $hasRepo -or $b.config_sha256 -cne (Get-FileHash -LiteralPath (Join-Path $repository 'config') -Algorithm SHA256).Hash -or -not (Test-Path -LiteralPath $vault) -or $b.vault_sha256 -cne (Get-FileHash -LiteralPath $vault -Algorithm SHA256).Hash){throw 'PI_RESTIC_REPOSITORY_BINDING_HOLD'}
 }
 if(Test-Path -LiteralPath $vault){
  Assert-Private $vault $false
  if((Get-Item -LiteralPath $vault).Length -gt 65536){throw 'PI_RESTIC_VAULT_SIZE_HOLD'}
  try{$secret=ConvertTo-SecureString (Get-Content -LiteralPath $vault -Raw).Trim()}catch{throw 'PI_RESTIC_DPAPI_IDENTITY_HOLD'}
 }else{
  if($Mode -ne 'Drill'){throw 'PI_RESTIC_PROVIDER_NOT_PROVISIONED_HOLD'}
  if($hasRepo -or @(Get-ChildItem -LiteralPath $repository -Force).Count -ne 0){throw 'PI_RESTIC_EXISTING_REPOSITORY_CREDENTIAL_HOLD'}
  $random=New-Object byte[] 32;$rng=[Security.Cryptography.RandomNumberGenerator]::Create()
  try{$rng.GetBytes($random);$secret=ConvertTo-SecureString ([Convert]::ToBase64String($random)) -AsPlainText -Force}
  finally{$rng.Dispose();[Array]::Clear($random,0,$random.Length)}
  Write-New $vault (ConvertFrom-SecureString $secret)
 }
 $ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
 $env:RESTIC_PASSWORD=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
 if($env:RESTIC_PASSWORD.Length -lt 32){throw 'PI_RESTIC_CREDENTIAL_CONTRACT_HOLD'}
 # Escrow is encrypted to an independently approved provider public cert.
 # Same-disk ciphertext alone does not close the independent recovery gate.
 if([bool]$RecoveryCertificate -ne [bool]$RecoveryCertificateSha256){throw 'PI_RESTIC_ESCROW_CERT_SCOPE_HOLD'}
 if($RecoveryCertificate){
  Safe-Path $RecoveryCertificate
  if((Get-FileHash -LiteralPath $RecoveryCertificate -Algorithm SHA256).Hash -ine $RecoveryCertificateSha256){throw 'PI_RESTIC_ESCROW_CERT_PIN_HOLD'}
  if(Test-Path -LiteralPath $escrow){throw 'PI_RESTIC_EXISTING_ESCROW_REVIEW_HOLD'}
  $cms=Protect-CmsMessage -To $RecoveryCertificate -Content $env:RESTIC_PASSWORD
  Write-New $escrow ($cms -join [Environment]::NewLine)
 }
 if(-not $hasRepo){
  if(@(Get-ChildItem -LiteralPath $repository -Force).Count -ne 0){throw 'PI_RESTIC_INCOMPLETE_INIT_HOLD'}
  $null=Invoke-Restic @('init')
 }
 # Verify access with the same durable credential on every invocation.
 $null=Invoke-Restic @('snapshots','--json')
 if(-not (Test-Path -LiteralPath $binding)){
  Write-New $binding (([ordered]@{config_sha256=(Get-FileHash -LiteralPath (Join-Path $repository 'config') -Algorithm SHA256).Hash;vault_sha256=(Get-FileHash -LiteralPath $vault -Algorithm SHA256).Hash}|ConvertTo-Json -Compress))
 }
 if($Mode -eq 'Drill'){
  $drill=Join-Path $ops ('AUTO_RECOVERY_DRILL_'+[guid]::NewGuid().ToString('N'))
  $source=Join-Path $drill 'evidence';$restore=Join-Path $drill 'restored'
  New-Item -ItemType Directory -Path $source,$restore|Out-Null
  $sample=Join-Path $package 'package\official.pdf';Safe-Path $sample
  if(-not $ci -and (Get-FileHash -LiteralPath $sample -Algorithm SHA256).Hash -cne $samplePin){throw 'PI_RESTIC_SAMPLE_PIN_HOLD'}
  foreach($pair in @(@($sample,'official.pdf'),@((Join-Path $package 'receipt\receipt.json'),'renderer-receipt.json'),@((Join-Path $ops 'receipts\clamav-scan.txt'),'clamav-scan.txt'),@((Join-Path $ops 'receipts\operational-tools.json'),'operational-tools.json'))){
   Safe-Path $pair[0];Copy-Item -LiteralPath $pair[0] -Destination (Join-Path $source $pair[1])
  }
  $before=Inventory $source $true
  if($before.rows.Count -ne 4){throw 'PI_RESTIC_DRILL_SCOPE_HOLD'}
  Assert-Headroom $before.bytes $true
  $snapshot=Backup $drill 'evidence' 'PI-OPERATIONAL-DRILL'
  $null=Invoke-Restic @('check','--read-data')
  $null=Invoke-Restic @('restore',$snapshot,'--target',$restore,'--verify')
  $dirs=@(Get-ChildItem -LiteralPath $restore -Directory -Recurse -Force|Where-Object {$_.Name -ceq 'evidence'})
  if($dirs.Count -eq 1){$restored=$dirs[0].FullName}
  elseif(Test-Path -LiteralPath (Join-Path $restore 'official.pdf')){$restored=$restore}
  else{throw 'PI_RESTIC_RESTORE_ROOT_HOLD'}
  Assert-Equal $before (Inventory $restored $true)
  $receipt=[ordered]@{state='PASS_LOCAL_ENCRYPTED_EXACT_RESTORE';snapshot=$snapshot;files=$before.rows.Count;bytes=$before.bytes;hash_parity='PASS';repository_check='PASS';scope=if($ci){'CI_SYNTHETIC'}else{'OWNER_REAL_SAMPLE'}}
 }else{
  # This mode is private, called only by the PHP capacity-lock bridge.
  # The bridge holds the existing tenant writer lock for the complete call.
  if(-not $TenantRoot){throw 'PI_RESTIC_TENANT_SCOPE_HOLD'}
  $p=[IO.Path]::GetFullPath($TenantRoot).TrimEnd('\','/')
  $parent=Join-Path $private 'document-evidence';$leaf=Split-Path $p -Leaf
  if((Split-Path $p -Parent) -ine $parent -or $leaf -cnotmatch '^[a-f0-9]{64}$'){throw 'PI_RESTIC_TENANT_SCOPE_HOLD'}
  Assert-Private $p $false
  $before=Inventory $p $true
  if(-not @($before.rows|Where-Object {$_.Path -ne '.capacity.lock'}).Count){throw 'PI_RESTIC_NO_ARCHIVE_EVIDENCE_HOLD'}
  Assert-Headroom $before.bytes $false
  $snapshot=Backup $parent $leaf 'PI-TENANT-ARCHIVE'
  Assert-Equal $before (Inventory $p $true)
  $null=Invoke-Restic @('check')
  $receipt=[ordered]@{state='TENANT_ARCHIVE_SNAPSHOT_OBSERVED';snapshot=$snapshot;files=$before.rows.Count;bytes=$before.bytes;source_inventory='STABLE_BEFORE_AFTER';repository_check='PASS_METADATA';exact_snapshot_restore='NOT_RUN';scope='TENANT_ARCHIVE_ONLY_NOT_DB_OR_FULL_SYSTEM'}
 }
 $receipt.credential='DPAPI_CURRENT_USER_AUTOMATIC'
 $receipt.manual_password_input=$false
 $receipt.escrow=if(Test-Path -LiteralPath $escrow){'ENCRYPTED_LOCAL_ESCROW_EXISTS_OFF_DEVICE_CUSTODY_NOT_VERIFIED'}else{'PROVIDER_RECOVERY_CERTIFICATE_NOT_CONFIGURED'}
 $receipt.independent_dr='SAME_DISK_HOLD'
 $receipt.repository_budget='40_GIB_PRECHECK_NOT_OS_QUOTA'
 $receipt.production_admission='DENIED'
 $receipt.observed_at=[DateTime]::UtcNow.ToString('o')
 $receiptPath=Join-Path (Join-Path $ops 'receipts') ('restic-'+[guid]::NewGuid().ToString('N')+'.json')
 $json=$receipt|ConvertTo-Json -Depth 8
 Write-New $receiptPath $json
 Write-Output $json
}finally{
 if($ptr -ne [IntPtr]::Zero){[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)}
 if($null -ne $secret){$secret.Dispose()}
 foreach($n in $names){[Environment]::SetEnvironmentVariable($n,$old[$n],'Process')}
 $lock.Dispose()
}
