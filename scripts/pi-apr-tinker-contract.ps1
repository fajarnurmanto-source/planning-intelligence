#requires -Version 5.1
# Shared Tinker producer/consumer contract; no raw console output or secrets.
function Assert-PiAprTinkerResult([int]$ExitCode,[object[]]$Lines){
 $marker='PI_R108_W3C_TINKER_CASE_SIX_RELATIONS_GATES=PASS'
 $passLines=@($Lines|Where-Object {([string]$_).Trim() -ceq $marker})
  $specific=@($Lines|ForEach-Object {[regex]::Matches([string]$_,'PI_R108_W3C_TINKER_HOLD_(?:CASE|EDGE_E06|EDGE_E08|EDGE_E09|EDGE_E10|EDGE_E11|EDGE_E12|INDICATOR|OUT_OF_SCOPE|GATE_legal_harmonization|GATE_numeric_comparison|GATE_review_decision|GATE_production_admission)(?![A-Za-z0-9_])')}|ForEach-Object {$_.Value}|Select-Object -Unique)
 if($specific.Count -eq 1){throw ('PI_APR_TINKER_DOMAIN_HOLD='+$specific[0])}
 if($specific.Count -gt 1){throw 'PI_APR_TINKER_MULTIPLE_DOMAIN_HOLD'}
 if($ExitCode -ne 0){
  $diagnostic=($Lines|ForEach-Object {[string]$_}) -join " "
  if($diagnostic -match 'PackageManifest\.php' -and $diagnostic -match 'must be present and writable'){throw 'PI_APR_TINKER_PACKAGE_CACHE_DIRECTORY_HOLD'}
  if($diagnostic -match 'PsySH' -and $diagnostic -match 'writ|permission|directory'){throw 'PI_APR_TINKER_PSYSH_STORAGE_HOLD'}
  if($diagnostic -match 'BindingResolutionException|Class .+ not found|Failed opening required'){throw 'PI_APR_TINKER_AUTOLOAD_HOLD'}
  if($diagnostic -match 'SQLSTATE|PDOException'){throw 'PI_APR_TINKER_DATABASE_BOOTSTRAP_HOLD'}
  throw 'PI_APR_TINKER_PROCESS_EXIT_HOLD'
 }
 if($passLines.Count -ne 1){throw 'PI_APR_TINKER_SUCCESS_MARKER_HOLD'}
 Write-Output 'PI_APR_CUTOVER_TINKER_CASE_SIX_RELATIONS_GATES=PASS'
}
# Cache overrides are process-scoped, never persisted to user/system/.env.
# The original PI CLI uses its own .env and default bootstrap/cache, not the
# ambient configuration of a different Laravel application. CI retains its
# explicitly provisioned DB and APP_ENV; both modes quarantine cache overrides.
function Get-PiAprTinkerEnvironmentNames([string]$AppRoot){
 $names=@('APP_CONFIG_CACHE','APP_EVENTS_CACHE','APP_PACKAGES_CACHE','APP_ROUTES_CACHE','APP_SERVICES_CACHE','APP_BASE_PATH','LARAVEL_STORAGE_PATH')
 $owner='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\laravel'
 if([IO.Path]::GetFullPath($AppRoot).TrimEnd('\','/') -ieq $owner){
  # Avoid inherited DB/key/configuration from a sibling Laravel application.
  # Values are never emitted; PI's own on-disk .env remains authoritative.
  $names+=@(Get-ChildItem Env:|Where-Object {$_.Name -match '^(APP_|DB_|CACHE_|SESSION_|QUEUE_|REDIS_|LOG_|MAIL_|BROADCAST_|FILESYSTEM_|PI_|II_)'}|ForEach-Object {$_.Name})
  $envFile=Join-Path $AppRoot '.env'
  if(-not (Test-Path -LiteralPath $envFile -PathType Leaf)){throw 'PI_APR_TINKER_OWNER_ENV_MISSING_HOLD'}
  foreach($line in [IO.File]::ReadLines($envFile)){
   if($line -match '^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*='){
    $names+=$Matches[1]
   }
  }
 }
 @($names|Sort-Object -Unique)
}
function Invoke-PiAprTinkerProbe([string]$Php,[string]$AppRoot,[string]$Probe){
 if(-not (Test-Path -LiteralPath $Php -PathType Leaf) -or -not (Test-Path -LiteralPath $Probe -PathType Leaf)){throw 'PI_APR_TINKER_PREREQUISITE_HOLD'}
 $encoded=[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($Probe))
 $code="require base64_decode('$encoded');"
 $saved=@{}
 $names=@(Get-PiAprTinkerEnvironmentNames -AppRoot $AppRoot)
 Push-Location -LiteralPath $AppRoot
 try{
  foreach($name in $names){
   $value=[Environment]::GetEnvironmentVariable($name,'Process')
   if($null -ne $value){
    $saved[$name]=$value
    [Environment]::SetEnvironmentVariable($name,$null,'Process')
   }
  }
  Write-Output ('PI_APR_TINKER_PROCESS_OVERRIDES_ISOLATED='+$saved.Count)
  $ErrorActionPreference='Continue'
  $lines=@(& $Php artisan tinker "--execute=$code" 2>&1)
  $rc=$LASTEXITCODE
 }finally{
  foreach($name in $saved.Keys){[Environment]::SetEnvironmentVariable($name,[string]$saved[$name],'Process')}
  Pop-Location
 }
 Assert-PiAprTinkerResult -ExitCode $rc -Lines $lines
}

# Shared preflight: run the exact PHP executable used by Tinker. No repair of
# owner php.ini; report missing extensions before touching source.
function Assert-PiAprPlatform([string]$Php,[string]$Lock,[ValidateSet('runtime','ci')][string]$Mode){
 $probe=Join-Path $PSScriptRoot 'pi-apr-platform-readonly.php'
 if(-not (Test-Path -LiteralPath $Php -PathType Leaf) -or -not (Test-Path -LiteralPath $probe -PathType Leaf)){throw 'PI_APR_PLATFORM_PREREQUISITE_HOLD'}
 $ErrorActionPreference='Continue'
 $lines=@(& $Php $probe $Lock $Mode 2>&1)
 $rc=$LASTEXITCODE
 foreach($line in $lines){
  $safe=([string]$line).Trim()
  if($safe -cmatch '^PI_APR_PLATFORM_(?:REQUIRED_EXTENSIONS=[0-9]+|MISSING_EXTENSION=[a-z0-9_-]{1,64}|EXTENSION_PRESENCE=(?:PASS|HOLD)|VERSION_CONSTRAINTS=NOT_ASSESSED)$'){Write-Output $safe}
 }
 if($rc -ne 0 -or $lines -cnotcontains 'PI_APR_PLATFORM_EXTENSION_PRESENCE=PASS'){throw 'PI_APR_PLATFORM_EXTENSION_PREFLIGHT_HOLD'}
}
