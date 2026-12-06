#requires -Version 5.1
<#
One consolidated read-only M02-M05 observation. Run from a separate exact
candidate checkout, with intended worker identity and environment. No
deployment, app bootstrap, package installation, secrets, data mutation,
ACL change, service restart, or policy approval.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidatePattern('^[a-f0-9]{40}$')][string]$ExpectedHead,
    [Parameter(Mandatory=$true)][string]$OwnerRoot,
    [Parameter(Mandatory=$true)][string]$WorkerPython,
    [Parameter(Mandatory=$true)][string]$WorkerPhp,
    [string]$IndependentBackupRoot
)
$ErrorActionPreference='Stop'
Set-StrictMode -Version 2.0
$repo=Split-Path $PSScriptRoot -Parent
function Invoke-JsonNative([string]$Exe,[string[]]$Arguments) {
    $raw=@(& $Exe @Arguments)
    $exit=$LASTEXITCODE
    try { $value=($raw -join "`n")|ConvertFrom-Json -ErrorAction Stop }
    catch { throw 'PI_CONSOLIDATED_CHILD_JSON_HOLD' }
    [ordered]@{exit_code=$exit;receipt=$value}
}
foreach($p in @($OwnerRoot,$WorkerPython,$WorkerPhp)){
    if(-not [IO.Path]::IsPathRooted($p)){throw 'PI_CONSOLIDATED_ABSOLUTE_PATH_HOLD'}
}
$lock=Invoke-JsonNative $WorkerPython @('-I','-B',(Join-Path $PSScriptRoot 'pi-windows-maintained-renderer-qualification.py'),'--verify-committed-lock')
if($lock.exit_code -ne 0 -or $lock.receipt.state -ne 'COMMITTED_EXACT_LOCK_MATCH'){
    throw 'PI_CONSOLIDATED_COMMITTED_LOCK_HOLD'
}
$parity=Invoke-JsonNative $WorkerPython @('-B',(Join-Path $PSScriptRoot 'pi-document-package-parity-readonly.py'),'--expected-head',$ExpectedHead,'--owner-root',$OwnerRoot)
if($parity.exit_code -notin @(0,3)){
    throw 'PI_CONSOLIDATED_CANDIDATE_PARITY_HOLD'
}
$laravel=Join-Path $OwnerRoot 'laravel'
$worker=Invoke-JsonNative $WorkerPython @('-B',(Join-Path $PSScriptRoot 'pi-visual-runtime-probe.py'),'--php',$WorkerPhp,'--autoload',(Join-Path $laravel 'vendor/autoload.php'),'--require-worker-binding')
$expected=[ordered]@{
    pdftoppm='2ea5c3e937c486516cb32006d66810be7e5df8ffa9687c07285fe7ced87ad8bb'
    pdfinfo='b832933f2de97aab2d364f66a321d2fa4a060428bb9b56dce3124faed545e968'
    pdftotext='64f507d42499d344a0bd6b557695b1eb7651e4c2abe5883cc2c5650c15062bc2'
    pdfimages='721bc6ced9e800343b5d70fd845dce9876161a3ce3b940a6e83a55526bbd2c86'
    tesseract='518679bcbcdc5b27526f821f328227512715c597186be75f8a5d20f12f4c865f'
}
$holds=@()
foreach($name in $expected.Keys){
    # Existing probe does not resolve pdfinfo; inspect PATH choice without running it.
    if($name -eq 'pdfinfo'){
        $cmd=Get-Command pdfinfo.exe -CommandType Application -ErrorAction SilentlyContinue
        if($null -eq $cmd){$holds+='PDFINFO_PATH_HOLD';continue}
        $hash=(Get-FileHash -LiteralPath $cmd.Source -Algorithm SHA256).Hash
    }else{
        $entry=$worker.receipt.engines.PSObject.Properties[$name].Value
        $property=$entry.PSObject.Properties['sha256']
        if($null -eq $property){$holds+=($name+':PIN_UNAVAILABLE');continue}
        $hash=$property.Value
    }
    if($hash -ine $expected[$name]){$holds+=($name+':QUALIFIED_HASH_MISMATCH')}
}
$models=Get-Content -LiteralPath (Join-Path $repo 'qualification/core-completion-20261205/windows/qualification.json') -Raw|ConvertFrom-Json
foreach($m in $models.models){
    $lang=$m.name.Replace('.traineddata','')
    $prop=$worker.receipt.models.PSObject.Properties[$lang]
    if($null -eq $prop -or $null -eq $prop.Value.PSObject.Properties['sha256'] -or $prop.Value.sha256 -ine $m.sha256){$holds+=('MODEL:'+ $lang)}
}
$tsv=$worker.receipt.tsv_config.PSObject.Properties['sha256']
if($null -eq $tsv -or $tsv.Value -ine '59D079BB75D8B3D7C839A3564580CB559E362C93A9D70F234E421C0C3E767E04'){$holds+='TSV_CONFIG_PIN_HOLD'}
if($worker.receipt.python.version -ne '3.14.7'){$holds+='PYTHON_VERSION_HOLD'}
if($worker.receipt.packages.cv2.distribution_version -ne '4.14.0.94' -or $worker.receipt.packages.numpy.distribution_version -ne '2.5.5'){$holds+='PYTHON_WHEEL_VERSION_HOLD'}
$argsForStorage=@{OwnerLaravel=$laravel}
if($IndependentBackupRoot){$argsForStorage.IndependentBackupRoot=$IndependentBackupRoot}
$storage=(& (Join-Path $PSScriptRoot 'pi-archive-owner-operational-preflight.ps1') @argsForStorage)|ConvertFrom-Json -ErrorAction Stop
$state=if($parity.exit_code -ne 0 -or $worker.exit_code -ne 0 -or $holds.Count -gt 0){'OBSERVATION_HOLD'}else{'OBSERVATIONS_COLLECTED_POLICY_AND_EFFECTIVE_ACCESS_REVIEW_REQUIRED'}
[ordered]@{
    schema='PI_M02_M05_CONSOLIDATED_OWNER_PREFLIGHT_V1'
    state=$state;expected_head=$ExpectedHead;committed_lock=$lock;source_parity=$parity
    worker_binding=$worker;qualified_engine_model_holds=$holds;archive_observation=$storage
    scope='READ_ONLY_INVOKING_SHELL_AND_SOURCE_DEFAULT_NAMESPACES'
    entire_installed_native_inventory='REQUIRES_EXACT_RESTORE_RECEIPT'
    actual_worker_identity_isolation_and_effective_acl='REQUIRES_REVIEW'
    owner_policy_and_independent_restore='NOT_ASSESSED'
    deployment='NOT_AUTHORIZED_OR_PERFORMED';numeric_admission=0;production_admission='DENIED'
}|ConvertTo-Json -Depth 20
if($state -eq 'OBSERVATION_HOLD'){exit 3}
exit 0
