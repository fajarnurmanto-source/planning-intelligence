<?php
declare(strict_types=1);
namespace App\Services\Pi\Regulatory;

use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfJob;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Read-only bridge to verified independent archive, never reindexes or mutates it. */
final class M07NativeArchive
{
    /** Consume the native engine's pinned structural stream, preserving physical addresses.
     * Text is retained engine observation, not a complete native text or compliance finding. */
    public static function retainedPages(iterable $lines,int $count,int $expected):array
    {
        $pages=array_fill(0,$count,''); $observed=[];$digest=hash_init('sha256');$end=false;$first=true;$size=0;
        foreach($lines as $line){
            if($end||!is_string($line)||strlen($line)>24*1024*1024)throw new RuntimeException('STRUCTURAL_SCOPE_HOLD');
            $r=json_decode($line,true,96,JSON_THROW_ON_ERROR);
            if($first){
                $first=false;
                if(($r['schema']??null)!=='PI_STRUCTURAL_OBSERVATION_STREAM_V1'||($r['physical_pages']??null)!==$count||($r['completed_pages']??null)!==$expected)throw new RuntimeException('STRUCTURAL_HEADER_HOLD');
            }elseif(($r['kind']??null)==='PAGE'){
                $p=$r['observation']??[];$n=$p['page']??null;
                if(!is_int($n)||$n<1||$n>$count||isset($observed[$n])||!is_array($p['blocks']??null))throw new RuntimeException('STRUCTURAL_PAGE_HOLD');
                $parts=[];
                // Preserve observed text and table-cell literals separately; no row or value inference.
                foreach($p['blocks'] as $b){
                    if(($b['kind']??null)==='table'){
                        foreach($b['cells']??[] as $c)if(is_string($c['text']??null)&&trim($c['text'])!=='')$parts[]=$c['text'];
                    }elseif(is_string($b['text']??null)&&trim($b['text'])!=='')$parts[]=$b['text'];
                }
                $t=implode("\n",$parts);
                if(strlen($t)>200000||($size+=strlen($t))>8*1024*1024)throw new RuntimeException('TEXT_OUTPUT_HOLD');
                $pages[$n-1]=$t;$observed[$n]=true;
            }elseif(($r['schema']??null)==='PI_STRUCTURAL_OBSERVATION_STREAM_END_V1'){
                if(($r['completed_pages']??null)!==$expected||count($observed)!==$expected||
                   ($r['stream_sha256']??null)!==strtoupper(hash_final($digest)))throw new RuntimeException('STRUCTURAL_RECEIPT_HOLD');
                $end=true;continue;
            }elseif(($r['kind']??null)!=='SEGMENT_END')throw new RuntimeException('STRUCTURAL_RECORD_HOLD');
            hash_update($digest,$line);
        }
        if(!$end||!$observed||!array_filter($pages,fn($p)=>trim($p)!==''))throw new RuntimeException('STRUCTURAL_TEXT_HOLD');
        $ids=array_keys($observed);sort($ids);
        return ['pages'=>$pages,'observed_pages'=>$ids];
    }

    public function read(string $tenant,string $id):array
    {
        if(!preg_match('/^[A-F0-9]{64}$/D',$id)||$tenant==='')throw new RuntimeException('ARCHIVE_SELECTION_HOLD');
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot($tenant,false,false);
        $jobs=new UnifiedPdfJob;
        if(!$jobs->isIndependentArchive($root,$id))throw new RuntimeException('INDEPENDENT_ARCHIVE_REQUIRED');
        [$jobRoot,$job,$snapshot]=$jobs->independentContext($root,$id);
        $sha=strtolower((string)($snapshot['source_sha256']??''));
        $count=$snapshot['physical_pages']??null;
        if(!preg_match('/^[a-f0-9]{64}$/D',$sha)||!is_int($count)||$count<1||$count>1500)throw new RuntimeException('ARCHIVE_PIN_HOLD');
        $path=$jobs->independentOriginal($root,$id);
        if(!is_file($path)||is_link($path)||!hash_equals($sha,hash_file('sha256',$path)))throw new RuntimeException('ARCHIVE_BYTES_HOLD');
        $pages=null;$observed=[];$basis='VERIFIED_ARCHIVE_ORIGINAL_LOCAL_TEXT';
        // Use the exact configured existing PI runtime before system Python. No installation, no remote fetch.
        $python=array_values(array_unique(array_filter([getenv('PI_UNIFIED_PYTHON'),getenv('PI_NATIVE_GRID_PYTHON'),'python'],fn($v)=>is_string($v)&&$v!=='')));
        foreach($python as $exe){
            try{
                $process=new Process([$exe,'-I',resource_path('pi/m07/read_archive.py'),$path,$sha]);
                $process->setTimeout(35);$process->mustRun();
                $raw=$process->getOutput();
                if(strlen($raw)>48*1024*1024)throw new RuntimeException('TEXT_OUTPUT_HOLD');
                $r=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                if(($r['sha256']??null)!==$sha||!is_array($r['pages']??null)||count($r['pages'])!==$count||!array_is_list($r['pages'])||!array_filter($r['pages'],fn($v)=>is_string($v)&&trim($v)!==''))continue;
                $pages=$r['pages'];$observed=range(1,$count);break;
            }catch(\Throwable){ /* Native stored evidence remains the read-only fallback. */ }
        }
        if($pages===null){
            $basis='VERIFIED_RETAINED_STRUCTURAL_OBSERVATIONS';
            $retained=self::retainedPages($jobs->streamStructuralSnapshot($jobRoot,$job,$snapshot),$count,(int)$snapshot['completed_pages']);
            $pages=$retained['pages'];$observed=$retained['observed_pages'];
        }
        if(!hash_equals($sha,hash_file('sha256',$path)))throw new RuntimeException('ARCHIVE_TEXT_BINDING_HOLD');
        $jobs->independentReceipt($root,$id);
        return ['archive_id'=>$id,'sha256'=>$sha,'pages'=>$pages,'observed_pages'=>$observed,
            'text_basis'=>$basis,'document_id'=>$snapshot['document_id']??null];
    }
}
