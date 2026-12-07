<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfJob;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** Focused publication crash tests. Synthetic checkpoint observations, not
 * an additional engine accuracy test. Real engine/browser resume tested separately. */
final class UnifiedPdfJobRecoveryTest extends TestCase
{
    private function fixture():array
    {
        Storage::fake('local');
        config(['filesystems.disks.local.root'=>Storage::disk('local')->path('')]);
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot('QA-JOB-RECOVERY',false,true);
        $source=Storage::disk('local')->path('fixture.pdf');
        // A minimal nine-page PDF with explicit xref and no content streams.
        $kids=[];$objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>'];
        for($i=3;$i<=11;$i++){
            $kids[]=$i.' 0 R';
            $objects[$i]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> >>';
        }
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count 9 >>';ksort($objects);
        $pdf="%PDF-1.4\n";$offsets=[];
        foreach($objects as $i=>$obj){$offsets[$i]=strlen($pdf);$pdf.="$i 0 obj\n$obj\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 12\n0000000000 65535 f \n";
        foreach($offsets as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
        $pdf.="trailer\n<< /Size 12 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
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
        self::assertSame('RETAINED_OBSERVATION_REPLAY_MATCH',(new DocumentEvidenceReplay)->inspectDocument($root,$r['bundle_id'],true)['state']);
        self::assertSame($sha,strtoupper(hash_file('sha256',$source)));
    }
}
