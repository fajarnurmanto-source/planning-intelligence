<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;

/** Dedicated local CLI worker. Existing checkpoint folders are its durable
 * queue; no database migration, cloud provider or browser request loop. */
final class UnifiedPdfWorker
{
    public static function enabled():bool{return getenv('PI_UNIFIED_LOCAL_WORKER')==='true'&&getenv('PI_UNIFIED_PDF')==='true';}
    private function path(string $root,string $job):string{
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$job))throw new RuntimeException('PI_PDF_JOB_ID');
        $dir=$root.DIRECTORY_SEPARATOR.'.pdf-job-'.$job;
        if(!is_dir($dir)||is_link($dir))throw new RuntimeException('PI_PDF_JOB_PATH');
        return $dir;
    }
    private function lock(string $path){
        if(is_link($path)||(file_exists($path)&&!is_file($path)))throw new RuntimeException('PI_PDF_WORKER_LOCK');
        $f=fopen($path,'c+b');if(!$f)throw new RuntimeException('PI_PDF_WORKER_LOCK');
        if(DIRECTORY_SEPARATOR!=='\\')chmod($path,0600);
        return $f;
    }
    private function control(string $dir,?string $desired=null,?string $error=null,?array $timing=null):array{
        $f=$this->lock($dir.'/worker-control.lock');
        try{
            if(!flock($f,LOCK_EX))throw new RuntimeException('PI_PDF_WORKER_LOCK');
            $path=$dir.'/worker-control.json';
            if(is_link($path))throw new RuntimeException('PI_PDF_WORKER_CONTROL');
            $c=is_file($path)?json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR):['desired'=>'PAUSED','started_at'=>null,'error'=>null];
            if($desired!==null||$timing!==null){
                if($desired!==null){$c['desired']=$desired;$c['started_at']??=gmdate('c');$c['error']=$error;}
                if($timing!==null)$c['last_committed_timing']=$timing;
                $raw=json_encode($c,JSON_THROW_ON_ERROR);
                $tmp=$dir.'/.worker-control-'.bin2hex(random_bytes(8));
                try{
                    if(file_put_contents($tmp,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('PI_PDF_WORKER_WRITE');
                    if(DIRECTORY_SEPARATOR!=='\\')chmod($tmp,0600);
                    if(!rename($tmp,$path))throw new RuntimeException('PI_PDF_WORKER_WRITE');
                }finally{if(is_file($tmp))unlink($tmp);}
            }
            return $c;
        }finally{fclose($f);}
    }
    /** Best-effort 180s checkpoint latency budget, not a finish forecast.
     * Bound growth and retain the physical complexity limit and overlap. */
    public static function nextPageCap(?array $timing,int $completed):int{
        if(!is_array($timing)||($timing['completed_pages']??null)!==$completed
            ||!is_int($timing['new_pages']??null)||$timing['new_pages']<1||$timing['new_pages']>16
            ||!is_int($timing['milliseconds']??null)||$timing['milliseconds']<1||$timing['milliseconds']>3600000)return 16;
        $n=$timing['new_pages'];
        return max(1,min(16,$n*2,(int)floor(180000*$n/$timing['milliseconds'])));
    }
    public function request(string $root,string $job,string $desired):array{
        if(!in_array($desired,['RUN','PAUSED'],true))throw new RuntimeException('PI_PDF_WORKER_CONTROL');
        $dir=$this->path($root,$job);
        // Validate source before accepting a change, not on every progress poll.
        $s=(new UnifiedPdfJob)->state($root,$job);
        if(!isset($s['bundle_id']))$this->control($dir,$desired);
        return $this->status($root,$job);
    }
    private function activity(string $dir,array $event,string $filename='worker-activity.json'):void{
        if(!in_array($filename,['worker-activity.json','catalogue-maintenance.json'],true))throw new RuntimeException('PI_PDF_WORKER_CONTROL');
        $path=$dir.'/'.$filename;
        if(is_link($path))throw new RuntimeException('PI_PDF_WORKER_CONTROL');
        $tmp=$dir.'/.worker-activity-'.bin2hex(random_bytes(8));
        try{
            $raw=json_encode($event,JSON_THROW_ON_ERROR);
            if(file_put_contents($tmp,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('PI_PDF_WORKER_WRITE');
            if(DIRECTORY_SEPARATOR!=='\\')chmod($tmp,0600);
            if(!rename($tmp,$path))throw new RuntimeException('PI_PDF_WORKER_WRITE');
        }finally{if(is_file($tmp))unlink($tmp);}
    }
    public function status(string $root,string $job):array{
        $dir=$this->path($root,$job);
        $s=(new UnifiedPdfJob)->state($root,$job,false);
        $c=$this->control($dir);
        $f=$this->lock($dir.'/worker-active.lock');
        try{$active=!flock($f,LOCK_EX|LOCK_NB);}finally{fclose($f);}
        $status=isset($s['bundle_id'])?'COMPLETE':($active?($c['desired']==='PAUSED'?'PAUSE_REQUESTED':'RUNNING'):($c['error']?'RETRY_REQUIRED':($c['desired']==='RUN'?'QUEUED':'PAUSED')));
        $activity=null;
        $path=$dir.'/worker-activity.json';
        if($active&&is_file($path)&&!is_link($path)&&filesize($path)<32768)
            $activity=json_decode(file_get_contents($path),true,16);
        return $s+['worker'=>['state'=>$status,'desired'=>$c['desired'],'started_at'=>$c['started_at'],'error'=>$c['error'],'active'=>$active,'activity'=>$activity]];
    }
    /** Durable scheduling hint only; never used to authorize search or skip
     * source/index validation in a read. Invalid metadata does not grant access. */
    private function maintenanceReceipt(string $dir):?array{
        $path=$dir.'/catalogue-maintenance.json';
        if(!file_exists($path)&&!is_link($path))return null;
        if(is_link($path)||!is_file($path)||filesize($path)>4096)throw new RuntimeException('PI_CATALOGUE_MAINTENANCE_CONTROL');
        $r=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
        if(($r['schema']??null)!=='PI_CATALOGUE_MAINTENANCE_V1'||!in_array($r['state']??null,['PROGRESS','HEALTHY','HOLD'],true)
            ||!is_int($r['next_check_at']??null)||$r['next_check_at']<0||$r['next_check_at']>time()+300)
            throw new RuntimeException('PI_CATALOGUE_MAINTENANCE_CONTROL');
        return $r;
    }
    /** Lower priority than user-requested extraction. At most one completed
     * job checked per tick, one derived segment written, no inference. */
    private function maintainCompleted(string $root,array $inventory,int $limit,int $warning):bool{
        if(!UnifiedPdfPersistentCatalogue::enabled())return false;
        $jobs=new UnifiedPdfJob;$reader=new DocumentEvidenceReplay;
        foreach($inventory as $j){
            if($j['state']!=='COMPLETE'||($j['archive_kind']??null)==='INDEPENDENT_SEGMENTED_V1')continue;
            $id=$j['job_id'];$dir=$this->path($root,$id);
            $f=$this->lock($dir.'/worker-active.lock');
            try{
                if(!flock($f,LOCK_EX|LOCK_NB))continue;
                try{
                    $receipt=$this->maintenanceReceipt($dir);
                    if($receipt!==null&&$receipt['next_check_at']>time())continue;
                }catch(\Throwable $e){report($e);continue;}
                $state='HOLD';$indexed=null;$repaired=0;
                try{
                    $s=$jobs->state($root,$id);
                    if(($s['bundle_id']??null)!==$j['bundle_id']||$s['completed_pages']!==$s['physical_pages'])
                        throw new RuntimeException('PI_COMPLETED_CATALOGUE_ARCHIVE_DRIFT');
                    $this->activity($dir,['phase'=>'CATALOGUE_INDEXING','observed_at'=>gmdate('c')]);
                    $r=$reader->withArchiveCapacity($root,$limit,$warning,0,
                        fn(callable $reserve)=>$jobs->advancePersistentCatalogue($root,$id,$reserve));
                    $indexed=$r['indexed_pages'];$repaired=$r['repaired_segments']??0;
                    $state=$r['new_segments']>0?'PROGRESS':'HEALTHY';
                }catch(\Throwable $e){report($e);}
                $now=time();
                $this->activity($dir,['schema'=>'PI_CATALOGUE_MAINTENANCE_V1','state'=>$state,
                    'bundle_id'=>$j['bundle_id'],'indexed_pages'=>$indexed,'repaired_segments'=>$repaired,
                    'checked_at'=>gmdate('c',$now),'next_check_at'=>$state==='PROGRESS'?$now:$now+300,
                    'basis'=>'SCHEDULING_RECEIPT_NOT_READ_AUTHORIZATION'],'catalogue-maintenance.json');
                return true;
            }finally{fclose($f);}
        }
        return false;
    }
    public function tick(string $root,int $limit,int $warning):bool{
        clearstatcache();$jobs=new UnifiedPdfJob;$reader=new DocumentEvidenceReplay;
        $inventory=$jobs->inventory($root)['jobs'];
        foreach($inventory as $j){
            if(!in_array($j['state'],['PENDING','READY_TO_ARCHIVE'],true))continue;
            $id=$j['job_id'];$dir=$this->path($root,$id);
            if(!is_file($dir.'/worker-control.json'))continue;
            $f=$this->lock($dir.'/worker-active.lock');
            try{
                if(!flock($f,LOCK_EX|LOCK_NB))continue;
                $control=$this->control($dir);
                if($control['desired']!=='RUN')continue;
                try{
                    // One inexpensive native-first stage in the same durable queue.
                    // It neither increments structural progress nor admits text as table semantics.
                    if(UnifiedPdfNativeTextIndex::enabled()&&$j['completed_pages']===0&&!(new UnifiedPdfNativeTextIndex)->exists($dir)){
                        $this->activity($dir,['phase'=>'NATIVE_TEXT_INDEXING','observed_at'=>gmdate('c')]);
                        try{
                            $jobs->buildNativeTextIndex($root,$id,$limit,$warning);
                            return true;
                        }catch(\Throwable $e){
                            // A preview limitation must not disable the existing deep extraction.
                            report($e);
                            $this->activity($dir,['phase'=>'NATIVE_TEXT_INDEX_HOLD','observed_at'=>gmdate('c')]);
                            if($this->control($dir)['desired']!=='RUN')return true;
                        }
                    }
                    if(UnifiedPdfPersistentCatalogue::enabled()&&$j['completed_pages']>0){
                        $this->activity($dir,['phase'=>'CATALOGUE_INDEXING','observed_at'=>gmdate('c')]);
                        try{
                            $indexed=$reader->withArchiveCapacity($root,$limit,$warning,0,
                                fn(callable $reserve)=>$jobs->advancePersistentCatalogue($root,$id,$reserve));
                            if($indexed['new_segments']>0)return true;
                        }catch(\Throwable $e){
                            // Derived index failure cannot discard extracted pages.
                            report($e);
                            $this->activity($dir,['phase'=>'CATALOGUE_INDEX_HOLD','observed_at'=>gmdate('c')]);
                            if($this->control($dir)['desired']!=='RUN')return true;
                        }
                    }
                    $this->activity($dir,['phase'=>'PREPARING','observed_at'=>gmdate('c')]);
                    $cap=self::nextPageCap(is_array($control['last_committed_timing']??null)?$control['last_committed_timing']:null,$j['completed_pages']);
                    $batchStarted=hrtime(true);
                    $prepared=$jobs->prepare($root,$id,function(string $marker,array $data)use($dir):void{
                        if(!in_array($marker,['PI_PDF_GROUP_START','PI_PDF_GROUP_DONE'],true))return;
                        $event=['phase'=>$marker==='PI_PDF_GROUP_START'?'EXTRACTING':'GROUP_EXTRACTED',
                            'engine'=>$data['engine'],'pages'=>$data['pages'],'observed_at'=>gmdate('c')];
                        // Already measured by the local engine at group start.
                        // Advisory only: do not suspend inference or add a probe loop.
                        if($marker==='PI_PDF_GROUP_START'){
                            $ram=$data['available_ram_bytes']??null;
                            $event['available_ram_bytes']=is_int($ram)&&$ram>=0?$ram:null;
                            $event['resource_state']=$event['available_ram_bytes']===null?'UNKNOWN':
                                ($event['available_ram_bytes']<4*1024**3?'LOW':'AVAILABLE');
                        }
                        $this->activity($dir,$event);
                    },$cap);
                    $this->activity($dir,['phase'=>$prepared===null?'FINALIZING':'COMMITTING','observed_at'=>gmdate('c')]);
                    // Keep completed inference in memory while a short archive
                    // write by another request finishes; do not restart parsing.
                    for($attempt=0;;$attempt++){
                        try{$advanced=$reader->withArchiveCapacity($root,$limit,$warning,0,fn(callable $reserve)=>$jobs->advance($root,$id,$reserve,$prepared));break;}
                        catch(RuntimeException $e){
                            if($e->getMessage()!=='PI_ARCHIVE_CAPACITY_BUSY_HOLD'||$attempt>=60)throw $e;
                            usleep(250000);
                        }
                    }
                    // Timing is advisory, persisted after commit; never undo committed evidence.
                    if($prepared!==null&&is_int($advanced['completed_pages']??null)){
                        $delta=$advanced['completed_pages']-$j['completed_pages'];
                        if($delta>0&&$delta<=16){
                            try{$this->control($dir,null,null,['completed_pages'=>$advanced['completed_pages'],
                                'new_pages'=>$delta,'milliseconds'=>max(1,(int)round((hrtime(true)-$batchStarted)/1000000))]);}
                            catch(\Throwable $e){report($e);}
                        }
                    }
                }catch(\Throwable $e){
                    report($e);
                    $this->control($dir,'PAUSED','PDF_JOB_RETRY_REQUIRED');
                }
                return true;
            }finally{fclose($f);}
        }
        return $this->maintainCompleted($root,$inventory,$limit,$warning);
    }
}
