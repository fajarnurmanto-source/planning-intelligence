#requires -Version 5.1
<#
Read-only observations for the existing document-archive operational gates.
No directory creation, ACL changes, .env/config-cache/database/user-row reads,
malware scan, service start, backup or restore. Never grants deployment approval.
The source defaults identify planned namespaces, not live Laravel config.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$OwnerLaravel,
    [string]$IndependentBackupRoot
)
$ErrorActionPreference='Stop'
Set-StrictMode -Version 2.0

function Resolve-LocalPath([string]$Value) {
    if($Value -notmatch '^[A-Za-z]:\\' -or $Value.Substring(2).Contains(':') -or
        @($Value.Split('\') | Where-Object {$_ -eq '..' -or $_ -eq '.'}).Count -ne 0) {
        throw 'PI_ARCHIVE_PREFLIGHT_LOCAL_PATH_HOLD'
    }
    $full=[IO.Path]::GetFullPath($Value)
    if($full.Length -gt 3){$full=$full.TrimEnd('\')}
    return $full
}
function Test-Within([string]$Child,[string]$Parent) {
    return $Child.Equals($Parent,[StringComparison]::OrdinalIgnoreCase) -or
        $Child.StartsWith($Parent.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)
}
function Observe-Path([string]$Path) {
    # Check ancestors in order; never walk through a reparse point or
    # enumerate document directories. Missing path -> nearest existing parent.
    $full=Resolve-LocalPath $Path
    $current=[IO.Path]::GetPathRoot($full)
    $last=$null
    $components=@($full.Substring($current.Length).Split('\') | Where-Object {$_ -ne ''})
    $chain=@($current)
    foreach($part in $components){$current=Join-Path $current $part;$chain+= $current}
    foreach($p in $chain){
        try {
            $item=Get-Item -LiteralPath $p -Force -ErrorAction Stop
        } catch [System.Management.Automation.ItemNotFoundException] {
            return @{state='MISSING_ANCESTOR_ONLY';existing=$last}
        } catch {
            return @{state='PATH_OBSERVATION_HOLD';existing=$null}
        }
        if(($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0 -or -not $item.PSIsContainer){
            return @{state='REPARSE_OR_NON_DIRECTORY_HOLD';existing=$null}
        }
        $last=$item.FullName
    }
    return @{state='EXISTING_DIRECTORY_OBSERVED';existing=$last}
}
function Observe-Volume([string]$Path) {
    try {
        $letter=$Path.Substring(0,1)
        $volume=@(Get-Volume -DriveLetter $letter -ErrorAction Stop)
        $partition=@(Get-Partition -DriveLetter $letter -ErrorAction Stop)
        if($volume.Count -ne 1 -or $partition.Count -ne 1){throw 'VOLUME_AMBIGUOUS'}
        $disk=@(Get-Disk -Number $partition[0].DiskNumber -ErrorAction Stop)
        if($disk.Count -ne 1){throw 'DISK_AMBIGUOUS'}
        return [ordered]@{
            state='LOCAL_VOLUME_OBSERVED';filesystem=[string]$volume[0].FileSystem
            size_bytes=[long]$volume[0].Size;free_bytes=[long]$volume[0].SizeRemaining
            disk_number=[int]$disk[0].Number;bus_type=[string]$disk[0].BusType
            health=[string]$volume[0].HealthStatus
        }
    } catch { return @{state='VOLUME_OR_PHYSICAL_DISK_OBSERVATION_HOLD'} }
}
function Observe-Worker([string]$Root) {
    try {
        $listeners=@(Get-NetTCPConnection -LocalPort 8820 -State Listen -ErrorAction SilentlyContinue)
        if($listeners.Count -eq 0){return @{state='LISTENER_NOT_OBSERVED';sid=$null}}
        if($listeners.Count -ne 1 -or $listeners[0].LocalAddress -ne '127.0.0.1'){
            return @{state='LISTENER_IDENTITY_HOLD';sid=$null}
        }
        $p=Get-CimInstance Win32_Process -Filter ('ProcessId='+$listeners[0].OwningProcess)
        if(-not $p -or -not $p.ExecutablePath -or -not $p.CommandLine -or
            (Split-Path $p.ExecutablePath -Leaf) -ine 'php.exe' -or
            $p.CommandLine.IndexOf($Root,[StringComparison]::OrdinalIgnoreCase) -lt 0){
            return @{state='LISTENER_IDENTITY_HOLD';sid=$null}
        }
        $o=Invoke-CimMethod -InputObject $p -MethodName GetOwnerSid
        if($o.ReturnValue -ne 0 -or -not $o.Sid){return @{state='WORKER_SID_HOLD';sid=$null}}
        return @{state='LISTENER_PROCESS_OWNER_OBSERVED';sid=[string]$o.Sid}
    } catch {return @{state='WORKER_OBSERVATION_HOLD';sid=$null}}
}
function Principal-Kind([string]$Sid,[string]$WorkerSid) {
    if($WorkerSid -and $Sid -eq $WorkerSid){return 'OBSERVED_WORKER'}
    if($Sid -eq 'S-1-5-18'){return 'SYSTEM'}
    if($Sid -eq 'S-1-5-32-544'){return 'BUILTIN_ADMINISTRATORS'}
    if($Sid -in @('S-1-1-0','S-1-5-11','S-1-5-32-545','S-1-5-32-546','S-1-5-7')){return 'BROAD_OR_UNTRUSTED_GROUP'}
    return 'OTHER_PRINCIPAL_REVIEW'
}
function Observe-Acl([string]$Path,[string]$WorkerSid) {
    if(-not $Path){return @{state='ACL_UNAVAILABLE_HOLD'}}
    try {
        $acl=Get-Acl -LiteralPath $Path -ErrorAction Stop
        $rules=@($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
        $broad=0;$other=0;$workerRules=0;$entries=@()
        foreach($rule in $rules){
            $kind=Principal-Kind ([string]$rule.IdentityReference.Value) $WorkerSid
            if($rule.AccessControlType -eq [Security.AccessControl.AccessControlType]::Allow){
                if($kind -eq 'BROAD_OR_UNTRUSTED_GROUP'){$broad++}
                if($kind -eq 'OTHER_PRINCIPAL_REVIEW'){$other++}
                if($kind -eq 'OBSERVED_WORKER'){$workerRules++}
            }
            # No account names, raw SIDs, command lines or data content.
            $entries+= [ordered]@{principal_class=$kind;type=[string]$rule.AccessControlType
                rights=[string]$rule.FileSystemRights;inherited=[bool]$rule.IsInherited
                inheritance=[string]$rule.InheritanceFlags;propagation=[string]$rule.PropagationFlags}
        }
        return [ordered]@{state='ACL_RULES_OBSERVED_EFFECTIVE_ACCESS_NOT_ASSESSED'
            owner_class=(Principal-Kind ([string]$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value) $WorkerSid)
            inheritance_protected=[bool]$acl.AreAccessRulesProtected;rule_count=$rules.Count
            broad_allow_count=$broad;other_allow_count=$other;observed_worker_allow_count=$workerRules;rules=$entries}
    } catch {return @{state='ACL_OBSERVATION_HOLD'}}
}
function Observe-Storage([string]$Path,[string]$WorkerSid) {
    $p=Observe-Path $Path
    return [ordered]@{
        path_state=$p.state
        acl_scope=$(if($p.state -eq 'EXISTING_DIRECTORY_OBSERVED'){'EXACT_DIRECTORY'}elseif($p.existing){'EXISTING_ANCESTOR_ONLY'}else{'NONE'})
        acl=(Observe-Acl $p.existing $WorkerSid)
        volume=(Observe-Volume $Path)
    }
}
function Observe-Defender {
    try{
        if(-not (Get-Command Get-MpComputerStatus -ErrorAction SilentlyContinue)){
            return @{state='DEFENDER_STATUS_UNAVAILABLE_OTHER_SCANNER_NOT_ASSESSED'}
        }
        $m=Get-MpComputerStatus -ErrorAction Stop
        return [ordered]@{state='DEFENDER_STATUS_OBSERVED_NOT_FILE_SCAN'
            antivirus_enabled=[bool]$m.AntivirusEnabled
            realtime_enabled=[bool]$m.RealTimeProtectionEnabled
            signature_age_days=[int]$m.AntivirusSignatureAge}
    }catch{return @{state='DEFENDER_STATUS_OBSERVATION_HOLD'}}
}

$root=Resolve-LocalPath $OwnerLaravel
$rootCheck=Observe-Path $root
if($rootCheck.state -ne 'EXISTING_DIRECTORY_OBSERVED' -or
    -not (Test-Path -LiteralPath (Join-Path $root 'artisan') -PathType Leaf)){
    throw 'PI_ARCHIVE_PREFLIGHT_OWNER_ROOT_HOLD'
}
$private=Join-Path $root 'storage\app\private'
$archive=Join-Path $private 'document-evidence'
$logical=Join-Path $private 'document-evidence-backups'
$worker=Observe-Worker $root
$active=Observe-Storage $archive $worker.sid
$localBackup=Observe-Storage $logical $worker.sid
$independent=@{path_state='NOT_SELECTED'}
$physical='NOT_ASSESSED'
if($IndependentBackupRoot){
    $destination=Resolve-LocalPath $IndependentBackupRoot
    if((Test-Within $destination $root) -or (Test-Within $root $destination)){
        $independent=@{path_state='OVERLAPPING_APPLICATION_ROOT_HOLD'}
    }else{
        $independent=Observe-Storage $destination $worker.sid
        if($active.volume.state -eq 'LOCAL_VOLUME_OBSERVED' -and $independent.volume.state -eq 'LOCAL_VOLUME_OBSERVED'){
            if($active.volume.disk_number -eq $independent.volume.disk_number){$physical='SAME_DISK_NOT_INDEPENDENT_DR'}
            else{$physical='DISTINCT_WINDOWS_DISK_NUMBER_OBSERVED_NOT_INDEPENDENT_DR_PROOF'}
        }
    }
}
[ordered]@{
    schema='PI_ARCHIVE_OPERATIONAL_PREFLIGHT_V1'
    state='OBSERVED_ONLY_OWNER_POLICY_AND_EFFECTIVE_ACCESS_REVIEW_REQUIRED'
    scope='SOURCE_DEFAULT_NAMESPACES_ONLY_LIVE_CONFIG_NOT_READ'
    worker_identity=$worker.state;active_archive=$active;logical_backup=$localBackup
    independent_backup=$independent;physical_disk_relationship=$physical
    malware_protection=(Observe-Defender)
    quota_and_retention_policy='NOT_APPROVED_OR_READ';rights_and_scan_policy='NOT_APPROVED_OR_READ'
    off_disk_encryption_restore_drill='NOT_ASSESSED'
    owner_runtime_mutation='NONE';numeric_admission=0;production_admission='DENIED'
}|ConvertTo-Json -Depth 9
