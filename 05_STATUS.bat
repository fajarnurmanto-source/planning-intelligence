@echo off
setlocal
powershell.exe -NoProfile -Command "$ErrorActionPreference='Stop'; try { $r=Invoke-WebRequest -Uri 'http://127.0.0.1:8820/up' -UseBasicParsing -TimeoutSec 5; if($r.StatusCode -eq 200){ Write-Host 'PI Laravel: RUNNING (127.0.0.1:8820)'; exit 0 }; throw 'Unexpected response' } catch { Write-Host 'PI Laravel: unavailable. Use 01_START.bat or laravel\BUKA-PI-LARAVEL.ps1.'; exit 1 }"
exit /b %ERRORLEVEL%
