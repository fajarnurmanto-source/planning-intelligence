<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Immutable candidate snapshots via existing Laravel filesystem; no document admission. */
final class PublicationCandidateCatalogue
{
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
