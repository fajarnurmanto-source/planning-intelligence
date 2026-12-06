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
        return $this->runSeed($this->registry->get($seedId),$quarantine,$budget);
    }
    /** Bounded resume of receipt-bound same-host publication navigation. No extra crawler. */
    public function runNavigationBatch(bool $quarantine=false,int $budget=2):array
    {
        if($budget<1||$budget>4)throw new \InvalidArgumentException('NAVIGATION_BATCH_BUDGET_HOLD');
        return Cache::lock('pi-discovery:seed:national-navigation-indexes',1800)->block(1,function()use($quarantine,$budget){
            $disk=Storage::disk('local');
            $portal=$this->frontier->load($disk,'national-directory-portals');
            $validated=$this->registry->navigationSeeds($portal,$this->catalogue,$disk);
            $seeds=$validated['seeds'];$state=$this->frontier->load($disk,'national-navigation-indexes');$now=time();$deadline=microtime(true)+360;
            foreach($seeds as $url=>$seed)$this->frontier->enqueue($state,'INDEX',$url,['index_url'=>$seed['portal_url'],'url'=>$url,'label'=>$seed['label'],'catalogue_receipt_path'=>$seed['navigation_receipt_path'],'jurisdiction_code'=>$seed['jurisdiction_code'],'seed_id'=>$seed['id']]);
            $this->frontier->save($disk,$state);$runs=[];$verified=0;
            foreach($this->frontier->due($state,'INDEX',$budget,$now) as $key=>$item){
                if(microtime(true)>$deadline)break;
                try{
                    $seed=$seeds[$item['url']]??null;
                    if(!$seed)throw new \RuntimeException('NAVIGATION_SOURCE_CURRENTLY_UNQUALIFIED');
                    $r=$this->runSeed($seed,$quarantine,2);
                    $hashCount=0;
                    foreach($r['downloads'] as $d)if(($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($d['extraction_authorized']??null)===false&&$disk->exists($d['path'])&&hash_equals($d['sha256'],hash_file('sha256',$disk->path($d['path']))))$hashCount++;
                    $verified+=$hashCount;
                    $success=count($r['candidates'])>0||$hashCount>0||count(array_filter($r['downloads'],static fn($d)=>($d['state']??null)==='LANDING_PAGE_RESOLVED_CANDIDATES'))>0;
                    $entry=['state'=>$success?'SOURCE_WORK_OBSERVED':'NO_NEW_WORK_OR_HOLD','jurisdiction_code'=>$seed['jurisdiction_code'],'url'=>$seed['url'],'seed_id'=>$seed['id'],'receipt_path'=>$r['receipt_path'],'candidates'=>count($r['candidates']),'hash_verified'=>$hashCount,'frontier_counts'=>$r['frontier_counts']];
                    if($success){
                        $this->frontier->complete($state,$key,$entry,time());
                    }elseif(!isset($state['items'][$key]['last_success'])){
                        $this->frontier->fail($state,$key,'NAVIGATION_INDEX_NO_QUALIFIED_WORK',time());
                    }
                    $pending=($r['frontier_counts']['DOCUMENT_PENDING']??0)+($r['frontier_counts']['DOCUMENT_RETRY']??0);
                    if($quarantine&&$pending>0&&$state['items'][$key]['status']!=='HOLD')$state['items'][$key]['next_at']=time()+900;
                    elseif(!$success&&isset($state['items'][$key]['last_success']))$state['items'][$key]['next_at']=time()+86400;
                    $runs[]=$entry;
                }catch(\Throwable $e){
                    $reason=$this->reason($e);$this->frontier->fail($state,$key,$reason,time());$runs[]=['url'=>$item['url'],'state'=>'HOLD','reason'=>$reason];
                }
                $this->frontier->save($disk,$state);
            }
            $counts=[];foreach($state['items'] as $item)$counts[$item['status']]=($counts[$item['status']]??0)+1;
            return ['state'=>'BOUNDED_RECEIPT_BOUND_SOURCE_BATCH','qualified_source_candidates'=>count($seeds),'frontier_counts'=>$counts,'runs'=>$runs,'hash_verified_this_batch'=>$verified,'validation_holds'=>$validated['holds'],'conflicting_urls'=>$validated['conflicting_urls'],'scope_complete'=>false,'production_admission'=>'DENIED'];
        });
    }
    private function runSeed(array $seed,bool $quarantine,int $budget):array
    {
        if($budget<1||$budget>8)throw new \InvalidArgumentException('DISCOVERY_BUDGET_HOLD');
        return Cache::lock('pi-discovery:seed:'.$seed['id'],1800)->block(1,function()use($seed,$quarantine,$budget){
            $disk=Storage::disk('local');$allowed=$seed['allowed_hosts'];$now=time();$deadline=microtime(true)+180;
            $state=$this->frontier->load($disk,$seed['id']);
            foreach(array_merge([$seed['url']],$seed['alternate_indexes']??[]) as $url){
                $this->http->host($url,$allowed);$this->frontier->enqueue($state,'INDEX',$url);
            }
            $receipts=[];$candidates=[];$attempts=[];$downloads=[];
            // Explicit previously observed publisher PDF links survive index schema failures.
            // They never bypass the exact host, robots, DNS, TLS, transfer or quarantine gates.
            foreach($seed['observed_documents']??[] as $v){
                $this->http->host($v['url'],$allowed);$this->http->host($v['publisher_reference'],$allowed);
                $scope=$v['observation_scope']??null;
                $priorHash=$scope==='PUBLIC_OFFICIAL_PDF_PRIOR_HASH_VERIFIED';
                if(!preg_match('~\.pdf\z~i',parse_url($v['url'],PHP_URL_PATH)??'')
                    ||!preg_match('/\A20\d{2}-\d{2}-\d{2}\z/D',$v['observed_on']??'')
                    ||!in_array($scope,['PUBLIC_OFFICIAL_PDF_HEADER_OBSERVED_BYTES_NOT_VERIFIED','PUBLIC_OFFICIAL_SEARCH_INDEX_LINK_BYTES_NOT_VERIFIED','PUBLIC_OFFICIAL_PDF_PRIOR_HASH_VERIFIED'],true)
                    ||($priorHash&&(!is_string($v['observed_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$v['observed_sha256']))))
                    throw new \RuntimeException('OBSERVED_DOCUMENT_SCOPE_HOLD');
                // Prior observation hash is provenance, not a promise that the
                // current publisher bytes are unchanged. Normal HTTP and receipt gates still apply.
                $this->frontier->enqueue($state,'DOCUMENT',$v['url'],$v+['index_url'=>$seed['url'],'discovery_method'=>'EXPLICIT_OBSERVED_OFFICIAL_LINK','rights'=>'UNASSESSED','extraction_authorized'=>false]);
            }
            $this->frontier->save($disk,$state);
            // Keep discovery progressing, but reserve network capacity for already due PDFs.
            $indexBudget=$quarantine&&$this->frontier->due($state,'DOCUMENT',1,$now)?1:$budget;
            foreach($this->frontier->due($state,'INDEX',$indexBudget,$now) as $key=>$item){
                if(microtime(true)>$deadline)break;
                $url=$item['url'];$next=$state;$diagnostics=null;$path=null;
                try{
                    $r=$this->http->get($url,$allowed);
                    if($r['status']!==200||!str_starts_with(strtolower($r['headers']['content-type'][0]??''),'text/html'))throw new \RuntimeException('INDEX_HTTP_OR_MEDIA_HOLD');
                    $receipt=$this->parser->parse($r['body'],$r['final_url'],$allowed,$seed['kind']);
                    $receipt['seed_id']=$seed['id'];$receipt['jurisdiction']=$seed['jurisdiction'];$receipt['requested_url']=$url;$receipt['redirect_trail']=$r['redirect_trail'];
                    if(isset($seed['navigation_receipt_path']))$receipt['navigation_binding']=['directory_receipt_path'=>$seed['directory_receipt_path'],'navigation_receipt_path'=>$seed['navigation_receipt_path'],'jurisdiction_code'=>$seed['jurisdiction_code'],'portal_url'=>$seed['portal_url']];
                    // Service rules use the observation date, not the document's fiscal year.
                    $receipt['publication_service_rules']=$this->registry->publicationServiceRules(date('Y-m-d',$now),$seed['body_scope']??'REGENCY_OR_CITY');
                    if(($seed['jurisdiction_code']??null)&&strlen((string)$seed['jurisdiction_code'])===2)$receipt['publication_service_rules']=$this->registry->publicationServiceRules(date('Y-m-d',$now),'PROVINCE');
                    // Provision links guide discovery; they are never legal findings.
                    foreach($receipt['candidates'] as &$candidate){
                        $candidate['obligation_hints']=$this->registry->obligationHints($candidate['identity_hints']['type_candidates']??[]);
                        $candidate['obligation_assessment']='UNASSESSED';
                    }
                    unset($candidate);
                    $childIndexes=[];
                    if($item['depth']<3)foreach((new LinkUrlParser)->extractUrls($r['body'],$r['final_url']) as $link){
                        if(count($childIndexes)>=32)break;
                        if($link->malformedReason!==null)continue;
                        try{$this->http->host($link->url,$allowed);}catch(\RuntimeException){continue;}
                        $linkPath=parse_url($link->url,PHP_URL_PATH)??'';
                        if(preg_match('~/(?:ipkd|ppid|dip|transparansi)(?:[./_-]|$)~i',$linkPath)&&!preg_match('~\.(?:pdf|xlsx|docx)$~i',$linkPath))$childIndexes[$link->url]=true;
                    }
                    $receipt['index_links']=array_keys($childIndexes);
                    $receipt['index_parent_provenance']=array_values($item['provenance']);
                    $path=$this->catalogue->persist($receipt,$disk);
                    $diagnostics=['index_sha256'=>$receipt['index_sha256'],'final_url'=>$r['final_url'],'receipt_path'=>$path]+($receipt['diagnostics']??[]);
                    foreach($receipt['candidates'] as $candidate){
                        $this->http->host($candidate['url'],$allowed);
                        $this->frontier->enqueue($next,'DOCUMENT',$candidate['url'],$candidate+['catalogue_receipt_path'=>$path]);
                    }
                    $found=0;
                    foreach($childIndexes as $childUrl=>$_){
                        $this->frontier->enqueue($next,'INDEX',$childUrl,['found_on'=>$r['final_url'],'index_sha256'=>$r['sha256'],'parent_index_receipt_path'=>$path],$item['depth']+1);$found++;
                    }
                    if(!$receipt['candidates']&&$found===0)throw new \RuntimeException('INDEX_SCHEMA_OR_EMPTY_HOLD');
                    // Candidate fingerprint excludes layout, download counters and transient HTML bytes.
                    $occurrences=[];
                    foreach($receipt['candidates'] as $v)$occurrences[]=json_encode([$v['label'],$v['url'],$v['index_year']??null,$v['catalogue_year']??null,$v['declared_adoption_date']??null,$v['declared_upload_date']??null,$v['catalogue_date']??null],JSON_THROW_ON_ERROR);
                    sort($occurrences,SORT_STRING);
                    $fingerprint=hash('sha256',json_encode(array_values(array_unique($occurrences)),JSON_THROW_ON_ERROR));
                    $prior=$item['last_success']['candidate_fingerprint']??null;
                    $observation=['receipt_path'=>$path,'sha256'=>$r['sha256'],'candidate_count'=>count($receipt['candidates']),'candidate_fingerprint'=>$fingerprint,'prior_candidate_fingerprint'=>$prior,'candidate_change'=>$prior===null?'FIRST_OBSERVATION':($prior===$fingerprint?'UNCHANGED':'CHANGED')];
                    $observation['observation_receipt_path']=$this->catalogue->persistObservation($seed['id'],$key,$item,$observation,$now,$disk);
                    $this->frontier->complete($next,$key,$observation,$now);
                    $state=$next;$receipts[]=$path;
                    foreach($receipt['candidates'] as $candidate)$candidates[$candidate['id']]=$candidate;
                    $attempts[]=['url'=>$url,'state'=>'INDEX_READ','count'=>count($receipt['candidates'])]+$observation;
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
                        $links=$this->parser->landingPdfLinks($html,$r['final_url'],$allowed);
                        unset($links[$item['url']]);
                        if(!$links)throw new \RuntimeException('LANDING_PAGE_NO_QUALIFIED_PDF');
                        $result=['state'=>'LANDING_PAGE_RESOLVED_CANDIDATES','count'=>count($links),'sha256'=>$r['sha256'],
                            'size'=>$r['size'],'final_url'=>$r['final_url'],'redirect_trail'=>$r['redirect_trail'],
                            'links'=>$links,'landing_provenance'=>array_values($item['provenance'])];
                        // Persist the exact observed links before publishing children. A later
                        // intake can verify this chain without the frontier or another download.
                        $landingReceipt=$this->catalogue->persistObservation($seed['id'],$key,$item,$result,$now,$disk);
                        $found=0;
                        foreach($links as $pdfUrl=>$element){
                            try{$this->http->host($pdfUrl,$allowed);}catch(\RuntimeException){continue;}
                            if($pdfUrl===$item['url'])continue;
                            $this->frontier->enqueue($next,'DOCUMENT',$pdfUrl,['parent_url'=>$item['url'],'landing_page_sha256'=>$r['sha256'],'link_element'=>$element,'landing_receipt_path'=>$landingReceipt],$item['depth']+1);$found++;
                        }
                        if(!$found)throw new \RuntimeException('LANDING_PAGE_NO_QUALIFIED_PDF');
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
                    // Classification is separate from extraction authorization; retain the
                    // exact occurrence evidence for a subsequent no-network intake.
                    $policy=$this->catalogue->publicSourcePolicy($seed['id'],$item,$result,$disk);
                    if($result['state']==='DOCUMENT_HASH_VERIFIED_QUARANTINE')$result['public_source_provenance']=array_values($item['provenance']);
                    if($policy!==null)$result['public_source_policy']=$policy;
                    $prior=$item['last_success']['sha256']??$item['last_result']['sha256']??null;
                    $result['prior_sha256']=$prior;$result['changed']=$prior!==null&&$prior!==$result['sha256'];
                    $result['observation_receipt_path']=$this->catalogue->persistObservation($seed['id'],$key,$item,$result,$now,$disk);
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
