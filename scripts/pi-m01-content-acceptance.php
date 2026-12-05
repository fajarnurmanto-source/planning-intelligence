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
    // Separate official parent + annex files, exact observed hashes only. Scope:
    // published regulation and its identified public integral annex, native header QA.
    // No blanket rights grant or numerical admission; unknown or changed bytes HOLD.
    $pairRoot=realpath($argv[2]??'');
    if(!is_string($pairRoot)||!str_starts_with($pairRoot,sys_get_temp_dir().DIRECTORY_SEPARATOR)||is_link($argv[2]))throw new RuntimeException('PAIR_QA_ROOT_HOLD');
    $pairState=json_decode(file_get_contents($pairRoot.'/pi/discovery/frontier/tapteng-apbd-pair.json'),true,512,JSON_THROW_ON_ERROR);
    if(!hash_equals(hash('sha256',$pairState['payload']),$pairState['sha256']))throw new RuntimeException('PAIR_FRONTIER_HASH_HOLD');
    $pairItems=json_decode($pairState['payload'],true,512,JSON_THROW_ON_ERROR)['items'];
    $pins=[
        ['url'=>'https://tapteng.go.id/ipkd/v1/download/26','sha'=>'3f134a562ee169ba8d8290f9cca2843a10c30cb582da3a08bfd313a29002eeb1','pages'=>2,'id'=>'m01-tapteng-parent'],
        ['url'=>'https://tapteng.go.id/ipkd/v1/download/27','sha'=>'27332579198b73b2585a776264306932d124609243bea737b7117241ee12c8be','pages'=>1,'id'=>'m01-tapteng-annex']
    ];$pairCatalogues=[];$receipt['separate_annex_samples']=[];
    foreach($pins as $pin){
        $p=$pairRoot.'/pi/discovery/quarantine/'.$pin['sha'].'.pdf.bin';$bound=false;
        foreach($pairItems as $item){
            $v=$item['last_success']??[];
            if(($v['sha256']??null)===$pin['sha']&&($v['final_url']??null)===$pin['url']&&($v['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($v['extraction_authorized']??null)===false)$bound=true;
        }
        if(!$bound||!is_file($p)||is_link($p)||!hash_equals($pin['sha'],hash_file('sha256',$p)))throw new RuntimeException('PAIR_BYTES_OR_RECEIPT_HOLD');
        $scan=new Process(['clamscan','--official-db-only=yes','--fail-if-cvd-older-than=7','--scan-pdf=yes','--alert-encrypted=yes','--alert-exceeds-max=yes','--max-filesize=128M','--max-scansize=512M','--follow-file-symlinks=0',$p]);
        $scan->setTimeout(180);$scan->run();
        if(!$scan->isSuccessful()||!preg_match('/Scanned files:\s+1\b/',$scan->getOutput())||!preg_match('/Infected files:\s+0\b/',$scan->getOutput())||!hash_equals($pin['sha'],hash_file('sha256',$p)))throw new RuntimeException('PAIR_SCAN_HOLD');
        $info=new Process(['pdfinfo',$p]);$info->setTimeout(30);$info->mustRun();
        if(!preg_match('/^Pages:\s+(\d+)\s*$/m',$info->getOutput(),$pm)||(int)$pm[1]<$pin['pages'])throw new RuntimeException('PAIR_PAGE_COUNT_HOLD');
        $t=new Process(['pdftotext','-f','1','-l',(string)$pin['pages'],'-layout','-enc','UTF-8',$p,'-']);$t->setTimeout(60);$native='';
        $t->run(static function(string $type,string $chunk)use(&$native):void{if($type!==Process::OUT)return;if(strlen($native)+strlen($chunk)>2000000)throw new RuntimeException('PAIR_TEXT_LIMIT');$native.=$chunk;});
        if(!$t->isSuccessful()||!hash_equals($pin['sha'],hash_file('sha256',$p)))throw new RuntimeException('PAIR_NATIVE_OR_HASH_HOLD');
        $inventory=(new FullDocumentInventory)->inventory($native,$pin['pages'],true)+['source_sha256'=>strtoupper($pin['sha']),'engine'=>'NATIVE_PATH_POPPLER_PREFIX'];
        $cat=(new DocumentEvidenceCatalogue)->fromInventory($pin['id'],$inventory);
        $cat['coverage']['scope']='NATIVE_PREFIX_PAGE_SAMPLE';$cat['coverage']['source_physical_pages']=(int)$pm[1];$cat['coverage']['sample_pages']=[1,$pin['pages']];
        $pairCatalogues[]=$cat;$receipt['separate_annex_samples'][]=$pin+['scan_exit'=>0,'source_physical_pages'=>(int)$pm[1],'native_fragments'=>$cat['fragment_count']];
    }
    $receipt['separate_annex_scope']=['official_catalogue'=>'https://tapteng.go.id/ipkd/v1/ta-2025-tahun-ukur-2026/perda-apbd','rights_basis'=>'UU28/2014 Pasal42(b); specific published regulation and identified public integral annex, native header QA only','catalogue_label'=>'Peraturan Daerah tentang APBD','observed_parent_instrument'=>'PERATURAN BUPATI','catalogue_label_conflict'=>true];
    $pair=(new PublicationIdentityHints)->perkadaAnnexCandidate($pairCatalogues[0],$pairCatalogues[1],$pins[0]['sha'],$pins[1]['sha']);
    $receipt['separate_annex_relation']=$pair;
    if($pair['state']!=='EXPLICIT_PERKADA_BRIDGE_ANNEX_CANDIDATE'||($pair['parent']['number']??null)!=='2'||($pair['parent']['instrument_year']??null)!==2025||($pair['parent']['issuer_text']??null)!=='TAPANULI TENGAH')throw new RuntimeException('REAL_SEPARATE_ANNEX_HOLD');
    $receipt['separate_annex_acceptance']='PASS_BOUNDED_EXPLICIT_HEADER';
    $receipt['state']='PASS_BOUNDED_REAL_IDENTITY_VERSION_EMBEDDED_AND_SEPARATE_ANNEX';
    echo 'PI_M01_CONTENT_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    echo "PI_M01_CONTENT=PASS_BOUNDED\n";exit(0);
}catch(Throwable $e){
    $receipt['reason']=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_CONTENT_QA_HOLD';
    echo 'PI_M01_CONTENT_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;exit(3);
}
