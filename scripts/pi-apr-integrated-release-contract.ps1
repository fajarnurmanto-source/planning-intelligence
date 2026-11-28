#requires -Version 5.1
# Shared exact-scope source contract for the integrated candidate profile.
# Reads committed source only; no owner writes or provider requests.
function Get-PiAprSha([byte[]]$Bytes){
 $hasher=[Security.Cryptography.SHA256]::Create()
 try{return [BitConverter]::ToString($hasher.ComputeHash($Bytes)).Replace('-','')}finally{$hasher.Dispose()}
}
function Read-PiAprGitBlob([string]$Repo,[string]$Commit,[string]$Path){
 $psi=New-Object Diagnostics.ProcessStartInfo
 $psi.FileName=(Get-Command git.exe -ErrorAction Stop).Source
 $psi.Arguments='-C "'+$Repo+'" show "'+$Commit+':'+$Path+'"'
 $psi.UseShellExecute=$false;$psi.RedirectStandardOutput=$true;$psi.CreateNoWindow=$true
 $process=[Diagnostics.Process]::Start($psi);$memory=New-Object IO.MemoryStream
 try{
  $process.StandardOutput.BaseStream.CopyTo($memory);$process.WaitForExit()
  if($process.ExitCode -ne 0 -or $memory.Length -lt 5 -or $memory.Length -gt 2097152){throw 'PI_APR_INTEGRATED_GIT_BLOB_HOLD'}
  return ,$memory.ToArray()
 }finally{$memory.Dispose();$process.Dispose()}
}
function ConvertTo-PiAprSourceNormalized([byte[]]$Bytes){
 $text=[Text.UTF8Encoding]::new($false,$true).GetString($Bytes)
 return ($text -replace '\r\n',[string][char]10).TrimStart([char]0xFEFF).TrimEnd([char]10,[char]13)
}
function Get-PiAprIntegratedRelease([string]$Repo,[string]$Commit,[string]$ExpectedManifestSha){
 if($ExpectedManifestSha -cnotmatch '^[A-Fa-f0-9]{64}$'){throw 'PI_APR_INTEGRATED_MANIFEST_SHA_REQUIRED'}
 $relative='docs/acceptance/pi-integrated-release-manifest-20261128.json'
 $file=Join-Path $Repo $relative
 if(-not (Test-Path -LiteralPath $file -PathType Leaf) -or ((Get-Item -LiteralPath $file).Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0){throw 'PI_APR_INTEGRATED_MANIFEST_PATH_HOLD'}
 $bytes=[IO.File]::ReadAllBytes($file)
 if($bytes.Length -gt 262144 -or (Get-PiAprSha $bytes) -cne $ExpectedManifestSha.ToUpperInvariant()){throw 'PI_APR_INTEGRATED_MANIFEST_SHA_HOLD'}
 $committed=Read-PiAprGitBlob $Repo $Commit $relative
 if((ConvertTo-PiAprSourceNormalized $bytes) -cne (ConvertTo-PiAprSourceNormalized $committed)){throw 'PI_APR_INTEGRATED_UNCOMMITTED_MANIFEST_HOLD'}
 $manifest=([Text.UTF8Encoding]::new($false,$true).GetString($bytes).TrimStart([char]0xFEFF))|ConvertFrom-Json
 if($manifest.schema -cne 'PI_INTEGRATED_PROTECTED_RELEASE_V1' -or $manifest.production_admission -cne 'DENIED' -or
  $manifest.apply_authorization -cne 'REQUIRES_EXPLICIT_OWNER_SCOPE_APPROVAL' -or $manifest.candidate_laravel_tree -cnotmatch '^[a-f0-9]{40}$' -or
  $manifest.files -isnot [Array] -or @($manifest.files).Count -lt 1 -or @($manifest.files).Count -gt 128 -or @($manifest.files).Count -ne $manifest.file_count){throw 'PI_APR_INTEGRATED_MANIFEST_CONTRACT_HOLD'}
 $tree=([string](& git -C $Repo rev-parse ($Commit+':laravel'))).Trim()
 if($LASTEXITCODE -ne 0 -or $tree -cne $manifest.candidate_laravel_tree){throw 'PI_APR_INTEGRATED_PRODUCT_TREE_DRIFT_HOLD'}
 $known=@('49d07c955add998d40693f5d4139a3fe0268def1','450cf0b2a7dad92d7f96799c41b26efa438b0387','4c7adadc7b15421a3afea570302c348f3aeb54c8')
 $permanent=@('app/Providers/AppServiceProvider.php','public/overview-r69c.json','public/favicon.ico','public/robots.txt','public/uu12-2011-r70a.pdf')
 $map=@{};$add=@();$replace=@()
 foreach($row in @($manifest.files)){
  $path=[string]$row.path
  if($path -cnotmatch '^(app|resources|routes|public)/[A-Za-z0-9_./-]+$' -or $path.Contains('..') -or $path.Contains('//') -or $path.Contains('/./') -or $path.EndsWith('/') -or
    $path -match '\.(pdf|sqlite|db|zip|env)$' -or $permanent -contains $path -or $map.ContainsKey($path.ToLowerInvariant()) -or
    $row.operation -cnotin @('ADD','REPLACE') -or $row.source_blob_sha256 -cnotmatch '^[A-F0-9]{64}$'){
   throw 'PI_APR_INTEGRATED_ALLOWLIST_HOLD'
  }
  $source=Join-Path (Join-Path $Repo 'laravel') $path
  if(-not (Test-Path -LiteralPath $source -PathType Leaf)){throw 'PI_APR_INTEGRATED_SOURCE_MISSING_HOLD'}
  $blob=Read-PiAprGitBlob $Repo $Commit ('laravel/'+$path)
  if((Get-PiAprSha $blob) -cne $row.source_blob_sha256 -or (ConvertTo-PiAprSourceNormalized $blob) -cne (ConvertTo-PiAprSourceNormalized ([IO.File]::ReadAllBytes($source)))){
   throw 'PI_APR_INTEGRATED_SOURCE_PIN_HOLD'
  }
  if($row.operation -ceq 'REPLACE'){
   if($known -cnotcontains $row.before_ref -or $row.before_sha256 -cnotmatch '^[A-F0-9]{64}$' -or $row.before_git_blob_sha256 -cnotmatch '^[A-F0-9]{64}$'){
    throw 'PI_APR_INTEGRATED_PRIOR_PIN_HOLD'
   }
   if((Get-PiAprSha (Read-PiAprGitBlob $Repo $row.before_ref ('laravel/'+$path))) -cne $row.before_git_blob_sha256){throw 'PI_APR_INTEGRATED_PRIOR_GIT_BLOB_HOLD'}
   $replace+=($path.Replace('/','\'))
  }else{
   if($null -ne $row.before_ref -or $null -ne $row.before_sha256){throw 'PI_APR_INTEGRATED_ADD_PRIOR_HOLD'}
   $add+=($path.Replace('/','\'))
  }
  $map[$path.ToLowerInvariant()]=$row
 }
 foreach($login in @('public/login.html','public/login.js')){
  if($map.ContainsKey($login) -and $manifest.explicit_login_source_scope -ne $true){throw 'PI_APR_INTEGRATED_LOGIN_SCOPE_NOT_EXPLICIT'}
 }
 return [pscustomobject]@{Manifest=$manifest;Rows=$map;Add=@($add);Replace=@($replace);Sha=$ExpectedManifestSha.ToUpperInvariant()}
}
