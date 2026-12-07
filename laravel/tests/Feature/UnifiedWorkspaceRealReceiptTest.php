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
