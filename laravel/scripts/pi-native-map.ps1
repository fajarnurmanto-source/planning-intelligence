param([Parameter(Mandatory=$true)][string]$Source,[Parameter(Mandatory=$true)][string]$ExpectedSha,[Parameter(Mandatory=$true)][string]$Output)
$ErrorActionPreference='Stop'
if(Test-Path -LiteralPath $Output){throw 'OUTPUT_EXISTS'}
$sha=(Get-FileHash -LiteralPath $Source -Algorithm SHA256).Hash
if($sha -ne $ExpectedSha){throw 'SOURCE_HASH_HOLD'}
$work=Join-Path $env:TEMP ('pi-map-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $work | Out-Null
try {
 $pdf=Join-Path $work 'source.pdf'; Copy-Item -LiteralPath $Source -Destination $pdf
 if((Get-FileHash $pdf).Hash -ne $sha){throw 'COPY_HASH_HOLD'}
 $info=& pdfinfo $pdf; if($LASTEXITCODE -ne 0){throw 'PDFINFO_HOLD'}
 $line=@($info | Where-Object {$_ -match '^Pages:\s+\d+\s*$'})
 if($line.Count -ne 1){throw 'PAGE_COUNT_HOLD'}
 $n=[int]($line[0] -replace '^Pages:\s+',''); if($n -lt 1 -or $n -gt 10000){throw 'PAGE_LIMIT'}
 $watch=[Diagnostics.Stopwatch]::StartNew()
 $rows=@(foreach($p in 1..$n){
  $txt=Join-Path $work 'page.txt'; $err=Join-Path $work 'stderr.txt'
  Remove-Item $txt,$err -ErrorAction SilentlyContinue
  $ErrorActionPreference='Continue'
  $result=@(& pdftotext -f $p -l $p -layout -enc UTF-8 $pdf - 2>&1)
  $exit=$LASTEXITCODE
  $ErrorActionPreference='Stop'
  $warnings=@($result | Where-Object {$_ -is [System.Management.Automation.ErrorRecord]})
  $text=($result | Where-Object {$_ -is [string]}) -join "`n"
  $reasons=@(); if($exit -ne 0 -or $warnings.Count -gt 0){$reasons+='NATIVE_WARNING'}; if($text.Trim().Length -lt 50){$reasons+='SPARSE_TEXT'}; if($text.Contains([char]0xFFFD) -or $text.Contains([char]0)){$reasons+='INVALID_CHARACTER'}
  $tableHint=($text -match '(?m)\S[ \t]{3,}\S')
  [pscustomobject]@{page=$p;locator="pdf#page=$p";text=$text;characters=$text.Trim().Length;reasons=$reasons;state=if($reasons.Count){'REVIEW_REQUIRED'}else{'TEXT_CANDIDATE'};table_hint=$tableHint;table_structure='NOT_VALIDATED'}
 })
 $watch.Stop(); if((Get-FileHash -LiteralPath $Source).Hash -ne $sha){throw 'SOURCE_CHANGED'}
 $report=[ordered]@{schema='PI_NATIVE_MAP_CANDIDATE_V1';source_sha256=$sha;physical_pages=$n;seconds=$watch.Elapsed.TotalSeconds;pages=$rows;numeric_admission=0;production_admission='DENIED';structural_coverage='NOT_VALIDATED'}
 $report | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $Output -Encoding UTF8
 "NATIVE_MAP_PAGES=$($rows.Count)"; "REVIEW_PAGES=$(@($rows | Where-Object state -eq 'REVIEW_REQUIRED').Count)"; "NATIVE_MAP_SECONDS=$($watch.Elapsed.TotalSeconds)"
} finally {Remove-Item -LiteralPath $work -Recurse -Force}
