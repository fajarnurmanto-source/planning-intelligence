[CmdletBinding(DefaultParameterSetName='Picker')]
param(
    [Parameter(ParameterSetName='Explicit',Mandatory=$true)][string]$DataFolder,
    [Parameter(ParameterSetName='Default',Mandatory=$true)][switch]$UseDefault
)
$ErrorActionPreference='Stop'
$app=Join-Path (Split-Path -Parent $PSScriptRoot) 'laravel'
$prepare=Join-Path $app 'scripts\pi-prepare-local-env.php'
$php=(Get-Command php.exe -CommandType Application -ErrorAction Stop).Source
if(-not (Test-Path -LiteralPath $prepare -PathType Leaf)){throw 'PI_INSTALL_PREPARE_SCRIPT_MISSING'}
& $php $prepare --check
if($LASTEXITCODE -ne 0){throw 'PI_EXISTING_INSTALLATION_HOLD'}
if($PSCmdlet.ParameterSetName -eq 'Picker'){
    Add-Type -AssemblyName System.Windows.Forms
    $picker=New-Object System.Windows.Forms.FolderBrowserDialog
    try{
        $picker.Description='Pilih folder data lokal PI. Data tetap di perangkat Anda. Backup opsional.'
        $picker.ShowNewFolderButton=$true
        if($picker.ShowDialog() -ne [System.Windows.Forms.DialogResult]::OK){
            Write-Host 'PI_LOCAL_FOLDER_SELECTION=CANCELLED_NO_CHANGE'
            return
        }
        $DataFolder=$picker.SelectedPath
    }finally{$picker.Dispose()}
}elseif($UseDefault){$DataFolder=''}
# Only prepares fresh configuration. Does not run migrations, install packages,
# start services or modify an existing owner launcher.
& $php $prepare ('--data-folder='+$DataFolder)
if($LASTEXITCODE -ne 0){throw 'PI_LOCAL_PREPARATION_HOLD'}
Write-Host 'PI_FRESH_CONFIGURATION=PREPARED_ONLY'
Write-Host 'Continue with the existing Laravel setup for this NEW installation only.'
