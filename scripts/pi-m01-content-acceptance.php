<?php
declare(strict_types=1);
use App\Services\Pi\Development\FullDocumentInventory;
use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Discovery\PublicationIdentityHints;
use Symfony\Component\Process\Process;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
// Isolated CI only; never accepts arbitrary files or grants production extraction.
if(getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Linux')throw new RuntimeException('ISOLATED_CI_REQUIRED');
$root=realpath($argv[1]??'');
if(!is_string($root)||!str_starts_with($root,sys_get_temp_dir().DIRECTORY_SEPARATOR)||is_link($argv[1]))throw new RuntimeException('QA_ROOT_HOLD');
$sha='699105e10b4626e18aeb6e792aec4b69721c211e766449af0e5d9fdab3f7d262';
$url='https://bpkad.jogjakota.go.id/assets/instansi/bpkad/files/peraturan-daerah-tentang-apbd-tahun-anggaran-2025-16547.pdf';
$file=$root.'/pi/discovery/quarantine/'.$sha.'.pdf.bin';
$receipt=['schema'=>'PI_M01_SCOPED_CONTENT_QA_V1','source_url'=>$url,'sha256'=>$sha,'rights_scope'=>'SPECIFIC_PUBLIC_ENACTED_REGULATION_NATIVE_TEXT_QA_ONLY','rights_basis'=>['instrument'=>'UU 28 Tahun 2014','locator'=>'Pasal 42 huruf b, printed page 19','url'=>'https://jdih.bpkp.go.id/dokumen/data_dokumen/UU%20Nomor%2028%20Tahun%202014.pdf'],'production_admission'=>'DENIED','numeric_admission'=>0,'separate_annex_acceptance'=>'OPEN','state'=>'HOLD'];
try{
    if(!is_file($file)||is_link($file)||!hash_equals($sha,hash_file('sha256',$file)))throw new RuntimeException('PINNED_REGULATION_BYTES_HOLD');
    // Validate exact prior acquisition receipt rather than treating a hash-shaped filename as provenance.
    $state=json_decode(file_get_contents($root.'/pi/discovery/frontier/yogyakarta-ipkd.json'),true,512,JSON_THROW_ON_ERROR);
    if(!hash_equals(hash('sha256',$state['payload']),$state['sha256']))throw new RuntimeException('FRONTIER_HASH_HOLD');
    $found=false;
    foreach(json_decode($state['payload'],true,512,JSON_THROW_ON_ERROR)['items'] as $item){
        $r=$item['last_success']??[];
        if(($r['sha256']??null)===$sha&&($r['final_url']??null)===$url&&($r['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($r['extraction_authorized']??null)===false)$found=true;
    }
    if(!$found)throw new RuntimeException('PINNED_ACQUISITION_RECEIPT_HOLD');
    $version=new Process(['clamscan','--version']);$version->setTimeout(15);$version->mustRun();
    $receipt['scanner_version']=trim($version->getOutput());
    $scan=new Process(['clamscan','--official-db-only=yes','--fail-if-cvd-older-than=7','--scan-pdf=yes','--alert-encrypted=yes','--alert-exceeds-max=yes','--max-filesize=128M','--max-scansize=512M','--follow-file-symlinks=0',$file]);
    $scan->setTimeout(180);$scan->run();
    $receipt['scan_exit']=$scan->getExitCode();
    if(!$scan->isSuccessful()||!preg_match('/Scanned files:\s+1\b/',$scan->getOutput())||!preg_match('/Infected files:\s+0\b/',$scan->getOutput())||!hash_equals($sha,hash_file('sha256',$file)))throw new RuntimeException('MALWARE_SCAN_OR_LIMIT_HOLD');
    $receipt['malware_scan']='NO_DETECTION_BOUNDED_OFFICIAL_SIGNATURE_SCAN';
    // No PDF viewer, OCR, network calls or interpretation of amounts. Reuse native catalogue inventory.
    $info=new Process(['pdfinfo',$file]);$info->setTimeout(30);$info->mustRun();
    if(!preg_match('/^Pages:\s+(\d+)\s*$/m',$info->getOutput(),$m)||(int)$m[1]!==1586)throw new RuntimeException('PHYSICAL_PAGE_COUNT_HOLD');
    $text=new Process(['pdftotext','-f','1','-l','15','-layout','-enc','UTF-8',$file,'-']);$text->setTimeout(60);
    $body='';$text->run(static function(string $type,string $chunk)use(&$body):void{
        if($type!==Process::OUT)return;
        if(strlen($body)+strlen($chunk)>2000000)throw new RuntimeException('NATIVE_PREFIX_LIMIT_HOLD');
        $body.=$chunk;
    });
    if(!$text->isSuccessful()||!hash_equals($sha,hash_file('sha256',$file)))throw new RuntimeException('NATIVE_PREFIX_OR_HASH_HOLD');
    $inventory=(new FullDocumentInventory)->inventory($body,15,true)+['source_sha256'=>strtoupper($sha),'engine'=>'NATIVE_PATH_POPPLER_PREFIX'];
    $catalogue=(new DocumentEvidenceCatalogue)->fromInventory('m01-perda-10-2024',$inventory);
    // Do not describe this bounded prefix as full document coverage.
    $catalogue['coverage']['scope']='NATIVE_PREFIX_PAGE_SAMPLE';
    $catalogue['coverage']['source_physical_pages']=1586;
    $catalogue['coverage']['sample_pages']=[1,15];
    $identity=(new PublicationIdentityHints)->fromCatalogue($catalogue,$sha);
    $h=$identity['headings'][0]??[];
    $annex=array_values(array_filter($identity['embedded_annex_candidates'],static fn($r)=>$r['annex_page']===13&&$r['annex_label']==='LAMPIRAN I'));
    $receipt['identity']=$identity;
    $receipt['physical_pages']=1586;
    if($identity['state']!=='CONTENT_HEADER_CANDIDATE'||($h['number']??null)!=='10'||($h['instrument_year']??null)!==2024||($h['issuer_text']??null)!=='KOTA YOGYAKARTA'||($h['fiscal_year']??null)!==2025||!$annex)throw new RuntimeException('REAL_CONTENT_IDENTITY_OR_EMBEDDED_ANNEX_HOLD');
    // Second exact regulation pin. Same narrowly scoped Art 42(b) QA, independently scanned.
    $amendSha='924a57950205cb5f31521b348c76cac4c6612e5e5fd055fee011bba6b17a4a76';
    $amendUrl='https://bpkad.jogjakota.go.id/assets/instansi/bpkad/files/peraturan-daerah-tentang-perubahan-apbd-tahun-anggaran-2025-19931.pdf';
    $amendFile=$root.'/pi/discovery/quarantine/'.$amendSha.'.pdf.bin';
    $bound=false;
    foreach(json_decode($state['payload'],true,512,JSON_THROW_ON_ERROR)['items'] as $item){
        $r=$item['last_success']??[];
        if(($r['sha256']??null)===$amendSha&&($r['final_url']??null)===$amendUrl&&($r['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($r['extraction_authorized']??null)===false)$bound=true;
    }
    if(!$bound||!is_file($amendFile)||is_link($amendFile)||!hash_equals($amendSha,hash_file('sha256',$amendFile)))throw new RuntimeException('AMENDMENT_PIN_HOLD');
    $amendScan=new Process(['clamscan','--official-db-only=yes','--fail-if-cvd-older-than=7','--scan-pdf=yes','--alert-encrypted=yes','--alert-exceeds-max=yes','--max-filesize=128M','--max-scansize=512M','--follow-file-symlinks=0',$amendFile]);
    $amendScan->setTimeout(180);$amendScan->run();
    $receipt['amendment_scan_exit']=$amendScan->getExitCode();
    if(!$amendScan->isSuccessful()||!preg_match('/Scanned files:\s+1\b/',$amendScan->getOutput())||!preg_match('/Infected files:\s+0\b/',$amendScan->getOutput())||!hash_equals($amendSha,hash_file('sha256',$amendFile)))throw new RuntimeException('AMENDMENT_SCAN_HOLD');
    $amendInfo=new Process(['pdfinfo',$amendFile]);$amendInfo->setTimeout(30);$amendInfo->mustRun();
    if(!preg_match('/^Pages:\s+(\d+)\s*$/m',$amendInfo->getOutput(),$m)||(int)$m[1]<3)throw new RuntimeException('AMENDMENT_PAGE_COUNT_HOLD');
    $amendPages=(int)$m[1];
    $amendText=new Process(['pdftotext','-f','1','-l','3','-layout','-enc','UTF-8',$amendFile,'-']);$amendText->setTimeout(60);$amendBody='';
    $amendText->run(static function(string $type,string $chunk)use(&$amendBody):void{if($type!==Process::OUT)return;if(strlen($amendBody)+strlen($chunk)>2000000)throw new RuntimeException('AMENDMENT_TEXT_LIMIT');$amendBody.=$chunk;});
    if(!$amendText->isSuccessful()||!hash_equals($amendSha,hash_file('sha256',$amendFile)))throw new RuntimeException('AMENDMENT_NATIVE_HOLD');
    $amendInventory=(new FullDocumentInventory)->inventory($amendBody,3,true)+['source_sha256'=>strtoupper($amendSha),'engine'=>'NATIVE_PATH_POPPLER_PREFIX'];
    $amendCatalogue=(new DocumentEvidenceCatalogue)->fromInventory('m01-perda-3-2025',$amendInventory);
    $amendCatalogue['coverage']['scope']='NATIVE_PREFIX_PAGE_SAMPLE';$amendCatalogue['coverage']['source_physical_pages']=$amendPages;$amendCatalogue['coverage']['sample_pages']=[1,3];
    $relation=(new PublicationIdentityHints)->versionCandidate($catalogue,$amendCatalogue,$sha,$amendSha);
    $receipt['version_relation']=$relation;
    if($relation['state']!=='EXPLICIT_CITED_BUDGET_VERSION_CANDIDATE'||($relation['amendment']['number']??null)!=='3'||($relation['amendment']['instrument_year']??null)!==2025)throw new RuntimeException('REAL_VERSION_RELATION_HOLD');
    $receipt['state']='PASS_BOUNDED_REAL_IDENTITY_VERSION_AND_EMBEDDED_ANNEX';
    echo 'PI_M01_CONTENT_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    echo "PI_M01_CONTENT=PASS_BOUNDED\n";exit(0);
}catch(Throwable $e){
    $receipt['reason']=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_CONTENT_QA_HOLD';
    echo 'PI_M01_CONTENT_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;exit(3);
}
