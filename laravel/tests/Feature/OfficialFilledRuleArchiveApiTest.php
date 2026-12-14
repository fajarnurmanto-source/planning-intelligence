<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Models\User;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfJob;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class OfficialFilledRuleArchiveApiTest extends TestCase
{
    use LazilyRefreshDatabase;
    public function test_actual_filled_rule_worker_through_held_archive_api():void
    {
        $input=getenv('PI_FILLED_RULE_API_FIXTURE');
        if(!$input)$this->markTestSkipped('Requires pinned official PDF and real worker');
        self::assertSame('true',getenv('GITHUB_ACTIONS'));self::assertSame('testing',app()->environment());
        $receipt=json_decode(file_get_contents(dirname($input).'/filled-rule-api-receipt.json'),true,64,JSON_THROW_ON_ERROR);
        $sha=$receipt['sha'];$n=$receipt['physical_pages'];$page=$receipt['page'];
        self::assertTrue(is_file($input)&&!is_link($input)&&filesize($input)<=40000000);
        self::assertSame($sha,strtoupper(hash_file('sha256',$input)));
        self::assertGreaterThan(0,$receipt['exact_selected_nonempty_cells']);
        Storage::fake('local');config(['filesystems.disks.local.root'=>Storage::disk('local')->path('')]);
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot('ID-DIY-YOG',false,true);
        $source=Storage::disk('local')->path('official-fixture.pdf');self::assertTrue(copy($input,$source));
        $jobs=new UnifiedPdfJob;$prior=getenv('PI_PERSISTENT_CATALOGUE');
        try{
            putenv('PI_PERSISTENT_CATALOGUE=true');$reserve=static function(int $bytes):void{};
            $id=$jobs->start($root,$source,'QA-OFFICIAL-FILLED-RULE',$sha,$n,$reserve,true,[$page])['job_id'];
            // Controlled prior overwide-cell hold, explicitly not a prior
            // production extraction or accuracy observation.
            $obs=['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>$n,'selected_pages'=>[$page],
                'pages'=>[['page'=>$page,'engine'=>'mineru','blocks'=>[['kind'=>'table','bbox'=>[0,0,1,1],
                    'coordinate_space'=>'NORMALIZED_PAGE','continues_prev'=>false,'cells'=>[
                        ['r'=>0,'c'=>0,'rs'=>1,'cs'=>1,'text'=>'Controlled prior hold for API transport QA'],
                        ['r'=>0,'c'=>201,'rs'=>1,'cs'=>1,'text'=>'']]]]]],
                'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]];
            $jobs->advance($root,$id,$reserve,$obs);$jobs->advancePersistentCatalogue($root,$id,$reserve);
            $jobs->publishSegmentedCandidate($root,$id,$reserve);
            $archive=$jobs->publishIndependentArchive($root,$id,$reserve)['archive_id'];
            $before=$jobs->independentReceipt($root,$archive,true);
            config(['pi.document_evidence.enabled'=>true]);
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $url='/api/document-evidence/'.$archive.'/native-grid?page='.$page.'&filled_rules=1';
            $this->getJson($url.'&trace=1')->assertUnprocessable();
            $this->getJson($url.'&gutters=1')->assertUnprocessable();
            $this->getJson($url.'&clip[]=1&clip[]=1&clip[]=10&clip[]=10')->assertUnprocessable();
            // Respect the existing three-request rate limit; advance only
            // the isolated test clock, never alter production middleware.
            $this->getJson($url)->assertStatus(429);
            $this->travel(2)->minutes();
            $d=$this->getJson($url)->assertOk()
                ->assertJsonPath('source_sha256',$sha)
                ->assertJsonPath('physical_page',$page)
                ->assertJsonPath('observation.filled_rule_supplement.strategy','THIN_FILLED_VECTOR_LINES_STRICT')
                ->assertJsonPath('observation.filled_rule_supplement.segment_count',$receipt['segments'])
                ->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED')
                ->assertJsonPath('replacement_authorized',false)->json();
            self::assertCount($receipt['tables'],$d['observation']['tables']);
            self::assertSame($receipt['cells'],array_sum(array_map(static fn($t)=>count($t['cells']),$d['observation']['tables'])));
            self::assertNotEmpty($d['prior_holds']);
            self::assertSame($before,$jobs->independentReceipt($root,$archive,true));
            self::assertSame($sha,strtoupper(hash_file('sha256',$source)));
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
            $this->getJson($url)->assertForbidden();
            echo 'PI_OFFICIAL_FILLED_RULE_API_ACCEPTANCE='.json_encode($receipt+['archive_receipt_unchanged'=>true,'prior_hold'=>'CONTROLLED_QA_OBSERVATION','numeric_admission'=>0,'production_admission'=>'DENIED']).PHP_EOL;
        }finally{$this->travelBack();$prior===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$prior);}
    }
}
