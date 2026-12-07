<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use App\Services\Pi\Development\PdfCoordinateEvidence;
use App\Services\Pi\Development\PdfVectorGridEvidence;
use App\Services\Pi\Development\PdfVectorTableGeometry;

$dir=getenv('PI_DLH_INPUT');
if(!is_string($dir)||!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('INPUT_DIRECTORY_HOLD');
$sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
$file=$dir.'/DLH-RENSTRA.pdf';
if(!is_file($file)||is_link($file)||strtoupper(hash_file('sha256',$file))!==$sha)throw new RuntimeException('SOURCE_PIN_HOLD');
$acq=json_decode(file_get_contents(__DIR__.'/acquisition-receipt.json'),true,64,JSON_THROW_ON_ERROR);
$match=array_values(array_filter($acq['sources'],static fn($r)=>$r['id']==='DLH-RENSTRA'&&$r['state']==='ACQUIRED_QUARANTINED'&&$r['sha256']===$sha&&($r['internal_use_policy']??null)==='PUBLIC_OFFICIAL_INTERNAL_USE'));
if(count($match)!==1)throw new RuntimeException('ACQUISITION_RECEIPT_HOLD');
$png=__DIR__.'/renstra-page101.png';$info=__DIR__.'/renstra-page101-boxes.txt';
if(!is_file($png)||is_link($png)||filesize($png)>8*1024*1024||!is_file($info)||is_link($info)||filesize($info)>65536)throw new RuntimeException('RENDER_ARTIFACT_HOLD');
$size=getimagesize($png);
if(!$size||$size[2]!==IMAGETYPE_PNG||$size[0]<1||$size[1]<1||max($size[0],$size[1])>1600)throw new RuntimeException('RENDER_SIZE_HOLD');
$r=(new PdfCoordinateEvidence)->read($file,$sha,124,101,101);
$page=$r['pages'][0]??null;
if($r['state']!=='CANDIDATE_ONLY'||count($r['pages'])!==1||$page['page']!==101)throw new RuntimeException('NATIVE_PAGE_HOLD');
$delta=abs($size[0]/$size[1]-$page['width']/$page['height']);
$grid=(new PdfVectorGridEvidence)->readPage($file,$sha,$page);
$position=(new PdfVectorTableGeometry)->reconstruct($page,$grid);
$receipt=['schema'=>'PI_DLH_NATIVE_FRAME_AND_VECTOR_DIAGNOSTIC_V1','source_sha256'=>$sha,'page'=>101,
 'render'=>['size'=>[$size[0],$size[1]],'sha256'=>strtoupper(hash_file('sha256',$png)),'box_receipt_sha256'=>strtoupper(hash_file('sha256',$info))],
 'native'=>['size'=>[$page['width'],$page['height']],'state'=>$page['state'],'word_count'=>count($page['words']),'aspect_delta'=>$delta,'frame_state'=>$delta<=0.015?'NATIVE_RENDER_ASPECT_MATCH':'NATIVE_RENDER_ASPECT_HOLD'],
 'vector'=>['state'=>$grid['state'],'rectangles'=>count($grid['rectangles']),'attempts'=>$grid['attempts']??[]],
 'existing_table'=>['state'=>$position['state'],'reason'=>$position['reason']??null,'mapped_words'=>$position['mapped_words'],'held_words'=>$position['held_words']],
 'internal_use_policy'=>'PUBLIC_OFFICIAL_INTERNAL_USE','target_cell_verified'=>false,'automatic_table_reconstruction'=>'NOT_PROVEN','numeric_admission'=>0,'legal_harmonization'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
if($position['mapped_words']+$position['held_words']!==count($page['words']))throw new RuntimeException('WORD_DENOMINATOR_HOLD');
if(strtoupper(hash_file('sha256',$file))!==$sha)throw new RuntimeException('SOURCE_DRIFT_HOLD');
$raw=json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
$out=__DIR__.'/frame-receipt.json';if(file_exists($out)||is_link($out)||file_put_contents($out,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('RECEIPT_WRITE_HOLD');
echo json_encode($receipt,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
if($delta>0.015)exit(3);
