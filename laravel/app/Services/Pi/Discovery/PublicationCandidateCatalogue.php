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
     * Registered publishers and receipt-bound national navigation sources qualify.
     * Landing links require a bounded immutable chain to the exact catalogue occurrence.
     */
    public function publicSourcePolicy(string $seedId,array $item,array $result,\Illuminate\Contracts\Filesystem\Filesystem $disk):?array
    {
        try{
            $occurrence=$this->publicOccurrence($seedId,$item,$disk);
            $sourceItem=$occurrence['item'];
            $registry=new OfficialSourceRegistry;
            $dynamic=null;
            if(preg_match('/\Anational-\d{2,4}-[a-f0-9]{24}\z/D',$seedId)){
                $dynamic=$this->navigationPublicSeed($seedId,$sourceItem,$disk,$registry);
                if($dynamic===null)return null;
                $seed=$dynamic;
            }else $seed=$registry->get($seedId);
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
            foreach($occurrence['landings'] as $landing){
                foreach($landing['redirect_trail'] as $hop)$officialHost($hop['url']);
                $officialHost($landing['child_url']);
            }
            $basis=[];
            $restricted=static fn(string $label):bool=>(bool)preg_match('/\b(?:rahasia|confidential|restricted|dikecualikan|data pribadi|internal only|terbatas|not for distribution)\b/iu',$label);
            foreach($sourceItem['provenance']??[] as $p){
                if(!is_array($p))return null;
                if($restricted((string)($p['label']??'')))return null;
                if(isset($p['catalogue_receipt_path'])){
                    $receipt=$this->verifiedRead($p['catalogue_receipt_path'],$disk);
                    if(($receipt['seed_id']??null)!==$seedId||($receipt['jurisdiction']??null)!==$seed['jurisdiction']
                        ||($receipt['state']??null)!=='DISCOVERY_CANDIDATES')continue;
                    if($dynamic!==null&&(($receipt['navigation_binding']??null)!==[
                            'directory_receipt_path'=>$seed['directory_receipt_path'],
                            'navigation_receipt_path'=>$seed['navigation_receipt_path'],
                            'jurisdiction_code'=>$seed['jurisdiction_code'],'portal_url'=>$seed['portal_url']]))continue;
                    foreach($receipt['candidates']??[] as $candidate){
                        if(($candidate['url']??null)!==$sourceItem['url']||($candidate['id']??null)!==($p['id']??null)
                            ||($candidate['label']??null)!==($p['label']??null)
                            ||($candidate['state']??null)!=='PUBLIC_LINK_FOUND'
                            ||($candidate['index_sha256']??null)!==($receipt['index_sha256']??null))continue;
                        if($restricted($candidate['label']))return null;
                        // Public-source provenance does not depend on the document
                        // type recognizer. Unknown types retain UNVERIFIED_PUBLIC_COPY;
                        // they never acquire legal identity or extraction admission here.
                        if(trim($candidate['label'])==='')continue;
                        $officialHost($candidate['index_url']);
                        $basis[]=['kind'=>'OFFICIAL_CATALOGUE_OCCURRENCE','catalogue_receipt_path'=>$p['catalogue_receipt_path'],
                            'id'=>$candidate['id'],'label'=>$candidate['label'],'index_url'=>$candidate['index_url']]
                            +($dynamic!==null?['navigation_binding'=>$receipt['navigation_binding']]:[]);
                    }
                }elseif(($p['discovery_method']??null)==='EXPLICIT_OBSERVED_OFFICIAL_LINK'){
                    foreach($seed['observed_documents']??[] as $v){
                        if($v['url']!==$sourceItem['url']||($p['label']??null)!==$v['label']
                            ||($p['publisher_reference']??null)!==$v['publisher_reference'])continue;
                        $officialHost($v['publisher_reference']);
                        $basis[]=['kind'=>'REGISTERED_OFFICIAL_LINK','label'=>$v['label'],'index_url'=>$v['publisher_reference']];
                    }
                }
            }
            if(!$basis)return null;
            if($occurrence['landings'])$basis[]=['kind'=>'OFFICIAL_LANDING_CHAIN','observations'=>$occurrence['landings']];
            return ['classification'=>'PUBLIC_OFFICIAL_INTERNAL_USE','seed_id'=>$seedId,'jurisdiction'=>$seed['jurisdiction'],
                'url'=>$url,'final_url'=>$result['final_url'],'source_sha256'=>strtoupper($result['sha256']),
                'basis'=>$basis,'manual_rights_review_required_for_internal_use'=>false,
                'document_stage'=>'UNVERIFIED_PUBLIC_COPY','malware_privacy_restriction_review'=>'PENDING',
                'extraction_authorized'=>false,'production_admission'=>'DENIED'];
        }catch(\RuntimeException|\InvalidArgumentException|\JsonException $e){return null;}
    }

    /** Resolve only hash-bound observed links, never caller claims or mutable parent IDs. */
    private function publicOccurrence(string $seed,array $item,\Illuminate\Contracts\Filesystem\Filesystem $disk):array
    {
        $landings=[];$seen=[];
        while(true){
            $provenance=array_values($item['provenance']??[]);
            $landing=array_values(array_filter($provenance,static fn($p)=>is_array($p)&&isset($p['parent_url'])));
            if(!$landing)return ['item'=>$item,'landings'=>$landings];
            // Ambiguous or mixed lineage is held instead of choosing a favourable parent.
            if(count($provenance)!==1||count($landings)>=3)throw new \RuntimeException('PUBLIC_LANDING_LINEAGE_HOLD');
            $p=$landing[0];$path=$p['landing_receipt_path']??'';
            if(!is_string($path)||!preg_match('~\Api/discovery/observations/([a-f0-9]{64})\.json\z~D',$path,$m)
                ||isset($seen[$path])||!$disk->exists($path))throw new \RuntimeException('PUBLIC_LANDING_RECEIPT_HOLD');
            $seen[$path]=true;$raw=$disk->get($path);
            if(!is_string($raw)||strlen($raw)>2000000||!hash_equals($m[1],hash('sha256',$raw)))throw new \RuntimeException('PUBLIC_LANDING_HASH_HOLD');
            $receipt=json_decode($raw,true,64,JSON_THROW_ON_ERROR);$r=$receipt['result']??[];
            $parent=$p['parent_url'];$child=$item['url']??null;
            if(!is_string($parent)||($receipt['schema']??null)!=='PI_PUBLICATION_OBSERVATION_V1'
                ||($receipt['seed_id']??null)!==$seed||($receipt['kind']??null)!=='DOCUMENT'
                ||($receipt['url']??null)!==$parent||($receipt['item_id']??null)!==hash('sha256','DOCUMENT'."\0".$parent)
                ||($receipt['production_admission']??null)!=='DENIED'||($r['state']??null)!=='LANDING_PAGE_RESOLVED_CANDIDATES'
                ||!preg_match('/\A[a-f0-9]{64}\z/D',$r['sha256']??'')||($r['sha256']??null)!==($p['landing_page_sha256']??null)
                ||!is_int($r['size']??null)||$r['size']<1||$r['size']>8000000
                ||!is_array($r['links']??null)||count($r['links'])<1||count($r['links'])>16||($r['count']??null)!==count($r['links'])
                ||!is_string($child)||($r['links'][$child]??null)!==($p['link_element']??null)
                ||!in_array($p['link_element']??null,['a','iframe','embed','object'],true)
                ||!is_array($r['landing_provenance']??null))throw new \RuntimeException('PUBLIC_LANDING_BINDING_HOLD');
            $trail=$r['redirect_trail']??[];
            if(!is_array($trail)||!array_is_list($trail)||count($trail)<1||count($trail)>4
                ||($trail[0]['url']??null)!==$parent||($trail[count($trail)-1]['url']??null)!==($r['final_url']??null))
                throw new \RuntimeException('PUBLIC_LANDING_REDIRECT_HOLD');
            foreach($trail as $i=>$hop){
                if(!is_array($hop)||!is_string($hop['url']??null)
                    ||($i===count($trail)-1?($hop['status']??null)!==200:!in_array($hop['status']??null,[301,302,303,307,308],true)))
                    throw new \RuntimeException('PUBLIC_LANDING_REDIRECT_HOLD');
            }
            $landings[]=['observation_receipt_path'=>$path,'parent_url'=>$parent,'child_url'=>$child,
                'landing_page_sha256'=>$r['sha256'],'link_element'=>$p['link_element'],'redirect_trail'=>$trail];
            $item=['kind'=>'DOCUMENT','url'=>$parent,'provenance'=>$r['landing_provenance']];
        }
    }

    /** Revalidate immutable directory and portal receipts using the existing
     * national navigation validator. No dependency on the mutable frontier.
     * Child indexes require exact observed links in immutable parent receipts.
     */
    private function navigationPublicSeed(string $id,array $item,\Illuminate\Contracts\Filesystem\Filesystem $disk,
        OfficialSourceRegistry $registry):?array
    {
        $matches=[];
        foreach($item['provenance']??[] as $p){
            if(!is_array($p)||!is_string($p['catalogue_receipt_path']??null))continue;
            $receipt=$this->verifiedRead($p['catalogue_receipt_path'],$disk);
            if(($receipt['seed_id']??null)!==$id||($receipt['state']??null)!=='DISCOVERY_CANDIDATES')continue;
            $b=$receipt['navigation_binding']??null;
            if(!is_array($b)||!is_string($b['portal_url']??null)||!is_string($b['navigation_receipt_path']??null)
                ||!is_string($b['directory_receipt_path']??null)
                ||!preg_match('/\A\d{2,4}\z/D',(string)($b['jurisdiction_code']??'')))continue;
            $nav=$this->verifiedRead($b['navigation_receipt_path'],$disk);
            if(($nav['directory_receipt_path']??null)!==$b['directory_receipt_path'])continue;
            $validated=$registry->navigationSeeds(['items'=>[[
                'kind'=>'INDEX','url'=>$b['portal_url'],'status'=>'COMPLETE',
                'provenance'=>[['jurisdiction_code'=>$b['jurisdiction_code']]],
                'last_result'=>['qualification'=>'PORTAL_NAVIGATION_EVIDENCE','jurisdiction_code'=>$b['jurisdiction_code'],
                    'receipt_path'=>$b['navigation_receipt_path'],'sha256'=>$nav['index_sha256']??null]
            ]]],$this,$disk);
            $lineage=[$receipt];$root=$receipt;$seen=[$p['catalogue_receipt_path']=>true];
            while(!isset($validated['seeds'][$root['requested_url']??''])){
                $parents=$root['index_parent_provenance']??[];
                if(!is_array($parents))continue 2;
                $parents=array_values(array_filter($parents,static fn($v)=>is_array($v)&&isset($v['parent_index_receipt_path'])));
                if(count($parents)!==1||count($lineage)>3)continue 2;
                $parent=array_values($parents)[0];$parentPath=$parent['parent_index_receipt_path']??null;
                if(!is_string($parentPath)||isset($seen[$parentPath]))continue 2;
                $seen[$parentPath]=true;$previous=$this->verifiedRead($parentPath,$disk);
                if(($previous['seed_id']??null)!==$id||($previous['jurisdiction']??null)!==($receipt['jurisdiction']??null)
                    ||($previous['navigation_binding']??null)!==$b
                    ||($parent['index_sha256']??null)!==($previous['index_sha256']??null)
                    ||!is_array($previous['index_links']??null)||count($previous['index_links'])>32
                    ||!in_array($root['requested_url']??null,$previous['index_links'],true))continue 2;
                $parentTrail=$previous['redirect_trail']??[];
                if(!is_array($parentTrail)||!array_is_list($parentTrail)||!$parentTrail)continue 2;
                if(($parent['found_on']??null)!==($parentTrail[count($parentTrail)-1]['url']??null))continue 2;
                $lineage[]=$previous;$root=$previous;
            }
            $seed=$validated['seeds'][$root['requested_url']??'']??null;
            if(!is_array($seed)||$seed['id']!==$id||$seed['jurisdiction']!==($receipt['jurisdiction']??null)
                ||$seed['directory_receipt_path']!==$b['directory_receipt_path']
                ||$seed['navigation_receipt_path']!==$b['navigation_receipt_path'])continue;
            $guard=new SecurePublicationHttp;
            foreach($lineage as $indexReceipt){
                $trail=$indexReceipt['redirect_trail']??[];
                if(!is_array($trail)||!array_is_list($trail)||count($trail)<1||count($trail)>4
                    ||($trail[0]['url']??null)!==($indexReceipt['requested_url']??null))continue 2;
                foreach($trail as $i=>$hop){
                    if(!is_array($hop)||!is_string($hop['url']??null))continue 3;
                    $guard->host($hop['url'],$seed['allowed_hosts']);
                    if($i===count($trail)-1?($hop['status']??null)!==200:!in_array($hop['status']??null,[301,302,303,307,308],true))continue 3;
                }
            }
            $leafTrail=$receipt['redirect_trail'];$final=$leafTrail[count($leafTrail)-1]['url'];
            $occurrences=array_values(array_filter($receipt['candidates']??[],static fn($v)=>
                ($v['url']??null)===($item['url']??null)&&($v['id']??null)===($p['id']??null)
                &&($v['label']??null)===($p['label']??null)&&($v['index_url']??null)===$final));
            if(count($occurrences)!==1)continue;
            $key=hash('sha256',json_encode($seed,JSON_THROW_ON_ERROR));
            $matches[$key]=$seed;
        }
        return count($matches)===1?reset($matches):null;
    }

    /** Bounded single link of an immutable official observation chain. The
     * routing receipt does not grant rights, download, or extraction admission.
     */
    public function verifiedHistoryLink(string $path,string $seed,string $item,string $expectedSha,int $notAfter,\Illuminate\Filesystem\FilesystemAdapter $disk):array
    {
        if(!preg_match('~\Api/discovery/observations/([a-f0-9]{64})\.json\z~D',$path,$m)
            ||!preg_match('/\A[a-z0-9-]{1,80}\z/D',$seed)||!preg_match('/\A[a-f0-9]{64}\z/D',$item)
            ||!preg_match('/\A[a-f0-9]{64}\z/D',$expectedSha)||!$disk->exists($path))
            throw new \RuntimeException('PUBLIC_HISTORY_PATH_HOLD');
        $raw=$disk->get($path);
        if(!is_string($raw)||strlen($raw)>2000000||!hash_equals($m[1],hash('sha256',$raw)))
            throw new \RuntimeException('PUBLIC_HISTORY_HASH_HOLD');
        $r=json_decode($raw,true,64,JSON_THROW_ON_ERROR);$v=$r['result']??null;
        $url=$r['url']??null;$at=$r['observed_at']??null;$previous=$r['previous_receipt_path']??null;$prior=$r['prior_sha256']??null;
        if(($r['schema']??null)!=='PI_PUBLICATION_OBSERVATION_V1'||($r['production_admission']??null)!=='DENIED'
            ||($r['seed_id']??null)!==$seed||($r['item_id']??null)!==$item||($r['kind']??null)!=='DOCUMENT'
            ||!is_string($url)||hash('sha256','DOCUMENT'."\0".$url)!==$item||!is_int($at)||$at<0||$at>$notAfter
            ||!is_array($v)||($v['sha256']??null)!==$expectedSha
            ||($previous===null&&($r['previous_history_scope']??null)==='HASH_BOUND')
            ||($previous!==null&&(!is_string($previous)||$previous===$path||!preg_match('~\Api/discovery/observations/[a-f0-9]{64}\.json\z~D',$previous)
                ||!is_string($prior)||!preg_match('/\A[a-f0-9]{64}\z/D',$prior)||($r['previous_history_scope']??null)!=='HASH_BOUND')))
            throw new \RuntimeException('PUBLIC_HISTORY_BINDING_HOLD');
        return ['receipt'=>$path,'seed_id'=>$seed,'item_id'=>$item,'sha256'=>$expectedSha,'observed_at'=>$at,
            'previous'=>$previous,'prior_sha256'=>$prior,'history_scope'=>$r['previous_history_scope']??null,
            'eligible'=>($v['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'
                &&($v['public_source_policy']['classification']??null)==='PUBLIC_OFFICIAL_INTERNAL_USE',
            'policy'=>$v['public_source_policy']??null];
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
