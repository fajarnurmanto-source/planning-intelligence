$ErrorActionPreference='Stop'
$runner=Join-Path $PSScriptRoot 'pi-local-benchmark-runner.ps1'
$tokens=$null;$errors=$null
$ast=[System.Management.Automation.Language.Parser]::ParseFile($runner,[ref]$tokens,[ref]$errors)
if($errors.Count){$errors | Out-String | Write-Host;throw 'PI_BRIDGE_SYNTAX_HOLD'}
$names=@($ast.ParamBlock.Parameters | ForEach-Object {$_.Name.VariablePath.UserPath})
if(($names -join ',') -ne 'ApprovedCommit,ApprovedPhpSha256'){throw 'PI_BRIDGE_PARAM_HOLD'}
$commands=@($ast.FindAll({param($n) $n -is [System.Management.Automation.Language.CommandAst]},$true) | ForEach-Object {$_.GetCommandName()})
foreach($name in @('Invoke-Expression','iex','Invoke-WebRequest','Invoke-RestMethod','Start-Job','Register-ScheduledTask','Start-Process')){
    if($commands -contains $name){throw "PI_BRIDGE_FORBIDDEN_COMMAND:$name"}
}
if($commands -contains $null){throw 'PI_BRIDGE_DYNAMIC_COMMAND_HOLD'}
$source=Get-Content -LiteralPath $runner -Raw
foreach($guard in @('PI_RUNNER_ELEVATED_HOLD','PI_RUNNER_REPARSE_HOLD','PI_RUNNER_PHP_HASH_HOLD','PI_RUNNER_COMMIT_HOLD','PI_RUNNER_TRACKED_DRIFT_HOLD','PI_RUNNER_CONFIG_HOLD','PI_RUNNER_SOURCE_DRIFT_HOLD','PI_RUNNER_RECEIPT_CONTRACT_HOLD','PI_RUNNER_BASELINE_COUNT_HOLD','EnvironmentVariables.Clear()','UseShellExecute=$false','DB_DATABASE='':memory:''')){
    if(!$source.Contains($guard)){throw "PI_BRIDGE_GUARD_MISSING:$guard"}
}
Write-Host 'PI_BRIDGE_SYNTAX=PASS'
Write-Host 'PI_BRIDGE_STATIC_CONTRACT=PASS'
Write-Host 'PI_BRIDGE_OWNER_EXECUTION=NOT_PERFORMED'
