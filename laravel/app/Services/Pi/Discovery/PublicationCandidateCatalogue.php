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
