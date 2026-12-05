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

    private function privateFile(string $path):void
    {
        if(!is_file($path)||is_link($path))throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
        if(DIRECTORY_SEPARATOR!=='\\'){
            if(!chmod($path,0600))throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
            clearstatcache(true,$path);
            if((fileperms($path)&0077)!==0)throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
        }
    }

    /** Private application snapshots reuse the catalogue and its exact evidence IDs. */
    public function archiveDocument(string $root,string $original,string $id,string $sha,?int $pages=null):array
    {
        $this->source($original,$sha);
        $catalogue=(new DocumentEvidenceCatalogue)->read($id,$original,$sha,$pages);
        $format=strtolower(pathinfo($original,PATHINFO_EXTENSION));
        $data=['schema'=>'PI_DOCUMENT_ARCHIVE_V1','source_sha256'=>$sha,'format'=>$format,'document_id'=>$id,
            'expected_pages'=>$pages,'created_at'=>gmdate('c'),'minimum_retention_days'=>365,
            'retention_policy'=>'NO_AUTOMATIC_DELETION; REVIEW_AFTER_MINIMUM; NOT_A_STATUTORY_POLICY',
            'catalogue'=>$catalogue,'source_rights'=>'USER_LOCAL_PROCESSING_ATTESTATION_NOT_LEGAL_ADMISSION',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $raw=$this->encode($data);$bundle=strtoupper(hash('sha256',$raw));
        $target=$this->archivePath($root,$bundle);
        if(!is_dir($target)){
            $stage=$root.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));
            if(!mkdir($stage,0700))throw new RuntimeException('PI_ARCHIVE_STAGE_HOLD');
            if(!copy($original,$stage.DIRECTORY_SEPARATOR.'source.'.$format))throw new RuntimeException('PI_ARCHIVE_COPY_HOLD');
            $this->privateFile($stage.DIRECTORY_SEPARATOR.'source.'.$format);
            $this->source($stage.DIRECTORY_SEPARATOR.'source.'.$format,$sha);
            $fp=fopen($stage.DIRECTORY_SEPARATOR.'bundle.json','xb');
            try{if(!$fp||fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))throw new RuntimeException('PI_ARCHIVE_WRITE_HOLD');}
            finally{if(is_resource($fp))fclose($fp);}
            $this->privateFile($stage.DIRECTORY_SEPARATOR.'bundle.json');
            if(!rename($stage,$target))throw new RuntimeException('PI_ARCHIVE_COMMIT_HOLD');
        }
        return $this->inspectDocument($root,$bundle);
    }

    private function archivePath(string $root,string $id):string
    {
        // Existing root/id validator also rejects root or final-path symlinks.
        $path=substr($this->file($root,$id),0,-5);
        if(is_link($path))throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
        return $path;
    }

    public function inspectDocument(string $root,string $id,bool $rederive=false):array
    {
        $dir=$this->archivePath($root,$id);$file=$dir.DIRECTORY_SEPARATOR.'bundle.json';
        if(is_link($file)||!is_file($file)||filesize($file)>self::MAX_BYTES)throw new RuntimeException('PI_ARCHIVE_MANIFEST_HOLD');
        $raw=file_get_contents($file);
        if(!is_string($raw)||!hash_equals($id,strtoupper(hash('sha256',$raw))))throw new RuntimeException('PI_ARCHIVE_HASH_HOLD');
        $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        if(($b['schema']??null)!=='PI_DOCUMENT_ARCHIVE_V1'||($b['numeric_admission']??null)!==0
            ||($b['production_admission']??null)!=='DENIED'||($b['minimum_retention_days']??null)!==365
            ||!in_array($b['format']??null,['pdf','docx','xlsx','csv','tsv','json','xml','html','htm'],true)
            ||($b['catalogue']['source_sha256']??null)!==($b['source_sha256']??null))throw new RuntimeException('PI_ARCHIVE_CONTRACT_HOLD');
        $original=$dir.DIRECTORY_SEPARATOR.'source.'.$b['format'];$this->source($original,$b['source_sha256']);
        (new DocumentEvidenceCatalogue)->search($b['catalogue'],'integrity-check',1);
        if($rederive){
            $new=(new DocumentEvidenceCatalogue)->read($b['document_id'],$original,$b['source_sha256'],$b['expected_pages']);
            if(!hash_equals(hash('sha256',$this->encode($b['catalogue'])),hash('sha256',$this->encode($new))))throw new RuntimeException('PI_ARCHIVE_DERIVATION_HOLD');
        }
        return ['schema'=>'PI_DOCUMENT_ARCHIVE_RECEIPT_V1','bundle_id'=>$id,'state'=>$rederive?'REPLAY_MATCH':'INTEGRITY_VERIFIED',
            'source_sha256'=>$b['source_sha256'],'document_id'=>$b['document_id'],'format'=>$b['format'],
            'fragment_count'=>$b['catalogue']['fragment_count'],'catalogue'=>$b['catalogue'],'created_at'=>$b['created_at'],
            'minimum_retention_days'=>365,'deletion'=>'NOT_IMPLEMENTED_NO_AUTOMATIC_PURGE','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Verified logical backup/restore; never overwrite an existing archive or delete data. */
    public function copyDocument(string $sourceRoot,string $destinationRoot,string $id):array
    {
        $r=$this->inspectDocument($sourceRoot,$id);$src=$this->archivePath($sourceRoot,$id);$dst=$this->archivePath($destinationRoot,$id);
        if(is_dir($dst))return $this->inspectDocument($destinationRoot,$id);
        $stage=$destinationRoot.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));
        if(!mkdir($stage,0700))throw new RuntimeException('PI_ARCHIVE_STAGE_HOLD');
        foreach(['bundle.json','source.'.$r['format']] as $name){if(!copy($src.DIRECTORY_SEPARATOR.$name,$stage.DIRECTORY_SEPARATOR.$name))throw new RuntimeException('PI_ARCHIVE_BACKUP_HOLD');}
        foreach(['bundle.json','source.'.$r['format']] as $name)$this->privateFile($stage.DIRECTORY_SEPARATOR.$name);
        // Validate staged bytes before atomic visibility; original and backups stay intact.
        if(strtoupper(hash_file('sha256',$stage.DIRECTORY_SEPARATOR.'bundle.json'))!==$id)throw new RuntimeException('PI_ARCHIVE_BACKUP_HOLD');
        $this->source($stage.DIRECTORY_SEPARATOR.'source.'.$r['format'],$r['source_sha256']);
        if(!rename($stage,$dst))throw new RuntimeException('PI_ARCHIVE_BACKUP_HOLD');
        return $this->inspectDocument($destinationRoot,$id);
    }
}
