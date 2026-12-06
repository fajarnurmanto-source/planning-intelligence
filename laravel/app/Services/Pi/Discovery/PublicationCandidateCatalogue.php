<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Immutable candidate snapshots via existing Laravel filesystem; no document admission. */
final class PublicationCandidateCatalogue
{
    public function verifiedRead(string $path,\Illuminate\Contracts\Filesystem\Filesystem $disk):array
    {
        if(!preg_match('~\Api/discovery/index/([a-f0-9]{64})\.json\z~D',$path,$m)||!$disk->exists($path))throw new \RuntimeException('CATALOGUE_READ_PATH_HOLD');
        $raw=$disk->get($path);
        if(!is_string($raw)||strlen($raw)>16000000||!hash_equals($m[1],hash('sha256',$raw)))throw new \RuntimeException('CATALOGUE_READ_HASH_HOLD');
        $r=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(!in_array($r['state']??null,['DISCOVERY_CANDIDATES','INDEX_SCHEMA_OR_EMPTY_HOLD'],true)||($r['numeric_admission']??null)!==0||($r['production_admission']??null)!=='DENIED')throw new \RuntimeException('CATALOGUE_READ_SCOPE_HOLD');
        return $r;
    }
    /** Hash-linked immutable successful observations, including actual prior identity, not only current state. */
    public function persistObservation(string $seed,string $key,array $item,array $result,int $now,\Illuminate\Contracts\Filesystem\Filesystem $disk):string
    {
        if(!preg_match('/\A[a-z0-9-]{1,80}\z/D',$seed)||!preg_match('/\A[a-f0-9]{64}\z/D',$key)||$key!==hash('sha256',$item['kind']."\0".$item['url'])||!preg_match('/\A[a-f0-9]{64}\z/D',$result['sha256']??''))throw new \RuntimeException('OBSERVATION_BINDING_HOLD');
        $prior=$item['last_success']??null;$previous=$prior['observation_receipt_path']??null;
        if($previous!==null){
            if(!preg_match('~\Api/discovery/observations/([a-f0-9]{64})\.json\z~D',$previous,$m)||!$disk->exists($previous))throw new \RuntimeException('OBSERVATION_PREDECESSOR_HOLD');
            $raw=$disk->get($previous);
            if(!is_string($raw)||strlen($raw)>2000000||!hash_equals($m[1],hash('sha256',$raw)))throw new \RuntimeException('OBSERVATION_PREDECESSOR_HASH_HOLD');
            $v=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            if(($v['seed_id']??null)!==$seed||($v['item_id']??null)!==$key||($v['result']['sha256']??null)!==($prior['sha256']??null))throw new \RuntimeException('OBSERVATION_PREDECESSOR_SCOPE_HOLD');
        }
        $receipt=['schema'=>'PI_PUBLICATION_OBSERVATION_V1','seed_id'=>$seed,'item_id'=>$key,'kind'=>$item['kind'],'url'=>$item['url'],'observed_at'=>$now,'previous_receipt_path'=>$previous,'prior_sha256'=>$prior['sha256']??null,'previous_candidate_fingerprint'=>$prior['candidate_fingerprint']??null,'previous_history_scope'=>$previous!==null?'HASH_BOUND':($prior!==null?'LEGACY_CHECKPOINT_ONLY':'FIRST_OBSERVATION'),'result'=>$result,'production_admission'=>'DENIED'];
        $bytes=json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if(strlen($bytes)>2000000)throw new \RuntimeException('OBSERVATION_SIZE_HOLD');
        $path='pi/discovery/observations/'.hash('sha256',$bytes).'.json';
        if(!$disk->exists($path)&&!$disk->put($path,$bytes))throw new \RuntimeException('OBSERVATION_WRITE_HOLD');
        if($disk->get($path)!==$bytes)throw new \RuntimeException('OBSERVATION_HASH_HOLD');
        return $path;
    }
    public function persist(array $receipt,\Illuminate\Contracts\Filesystem\Filesystem $disk):string
    {
        if(!in_array($receipt['state']??null,['DISCOVERY_CANDIDATES','INDEX_SCHEMA_OR_EMPTY_HOLD'],true)||($receipt['numeric_admission']??null)!==0||($receipt['production_admission']??null)!=='DENIED')throw new \RuntimeException('CATALOGUE_CONTRACT_HOLD');
        $bytes=json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $path='pi/discovery/index/'.hash('sha256',$bytes).'.json';
        if($disk->exists($path)){
            if(!hash_equals(hash('sha256',$bytes),hash('sha256',$disk->get($path))))throw new \RuntimeException('CATALOGUE_HASH_CONFLICT');
        }else if(!$disk->put($path,$bytes)||!hash_equals(hash('sha256',$bytes),hash('sha256',$disk->get($path))))throw new \RuntimeException('CATALOGUE_WRITE_HOLD');
        return $path;
    }

    /** Scoped public-use classification, not permission to extract or publish quarantined bytes.
     * Only a registered publisher's exact catalogue occurrence or explicit observed link qualifies.
     * Unknown, landing-page-only and dynamically discovered publishers remain held here.
     */
    public function publicSourcePolicy(string $seedId,array $item,array $result,\Illuminate\Contracts\Filesystem\Filesystem $disk):?array
    {
        try{
            $seed=(new OfficialSourceRegistry)->get($seedId);
            $http=new SecurePublicationHttp;
            if(($item['kind']??null)!=='DOCUMENT'||($result['state']??null)!=='DOCUMENT_HASH_VERIFIED_QUARANTINE'
                ||($result['extraction_authorized']??null)!==false
                ||!preg_match('/\A[a-f0-9]{64}\z/D',$result['sha256']??'')
                ||($result['path']??null)!=='pi/discovery/quarantine/'.$result['sha256'].'.pdf.bin'
                ||!is_int($result['size']??null)||$result['size']<5||$result['size']>134217728)return null;
            $officialHost=static function(string $url)use($http,$seed):void{
                $host=$http->host($url,$seed['allowed_hosts']);
                if(!str_ends_with($host,'.go.id'))throw new \RuntimeException('PUBLIC_SOURCE_HOST_HOLD');
            };
            $url=$item['url'];$officialHost($url);$officialHost($result['final_url']);
            $trail=$result['redirect_trail']??[];
            if(!is_array($trail)||!array_is_list($trail)||count($trail)<1||count($trail)>4
                ||($trail[0]['url']??null)!==$url||($trail[count($trail)-1]['url']??null)!==$result['final_url'])return null;
            foreach($trail as $i=>$hop){
                $officialHost($hop['url']);
                if($i===count($trail)-1?($hop['status']??null)!==200:!in_array($hop['status']??null,[301,302,303,307,308],true))return null;
            }
            $basis=[];
            $restricted=static fn(string $label):bool=>(bool)preg_match('/\b(?:rahasia|confidential|restricted|dikecualikan|data pribadi|internal only|terbatas|not for distribution)\b/iu',$label);
            foreach($item['provenance']??[] as $p){
                if(!is_array($p))return null;
                if($restricted((string)($p['label']??'')))return null;
                if(isset($p['catalogue_receipt_path'])){
                    $receipt=$this->verifiedRead($p['catalogue_receipt_path'],$disk);
                    if(($receipt['seed_id']??null)!==$seedId||($receipt['jurisdiction']??null)!==$seed['jurisdiction']
                        ||($receipt['state']??null)!=='DISCOVERY_CANDIDATES')continue;
                    foreach($receipt['candidates']??[] as $candidate){
                        if(($candidate['url']??null)!==$url||($candidate['id']??null)!==($p['id']??null)
                            ||($candidate['label']??null)!==($p['label']??null)
                            ||($candidate['state']??null)!=='PUBLIC_LINK_FOUND'
                            ||($candidate['index_sha256']??null)!==($receipt['index_sha256']??null))continue;
                        if($restricted($candidate['label']))return null;
                        if(empty($candidate['identity_hints']['type_candidates']))continue;
                        $officialHost($candidate['index_url']);
                        $basis[]=['kind'=>'OFFICIAL_CATALOGUE_OCCURRENCE','catalogue_receipt_path'=>$p['catalogue_receipt_path'],
                            'id'=>$candidate['id'],'label'=>$candidate['label'],'index_url'=>$candidate['index_url']];
                    }
                }elseif(($p['discovery_method']??null)==='EXPLICIT_OBSERVED_OFFICIAL_LINK'){
                    foreach($seed['observed_documents']??[] as $v){
                        if($v['url']!==$url||($p['label']??null)!==$v['label']
                            ||($p['publisher_reference']??null)!==$v['publisher_reference'])continue;
                        $officialHost($v['publisher_reference']);
                        $basis[]=['kind'=>'REGISTERED_OFFICIAL_LINK','label'=>$v['label'],'index_url'=>$v['publisher_reference']];
                    }
                }
            }
            if(!$basis)return null;
            return ['classification'=>'PUBLIC_OFFICIAL_INTERNAL_USE','seed_id'=>$seedId,'jurisdiction'=>$seed['jurisdiction'],
                'url'=>$url,'final_url'=>$result['final_url'],'source_sha256'=>strtoupper($result['sha256']),
                'basis'=>$basis,'manual_rights_review_required_for_internal_use'=>false,
                'document_stage'=>'UNVERIFIED_PUBLIC_COPY','malware_privacy_restriction_review'=>'PENDING',
                'extraction_authorized'=>false,'production_admission'=>'DENIED'];
        }catch(\RuntimeException|\InvalidArgumentException|\JsonException $e){return null;}
    }

    /** Server-only retained-original lookup. No HTTP, tenant exposure or extraction admission.
     * Old receipts lacking a policy remain on their historical quarantine path.
     */
    public function verifiedPublicOriginal(string $path,\Illuminate\Filesystem\FilesystemAdapter $disk):array
    {
        if(!preg_match('~\Api/discovery/observations/([a-f0-9]{64})\.json\z~D',$path,$m)
            ||!$disk->exists($path))throw new \RuntimeException('PUBLIC_ORIGINAL_RECEIPT_HOLD');
        $raw=$disk->get($path);
        if(!is_string($raw)||strlen($raw)>2000000||!hash_equals($m[1],hash('sha256',$raw)))
            throw new \RuntimeException('PUBLIC_ORIGINAL_RECEIPT_HASH_HOLD');
        $r=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $result=$r['result']??[];$url=$r['url']??null;
        if(($r['schema']??null)!=='PI_PUBLICATION_OBSERVATION_V1'||($r['production_admission']??null)!=='DENIED'
            ||($r['kind']??null)!=='DOCUMENT'||!is_string($url)
            ||($r['item_id']??null)!==hash('sha256','DOCUMENT'."\0".$url)
            ||!is_array($result['public_source_provenance']??null)||!is_array($result['public_source_policy']??null))
            throw new \RuntimeException('PUBLIC_ORIGINAL_SCOPE_HOLD');
        $policy=$this->publicSourcePolicy($r['seed_id'],['kind'=>'DOCUMENT','url'=>$url,
            'provenance'=>$result['public_source_provenance']],$result,$disk);
        if($policy===null||$policy!==$result['public_source_policy'])throw new \RuntimeException('PUBLIC_ORIGINAL_POLICY_HOLD');
        $relative=$result['path'];$original=$disk->path($relative);
        // Every ancestor must be an actual directory, never a symbolic link;
        // effective Windows ACL/reparse protection remains an operator gate.
        $root=rtrim($disk->path(''),'/\\');
        $expected=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
        $normalize=static fn(string $v):string=>DIRECTORY_SEPARATOR==='\\'?strtolower(str_replace('\\','/',$v)):$v;
        if($normalize($original)!==$normalize($expected)||!is_file($original)||is_link($original)
            ||realpath($original)===false||$normalize(realpath($original))!==$normalize($expected))
            throw new \RuntimeException('PUBLIC_ORIGINAL_PATH_HOLD');
        for($p=dirname($original);; $p=dirname($p)){
            if(!is_dir($p)||is_link($p))throw new \RuntimeException('PUBLIC_ORIGINAL_PATH_HOLD');
            if(dirname($p)===$p)break;
        }
        if(filesize($original)!==$result['size']||!hash_equals($result['sha256'],hash_file('sha256',$original)))
            throw new \RuntimeException('PUBLIC_ORIGINAL_HASH_HOLD');
        return ['state'=>'RETAINED_PUBLIC_ORIGINAL_VERIFIED','path'=>$relative,'sha256'=>$result['sha256'],
            'size'=>$result['size'],'observation_receipt_path'=>$path,'source_policy'=>$policy,
            'observation_receipt'=>$raw,
            'network_used'=>false,'extraction_authorized'=>false,'production_admission'=>'DENIED'];
    }
}
