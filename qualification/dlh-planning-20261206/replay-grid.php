<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use App\Services\Pi\Development\NativeRasterPlanningEvidence;

// Replay the exact retained independent native/grid/frame inputs, not the
// prior candidate result. No PDF download, renderer execution or OCR.
$dir=getenv('PI_GRID_REPLAY_INPUT');
if(!is_string($dir)||!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('REPLAY_DIRECTORY_HOLD');
$pins=[
 'native-grid-inventory.json'=>'735EDF9C71D3BAF8FBAE99C66406879D88DDB4E0B27CC972F79247245CA6FC2C',
 'native-grid-receipt.json'=>'7C9060F161924880FFDF1F63959EDBB91EEB82E7D71A05CB731C10BD217F2592',
 'grid-receipt.json'=>'006B1419F2FED558D8A71B4DAFAD68B295874E75C0BA5FF8E47B9417B340C505',
 'acquisition-receipt.json'=>'7B9F1777BB596094FA40AD8CAAB9F3FC0D2DCD83A5B44A19EFF76C0026633D3F',
 'renstra-page101.png'=>'77FB834241951D9DF4750380C750F72D2CF0EEA9AD5EB561197017391C757929',
 'renstra-page101-boxes.txt'=>'2BA31DAC23D10E2756F17A834072471DCDDCD0FAD658EDD930741C79820C3AB6'
];
foreach($pins as $file=>$sha){
 $path=$dir.'/'.$file;
 if(!is_file($path)||is_link($path)||filesize($path)>8*1024*1024||strtoupper(hash_file('sha256',$path))!==$sha)throw new RuntimeException('REPLAY_INPUT_PIN_HOLD');
}
$j=json_decode(file_get_contents($dir.'/native-grid-inventory.json'),true,64,JSON_THROW_ON_ERROR);
$grid=json_decode(file_get_contents($dir.'/grid-receipt.json'),true,64,JSON_THROW_ON_ERROR);
if($j['grid']!==$grid)throw new RuntimeException('REPLAY_GRID_DRIFT_HOLD');
$original=json_decode(file_get_contents($dir.'/native-grid-receipt.json'),true,64,JSON_THROW_ON_ERROR);
$acq=json_decode(file_get_contents($dir.'/acquisition-receipt.json'),true,64,JSON_THROW_ON_ERROR);
if($original['source_sha256']!==$j['native']['source_sha256']||$acq['sources'][0]['sha256']!==$original['source_sha256']
 ||$j['frame']['raster_sha256']!==$pins['renstra-page101.png']||$original['word_count']!==283
 ||$original['mapped_words']!==275||$original['held_words']!==8||$original['exact']!==0)
 throw new RuntimeException('REPLAY_PROVENANCE_HOLD');
$r=(new NativeRasterPlanningEvidence)->reconstruct($j['native'],$grid,$j['frame']);
$expected=[];
foreach(['2.11.11.2.01.0004'=>['Kelompok','45'],'2.11.11.2.01.0008'=>['Dokumen','1'],'2.11.11.2.01.0011'=>['Dokumen','1']] as $code=>[$unit,$raw])
 for($year=2026;$year<=2030;$year++)$expected[$code.'|'.$year]=[$unit,$raw];
$actual=[];$duplicate=false;
foreach($r['semantic']['relations'] as $v){
 $key=$v['code'].'|'.$v['year'];if(isset($actual[$key]))$duplicate=true;
 $actual[$key]=[$v['unit_raw'],$v['raw']];
}
$exact=0;foreach($expected as $key=>$v)if(($actual[$key]??null)===$v)$exact++;
$pass=!$duplicate&&count($actual)===count($expected)&&$exact===count($expected)
 &&$r['columns']===15&&$r['rows']===12&&$r['physical_cells']===143
 &&$r['mapped_words']+$r['held_words']===$r['word_count']&&$r['numeric_admission']===0;
$receipt=['schema'=>'PI_DLH_NATIVE_RASTER_REPLAY_V1','original_run'=>47607579435,'original_artifact'=>15969524581,
 'input_pins'=>$pins,'source_sha256'=>$original['source_sha256'],'page'=>101,'fresh_acquisition'=>false,
 'grid'=>['rows'=>$r['rows'],'columns'=>$r['columns'],'physical_cells'=>$r['physical_cells']],
 'word_count'=>$r['word_count'],'mapped_words'=>$r['mapped_words'],'held_words'=>$r['held_words'],'edge_recoveries'=>$r['edge_recoveries'],
 'expected'=>count($expected),'actual'=>count($actual),'exact'=>$exact,'duplicate'=>$duplicate,
 'relations'=>$r['semantic']['relations'],'semantic_reason'=>$r['semantic']['reason'],
 'state'=>$pass?'SELECTED_LITERAL_TARGET_REPLAY_PASS':'SELECTED_LITERAL_TARGET_REPLAY_HOLD',
 'scope'=>'PINNED_ACTUAL_NATIVE_AND_RASTER_OBSERVATIONS_SELECTED_REFERENCE_NOT_FULL_TABLE_ACCURACY',
 'document_stage'=>'UNVERIFIED_PUBLIC_COPY','period_scope_note'=>'Table2026-2030 vs cover2025-2029; literal table year only',
 'numeric_admission'=>0,'legal_harmonization'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
$raw=json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
$out=__DIR__.'/replay-receipt.json';if(file_exists($out)||is_link($out)||file_put_contents($out,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('REPLAY_RECEIPT_WRITE_HOLD');
echo json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
if(!$pass)exit(3);
