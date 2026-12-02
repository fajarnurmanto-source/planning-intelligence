<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

use Spatie\Crawler\UrlParsers\LinkUrlParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/** Persistent, bounded, official-source discovery. Acquired bytes are quarantined, not admitted. */
final class PublicationDiscoveryService
{
    public function __construct(private OfficialSourceRegistry $registry,private SecurePublicationHttp $http,private OfficialIndexParser $parser,private PublicationCandidateCatalogue $catalogue,private PublicationFrontier $frontier){}
    public function run(string $seedId,bool $quarantine=false,int $budget=4):array
    {
        if($budget<1||$budget>8)throw new \InvalidArgumentException('DISCOVERY_BUDGET_HOLD');
        $seed=$this->registry->get($seedId);
        return Cache::lock('pi-discovery:seed:'.$seedId,1800)->block(1,function()use($seed,$quarantine,$budget){
            $disk=Storage::disk('local');$allowed=$seed['allowed_hosts'];$now=time();$deadline=microtime(true)+180;
            $state=$this->frontier->load($disk,$seed['id']);
            foreach(array_merge([$seed['url']],$seed['alternate_indexes']??[]) as $url){
                $this->http->host($url,$allowed);$this->frontier->enqueue($state,'INDEX',$url);
            }
            $receipts=[];$candidates=[];$attempts=[];$downloads=[];
            $this->frontier->save($disk,$state);
            foreach($this->frontier->due($state,'INDEX',$budget,$now) as $key=>$item){
                if(microtime(true)>$deadline)break;
                $url=$item['url'];$next=$state;$diagnostics=null;$path=null;
                try{
                    $r=$this->http->get($url,$allowed);
                    if($r['status']!==200||!str_starts_with(strtolower($r['headers']['content-type'][0]??''),'text/html'))throw new \RuntimeException('INDEX_HTTP_OR_MEDIA_HOLD');
                    $receipt=$this->parser->parse($r['body'],$r['final_url'],$allowed,$seed['kind']);
                    $receipt['seed_id']=$seed['id'];$receipt['jurisdiction']=$seed['jurisdiction'];$receipt['requested_url']=$url;$receipt['redirect_trail']=$r['redirect_trail'];
                    // Provision links guide discovery; they are never legal findings.
                    foreach($receipt['candidates'] as &$candidate){
                        $candidate['obligation_hints']=$this->registry->obligationHints($candidate['identity_hints']['type_candidates']??[]);
                        $candidate['obligation_assessment']='UNASSESSED';
                    }
                    unset($candidate);
                    $path=$this->catalogue->persist($receipt,$disk);
                    $diagnostics=['index_sha256'=>$receipt['index_sha256'],'final_url'=>$r['final_url'],'receipt_path'=>$path]+($receipt['diagnostics']??[]);
                    foreach($receipt['candidates'] as $candidate){
                        $this->http->host($candidate['url'],$allowed);
                        $this->frontier->enqueue($next,'DOCUMENT',$candidate['url'],$candidate);
                    }
                    $found=0;
                    if($item['depth']<3)foreach((new LinkUrlParser)->extractUrls($r['body'],$r['final_url']) as $link){
                        if($found>=32)break;
                        if($link->malformedReason!==null)continue;
                        try{$this->http->host($link->url,$allowed);}catch(\RuntimeException){continue;}
                        $linkPath=parse_url($link->url,PHP_URL_PATH)??'';
                        if(preg_match('~/(?:ipkd|ppid|dip|transparansi)(?:[./_-]|$)~i',$linkPath)&&!preg_match('~\.(?:pdf|xlsx|docx)$~i',$linkPath)){
                            $this->frontier->enqueue($next,'INDEX',$link->url,['found_on'=>$r['final_url'],'index_sha256'=>$r['sha256']],$item['depth']+1);$found++;
                        }
                    }
                    if(!$receipt['candidates']&&$found===0)throw new \RuntimeException('INDEX_SCHEMA_OR_EMPTY_HOLD');
                    $this->frontier->complete($next,$key,['receipt_path'=>$path,'sha256'=>$r['sha256'],'candidate_count'=>count($receipt['candidates'])],$now);
                    $state=$next;$receipts[]=$path;
                    foreach($receipt['candidates'] as $candidate)$candidates[$candidate['id']]=$candidate;
                    $attempts[]=['url'=>$url,'state'=>'INDEX_READ','count'=>count($receipt['candidates'])];
                }catch(\Throwable $e){$reason=$this->reason($e);$this->frontier->fail($state,$key,$reason,$now);$attempts[]=['url'=>$url,'state'=>'HOLD','reason'=>$reason]+($diagnostics===null?[]:['index_diagnostics'=>$diagnostics]);}
                $this->frontier->save($disk,$state);
            }
            if($quarantine)foreach($this->frontier->due($state,'DOCUMENT',$budget,$now) as $key=>$item){
                if(microtime(true)>$deadline)break;
                $next=$state;$spool=null;$stage=null;
                try{
                    $spool=tmpfile();
                    if($spool===false)throw new \RuntimeException('SPOOL_OPEN_HOLD');
                    $r=$this->http->get($item['url'],$allowed,134217728,$spool);
                    if($r['status']!==200)throw new \RuntimeException('DOCUMENT_HTTP_HOLD');
                    $mime=strtolower(trim(explode(';',$r['headers']['content-type'][0]??'')[0]));
                    if($mime==='text/html'&&$item['depth']<3){
                        if($r['size']>8000000)throw new \RuntimeException('LANDING_PAGE_SIZE_LIMIT');
                        $html=stream_get_contents($spool);
                        if(!is_string($html)||strlen($html)!==$r['size'])throw new \RuntimeException('SPOOL_READ_HOLD');
                        $found=0;
                        foreach((new LinkUrlParser)->extractUrls($html,$r['final_url']) as $link){
                            if($found>=16)break;
                            if($link->malformedReason!==null)continue;
                            try{$this->http->host($link->url,$allowed);}catch(\RuntimeException){continue;}
                            if(!preg_match('~\.pdf$~i',parse_url($link->url,PHP_URL_PATH)??''))continue;
                            $this->frontier->enqueue($next,'DOCUMENT',$link->url,['parent_url'=>$item['url'],'landing_page_sha256'=>$r['sha256'],'parent_provenance'=>array_keys($item['provenance'])],$item['depth']+1);$found++;
                        }
                        if(!$found)throw new \RuntimeException('LANDING_PAGE_NO_QUALIFIED_PDF');
                        $result=['state'=>'LANDING_PAGE_RESOLVED_CANDIDATES','count'=>$found,'sha256'=>$r['sha256'],'final_url'=>$r['final_url']];
                    }else{
                        $head=fread($spool,5);
                        if(fseek($spool,max(0,$r['size']-2048),SEEK_SET)!==0)throw new \RuntimeException('SPOOL_SEEK_HOLD');
                        $tail=stream_get_contents($spool);
                        if(!in_array($mime,['application/pdf','application/octet-stream'],true)||$head!=='%PDF-'||!is_string($tail)||!str_contains($tail,'%%EOF'))throw new \RuntimeException('DOCUMENT_FORMAT_OR_LANDING_PAGE_HOLD');
                        $sha=$r['sha256'];$path='pi/discovery/quarantine/'.$sha.'.pdf.bin';
                        if(!$disk->exists($path)){
                            $stage=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
                            if(!rewind($spool)||!$disk->put($stage,$spool)||!hash_equals($sha,hash_file('sha256',$disk->path($stage))))throw new \RuntimeException('QUARANTINE_STAGE_HOLD');
                            if(!rename($disk->path($stage),$disk->path($path)))throw new \RuntimeException('QUARANTINE_PUBLISH_HOLD');
                        }
                        if(!hash_equals($sha,hash_file('sha256',$disk->path($path))))throw new \RuntimeException('QUARANTINE_HASH_HOLD');
                        $result=['state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','path'=>$path,'sha256'=>$sha,'size'=>$r['size'],'final_url'=>$r['final_url'],'redirect_trail'=>$r['redirect_trail'],'rights'=>'UNASSESSED','malware_scan'=>'NOT_PERFORMED','content_identity'=>'UNASSESSED','extraction_authorized'=>false];
                    }
                    $prior=$item['last_success']['sha256']??$item['last_result']['sha256']??null;
                    $result['prior_sha256']=$prior;$result['changed']=$prior!==null&&$prior!==$result['sha256'];
                    $this->frontier->complete($next,$key,$result,$now);$state=$next;$downloads[]=['item_id'=>$key]+$result;
                }catch(\Throwable $e){$reason=$this->reason($e);$this->frontier->fail($state,$key,$reason,$now);$downloads[]=['item_id'=>$key,'state'=>'HOLD','reason'=>$reason];}
                finally{if(is_resource($spool))fclose($spool);if($stage!==null&&$disk->exists($stage))$disk->delete($stage);}
                $this->frontier->save($disk,$state);
            }
            $counts=[];foreach($state['items'] as $item){$k=$item['kind'].'_'.$item['status'];$counts[$k]=($counts[$k]??0)+1;}
            $result=['schema'=>'PI_PUBLIC_DISCLOSURE_RUN_V2','seed_id'=>$seed['id'],'state'=>$candidates||($counts['DOCUMENT_COMPLETE']??0)>0?'DISCOVERY_PARTIAL':'DISCOVERY_HOLD','index_receipts'=>$receipts,'attempts'=>$attempts,'candidates'=>array_values($candidates),'downloads'=>$downloads,'frontier_counts'=>$counts,'scope_complete'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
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
