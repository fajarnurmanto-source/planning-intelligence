<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use App\Services\Pi\Development\DocumentEvidenceReplay;
$sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
$dir=getenv('PI_DLH_INPUT');
if(!is_string($dir)||!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('INPUT_DIRECTORY_HOLD');
$file=$dir.'/DLH-RENSTRA.pdf';
if(!is_file($file)||is_link($file)||strtoupper(hash_file('sha256',$file))!==$sha)throw new RuntimeException('SOURCE_PIN_HOLD');
$root=sys_get_temp_dir().'/pi-archive-qa-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('QA_ROOT_HOLD');
foreach(['archive','backup','restore'] as $name)if(!mkdir($root.'/'.$name,0700))throw new RuntimeException('QA_ROOT_HOLD');
$s=new DocumentEvidenceReplay;
$a=$s->withArchiveCapacity($root.'/archive',134217728,80,0,
 fn($reserve)=>$s->archiveDocument($root.'/archive',$file,'DLH-RENSTRA',$sha,124,$reserve,'PDF_NATIVE_TABLES',[100,101,102]));
$id=$a['bundle_id'];
$b=$s->withArchiveCapacity($root.'/backup',134217728,80,0,fn($reserve)=>$s->copyDocument($root.'/archive',$root.'/backup',$id,$reserve));
$c=$s->withArchiveCapacity($root.'/restore',134217728,80,0,fn($reserve)=>$s->copyDocument($root.'/backup',$root.'/restore',$id,$reserve));
$expected=[];foreach(['2.11.11.2.01.0004'=>['Kelompok','45'],'2.11.11.2.01.0008'=>['Dokumen','1'],'2.11.11.2.01.0011'=>['Dokumen','1']] as $code=>[$unit,$raw])
 for($year=2026;$year<=2030;$year++)$expected[$code.'|'.$year]=[$unit,$raw];
$view=array_values(array_filter($c['native_tables']['views'],static fn($v)=>$v['page']===101))[0]??[];
$view100=array_values(array_filter($c['native_tables']['views'],static fn($v)=>$v['page']===100))[0]??[];
$view102=array_values(array_filter($c['native_tables']['views'],static fn($v)=>$v['page']===102))[0]??[];
$reference=json_decode(file_get_contents(__DIR__.'/adjacent-visual-reference.json'),true,32,JSON_THROW_ON_ERROR);
if($reference['source_sha256']!==$sha)throw new RuntimeException('QA_REFERENCE_SOURCE_HOLD');
$expected100=[];foreach($reference['page100']['targets'] as $target)
 foreach($reference['page100']['years'] as $year)$expected100[$target['code'].'|'.$year]=[$target['unit_raw'],$target['raw']];
$actual100=[];$duplicate100=false;foreach($view100['result']['semantic']['relations']??[] as $v){
 $k=$v['code'].'|'.$v['year'];if(isset($actual100[$k]))$duplicate100=true;$actual100[$k]=[$v['unit_raw'],$v['raw']];
}
$exact100=0;foreach($expected100 as $key=>$value)if(($actual100[$key]??null)===$value)$exact100++;
$rel=$view['result']['semantic']['relations']??[];$actual=[];$duplicate=false;
foreach($rel as $v){$k=$v['code'].'|'.$v['year'];if(isset($actual[$k]))$duplicate=true;$actual[$k]=[$v['unit_raw'],$v['raw']];}
$exact=0;foreach($expected as $k=>$v)if(($actual[$k]??null)===$v)$exact++;
$pass=$exact===15&&count($actual)===15&&!$duplicate&&$a['fragment_count']===8250
 &&$exact100===15&&count($actual100)===15&&!$duplicate100
 &&($view100['result']['grid_coverage']??null)==='OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD'
 &&($view102['result']['grid_coverage']??null)==='OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD'
 &&($view102['result']['columns']??null)===6&&empty($view102['result']['semantic']['relations'])
 &&$a['source_policy']['classification']==='PUBLIC_OFFICIAL_INTERNAL_USE'&&$a['source_policy']['manual_rights_review_required_for_internal_use']===false
 &&$view['state']==='RETAINED_OBSERVATION_REPLAY_MATCH'&&$a['native_tables']===$b['native_tables']&&$b['native_tables']===$c['native_tables']
 &&$a['bundle_id']===$b['bundle_id']&&$b['bundle_id']===$c['bundle_id']&&$a['catalogue']===$c['catalogue']
 &&strtoupper(hash_file('sha256',$root.'/restore/'.$id.'/source.pdf'))===$sha;
if(!$pass)throw new RuntimeException('QA_ARCHIVE_SELECTED_SCOPE_HOLD');
$path=$root.'/restore/'.$id.'/bundle.json';$raw=file_get_contents($path);
file_put_contents($path,$raw.' ');
$tamper=false;try{$s->inspectDocument($root.'/restore',$id);}catch(RuntimeException $e){$tamper=$e->getMessage()==='PI_ARCHIVE_HASH_HOLD';}
if(!$tamper)throw new RuntimeException('QA_TAMPER_HOLD');
$receipt=['schema'=>'PI_DLH_ARCHIVE_NATIVE_TABLE_QUALIFICATION_V1','source_sha256'=>$sha,'bundle_id'=>$id,
 'lexical_fragments'=>$a['fragment_count'],'selected_exact'=>$exact,'selected_expected'=>15,'duplicate'=>$duplicate,
 'page100'=>['selected_exact'=>$exact100,'selected_expected'=>count($expected100),'duplicate'=>$duplicate100,
     'grid_coverage'=>$view100['result']['grid_coverage'],'mapped_words'=>$view100['result']['mapped_words'],
     'held_words'=>$view100['result']['held_words'],'remainder'=>'UNQUALIFIED','numeric_admission'=>0],
 'page102'=>['state'=>'POSITION_CANDIDATE_DIFFERENT_TABLE_NOT_TARGET_CONTINUATION',
     'columns'=>$view102['result']['columns'],'rows'=>$view102['result']['rows'],
     'grid_coverage'=>$view102['result']['grid_coverage'],'mapped_words'=>$view102['result']['mapped_words'],
     'held_words'=>$view102['result']['held_words'],'semantic_admission'=>'NONE','remainder'=>'UNQUALIFIED'],
 'source_policy'=>$a['source_policy'],'native_table_replay'=>'MATCH_ARCHIVE_BACKUP_RESTORE','original_bytes'=>'HASH_MATCH',
 'tamper'=>'HOLD','logical_bytes'=>$a['capacity']['logical_bytes'],'fresh_full_catalogue_replay'=>'NOT_RUN',
 'independent_physical_backup'=>'NOT_ASSESSED','owner_runtime'=>'NOT_RUN','numeric_admission'=>0,'production_admission'=>'DENIED'];
// Independent adjacent-page diagnostic, not a ground-truth continuation claim.
$adjacent=['state'=>'NOT_RUN','pages'=>[100,101,102],'attempts'=>[],'independent_reference'=>'NOT_ESTABLISHED'];
try{
    // Retain bounded QA previews and native coordinates for independent inspection.
    // Reuse this exact already-acquired original and the maintained isolated renderer.
    $review=__DIR__.'/adjacent-review';
    if(file_exists($review)||is_link($review)||!mkdir($review,0700))throw new RuntimeException('QA_REVIEW_PATH_HOLD');
    $inventory=(new \App\Services\Pi\Development\PdfCoordinateEvidence)->read($file,$sha,124,100,102);
    $preview=[];
    foreach([100,101,102] as $page){
        $p=new \Symfony\Component\Process\Process(['pdftoppm','-f',(string)$page,'-l',(string)$page,'-scale-to','1600','-singlefile','-png',$file]);
        $p->setTimeout(45);$p->mustRun();$raw=$p->getOutput();
        if(strlen($raw)>4000000||!str_starts_with($raw,"\x89PNG\r\n\x1a\n"))throw new RuntimeException('QA_REVIEW_RASTER_HOLD');
        $name='page'.$page.'.png';
        if(file_put_contents($review.'/'.$name,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('QA_REVIEW_WRITE_HOLD');
        $preview[]=['page'=>$page,'file'=>$name,'sha256'=>strtoupper(hash('sha256',$raw))];
    }
    if(strtoupper(hash_file('sha256',$file))!==$sha)throw new RuntimeException('QA_REVIEW_SOURCE_DRIFT_HOLD');
    $reviewReceipt=['source_sha256'=>$sha,'physical_pages'=>124,'previews'=>$preview,'native'=>$inventory,
        'scope'=>'ACTUAL_ADJACENT_PAGE_REVIEW_NOT_INDEPENDENT_REFERENCE','numeric_admission'=>0,'production_admission'=>'DENIED'];
    file_put_contents($review.'/inventory.json',json_encode($reviewReceipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),LOCK_EX);
    $views=iterator_to_array((new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition)
        ->pdfPages('DLH-RENSTRA',$file,$sha,124,100,102,0,[],false,false,[100,101,102]),false);
    $tables=[];foreach($views as $v){
        $table=$v['native_table']??[];
        file_put_contents($review.'/table'.$v['page'].'.json',json_encode($table,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),LOCK_EX);
        $adjacent['attempts'][]=['page'=>$v['page'],'state'=>$table['state']??'HOLD','reason'=>$table['reason']??null,
            'rows'=>$table['result']['rows']??null,'columns'=>$table['result']['columns']??null];
        if(isset($table['native'],$table['grid'],$table['frame'],$table['result']))$tables[$v['page']]=$table;
    }
    $adjacent['pairs']=[];
    foreach([100,101] as $p){
        if(!isset($tables[$p],$tables[$p+1])){
            $adjacent['pairs'][]=['pages'=>[$p,$p+1],'state'=>'HOLD','reason'=>'PAGE_GRID_NOT_QUALIFIED'];continue;
        }
        $l=$tables[$p];$r=$tables[$p+1];
        $v=(new \App\Services\Pi\Development\NativeRasterPlanningEvidence)->crossPageTargets(
            $l['native'],$l['grid'],$l['frame'],$r['native'],$r['grid'],$r['frame']);
        $adjacent['pairs'][]=['pages'=>[$p,$p+1],'state'=>$v['state'],'reason'=>$v['reason']??null,
            'relations'=>$v['relations'],'independent_reference'=>'NOT_ESTABLISHED'];
    }
    $adjacent['state']='ACTUAL_ADJACENT_PAGE_DIAGNOSTIC_NOT_SEMANTIC_ACCEPTANCE';
}catch(Throwable $e){
    $adjacent['state']='ACTUAL_ADJACENT_PAGE_HOLD';
    $adjacent['reason']=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_HOLD';
}
$receipt['adjacent_page_diagnostic']=$adjacent;
$out=__DIR__.'/archive-native-receipt.json';$bytes=json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
if(file_exists($out)||is_link($out)||file_put_contents($out,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('QA_RECEIPT_HOLD');
echo json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
