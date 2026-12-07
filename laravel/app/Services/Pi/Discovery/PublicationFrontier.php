<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Persistent bounded frontier. All writes occur under the service's seed lock. */
final class PublicationFrontier
{
    public function load(\Illuminate\Filesystem\FilesystemAdapter $disk,string $seed):array
    {
        $path=$this->path($seed);
        if(!$disk->exists($path))return ['schema'=>'PI_DISCOVERY_FRONTIER_V1','seed_id'=>$seed,'items'=>[]];
        $raw=$disk->get($path);
        if(!is_string($raw)||strlen($raw)>16000000)throw new \RuntimeException('FRONTIER_SIZE_HOLD');
        $envelope=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_string($envelope['payload']??null)||!hash_equals(hash('sha256',$envelope['payload']),$envelope['sha256']??''))throw new \RuntimeException('FRONTIER_INTEGRITY_HOLD');
        $state=json_decode($envelope['payload'],true,512,JSON_THROW_ON_ERROR);
        if(($state['schema']??null)!=='PI_DISCOVERY_FRONTIER_V1'||($state['seed_id']??null)!==$seed||!is_array($state['items']??null)||count($state['items'])>10000)throw new \RuntimeException('FRONTIER_SCOPE_HOLD');
        return $state;
    }
    public function save(\Illuminate\Filesystem\FilesystemAdapter $disk,array $state):void
    {
        if(count($state['items'])>10000)throw new \RuntimeException('FRONTIER_COUNT_HOLD');
        $payload=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $bytes=json_encode(['sha256'=>hash('sha256',$payload),'payload'=>$payload],JSON_THROW_ON_ERROR);
        if(strlen($bytes)>16000000)throw new \RuntimeException('FRONTIER_SIZE_HOLD');
        $path=$this->path($state['seed_id']);$tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
        if(!$disk->put($tmp,$bytes)||$disk->get($tmp)!==$bytes)throw new \RuntimeException('FRONTIER_STAGE_HOLD');
        // Same-directory native atomic replacement; never delete the previous checkpoint on failure.
        if(!rename($disk->path($tmp),$disk->path($path))){$disk->delete($tmp);throw new \RuntimeException('FRONTIER_PUBLISH_HOLD');}
        if($disk->get($path)!==$bytes)throw new \RuntimeException('FRONTIER_VERIFY_HOLD');
    }
    public function enqueue(array &$state,string $kind,string $url,array $provenance=[],int $depth=0):void
    {
        if(!in_array($kind,['INDEX','DOCUMENT'],true)||$depth<0||$depth>3)throw new \RuntimeException('FRONTIER_KIND_HOLD');
        $key=hash('sha256',$kind."\0".$url);
        if(!isset($state['items'][$key])){
            if(count($state['items'])>=10000)throw new \RuntimeException('FRONTIER_COUNT_HOLD');
            $state['items'][$key]=['kind'=>$kind,'url'=>$url,'depth'=>$depth,'status'=>'PENDING','attempts'=>0,'next_at'=>0,'provenance'=>[],'last_result'=>null];
        }
        if($provenance){
            // Preserve source and labelled occurrence, not a new frontier entry per volatile HTML observation.
            // Immutable catalogue receipts retain every prior candidate snapshot.
            if(isset($provenance['index_url'],$provenance['label'],$provenance['catalogue_receipt_path'])){
                $id=hash('sha256',json_encode(['catalogue-occurrence-v1',$provenance['index_url'],$provenance['label'],$provenance['url']??$url,$provenance['index_year']??null,$provenance['catalogue_year']??null],JSON_THROW_ON_ERROR));
                $provenance['first_catalogue_receipt_path']=$state['items'][$key]['provenance'][$id]['first_catalogue_receipt_path']??$provenance['catalogue_receipt_path'];
            }elseif($kind==='INDEX'&&isset($provenance['found_on'],$provenance['parent_index_receipt_path'])){
                $id=hash('sha256',json_encode(['index-occurrence-v1',$provenance['found_on'],$url],JSON_THROW_ON_ERROR));
            }elseif(isset($provenance['parent_url'],$provenance['landing_page_sha256'])){
                $id=hash('sha256',json_encode(['landing-occurrence-v1',$provenance['parent_url'],$url],JSON_THROW_ON_ERROR));
            }else{
                $id=hash('sha256',json_encode($provenance,JSON_THROW_ON_ERROR));
            }
            if(!isset($state['items'][$key]['provenance'][$id])&&count($state['items'][$key]['provenance'])>=100)throw new \RuntimeException('FRONTIER_PROVENANCE_LIMIT');
            $state['items'][$key]['provenance'][$id]=$provenance;
        }
    }
    public function due(array $state,string $kind,int $limit,int $now):array
    {
        $out=[];
        foreach($state['items'] as $key=>$item){
            if($item['kind']!==$kind||!in_array($item['status'],['PENDING','RETRY','COMPLETE'],true)||$item['next_at']>$now)continue;
            $out[$key]=$item;
        }
        // Oldest due item first; stable ties preserve discovery order.
        uasort($out,static function(array $a,array $b)use($kind):int{
            $due=$a['next_at']<=>$b['next_at'];
            if($due!==0)return $due;
            // A resolved child PDF must not wait behind thousands of landing pages.
            if($kind==='DOCUMENT'&&$a['status']==='PENDING'&&$b['status']==='PENDING')return (int)($b['depth']>0)<=>(int)($a['depth']>0);
            return 0;
        });
        return array_slice($out,0,$limit,true);
    }
    public function complete(array &$state,string $key,array $result,int $now):void
    {
        $item=&$state['items'][$key];$item['status']='COMPLETE';$item['attempts']=0;$item['last_result']=$result;$item['last_success']=$result;$item['last_success_at']=$now;$item['next_at']=$now+($item['kind']==='INDEX'?86400:604800);
    }
    public function fail(array &$state,string $key,string $reason,int $now):void
    {
        $item=&$state['items'][$key];$item['attempts']++;if(!isset($item['last_success'])&&isset($item['last_result']['sha256']))$item['last_success']=$item['last_result'];$item['last_result']=['reason'=>$reason];
        $permanent=in_array($reason,['ROBOTS_DISALLOWED','URL_HOST_HOLD','URL_SCHEME_AUTHORITY_HOLD','DNS_NONPUBLIC_HOLD','DOCUMENT_FORMAT_OR_LANDING_PAGE_HOLD','BODY_SIZE_LIMIT','LANDING_PAGE_SIZE_LIMIT','DNS_PIN_MISMATCH','TLS_VERIFICATION_OR_HANDSHAKE_HOLD'],true);
        $item['status']=$permanent||$item['attempts']>=5?'HOLD':'RETRY';
        $item['next_at']=$now+min(86400,60*(2**min(10,$item['attempts'])));
    }
    private function path(string $seed):string
    {
        if(!preg_match('/\A[a-z0-9-]{1,80}\z/D',$seed))throw new \RuntimeException('FRONTIER_SEED_HOLD');
        return 'pi/discovery/frontier/'.$seed.'.json';
    }
}
