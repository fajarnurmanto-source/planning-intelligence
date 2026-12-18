<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Bounded orchestration for registered extraction strategies. Never certifies production facts. */
final class UniversalAcquisitionRecovery
{
    public function execute(string $scenario,string $sourceSha,array $strategies,callable $validate):array
    {
        if(!preg_match('/\A(?:A(?:0[1-9]|1[0-5])|T(?:0[1-9]|1[0-9]|2[0-5])|S0[1-7])\z/D',$scenario)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sourceSha)||count($strategies)>8)
            throw new RuntimeException('PI_UNIVERSAL_CONTRACT_HOLD');
        $attempts=[];$candidates=[];$seen=[];
        foreach($strategies as $name=>$run){
            if(!is_string($name)||!preg_match('/\A[A-Z][A-Z0-9_]{0,79}\z/D',$name)||!is_callable($run))
                throw new RuntimeException('PI_UNIVERSAL_STRATEGY_HOLD');
            // Exceptions are not silently treated as harmless parsing failures.
            // An adapter must explicitly declare a recoverable HOLD.
            $r=$run();
            if(!is_array($r)||($r['source_sha256']??null)!==$sourceSha
                ||($r['numeric_admission']??null)!==0||($r['production_admission']??null)!=='DENIED')
                throw new RuntimeException('PI_UNIVERSAL_SOURCE_OR_ADMISSION_HOLD');
            $state=$r['state']??null;
            if($state==='HOLD'){
                $attempts[]=['method'=>$name,'state'=>'HOLD','reason'=>$r['reason']??'UNSPECIFIED'];
                continue;
            }
            if($state!=='CANDIDATE'||!is_array($r['records']??null)||!array_is_list($r['records'])
                ||!count($r['records'])||count($r['records'])>25000)
                throw new RuntimeException('PI_UNIVERSAL_RESULT_HOLD');
            $verdict=$validate($r);
            if(!is_array($verdict)||!is_bool($verdict['valid']??null))throw new RuntimeException('PI_UNIVERSAL_VALIDATOR_HOLD');
            if(!$verdict['valid']){
                $attempts[]=['method'=>$name,'state'=>'VALIDATION_HOLD','reason'=>$verdict['reason']??'VALIDATION_FAILED'];continue;
            }
            // Compare exact normalized candidate records; do not choose by quantity alone.
            $fingerprint=strtoupper(hash('sha256',json_encode($r['records'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)));
            $attempts[]=['method'=>$name,'state'=>'VALIDATED_CANDIDATE','fingerprint'=>$fingerprint,'count'=>count($r['records'])];
            $seen[$fingerprint]=true;$candidates[$name]=$r['records'];
        }
        $state=count($seen)>1?'CONFLICT_HOLD':(count($seen)===1?'CANDIDATE_ONLY':'NO_VALID_METHOD_HOLD');
        return ['schema'=>'PI_UNIVERSAL_RECOVERY_V1','scenario'=>$scenario,'source_sha256'=>$sourceSha,
            'state'=>$state,'attempts'=>$attempts,'selected_method'=>$state==='CANDIDATE_ONLY'?array_key_first($candidates):null,
            'records'=>$state==='CANDIDATE_ONLY'?reset($candidates):[],
            'candidate_methods'=>array_keys($candidates),'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
