<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Models\User;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfJob;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Real selected-page engine run, independently archived originals.
 * Missing cross-page context is a hold, not a repaired or invented candidate. */
final class UnifiedRealMultiArchiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_actual_selected_renstra_and_renja_archives_compare_without_invented_continuation():void
    {
        $fixture=getenv('PI_REAL_MULTI_ARCHIVE_FIXTURES');
        if(!$fixture)$this->markTestSkipped('Requires two exact public originals and existing local engine');
        self::assertSame('true',getenv('GITHUB_ACTIONS'));
        self::assertSame('testing',app()->environment());
        $tmp=realpath((string)getenv('RUNNER_TEMP'));
        self::assertNotFalse($tmp);
        self::assertSame($tmp,realpath($fixture));
        Storage::fake('local');
        config(['filesystems.disks.local.root'=>Storage::disk('local')->path(''),'pi.document_evidence.enabled'=>true]);
        $service=new DocumentEvidenceReplay;$jobs=new UnifiedPdfJob;
        $root=$service->tenantArchiveRoot('ID-DIY-YOG',false,true);
        $flag=getenv('PI_PERSISTENT_CATALOGUE');putenv('PI_PERSISTENT_CATALOGUE=true');
        $cases=[
            'renstra'=>['QA-REAL-RENSTRA-SELECTED','836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD',124,[101]],
            'renja'=>['QA-REAL-RENJA-SELECTED','4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901',82,[1,50,58]],
        ];
        $archives=[];
        try{
            foreach($cases as $case=>[$name,$pin,$pages,$selected]){
                $source=$tmp.'/'.$case.'.pdf';
                self::assertFileExists($source);
                self::assertFalse(is_link($source));
                self::assertSame($pin,strtoupper(hash_file('sha256',$source)));
                $archive=$service->withArchiveCapacity($root,536870912,80,0,function(callable $reserve)use($jobs,$root,$source,$name,$pin,$pages,$selected){
                    $s=$jobs->start($root,$source,$name,$pin,$pages,$reserve,true,$selected);$id=$s['job_id'];
                    foreach($selected as $i=>$page){
                        $s=$jobs->advance($root,$id,$reserve);
                        self::assertSame($i+1,$s['completed_pages']);
                        self::assertSame(array_slice($selected,0,$i+1),$s['observed_pages']);
                        $index=$jobs->advancePersistentCatalogue($root,$id,$reserve);
                        self::assertSame($i+1,$index['indexed_pages']);
                        echo 'PI_REAL_MULTI_ARCHIVE_PAGE='.json_encode(['case'=>$name,'page'=>$page,'done'=>$i+1]).PHP_EOL;
                    }
                    return $jobs->advance($root,$id,$reserve);
                });
                $aid=$archive['bundle_id'];$replay=$jobs->independentReceipt($root,$aid,true);
                self::assertSame($pin,$replay['source_sha256']);
                self::assertSame($selected,$replay['selected_pages']);
                self::assertSame($selected,$replay['observed_pages']);
                self::assertSame($pages,$replay['physical_pages']);
                self::assertTrue($replay['complete_selected_scope']);
                self::assertFalse($replay['complete_document_scope']);
                self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$replay['replay_state']);
                self::assertSame($pin,strtoupper(hash_file('sha256',$jobs->independentOriginal($root,$aid))));
                self::assertSame(0,$replay['numeric_admission']);
                self::assertSame('DENIED',$replay['production_admission']);
                $archives[$case]=$replay;
                echo 'PI_REAL_SELECTED_ARCHIVE='.json_encode(['case'=>$case,'archive'=>$aid,'sha'=>$pin,'selected'=>$selected,
                    'counts'=>$replay['counts'],'replay'=>$replay['replay_state']]).PHP_EOL;
            }
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $left=$archives['renstra']['bundle_id'];$right=$archives['renja']['bundle_id'];
            self::assertNotSame($left,$right);
            $this->getJson('/api/document-evidence/'.$right.'?replay=1')->assertOk()
                ->assertJsonPath('observed_pages',[1,50,58])->assertJsonPath('complete_document_scope',false);
            $base='/api/document-evidence/workspace?archive='.$left.'&workspace=planning';
            $selected=$this->getJson($base.'&planning_code=2.11.11.2.01.0004&planning_year=2026&planning_role=TARGET&limit=100')->assertOk()->json();
            $matches=array_values(array_filter($selected['data']['targets_and_pagu'],static fn($r)=>$r['page']===101&&$r['raw']==='45'&&$r['unit']==='Kelompok'));
            self::assertCount(1,$matches,'Known independent Renstra target literal missing or ambiguous in new engine run');
            $m=$matches[0];
            $url=$base.'&planning_locator='.rawurlencode($m['locator']).'&compare_column='.$m['column'].'&compare_archive='.$right.'&snapshot_sha256='.$selected['snapshot_sha256'].'&limit=100';
            $response=$this->getJson($url)->assertOk()->json();
            $c=$response['archive_comparison'];
            self::assertSame($left,$c['source_archive']);self::assertSame($right,$c['comparison_archive']);
            self::assertSame('NOT_ESTABLISHED',$c['identity']);self::assertSame('BLOCKED',$c['numeric_comparison']);
            self::assertSame(0,$c['numeric_admission']);self::assertSame('DENIED',$c['production_admission']);
            self::assertSame(['source_complete_document_scope'=>false,'comparison_complete_document_scope'=>false],$c['coverage']);
            self::assertContains($c['state'],['ABSTAIN_SOURCE_COMPONENTS_HELD','ABSTAIN_COMPARISON_SCOPE_LIMIT',
                'ABSTAIN_AMBIGUOUS_TARGET_CANDIDATES','ABSTAIN_NO_EXACT_LITERAL_CANDIDATE','ABSTAIN_COMPARISON_COMPONENTS_HELD',
                'DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED']);
            if($c['state']==='DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED'){
                self::assertSame('45',$c['source']['raw']);self::assertSame('27',$c['comparison']['raw']);
                self::assertSame(58,$c['comparison']['value_reference']['page']);
                // Sparse pages intentionally cannot inherit page 50 header.
                self::assertSame(58,$c['comparison']['year_reference']['page']);
                self::assertSame(58,$c['comparison']['role_reference']['page']);
            }else self::assertNull($c['comparison']);
            self::assertFalse($c['contradiction_asserted']);
            echo 'PI_REAL_MULTI_ARCHIVE_REVIEW='.json_encode(['state'=>$c['state'],'archives'=>[$left,$right],
                'source_raw'=>$c['source']['raw']??null,'comparison_raw'=>$c['comparison']['raw']??null,
                'complete_document_scope'=>false,'semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,
                'positive_pair_qualified'=>$c['state']==='DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED']).PHP_EOL;
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }
}
