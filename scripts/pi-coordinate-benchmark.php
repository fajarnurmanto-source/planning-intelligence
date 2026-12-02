<?php
declare(strict_types=1);

use App\Services\Pi\Development\PdfCoordinateEvidence;
use App\Services\Pi\Development\PdfNumberedTableGeometry;

require dirname(__DIR__).'/laravel/vendor/autoload.php';
if($argc!==4){fwrite(STDERR,"Usage: php scripts/pi-coordinate-benchmark.php <pdf> <sha256> <physical-pages>\n");exit(2);}
try{
    $sha=strtoupper($argv[2]);$pages=filter_var($argv[3],FILTER_VALIDATE_INT);
    if($pages===false||$pages<1)throw new RuntimeException('PI_BENCHMARK_PAGE_COUNT_HOLD');
    $g=(new PdfCoordinateEvidence)->read($argv[1],$sha,$pages);
    if($g['state']!=='CANDIDATE_ONLY'){
        echo json_encode($g,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;exit(3);
    }
    $r=(new PdfNumberedTableGeometry)->reconstruct($g);
    $summary=[];$money=[];
    foreach($r['pages'] as $p){
        $summary[]=['page'=>$p['page'],'state'=>$p['state'],'reason'=>$p['reason'],'mapped_words'=>$p['mapped_words'],'held_words'=>$p['held_words'],'code_anchored_bands'=>count($p['bands'])];
        foreach($p['bands'] as $band)foreach($band['cells'] as $cell){
            if(!in_array($cell['column'],[9,16],true)||!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$cell['text']))continue;
            $money[]=['page'=>$p['page'],'code'=>$band['code'],'column'=>$cell['column'],'raw'=>$cell['text'],'word_ids'=>$cell['word_ids']];
        }
    }
    $receipt=['schema'=>'PI_COORDINATE_BENCHMARK_V1','source_sha256'=>$sha,'physical_pages'=>$pages,'engine'=>$g['engine'],
        'attempts'=>$g['attempts'],'word_count'=>$r['word_count'],'mapped_words'=>$r['mapped_words'],'held_words'=>$r['held_words'],
        'candidate_money_cells'=>count($money),'money_candidates'=>$money,'page_summary'=>$summary,'semantic_accuracy'=>'NOT_ASSESSED',
        'numeric_admission'=>0,'production_admission'=>'DENIED','qualification'=>'POSITION_CANDIDATES_ONLY'];
    echo json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
