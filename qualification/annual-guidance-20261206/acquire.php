<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Cache\ArrayStore;
use App\Services\Pi\Discovery\SecurePublicationHttp;

$app=new Container;
$app->instance(RateLimiter::class,new RateLimiter(new Repository(new ArrayStore)));
Facade::setFacadeApplication($app);
$hosted=getenv('GITHUB_ACTIONS')==='true';
$dir=__DIR__.'/input';
if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('INPUT_DIRECTORY_HOLD');
if(is_link($dir))throw new RuntimeException('INPUT_DIRECTORY_SYMLINK_HOLD');
$reference=json_decode(file_get_contents(__DIR__.'/frozen-reference.json'),true,64,JSON_THROW_ON_ERROR);
$yearById=['REG-PMD10-2025'=>2026,'REG-PMD14-2026'=>2027];
$http=new SecurePublicationHttp;
$receipts=[];
foreach($reference['sources'] as $source){
    $year=$yearById[$source['id']]??throw new RuntimeException('UNKNOWN_REFERENCE_ID');
    $url=$source['url'];
    $pin=strtoupper($source['sha256']);
    $file=$dir.'/'.$year.'.pdf';
    $row=['target_year'=>$year,'source_id'=>$source['id'],'url'=>$url,'expected_sha256'=>$pin];
    try{
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$pin))throw new RuntimeException('INVALID_REFERENCE_PIN');
        if(is_link($file))throw new RuntimeException('INPUT_SYMLINK_HOLD');
        if(file_exists($file)){
            if(!is_file($file)||strtoupper(hash_file('sha256',$file))!==$pin)
                throw new RuntimeException('EXISTING_SOURCE_PIN_HOLD');
            $receipts[]=$row+['state'=>'REUSED_PINNED_INPUT','sha256'=>$pin,'bytes'=>filesize($file),
                'rights'=>'NOT_ASSESSED','local_processing'=>'PUBLIC_OFFICIAL_LEGAL_TEXT_QUALIFICATION_ONLY',
                'fresh_acquisition'=>false];
            continue;
        }
        $r=$http->get($url,['peraturan.bpk.go.id']);
        $row+=['http_status'=>$r['status'],'final_url'=>$r['final_url'],
            'content_type'=>substr((string)($r['headers']['content-type'][0]??''),0,160),
            'response_bytes'=>$r['size'],'response_sha256'=>strtoupper($r['sha256']),
            'redirect_trail'=>$r['redirect_trail']];
        if($r['status']!==200)throw new RuntimeException('OFFICIAL_HTTP_STATUS_HOLD');
        if(!str_starts_with($r['body'],'%PDF-'))throw new RuntimeException('OFFICIAL_PDF_NOT_RETURNED');
        if(!hash_equals($pin,strtoupper(hash('sha256',$r['body']))))throw new RuntimeException('SOURCE_PIN_MISMATCH');
        $stream=fopen($file,'xb');
        if($stream===false)throw new RuntimeException('EXISTING_SOURCE_NOT_OVERWRITTEN');
        try{
            $written=fwrite($stream,$r['body']);
            if($written!==strlen($r['body'])||!fflush($stream))throw new RuntimeException('INPUT_WRITE_HOLD');
        }catch(Throwable $e){
            fclose($stream);
            unlink($file);
            throw $e;
        }
        fclose($stream);
        if(strtoupper(hash_file('sha256',$file))!==$pin){unlink($file);throw new RuntimeException('INPUT_POSTWRITE_PIN_HOLD');}
        $receipts[]=$row+['state'=>'ACQUIRED_QUARANTINED','sha256'=>$pin,'bytes'=>$written,
            'rights'=>'NOT_ASSESSED','local_processing'=>'PUBLIC_OFFICIAL_LEGAL_TEXT_QUALIFICATION_ONLY',
            'fresh_acquisition'=>true];
    }catch(Throwable $e){
        $receipts[]=$row+['state'=>'EXTERNAL_OR_INPUT_HOLD','reason'=>$e->getMessage()];
    }
}
$ready=count($receipts)===count($yearById)&&count(array_filter($receipts,static fn($r)=>in_array($r['state'],['ACQUIRED_QUARANTINED','REUSED_PINNED_INPUT'],true)))===count($yearById);
$fresh=$ready&&count(array_filter($receipts,static fn($r)=>$r['fresh_acquisition']??false))===count($yearById);
$receipt=$hosted?'hosted-acquisition.json':'acquisition.json';
$result=['schema'=>'PI_ANNUAL_GUIDANCE_PINNED_ACQUISITION_V2','sources'=>$receipts,
    'ready_for_selected_native_qualification'=>$ready,'fresh_acquisition_pass'=>$fresh,
    'production_mutation'=>'NONE','production_admission'=>'DENIED'];
file_put_contents(__DIR__.'/'.$receipt,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
if(!$ready){fwrite(STDERR,"PI_ANNUAL_ACQUISITION_HOLD: exact pinned inputs incomplete\n");exit(3);}
