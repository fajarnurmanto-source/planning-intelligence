$ErrorActionPreference='Stop'
$base='D:\Research\PlanningIntelligence'
$repo=Split-Path -Parent $PSScriptRoot
if(!$repo.StartsWith($base+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Repository path HOLD'}
$out=Join-Path $base ('backups\pi-laravel-'+(Get-Date -Format 'yyyyMMdd-HHmmss-fff'))
Write-Host "Backup: $out"
& php (Join-Path $PSScriptRoot 'pi-native-backup.php') backup (Join-Path $repo 'laravel') $out
if($LASTEXITCODE -ne 0){throw 'Backup HOLD; leave partial directory for inspection and retry when application is idle'}
