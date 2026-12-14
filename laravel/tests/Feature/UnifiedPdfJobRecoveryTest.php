<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfJob;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use App\Models\User;
use RuntimeException;
use Tests\TestCase;

/** Focused publication crash tests. Synthetic checkpoint observations, not
 * an additional engine accuracy test. Real engine/browser resume tested separately. */
final class UnifiedPdfJobRecoveryTest extends TestCase
{
    use LazilyRefreshDatabase;
    private function fixture(int $pageCount=9):array
    {
        Storage::fake('local');
        config(['filesystems.disks.local.root'=>Storage::disk('local')->path('')]);
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot('ID-DIY-YOG',false,true);
        $source=Storage::disk('local')->path('fixture.pdf');
        // A minimal PDF with explicit xref and no content streams.
        $kids=[];$objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>'];
        for($i=3;$i<=2+$pageCount;$i++){
            $kids[]=$i.' 0 R';
            $objects[$i]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> >>';
        }
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count '.$pageCount.' >>';ksort($objects);
        $pdf="%PDF-1.4\n";$offsets=[];
        foreach($objects as $i=>$obj){$offsets[$i]=strlen($pdf);$pdf.="$i 0 obj\n$obj\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 ".($pageCount+3)."\n0000000000 65535 f \n";
        foreach($offsets as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
        $pdf.="trailer\n<< /Size ".($pageCount+3)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
        file_put_contents($source,$pdf);
        return [$root,$source,strtoupper(hash('sha256',$pdf))];
    }
    private function archiveIds(string $root):array
    {
        return array_values(array_filter(scandir($root),static fn($n)=>preg_match('/\A[A-F0-9]{64}\z/D',$n)===1));
    }
    public function test_failed_job_creation_can_be_retried_without_orphan_job():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;$calls=0;
        try{
            $job->start($root,$source,'QA-START',$sha,9,static function(int $bytes)use(&$calls):void{
                if(++$calls===2)throw new RuntimeException('TEST_RESERVATION_INTERRUPTED');
            });
            self::fail('Expected interruption');
        }catch(RuntimeException $e){self::assertSame('TEST_RESERVATION_INTERRUPTED',$e->getMessage());}
        self::assertSame([],glob($root.'/.pdf-job-*'));
        $r=$job->start($root,$source,'QA-START',$sha,9,static function(int $bytes):void{});
        self::assertSame(0,$r['completed_pages']);self::assertSame($sha,$r['source_sha256']);
    }
    public function test_job_inventory_recovers_multiple_jobs_without_browser_storage_and_is_tenant_scoped():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;$reader=new DocumentEvidenceReplay;
        $reserve=static function(int $bytes):void{};
        $first=$job->start($root,$source,'QA-A',$sha,9,$reserve);
        $second=$job->start($root,$source,'QA-B',$sha,9,$reserve);
        $other=$reader->tenantArchiveRoot('QA-OTHER',false,true);
        $foreign=$job->start($other,$source,'QA-FOREIGN',$sha,9,$reserve);
        config(['pi.document_evidence.enabled'=>true]);
        $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        $r=$this->getJson('/api/document-evidence/pdf-jobs')->assertOk()->assertJsonPath('schema','PI_PDF_JOB_INVENTORY_V1')->json();
        self::assertSame([$first['job_id'],$second['job_id']],array_column($r['jobs'],'job_id'));
        self::assertNotContains($foreign['job_id'],array_column($r['jobs'],'job_id'));
        self::assertSame([0,0],array_column($r['jobs'],'completed_pages'));
        // Inventory is not integrity verification. Actual resume must reject changed source.
        $path=$root.'/.pdf-job-'.$first['job_id'].'/source.pdf';
        file_put_contents($path,'tampered');
        $this->getJson('/api/document-evidence/pdf-jobs')->assertOk()->assertJsonCount(2,'jobs');
        $this->getJson('/api/document-evidence/pdf-jobs/'.$first['job_id'])->assertStatus(503);
        $this->getJson('/api/document-evidence/pdf-jobs/'.$foreign['job_id'])->assertStatus(503);
        $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
        $this->getJson('/api/document-evidence/pdf-jobs')->assertForbidden();
    }

    public function test_adaptive_checkpoints_preserve_contiguous_scope_and_finalize():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $reserve=static function(int $bytes):void{};
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');
            $s=$job->start($root,$source,'QA-ADAPTIVE',$sha,9,$reserve);
            $id=$s['job_id'];$dir=$root.'/.pdf-job-'.$id;
            self::assertSame('ADAPTIVE_V1',json_decode(file_get_contents($dir.'/job.json'),true)['batch_policy']);
            // Prepared observations are controlled fixtures, not engine inference.
            foreach([[1,3],[4,4],[5,9]] as [$start,$end]){
                $nums=range(max(1,$start-1),$end);$pages=[];
                foreach($nums as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[
                    ['kind'=>'text','bbox'=>[0,0,10,10],'coordinate_space'=>'NORMALIZED_PAGE','text'=>'Adaptive fixture '.$n]
                ]];
                $b=['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>$nums,
                    'pages'=>$pages,'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]];
                $r=$job->advance($root,$id,$reserve,$b);
                self::assertSame($end,$r['completed_pages']);
                self::assertSame(range($start,$end),json_decode(file_get_contents($dir.'/batch-'.$start.'.json'),true)['selected_pages']);
            }
            self::assertSame('READY_TO_ARCHIVE',$job->state($root,$id)['state']);
            $r=$job->advance($root,$id,$reserve);
            self::assertSame(range(1,9),$r['unified_pdf']['coverage']['selected_pages']);
            self::assertSame('RETAINED_OBSERVATION_REPLAY_MATCH',(new DocumentEvidenceReplay)->inspectDocument($root,$r['bundle_id'],true)['state']);
            self::assertSame($r['bundle_id'],$job->advance($root,$id,$reserve)['bundle_id']);
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=false');
            self::assertSame($id,$job->start($root,$source,'QA-ADAPTIVE',$sha,9,$reserve)['job_id']);
        }finally{$prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);}
    }

    public function test_elapsed_batch_budget_is_bounded_and_checkpoint_bound():void
    {
        $w=\App\Services\Pi\Development\UnifiedPdfWorker::class;
        self::assertSame(16,$w::nextPageCap(null,0));
        $slow=['completed_pages'=>14,'new_pages'=>12,'milliseconds'=>600000];
        self::assertSame(3,$w::nextPageCap($slow,14));
        self::assertSame(16,$w::nextPageCap($slow,15));
        self::assertSame(1,$w::nextPageCap(['completed_pages'=>2,'new_pages'=>1,'milliseconds'=>1700000],2));
        self::assertSame(4,$w::nextPageCap(['completed_pages'=>2,'new_pages'=>2,'milliseconds'=>10000],2));
        self::assertSame(16,$w::nextPageCap(['completed_pages'=>2,'new_pages'=>0,'milliseconds'=>0],2));
    }

    public function test_corrupt_fixed_checkpoint_is_not_counted_as_progress():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $r=$job->start($root,$source,'QA-CORRUPT',$sha,9,static function(int $n):void{});
        $dir=$root.'/.pdf-job-'.$r['job_id'];
        file_put_contents($dir.'/batch-1.json','{"schema":"wrong"}');
        self::assertSame('UNAVAILABLE',$job->inventory($root)['jobs'][0]['state']);
        $this->expectExceptionMessage('PI_PDF_JOB_BATCH_SCOPE');
        $job->state($root,$r['job_id']);
    }

    public function test_missing_checkpoint_prefix_cannot_be_mistaken_for_fresh_work():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $r=$job->start($root,$source,'QA-GAP',$sha,9,static function(int $n):void{});
        $dir=$root.'/.pdf-job-'.$r['job_id'];
        file_put_contents($dir.'/batch-9.json','{}');
        self::assertSame('UNAVAILABLE',$job->inventory($root)['jobs'][0]['state']);
        $this->expectExceptionMessage('PI_PDF_JOB_CHECKPOINT_GAP');
        $job->state($root,$r['job_id']);
    }

    public function test_structural_stream_pins_prefix_and_rejects_changed_checkpoint():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $reserve=static function(int $bytes):void{};
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');
            $s=$job->start($root,$source,'QA-STREAM',$sha,9,$reserve);
            $id=$s['job_id'];$dir=$root.'/.pdf-job-'.$id;
            $write=function(int $start,int $end)use($dir,$sha):void{
                $pages=[];
                foreach(range($start,$end) as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[
                    ['kind'=>'text','text'=>'Fixture '.$n,'bbox'=>[0,0,1,1],'coordinate_space'=>'NORMALIZED_PAGE']]];
                file_put_contents($dir.'/batch-'.$start.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>range($start,$end),'pages'=>$pages,
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            };
            $write(1,4);$snapshot=$job->structuralSnapshot($root,$id);
            self::assertSame(4,$snapshot['completed_pages']);self::assertFalse($snapshot['complete_document_scope']);
            $write(5,9); // concurrent publication belongs to next snapshot
            $lines=iterator_to_array($job->streamStructuralSnapshot($root,$id,$snapshot),false);
            $footer=json_decode(array_pop($lines),true,16,JSON_THROW_ON_ERROR);
            self::assertSame(4,$footer['completed_pages']);
            self::assertSame(strtoupper(hash('sha256',implode('',$lines))),$footer['stream_sha256']);
            self::assertSame(9,$job->structuralSnapshot($root,$id)['completed_pages']);
            $snapshot=$job->structuralSnapshot($root,$id);
            file_put_contents($dir.'/batch-5.json',' ',FILE_APPEND);
            $this->expectExceptionMessage('PI_PDF_STRUCTURAL_SNAPSHOT_DRIFT');
            iterator_to_array($job->streamStructuralSnapshot($root,$id,$snapshot),false);
        }finally{$prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);}
    }

    public function test_structural_stream_exceeds_legacy_archive_byte_limit_without_merging_batches():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');
            $s=$job->start($root,$source,'QA-STREAM-LARGE',$sha,9,static function(int $bytes):void{});
            $id=$s['job_id'];$dir=$root.'/.pdf-job-'.$id;
            // Controlled large observations, not extracted PDF text.
            $text=str_repeat('a',3*1024*1024);
            foreach([[1,3],[4,6],[7,9]] as [$start,$end]){
                $pages=[];
                foreach(range($start,$end) as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>$text]]];
                file_put_contents($dir.'/batch-'.$start.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>range($start,$end),'pages'=>$pages,
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
                unset($pages);
            }
            $snapshot=$job->structuralSnapshot($root,$id);
            self::assertGreaterThan(24*1024*1024,$snapshot['observation_bytes']);
            self::assertTrue($snapshot['complete_document_scope']);
            $digest=hash_init('sha256');$pages=0;$footer=null;
            foreach($job->streamStructuralSnapshot($root,$id,$snapshot) as $line){
                $row=json_decode($line,true,96,JSON_THROW_ON_ERROR);
                if(($row['schema']??null)==='PI_STRUCTURAL_OBSERVATION_STREAM_END_V1'){$footer=$row;continue;}
                if(($row['kind']??null)==='PAGE'){$pages++;self::assertSame($pages,$row['observation']['page']);}
                hash_update($digest,$line);unset($row,$line);
            }
            self::assertSame(9,$pages);self::assertSame(9,$footer['completed_pages']);
            self::assertSame(strtoupper(hash_final($digest)),$footer['stream_sha256']);
        }finally{$prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);}
    }

    public function test_segmented_catalogue_preserves_table_chain_domain_context_and_search_order():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');
            $state=$job->start($root,$source,'QA-SEGMENT-CONTEXT',$sha,9,static function(int $bytes):void{});
            $id=$state['job_id'];$dir=$root.'/.pdf-job-'.$id;
            $table=static function(array $rows,bool $continues):array{
                $cells=[];
                foreach($rows as $r=>$row)foreach($row as $c=>$text)$cells[]=['r'=>$r,'c'=>$c,'rs'=>1,'cs'=>1,'text'=>$text];
                return ['kind'=>'table','bbox'=>[0,0,1,1],'coordinate_space'=>'NORMALIZED_PAGE','continues_prev'=>$continues,'cells'=>$cells];
            };
            $pages=[
                ['page'=>1,'engine'=>'mineru','blocks'=>[$table([
                    ['Kode','Indikator','2027','2027'],['','','Target','Pagu'],
                    ['2.11.11.2.01.0004','Pekerjaan (Dokumen)','1','1000']
                ],false)]],
                ['page'=>2,'engine'=>'mineru','blocks'=>[$table([['','Lanjutan (Dokumen)','2','2000']],true)]],
                ['page'=>3,'engine'=>'mineru','blocks'=>[$table([['','Putus (Dokumen)','3','3000']],false)]],
            ];
            foreach($pages as $p){
                $n=$p['page'];
                file_put_contents($dir.'/batch-'.$n.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>[$n],'pages'=>[$p],
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            }
            $snapshot=$job->structuralSnapshot($root,$id);
            $engine=new \App\Services\Pi\Development\UnifiedPdfEvidence;
            $legacy=$engine->catalogue('QA-SEGMENT-CONTEXT',['source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>[1,2,3],
                'pages'=>$pages,'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]]);
            $domain=$engine->domain($legacy);
            self::assertCount(4,$domain['planning']);
            self::assertSame([1,1,2,2],array_column($domain['planning'],'page'));
            $records=[];$tables=[];$candidates=[];
            foreach($job->catalogueSegments($root,$id,$snapshot) as $part){
                array_push($records,...$part['catalogue']['records']);
                array_push($tables,...$part['catalogue']['coverage']['tables']);
                array_push($candidates,...$part['domain']['planning']);
            }
            self::assertSame($legacy['records'],$records);
            self::assertSame($legacy['coverage']['tables'],$tables);
            self::assertSame($domain['planning'],$candidates);
            self::assertSame('pdf#page=1/block=1',$tables[1]['chain']);
            self::assertSame('pdf#page=3/block=1',$tables[2]['chain']);
            $search=$job->searchCatalogueSnapshot($root,$id,$snapshot,'Dokumen',2);
            self::assertSame(3,$search['match_count']);
            self::assertSame(2,$search['returned_count']);
            self::assertFalse($search['complete_document_scope']);
            $digest=hash_init('sha256');$footer=null;
            foreach($job->streamCatalogueSnapshot($root,$id,$snapshot) as $line){
                $row=json_decode($line,true,96,JSON_THROW_ON_ERROR);
                if(($row['schema']??null)==='PI_SEGMENTED_CATALOGUE_STREAM_END_V1'){$footer=$row;continue;}
                hash_update($digest,$line);
            }
            self::assertSame(4,$footer['counts']['planning']);
            self::assertSame(strtoupper(hash_final($digest)),$footer['stream_sha256']);
            putenv('PI_PERSISTENT_CATALOGUE=true');
            for($n=1;$n<=3;$n++)self::assertSame($n,$job->advancePersistentCatalogue($root,$id,static function(int $bytes):void{})['indexed_pages']);
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $url='/api/document-evidence/pdf-jobs/'.$id.'/persistent-domain?domain=planning&limit=3';
            $first=$this->getJson($url)->assertOk()->assertJsonPath('match_count',4)->assertJsonPath('next_offset',3)
                ->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED')->json();
            $this->assertSame(array_slice($domain['planning'],0,3),$first['records']);
            $this->getJson($url.'&offset=3&snapshot_sha256='.$first['snapshot_sha256'])->assertOk()
                ->assertJsonPath('records.0',$domain['planning'][3])->assertJsonPath('next_offset',null);
            $this->getJson($url.'&snapshot_sha256='.str_repeat('0',64))->assertStatus(409);
            $this->getJson('/api/document-evidence/pdf-jobs/'.$id.'/persistent-domain?domain=invalid')->assertUnprocessable();
            $views=['planning'=>['targets_and_pagu','nomenclature'],'fiscal'=>['accounts_and_amendments'],
                'regulatory'=>['nomenclature'],'control'=>['planned_targets','budget_candidates','reported_performance'],
                'evaluation'=>['reported_performance','planned_targets'],
                'superior'=>['targets_and_pagu','accounts_and_amendments','reported_performance','nomenclature']];
            $workspace='/api/document-evidence/workspace?job='.$id.'&limit=3&workspace=';
            foreach($views as $name=>$keys){
                $w=$this->getJson($workspace.$name)->assertOk()
                    ->assertJsonPath('schema','PI_PERSISTENT_WORKSPACE_EVIDENCE_V1')
                    ->assertJsonPath('state','INDEXED_PREFIX_CANDIDATES_NOT_FINAL_ARCHIVE')
                    ->assertJsonPath('completed_pages',3)->assertJsonPath('physical_pages',9)
                    ->assertJsonPath('complete_document_scope',false)->assertJsonPath('numeric_admission',0)
                    ->assertJsonPath('production_admission','DENIED')->json();
                self::assertSame($keys,array_keys($w['pagination']));
                self::assertSame($first['snapshot_sha256'],$w['snapshot_sha256']);
                foreach($keys as $key){
                    $expected=in_array($key,['planned_targets','targets_and_pagu'],true)?array_slice($domain['planning'],0,3):[];
                    self::assertSame($expected,$w['data'][$key]);
                }
            }
            $this->getJson($workspace.'planning&offset=3&snapshot_sha256='.$first['snapshot_sha256'])->assertOk()
                ->assertJsonPath('data.targets_and_pagu.0',$domain['planning'][3])->assertJsonPath('pagination.targets_and_pagu.next_offset',null);
            // Explicit code on the first row versus inherited cross-page context.
            foreach([0=>'ENGINE_ANCHOR_ON_ROW',2=>'CONTEXT_ONLY_ORIGIN_UNVERIFIED'] as $i=>$origin){
                $loc=$domain['planning'][$i]['locator'];
                $review=$this->getJson($workspace.'planning&planning_locator='.rawurlencode($loc))->assertOk()
                    ->assertJsonPath('source_row_review.semantic_verification','NOT_PERFORMED')
                    ->assertJsonPath('source_row_review.numeric_admission',0)->json('source_row_review');
                self::assertCount(2,$review['checks']);
                self::assertSame($i===0?'CURRENT_ENGINE_ANCHOR':'PRIOR_SAME_CHAIN_ANCHOR_CANDIDATE',$review['code_lineage']['state']);
                self::assertSame($domain['planning'][0]['locator'],$review['code_lineage']['reference']['locator']);
                self::assertSame($domain['planning'][0]['evidence_id'],$review['code_lineage']['reference']['evidence_id']);
                self::assertCount(2,$review['header_checks']);
                foreach($review['header_checks'] as $header){
                    self::assertSame($i===0?'MATCH_CURRENT_TABLE_HEADER_CANDIDATE':'MATCH_PRIOR_SAME_CHAIN_HEADER_CANDIDATE',$header['state']);
                    self::assertSame('pdf#page=1/block=1/row=1',$header['year_reference']['locator']);
                    self::assertSame('pdf#page=1/block=1/row=2',$header['role_reference']['locator']);
                    self::assertSame(2027,$header['year_reference']['value']);
                    self::assertSame($header['role'],$header['role_reference']['value']);
                    self::assertSame(['state'=>'CONSISTENT_HEADER_PAIR_CANDIDATE','year'=>2027,'role'=>$header['role']],$header['header_binding']);
                    self::assertSame('NOT_VERIFIED',$header['semantic_relation']);
                }
                $objects=array_column($review['object_checks'],null,'historical_role');
                self::assertSame('OBJECT_COMPONENT_CANDIDATE',$objects['TARGET']['state']);
                self::assertSame('Dokumen',$objects['TARGET']['literal_indicator_unit']);
                self::assertSame('INDICATOR_SUFFIX_MATCH_CANDIDATE',$objects['TARGET']['unit_state']);
                self::assertSame('2.11.11',$objects['TARGET']['hierarchy']['program_prefix']);
                self::assertSame('2.11.11.2.01',$objects['TARGET']['hierarchy']['activity_prefix']);
                self::assertSame('LEXICAL_PREFIX_NOT_VERIFIED_MEMBERSHIP',$objects['TARGET']['hierarchy']['state']);
                self::assertSame($loc,$objects['TARGET']['unit_reference']['locator']);
                self::assertSame($domain['planning'][0]['locator'],$objects['TARGET']['code_reference']['locator']);
                self::assertSame('OBJECT_COMPONENT_REVIEW_REQUIRED',$objects['PAGU']['state']);
                self::assertSame('MONETARY_UNIT_NOT_ESTABLISHED',$objects['PAGU']['unit_state']);
                self::assertNull($objects['PAGU']['unit_reference']);
                self::assertContains('BUDGET_ATTRIBUTION_NOT_VERIFIED',$objects['PAGU']['holds']);
                self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$objects['TARGET']['nomenclature_review']['state']);
                self::assertSame(2027,$objects['TARGET']['nomenclature_review']['target_year']);
                self::assertNull($objects['TARGET']['nomenclature_review']['match']);
                self::assertSame('NOT_ASSESSED',$objects['TARGET']['nomenclature_review']['legal_applicability']);
                self::assertSame('NOT_ESTABLISHED',$objects['TARGET']['cross_document_identity']);
                self::assertSame(0,$objects['TARGET']['numeric_admission']);
                foreach($review['checks'] as $check){
                    self::assertSame($origin,$check['code_origin']);
                    self::assertSame('ENGINE_ANCHOR_ON_ROW',$check['indicator_origin']);
                    self::assertSame('ENGINE_ANCHOR_ON_ROW',$check['value_origin']);
                    self::assertSame('NOT_VERIFIED',$check['budget_attribution']);
                }
            }
            $this->getJson($workspace.'superior&snapshot_sha256='.str_repeat('0',64))->assertStatus(409);
            $this->getJson($workspace.'superior&bundle='.str_repeat('A',64))->assertUnprocessable();

            $this->getJson('/api/document-evidence/pdf-jobs/'.str_repeat('A',64).'/persistent-domain?domain=planning')->assertStatus(409);
            $this->actingAs(User::factory()->create(['tenant_id'=>'QA-OTHER','role'=>'institution_admin']));
            // Existing tenant middleware denies foreign institution before controller.
            $this->getJson($url)->assertForbidden();
            $this->getJson($workspace.'superior')->assertForbidden();
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
            $this->getJson($url)->assertForbidden();
            $this->getJson($workspace.'superior')->assertForbidden();

        }finally{$prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

    public function test_split_target_review_requires_anchored_code_and_stops_at_partial_hierarchy():void
    {
        $method=new \ReflectionMethod(\App\Services\Pi\Development\UnifiedPdfPersistentCatalogue::class,'splitTargetReview');
        $service=new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue;
        $row=static function(int $page,int $number,array $cells,array $anchors):array{
            $locator="pdf#page=$page/block=1/row=$number";
            return ['locator'=>$locator,'evidence_id'=>hash('sha256',$locator),
                'text_sha256'=>hash('sha256',implode("\t",$cells)),
                'metadata'=>['page'=>$page,'row'=>$number,'chain'=>'pdf#page=50/block=1','cells'=>$cells,
                    'cell_anchors'=>array_map(static fn(int $c)=>['r'=>$number-1,'c'=>$c,'text'=>$cells[$c]],$anchors)]];
        };
        $header=array_fill(0,21,'');for($i=1;$i<=5;$i++)$header[$i]='Kode';$header[11]='Target 2026';
        $code=array_fill(0,21,'');foreach(['2','11','03','2.01','0004'] as $i=>$v)$code[$i+1]=$v;
        $target=array_fill(0,21,'');$target[7]='Jumlah kelompok';$target[11]='27 Kelompok';
        $h=$row(50,2,$header,[11]);$c=$row(50,6,$code,[1,2,3,4,5]);$t=$row(51,2,$target,[7,11]);
        $result=$method->invoke($service,[$h,$c,$t],$t['locator']);
        self::assertSame('SPLIT_CODE_TARGET_COMPONENT_REVIEW_REQUIRED',$result['state']);
        self::assertSame('2.11.03.2.01.0004',$result['code']['literal']);
        self::assertSame('27',$result['value']['raw']);self::assertSame('Kelompok',$result['value']['unit']);
        self::assertSame([50,51],$result['header_lineage']['observed_pages']);
        self::assertSame(['pdf#page=50/block=1','pdf#page=51/block=1'],$result['header_lineage']['table_locators']);
        self::assertFalse($result['header_lineage']['header_inherited_as_fact']);
        $gap=$row(52,2,$target,[7,11]);
        self::assertSame('HOLD_HEADER_CHAIN_BOUNDARY',$method->invoke($service,[$h,$c,$gap],$gap['locator'])['state']);
        $bad=$t;$bad['metadata']['table_locator']='pdf#page=51/block=2';
        self::assertSame('HOLD_HEADER_CHAIN_BOUNDARY',$method->invoke($service,[$h,$c,$bad],$bad['locator'])['state']);
        $otherChain=$row(51,1,$target,[7,11]);$otherChain['metadata']['chain']='pdf#page=51/block=1';
        self::assertSame('HOLD_HEADER_CHAIN_BOUNDARY',$method->invoke($service,[$h,$c,$otherChain,$t],$t['locator'])['state']);

        self::assertSame(2026,$result['header']['year']);self::assertSame(0,$result['numeric_admission']);
        $partial=$code;$partial[5]='';$boundary=$row(51,1,$partial,[1,2,3,4]);
        self::assertSame('HOLD_CODE_LINEAGE',$method->invoke($service,[$h,$c,$boundary,$t],$t['locator'])['state']);
        $unanchored=$row(50,6,$code,[1,2,3,4]);
        self::assertSame('HOLD_CODE_LINEAGE',$method->invoke($service,[$h,$unanchored,$t],$t['locator'])['state']);
        $other=$header;$other[11]='Target 2027';$conflict=$row(50,3,$other,[11]);
        self::assertSame('HOLD_HEADER',$method->invoke($service,[$h,$conflict,$c,$t],$t['locator'])['state']);
        $discover=new \ReflectionMethod(\App\Services\Pi\Development\UnifiedPdfPersistentCatalogue::class,'matchSplitTargetRows');
        $initial=['state'=>'HOLD_SPLIT_DISCOVERY_SCOPE','locator'=>null,'rows_examined'=>0,'matches'=>0,'unresolved'=>0,
            'scope'=>'COMPLETE_CONTIGUOUS_SELECTED_INTERVAL_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $find=static fn(array $rows)=>$discover->invoke($service,$rows,'2.11.03.2.01.0004',2026,'Jumlah kelompok','Kelompok',$initial);
        self::assertSame('UNIQUE_SELECTED_INTERVAL_LITERAL_CANDIDATE',$find([$h,$c,$t])['state']);
        $duplicate=$row(51,3,$target,[7,11]);
        $ambiguous=$find([$h,$c,$t,$duplicate]);
        self::assertSame('HOLD_SPLIT_DISCOVERY_AMBIGUOUS',$ambiguous['state']);
        self::assertSame(2,$ambiguous['matches']);self::assertNull($ambiguous['locator']);
        $unresolved=$find([$h,$c,$t,$row(51,3,$target,[7])]);
        self::assertSame('HOLD_SPLIT_DISCOVERY_UNRESOLVED',$unresolved['state']);
        self::assertSame(1,$unresolved['unresolved']);self::assertNull($unresolved['locator']);
        $different=$target;$different[7]='Indikator berbeda';
        self::assertSame('NO_SPLIT_LITERAL_MATCH',$find([$h,$c,$row(51,2,$different,[7,11])])['state']);
        $unsupported=$find([$h,$c,$t,$row(51,3,['unknown layout'],[0])]);
        self::assertSame('HOLD_SPLIT_DISCOVERY_UNRESOLVED',$unsupported['state']);
        self::assertSame(0,$unsupported['numeric_admission']);self::assertSame('DENIED',$unsupported['production_admission']);
    }

    public function test_planning_row_review_distinguishes_repeated_merged_code_from_anchor():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $state=$job->start($root,$source,'QA-MERGED-CODE-ORIGIN',$sha,9,$reserve);
            $id=$state['job_id'];$dir=$root.'/.pdf-job-'.$id;
            $rows=[['Kode','Indikator','2027','2027'],['','','Target','Pagu'],
                ['2.11.11.2.01.0004','Pertama (Dokumen)','1','1000'],['','Kedua (Dokumen)','2','2000']];
            // Competing year in the first-five-row window must be flagged, not admitted.
            $rows[]=['','','2028',''];
            for($i=0;$i<128;$i++)$rows[]=['','Konteks tanpa satuan','',''];
            $rows[]=['','Di luar batas (Dokumen)','3','3000'];
            $cells=[];
            foreach($rows as $r=>$row)foreach($row as $c=>$value){
                if($r===3&&$c===0)continue;
                $cells[]=['r'=>$r,'c'=>$c,'rs'=>$r===2&&$c===0?2:1,'cs'=>1,'text'=>$value];
            }
            file_put_contents($dir.'/batch-1.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>[1],
                'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[['kind'=>'table','bbox'=>[0,0,1,1],
                    'coordinate_space'=>'NORMALIZED_PAGE','continues_prev'=>false,'cells'=>$cells]]]],
                'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            $job->advancePersistentCatalogue($root,$id,$reserve);
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $url='/api/document-evidence/workspace?workspace=planning&job='.$id.'&planning_locator=';
            foreach([3=>'ENGINE_ANCHOR_ON_ROW',4=>'RECONSTRUCTED_CELL_ORIGIN_UNVERIFIED'] as $row=>$origin){
                $response=$this->getJson($url.rawurlencode('pdf#page=1/block=1/row='.$row))->assertOk()
                    ->assertJsonPath('source_row_review.semantic_verification','NOT_PERFORMED')->json('source_row_review');
                self::assertCount(2,$response['checks']);
                self::assertSame($row===3?'CURRENT_ENGINE_ANCHOR':'ENGINE_MERGED_SPAN_ANCHOR_CANDIDATE',$response['code_lineage']['state']);
                self::assertSame('pdf#page=1/block=1/row=3',$response['code_lineage']['reference']['locator']);
                $headers=array_column($response['header_checks'],null,'role');
                self::assertSame('HEADER_CONFLICT_REVIEW_REQUIRED',$headers['TARGET']['state']);
                self::assertSame('pdf#page=1/block=1/row=5',$headers['TARGET']['year_reference']['locator']);
                // Legacy candidate derivation selected the four-digit data value.
                // The read-only review must flag it and expose both sources.
                self::assertSame('HEADER_CONFLICT_REVIEW_REQUIRED',$headers['PAGU']['state']);
                self::assertSame(2000,$headers['PAGU']['year']);
                self::assertSame(2027,$headers['PAGU']['year_reference']['value']);
                self::assertSame('pdf#page=1/block=1/row=1',$headers['PAGU']['year_reference']['locator']);
                self::assertSame(2000,$headers['PAGU']['selected_year_reference']['value']);
                self::assertSame('pdf#page=1/block=1/row=4',$headers['PAGU']['selected_year_reference']['locator']);
                self::assertFalse($headers['PAGU']['selected_year_reference']['header_like']);
                self::assertSame(['state'=>'HEADER_CORRECTION_CANDIDATE','year'=>2027,'role'=>'PAGU'],$headers['PAGU']['header_binding']);
                self::assertSame(['state'=>'HEADER_BINDING_REVIEW_REQUIRED','year'=>null,'role'=>null],$headers['TARGET']['header_binding']);
                $objects=array_column($response['object_checks'],null,'historical_role');
                self::assertContains('HEADER_CORRECTION_REVIEW_REQUIRED',$objects['PAGU']['holds']);
                self::assertSame('ABSTAIN_UNRESOLVED_CODE_OR_HEADER',$objects['PAGU']['nomenclature_review']['state']);
                self::assertSame('ABSTAIN_UNRESOLVED_CODE_OR_HEADER',$objects['TARGET']['nomenclature_review']['state']);
                self::assertContains('HEADER_EVIDENCE_REQUIRED',$objects['TARGET']['holds']);
                self::assertSame('OBJECT_COMPONENT_REVIEW_REQUIRED',$objects['TARGET']['state']);
                self::assertSame('NOT_VERIFIED',$objects['PAGU']['semantic_relation']);
                foreach($response['checks'] as $check){
                    self::assertSame('CODE_LITERAL_ON_ROW',$check['code_state']);
                    self::assertSame($origin,$check['code_origin']);
                    self::assertSame('NOT_VERIFIED',$check['semantic_relation']);
                    self::assertSame('NOT_VERIFIED',$check['budget_attribution']);
                }
            }
            $this->getJson($url.rawurlencode('pdf#page=1/block=1/row=134'))->assertOk()
                ->assertJsonPath('source_row_review.code_lineage.state','PRIOR_CODE_ANCHOR_NOT_ESTABLISHED')
                ->assertJsonPath('source_row_review.code_lineage.reference',null);
        }finally{$prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

    public function test_segmented_catalogue_scales_beyond_legacy_record_and_byte_caps():void
    {
        // Synthetic capacity qualification, not extracted text or semantic accuracy.
        [$root,$source,$sha]=$this->fixture(1000);$job=new UnifiedPdfJob;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');
            $s=$job->start($root,$source,'QA-LARGE-CATALOGUE',$sha,1000,static function(int $bytes):void{});
            $id=$s['job_id'];$dir=$root.'/.pdf-job-'.$id;
            for($start=1;$start<=1000;$start+=8){
                $pages=[];$end=min($start+7,1000);
                foreach(range($start,$end) as $n){
                    $blocks=[];
                    for($i=1;$i<=30;$i++)$blocks[]=['kind'=>'text','text'=>'Capacity fixture '.$n.'/'.$i.' '.str_repeat('x',1000)];
                    $pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>$blocks];
                }
                file_put_contents($dir.'/batch-'.$start.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>1000,'selected_pages'=>range($start,$end),'pages'=>$pages,
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
                unset($pages,$blocks);
            }
            $snapshot=$job->structuralSnapshot($root,$id);
            self::assertSame(1000,$snapshot['completed_pages']);
            self::assertTrue($snapshot['complete_document_scope']);
            self::assertCount(125,$snapshot['segments']);
            self::assertGreaterThan(24*1024*1024,$snapshot['observation_bytes']);
            $search=$job->searchCatalogueSnapshot($root,$id,$snapshot,'capacity fixture',5);
            self::assertSame(30000,$search['fragment_count']);
            self::assertSame(30000,$search['match_count']);
            self::assertSame(5,$search['returned_count']);
            $digest=hash_init('sha256');$count=0;$bytes=0;$footer=null;
            foreach($job->streamCatalogueSnapshot($root,$id,$snapshot) as $line){
                $row=json_decode($line,true,96,JSON_THROW_ON_ERROR);
                if(($row['schema']??null)==='PI_SEGMENTED_CATALOGUE_STREAM_END_V1'){$footer=$row;continue;}
                if(($row['kind']??null)==='FRAGMENT')$count++;
                $bytes+=strlen($line);hash_update($digest,$line);
                unset($row,$line);
            }
            self::assertSame(30000,$count);
            self::assertSame(30000,$footer['counts']['fragments']);
            self::assertSame(1000,$footer['completed_pages']);
            self::assertSame(strtoupper(hash_final($digest)),$footer['stream_sha256']);
            self::assertGreaterThan(24*1024*1024,$bytes);
            fwrite(STDOUT,"\nPI_SEGMENTED_CATALOGUE_CAPACITY=".json_encode(['state'=>'PASS_CONTROLLED_FIXTURE',
                'pages'=>1000,'fragments'=>$count,'segments'=>125,'observation_bytes'=>$snapshot['observation_bytes'],
                'stream_bytes_before_footer'=>$bytes,'php_memory_limit'=>ini_get('memory_limit'),
                'php_peak_allocated_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n");
        }finally{$prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);}
    }

    public function test_segmented_publication_candidate_beyond_legacy_limits_replays_without_monolithic_archive():void
    {
        // Controlled observations: 100 physical pages, 30,000 fragments,
        // more than 24 MiB. Capacity qualification, not actual extraction.
        [$root,$source,$sha]=$this->fixture(100);$job=new UnifiedPdfJob;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $id=$job->start($root,$source,'QA-SEGMENTED-PUBLICATION',$sha,100,$reserve)['job_id'];
            $dir=$root.'/.pdf-job-'.$id;
            $write=static function(int $start)use($dir,$sha):void{
                $pages=[];$nums=range($start,min($start+7,100));
                foreach($nums as $n){
                    $blocks=[];
                    for($i=1;$i<=300;$i++)$blocks[]=['kind'=>'text','text'=>'Publication fixture '.$n.'/'.$i.' '.str_repeat('abcde ',170)];
                    $pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>$blocks];
                }
                file_put_contents($dir.'/batch-'.$start.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>100,'selected_pages'=>$nums,'pages'=>$pages,
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            };
            $write(1);
            try{$job->publishSegmentedCandidate($root,$id,$reserve);self::fail('Incomplete publication accepted');}
            catch(RuntimeException $e){self::assertSame('PI_SEGMENTED_PUBLICATION_INCOMPLETE',$e->getMessage());}
            for($start=9;$start<=100;$start+=8)$write($start);
            for($n=1;$n<=13;$n++)self::assertSame(1,$job->advancePersistentCatalogue($root,$id,$reserve)['new_segments']);
            try{$job->publishSegmentedCandidate($root,$id,static function(int $n):void{throw new RuntimeException('TEST_PUBLICATION_QUOTA');});self::fail('Quota refusal ignored');}
            catch(RuntimeException $e){self::assertSame('TEST_PUBLICATION_QUOTA',$e->getMessage());}
            self::assertFileDoesNotExist($dir.'/segmented-publication-v1.json');
            $r=$job->publishSegmentedCandidate($root,$id,$reserve);
            self::assertSame('COMPLETE_SCOPE_CANDIDATE_NOT_FINAL_ARCHIVE',$r['state']);
            self::assertSame(30000,$r['catalogue_receipt']['counts']['fragments']);
            self::assertGreaterThan(24*1024*1024,$r['catalogue_receipt']['stream_bytes']);
            self::assertCount(13,$r['index_pins']);
            self::assertSame(0,$r['numeric_admission']);
            self::assertFileDoesNotExist($dir.'/complete.json');
            $replay=(new UnifiedPdfJob)->inspectSegmentedCandidate($root,$id,true);
            self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$replay['replay_state']);
            self::assertSame($r['publication_sha256'],$replay['publication_sha256']);
            self::assertSame($replay,$job->publishSegmentedCandidate($root,$id,$reserve));
            fwrite(STDOUT,"\nPI_LARGE_SEGMENTED_PUBLICATION=".json_encode(['state'=>'PASS_CONTROLLED_CANDIDATE',
                'pages'=>100,'segments'=>13,'fragments'=>30000,'stream_bytes'=>$r['catalogue_receipt']['stream_bytes'],
                'manifest_bytes'=>filesize($dir.'/segmented-publication-v1.json'),
                'peak_php_allocated_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n");
            // Exercise real worker finalization with the existing oversized
            // fixture; no monolithic archive is permitted on this path.
            $finalFlag=getenv('PI_SEGMENTED_FINAL_ARCHIVE');
            try{
                putenv('PI_SEGMENTED_FINAL_ARCHIVE=true');
                $worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
                $worker->request($root,$id,'RUN');
                self::assertTrue($worker->tick($root,1024*1024*1024,80));
                $state=$worker->status($root,$id);
                self::assertSame('COMPLETE',$state['worker']['state']);
                self::assertSame('INDEPENDENT_SEGMENTED_V1',$state['archive_kind']);
                $archive=$state['bundle_id'];
                self::assertFileDoesNotExist($dir.'/finalize.json');
                self::assertSame([],$this->archiveIds($root));
                $receipt=$job->completedReceipt($root,$id);
                self::assertSame(30000,$receipt['fragment_count']);
                self::assertSame($r['catalogue_receipt'],$receipt['catalogue_receipt']);
                $backup=dirname($root).'/large-segmented-test-backup';$restore=dirname($root).'/large-segmented-test-restore';
                self::assertTrue(mkdir($backup,0700));self::assertTrue(mkdir($restore,0700));
                $reader=new DocumentEvidenceReplay;
                self::assertTrue(rename($dir,$root.'/.retained-large-test-job'));
                try{
                    $copy=$reader->withArchiveCapacity($backup,1024*1024*1024,80,0,fn($reserve)=>$job->copyIndependentArchive($root,$backup,$archive,$reserve));
                    self::assertSame($archive,$copy['archive_id']);
                    $restored=$reader->withArchiveCapacity($restore,1024*1024*1024,80,0,fn($reserve)=>$job->copyIndependentArchive($backup,$restore,$archive,$reserve));
                    self::assertSame($archive,$restored['archive_id']);
                    self::assertSame(30000,$job->searchIndependentArchive($restore,$archive,'Publication fixture',1)['match_count']);
                    $digest=hash_init('sha256');$bytes=0;
                    foreach($job->streamIndependentArchive($restore,$archive) as $line){hash_update($digest,$line);$bytes+=strlen($line);}
                    self::assertSame($r['catalogue_receipt']['export_sha256'],strtoupper(hash_final($digest)));
                    self::assertSame($r['catalogue_receipt']['stream_bytes'],$bytes);
                    fwrite(STDOUT,"\nPI_LARGE_INDEPENDENT_ARCHIVE=".json_encode(['state'=>'PASS_CONTROLLED_WORKER_RESTORE',
                        'archive_id'=>$archive,'fragments'=>30000,'backing_files'=>count($restored['files']),
                        'backing_bytes'=>array_sum(array_column($restored['files'],'bytes')),'stream_bytes'=>$bytes,
                        'peak_php_allocated_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n");
                }finally{self::assertTrue(rename($root.'/.retained-large-test-job',$dir));}
                putenv('PI_SEGMENTED_FINAL_ARCHIVE=false');
                self::assertSame($archive,$job->advance($root,$id,$reserve)['bundle_id']);
            }finally{$finalFlag===false?putenv('PI_SEGMENTED_FINAL_ARCHIVE'):putenv('PI_SEGMENTED_FINAL_ARCHIVE='.$finalFlag);}
            file_put_contents($dir.'/catalogue-v1-97/index.sqlite',' ',FILE_APPEND);
            $this->expectExceptionMessage('PI_PERSISTENT_CATALOGUE_HOLD');
            $job->inspectSegmentedCandidate($root,$id,true);
        }finally{
            $prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);
            $flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);
        }
    }



    public function test_sparse_selected_archive_keeps_physical_locators_and_never_claims_full_coverage():void
    {
        [$root,$source,$sha]=$this->fixture(9);$jobs=new UnifiedPdfJob;$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_PERSISTENT_CATALOGUE=true');$reserve=static function(int $n):void{};
            $full=$jobs->start($root,$source,'QA-SPARSE',$sha,9,$reserve)['job_id'];
            $s=$jobs->start($root,$source,'QA-SPARSE',$sha,9,$reserve,true,[8,2]);$id=$s['job_id'];
            self::assertNotSame($full,$id);self::assertSame([2,8],$s['selected_pages']);
            self::assertSame($id,$jobs->start($root,$source,'QA-SPARSE',$sha,9,$reserve,true,[2,8])['job_id']);
            $obs=static fn(int $page)=>['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>9,
                'selected_pages'=>[$page],'pages'=>[['page'=>$page,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>'Sparse proof '.$page]]]],
                'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]];
            try{$jobs->advance($root,$id,$reserve,$obs(3));self::fail('Unselected page accepted');}catch(RuntimeException $e){self::assertSame('PI_PDF_JOB_BATCH_SCOPE',$e->getMessage());}
            $s=$jobs->advance($root,$id,$reserve,$obs(2));self::assertSame(1,$s['completed_pages']);self::assertFalse($s['complete_selected_scope']);
            self::assertSame(1,$jobs->advancePersistentCatalogue($root,$id,$reserve)['indexed_pages']);
            try{$jobs->publishSegmentedCandidate($root,$id,$reserve);self::fail('Incomplete selected scope accepted');}catch(RuntimeException $e){self::assertSame('PI_SEGMENTED_PUBLICATION_INCOMPLETE',$e->getMessage());}
            $s=$jobs->advance($root,$id,$reserve,$obs(8));self::assertSame(2,$s['completed_pages']);self::assertTrue($s['complete_selected_scope']);
            self::assertFalse($s['complete_document_scope']);self::assertSame(2,$jobs->advancePersistentCatalogue($root,$id,$reserve)['indexed_pages']);
            $worker=new \App\Services\Pi\Development\UnifiedPdfWorker;$worker->request($root,$id,'RUN');
            self::assertTrue($worker->tick($root,1024*1024*1024,80));
            $r=$jobs->completedReceipt($root,$id);$archive=$r['bundle_id'];
            self::assertSame([2,8],$r['selected_pages']);self::assertSame(2,$r['completed_pages']);self::assertFalse($r['complete_document_scope']);
            self::assertTrue($r['complete_selected_scope']);self::assertSame(9,$r['physical_pages']);
            self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$jobs->inspectIndependentArchive($root,$archive,true)['replay_state']);
            $results=$jobs->searchIndependentArchive($root,$archive,'Sparse proof',10);
            self::assertSame(['pdf#page=2/block=1','pdf#page=8/block=1'],array_column($results['records'],'locator'));
            self::assertFalse($results['complete_document_scope']);self::assertSame([2,8],$results['observed_pages']);
            self::assertSame($r,$jobs->advance($root,$id,$reserve));
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $this->getJson('/api/document-evidence/'.$archive)->assertOk()->assertJsonPath('complete_document_scope',false);
            $this->getJson('/api/document-evidence/workspace?archive='.$archive.'&workspace=superior')->assertOk()
                ->assertJsonPath('complete_document_scope',false)->assertJsonPath('complete_selected_scope',true)->assertJsonPath('observed_pages',[2,8]);
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

    public function test_contiguous_range_preserves_pinned_overlap_without_changing_sparse_identity():void
    {
        [$root,$source,$sha]=$this->fixture(12);$jobs=new UnifiedPdfJob;
        $flag=getenv('PI_PERSISTENT_CATALOGUE');putenv('PI_PERSISTENT_CATALOGUE=true');
        $reserve=static function(int $bytes):void{};
        try{
            $sparse=$jobs->start($root,$source,'QA-SAME-SCOPE',$sha,12,$reserve,true,[2,3]);
            $range=$jobs->start($root,$source,'QA-SAME-SCOPE',$sha,12,$reserve,true,[2,3],true);
            self::assertNotSame($range['job_id'],$sparse['job_id']);
            self::assertArrayNotHasKey('selected_scope_mode',$sparse);
            foreach([[2,4],range(1,17),[2]] as $invalid){
                try{$jobs->start($root,$source,'QA-BAD-RANGE',$sha,12,$reserve,true,$invalid,true);self::fail('Invalid range accepted');}
                catch(RuntimeException $e){self::assertSame('PI_PDF_SELECTED_SCOPE',$e->getMessage());}
            }
            $make=function(array $pages,bool $drift=false)use($sha):array{
                $result=[];
                foreach($pages as $page){
                    $rows=$page===2?[['Kode','Indikator','2027','2027'],['','','Target','Pagu'],
                        ['2.11.11.2.01.0004','Pekerjaan (Dokumen)','4','1000']]
                        :[['2.11.11.2.01.0004','Pekerjaan (Dokumen)',$page===9&&$drift?'9':'4','1000']];
                    $cells=[];foreach($rows as $r=>$row)foreach($row as $c=>$text)$cells[]=['r'=>$r,'c'=>$c,'rs'=>1,'cs'=>1,'text'=>$text];
                    $result[]=['page'=>$page,'engine'=>'mineru','blocks'=>[['kind'=>'table','bbox'=>[0,0,1,1],
                        'coordinate_space'=>'NORMALIZED_PAGE','continues_prev'=>$page!==$pages[0]||$page===10,'cells'=>$cells]]];
                }
                return ['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>12,
                    'selected_pages'=>$pages,'pages'=>$result,'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]];
            };
            foreach([false,true] as $drift){
                $s=$jobs->start($root,$source,$drift?'QA-DRIFT-RANGE':'QA-CONTIGUOUS-RANGE',$sha,12,$reserve,true,range(2,10),true);
                $id=$s['job_id'];
                self::assertSame('CONTIGUOUS_RANGE_V1',$s['selected_scope_mode']);
                try{$jobs->advance($root,$id,$reserve,$make(range(1,8)));self::fail('Outside range accepted');}
                catch(RuntimeException $e){self::assertSame('PI_PDF_JOB_BATCH_SCOPE',$e->getMessage());}
                $s=$jobs->advance($root,$id,$reserve,$make(range(2,9)));
                self::assertSame(8,$s['completed_pages']);self::assertSame(range(2,9),$s['observed_pages']);
                self::assertSame(8,$jobs->advancePersistentCatalogue($root,$id,$reserve)['indexed_pages']);
                $s=$jobs->advance($root,$id,$reserve,$make([9,10],$drift));
                self::assertSame(9,$s['completed_pages']);self::assertTrue($s['complete_selected_scope']);
                self::assertFalse($s['complete_document_scope']);
                self::assertSame(9,$jobs->advancePersistentCatalogue($root,$id,$reserve)['indexed_pages']);
                $snapshot=$jobs->structuralSnapshot($root,$id);
                self::assertSame([[2,9],[10,10]],array_map(static fn($x)=>[$x['start'],$x['end']],$snapshot['segments']));
                $parts=iterator_to_array($jobs->catalogueSegments($root,$id,$snapshot));
                self::assertSame(!$drift,$parts[1]['catalogue']['coverage']['tables'][0]['continues_prev']);
                if($drift)self::assertSame([],$parts[1]['domain']['planning']);
                else{
                    self::assertCount(2,$parts[1]['domain']['planning']);
                    $index=new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue;
                    $focus=$index->domainCandidates($root,$id,$snapshot,'planning',0,50,['locator'=>'pdf#page=10/block=1/row=1']);
                    self::assertSame('pdf#page=2/block=1/row=1',$focus['source_row_review']['header_checks'][0]['year_reference']['locator']);
                    self::assertSame('MATCH_PRIOR_SAME_CHAIN_HEADER_CANDIDATE',$focus['source_row_review']['header_checks'][0]['state']);
                }
                $archive=$jobs->advance($root,$id,$reserve);
                self::assertSame('CONTIGUOUS_RANGE_V1',$archive['selected_scope_mode']);
                self::assertSame(range(2,10),$archive['observed_pages']);
                self::assertFalse($archive['complete_document_scope']);
                self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$jobs->independentReceipt($root,$archive['bundle_id'],true)['replay_state']);
            }
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

    public function test_independent_segmented_archive_reopens_and_restores_without_live_job():void
    {
        [$root,$source,$sha]=$this->fixture(1);$job=new UnifiedPdfJob;$reader=new DocumentEvidenceReplay;
        $flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $id=$job->start($root,$source,'QA-INDEPENDENT-ARCHIVE',$sha,1,$reserve)['job_id'];
            $dir=$root.'/.pdf-job-'.$id;
            file_put_contents($dir.'/batch-1.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                'source_sha256'=>$sha,'physical_pages'=>1,'selected_pages'=>[1],
                'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>'Independent archive proof']]]],
                'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            $job->advancePersistentCatalogue($root,$id,$reserve);
            $publication=$job->publishSegmentedCandidate($root,$id,$reserve);
            try{$job->publishIndependentArchive($root,$id,static function(int $bytes):void{throw new RuntimeException('TEST_INDEPENDENT_QUOTA');});self::fail('Quota refusal ignored');}
            catch(RuntimeException $e){self::assertSame('TEST_INDEPENDENT_QUOTA',$e->getMessage());}
            self::assertSame([],glob($root.'/.segmented-archive-*'));
            self::assertSame([],glob($root.'/.segmented-stage-*'));
            $r=$reader->withArchiveCapacity($root,100*1024*1024,80,0,fn($reserve)=>$job->publishIndependentArchive($root,$id,$reserve));
            $archive=$r['archive_id'];
            self::assertSame($publication['catalogue_receipt'],$r['catalogue_receipt']);
            self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$r['replay_state']);
            self::assertSame($archive,$job->publishIndependentArchive($root,$id,$reserve)['archive_id']);
            self::assertFileDoesNotExist($dir.'/complete.json');
            self::assertTrue(rename($dir,$root.'/.retained-test-job'));
            $reopened=$job->inspectIndependentArchive($root,$archive,true);
            self::assertSame($r['catalogue_receipt'],$reopened['catalogue_receipt']);
            $backup=dirname($root).'/independent-test-backup';
            $restore=dirname($root).'/independent-test-restore';
            self::assertTrue(mkdir($backup,0700));self::assertTrue(mkdir($restore,0700));
            $b=$reader->withArchiveCapacity($backup,100*1024*1024,80,0,fn($reserve)=>$job->copyIndependentArchive($root,$backup,$archive,$reserve));
            self::assertSame($archive,$b['archive_id']);
            $copy=$reader->withArchiveCapacity($restore,100*1024*1024,80,0,fn($reserve)=>$job->copyIndependentArchive($backup,$restore,$archive,$reserve));
            self::assertSame($archive,$copy['archive_id']);
            self::assertSame($reopened,$job->inspectIndependentArchive($restore,$archive,true));
            $search=$job->searchIndependentArchive($restore,$archive,'Independent archive proof',1);
            self::assertSame(1,$search['match_count']);
            self::assertSame('VERIFIED_PERSISTENT_SEGMENTS',$search['index_basis']);
            $hash=hash_init('sha256');
            foreach($job->streamIndependentArchive($restore,$archive) as $line)hash_update($hash,$line);
            self::assertSame($publication['catalogue_receipt']['export_sha256'],strtoupper(hash_final($hash)));
            $extra=$restore.'/.segmented-archive-'.$archive.'/.pdf-job-'.$id.'/catalogue-v1-1/index.sqlite-wal';
            file_put_contents($extra,'unexpected');
            try{$job->searchIndependentArchive($restore,$archive,'proof');self::fail('Unexpected sidecar accepted');}
            catch(RuntimeException $e){self::assertSame('PI_SEGMENTED_ARCHIVE_PIN_HOLD',$e->getMessage());}
            unlink($extra);
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $inventory=$this->getJson('/api/document-evidence/pdf-jobs')->assertOk()->json();
            self::assertSame([],$inventory['jobs']);
            self::assertSame($archive,$inventory['independent_archives'][0]['archive_id']);
            $url='/api/document-evidence/'.$archive;
            $this->getJson($url)->assertOk()->assertJsonPath('schema','PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1')
                ->assertJsonPath('bundle_id',$archive)->assertJsonPath('numeric_admission',0);
            $this->getJson($url.'?references=1')->assertStatus(409);
            $this->get($url.'/original')->assertOk();
            $this->getJson($url.'/search?query=proof')->assertOk()->assertJsonPath('match_count',1);
            $this->get($url.'/result')->assertOk()->assertHeader('Content-Type','application/x-ndjson');
            foreach(['planning','fiscal','regulatory','control','evaluation','superior'] as $view)
                $this->getJson('/api/document-evidence/workspace?archive='.$archive.'&workspace='.$view)->assertOk()
                    ->assertJsonPath('archive_id',$archive)->assertJsonPath('state','INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES');
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
            $this->getJson($url.'/search?query=proof')->assertForbidden();
            $this->getJson('/api/document-evidence/workspace?archive='.$archive.'&workspace=superior')->assertForbidden();
            $this->actingAs(User::factory()->create(['tenant_id'=>'QA-OTHER','role'=>'institution_admin']));
            $this->getJson($url)->assertForbidden();
            $backing=$restore.'/.segmented-archive-'.$archive.'/.pdf-job-'.$id.'/batch-1.json';
            file_put_contents($backing,' ',FILE_APPEND);
            try{$job->inspectIndependentArchive($restore,$archive,true);self::fail('Changed checkpoint accepted');}
            catch(RuntimeException $e){self::assertStringStartsWith('PI_',$e->getMessage());}
            self::assertSame($reopened,$job->inspectIndependentArchive($root,$archive,true));
            self::assertSame($reopened,$job->inspectIndependentArchive($backup,$archive,true));
        }finally{
            $flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);
        }
    }

    public function test_archived_subtotal_review_is_explicit_pinned_read_only_and_tenant_scoped():void
    {
        [$root,$source,$sha]=$this->fixture(1);$jobs=new UnifiedPdfJob;
        $flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_PERSISTENT_CATALOGUE=true');$reserve=static function(int $bytes):void{};
            $id=$jobs->start($root,$source,'QA-SUBTOTAL',$sha,1,$reserve)['job_id'];
            $cells=[];
            foreach([['Barang A','1.234,56'],['Barang B','10,44'],['Jumlah','1.245,00']] as $i=>$row)
                foreach($row as $j=>$text)$cells[]=['r'=>$i,'c'=>$j,'rs'=>1,'cs'=>1,'text'=>$text];
            file_put_contents($root.'/.pdf-job-'.$id.'/batch-1.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                'source_sha256'=>$sha,'physical_pages'=>1,'selected_pages'=>[1],
                'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[['kind'=>'table','bbox'=>[0,0,1,1],
                    'coordinate_space'=>'NORMALIZED_PAGE','continues_prev'=>false,'cells'=>$cells]]]],
                'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            $jobs->advancePersistentCatalogue($root,$id,$reserve);$jobs->publishSegmentedCandidate($root,$id,$reserve);
            $archive=$jobs->publishIndependentArchive($root,$id,$reserve)['archive_id'];
            $before=$jobs->independentReceipt($root,$archive,true);
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $workspace=$this->getJson('/api/document-evidence/workspace?archive='.$archive.'&workspace=fiscal')->assertOk()->json();
            $query=['snapshot_sha256'=>$workspace['snapshot_sha256'],'table'=>'pdf#page=1/block=1','first'=>1,'last'=>2,'column'=>2];
            $url='/api/document-evidence/'.$archive.'/subtotal-review?';
            $this->getJson($url.http_build_query($query))->assertOk()->assertJsonPath('schema','PI_ARCHIVED_SUBTOTAL_REVIEW_V1')
                ->assertJsonPath('state','SELECTED_SUBTOTAL_ARITHMETIC_MATCH_REVIEW_REQUIRED')
                ->assertJsonPath('computed_minor_units_decimal_string','124500')->assertJsonPath('difference_minor_units_decimal_string','0')
                ->assertJsonPath('hierarchy_complete','NOT_ESTABLISHED')->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED');
            $this->getJson($url.http_build_query(array_replace($query,['snapshot_sha256'=>str_repeat('0',64)])))->assertStatus(409);
            $this->getJson($url.http_build_query(array_replace($query,['table'=>'pdf#page=2/block=1'])))->assertStatus(409);
            $this->getJson($url.http_build_query(array_replace($query,['last'=>201])))->assertUnprocessable();
            self::assertSame($before,$jobs->independentReceipt($root,$archive,true));
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
            $this->getJson($url.http_build_query($query))->assertForbidden();
            $this->actingAs(User::factory()->create(['tenant_id'=>'QA-OTHER','role'=>'institution_admin']));
            $this->getJson($url.http_build_query($query))->assertForbidden();
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

    public function test_two_independent_archives_compare_only_unique_pinned_target_literals():void
    {
        [$root,$source,$sha]=$this->fixture(1);$jobs=new UnifiedPdfJob;
        $flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $make=function(string $name,string $file,string $hash,string $raw,bool $duplicate=false)use($jobs,$root,$reserve):string{
                $id=$jobs->start($root,$file,$name,$hash,1,$reserve)['job_id'];
                $rows=[['Kode','Indikator','2027','2027'],['','','Target','Pagu'],
                    ['2.11.11.2.01.0004','Pekerjaan (Dokumen)',$raw,'1000']];
                if($duplicate)$rows[]=['2.11.11.2.01.0004','Pekerjaan (Dokumen)',$raw,'1000'];
                $cells=[];foreach($rows as $r=>$row)foreach($row as $c=>$text)$cells[]=['r'=>$r,'c'=>$c,'rs'=>1,'cs'=>1,'text'=>$text];
                file_put_contents($root.'/.pdf-job-'.$id.'/batch-1.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$hash,'physical_pages'=>1,'selected_pages'=>[1],
                    'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[['kind'=>'table','bbox'=>[0,0,1,1],
                    'coordinate_space'=>'NORMALIZED_PAGE','continues_prev'=>false,'cells'=>$cells],
                    ['kind'=>'text','text'=>str_contains($name,'LEFT')?"RENSTRA 2025-2029\nDINAS LINGKUNGAN HIDUP":"RANCANGAN AWAL RENJA 2027\nDINAS LINGKUNGAN HIDUP\nYogyakarta, .... 2027\nNomor ... Tahun 2027\nPenyusunan ini berpedoman pada Renstra Dinas Lingkungan Hidup Kota Yogyakarta Tahun 2025-2029 dan berpedoman pada RKPD Kota Yogyakarta Tahun 2027."]]]],
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
                $jobs->advancePersistentCatalogue($root,$id,$reserve);
                $jobs->publishSegmentedCandidate($root,$id,$reserve);
                return $jobs->publishIndependentArchive($root,$id,$reserve)['archive_id'];
            };
            $left=$make('QA-LEFT',$source,$sha,'4');
            $file=dirname($source).'/other.pdf';file_put_contents($file,file_get_contents($source)."\n% QA different original\n");
            $hash=strtoupper(hash_file('sha256',$file));
            $right=$make('QA-RIGHT',$file,$hash,'5');
            $same=$make('QA-SAME-BYTES',$source,$sha,'4');
            $duplicate=$make('QA-AMBIGUOUS',$file,$hash,'5',true);
            $equal=$make('QA-EQUAL-LITERAL',$file,$hash,'4');
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $url='/api/document-evidence/workspace?archive='.$left.'&workspace=planning&planning_locator='.rawurlencode('pdf#page=1/block=1/row=3');
            $pin=$this->getJson($url)->assertOk()->json('snapshot_sha256');
            $query=$url.'&snapshot_sha256='.$pin.'&compare_column=3&compare_archive=';
            $r=$this->getJson($query.$right)->assertOk()
                ->assertJsonPath('archive_comparison.state','DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED')
                ->assertJsonPath('archive_comparison.source.raw','4')->assertJsonPath('archive_comparison.comparison.raw','5')
                ->assertJsonPath('archive_comparison.source.source_sha256',$sha)->assertJsonPath('archive_comparison.comparison.source_sha256',$hash)
                ->assertJsonPath('archive_comparison.identity','NOT_ESTABLISHED')->assertJsonPath('archive_comparison.numeric_comparison','BLOCKED')
                ->assertJsonPath('archive_comparison.numeric_admission',0)->assertJsonPath('archive_comparison.production_admission','DENIED')->json();
            self::assertSame('pdf#page=1/block=1/row=3',$r['archive_comparison']['comparison']['value_reference']['locator']);
            $hint=$r['archive_comparison']['identity_review']['organization_hint_review'];
            self::assertSame('EXACT_NORMALIZED_LITERAL_HINT',$hint['state']);
            self::assertSame('NOT_ESTABLISHED',$hint['identity']);
            self::assertFalse($hint['crosswalk_verified']);
            self::assertSame('DINAS LINGKUNGAN HIDUP',$hint['references']['source']['label']);
            self::assertSame('pdf#page=1/block=2',$hint['references']['comparison']['reference']['locator']);
            $cover=$r['archive_comparison']['cover_review'];
            self::assertSame('SAME_LITERAL_LABEL_REVIEW_REQUIRED',$cover['organization_label_relation']);
            self::assertSame('RENSTRA',$cover['source']['document_type']['candidates'][0]['label']);
            self::assertSame('RENJA',$cover['comparison']['document_type']['candidates'][0]['label']);
            self::assertSame('RANCANGAN AWAL',$cover['comparison']['stage_label']['candidates'][0]['label']);
            self::assertSame('pdf#page=1/block=2',$cover['source']['document_type']['candidates'][0]['reference']['locator']);
            self::assertSame('NOT_ASSESSED',$cover['comparison']['legal_adoption']);
            self::assertSame('NOT_ESTABLISHED',$cover['source']['identity']);
            self::assertSame([1],$cover['source']['observed_cover_pages']);
            self::assertFalse($cover['source']['truncated']);
            self::assertSame('NO_LITERAL_HINT',$cover['source']['stage_label']['state']);
            self::assertSame([],$cover['source']['stage_label']['candidates']);
            self::assertSame('UNIQUE_LITERAL_HINT',$cover['source']['title_period_hint']['state']);
            self::assertSame('2025:2029',$cover['source']['title_period_hint']['candidates'][0]['label']);
            self::assertSame('2027:2027',$cover['comparison']['title_period_hint']['candidates'][0]['label']);
            self::assertSame('NO_LITERAL_HINT',$cover['source']['version_warning_review']['state']);
            $warnings=$cover['comparison']['version_warning_review'];
            self::assertSame('MULTIPLE_LITERAL_HINTS',$warnings['state']);
            self::assertSame(['UNFILLED_PREFACE_DATE','UNFILLED_REGULATION_NUMBER'],array_column($warnings['candidates'],'label'));
            self::assertSame('pdf#page=1/block=2',$warnings['candidates'][0]['reference']['locator']);
            self::assertSame('NOT_ASSESSED',$cover['comparison']['legal_adoption']);
            $narrative=$r['archive_comparison']['narrative_review'];
            self::assertSame('NO_SELECTED_LITERAL_RELATION',$narrative['source']['state']);
            self::assertSame('LITERAL_RELATION_REVIEW_REQUIRED',$narrative['comparison']['state']);
            self::assertSame(['RENSTRA_REFERENCE','RKPD_REFERENCE'],array_column($narrative['comparison']['references'],'kind'));
            self::assertSame('pdf#page=1/block=2',$narrative['comparison']['references'][0]['locator']);
            self::assertSame('NOT_VERIFIED',$narrative['artifact_relation']);
            self::assertSame('NOT_ASSESSED',$narrative['comparison']['legal_adoption']);
            self::assertSame(0,$narrative['numeric_admission']);
            $period=$r['archive_comparison']['identity_review']['title_period_review'];
            self::assertSame('TARGET_YEAR_WITHIN_LITERAL_TITLE_PERIOD',$period['source']['state']);
            self::assertSame('TARGET_YEAR_WITHIN_LITERAL_TITLE_PERIOD',$period['comparison']['state']);
            self::assertSame(2027,$period['source']['target_year']);
            self::assertSame(2027,$period['comparison']['target_year']);
            self::assertSame($cover['source']['title_period_hint']['candidates'][0],$period['source']['reference']);
            self::assertSame('NOT_ASSESSED',$period['legal_applicability']);
            self::assertFalse($period['version_verified']);
            self::assertSame($cover['source']['document_type']['candidates'][0]['reference'],$cover['source']['title_period_hint']['candidates'][0]['reference']);
            self::assertSame('NOT_ASSESSED',$cover['source']['legal_adoption']);

            $this->getJson($query.$same)->assertOk()->assertJsonPath('archive_comparison.state','ABSTAIN_SAME_ORIGINAL_SOURCE');
            $this->getJson($query.$duplicate)->assertOk()->assertJsonPath('archive_comparison.state','ABSTAIN_AMBIGUOUS_TARGET_CANDIDATES');
            $this->getJson($query.$equal)->assertOk()->assertJsonPath('archive_comparison.state','SAME_LITERAL_TARGET_REVIEW_REQUIRED')
                ->assertJsonPath('archive_comparison.contradiction_asserted',false);
            $this->getJson($query.$right.'&limit=1')->assertOk()->assertJsonPath('archive_comparison.state','ABSTAIN_SOURCE_COMPONENTS_HELD');
            $this->getJson($query.$left)->assertUnprocessable();
            $this->getJson($query.str_repeat('A',64))->assertStatus(409);
            $this->getJson($url.'&compare_column=4&compare_archive='.$right)->assertOk()->assertJsonPath('archive_comparison.state','ABSTAIN_SOURCE_COMPONENTS_HELD');
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
            $this->getJson($query.$right)->assertForbidden();
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

    public function test_persistent_catalogue_indexes_only_new_segments_and_rejects_drift():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=true');putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $state=$job->start($root,$source,'QA-PERSISTENT-INDEX',$sha,9,$reserve);
            $id=$state['job_id'];$dir=$root.'/.pdf-job-'.$id;
            $write=static function(int $n,string $text)use($dir,$sha):void{
                file_put_contents($dir.'/batch-'.$n.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>[$n],
                    'pages'=>[['page'=>$n,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>$text]]]],
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            };
            $write(1,'Dinas Lingkungan Hidup PU 2.11.11.2.01.0004 Café');
            try{
                $job->advancePersistentCatalogue($root,$id,static function(int $n):void{throw new RuntimeException('TEST_CAPACITY_HOLD');});
                self::fail('Expected capacity refusal');
            }catch(RuntimeException $e){self::assertSame('TEST_CAPACITY_HOLD',$e->getMessage());}
            self::assertFalse(is_dir($dir.'/catalogue-v1-1'));
            self::assertSame(1,$job->advancePersistentCatalogue($root,$id,$reserve)['new_segments']);
            $original=hash_file('sha256',$dir.'/catalogue-v1-1/index.sqlite');
            $manifest=hash_file('sha256',$dir.'/catalogue-v1-1/manifest.json');
            self::assertSame(0,$job->advancePersistentCatalogue($root,$id,$reserve)['new_segments']);
            $write(2,'LINGKUNGAN Hidup DA 2.11.11.2.01.0004 CAFÉ');
            $snapshot=$job->structuralSnapshot($root,$id);
            self::assertArrayNotHasKey('index_basis',$job->searchCatalogueSnapshot($root,$id,$snapshot,'hidup',5));
            self::assertSame(2,$job->advancePersistentCatalogue($root,$id,$reserve)['indexed_pages']);
            self::assertSame($original,hash_file('sha256',$dir.'/catalogue-v1-1/index.sqlite'));
            self::assertSame($manifest,hash_file('sha256',$dir.'/catalogue-v1-1/manifest.json'));
            foreach(['lingkungan hidup','PU','DA','2.11.11.2.01.0004','CAFÉ','ngku','absent'] as $term){
                putenv('PI_PERSISTENT_CATALOGUE=false');
                $legacy=$job->searchCatalogueSnapshot($root,$id,$snapshot,$term,5);
                putenv('PI_PERSISTENT_CATALOGUE=true');
                $indexed=(new UnifiedPdfJob)->searchCatalogueSnapshot($root,$id,$snapshot,$term,5);
                self::assertSame('VERIFIED_PERSISTENT_SEGMENTS',$indexed['index_basis']);
                self::assertSame($legacy['records'],$indexed['records']);
                self::assertSame($legacy['match_count'],$indexed['match_count']);
            }
            $cache=new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue;
            self::assertTrue($cache->canExport($root,$id,$snapshot));
            putenv('PI_PERSISTENT_CATALOGUE=false');
            $legacy=iterator_to_array($job->streamCatalogueSnapshot($root,$id,$snapshot),false);
            putenv('PI_PERSISTENT_CATALOGUE=true');
            self::assertSame($legacy,iterator_to_array($job->streamCatalogueSnapshot($root,$id,$snapshot),false));
            $probe=new \PDO('sqlite::memory:');
            try{$probe->exec("CREATE VIRTUAL TABLE probe USING fts5(text,tokenize='trigram case_sensitive 1')");$trigram=true;}
            catch(\PDOException){$trigram=false;}
            if($trigram)self::assertSame(2,$job->searchCatalogueSnapshot($root,$id,$snapshot,'hidup',5)['fts_segments']);
            $second=$dir.'/catalogue-v1-2/index.sqlite';
            $secondHash=hash_file('sha256',$second);
            $secondManifest=hash_file('sha256',$dir.'/catalogue-v1-2/manifest.json');
            file_put_contents($second,' ',FILE_APPEND);
            $damaged=hash_file('sha256',$second);
            try{
                $job->searchCatalogueSnapshot($root,$id,$snapshot,'hidup',5);
                self::fail('Corrupt index was accepted');
            }catch(RuntimeException $e){self::assertSame('PI_PERSISTENT_CATALOGUE_HOLD',$e->getMessage());}
            $repair=$job->advancePersistentCatalogue($root,$id,$reserve);
            self::assertSame(1,$repair['repaired_segments']);
            self::assertSame($secondHash,hash_file('sha256',$second));
            self::assertSame($secondManifest,hash_file('sha256',$dir.'/catalogue-v1-2/manifest.json'));
            self::assertSame($original,hash_file('sha256',$dir.'/catalogue-v1-1/index.sqlite'));
            $retained=glob($dir.'/.catalogue-damaged-2-*.sqlite');
            self::assertCount(1,$retained);self::assertSame($damaged,hash_file('sha256',$retained[0]));
            self::assertSame(2,$job->searchCatalogueSnapshot($root,$id,$snapshot,'hidup',5)['match_count']);
            unlink($second); // missing derived DB only, manifest remains intact
            self::assertSame(1,$job->advancePersistentCatalogue($root,$id,$reserve)['repaired_segments']);
            self::assertSame($secondHash,hash_file('sha256',$second));
            self::assertSame(0,$job->advancePersistentCatalogue($root,$id,$reserve)['new_segments']);
            // A changed checkpoint is NOT a derived index failure.
            file_put_contents($dir.'/batch-2.json',' ',FILE_APPEND);
            $this->expectExceptionMessage('PI_PERSISTENT_CATALOGUE_HOLD');
            $job->advancePersistentCatalogue($root,$id,$reserve);
        }finally{
            $prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);
            $flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);
        }
    }

    public function test_completed_job_worker_maintains_index_without_changing_archive_or_restarting_extraction():void
    {
        [$root,$source,$sha]=$this->fixture();$jobs=new UnifiedPdfJob;$worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=false');putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $id=$jobs->start($root,$source,'QA-COMPLETE-MAINTENANCE',$sha,9,$reserve)['job_id'];$dir=$root.'/.pdf-job-'.$id;
            foreach([1,9] as $start){
                $pages=[];$nums=range($start,min($start+7,9));
                foreach($nums as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>'Maintenance fixture '.$n]]];
                file_put_contents($dir.'/batch-'.$start.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>$nums,'pages'=>$pages,
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            }
            // Legacy completed job with no persistent catalogue yet.
            $bundle=$jobs->advance($root,$id,$reserve)['bundle_id'];
            $manifest=$root.'/'.$bundle.'/bundle.json';$hash=hash_file('sha256',$manifest);
            $complete=hash_file('sha256',$dir.'/complete.json');
            $sourceHashes=[hash_file('sha256',$dir.'/batch-1.json'),hash_file('sha256',$dir.'/batch-9.json')];
            $quota=536870912;$receipt=$dir.'/catalogue-maintenance.json';
            $read=static fn()=>json_decode(file_get_contents($receipt),true,16,JSON_THROW_ON_ERROR);
            $due=static function()use($receipt,$read):void{$r=$read();$r['next_check_at']=0;file_put_contents($receipt,json_encode($r,JSON_THROW_ON_ERROR));};
            self::assertTrue($worker->tick($root,$quota,80));
            self::assertSame('PROGRESS',$read()['state']);self::assertSame(8,$read()['indexed_pages']);
            self::assertTrue((new \App\Services\Pi\Development\UnifiedPdfWorker)->tick($root,$quota,80));
            self::assertSame(9,$read()['indexed_pages']);
            self::assertTrue($worker->tick($root,$quota,80));self::assertSame('HEALTHY',$read()['state']);
            self::assertFalse($worker->tick($root,$quota,80)); // durable cooldown
            $db=$dir.'/catalogue-v1-9/index.sqlite';$dbHash=hash_file('sha256',$db);
            file_put_contents($db,' ',FILE_APPEND);$due();
            self::assertTrue($worker->tick($root,$quota,80));
            self::assertSame(1,$read()['repaired_segments']);self::assertSame($dbHash,hash_file('sha256',$db));
            self::assertTrue($worker->tick($root,$quota,80));self::assertSame('HEALTHY',$read()['state']);
            self::assertSame($sourceHashes,[hash_file('sha256',$dir.'/batch-1.json'),hash_file('sha256',$dir.'/batch-9.json')]);
            self::assertSame($hash,hash_file('sha256',$manifest));self::assertSame($complete,hash_file('sha256',$dir.'/complete.json'));
            self::assertSame([$bundle],$this->archiveIds($root));
            self::assertSame('COMPLETE',$worker->status($root,$id)['worker']['state']);
            // Changed evidence, not an index error: cannot rebuild from it.
            $b=json_decode(file_get_contents($dir.'/batch-9.json'),true,96,JSON_THROW_ON_ERROR);
            $b['pages'][0]['blocks'][0]['text']='Changed evidence';
            file_put_contents($dir.'/batch-9.json',json_encode($b,JSON_THROW_ON_ERROR));$due();
            self::assertTrue($worker->tick($root,$quota,80));self::assertSame('HOLD',$read()['state']);
            self::assertFalse($worker->tick($root,$quota,80));
            self::assertSame($dbHash,hash_file('sha256',$db));self::assertSame($hash,hash_file('sha256',$manifest));
        }finally{
            $prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);
            $flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);
        }
    }

    public function test_completed_legacy_job_cannot_index_changed_checkpoint_against_final_archive():void
    {
        [$root,$source,$sha]=$this->fixture();$jobs=new UnifiedPdfJob;$worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
        $prior=getenv('PI_UNIFIED_ADAPTIVE_BATCH');$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_UNIFIED_ADAPTIVE_BATCH=false');putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $id=$jobs->start($root,$source,'QA-COMPLETE-DRIFT',$sha,9,$reserve)['job_id'];$dir=$root.'/.pdf-job-'.$id;
            foreach([1,9] as $start){
                $nums=range($start,min($start+7,9));$pages=[];
                foreach($nums as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>'Original evidence '.$n]]];
                file_put_contents($dir.'/batch-'.$start.'.json',json_encode(['schema'=>'PI_UNIFIED_PDF_V1',
                    'source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>$nums,'pages'=>$pages,
                    'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            }
            $bundle=$jobs->advance($root,$id,$reserve)['bundle_id'];
            $manifest=$root.'/'.$bundle.'/bundle.json';$hash=hash_file('sha256',$manifest);
            $b=json_decode(file_get_contents($dir.'/batch-9.json'),true,96,JSON_THROW_ON_ERROR);
            $b['pages'][0]['blocks'][0]['text']='Changed after archive publication';
            file_put_contents($dir.'/batch-9.json',json_encode($b,JSON_THROW_ON_ERROR));
            try{
                $jobs->advancePersistentCatalogue($root,$id,$reserve);
                self::fail('Changed evidence accepted for legacy completed job');
            }catch(RuntimeException $e){self::assertSame('PI_COMPLETED_CATALOGUE_ARCHIVE_DRIFT',$e->getMessage());}
            self::assertTrue($worker->tick($root,536870912,80));
            $r=json_decode(file_get_contents($dir.'/catalogue-maintenance.json'),true,16,JSON_THROW_ON_ERROR);
            self::assertSame('HOLD',$r['state']);
            self::assertSame([],glob($dir.'/catalogue-v1-*'));
            self::assertSame($hash,hash_file('sha256',$manifest));
            self::assertFalse($worker->tick($root,536870912,80));
        }finally{
            $prior===false?putenv('PI_UNIFIED_ADAPTIVE_BATCH'):putenv('PI_UNIFIED_ADAPTIVE_BATCH='.$prior);
            $flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);
        }
    }

    public function test_interrupted_completion_reuses_same_published_archive_without_inference():void
    {
        [$root,$source,$sha]=$this->fixture();$job=new UnifiedPdfJob;
        $reserve=static function(int $bytes):void{};
        $state=$job->start($root,$source,'QA-FINALIZE',$sha,9,$reserve);
        $id=$state['job_id'];$dir=$root.'/.pdf-job-'.$id;
        foreach([1,9] as $start){
            $nums=range($start,min($start+7,9));$pages=[];
            foreach($nums as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[
                ['kind'=>'text','bbox'=>[0,0,10,10],'coordinate_space'=>'NORMALIZED_PAGE','text'=>'Synthetic checkpoint '.$n]
            ]];
            $b=['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>$nums,
                'pages'=>$pages,'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]];
            file_put_contents($dir.'/batch-'.$start.'.json',json_encode($b,JSON_THROW_ON_ERROR));
        }
        self::assertSame('READY_TO_ARCHIVE',$job->state($root,$id)['state']);
        try{
            $job->advance($root,$id,function(int $bytes)use($root):void{
                if(count($this->archiveIds($root))===1)throw new RuntimeException('TEST_COMPLETION_INTERRUPTED');
            });
            self::fail('Expected failure after archive publication');
        }catch(RuntimeException $e){self::assertSame('TEST_COMPLETION_INTERRUPTED',$e->getMessage());}
        $archives=$this->archiveIds($root);self::assertCount(1,$archives);
        self::assertFileDoesNotExist($dir.'/complete.json');self::assertFileExists($dir.'/finalize.json');
        $manifest=file_get_contents($root.'/'.$archives[0].'/bundle.json');
        // Ensure retry occurs with a different wall-clock second.
        sleep(1);
        $r=$job->advance($root,$id,$reserve);
        self::assertSame($archives[0],$r['bundle_id']);self::assertSame($archives,$this->archiveIds($root));
        self::assertSame($manifest,file_get_contents($root.'/'.$archives[0].'/bundle.json'));
        self::assertSame($r['bundle_id'],$job->advance($root,$id,$reserve)['bundle_id']);
        self::assertSame('COMPLETE',$job->inventory($root)['jobs'][0]['state']);
        self::assertSame($r['bundle_id'],$job->inventory($root)['jobs'][0]['bundle_id']);
        self::assertSame('RETAINED_OBSERVATION_REPLAY_MATCH',(new DocumentEvidenceReplay)->inspectDocument($root,$r['bundle_id'],true)['state']);
        self::assertSame($sha,strtoupper(hash_file('sha256',$source)));
    }
    public function test_actual_gutter_worker_through_archive_api_preserves_receipt():void
    {
        $input=getenv('PI_GUTTER_API_FIXTURE');
        if(!$input)$this->markTestSkipped('Requires pinned external QA PDF and real native worker');
        self::assertSame('true',getenv('GITHUB_ACTIONS'));
        self::assertSame('testing',app()->environment());
        self::assertTrue(is_file($input)&&!is_link($input)&&filesize($input)<=2000000);
        $sha='0624BE50E9A42DEC3334C1F109053BB33FAB29CCF617B6D1FA43A676C975055B';
        self::assertSame($sha,strtoupper(hash_file('sha256',$input)));
        [$root,$source]=$this->fixture(1);
        self::assertTrue(copy($input,$source));
        $jobs=new UnifiedPdfJob;$flag=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_PERSISTENT_CATALOGUE=true');
            $reserve=static function(int $bytes):void{};
            $id=$jobs->start($root,$source,'QA-GUTTER-API',$sha,1,$reserve)['job_id'];
            file_put_contents($root.'/.pdf-job-'.$id.'/batch-1.json',json_encode([
                'schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>1,'selected_pages'=>[1],
                'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[['kind'=>'text','text'=>'Controlled prior archive observation for API transport QA']]]],
                'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]],JSON_THROW_ON_ERROR));
            $jobs->advancePersistentCatalogue($root,$id,$reserve);
            $jobs->publishSegmentedCandidate($root,$id,$reserve);
            $archive=$jobs->publishIndependentArchive($root,$id,$reserve)['archive_id'];
            $before=$jobs->independentReceipt($root,$archive,true);
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $url='/api/document-evidence/'.$archive.'/native-grid?page=1&gutters=1';
            $this->getJson($url)->assertUnprocessable();
            $query=$url.'&clip[]=50&clip[]=118&clip[]=590&clip[]=250';
            $this->getJson($query.'&trace=1')->assertUnprocessable();
            $d=$this->getJson($query)->assertOk()->assertJsonPath('schema','PI_NATIVE_BORDERLESS_GRID_SUPPLEMENT_V1')
                ->assertJsonPath('source_sha256',$sha)->assertJsonPath('observation.strategy','WHITESPACE_GUTTERS_ONLY')
                ->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED')
                ->assertJsonPath('replacement_authorized',false)->json();
            $t=$d['observation']['tables'][0];
            self::assertSame(7,$t['rows']);self::assertSame(5,$t['columns']);
            self::assertCount(35,$t['cells']);self::assertSame([],$t['warnings']);
            self::assertSame(35,$d['geometry_checks'][0]['covered_positions']);
            $after=$jobs->independentReceipt($root,$archive,true);
            self::assertTrue($before['complete_document_scope']);
            self::assertSame(1,$before['physical_pages']);
            self::assertSame($before,$after,'Archive receipt, including catalogue hashes, must remain identical');
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
            $this->getJson($query)->assertForbidden();
            echo 'PI_GUTTER_API_ACCEPTANCE='.json_encode(['cells'=>35,'rows'=>7,'columns'=>5,'archive_receipt_unchanged'=>true,'numeric_admission'=>0,'production_admission'=>'DENIED']).PHP_EOL;
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }

}
