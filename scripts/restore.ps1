param([string]$BackupPath='', [switch]$Apply)
$ErrorActionPreference='Stop'
$base='D:\Research\PlanningIntelligence'
$repo=Split-Path -Parent $PSScriptRoot
if(!$repo.StartsWith($base+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Repository path HOLD'}
if(!$BackupPath){$BackupPath=Read-Host 'Path to PI Laravel backup directory'}
$BackupPath=(Resolve-Path -LiteralPath $BackupPath).Path
if(!$BackupPath.StartsWith($base+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Backup path HOLD'}
$mode='restore'
if($Apply){
 foreach($port in @(8820,8000,8080)){if(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue){throw 'Stop the application before live restore'}}
 foreach($p in Get-CimInstance Win32_Process){
  if($p.Name -match '^php(?:-cgi)?\.exe$'){throw 'A PHP process is still running; stop it before live restore'}
 }
 $mode='apply'
}
$out=Join-Path $base ('backups\pi-restore-'+(Get-Date -Format 'yyyyMMdd-HHmmss-fff'))
Write-Host "Restore mode: $mode; folder: $out"
& php (Join-Path $PSScriptRoot 'pi-native-backup.php') $mode (Join-Path $repo 'laravel') $out $BackupPath
if($LASTEXITCODE -ne 0){throw "Restore HOLD; inspect $out"}
