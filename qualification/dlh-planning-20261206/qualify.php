<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';

use App\Services\Pi\Discovery\SecurePublicationHttp;
use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Cache\ArrayStore;

// Frozen selected visual observations, established before first native attempt.
// This is a selected lexical qualification, NOT a certified table transcription.
$refs=[
    ['id'=>'DLH-RENSTRA','url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf','pages'=>124,'page'=>101,'expected_sha256'=>'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD','target_literal'=>'45','unit'=>'Kelompok'],
    ['id'=>'DLH-RENJA','url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf','pages'=>82,'page'=>58,'expected_sha256'=>'4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901','target_literal'=>'27','unit'=>'Kelompok'],
];
$only=getenv('PI_DLH_ONLY');
if($only!==false&&$only!==''){
 if(!in_array($only,['DLH-RENSTRA','DLH-RENJA'],true))throw new RuntimeException('SOURCE_SCOPE_HOLD');
 $refs=array_values(array_filter($refs,static fn($r)=>$r['id']===$only));
}
$dir=getenv('PI_DLH_INPUT');
if(!is_string($dir)||$dir===''||!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('INPUT_DIRECTORY_HOLD');
$mode=$argv[1]??'';
$receipt=static function(string $name,array $data):void{
    $raw=json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    $file=__DIR__.'/'.$name.'.json';
    if(is_link($file)||file_exists($file))throw new RuntimeException('RECEIPT_EXISTS_HOLD');
    if(file_put_contents($file,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('RECEIPT_WRITE_HOLD');
    echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
};
$gates=['rights'=>'NOT_ASSESSED','numeric_admission'=>0,'legal_harmonization'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
$refHash=strtoupper(hash_file('sha256',__FILE__));
if($mode==='acquire'){
    $app=new Container;
    $app->instance(RateLimiter::class,new RateLimiter(new Repository(new ArrayStore)));
    Facade::setFacadeApplication($app);
    $http=new SecurePublicationHttp;$rows=[];$hostHold=null;
    foreach($refs as $ref){
        $row=$ref+['publisher'=>'Dinas Lingkungan Hidup Kota Yogyakarta','catalogue'=>'https://lingkunganhidup.jogjakota.go.id/download/'];
        if($hostHold!==null){$rows[]=$row+['state'=>'DEFERRED_HOST_HOLD','reason'=>$hostHold];continue;}
        $path=$dir.'/'.$ref['id'].'.pdf';$spool=null;$created=false;$out=null;
        try{
            if(file_exists($path)||is_link($path))throw new RuntimeException('EXISTING_INPUT_HOLD');
            $spool=tmpfile();if($spool===false)throw new RuntimeException('SPOOL_HOLD');
            $r=$http->get($ref['url'],['lingkunganhidup.jogjakota.go.id'],80*1024*1024,$spool);
            $row+=['http_status'=>$r['status'],'final_url'=>$r['final_url'],'redirect_trail'=>$r['redirect_trail'],'bytes'=>$r['size'],'response_sha256'=>strtoupper($r['sha256']),'content_type'=>substr((string)($r['headers']['content-type'][0]??''),0,160)];
            if(in_array($r['status'],[401,403,429,503],true))$hostHold='HTTP_'.$r['status'];
            if($r['status']!==200)throw new RuntimeException('HTTP_'.$r['status']);
            if(!str_starts_with(strtolower($row['content_type']),'application/pdf')||fread($spool,5)!=='%PDF-'||!rewind($spool))throw new RuntimeException('PDF_MEDIA_HOLD');
            if(!hash_equals($ref['expected_sha256'],$row['response_sha256']))throw new RuntimeException('SOURCE_VERSION_CHANGED_REVIEW_REQUIRED');
            $out=fopen($path,'xb');if($out===false)throw new RuntimeException('INPUT_WRITE_HOLD');
            $created=true;
            if(stream_copy_to_stream($spool,$out)!==$r['size']||!fflush($out))throw new RuntimeException('INPUT_WRITE_HOLD');
            fclose($out);$out=null;
            if(!hash_equals($row['response_sha256'],strtoupper(hash_file('sha256',$path))))throw new RuntimeException('INPUT_HASH_HOLD');
            if(!chmod($path,0444))throw new RuntimeException('INPUT_MODE_HOLD');
            $rows[]=$row+['state'=>'ACQUIRED_QUARANTINED','sha256'=>$row['response_sha256'],'prior_visual_copy_byte_equivalence'=>'NOT_ASSERTED','extraction_scope'=>'ISOLATED_SELECTED_QUALIFICATION_ONLY','internal_use_policy'=>'PUBLIC_OFFICIAL_INTERNAL_USE','manual_rights_review_required_for_internal_use'=>false,'policy_scope'=>'EXACT_OBSERVED_OFFICIAL_DLH_PUBLISHER_DOCUMENT_ONLY'];
            $created=false;
        }catch(Throwable $e){
            $reason=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_HOLD';
            if(preg_match('/\A(?:ROBOTS_|DNS_|TLS_|DOMAIN_RATE_LIMIT|CONNECTION_FAILED|TRANSFER_TIMEOUT)/',$reason))$hostHold=$reason;
            $rows[]=$row+['state'=>'ACQUISITION_HOLD','reason'=>$reason];
        }finally{
            if(is_resource($out))fclose($out);
            if(is_resource($spool))fclose($spool);
            if($created&&is_file($path)&&!is_link($path))unlink($path);
        }
    }
    $count=count(array_filter($rows,static fn($r)=>$r['state']==='ACQUIRED_QUARANTINED'));
    $receipt('acquisition-receipt',['schema'=>'PI_DLH_OFFICIAL_ACQUISITION_V1','reference_script_sha256'=>$refHash,'sources'=>$rows,'acquired_count'=>$count]+$gates);
    if($count===0)exit(3);
    exit(0);
}
if($mode!=='native')throw new RuntimeException('MODE_HOLD');
$a=json_decode(file_get_contents(__DIR__.'/acquisition-receipt.json'),true,64,JSON_THROW_ON_ERROR);
if(($a['schema']??null)!=='PI_DLH_OFFICIAL_ACQUISITION_V1'||($a['reference_script_sha256']??null)!==$refHash)throw new RuntimeException('ACQUISITION_RECEIPT_HOLD');
$rows=[];$reader=new DocumentEvidenceCatalogue;
foreach($refs as $ref){
    $row=$ref;$match=array_values(array_filter($a['sources'],static fn($x)=>$x['id']===$ref['id']&&$x['url']===$ref['url']));
    if(count($match)!==1||$match[0]['state']!=='ACQUIRED_QUARANTINED'){$rows[]=$row+['state'=>'HOLD_NO_INPUT'];continue;}
    try{
        $sha=$match[0]['sha256'];$path=$dir.'/'.$ref['id'].'.pdf';
        if(!is_file($path)||is_link($path)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||strtoupper(hash_file('sha256',$path))!==$sha)throw new RuntimeException('INPUT_PIN_HOLD');
        $doc=$reader->read($ref['id'],$path,$sha,$ref['pages']);
        $page=array_values(array_filter($doc['records'],static fn($r)=>str_starts_with($r['locator'],'pdf#page='.$ref['page'].'/line=')));
        $text=implode("\n",array_column($page,'text'));
        $compact=preg_replace('/\s+/u','',$text);
        $code=str_contains($compact,'2.11.11.2.01.0004');
        $unit=preg_match('/\bKelompok\b/iu',$text)===1;
        $literal=preg_match('/(?<![\d.,])'.preg_quote($ref['target_literal'],'/').'(?![\d.,])/u',$text)===1;
        $label=str_contains(mb_strtolower($compact),'pengelolaansampahberbasismasyarakat');
        $pass=$code&&$unit&&$literal&&$label;
        $rows[]=$row+['state'=>$pass?'SELECTED_PAGE_LEXICAL_SIGNALS_FOUND':'SELECTED_PAGE_LEXICAL_HOLD','sha256'=>$sha,'fragment_count'=>$doc['fragment_count'],'selected_page_records'=>count($page),'selected_page_text_sha256'=>strtoupper(hash('sha256',$text)),
            'signals'=>['code'=>$code,'unit'=>$unit,'target_literal_anywhere_on_page'=>$literal,'indicator_phrase'=>$label],
            'row_column_binding'=>'NOT_PERFORMED','target_cell_verified'=>false,'actual_results_asserted'=>false];
    }catch(Throwable $e){
        $rows[]=$row+['state'=>'NATIVE_HOLD','reason'=>preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'NATIVE_UNCLASSIFIED_HOLD'];
    }
}
$count=count(array_filter($rows,static fn($r)=>$r['state']==='SELECTED_PAGE_LEXICAL_SIGNALS_FOUND'));
$receipt('native-receipt',['schema'=>'PI_DLH_SELECTED_NATIVE_LEXICAL_V1','reference_script_sha256'=>$refHash,'sources'=>$rows,'selected_lexical_count'=>$count,'cell_acceptance'=>'OPEN','final_document_stage'=>'NOT_VERIFIED']+$gates);
if($count!==count($refs))exit(3);
