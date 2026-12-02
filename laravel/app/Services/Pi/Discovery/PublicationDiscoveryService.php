<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

use Spatie\Crawler\UrlParsers\LinkUrlParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/** Bounded index traversal and quarantine. Rights and content identity remain unassessed. */
final class PublicationDiscoveryService
{
    public function __construct(private OfficialSourceRegistry $registry,private SecurePublicationHttp $http,private OfficialIndexParser $parser,private PublicationCandidateCatalogue $catalogue){}
    public function run(string $seedId,bool $quarantine=false,int $budget=4):array
    {
        if($budget<1||$budget>8)throw new \InvalidArgumentException('DISCOVERY_BUDGET_HOLD');
        $seed=$this->registry->get($seedId);
        return Cache::lock('pi-discovery:seed:'.$seedId,600)->block(1,function()use($seed,$quarantine,$budget){
            $disk=Storage::disk('local');$allowed=$seed['allowed_hosts'];$pending=[$seed['url']];$seen=[];$receipts=[];$candidates=[];$attempts=[];
            while($pending&&count($seen)<$budget){
                $url=array_shift($pending);if(isset($seen[$url]))continue;$seen[$url]=true;
                try{
                    $r=$this->http->get($url,$allowed);
                    if($r['status']!==200||!str_starts_with(strtolower($r['headers']['content-type'][0]??''),'text/html'))throw new \RuntimeException('INDEX_HTTP_OR_MEDIA_HOLD');
                    $receipt=$this->parser->parse($r['body'],$r['final_url'],$allowed);
                    $receipt['seed_id']=$seed['id'];$receipt['jurisdiction']=$seed['jurisdiction'];$receipt['requested_url']=$url;$receipt['redirect_trail']=$r['redirect_trail'];
                    $receipts[]=$this->catalogue->persist($receipt,$disk);
                    foreach($receipt['candidates'] as $candidate)$candidates[$candidate['id']]=$candidate;
                    // Reuse Spatie link extraction without invoking its unguarded transport.
                    foreach((new LinkUrlParser)->extractUrls($r['body'],$r['final_url']) as $link){
                        if(count($pending)>=32)break;
                        if($link->malformedReason!==null)continue;
                        try{$this->http->host($link->url,$allowed);}catch(\RuntimeException){continue;}
                        $path=parse_url($link->url,PHP_URL_PATH)??'';
                        if(preg_match('~/(?:ipkd|ppid|dip|transparansi)(?:/|$)~i',$path)&&!isset($seen[$link->url])&&!in_array($link->url,$pending,true))$pending[]=$link->url;
                    }
                    $attempts[]=['url'=>$url,'state'=>'INDEX_READ','count'=>count($receipt['candidates'])];
                }catch(\Throwable $e){$attempts[]=['url'=>$url,'state'=>'HOLD','reason'=>$this->reason($e)];}
            }
            $downloads=[];
            if($quarantine){
                foreach(array_slice(array_values($candidates),0,$budget) as $c){
                    try{
                        $r=$this->http->get($c['url'],$allowed,33554432);
                        if($r['status']!==200)throw new \RuntimeException('DOCUMENT_HTTP_HOLD');
                        $mime=strtolower(trim(explode(';',$r['headers']['content-type'][0]??'')[0]));
                        if(!in_array($mime,['application/pdf','application/octet-stream'],true)||!str_starts_with($r['body'],'%PDF-')||!str_contains(substr($r['body'],-2048),'%%EOF'))throw new \RuntimeException('DOCUMENT_FORMAT_OR_LANDING_PAGE_HOLD');
                        $sha=$r['sha256'];$path='pi/discovery/quarantine/'.$sha.'.pdf.bin';
                        if(!$disk->exists($path)&&!$disk->put($path,$r['body']))throw new \RuntimeException('QUARANTINE_WRITE_HOLD');
                        if(!hash_equals($sha,hash('sha256',$disk->get($path))))throw new \RuntimeException('QUARANTINE_HASH_HOLD');
                        $downloads[]=['candidate_id'=>$c['id'],'state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','path'=>$path,'sha256'=>$sha,'size'=>strlen($r['body']),'final_url'=>$r['final_url'],'redirect_trail'=>$r['redirect_trail'],'rights'=>'UNASSESSED','malware_scan'=>'NOT_PERFORMED','content_identity'=>'UNASSESSED','extraction_authorized'=>false];
                    }catch(\Throwable $e){$downloads[]=['candidate_id'=>$c['id'],'state'=>'HOLD','reason'=>$this->reason($e)];}
                }
            }
            $result=['schema'=>'PI_PUBLIC_DISCLOSURE_RUN_V1','seed_id'=>$seed['id'],'state'=>$candidates?'DISCOVERY_PARTIAL':'DISCOVERY_HOLD','index_receipts'=>$receipts,'attempts'=>$attempts,'candidates'=>array_values($candidates),'downloads'=>$downloads,'pending_index_urls'=>$pending,'scope_complete'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            $bytes=json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            $path='pi/discovery/runs/'.hash('sha256',$bytes).'.json';
            if(!$disk->exists($path)&&!$disk->put($path,$bytes))throw new \RuntimeException('RUN_RECEIPT_WRITE_HOLD');
            if(!hash_equals(hash('sha256',$bytes),hash('sha256',$disk->get($path))))throw new \RuntimeException('RUN_RECEIPT_HASH_HOLD');
            return $result+['receipt_path'=>$path];
        });
    }
    private function reason(\Throwable $e):string
    {
        return preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_DISCOVERY_FAILURE';
    }
}
