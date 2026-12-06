<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use App\Services\Pi\Development\PdfCoordinateEvidence;

// Independent visual QA regions from publisher page previews, inspected
// before coordinate execution. Pixel rectangles use preview dimensions,
// not native extractor results. NOT a production table reconstruction.
$refs=[
 ['id'=>'DLH-RENSTRA','sha'=>'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD','pages'=>124,'size'=>[1522,1024],
  'checks'=>[
   ['id'=>'code','page'=>101,'box'=>[92,390,239,437],'expected'=>'2.11.11.2.01.0004','mode'=>'CODE_PREFIX'],
   ['id'=>'indicator','page'=>101,'box'=>[239,437,386,516],'expected'=>'Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat (Kelompok)','mode'=>'COMPACT'],
   ['id'=>'target','page'=>101,'box'=>[456,437,518,516],'expected'=>'45','mode'=>'COMPACT'],
   ['id'=>'year_header','page'=>101,'box'=>[456,163,601,190],'expected'=>'2026','mode'=>'COMPACT'],
   ['id'=>'role_header','page'=>101,'box'=>[456,190,518,218],'expected'=>'TARGET','mode'=>'COMPACT'],
  ]],
 ['id'=>'DLH-RENJA','sha'=>'4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901','pages'=>82,'size'=>[1581,960],
  'checks'=>[
   ['id'=>'code_1','page'=>58,'box'=>[86,551,108,575],'expected'=>'2','mode'=>'COMPACT'],
   ['id'=>'code_2','page'=>58,'box'=>[108,551,136,575],'expected'=>'11','mode'=>'COMPACT'],
   ['id'=>'code_3','page'=>58,'box'=>[136,551,164,575],'expected'=>'11','mode'=>'COMPACT'],
   ['id'=>'code_4','page'=>58,'box'=>[164,551,198,575],'expected'=>'2.01','mode'=>'COMPACT'],
   ['id'=>'code_5','page'=>58,'box'=>[198,551,235,575],'expected'=>'0004','mode'=>'COMPACT'],
   ['id'=>'indicator','page'=>58,'box'=>[337,575,493,653],'expected'=>'Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat','mode'=>'COMPACT'],
   ['id'=>'target','page'=>58,'box'=>[681,575,750,653],'expected'=>'27 Kelompok','mode'=>'COMPACT'],
   ['id'=>'year_role_header','page'=>50,'box'=>[681,229,750,282],'expected'=>'Target 2026','mode'=>'COMPACT'],
   ['id'=>'header_number','page'=>50,'box'=>[681,282,750,308],'expected'=>'8','mode'=>'COMPACT'],
  ]],
];
$only=getenv('PI_DLH_ONLY');
if($only!==false&&$only!==''){
 if(!in_array($only,['DLH-RENSTRA','DLH-RENJA'],true))throw new RuntimeException('SOURCE_SCOPE_HOLD');
 $refs=array_values(array_filter($refs,static fn($r)=>$r['id']===$only));
}
$dir=getenv('PI_DLH_INPUT');
if(!is_string($dir)||!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('INPUT_DIRECTORY_HOLD');
$acq=json_decode(file_get_contents(__DIR__.'/acquisition-receipt.json'),true,64,JSON_THROW_ON_ERROR);
$normal=static fn(string $s):string=>mb_strtolower(preg_replace('/\s+/u','',trim($s))??'');
$reader=new PdfCoordinateEvidence;$results=[];
foreach($refs as $ref){
 $checks=[];$pages=[];$path=$dir.'/'.$ref['id'].'.pdf';
 try{
  $match=array_values(array_filter($acq['sources'],static fn($r)=>$r['id']===$ref['id']&&$r['state']==='ACQUIRED_QUARANTINED'&&$r['sha256']===$ref['sha']));
  if(count($match)!==1||!is_file($path)||is_link($path)||strtoupper(hash_file('sha256',$path))!==$ref['sha'])throw new RuntimeException('SOURCE_PIN_HOLD');
  foreach($ref['checks'] as $c){
   $n=$c['page'];
   if(!array_key_exists($n,$pages)){
    $r=$reader->read($path,$ref['sha'],$ref['pages'],$n,$n);
    $pages[$n]=$r['state']==='CANDIDATE_ONLY'&&count($r['pages'])===1?$r['pages'][0]:null;
   }
   $p=$pages[$n];$row=['id'=>$c['id'],'page'=>$n,'preview_box'=>$c['box'],'expected'=>$c['expected']];
   if(!$p){$checks[]=$row+['match'=>false,'state'=>'GEOMETRY_HOLD'];continue;}
   [$w,$h]=$ref['size'];[$x1,$y1,$x2,$y2]=$c['box'];
   $row+=['preview_size'=>[$w,$h],'native_size'=>[$p['width'],$p['height']]];
   if(abs($p['width']/$p['height']-$w/$h)>0.015){$checks[]=$row+['match'=>false,'state'=>'PREVIEW_ASPECT_HOLD'];continue;}
   $box=[$x1/$w*$p['width'],$y1/$h*$p['height'],$x2/$w*$p['width'],$y2/$h*$p['height']];
   $words=[];$boundary=[];
   foreach($p['words'] as $word){
    $b=$word['box'];
    // Entire containment; never select a word crossing the annotated cell.
    if($b[0]>=$box[0]&&$b[1]>=$box[1]&&$b[2]<=$box[2]&&$b[3]<=$box[3])$words[]=$word;
    elseif($b[0]<$box[2]&&$b[2]>$box[0]&&$b[1]<$box[3]&&$b[3]>$box[1])$boundary[]=$word['evidence_id'];
   }
   // Existing native line ordering, not target-aware sorting.
   $index=array_column($words,null,'evidence_id');$parts=[];$ids=[];
   foreach($p['lines'] as $line)foreach($line['word_ids'] as $id)if(isset($index[$id])){$parts[]=$index[$id]['text'];$ids[]=$id;}
   $actual=implode(' ',$parts);
   $same=$c['mode']==='CODE_PREFIX'?preg_match('/\A2\.11\.11\.2\.01\.0004(?:\s|-|$)/u',$actual)===1:$normal($actual)===$normal($c['expected']);
   $ok=$same&&count($ids)===count($words)&&count($words)>0&&!$boundary&&$p['state']==='GEOMETRY_CANDIDATE';
   $checks[]=$row+['state'=>$ok?'SELECTED_REGION_MATCH':'SELECTED_REGION_HOLD','match'=>$ok,'actual'=>mb_substr($actual,0,400),'word_ids'=>$ids,'boundary_word_ids'=>$boundary,'native_page_state'=>$p['state']];
  }
  $results[]=['id'=>$ref['id'],'sha256'=>$ref['sha'],'expected_regions'=>count($ref['checks']),'exact_regions'=>count(array_filter($checks,static fn($c)=>$c['match'])),'checks'=>$checks,'state'=>'SELECTED_REGION_QUALIFICATION_ONLY'];
 }catch(Throwable $e){
  $results[]=['id'=>$ref['id'],'sha256'=>$ref['sha'],'expected_regions'=>count($ref['checks']),'exact_regions'=>0,'checks'=>$checks,'state'=>'HOLD','reason'=>preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_HOLD'];
 }
}
$receipt=['schema'=>'PI_DLH_SELECTED_COORDINATE_QUALIFICATION_V1','reference_script_sha256'=>strtoupper(hash_file('sha256',__FILE__)),'sources'=>$results,'automatic_table_reconstruction'=>'NOT_PERFORMED','header_continuation_automatic'=>'NOT_PERFORMED','numeric_admission'=>0,'legal_harmonization'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
$raw=json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";$out=__DIR__.'/region-receipt.json';
if(file_exists($out)||is_link($out)||file_put_contents($out,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('RECEIPT_WRITE_HOLD');
echo json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
foreach($results as $r)if($r['exact_regions']!==$r['expected_regions'])exit(3);
