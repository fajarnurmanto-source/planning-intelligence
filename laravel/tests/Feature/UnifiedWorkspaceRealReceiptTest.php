<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Models\User;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfEvidence;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class UnifiedWorkspaceRealReceiptTest extends TestCase
{
    use LazilyRefreshDatabase;
    private function encode(array $x):string {
        return json_encode($x,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
    }
    /** Isolated storage-contract qualification, NOT a full-prefix job.
     * Keep original physical page numbers and selected scope; no job metadata
     * or production import route is created for sparse historical receipts. */
    private function qualifyPersistentSelectedReceipt(string $root,array $receipt,array $current):void
    {
        $pages=$receipt['unified_pdf']['coverage']['selected_pages'];
        self::assertSame(range(min($pages),max($pages)),$pages);
        $job=strtoupper(hash('sha256',"PI_QA_SELECTED_RECEIPT\0".$this->encode($receipt)));
        $dir=$root.'/.pdf-job-'.$job;
        self::assertTrue(mkdir($dir,0700));
        $raw=$this->encode($receipt['catalogue']);
        $segment=['start'=>min($pages),'end'=>max($pages),'bytes'=>strlen($raw),'sha256'=>strtoupper(hash('sha256',$raw))];
        $snapshot=['job_id'=>$job,'document_id'=>$receipt['document_id'],'source_sha256'=>$receipt['source_sha256'],
            'physical_pages'=>$receipt['physical_pages'],'completed_pages'=>count($pages),
            'complete_document_scope'=>false,'segments'=>[$segment]];
        $index=new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue;
        $reserve=static function(int $bytes):void{};
        $derive=static fn()=>['catalogue'=>$receipt['catalogue'],'domain'=>$current];
        // A syntactically correct evidence ID with no retained fragment must
        // fail before publication, not merely be hidden from search.
        $bad=$current;$kind=null;
        foreach(['planning','fiscal','performance','nomenclature'] as $k)if($bad[$k]){$kind=$k;break;}
        self::assertNotNull($kind);
        $bad[$kind][0]['locator']='pdf#page='.$pages[0].'/block=999999/row=1';
        $bad[$kind][0]['evidence_id']=strtoupper(hash('sha256',$receipt['source_sha256']."\0".$bad[$kind][0]['locator']));
        try{
            $index->advance($root,$job,$snapshot,static fn()=>['catalogue'=>$receipt['catalogue'],'domain'=>$bad],$reserve);
            self::fail('Phantom candidate reference was committed');
        }catch(\RuntimeException $e){self::assertSame('PI_PERSISTENT_CATALOGUE_HOLD',$e->getMessage());}
        self::assertFalse(is_dir($dir.'/catalogue-v1-'.$segment['start']));
        self::assertSame([],glob($dir.'/.catalogue-stage-*'));
        $built=$index->advance($root,$job,$snapshot,$derive,$reserve);
        self::assertSame(1,$built['new_segments']);
        $counts=[];
        foreach(['planning','fiscal','performance','nomenclature'] as $k){
            $rows=[];$offset=0;$pin=null;
            do{
                $r=$index->domainCandidates($root,$job,$snapshot,$k,$offset,7);
                self::assertNotNull($r);self::assertFalse($r['complete_document_scope']);
                self::assertSame(count($pages),$r['completed_pages']);self::assertSame($receipt['physical_pages'],$r['physical_pages']);
                self::assertSame(0,$r['numeric_admission']);self::assertSame('DENIED',$r['production_admission']);
                self::assertSame(count($current[$k]),$r['match_count']);
                if($pin!==null)self::assertSame($pin,$r['snapshot_sha256']);
                $pin=$r['snapshot_sha256'];
                array_push($rows,...$r['records']);$offset=$r['next_offset'];
            }while($offset!==null);
            self::assertSame($current[$k],$rows);$counts[$k]=count($rows);
        }
        self::assertTrue($index->canExport($root,$job,$snapshot));
        foreach($index->exportSegments($root,$job,$snapshot) as $part){
            self::assertSame($receipt['catalogue']['records'],$part['catalogue']['records']);
            foreach($counts as $k=>$n)self::assertSame($current[$k],$part['domain'][$k]);
        }
        self::assertSame(0,$index->advance($root,$job,$snapshot,static function(){throw new \RuntimeException('UNEXPECTED_REDERIVATION');},$reserve)['new_segments']);
        echo 'PI_REAL_SELECTED_PERSISTENT='.json_encode(['state'=>'PASS_SELECTED_STORAGE_CONTRACT','document_id'=>$receipt['document_id'],
            'physical_pages'=>$receipt['physical_pages'],'selected_pages'=>$pages,'counts'=>$counts,
            'source_sha256'=>$receipt['source_sha256'],'phantom_reference_rejected'=>true,'exact_payload_parity'=>true,
            'complete_document_scope'=>false,'fts_trigram'=>$built['fts_trigram'],'numeric_admission'=>0,'production_admission'=>'DENIED']).PHP_EOL;
    }

    public function test_actual_nomenclature_selected_receipt_persistent_storage():void
    {
        $fixtures=getenv('PI_REAL_NOMENCLATURE_RECEIPT');
        if(!$fixtures)$this->markTestSkipped('Requires actual pinned nomenclature receipt and original');
        $r=json_decode(file_get_contents($fixtures.'/nomenclature-store.json'),true,96,JSON_THROW_ON_ERROR);
        $pin='3371D4ACD57C4B28D51FC613E6CA36F1DCBD334D41129A4A3D086868AA4A2A65';
        self::assertSame($pin,strtoupper(hash_file('sha256',$fixtures.'/nomenclature.pdf')));
        self::assertSame($pin,$r['source_sha256']);self::assertSame(2748,$r['physical_pages']);
        self::assertSame('PDF_UNIFIED',$r['extraction_scope']);
        self::assertSame([112],$r['unified_pdf']['coverage']['selected_pages']);
        self::assertFalse($r['unified_pdf']['coverage']['complete_document_scope']);
        $domain=(new UnifiedPdfEvidence)->domain($r['catalogue'],2);
        self::assertSame($r['unified_pdf']['domain'],$domain);
        $expected=[
            ['1.01.06.1.01.0005','Penyediaan dan Pendistribusian Buku Cerita Rakyat Daerah Penunjang Literasi Kewenangan Provinsi','Buku'],
            ['1.01.06.1.01.0006','Peningkatan Apresiasi Siswa Terhadap Bahasa dan Sastra Daerah Kewenangan Provinsi','Peserta Didik'],
            ['1.01.06.1.01.0007','Penyusunan Modul dan Bahan Ajar Bahasa Daerah Kewenangan Provinsi','Dokumen'],
            ['1.01.07','PROGRAM PENDIDIKAN DAYAH',''],
            ['1.01.07.7.01','Pengelolaan Pendidikan Dayah',''],
            ['1.01.07.7.01.0001','Pembangunan Sarana dan Prasarana Dayah','Unit'],
            ['1.01.07.7.01.0002','Rehabilitasi Sarana dan Prasarana Dayah','Unit'],
        ];
        $actual=array_map(static fn($x)=>[$x['code'],$x['label'],$x['unit']],$domain['nomenclature']);
        foreach($expected as $row)self::assertContains($row,$actual);
        Storage::fake('local');
        config(['filesystems.disks.local.root'=>Storage::disk('local')->path(''),'pi.document_evidence.enabled'=>true]);
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot('ID-DIY-YOG',false,true);
        $this->qualifyPersistentSelectedReceipt($root,$r,$domain);
        echo 'PI_REAL_NOMENCLATURE_INDEX='.json_encode(['state'=>'PASS_SELECTED_STORAGE_CONTRACT','reference_matches'=>7,
            'candidates'=>count($actual),'selected_pages'=>[112],'physical_pages'=>2748,
            'source_sha256'=>$pin,'numeric_admission'=>0,'production_admission'=>'DENIED']).PHP_EOL;
    }

    public function test_actual_retained_engine_receipts_feed_existing_workspaces():void {
        $fixtures=getenv('PI_REAL_RECEIPTS');
        if(!$fixtures)$this->markTestSkipped('Requires actual benchmark receipts and pinned source PDFs');
        Storage::fake('local');
        config(['filesystems.disks.local.root'=>Storage::disk('local')->path(''),'pi.document_evidence.enabled'=>true]);
        $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        $service=new DocumentEvidenceReplay;
        $root=$service->tenantArchiveRoot('ID-DIY-YOG',false,true);
        foreach(['planning','fiscal','amendment','scan'] as $case){
            $r=json_decode(file_get_contents($fixtures.'/'.$case.'-store.json'),true,96,JSON_THROW_ON_ERROR);
            $source=$fixtures.'/'.$case.'.pdf';
            self::assertSame($r['source_sha256'],strtoupper(hash_file('sha256',$source)));
            self::assertSame('PDF_UNIFIED',$r['extraction_scope']);
            $old=$r['unified_pdf']['domain'];
            $version=array_key_exists('nomenclature',$old)?2:1;
            $domain=(new UnifiedPdfEvidence)->domain($r['catalogue'],$version);
            self::assertSame($old,$domain,'Historical interpreter must retain previous real output');
            // Reconstitute a disposable manifest from the actual historical HTTP
            // receipt, with its original PDF bytes. This is not the owner archive.
            $m=['schema'=>'PI_DOCUMENT_ARCHIVE_V1','source_sha256'=>$r['source_sha256'],'format'=>'pdf',
                'document_id'=>$r['document_id'],'expected_pages'=>$r['physical_pages'],'created_at'=>$r['created_at'],
                'minimum_retention_days'=>365,'retention_policy'=>'NO_AUTOMATIC_DELETION; REVIEW_AFTER_MINIMUM; NOT_A_STATUTORY_POLICY',
                'catalogue'=>$r['catalogue'],'source_rights'=>$r['source_rights'],'numeric_admission'=>0,'production_admission'=>'DENIED',
                'extraction_scope'=>'PDF_UNIFIED'];
            if(isset($r['source_policy']))$m['official_source']=$r['source_policy'];
            $m['unified_derivation_sha256']=strtoupper(hash('sha256',$this->encode($old)));
            $raw=$this->encode($m);$id=strtoupper(hash('sha256',$raw));$dir=$root.DIRECTORY_SEPARATOR.$id;
            mkdir($dir,0700);copy($source,$dir.DIRECTORY_SEPARATOR.'source.pdf');file_put_contents($dir.DIRECTORY_SEPARATOR.'bundle.json',$raw);
            $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk()
                ->assertJsonPath('state','RETAINED_OBSERVATION_REPLAY_MATCH')->assertJsonPath('unified_pdf.domain_version',$version);
            $current=(new UnifiedPdfEvidence)->domain($r['catalogue'],2);
            $this->qualifyPersistentSelectedReceipt($root,$r,$current);
            if($case==='planning'){
                $out=$this->getJson('/api/qa-planning-r70k/program-candidate?bundle='.$id)->assertOk()
                    ->assertJsonPath('schema','PI_UNIFIED_WORKSPACE_EVIDENCE_V1')->assertJsonPath('bundle_id',$id)
                    ->assertJsonPath('complete_document_scope',false)->json();
                self::assertSame($current['planning'],$out['data']['targets_and_pagu']);
                $selected=array_filter($out['data']['targets_and_pagu'],static fn($x)=>in_array($x['code'],['2.11.11.2.01.0004','2.11.11.2.01.0008','2.11.11.2.01.0011'],true)&&$x['year']>=2026&&$x['year']<=2030);
                self::assertGreaterThanOrEqual(30,count($selected));
            }elseif($case!=='scan'){
                $out=$this->getJson('/api/qa-superior-r106/annex-fiscal-review?bundle='.$id)->assertOk()
                    ->assertJsonPath('schema','PI_UNIFIED_WORKSPACE_EVIDENCE_V1')->assertJsonPath('bundle_id',$id)->json();
                self::assertSame($current['fiscal'],$out['data']['accounts_and_amendments']);
                if($case==='amendment'){
                    self::assertCount(22,$out['data']['accounts_and_amendments']);
                    self::assertSame(['AMENDMENT'],array_values(array_unique(array_column($out['data']['accounts_and_amendments'],'kind'))));
                }else self::assertGreaterThanOrEqual(18,count($out['data']['accounts_and_amendments']));
            }
            foreach(['regulatory','planning','fiscal','control','evaluation','superior'] as $workspace){
                $view=$this->getJson('/api/document-evidence/workspace?bundle='.$id.'&workspace='.$workspace)->assertOk()
                    ->assertJsonPath('workspace',$workspace)->assertJsonPath('bundle_id',$id)->assertJsonPath('numeric_admission',0)->json();
                if(in_array($workspace,['control','evaluation','superior'],true)){
                    self::assertSame($current['performance'],$view['data']['reported_performance']);
                    self::assertStringStartsWith('NO_VERIFIED_',$view['data']['comparison_state']);
                }
                if($workspace==='superior'){
                    self::assertSame($current['planning'],$view['data']['targets_and_pagu']);
                    self::assertSame($current['fiscal'],$view['data']['accounts_and_amendments']);
                }
            }
            if($case==='scan')self::assertCount(6,$current['performance']);
            echo "PI_SIX_WORKSPACE_VIEWS=".json_encode(['case'=>$case,'views'=>6,'performance_count'=>count($current['performance']),'comparison'=>'NOT_INFERRED']).PHP_EOL;
            self::assertSame($raw,file_get_contents($dir.DIRECTORY_SEPARATOR.'bundle.json'));
            echo "PI_REAL_WORKSPACE=".json_encode(['case'=>$case,'archive_domain_version'=>$version,'current_interpretation'=>2,
                'bundle_reconstructed_from_actual_receipt'=>true,'original_sha256'=>$r['source_sha256'],'source_unchanged'=>true,
                'candidate_count'=>count($case==='planning'?$current['planning']:$current['fiscal'])]).PHP_EOL;
        }
    }
}
