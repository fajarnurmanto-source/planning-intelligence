<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Cache\ArrayStore;
use App\Services\Pi\Discovery\SecurePublicationHttp;
$app=new Container;$app->instance(RateLimiter::class,new RateLimiter(new Repository(new ArrayStore)));
Facade::setFacadeApplication($app);
$dir=__DIR__.'/input';if(!is_dir($dir))mkdir($dir,0700);
$sources=[2026=>'https://peraturan.bpk.go.id/Download/383215/Permendagri%20Nomor%2010%20Tahun%202025.pdf',2027=>'https://peraturan.bpk.go.id/Download/421769/permendagri_no_14_tahun_2026.pdf'];
$http=new SecurePublicationHttp;$receipts=[];
foreach($sources as $year=>$url){
 try{$r=$http->get($url,['peraturan.bpk.go.id']);if($r['status']!==200||!str_starts_with($r['body'],'%PDF-'))throw new RuntimeException('OFFICIAL_PDF_NOT_RETURNED');$file=$dir.'/'.$year.'.pdf';if(file_exists($file))throw new RuntimeException('EXISTING_SOURCE_NOT_OVERWRITTEN');file_put_contents($file,$r['body']);$receipts[]=['target_year'=>$year,'state'=>'ACQUIRED_QUARANTINED','url'=>$url,'final_url'=>$r['final_url'],'sha256'=>strtoupper(hash('sha256',$r['body'])),'bytes'=>strlen($r['body']),'rights'=>'NOT_ASSESSED','local_processing'=>'PUBLIC_OFFICIAL_LEGAL_TEXT_QUALIFICATION_ONLY'];}
 catch(Throwable $e){$receipts[]=['target_year'=>$year,'state'=>'EXTERNAL_SOURCE_HOLD','url'=>$url,'reason'=>$e->getMessage()];}
}
$receipt=getenv('GITHUB_ACTIONS')==='true'?'hosted-acquisition.json':'acquisition.json';
file_put_contents(__DIR__.'/'.$receipt,json_encode(['sources'=>$receipts,'production_mutation'=>'NONE','production_admission'=>'DENIED'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode($receipts,JSON_UNESCAPED_SLASHES)."\n";
