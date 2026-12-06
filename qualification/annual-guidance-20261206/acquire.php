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
// Public publisher links observed on 6 December 2026. These are independent
// manifestations, NOT an assumed match to the BPK reference bytes.
$alternatives=[
    2026=>[
        ['publisher'=>'BPKAD Provinsi Sumatera Barat',
         'catalogue'=>'https://bpkad.sumbarprov.go.id/keputusan-menteri-dalam-negeri/',
         'url'=>'https://cloud-bpkad.sumbarprov.go.id/nextcloud/s/FxLYkFseybCAAQm/download/PMDN%20Nomor%2010%20Tahun%202025%20tentang%20RKPD%20Tahun%202026.pdf',
         'hosts'=>['cloud-bpkad.sumbarprov.go.id'],'observed_pages'=>133],
    ],
    2027=>[
        ['publisher'=>'JDIH Kabupaten Ciamis',
         'catalogue'=>'https://jdih.ciamiskab.go.id/id/produk-hukum/peraturan-menteri-dalam-negeri-nomor-14-tahun-2026-tentang-pedoman-penyusunan-rencana-kerja-pemerintah-daerah-tahun-2027',
         'url'=>'https://situ.ciamiskab.go.id/jdih/produk-hukum/download/eyJpdiI6ImtuRHNmWVc3aUZ4Wmd1OVBXUzFwTVE9PSIsInZhbHVlIjoicnZrVmlmR3pQNncvZG8yZDFETit3Wm5LQjluYUxwSHdoVS9iWXJqcVZsNVJmY0Fkb2NzeDBRa1lqT0dNbUxXUXVMVzFKbFNmV0xpcCtTOGNqbzNrVXlYZEN0Z0hCZE03M2I1NFNsVjA4amM9IiwibWFjIjoiNGVjNDU3ZGZlYTUyOTNmZmY5MDlkYjVkZThlZTQ4N2MzMjRmMGVmMjdhZmM1N2VjYmQ5ZWVmZDk5ZTZkZmMzZiIsInRhZyI6IiJ9',
         'hosts'=>['situ.ciamiskab.go.id'],'observed_pages'=>116,
         'observation'=>'Publisher watermarked SALINAN; identity observed, byte equivalence not established'],
    ],
];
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
        $primary=['publisher'=>'JDIH BPK','catalogue'=>null,'url'=>$url,'hosts'=>['peraturan.bpk.go.id']];
        // Hosted BPK requests returned 403 for both years on run 47589908367.
        // Do not blindly repeat restricted requests. Local access remains allowed
        // through the same secure transport. Explicit recheck is opt-in for a
        // later qualification window, not a bypass of the provider's restrictions.
        $retryPrimary=getenv('PI_ANNUAL_RECHECK_BPK')==='true';
        $candidates=$hosted&&!$retryPrimary?($alternatives[$year]??[]):array_merge([$primary],$alternatives[$year]??[]);
        $attempts=[];
        if($hosted&&!$retryPrimary)$attempts[]=['publisher'=>'JDIH BPK','url'=>$url,
            'state'=>'DEFERRED_PREVIOUS_HTTP_403','prior_run'=>47589908367];
        $selected=null;
        foreach($candidates as $candidate){
            $attempt=['publisher'=>$candidate['publisher'],'catalogue'=>$candidate['catalogue'],
                'url'=>$candidate['url'],'observed_pages'=>$candidate['observed_pages']??null];
            try{
                $r=$http->get($candidate['url'],$candidate['hosts']);
                $attempt+=['http_status'=>$r['status'],'final_url'=>$r['final_url'],
                    'content_type'=>substr((string)($r['headers']['content-type'][0]??''),0,160),
                    'response_bytes'=>$r['size'],'response_sha256'=>strtoupper($r['sha256']),
                    'redirect_trail'=>$r['redirect_trail']];
                if($r['status']!==200)throw new RuntimeException('OFFICIAL_HTTP_STATUS_HOLD');
                if(!str_starts_with($r['body'],'%PDF-'))throw new RuntimeException('OFFICIAL_PDF_NOT_RETURNED');
                if(!hash_equals($pin,strtoupper(hash('sha256',$r['body'])))){
                    // Record distinct manifestation, without writing to the exact
                    // pinned input path or silently replacing the frozen reference.
                    $attempts[]=$attempt+['state'=>'ALTERNATE_PDF_DISTINCT_MANIFESTATION_REVIEW_REQUIRED',
                        'rights'=>'NOT_ASSESSED','native_qualification_authorized'=>false];
                    continue;
                }
                $attempts[]=$attempt+['state'=>'EXACT_REFERENCE_PIN_MATCH'];
                $selected=$attempt;
                break;
            }catch(Throwable $e){
                $attempts[]=$attempt+['state'=>'SOURCE_HOLD','reason'=>$e->getMessage()];
            }
        }
        $row['attempts']=$attempts;
        if($selected===null)throw new RuntimeException('NO_EXACT_PINNED_OFFICIAL_INPUT');
        $row+=['selected_publisher'=>$selected['publisher'],'selected_url'=>$selected['url'],
            'final_url'=>$selected['final_url'],'http_status'=>$selected['http_status']];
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
$result=['schema'=>'PI_ANNUAL_GUIDANCE_PINNED_ACQUISITION_V3','sources'=>$receipts,
    'ready_for_selected_native_qualification'=>$ready,'fresh_acquisition_pass'=>$fresh,
    'production_mutation'=>'NONE','production_admission'=>'DENIED'];
file_put_contents(__DIR__.'/'.$receipt,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
if(!$ready){fwrite(STDERR,"PI_ANNUAL_ACQUISITION_HOLD: exact pinned inputs incomplete\n");exit(3);}
