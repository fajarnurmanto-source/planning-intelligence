<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Request-driven resumable local extraction. A batch commits once; the next
 * request resumes from retained observations. No background daemon required. */
final class UnifiedPdfJob
{
    private const BATCH=8;
    private function encode(array $a):string{return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    private function dir(string $root,string $job):string{
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$job))throw new RuntimeException('PI_PDF_JOB_ID');
        $d=$root.DIRECTORY_SEPARATOR.'.pdf-job-'.$job;
        if(is_link($d))throw new RuntimeException('PI_PDF_JOB_PATH');
        return $d;
    }
    private function write(string $dir,string $name,array $value,callable $reserve):void{
        $raw=$this->encode($value);$reserve(strlen($raw));
        $path=$dir.DIRECTORY_SEPARATOR.$name;
        if(file_exists($path)||is_link($path))throw new RuntimeException('PI_PDF_JOB_ALREADY_COMMITTED');
        $tmp=$path.'.tmp-'.bin2hex(random_bytes(8));
        try{
            if(file_put_contents($tmp,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('PI_PDF_JOB_WRITE');
            if(DIRECTORY_SEPARATOR!=='\\')chmod($tmp,0600);
            if(!rename($tmp,$path))throw new RuntimeException('PI_PDF_JOB_COMMIT');
        }finally{if(is_file($tmp))unlink($tmp);}
    }
    private function read(string $path):array{
        if(is_link($path)||!is_file($path)||filesize($path)>24*1024*1024)throw new RuntimeException('PI_PDF_JOB_CHECKPOINT');
        return json_decode(file_get_contents($path),true,96,JSON_THROW_ON_ERROR);
    }

    /** Advertise only the intersection of the supported source bound,
     * enabled segmented worker and effective PHP request settings. */
    public static function largeIntakeLimit():int
    {
        if(getenv('PI_SEGMENTED_FINAL_ARCHIVE')!=='true'||!UnifiedPdfPersistentCatalogue::enabled()
            ||!UnifiedPdfWorker::enabled())return 0;
        $upload=ini_parse_quantity((string)ini_get('upload_max_filesize'));
        $post=ini_parse_quantity((string)ini_get('post_max_size'));
        if($upload<=0||$post<0)return 0;
        $limit=min(64*1024*1024,$upload,$post===0?PHP_INT_MAX:max(0,$post-1024*1024));
        return $limit>20*1024*1024?intdiv($limit,1024)*1024:0;
    }


    private function contiguous(array $m):bool{return ($m['selected_scope_mode']??null)==='CONTIGUOUS_RANGE_V1';}

    private function selection(array $m):array
    {
        if(array_key_exists('selected_scope_mode',$m)&&(!$this->contiguous($m)||!isset($m['selected_pages'])))throw new RuntimeException('PI_PDF_SELECTED_SCOPE');
        if(!array_key_exists('selected_pages',$m))return [];
        $p=$m['selected_pages'];$n=$m['physical_pages'];
        if(!is_array($p)||!array_is_list($p)||!$p||count($p)>($this->contiguous($m)?16:4)||($m['segmented_finalization_required']??false)!==true)
            throw new RuntimeException('PI_PDF_SELECTED_SCOPE');
        $prior=0;
        foreach($p as $page){if(!is_int($page)||$page<=$prior||$page>$n)throw new RuntimeException('PI_PDF_SELECTED_SCOPE');$prior=$page;}
        if($this->contiguous($m)&&(count($p)<2||$p!==range($p[0],end($p))||isset($m['batch_policy'])))throw new RuntimeException('PI_PDF_SELECTED_SCOPE');
        return $p;
    }

    private function identity(array $m):string
    {
        $p=$this->selection($m);
        return strtoupper(hash('sha256',($this->contiguous($m)?"PI_PDF_CONTIGUOUS_RANGE_V1\0":($p?"PI_PDF_SELECTED_V1\0":"PI_PDF_BATCH_V1\0")).
            $m['source_sha256']."\0".$m['document_id'].($p?"\0".implode(',',$p):'')));
    }

    private function target(array $m):int{return count($this->selection($m))?:$m['physical_pages'];}
    private function nextStart(array $m,int $done):?int
    {
        $p=$this->selection($m);
        return $p?($p[$done]??null):($done<$m['physical_pages']?$done+1:null);
    }

    private function scopeFields(array $m,int $done):array
    {
        $p=$this->selection($m);
        return $p?['selected_pages'=>$p,'target_pages'=>count($p),'observed_pages'=>array_slice($p,0,$done),
            'complete_selected_scope'=>$done===count($p),'complete_document_scope'=>$done===$m['physical_pages']]+($this->contiguous($m)?['selected_scope_mode'=>'CONTIGUOUS_RANGE_V1']:[]):[];
    }

    /** Sparse scopes are distinct immutable jobs. A single physical page per
     * checkpoint intentionally forbids inferred cross-page continuation. */
    public function start(string $root,string $source,string $id,string $sha,int $pages,callable $reserve,bool $segmentedRequired=false,array $selected=[],bool $contiguous=false):array{
        if($contiguous&&!$selected)throw new RuntimeException('PI_PDF_SELECTED_SCOPE');
        if($selected){sort($selected,SORT_NUMERIC);$segmentedRequired=true;}
        if($segmentedRequired&&(!is_file($source)||is_link($source)||filesize($source)>64*1024*1024))
            throw new RuntimeException('PI_PDF_JOB_SOURCE');
        $meta=['source_sha256'=>$sha,'document_id'=>$id,'physical_pages'=>$pages,'batch_size'=>self::BATCH]
            +(getenv('PI_UNIFIED_ADAPTIVE_BATCH')==='true'&&!$selected?['batch_policy'=>'ADAPTIVE_V1']:[])
            +($segmentedRequired?['segmented_finalization_required'=>true]:[])+($selected?['selected_pages'=>$selected]:[])+($contiguous?['selected_scope_mode'=>'CONTIGUOUS_RANGE_V1']:[]);
        $job=$this->identity($meta);
        $dir=$this->dir($root,$job);
        if(!is_dir($dir)){
            $reserve(filesize($source));
            $stage=$root.DIRECTORY_SEPARATOR.'.pdf-job-stage-'.bin2hex(random_bytes(16));
            if(!mkdir($stage,0700))throw new RuntimeException('PI_PDF_JOB_CREATE');
            try{
                if(!copy($source,$stage.'/source.pdf'))throw new RuntimeException('PI_PDF_JOB_COPY');
                if(DIRECTORY_SEPARATOR!=='\\')chmod($stage.'/source.pdf',0600);
                if(strtoupper(hash_file('sha256',$stage.'/source.pdf'))!==$sha)throw new RuntimeException('PI_PDF_JOB_SOURCE');
                $this->write($stage,'job.json',$meta,$reserve);
                if(!rename($stage,$dir))throw new RuntimeException('PI_PDF_JOB_COMMIT');
            }finally{
                // Remove only our own unpublished staging files, never a job or archive.
                if(is_dir($stage)){foreach(['source.pdf','job.json'] as $name)if(is_file($stage.'/'.$name))unlink($stage.'/'.$name);rmdir($stage);}
            }
        }
        if($segmentedRequired){
            [$existingDir,$meta]=$this->inputs($root,$job);
            if(($meta['segmented_finalization_required']??false)!==true||file_exists($existingDir.'/finalize.json')||is_link($existingDir.'/finalize.json'))
                throw new RuntimeException('PI_SEGMENTED_INTAKE_MODE_HOLD');
        }
        return $this->state($root,$job);
    }
    private function inputs(string $root,string $job,bool $verifySource=true):array{
        $dir=$this->dir($root,$job);$m=$this->read($dir.'/job.json');
        $source=$dir.'/source.pdf';
        if(is_link($source)||!is_file($source)||($verifySource&&strtoupper(hash_file('sha256',$source))!==$m['source_sha256'])
           ||$this->identity($m)!==$job
           ||$m['batch_size']!==self::BATCH||!is_int($m['physical_pages'])||$m['physical_pages']<1||$m['physical_pages']>10000)
            throw new RuntimeException('PI_PDF_JOB_SOURCE');
        return [$dir,$m,$source];
    }
    /** Use the same retained original, job identity, and tenant scope. */
    public function buildNativeTextIndex(string $root,string $job,int $limit,int $warning):array
    {
        [$dir,$m,$source]=$this->inputs($root,$job);
        return (new UnifiedPdfNativeTextIndex)->build($root,$dir,$m,$source,$limit,$warning);
    }
    public function nativeTextIndex(string $root,string $job,?int $page=null):array
    {
        [$dir,$m]=$this->inputs($root,$job);
        return (new UnifiedPdfNativeTextIndex)->inspect($dir,$m,$page);
    }
    private function adaptive(array $m):bool{return ($m['batch_policy']??null)==='ADAPTIVE_V1';}
    private function nextWindow(string $source,array $m,int $done,?int $maxNewPages=null):array
    {
        if($selected=$this->selection($m)){
            $start=$this->nextStart($m,$done);
            return $this->contiguous($m)?range($done>0?$start-1:$start,min($start+self::BATCH-1,end($selected))):[$start];
        }
        $n=$m['physical_pages'];$start=$done+1;
        if(!$this->adaptive($m))return range(max(1,$done),min($done+self::BATCH,$n));
        $d=(new NativeUnifiedPdfPipeline)->window($source,$m['source_sha256'],$n,$start);
        $pages=$d['pages']??[];
        if(($d['schema']??null)!=='PI_PDF_WINDOW_V1'||($d['physical_pages']??null)!==$n||!is_array($pages)||!$pages
            ||end($pages)<$start||end($pages)>min($start+15,$n)||$pages!==range(max(1,$done),end($pages)))
            throw new RuntimeException('PI_PDF_WINDOW_SCOPE');
        // Timing constrains the existing complexity window, retaining overlap.
        if($maxNewPages!==null)$pages=array_values(array_filter($pages,static fn($page)=>$page<=$done+max(1,min(16,$maxNewPages))));
        return $pages;
    }
    private function batchEnd(array $b,array $m,int $start):int
    {
        $pages=$b['selected_pages']??[];$end=is_array($pages)&&$pages?end($pages):null;
        $selected=$this->selection($m);
        if(!is_int($end)||$end<$start||$end>min($start+($this->adaptive($m)?15:self::BATCH-1),$m['physical_pages'])
            ||($selected?(!in_array($start,$selected,true)||($this->contiguous($m)?$end!==min($start+self::BATCH-1,end($selected)):$end!==$start)):(!$this->adaptive($m)&&$end!==min($start+self::BATCH-1,$m['physical_pages'])))
            ||($b['schema']??null)!=='PI_UNIFIED_PDF_V1'||($b['source_sha256']??null)!==$m['source_sha256']
            ||($b['physical_pages']??null)!==$m['physical_pages']||$pages!==range($start,$end)
            ||array_column($b['pages']??[],'page')!==$pages)
            throw new RuntimeException('PI_PDF_JOB_BATCH_SCOPE');
        return $end;
    }
    private function batchPaths(string $dir,array $m):array
    {
        // One snapshot of committed names; new batches belong to next read.
        $files=[];
        foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
            if(!preg_match('/\Abatch-([1-9][0-9]*)\.json\z/D',$entry->getFilename(),$match))continue;
            if($entry->isLink()||!$entry->isFile()||(int)$match[1]>$m['physical_pages'])
                throw new RuntimeException('PI_PDF_JOB_CHECKPOINT_GAP');
            $files[(int)$match[1]]=$entry->getPathname();
        }
        ksort($files,SORT_NUMERIC);
        return $files;
    }
    private function completed(string $dir,array $m,?int &$previousStart=null):int
    {
        $done=0;
        foreach($this->batchPaths($dir,$m) as $start=>$path){
            if($start!==$this->nextStart($m,$done))throw new RuntimeException('PI_PDF_JOB_CHECKPOINT_GAP');
            $end=$this->batchEnd($this->read($path),$m,$start);$done+=$end-$start+1;
            $previousStart=$start;
        }
        return $done;
    }

    /** Compact, verified prefix manifest. Never loads all pages in RAM,
     * never changes committed files or the existing archive identity. */
    public function structuralSnapshot(string $root,string $job):array
    {
        [$dir,$m,$source]=$this->inputs($root,$job);
        $done=0;$segments=[];$versions=[];$bytes=0;
        foreach($this->batchPaths($dir,$m) as $start=>$path){
            if($start!==$this->nextStart($m,$done))throw new RuntimeException('PI_PDF_JOB_CHECKPOINT_GAP');
            $raw=$this->checkpointBytes($path);
            $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
            $end=$this->batchEnd($b,$m,$start);$done+=$end-$start+1;
            if(!is_array($b['engines']??null)||!is_array($b['resource_advisories']??null))
                throw new RuntimeException('PI_PDF_JOB_BATCH_SCOPE');
            foreach($b['engines'] as $k=>$v){
                if(!is_string($k)||!is_string($v)||$k===''||$v===''||(isset($versions[$k])&&$versions[$k]!==$v))
                    throw new RuntimeException('PI_PDF_JOB_ENGINE_VERSION_CHANGED');
                $versions[$k]=$v;
            }
            $size=strlen($raw);
            $bytes+=$size;
            $segments[]=['start'=>$start,'end'=>$end,'bytes'=>$size,'sha256'=>strtoupper(hash('sha256',$raw))];
            unset($b,$raw);
        }
        if(!$segments)throw new RuntimeException('PI_PDF_STRUCTURAL_PREFIX_EMPTY');
        if(strtoupper(hash_file('sha256',$source))!==$m['source_sha256'])
            throw new RuntimeException('PI_PDF_JOB_SOURCE');
        return ['schema'=>'PI_STRUCTURAL_OBSERVATION_STREAM_V1','job_id'=>$job,'document_id'=>$m['document_id'],
            'source_sha256'=>$m['source_sha256'],'physical_pages'=>$m['physical_pages'],'completed_pages'=>$done,
            'complete_document_scope'=>$done===$m['physical_pages'],'engine_versions'=>$versions,'segments'=>$segments,
            'observation_bytes'=>$bytes,'scope'=>'RETAINED_ENGINE_OBSERVATIONS_NOT_SEMANTIC_ARCHIVE',
            'numeric_admission'=>0,'production_admission'=>'DENIED']+$this->scopeFields($m,$done);
    }
    private function checkpointBytes(string $path):string
    {
        clearstatcache(true,$path);
        if(is_link($path)||!is_file($path)||filesize($path)>24*1024*1024)
            throw new RuntimeException('PI_PDF_JOB_CHECKPOINT');
        $raw=file_get_contents($path,false,null,0,24*1024*1024+1);
        if(!is_string($raw)||strlen($raw)>24*1024*1024)throw new RuntimeException('PI_PDF_JOB_CHECKPOINT');
        return $raw;
    }

    /** Read one pinned batch at a time; all consumers share the same guard. */
    private function pinnedStructuralBatches(string $root,string $job,array $snapshot):\Generator
    {
        [$dir,$m,$source]=$this->inputs($root,$job);
        if(($snapshot['job_id']??null)!==$job||($snapshot['source_sha256']??null)!==$m['source_sha256'])
            throw new RuntimeException('PI_PDF_STRUCTURAL_SNAPSHOT_SCOPE');
        $done=0;
        foreach($snapshot['segments'] as $segment){
            $start=$segment['start'];
            if($start!==$this->nextStart($m,$done))throw new RuntimeException('PI_PDF_JOB_CHECKPOINT_GAP');
            $raw=$this->checkpointBytes($dir.'/batch-'.$start.'.json');
            if(strlen($raw)!==$segment['bytes']||!hash_equals($segment['sha256'],strtoupper(hash('sha256',$raw))))
                throw new RuntimeException('PI_PDF_STRUCTURAL_SNAPSHOT_DRIFT');
            $batch=json_decode($raw,true,96,JSON_THROW_ON_ERROR);unset($raw);
            $end=$this->batchEnd($batch,$m,$start);$done+=$end-$start+1;
            if($end!==$segment['end'])throw new RuntimeException('PI_PDF_STRUCTURAL_SNAPSHOT_DRIFT');
            yield [$segment,$batch];
            unset($batch);
        }
        if($done!==$snapshot['completed_pages']||strtoupper(hash_file('sha256',$source))!==$m['source_sha256'])
            throw new RuntimeException('PI_PDF_STRUCTURAL_SNAPSHOT_DRIFT');
    }

    /** Stream a server-created snapshot; a missing terminal receipt means
     * incomplete export. Existing observation bytes are not rewritten. */
    public function streamStructuralSnapshot(string $root,string $job,array $snapshot):\Generator
    {
        $header=$this->encode($snapshot)."\n";
        $digest=hash_init('sha256');hash_update($digest,$header);yield $header;
        foreach($this->pinnedStructuralBatches($root,$job,$snapshot) as [$segment,$batch]){
            foreach($batch['pages'] as $page){
                $line=$this->encode(['kind'=>'PAGE','observation'=>$page])."\n";
                hash_update($digest,$line);yield $line;
            }
            $line=$this->encode(['kind'=>'SEGMENT_END','start'=>$segment['start'],'end'=>$segment['end'],
                'checkpoint_sha256'=>$segment['sha256'],'engine_versions'=>$batch['engines'],
                'resource_advisories'=>$batch['resource_advisories']])."\n";
            hash_update($digest,$line);yield $line;
            unset($batch);
        }
        yield $this->encode(['schema'=>'PI_STRUCTURAL_OBSERVATION_STREAM_END_V1','completed_pages'=>$snapshot['completed_pages'],
            'stream_sha256'=>strtoupper(hash_final($digest)),'hash_basis'=>'ALL_PRECEDING_UTF8_LINES_INCLUDING_LF'])."\n";
    }

    /** Derive catalogue fragments and domain candidates on demand, using
     * the identical legacy rules and bounded prior-table state. */
    public function catalogueSegments(string $root,string $job,array $snapshot):\Generator
    {
        $engine=new UnifiedPdfEvidence;$lastTable=null;$context=[];
        foreach($this->pinnedStructuralBatches($root,$job,$snapshot) as [$segment,$batch]){
            if(isset($snapshot['selected_pages'])&&!$this->contiguous($snapshot)){$lastTable=null;$context=[];}
            $catalogue=$engine->catalogueSegment($snapshot['document_id'],$batch,$lastTable);
            $domain=$engine->domainSegment($catalogue,$context,2);
            // A chain can continue only from the last observed table on the
            // preceding page. No earlier chain can become active again.
            $chain=$lastTable['chain']??null;
            $context=$chain!==null&&isset($context[$chain])?[$chain=>$context[$chain]]:[];
            yield ['segment'=>$segment,'catalogue'=>$catalogue,'domain'=>$domain];
            unset($batch,$catalogue,$domain);
        }
    }

    /** A completed job can repair a derived index only when the retained
     * checkpoints still reproduce its immutable final archive. This costly
     * comparison runs before a completed-job write, not on a healthy check. */
    private function assertCompletedCatalogueParity(string $root,string $job,array $snapshot,string $bundle):void
    {
        $archive=(new DocumentEvidenceReplay)->inspectDocument($root,$bundle);
        if(($archive['extraction_scope']??null)!=='PDF_UNIFIED'||$archive['source_sha256']!==$snapshot['source_sha256']
            ||$archive['document_id']!==$snapshot['document_id']||$archive['physical_pages']!==$snapshot['physical_pages']
            ||!$snapshot['complete_document_scope']||($archive['unified_pdf']['coverage']['complete_document_scope']??false)!==true
            ||($archive['unified_pdf']['domain_version']??null)!==2)
            throw new RuntimeException('PI_COMPLETED_CATALOGUE_ARCHIVE_DRIFT');
        $expected=['fragments'=>$archive['catalogue']['records'],'tables'=>$archive['unified_pdf']['coverage']['tables'],
            'table_holds'=>$archive['unified_pdf']['coverage']['table_holds']??[]];
        foreach(['planning','fiscal','performance','nomenclature'] as $k)$expected[$k]=$archive['unified_pdf']['domain'][$k];
        $offset=array_fill_keys(array_keys($expected),0);
        foreach($this->catalogueSegments($root,$job,$snapshot) as $part){
            $c=$part['catalogue'];$rows=['fragments'=>$c['records'],'tables'=>$c['coverage']['tables'],
                'table_holds'=>$c['coverage']['table_holds']??[]];
            foreach(['planning','fiscal','performance','nomenclature'] as $k)$rows[$k]=$part['domain'][$k];
            foreach($rows as $k=>$items){
                if(array_slice($expected[$k],$offset[$k],count($items))!==$items)
                    throw new RuntimeException('PI_COMPLETED_CATALOGUE_ARCHIVE_DRIFT');
                $offset[$k]+=count($items);
            }
        }
        foreach($expected as $k=>$items)if($offset[$k]!==count($items))
            throw new RuntimeException('PI_COMPLETED_CATALOGUE_ARCHIVE_DRIFT');
    }

    /** Index only the next missing committed batch. Prior derived context
     * is restored from the verified immutable manifest chain. */
    public function advancePersistentCatalogue(string $root,string $job,callable $reserve):array
    {
        $snapshot=$this->structuralSnapshot($root,$job);
        [$dir,$meta,$source]=$this->inputs($root,$job);
        $bundle=is_file($dir.'/complete.json')?$this->read($dir.'/complete.json')['bundle_id']:null;
        $derive=function(array $segment,?array &$last,array &$context)use($dir,$meta,$snapshot,$root,$job,$bundle):array{
            if($bundle!==null)$this->assertCompletedCatalogueParity($root,$job,$snapshot,$bundle);
            $raw=$this->checkpointBytes($dir.'/batch-'.$segment['start'].'.json');
            if(strlen($raw)!==$segment['bytes']||strtoupper(hash('sha256',$raw))!==$segment['sha256'])
                throw new RuntimeException('PI_PDF_STRUCTURAL_SNAPSHOT_DRIFT');
            $batch=json_decode($raw,true,96,JSON_THROW_ON_ERROR);unset($raw);
            if($this->batchEnd($batch,$meta,$segment['start'])!==$segment['end'])
                throw new RuntimeException('PI_PDF_STRUCTURAL_SNAPSHOT_DRIFT');
            $engine=new UnifiedPdfEvidence;
            if(isset($snapshot['selected_pages'])&&!$this->contiguous($snapshot)){$last=null;$context=[];}
            $catalogue=$engine->catalogueSegment($snapshot['document_id'],$batch,$last);
            $domain=$engine->domainSegment($catalogue,$context,2);
            $chain=$last['chain']??null;
            $context=$chain!==null&&isset($context[$chain])?[$chain=>$context[$chain]]:[];
            return ['catalogue'=>$catalogue,'domain'=>$domain];
        };
        return (new UnifiedPdfPersistentCatalogue)->advance($root,$job,$snapshot,$derive,$reserve);
    }

    public function streamCatalogueSnapshot(string $root,string $job,array $snapshot,bool $preferPersistent=true,bool $requirePersistent=false):\Generator
    {
        $header=$this->encode(['schema'=>'PI_SEGMENTED_CATALOGUE_STREAM_V1','snapshot'=>$snapshot,
            'domain_version'=>2,'semantic_verification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'])."\n";
        $digest=hash_init('sha256');hash_update($digest,$header);yield $header;
        $counts=['fragments'=>0,'tables'=>0,'table_holds'=>0,'planning'=>0,'fiscal'=>0,'performance'=>0,'nomenclature'=>0];
        $index=new UnifiedPdfPersistentCatalogue;
        $available=$preferPersistent&&($requirePersistent||UnifiedPdfPersistentCatalogue::enabled())&&$index->canExport($root,$job,$snapshot);
        if($requirePersistent&&!$available)throw new RuntimeException('PI_SEGMENTED_ARCHIVE_INDEX_HOLD');
        $parts=$available?$index->exportSegments($root,$job,$snapshot):$this->catalogueSegments($root,$job,$snapshot);
        foreach($parts as $part){
            $segment=$part['segment'];$c=$part['catalogue'];$d=$part['domain'];
            $rows=(function()use($segment,$c,$d,&$counts):\Generator{
                yield ['kind'=>'SEGMENT','segment'=>$segment,'coverage'=>array_diff_key($c['coverage'],array_flip(['tables','table_holds']))];
                foreach($c['records'] as $r){$counts['fragments']++;yield ['kind'=>'FRAGMENT','record'=>$r];}
                foreach($c['coverage']['tables'] as $t){$counts['tables']++;yield ['kind'=>'TABLE','table'=>$t];}
                foreach($c['coverage']['table_holds']??[] as $h){$counts['table_holds']++;yield ['kind'=>'TABLE_HOLD','hold'=>$h];}
                foreach(['planning','fiscal','performance','nomenclature'] as $k)
                    foreach($d[$k] as $r){$counts[$k]++;yield ['kind'=>'DOMAIN_CANDIDATE','domain'=>$k,'record'=>$r];}
            })();
            foreach($rows as $row){$line=$this->encode($row)."\n";hash_update($digest,$line);yield $line;}
            unset($rows,$part,$c,$d);
        }
        yield $this->encode(['schema'=>'PI_SEGMENTED_CATALOGUE_STREAM_END_V1','completed_pages'=>$snapshot['completed_pages'],
            'counts'=>$counts,'stream_sha256'=>strtoupper(hash_final($digest)),
            'hash_basis'=>'ALL_PRECEDING_UTF8_LINES_INCLUDING_LF','numeric_admission'=>0,'production_admission'=>'DENIED'])."\n";
    }

    /** Bounded digest of an internally generated catalogue stream. */
    private function publicationStreamReceipt(string $root,string $job,array $snapshot,bool $persistent):array
    {
        $hash=hash_init('sha256');$bytes=0;$lines=0;$footer=null;
        foreach($this->streamCatalogueSnapshot($root,$job,$snapshot,$persistent,$persistent) as $line){
            hash_update($hash,$line);$bytes+=strlen($line);$lines++;
            $footer=$line;
        }
        $end=json_decode($footer??'',true,96,JSON_THROW_ON_ERROR);
        if(($end['schema']??null)!=='PI_SEGMENTED_CATALOGUE_STREAM_END_V1'||$end['completed_pages']!==($snapshot['target_pages']??$snapshot['physical_pages']))
            throw new RuntimeException('PI_SEGMENTED_PUBLICATION_HOLD');
        return ['stream_bytes'=>$bytes,'line_count'=>$lines,'export_sha256'=>strtoupper(hash_final($hash)),
            'stream_sha256'=>$end['stream_sha256'],'counts'=>$end['counts']];
    }

    /** Caller holds existing job/capacity locks. A complete, pinned candidate
     * publication in the original job, not a legacy bundle or admission. */
    public function publishSegmentedCandidate(string $root,string $job,callable $reserve):array
    {
        if(!UnifiedPdfPersistentCatalogue::enabled())throw new RuntimeException('PI_PERSISTENT_CATALOGUE_DISABLED');
        [$dir]=$this->inputs($root,$job);
        $path=$dir.'/segmented-publication-v1.json';
        if(file_exists($path)||is_link($path))return $this->inspectSegmentedCandidate($root,$job,true);
        $snapshot=$this->structuralSnapshot($root,$job);
        if(!($snapshot['complete_selected_scope']??$snapshot['complete_document_scope']))throw new RuntimeException('PI_SEGMENTED_PUBLICATION_INCOMPLETE');
        $index=new UnifiedPdfPersistentCatalogue;
        $pins=$index->publicationPins($root,$job,$snapshot);
        $stored=$this->publicationStreamReceipt($root,$job,$snapshot,true);
        $derived=$this->publicationStreamReceipt($root,$job,$snapshot,false);
        if($stored!==$derived||array_sum(array_column($pins,'fragments'))!==$stored['counts']['fragments']
            ||$this->structuralSnapshot($root,$job)!==$snapshot||$index->publicationPins($root,$job,$snapshot)!==$pins)
            throw new RuntimeException('PI_SEGMENTED_PUBLICATION_DRIFT');
        $data=['schema'=>'PI_SEGMENTED_PUBLICATION_CANDIDATE_V1','snapshot'=>$snapshot,'index_pins'=>$pins,
            'catalogue_receipt'=>$stored,'domain_version'=>2,'backing'=>'EXISTING_PRIVATE_JOB_FILES',
            'state'=>'COMPLETE_SCOPE_CANDIDATE_NOT_FINAL_ARCHIVE','semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $this->write($dir,'segmented-publication-v1.json',$data,$reserve);
        return $this->inspectSegmentedCandidate($root,$job);
    }

    public function inspectSegmentedCandidate(string $root,string $job,bool $replay=false):array
    {
        [$dir]=$this->inputs($root,$job);
        $raw=$this->checkpointBytes($dir.'/segmented-publication-v1.json');
        $data=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        $snapshot=$this->structuralSnapshot($root,$job);
        $index=new UnifiedPdfPersistentCatalogue;
        if(($data['schema']??null)!=='PI_SEGMENTED_PUBLICATION_CANDIDATE_V1'||($data['snapshot']??null)!==$snapshot
            ||!($snapshot['complete_selected_scope']??$snapshot['complete_document_scope'])||($data['index_pins']??null)!==$index->publicationPins($root,$job,$snapshot)
            ||($data['domain_version']??null)!==2||($data['backing']??null)!=='EXISTING_PRIVATE_JOB_FILES'
            ||($data['state']??null)!=='COMPLETE_SCOPE_CANDIDATE_NOT_FINAL_ARCHIVE'
            ||($data['semantic_verification']??null)!=='NOT_PERFORMED'||($data['numeric_admission']??null)!==0
            ||($data['production_admission']??null)!=='DENIED'||!is_array($data['catalogue_receipt']??null))
            throw new RuntimeException('PI_SEGMENTED_PUBLICATION_DRIFT');
        if($replay){
            $stored=$this->publicationStreamReceipt($root,$job,$snapshot,true);
            $derived=$this->publicationStreamReceipt($root,$job,$snapshot,false);
            if($stored!==$derived||$stored!==$data['catalogue_receipt']
                ||$this->structuralSnapshot($root,$job)!==$snapshot||$index->publicationPins($root,$job,$snapshot)!==$data['index_pins'])
                throw new RuntimeException('PI_SEGMENTED_PUBLICATION_DRIFT');
        }
        return $data+['publication_sha256'=>strtoupper(hash('sha256',$raw)),
            'replay_state'=>$replay?'EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH':'BACKING_PINS_VERIFIED'];
    }


    /** Independent, private archive candidate. Existing bundle IDs and job
     * completion semantics are deliberately unchanged until route integration. */
    private function independentArchivePath(string $root,string $id):string
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$id)||is_link($root)||!is_dir($root)||($real=realpath($root))===false)
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
        $path=$real.'/.segmented-archive-'.$id;
        if(is_link($path)||(file_exists($path)&&!is_dir($path)))
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
        return $path;
    }

    /** The allowlist is derived from verified scope, never an external path list. */
    private function independentArchiveManifest(string $root,string $job,array $publication):array
    {
        [$dir,$m,$source]=$this->inputs($root,$job);
        $files=[];
        $pin=function(string $name,string $sha,?int $bytes=null)use($dir,&$files):void{
            $p=$dir.'/'.$name;
            clearstatcache(true,$p);
            $size=is_file($p)&&!is_link($p)?filesize($p):false;
            if(!is_int($size)||$size<1||($bytes!==null&&$size!==$bytes)
                ||!hash_equals($sha,strtoupper((string)hash_file('sha256',$p))))
                throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
            $files[$name]=['bytes'=>$size,'sha256'=>$sha];
        };
        $pin('job.json',strtoupper(hash('sha256',$this->checkpointBytes($dir.'/job.json'))));
        $pin('source.pdf',$m['source_sha256']);
        $pin('segmented-publication-v1.json',$publication['publication_sha256']);
        foreach($publication['snapshot']['segments'] as $s)
            $pin('batch-'.$s['start'].'.json',$s['sha256'],$s['bytes']);
        foreach($publication['index_pins'] as $s){
            $prefix='catalogue-v1-'.$s['start'];
            if(is_link($dir.'/'.$prefix)||!is_dir($dir.'/'.$prefix))
                throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
            $pin($prefix.'/manifest.json',$s['manifest_sha256']);
            $pin($prefix.'/index.sqlite',$s['db_sha256'],$s['db_bytes']);
        }
        return ['schema'=>'PI_INDEPENDENT_SEGMENTED_ARCHIVE_CANDIDATE_V1','job_id'=>$job,
            'document_id'=>$m['document_id'],'source_sha256'=>$m['source_sha256'],'physical_pages'=>$m['physical_pages'],
            'publication_sha256'=>$publication['publication_sha256'],'catalogue_receipt'=>$publication['catalogue_receipt'],
            'files'=>$files,'state'=>'INDEPENDENT_CANDIDATE_NOT_LEGACY_BUNDLE','minimum_retention_days'=>365,
            'semantic_verification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED']+$this->scopeFields($m,$publication['snapshot']['completed_pages']);
    }

    private function inspectIndependentDirectory(string $dir,string $id,bool $replay):array
    {
        if(is_link($dir)||!is_dir($dir))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
        $raw=$this->checkpointBytes($dir.'/bundle.json');
        if(!hash_equals($id,strtoupper(hash('sha256',$raw))))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_HASH_HOLD');
        $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        $job=$b['job_id']??'';
        if(!is_string($job)||!preg_match('/\A[A-F0-9]{64}\z/D',$job))
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
        // Reject all unpinned files (including SQLite WAL/journal sidecars)
        // and unexpected directories before any SQLite connection is opened.
        $expected=['bundle.json'=>true];
        if(!is_array($b['files']??null)||count($b['files'])>30003)
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
        $jobName='.pdf-job-'.$job;
        $dirs=[$jobName=>true];
        foreach($b['files'] as $name=>$pin){
            if(!is_string($name)||!preg_match('/\A(?:job\.json|source\.pdf|segmented-publication-v1\.json|batch-[1-9][0-9]*\.json|catalogue-v1-[1-9][0-9]*\/(?:manifest\.json|index\.sqlite))\z/D',$name))
                throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
            $expected[$jobName.'/'.$name]=true;
            if(str_contains($name,'/'))$dirs[$jobName.'/'.dirname($name)]=true;
        }
        $walk=function(string $path,string $prefix='')use(&$walk,&$expected,&$dirs):void{
            foreach(new \FilesystemIterator($path,\FilesystemIterator::SKIP_DOTS) as $e){
                $name=$prefix.$e->getFilename();
                if($e->isLink())throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
                $actual=realpath($e->getPathname());
                $base=realpath($path);
                $normalize=static fn(string $x):string=>DIRECTORY_SEPARATOR==='\\'?strtolower(str_replace('\\','/',$x)):$x;
                if($actual===false||$base===false||$normalize($actual)!==$normalize($base.DIRECTORY_SEPARATOR.$e->getFilename()))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
                if($e->isDir()&&isset($dirs[$name])){
                    unset($dirs[$name]);$walk($e->getPathname(),$name.'/');
                }elseif($e->isFile()&&isset($expected[$name]))unset($expected[$name]);
                else throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
            }
        };
        $walk($dir);
        if($expected||$dirs)throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
        $p=$this->inspectSegmentedCandidate($dir,$job,$replay);
        if($b!==$this->independentArchiveManifest($dir,$job,$p))
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
        return $b+['archive_id'=>$id,'replay_state'=>$p['replay_state']];
    }

    public function inspectIndependentArchive(string $root,string $id,bool $replay=false):array
    {
        return $this->inspectIndependentDirectory($this->independentArchivePath($root,$id),$id,$replay);
    }

    /** Caller holds destination capacity lock (and source job lock for initial
     * publication). Copy only pinned backing objects, then verify independently
     * before atomic visibility. No legacy completion marker or original rewrite. */
    private function stageIndependentArchive(string $sourceRoot,string $destinationRoot,array $b,callable $reserve):array
    {
        $raw=$this->encode($b);$id=strtoupper(hash('sha256',$raw));
        $target=$this->independentArchivePath($destinationRoot,$id);
        if(is_dir($target))return $this->inspectIndependentDirectory($target,$id,true);
        $source=$this->dir($sourceRoot,$b['job_id']);
        $reserve(strlen($raw)+array_sum(array_column($b['files'],'bytes')));
        $stage=dirname($target).'/.segmented-stage-'.bin2hex(random_bytes(16));
        if(!mkdir($stage,0700))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_STAGE_HOLD');
        $jobDir=$this->dir($stage,$b['job_id']);
        try{
            if(!mkdir($jobDir,0700))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_STAGE_HOLD');
            foreach($b['files'] as $name=>$pin){
                $src=$source.'/'.$name;$dst=$jobDir.'/'.$name;
                if(is_link(dirname($src))||is_link($src)||!is_file($src))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_COPY_HOLD');
                if(!is_dir(dirname($dst))&&!mkdir(dirname($dst),0700))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_STAGE_HOLD');
                $in=fopen($src,'rb');$out=fopen($dst,'xb');
                try{
                    if(!$in||!$out||stream_copy_to_stream($in,$out,$pin['bytes']+1)!==$pin['bytes']
                        ||!fflush($out)||(function_exists('fsync')&&!fsync($out)))
                        throw new RuntimeException('PI_SEGMENTED_ARCHIVE_COPY_HOLD');
                }finally{if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);}
                if(DIRECTORY_SEPARATOR!=='\\')chmod($dst,0600);
                if(!hash_equals($pin['sha256'],strtoupper((string)hash_file('sha256',$dst))))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_COPY_HOLD');
            }
            $this->write($stage,'bundle.json',$b,static function(int $bytes):void{});
            $result=$this->inspectIndependentDirectory($stage,$id,true);
            if(!rename($stage,$target))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_COMMIT_HOLD');
            return $result;
        }finally{
            // Only remove our own unpublished stage; never remove source or a
            // previously published archive. Failed cleanup remains capacity-visible.
            if(is_dir($stage)&&!is_link($stage)){
                foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $e){
                    if($e->isDir()&&!$e->isLink())rmdir($e->getPathname());else unlink($e->getPathname());
                }
                rmdir($stage);
            }
        }
    }

    public function publishIndependentArchive(string $root,string $job,callable $reserve):array
    {
        $p=$this->inspectSegmentedCandidate($root,$job,true);
        return $this->stageIndependentArchive($root,$root,$this->independentArchiveManifest($root,$job,$p),$reserve);
    }

    /** Restore or backup a verified independent candidate without live job files. */
    public function copyIndependentArchive(string $sourceRoot,string $destinationRoot,string $id,callable $reserve):array
    {
        $src=$this->independentArchivePath($sourceRoot,$id);
        $b=$this->inspectIndependentDirectory($src,$id,true);
        unset($b['archive_id'],$b['replay_state']);
        return $this->stageIndependentArchive($src,$destinationRoot,$b,$reserve);
    }



    /** Existing archives remain readable if the creation flag is later disabled. */
    public function isIndependentArchive(string $root,string $id):bool
    {
        $path=$this->independentArchivePath($root,$id);
        if(!is_dir($path))return false;
        if(file_exists($root.'/'.$id)||is_link($root.'/'.$id))
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_ID_CONFLICT');
        return true;
    }

    public function independentReceipt(string $root,string $id,bool $replay=false):array
    {
        if(!$this->isIndependentArchive($root,$id))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
        $b=$this->inspectIndependentArchive($root,$id,$replay);
        return ['schema'=>'PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1','bundle_id'=>$id,
            'job_id'=>$b['job_id'],'document_id'=>$b['document_id'],'source_sha256'=>$b['source_sha256'],
            'physical_pages'=>$b['physical_pages'],'completed_pages'=>$b['target_pages']??$b['physical_pages'],'complete_document_scope'=>$b['complete_document_scope']??true,
            'format'=>'pdf','extraction_scope'=>'PDF_UNIFIED_SEGMENTED','fragment_count'=>$b['catalogue_receipt']['counts']['fragments'],
            'counts'=>$b['catalogue_receipt']['counts'],'catalogue_receipt'=>$b['catalogue_receipt'],
            'minimum_retention_days'=>$b['minimum_retention_days'],'replay_state'=>$b['replay_state'],
            'state'=>'INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES','semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED']+array_intersect_key($b,array_flip(['selected_pages','target_pages','observed_pages','complete_selected_scope','selected_scope_mode']));
    }

    /** Server-generated paths only; never expose paths to the caller over HTTP. */
    public function independentContext(string $root,string $id):array
    {
        $b=$this->independentReceipt($root,$id);$dir=$this->independentArchivePath($root,$id);
        return [$dir,$b['job_id'],$this->structuralSnapshot($dir,$b['job_id']),$b];
    }

    public function independentOriginal(string $root,string $id):string
    {
        [$dir,$job]=$this->independentContext($root,$id);
        return $this->dir($dir,$job).'/source.pdf';
    }

    public function completedReceipt(string $root,string $job):array
    {
        [$dir,$m]=$this->inputs($root,$job);
        $marker=$this->read($dir.'/complete.json');$id=$marker['bundle_id']??'';
        if(($marker['archive_kind']??null)==='INDEPENDENT_SEGMENTED_V1'){
            $r=$this->independentReceipt($root,$id);
            if($r['job_id']!==$job||$r['source_sha256']!==$m['source_sha256']||$r['document_id']!==$m['document_id']
                ||$r['physical_pages']!==$m['physical_pages']||($r['selected_pages']??[])!==$this->selection($m)||($r['selected_scope_mode']??null)!==($m['selected_scope_mode']??null))
                throw new RuntimeException('PI_SEGMENTED_COMPLETION_DRIFT');
            return $r;
        }
        if(array_key_exists('archive_kind',$marker))throw new RuntimeException('PI_PDF_JOB_CHECKPOINT');
        return (new DocumentEvidenceReplay)->inspectDocument($root,$id);
    }

    /** Independent reads never fall back to on-demand catalogue derivation. */
    public function searchIndependentArchive(string $root,string $id,string $query,int $limit=25):array
    {
        $dir=$this->independentArchivePath($root,$id);
        $b=$this->inspectIndependentDirectory($dir,$id,false);
        $snapshot=$this->structuralSnapshot($dir,$b['job_id']);
        $r=(new UnifiedPdfPersistentCatalogue)->search($dir,$b['job_id'],$snapshot,$query,$limit);
        if($r===null||$this->inspectIndependentDirectory($dir,$id,false)!==$b)
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_INDEX_HOLD');
        return $r+['archive_id'=>$id,'archive_basis'=>'INDEPENDENT_SEGMENTED_CANDIDATE'];
    }

    /** Withhold the terminal receipt until the complete stored stream has
     * matched its publication hash. No full catalogue array is assembled. */
    public function streamIndependentArchive(string $root,string $id):\Generator
    {
        $dir=$this->independentArchivePath($root,$id);
        $b=$this->inspectIndependentDirectory($dir,$id,false);
        $snapshot=$this->structuralSnapshot($dir,$b['job_id']);
        $digest=hash_init('sha256');$bytes=0;$lines=0;$last=null;
        foreach($this->streamCatalogueSnapshot($dir,$b['job_id'],$snapshot,true,true) as $line){
            if($last!==null)yield $last;
            hash_update($digest,$line);$bytes+=strlen($line);$lines++;$last=$line;
        }
        $receipt=$b['catalogue_receipt'];
        if($last===null||$bytes!==$receipt['stream_bytes']||$lines!==$receipt['line_count']
            ||!hash_equals($receipt['export_sha256'],strtoupper(hash_final($digest)))
            ||$this->inspectIndependentDirectory($dir,$id,false)!==$b)
            throw new RuntimeException('PI_SEGMENTED_ARCHIVE_STREAM_HOLD');
        yield $last;
    }

    /** Literal search on verified prefix, no entire-document catalogue in RAM. */
    public function searchCatalogueSnapshot(string $root,string $job,array $snapshot,string $query,int $limit=25):array
    {
        if(UnifiedPdfPersistentCatalogue::enabled()){
            $cached=(new UnifiedPdfPersistentCatalogue)->search($root,$job,$snapshot,$query,$limit);
            if($cached!==null)return $cached;
        }
        $matches=[];$count=0;$fragments=0;$search=new DocumentEvidenceCatalogue;
        foreach($this->catalogueSegments($root,$job,$snapshot) as $part){
            $c=$part['catalogue'];$r=$search->search($c,$query,$limit);
            $count+=$r['match_count'];$fragments+=$c['fragment_count'];
            foreach($r['records'] as $record)if(count($matches)<$limit)$matches[]=$record;
            unset($part,$c,$r);
        }
        return ['schema'=>'PI_SEGMENTED_CATALOGUE_SEARCH_V1','job_id'=>$job,'source_sha256'=>$snapshot['source_sha256'],
            'completed_pages'=>$snapshot['completed_pages'],'physical_pages'=>$snapshot['physical_pages'],
            'complete_document_scope'=>$snapshot['complete_document_scope'],'fragment_count'=>$fragments,
            'match_count'=>$count,'returned_count'=>count($matches),'records'=>$matches,
            'method'=>'LITERAL_ALL_TERMS','coverage'=>'COMMITTED_PREFIX_CANDIDATES_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED']+array_intersect_key($snapshot,array_flip(['selected_pages','target_pages','observed_pages','complete_selected_scope','selected_scope_mode']));
    }

    /** Inventory is a lightweight progress observation, not archive admission.
     * Original bytes and all observations are verified on actual resume. */

    /** Bounded, same-tenant discovery from pinned compact manifests. Full
     * backing verification happens when an archive is opened, not on polling. */
    public function independentInventory(string $root):array
    {
        $rows=[];$observed=0;$truncated=false;
        foreach(new \FilesystemIterator($root,\FilesystemIterator::SKIP_DOTS) as $e){
            if(!preg_match('/\A\.segmented-archive-([A-F0-9]{64})\z/D',$e->getFilename(),$m))continue;
            if(++$observed>1000){$truncated=true;break;}
            try{
                if($e->isLink()||!$e->isDir()||!$this->isIndependentArchive($root,$m[1]))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
                $raw=$this->checkpointBytes($e->getPathname().'/bundle.json');
                if(!hash_equals($m[1],strtoupper(hash('sha256',$raw))))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_HASH_HOLD');
                $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
                if(($b['schema']??null)!=='PI_INDEPENDENT_SEGMENTED_ARCHIVE_CANDIDATE_V1'
                    ||!is_string($b['document_id']??null)||strlen($b['document_id'])>128
                    ||!is_int($b['physical_pages']??null)||$b['physical_pages']<1||$b['physical_pages']>10000
                    ||($b['numeric_admission']??null)!==0||($b['production_admission']??null)!=='DENIED')
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
                $rows[]=['archive_id'=>$m[1],'document_id'=>$b['document_id'],'physical_pages'=>$b['physical_pages'],
                    'state'=>'MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED']+array_intersect_key($b,array_flip(['selected_pages','target_pages','selected_scope_mode']));
            }catch(\Throwable){$rows[]=['archive_id'=>$m[1],'state'=>'UNAVAILABLE'];}
        }
        usort($rows,static fn($a,$b)=>strcmp($a['document_id']??'',$b['document_id']??'')?:strcmp($a['archive_id'],$b['archive_id']));
        return ['archives'=>$rows,'truncated'=>$truncated];
    }

    /** Bounded same-tenant discovery of page-one companion archives.
     * A manifest pin is a filter only: the caller reopens the verified
     * independent archive before using any evidence. */
    public function discoverCoverCompanion(string $root,array $target):array
    {
        $result=['state'=>'NO_COVER_COMPANION','archive_id'=>null,'matches'=>0,'examined'=>0];
        $matches=[];$unavailable=false;
        foreach(new \FilesystemIterator($root,\FilesystemIterator::SKIP_DOTS) as $e){
            if(!preg_match('/\A\.segmented-archive-([A-F0-9]{64})\z/D',$e->getFilename(),$m))continue;
            if(++$result['examined']>1000){$result['state']='HOLD_COVER_INVENTORY_LIMIT';return $result;}
            try{
                if($e->isLink()||!$e->isDir()||!$this->isIndependentArchive($root,$m[1]))
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
                $raw=$this->checkpointBytes($e->getPathname().'/bundle.json');
                if(!hash_equals($m[1],strtoupper(hash('sha256',$raw))))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_HASH_HOLD');
                $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
                if(($b['schema']??null)!=='PI_INDEPENDENT_SEGMENTED_ARCHIVE_CANDIDATE_V1'
                    ||!is_string($b['source_sha256']??null)||!is_int($b['physical_pages']??null)
                    ||($b['numeric_admission']??null)!==0||($b['production_admission']??null)!=='DENIED')
                    throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PIN_HOLD');
                if($b['source_sha256']!==$target['source_sha256']||$b['physical_pages']!==$target['physical_pages'])continue;
                if(($b['observed_pages']??null)!==[1]||!($b['complete_selected_scope']??false))continue;
                $matches[]=$m[1];
            }catch(\Throwable){$unavailable=true;}
        }
        $result['matches']=count($matches);
        if($unavailable){$result['state']='HOLD_COVER_INVENTORY_UNAVAILABLE';return $result;}
        if(count($matches)>1){$result['state']='HOLD_COVER_COMPANION_AMBIGUOUS';return $result;}
        if(count($matches)===1){
            $result['state']='UNIQUE_PAGE_ONE_COMPANION_CANDIDATE';$result['archive_id']=$matches[0];
        }
        return $result;
    }

    public function inventory(string $root):array
    {
        $jobs=[];
        foreach(new \FilesystemIterator($root,\FilesystemIterator::SKIP_DOTS) as $entry){
            if(!preg_match('/\A\.pdf-job-([A-F0-9]{64})\z/D',$entry->getFilename(),$match))continue;
            $id=$match[1];
            try{
                if($entry->isLink()||!$entry->isDir())throw new RuntimeException('PI_PDF_JOB_PATH');
                [$dir,$m]=$this->inputs($root,$id,false);
                $done=$this->completed($dir,$m);
                $row=['job_id'=>$id,'document_id'=>$m['document_id'],'physical_pages'=>$m['physical_pages'],
                    'completed_pages'=>$done,'state'=>$done===$this->target($m)?'READY_TO_ARCHIVE':'PENDING']+$this->scopeFields($m,$done);
                $row['persistent_catalogue_enabled']=UnifiedPdfPersistentCatalogue::enabled();
                if(is_file($dir.'/complete.json')){
                    $bundle=$this->read($dir.'/complete.json')['bundle_id']??null;
                    if(!is_string($bundle)||!preg_match('/\A[A-F0-9]{64}\z/D',$bundle))throw new RuntimeException('PI_PDF_JOB_CHECKPOINT');
                    $row['state']='COMPLETE';$row['bundle_id']=$bundle;
                    $kind=$this->read($dir.'/complete.json')['archive_kind']??null;
                    if($kind!==null){
                        if($kind!=='INDEPENDENT_SEGMENTED_V1')throw new RuntimeException('PI_PDF_JOB_CHECKPOINT');
                        $row['archive_kind']=$kind;
                    }
                }
                $jobs[]=$row;
            }catch(\Throwable){
                $jobs[]=['job_id'=>$id,'document_id'=>null,'state'=>'UNAVAILABLE','completed_pages'=>null,'physical_pages'=>null];
            }
        }
        usort($jobs,static fn($a,$b)=>($a['state']==='COMPLETE')<=>($b['state']==='COMPLETE')?:strcmp($a['document_id']??'',$b['document_id']??'')?:strcmp($a['job_id'],$b['job_id']));
        $independent=$this->independentInventory($root);
        return ['schema'=>'PI_PDF_JOB_INVENTORY_V1','jobs'=>$jobs,'basis'=>'LOCAL_CHECKPOINT_INVENTORY_NOT_CONTENT_VERIFICATION',
            'independent_archives'=>$independent['archives'],'independent_archives_truncated'=>$independent['truncated']];
    }

    public function state(string $root,string $job,bool $verifySource=true):array{
        [$dir,$m]=$this->inputs($root,$job,$verifySource);
        $done=$this->completed($dir,$m);
        $result=['schema'=>'PI_PDF_JOB_V1','job_id'=>$job,'state'=>$done===$this->target($m)?'READY_TO_ARCHIVE':'PENDING',
            'completed_pages'=>$done,'physical_pages'=>$m['physical_pages'],'source_sha256'=>$m['source_sha256']]+$this->scopeFields($m,$done);
        $result['persistent_catalogue_enabled']=UnifiedPdfPersistentCatalogue::enabled();
        if((new UnifiedPdfNativeTextIndex)->exists($dir))
            $result['native_text_index_state']='AVAILABLE_UNVERIFIED';
        elseif(UnifiedPdfNativeTextIndex::enabled())$result['native_text_index_state']=$done===0?'PENDING':'NOT_AVAILABLE';
        if(is_file($dir.'/complete.json')){
            $marker=$this->read($dir.'/complete.json');
            return $result+array_intersect_key($marker,array_flip(['bundle_id','archive_kind']));
        }
        return $result;
    }
    /** An overlap page loses its inbound continuation flag when it becomes
     * the first page of the next engine request. That flag is relative to
     * the request, not a difference in its observed cells or geometry.
     * Only adjudicate a boundary when the engine claims a new continuation.
     */
    public function reconcileBoundary(array $retained,array $overlap,array $next,array &$advisories):array
    {
        $claims=array_filter($next['blocks'],static fn($b)=>$b['kind']==='table'&&($b['continues_prev']??false));
        if(!$claims)return $next;
        $normalized=static function(array $p):array{
            foreach($p['blocks'] as &$b)if($b['kind']==='table')unset($b['continues_prev']);
            unset($b);
            return $p;
        };
        if($normalized($retained)!==$normalized($overlap)){
            foreach($next['blocks'] as &$b)if($b['kind']==='table')$b['continues_prev']=false;
            unset($b);
            $advisories[]='BATCH_BOUNDARY_CONTINUITY_NOT_CONFIRMED';
            return $next;
        }
        // Same retained overlap establishes observation parity, not identity
        // of the next table. A new explicit year/role header may contradict an
        // engine continuation even when physical column counts agree.
        // Only handle unambiguous, bounded explicit single-column anchors;
        // missing or complex headers retain existing candidate behavior.
        $profile=static function(array $table):array{
            $years=[];$roles=[];
            foreach($table['cells']??[] as $c){
                if(!is_int($c['r']??null)||$c['r']<0||$c['r']>=5
                    ||!is_int($c['c']??null)||$c['c']<0||$c['c']>=200
                    ||($c['cs']??null)!==1||!is_string($c['text']??null))continue;
                $raw=trim($c['text']);$col=$c['c'];
                if(preg_match('/^20\d{2}$/D',$raw))$years[$col][$raw]=true;
                $role=strtoupper($raw);
                if(in_array($role,['TARGET','PAGU'],true))$roles[$col][$role]=true;
            }
            $result=[];
            foreach($roles as $col=>$rs)
                if(count($rs)===1&&count($years[$col]??[])===1)
                    $result[$col]=[array_key_first($years[$col]),array_key_first($rs)];
            ksort($result,SORT_NUMERIC);
            return count($result)>=2?$result:[];
        };
        $prior=array_values(array_filter($retained['blocks'],static fn($b)=>$b['kind']==='table'));
        if($prior){
            $previous=$profile($prior[count($prior)-1]);
            foreach($next['blocks'] as &$b){
                if($b['kind']!=='table')continue;
                if(($b['continues_prev']??false)&&$previous){
                    $current=$profile($b);
                    if($current&&array_keys($current)===array_keys($previous)&&$current!==$previous){
                        $b['continues_prev']=false;
                        $advisories[]='BATCH_BOUNDARY_EXPLICIT_HEADER_CONFLICT';
                    }
                }
                // Only the first table on the incoming page can continue
                // the last table of the previous physical page.
                break;
            }
            unset($b);
        }
        return $next;
    }
    /** Never append a changed extraction engine to a retained partial job.
     * Completed old jobs may still finalize or reopen without re-extraction. */
    private function assertResumeEngine(string $dir,?int $previousStart):void
    {
        if($previousStart===null)return;
        $prior=$this->read($dir.'/batch-'.$previousStart.'.json');
        if(($prior['engines'][NativeUnifiedPdfPipeline::ENGINE]??null)!==NativeUnifiedPdfPipeline::VERSION)
            throw new RuntimeException('PI_PDF_JOB_ENGINE_RESTART_REQUIRED');
    }

    /** Compute the next observations outside the tenant capacity lock.
     * Caller holds the per-job worker lock; commit rechecks current scope. */
    public function prepare(string $root,string $job,?callable $progress=null,?int $maxNewPages=null):?array
    {
        [$dir,$m,$source]=$this->inputs($root,$job);
        $previousStart=null;$done=$this->completed($dir,$m,$previousStart);$n=$m['physical_pages'];
        if($done===$this->target($m)||is_file($dir.'/complete.json'))return null;
        $this->assertResumeEngine($dir,$previousStart);
        return (new UnifiedPdfEvidence)->observations($m['document_id'],$source,$m['source_sha256'],$n,$this->nextWindow($source,$m,$done,$maxNewPages),$progress);
    }
    public function advance(string $root,string $job,callable $reserve,?array $prepared=null):array{
        [$dir,$m,$source]=$this->inputs($root,$job);
        $reader=new DocumentEvidenceReplay;
        if(is_file($dir.'/complete.json'))return $this->completedReceipt($root,$job);
        $previousStart=null;$done=$this->completed($dir,$m,$previousStart);$n=$m['physical_pages'];$engine=new UnifiedPdfEvidence;
        if($done<$this->target($m)){
            $this->assertResumeEngine($dir,$previousStart);
            if($prepared!==null&&($prepared['engines'][NativeUnifiedPdfPipeline::ENGINE]??null)!==NativeUnifiedPdfPipeline::VERSION)
                throw new RuntimeException('PI_PDF_JOB_ENGINE_RESTART_REQUIRED');
        }
        if($done<$this->target($m)&&$this->contiguous($m)){
            $start=$this->nextStart($m,$done);$window=$this->nextWindow($source,$m,$done);$end=end($window);
            $o=$prepared??$engine->observations($m['document_id'],$source,$m['source_sha256'],$n,$window);
            if(($o['schema']??null)!=='PI_UNIFIED_PDF_V1'||($o['source_sha256']??null)!==$m['source_sha256']
                ||($o['physical_pages']??null)!==$n||($o['selected_pages']??null)!==$window||array_column($o['pages']??[],'page')!==$window
                ||!is_array($o['engines']??null)||!is_array($o['resource_advisories']??null))throw new RuntimeException('PI_PDF_JOB_BATCH_SCOPE');
            if($done>0){
                $previous=$this->read($dir.'/batch-'.$previousStart.'.json');
                $last=end($previous['pages']);$overlap=array_shift($o['pages']);
                $o['pages'][0]=$this->reconcileBoundary($last,$overlap,$o['pages'][0],$o['resource_advisories']);
            }else{
                // The physical page before the selected interval is not observed.
                foreach($o['pages'][0]['blocks'] as &$block)if($block['kind']==='table')$block['continues_prev']=false;
                unset($block);
            }
            $o['selected_pages']=range($start,$end);$this->batchEnd($o,$m,$start);
            $this->write($dir,'batch-'.$start.'.json',$o,$reserve);return $this->state($root,$job);
        }
        if($done<$this->target($m)&&$this->selection($m)){
            $page=$this->nextStart($m,$done);
            $o=$prepared??$engine->observations($m['document_id'],$source,$m['source_sha256'],$n,[$page]);
            $this->batchEnd($o,$m,$page);
            if(!is_array($o['engines']??null)||!is_array($o['resource_advisories']??null))throw new RuntimeException('PI_PDF_JOB_BATCH_SCOPE');
            $this->write($dir,'batch-'.$page.'.json',$o,$reserve);
            return $this->state($root,$job);
        }
        if($done<$n&&!$this->selection($m)){
            $start=$done+1;
            $window=$prepared!==null&&$this->adaptive($m)?($prepared['selected_pages']??[]):$this->nextWindow($source,$m,$done);
            $end=is_array($window)&&$window?end($window):null;
            if(!is_int($end)||$end<$start||$end>min($start+($this->adaptive($m)?15:self::BATCH-1),$n)||$window!==range(max(1,$done),$end))throw new RuntimeException('PI_PDF_WINDOW_SCOPE');
            // Include one preceding page to preserve engine-native continuity
            // only when its retained observations match the overlap exactly.
            $first=max(1,$start-1);
            $o=$prepared??$engine->observations($m['document_id'],$source,$m['source_sha256'],$n,range($first,$end));
            if(($o['schema']??null)!=='PI_UNIFIED_PDF_V1'||($o['source_sha256']??null)!==$m['source_sha256']||($o['physical_pages']??null)!==$n||($o['selected_pages']??null)!==range($first,$end)||array_column($o['pages'],'page')!==range($first,$end))
                throw new RuntimeException('PI_PDF_JOB_BATCH_SCOPE');
            if($first<$start){
                $previous=$this->read($dir.'/batch-'.($previousStart).'.json');
                $last=end($previous['pages']);$overlap=array_shift($o['pages']);
                $o['pages'][0]=$this->reconcileBoundary($last,$overlap,$o['pages'][0],$o['resource_advisories']);
            }
            $o['selected_pages']=range($start,$end);
            $this->write($dir,'batch-'.$start.'.json',$o,$reserve);
            return $this->state($root,$job);
        }
        // Persist the chosen finalization mode before publication. A retry
        // cannot switch to a monolithic archive, including after flag changes.
        $segmentedIntent=$dir.'/segmented-finalize.json';
        $legacyIntent=$dir.'/finalize.json';
        if((($m['segmented_finalization_required']??false)===true||file_exists($segmentedIntent)||is_link($segmentedIntent))&&(file_exists($legacyIntent)||is_link($legacyIntent)))
            throw new RuntimeException('PI_PDF_JOB_FINALIZATION_INTENT');
        if(($m['segmented_finalization_required']??false)===true||file_exists($segmentedIntent)||is_link($segmentedIntent)||
            (getenv('PI_SEGMENTED_FINAL_ARCHIVE')==='true'&&!file_exists($legacyIntent)&&!is_link($legacyIntent))){
            if(!UnifiedPdfPersistentCatalogue::enabled())throw new RuntimeException('PI_PERSISTENT_CATALOGUE_DISABLED');
            if(!file_exists($segmentedIntent)&&!is_link($segmentedIntent))
                $this->write($dir,'segmented-finalize.json',['schema'=>'PI_SEGMENTED_FINALIZATION_V1','job_id'=>$job],$reserve);
            if($this->read($segmentedIntent)!==['schema'=>'PI_SEGMENTED_FINALIZATION_V1','job_id'=>$job])
                throw new RuntimeException('PI_PDF_JOB_FINALIZATION_INTENT');
            $this->publishSegmentedCandidate($root,$job,$reserve);
            $archive=$this->publishIndependentArchive($root,$job,$reserve);
            $result=$this->independentReceipt($root,$archive['archive_id']);
            $this->write($dir,'complete.json',['bundle_id'=>$result['bundle_id'],'archive_kind'=>'INDEPENDENT_SEGMENTED_V1'],$reserve);
            return $result;
        }
        $all=['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$m['source_sha256'],'physical_pages'=>$n,'selected_pages'=>range(1,$n),'pages'=>[],'engines'=>[],'resource_advisories'=>[]];
        for($start=1;$start<=$n;$start=$end+1){
            $b=$this->read($dir.'/batch-'.$start.'.json');$end=$this->batchEnd($b,$m,$start);$expected=range($start,$end);
            if($b['source_sha256']!==$m['source_sha256']||$b['physical_pages']!==$n||$b['selected_pages']!==$expected||array_column($b['pages'],'page')!==$expected)
                throw new RuntimeException('PI_PDF_JOB_BATCH_SCOPE');
            foreach($b['engines'] as $k=>$v)if(isset($all['engines'][$k])&&$all['engines'][$k]!==$v)throw new RuntimeException('PI_PDF_JOB_ENGINE_VERSION_CHANGED');
            $all['engines']=array_replace($all['engines'],$b['engines']);
            array_push($all['pages'],...$b['pages']);array_push($all['resource_advisories'],...$b['resource_advisories']);
        }
        $all['resource_advisories']=array_values(array_unique($all['resource_advisories']));
        // Freeze the publication timestamp before publication so a retry
        // after the archive rename but before complete.json resolves the same ID.
        if(!is_file($dir.'/finalize.json'))$this->write($dir,'finalize.json',['created_at'=>gmdate('c')],$reserve);
        $intent=$this->read($dir.'/finalize.json');
        if(!is_string($intent['created_at']??null))throw new RuntimeException('PI_PDF_JOB_FINALIZATION_INTENT');
        $result=$reader->archiveDocument($root,$source,$m['document_id'],$m['source_sha256'],$n,$reserve,'PDF_UNIFIED',[],$all,$intent['created_at']);
        $this->write($dir,'complete.json',['bundle_id'=>$result['bundle_id']],$reserve);
        return $result;
    }
}
