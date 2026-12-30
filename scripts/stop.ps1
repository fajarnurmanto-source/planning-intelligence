$ErrorActionPreference='Stop'
$launcher=Join-Path (Split-Path -Parent $PSScriptRoot) 'laravel\HENTIKAN-PI-LARAVEL.ps1'
if(!(Test-Path -LiteralPath $launcher)){throw 'Laravel launcher missing'}
& $launcher
