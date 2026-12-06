<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use App\Services\Pi\Development\PdfCoordinateEvidence;
use App\Services\Pi\Development\NativeRasterPlanningEvidence;

$sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
$rasterSha='77FB834241951D9DF4750380C750F72D2CF0EEA9AD5EB561197017391C757929';
$dir=getenv('PI_DLH_INPUT');
if(!is_string($dir)||!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('INPUT_DIRECTORY_HOLD');
$file=$dir.'/DLH-RENSTRA.pdf';
if(!is_file($file)||is_link($file)||strtoupper(hash_file('sha256',$file))!==$sha)throw new RuntimeException('SOURCE_PIN_HOLD');
$receipts=iterator_to_array((new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition)->pdfPages('DLH-RENSTRA',$file,$sha,124,101,101,0,[],false,false,[101]),false);
if(count($receipts)!==1||($receipts[0]['native_table']['state']??null)!=='POSITION_CANDIDATE'||($receipts[0]['native_table']['ocr_used']??null)!==false){
 echo json_encode(['state'=>'INTEGRATED_NATIVE_TABLE_HOLD','page_receipt_state'=>$receipts[0]['state']??null,'table_reason'=>$receipts[0]['native_table']['reason']??null],JSON_THROW_ON_ERROR)."\n";exit(3);
}
$table=$receipts[0]['native_table'];$native=$table['native'];$grid=$table['grid'];$frame=$table['frame'];$r=$table['result'];
if($frame['raster_sha256']!==$rasterSha||$receipts[0]['native_word_count']!==$r['word_count'])throw new RuntimeException('INTEGRATED_SOURCE_FRAME_HOLD');
// Frozen independent visual reference from exact retained raster, before
// engine execution. Not used by the adapter, header recognition or mapping.
$expected=[];
foreach(['2.11.11.2.01.0004'=>['Kelompok','45'],'2.11.11.2.01.0008'=>['Dokumen','1'],'2.11.11.2.01.0011'=>['Dokumen','1']] as $code=>[$unit,$raw])
 for($year=2026;$year<=2030;$year++)$expected[$code.'|'.$year]=[$unit,$raw];
$actual=[];$duplicate=false;
foreach($r['semantic']['relations'] as $v){
 $key=$v['code'].'|'.$v['year'];
 if(isset($actual[$key]))$duplicate=true;
 $actual[$key]=[$v['unit_raw'],$v['raw']];
}
$exact=0;foreach($expected as $key=>$v)if(($actual[$key]??null)===$v)$exact++;
$passed=!$duplicate&&count($actual)===count($expected)&&$exact===count($expected)&&$r['columns']===15&&$r['rows']===12&&$r['physical_cells']===143;
$receipt=['schema'=>'PI_DLH_NATIVE_RASTER_TARGET_QUALIFICATION_V1','source_sha256'=>$sha,'raster_sha256'=>$rasterSha,'page'=>101,
 'grid'=>['rows'=>$r['rows'],'columns'=>$r['columns'],'physical_cells'=>$r['physical_cells']],
 'word_count'=>$r['word_count'],'mapped_words'=>$r['mapped_words'],'held_words'=>$r['held_words'],
 'expected'=>count($expected),'actual'=>count($actual),'exact'=>$exact,'duplicate'=>$duplicate,
 'relations'=>$r['semantic']['relations'],'semantic_state'=>$r['semantic']['state'],'semantic_reason'=>$r['semantic']['reason'],
 'state'=>$passed?'SELECTED_LITERAL_TARGET_SCOPE_PASS':'SELECTED_LITERAL_TARGET_SCOPE_HOLD',
 'route'=>'UNIVERSAL_NATIVE_DOCUMENT_ACQUISITION_PDF_PAGES','ocr_used'=>false,
 'document_stage'=>'UNVERIFIED_PUBLIC_COPY','period_scope_note'=>'Table2026-2030 vs cover2025-2029; literal table year only',
 'numeric_admission'=>0,'legal_harmonization'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
foreach(['native-grid-receipt.json'=>$receipt,'native-grid-inventory.json'=>['native'=>$native,'frame'=>$frame,'grid'=>$grid,'result'=>$r]] as $name=>$value){
 $out=__DIR__.'/'.$name;$raw=json_encode($value,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
 if(file_exists($out)||is_link($out)||file_put_contents($out,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('RECEIPT_WRITE_HOLD');
}
echo json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
if(!$passed)exit(3);
