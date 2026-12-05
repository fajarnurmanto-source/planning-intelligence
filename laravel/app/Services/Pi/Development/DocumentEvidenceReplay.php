<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/** Opt-in local evidence bundles. Content-addressed, no database migration,
 * no network and no admission. Source original must remain available for replay. */
final class DocumentEvidenceReplay
{
    private const MAX_BYTES=24*1024*1024;

    public function derive(array $inventory):array
    {
        $v=new VisualDocumentEvidence;
        $r=$v->reconstructGrid($inventory);
        $s=new PlanningHeaderColumnEvidence;
        if($r['state']==='POSITION_CANDIDATE'){
            $base=$r;$r['semantic']=$s->bindRasterTable($base,$inventory);
            if(isset($inventory['cell_ocr_observation'])){
                $r['cell_view']=$v->cellOcrView($inventory,$base);
                if($r['cell_view']['state']==='ALTERNATE_CANDIDATES_ONLY')
                    $r['target_pairs']=$s->bindTargetPairs($r['cell_view'],$base);
            }
        }
        return $r;
    }

    private function encode(array $x):string
    {
        $raw=json_encode($x,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('PI_REPLAY_SIZE_HOLD');
        return $raw;
    }

    private function source(string $path,string $sha):void
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||is_link($path)||filesize($path)>80*1024*1024
            ||!hash_equals($sha,strtoupper((string)hash_file('sha256',$path))))
            throw new RuntimeException('PI_REPLAY_SOURCE_PIN_HOLD');
    }

    private function file(string $root,string $id):string
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$id)||is_link($root)||!is_dir($root)||($r=realpath($root))===false)
            throw new RuntimeException('PI_REPLAY_ROOT_HOLD');
        $path=$r.DIRECTORY_SEPARATOR.$id.'.json';
        if(is_link($path))throw new RuntimeException('PI_REPLAY_PATH_HOLD');
        return $path;
    }

    public function persist(string $root,string $original,array $inventory):array
    {
        $sha=$inventory['source_sha256']??'';
        $this->source($original,$sha);
        $derived=$this->derive($inventory);
        $raw=$this->encode(['schema'=>'PI_RASTER_REPLAY_BUNDLE_V1','source_sha256'=>$sha,'inventory'=>$inventory,
            'derived_sha256'=>strtoupper(hash('sha256',$this->encode($derived))),
            'source_rights'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED']);
        $id=strtoupper(hash('sha256',$raw));$path=$this->file($root,$id);
        // Exclusive creation, no overwrite. A partial write is held on replay.
        $fp=@fopen($path,'xb');
        if($fp!==false){
            try{
                if(!flock($fp,LOCK_EX)||fwrite($fp,$raw)!==strlen($raw)||!fflush($fp))
                    throw new RuntimeException('PI_REPLAY_WRITE_HOLD');
                if(function_exists('fsync')&&!fsync($fp))throw new RuntimeException('PI_REPLAY_SYNC_HOLD');
            }finally{fclose($fp);}
        }
        $verified=$this->replay($root,$original,$id);
        return ['bundle_id'=>$id,'bytes'=>strlen($raw),'state'=>'PERSISTED_REPLAY_MATCH','derived_sha256'=>$verified['derived_sha256']];
    }

    public function replay(string $root,string $original,string $id):array
    {
        $path=$this->file($root,$id);
        if(!is_file($path)||($fp=@fopen($path,'rb'))===false)throw new RuntimeException('PI_REPLAY_FILE_HOLD');
        try{
            if(!flock($fp,LOCK_SH))throw new RuntimeException('PI_REPLAY_LOCK_HOLD');
            $raw=stream_get_contents($fp,self::MAX_BYTES+1);
        }finally{fclose($fp);}
        if(!is_string($raw)||strlen($raw)>self::MAX_BYTES||!hash_equals($id,strtoupper(hash('sha256',$raw))))
            throw new RuntimeException('PI_REPLAY_BUNDLE_HASH_HOLD');
        $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        if(($b['schema']??null)!=='PI_RASTER_REPLAY_BUNDLE_V1'||($b['numeric_admission']??null)!==0
            ||($b['production_admission']??null)!=='DENIED'||($b['source_rights']??null)!=='NOT_ASSESSED'
            ||($b['inventory']['source_sha256']??null)!==($b['source_sha256']??null))
            throw new RuntimeException('PI_REPLAY_CONTRACT_HOLD');
        $this->source($original,$b['source_sha256']);
        $r=$this->derive($b['inventory']);
        $hash=strtoupper(hash('sha256',$this->encode($r)));
        if(!hash_equals($b['derived_sha256'],$hash))throw new RuntimeException('PI_REPLAY_DERIVATION_HOLD');
        $this->source($original,$b['source_sha256']);
        return ['state'=>'REPLAY_MATCH','bundle_id'=>$id,'source_sha256'=>$b['source_sha256'],'derived_sha256'=>$hash,
            'whole_page_fragments'=>$b['inventory']['fragment_count'],'held_words'=>$r['held_words'],
            'cell_view_words'=>$r['cell_view']['word_count']??0,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
