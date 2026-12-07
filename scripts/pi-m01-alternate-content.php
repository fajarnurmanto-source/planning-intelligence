<?php
declare(strict_types=1);
use App\Services\Pi\Development\FullDocumentInventory;
use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Discovery\PublicationIdentityHints;
use Symfony\Component\Process\Process;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
if(getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Linux')throw new RuntimeException('ISOLATED_CI_REQUIRED');
$root=realpath($argv[1]??'');
if(!is_string($root)||!str_starts_with($root,sys_get_temp_dir().DIRECTORY_SEPARATOR)||is_link($argv[1]))throw new RuntimeException('QA_ROOT_HOLD');
$pins=[
 ['seed'=>'yogyakarta-ipkd','url'=>'https://bpkad.jogjakota.go.id/assets/instansi/bpkad/files/peraturan-daerah-tentang-apbd-tahun-anggaran-2025-16547.pdf','sha'=>'699105e10b4626e18aeb6e792aec4b69721c211e766449af0e5d9fdab3f7d262'],
 ['seed'=>'yogyakarta-local-jdih-apbd','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2024pd3405010.pdf','sha'=>'979e6721f21f1dba7d393b2ba699a3abc5fe8a434376168b405457c6b5570e84']
];
$receipt=['state'=>'HOLD','rights_scope'=>'SPECIFIC_PUBLISHED_ENACTED_REGULATION_NATIVE_HEADER_QA_UU28_2014_ART42_B','production_admission'=>'DENIED','legal_authenticity'=>'NOT_ASSESSED','full_content_equivalence'=>'NOT_ASSESSED','byte_deduplication'=>false,'samples'=>[]];
try{
 foreach($pins as $pin){
  $f=$root.'/pi/discovery/quarantine/'.$pin['sha'].'.pdf.bin';
  $s=json_decode(file_get_contents($root.'/pi/discovery/frontier/'.$pin['seed'].'.json'),true,512,JSON_THROW_ON_ERROR);
  if(!hash_equals($s['sha256'],hash('sha256',$s['payload'])))throw new RuntimeException('FRONTIER_HASH_HOLD');
  $bound=false;foreach(json_decode($s['payload'],true,512,JSON_THROW_ON_ERROR)['items'] as $item){$v=$item['last_success']??[];if(($v['sha256']??null)===$pin['sha']&&($v['final_url']??null)===$pin['url']&&($v['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($v['extraction_authorized']??null)===false)$bound=true;}
  if(!$bound||!is_file($f)||is_link($f)||!hash_equals($pin['sha'],hash_file('sha256',$f)))throw new RuntimeException('PROVENANCE_HOLD');
  $scan=new Process(['clamscan','--official-db-only=yes','--fail-if-cvd-older-than=7','--scan-pdf=yes','--alert-encrypted=yes','--alert-exceeds-max=yes','--max-filesize=128M','--max-scansize=512M','--follow-file-symlinks=0',$f]);$scan->setTimeout(180);$scan->run();
  if(!$scan->isSuccessful()||!preg_match('/Scanned files:\s+1\b/',$scan->getOutput())||!preg_match('/Infected files:\s+0\b/',$scan->getOutput())||!hash_equals($pin['sha'],hash_file('sha256',$f)))throw new RuntimeException('SCAN_HOLD');
  $info=new Process(['pdfinfo',$f]);$info->setTimeout(30);$info->mustRun();
  if(!preg_match('/^Pages:\s+(\d+)\s*$/m',$info->getOutput(),$pm)||(int)$pm[1]!==1586)throw new RuntimeException('PAGE_COUNT_HOLD');
  $t=new Process(['pdftotext','-f','1','-l','3','-layout','-enc','UTF-8',$f,'-']);$t->setTimeout(60);$body='';
  $t->run(static function(string $type,string $chunk)use(&$body):void{if($type!==Process::OUT)return;if(strlen($body)+strlen($chunk)>2000000)throw new RuntimeException('TEXT_LIMIT');$body.=$chunk;});
  if(!$t->isSuccessful()||!hash_equals($pin['sha'],hash_file('sha256',$f)))throw new RuntimeException('NATIVE_HOLD');
  $inventory=(new FullDocumentInventory)->inventory($body,3,true)+['source_sha256'=>strtoupper($pin['sha']),'engine'=>'NATIVE_PATH_POPPLER_PREFIX'];
  $cat=(new DocumentEvidenceCatalogue)->fromInventory($pin['seed'],$inventory);$cat['coverage']['scope']='NATIVE_PREFIX_PAGE_SAMPLE';$cat['coverage']['source_physical_pages']=1586;$cat['coverage']['sample_pages']=[1,3];
  $id=(new PublicationIdentityHints)->fromCatalogue($cat,$pin['sha']);$h=$id['headings'][0]??[];
  if($id['state']!=='CONTENT_HEADER_CANDIDATE'||($h['instrument']??null)!=='PERATURAN DAERAH'||($h['issuer_text']??null)!=='KOTA YOGYAKARTA'||($h['number']??null)!=='10'||($h['instrument_year']??null)!==2024||($h['fiscal_year']??null)!==2025||!in_array('APBD',$h['title_hints']['type_candidates']??[],true))throw new RuntimeException('IDENTITY_HEADER_HOLD');
  $normalized=trim(preg_replace('/\s+/u',' ', $body)??'');
  $receipt['samples'][]=$pin+['scan_exit'=>0,'physical_pages'=>1586,'identity'=>$h,'sample_normalized_sha256'=>hash('sha256',$normalized),'sample_pages'=>[1,3]];
 }
 if($receipt['samples'][0]['identity']['identity_key']!==$receipt['samples'][1]['identity']['identity_key'])throw new RuntimeException('INSTRUMENT_IDENTITY_MISMATCH');
 $receipt['sample_text_equal']=$receipt['samples'][0]['sample_normalized_sha256']===$receipt['samples'][1]['sample_normalized_sha256'];
 $receipt['state']='PASS_SAME_INSTRUMENT_CONTENT_HEADER_DISTINCT_REPRESENTATIONS';
 echo 'PI_M01_ALTERNATE_CONTENT_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;exit(0);
}catch(Throwable $e){$receipt['reason']=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_HOLD';echo 'PI_M01_ALTERNATE_CONTENT_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;exit(3);}
