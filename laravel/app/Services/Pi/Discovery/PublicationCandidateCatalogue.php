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
}
