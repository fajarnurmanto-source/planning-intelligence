$ErrorActionPreference='Stop'
$env:PI_ROOT='D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0'
$env:PI_BASE=Join-Path $env:USERPROFILE 'Downloads\PI_M10B6'
Write-Host 'Workspace: http://127.0.0.1:8831'
& php -S 127.0.0.1:8831 -t $PSScriptRoot
