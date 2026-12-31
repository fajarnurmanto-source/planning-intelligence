[CmdletBinding()]
param([ValidateSet('batch','enqueue','drain','restore','backup','health','cleanup','test')][string]$Mode='health',[string]$Region='3471',[ValidateRange(1900,2100)][int]$Year=2025,[string]$Snapshot='',[string]$PhpExe='')
$ErrorActionPreference='Stop'
if($Region -notmatch '^[0-9]{4}$'){throw 'Invalid region'}
$Root=Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$Laravel=Join-Path $Root 'laravel'
if(!$PhpExe){$PhpExe=(Get-Command php -CommandType Application|Select-Object -First 1).Source}
$Store=Join-Path $env:USERPROFILE 'Downloads\PI_M13_OPERATIONS'
$Logs=Join-Path $Store 'receipts'
[IO.Directory]::CreateDirectory($Logs)|Out-Null
$Utf8=New-Object System.Text.UTF8Encoding($false)
$op=if($Mode -eq 'batch'){'step'}else{$Mode}
$worker=Join-Path $PSScriptRoot 'operations.php'
$quota='2048M'
try{
 $os=Get-CimInstance -ClassName Win32_OperatingSystem -ErrorAction Stop
 $available=[math]::Floor($os.FreePhysicalMemory/1024)
 if($available -lt 1024){$quota='256M'}elseif($available -lt 4096){$quota='512M'}
}catch{}
for($i=0;$i -lt 11;$i++){
 $paramsPHP=@('-d',('memory_limit='+$quota),'-d','display_errors=stderr','-d','opcache.enable_cli=0',$worker,$Laravel,$Store,$op,$Region,[string]$Year)
 if($Mode -eq 'restore'){$paramsPHP+=@($Snapshot)}
 for($attempt=0;$attempt -lt 4;$attempt++){
  $raw=@(& $PhpExe @paramsPHP)
  $rc=$LASTEXITCODE
  if($rc -ne 75 -or $attempt -eq 3){break}
  Start-Sleep -Seconds ([int][math]::Pow(2,$attempt))
 }
 $data=ConvertFrom-Json -InputObject ($raw -join '')
 $file=Join-Path $Logs ((Get-Date -Format 'yyyyMMdd-HHmmss-fff')+'-'+[guid]::NewGuid().ToString('N').Substring(0,8)+'.json')
 $record=[ordered]@{mode=$Mode;region=$Region;year=$Year;memory_limit=$quota;exit_code=$rc;result=$data}
 [IO.File]::WriteAllText($file,($record|ConvertTo-Json -Depth 20),$Utf8)
 Write-Host "RECEIPT: $file"
 if($rc -ne 0){throw "M13 HOLD: $($data.reason)"}
 if($Mode -eq 'batch'){Write-Host "Tahap selesai $($data.completed)/$($data.total)"}
 if($data.state -ne 'PENDING'){Write-Host $data.state;return}
}
throw 'Batch incomplete. Repeat the same command to resume.'
