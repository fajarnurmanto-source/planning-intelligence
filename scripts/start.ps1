param([switch]$NoBrowser)
$ErrorActionPreference='Stop'
$launcher=Join-Path (Split-Path -Parent $PSScriptRoot) 'laravel\BUKA-PI-LARAVEL.ps1'
if(!(Test-Path -LiteralPath $launcher)){throw 'Laravel launcher missing'}
& $launcher -NoBrowser:$NoBrowser
