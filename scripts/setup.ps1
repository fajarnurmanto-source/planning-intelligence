$ErrorActionPreference='Stop'
$root=Join-Path (Split-Path -Parent $PSScriptRoot) 'laravel'
foreach($f in @('artisan','vendor\autoload.php','.env','BUKA-PI-LARAVEL.ps1')){
 if(!(Test-Path -LiteralPath (Join-Path $root $f))){throw "Existing Laravel setup incomplete: $f"}
}
if(!(Get-Command php -CommandType Application -ErrorAction SilentlyContinue)){throw 'PHP missing'}
Write-Host 'Existing Laravel installation is present. Run scripts\start.ps1.'
