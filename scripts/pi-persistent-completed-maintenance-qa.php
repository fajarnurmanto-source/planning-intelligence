<?php
declare(strict_types=1);
// CI-only maintenance acceptance on actual retained, already-indexed public PDF.
// Deliberately damage only one rebuildable index inside isolated runner storage.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||getenv('DB_CONNECTION')!=='sqlite'||getenv('PI_PERSISTENT_CATALOGUE')!=='true')exit(2);
$temp=realpath((string)getenv('RUNNER_TEMP'));$db=realpath((string)getenv('DB_DATABASE'));
if(!$temp||!$db||!str_starts_with($db,$temp.DIRECTORY_SEPARATOR))exit(2);
require dirname(__DIR__).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__).'/laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$storage=realpath((string)config('filesystems.disks.local.root'));
if(!$app->environment('testing')||!$storage||!str_starts_with($storage,$temp.DIRECTORY_SEPARATOR)
    ||realpath((string)config('database.connections.sqlite.database'))!==$db)exit(2);
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$receipt=json_decode(file_get_contents($temp.'/persistent-workspace-http.json'),true,32,JSON_THROW_ON_ERROR);
check($receipt['state']==='PASS'&&$receipt['pages']===124,'HTTP_RECEIPT');
$reader=new \App\Services\Pi\Development\DocumentEvidenceReplay;
$jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
$worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
$root=$reader->tenantArchiveRoot('ID-DIY-YOG');$job=$receipt['job_id'];$dir=$root.'/.pdf-job-'.$job;
$snapshot=$jobs->structuralSnapshot($root,$job);
check($snapshot['source_sha256']==='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD'
    &&$snapshot['document_id']==='QA-RENSTRA-FULL-SHARDED'&&$snapshot['completed_pages']===124,'SOURCE_SCOPE');
$quota=536870912;
$archive=$reader->withArchiveCapacity($root,$quota,80,0,fn(callable $reserve)=>$jobs->advance($root,$job,$reserve));
$bundle=$archive['bundle_id'];unset($archive);
$manifest=$root.'/'.$bundle.'/bundle.json';$archiveHash=hash_file('sha256',$manifest);
$completeHash=hash_file('sha256',$dir.'/complete.json');
$before=[];
foreach($snapshot['segments'] as $segment){
    $start=$segment['start'];
    foreach(['batch-'.$start.'.json','catalogue-v1-'.$start.'/manifest.json','catalogue-v1-'.$start.'/index.sqlite'] as $name)
        $before[$name]=hash_file('sha256',$dir.'/'.$name);
}
$path=$dir.'/catalogue-maintenance.json';
$read=static fn()=>json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
check($worker->tick($root,$quota,80)&&$read()['state']==='HEALTHY','INITIAL_HEALTH');
check(!(new \App\Services\Pi\Development\UnifiedPdfWorker)->tick($root,$quota,80),'DURABLE_COOLDOWN');
$start=end($snapshot['segments'])['start'];
$relative='catalogue-v1-'.$start.'/index.sqlite';$index=$dir.'/'.$relative;
check(!is_link($index)&&is_file($index)&&str_starts_with(realpath($index),$storage.DIRECTORY_SEPARATOR),'DERIVED_FILE_SCOPE');
file_put_contents($index,' ',FILE_APPEND);
$damaged=hash_file('sha256',$index);
try{$jobs->searchCatalogueSnapshot($root,$job,$snapshot,'lingkungan hidup',12);throw new RuntimeException('CORRUPTION_ACCEPTED');}
catch(RuntimeException $e){check($e->getMessage()==='PI_PERSISTENT_CATALOGUE_HOLD','CORRUPTION_HOLD');}
// Advance only the scheduler hint in this fixture; no evidence or identity change.
$r=$read();$r['next_check_at']=0;file_put_contents($path,json_encode($r,JSON_THROW_ON_ERROR));
$t=microtime(true);
check((new \App\Services\Pi\Development\UnifiedPdfWorker)->tick($root,$quota,80),'REPAIR_TICK');
$seconds=microtime(true)-$t;
check($read()['state']==='PROGRESS'&&$read()['repaired_segments']===1,'REPAIR_RECEIPT');
$copies=glob($dir.'/.catalogue-damaged-'.$start.'-*.sqlite');
check(count($copies)===1&&hash_file('sha256',$copies[0])===$damaged,'DAMAGED_BYTES');
check($worker->tick($root,$quota,80)&&$read()['state']==='HEALTHY','POST_REPAIR_HEALTH');
check(!$worker->tick($root,$quota,80),'POST_REPAIR_COOLDOWN');
foreach($before as $name=>$sha)check(hash_file('sha256',$dir.'/'.$name)===$sha,'RETAINED_BYTES_CHANGED');
check(hash_file('sha256',$manifest)===$archiveHash&&hash_file('sha256',$dir.'/complete.json')===$completeHash,'ARCHIVE_CHANGED');
check($reader->inspectDocument($root,$bundle,true)['state']==='RETAINED_OBSERVATION_REPLAY_MATCH','REPLAY');
$search=$jobs->searchCatalogueSnapshot($root,$job,$snapshot,'lingkungan hidup',12);
check($search['index_basis']==='VERIFIED_PERSISTENT_SEGMENTS'&&$search['match_count']===432,'POST_REPAIR_SEARCH');
check($worker->status($root,$job)['worker']['state']==='COMPLETE','COMPLETED_STATE');
$out=['state'=>'PASS','scope'=>'actual retained 124-page observations, published archive, completed worker repair, no fresh inference',
    'bundle_id'=>$bundle,'pages'=>124,'segments'=>count($snapshot['segments']),'repaired_start'=>$start,'repair_seconds'=>round($seconds,3),
    'retained_files_exact'=>count($before),'archive_unchanged'=>true,'complete_marker_unchanged'=>true,
    'damaged_bytes_retained'=>true,'durable_cooldown'=>true,'replay'=>'PASS','search_matches'=>432,'numeric_admission'=>0,'production_admission'=>'DENIED'];
// Candidate publication binds existing files without replacing the archive.
$publication=$reader->withArchiveCapacity($root,$quota,80,0,fn(callable $reserve)=>$jobs->publishSegmentedCandidate($root,$job,$reserve));
$replayed=(new \App\Services\Pi\Development\UnifiedPdfJob)->inspectSegmentedCandidate($root,$job,true);
check($publication['publication_sha256']===$replayed['publication_sha256']
    &&$replayed['replay_state']==='EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH','PUBLICATION_REPLAY');
check($replayed['catalogue_receipt']['stream_sha256']===$receipt['export_digest']
    &&$replayed['catalogue_receipt']['counts']['planning']===580
    &&$replayed['catalogue_receipt']['counts']['table_holds']===1,'PUBLICATION_PARITY');
check(hash_file('sha256',$manifest)===$archiveHash&&hash_file('sha256',$dir.'/complete.json')===$completeHash,'PUBLICATION_ARCHIVE_CHANGED');
foreach($before as $name=>$sha)check(hash_file('sha256',$dir.'/'.$name)===$sha,'PUBLICATION_BACKING_CHANGED');
$out['segmented_publication']=['state'=>'PASS_CANDIDATE','publication_sha256'=>$replayed['publication_sha256'],
    'pages'=>124,'segments'=>count($replayed['index_pins']),'counts'=>$replayed['catalogue_receipt']['counts'],
    'stream_bytes'=>$replayed['catalogue_receipt']['stream_bytes'],'manifest_bytes'=>filesize($dir.'/segmented-publication-v1.json'),
    'replay'=>$replayed['replay_state'],'legacy_archive_unchanged'=>true];
echo 'PI_REAL_SEGMENTED_PUBLICATION='.json_encode($out['segmented_publication'],JSON_THROW_ON_ERROR).PHP_EOL;
// Independent archive acceptance reuses actual retained observations; no new inference.
$independent=$reader->withArchiveCapacity($root,$quota,80,0,fn(callable $reserve)=>$jobs->publishIndependentArchive($root,$job,$reserve));
$id=$independent['archive_id'];
check($independent['catalogue_receipt']===$replayed['catalogue_receipt'],'INDEPENDENT_PUBLICATION_PARITY');
$backup=$temp.'/independent-segmented-backup';$restore=$temp.'/independent-segmented-restore';
check(mkdir($backup,0700)&&mkdir($restore,0700),'INDEPENDENT_COPY_ROOTS');
$hidden=$root.'/.retained-job-for-independent-qa';
check(rename($dir,$hidden),'INDEPENDENT_HIDE_LIVE_JOB');
try{
    $opened=$jobs->inspectIndependentArchive($root,$id,true);
    check($opened['catalogue_receipt']===$replayed['catalogue_receipt'],'INDEPENDENT_REOPEN');
    $b=$reader->withArchiveCapacity($backup,$quota,80,0,fn(callable $reserve)=>$jobs->copyIndependentArchive($root,$backup,$id,$reserve));
    $restored=$reader->withArchiveCapacity($restore,$quota,80,0,fn(callable $reserve)=>$jobs->copyIndependentArchive($backup,$restore,$id,$reserve));
    check($b['archive_id']===$id&&$restored['archive_id']===$id,'INDEPENDENT_COPY_ID');
    $result=$jobs->searchIndependentArchive($restore,$id,'lingkungan hidup',12);
    check($result['match_count']===432&&$result['records']===$search['records'],'INDEPENDENT_SEARCH_PARITY');
    $digest=hash_init('sha256');$bytes=0;
    foreach($jobs->streamIndependentArchive($restore,$id) as $line){hash_update($digest,$line);$bytes+=strlen($line);}
    check(strtoupper(hash_final($digest))===$replayed['catalogue_receipt']['export_sha256']
        &&$bytes===$replayed['catalogue_receipt']['stream_bytes'],'INDEPENDENT_STREAM_PARITY');
}finally{check(rename($hidden,$dir),'INDEPENDENT_RESTORE_FIXTURE_JOB');}
foreach($before as $name=>$sha)check(hash_file('sha256',$dir.'/'.$name)===$sha,'INDEPENDENT_BACKING_CHANGED');
check(hash_file('sha256',$manifest)===$archiveHash&&hash_file('sha256',$dir.'/complete.json')===$completeHash,'INDEPENDENT_LEGACY_CHANGED');
$out['independent_archive']=['state'=>'PASS_ACTUAL_RETAINED_CANDIDATE','archive_id'=>$id,'backing_files'=>count($opened['files']),
    'backing_bytes'=>array_sum(array_column($opened['files'],'bytes')),'search_matches'=>$result['match_count'],
    'stream_bytes'=>$bytes,'replay'=>$opened['replay_state'],'backup_restore_exact'=>true,'live_job_absent_during_test'=>true,
    'legacy_unchanged'=>true,'numeric_admission'=>0,'production_admission'=>'DENIED'];
echo 'PI_REAL_INDEPENDENT_SEGMENTED_ARCHIVE='.json_encode($out['independent_archive'],JSON_THROW_ON_ERROR).PHP_EOL;
// Independent sparse production path over actual retained engine observations.
$sparseRoot=$temp.'/actual-sparse-selected';check(mkdir($sparseRoot,0700),'SPARSE_ROOT');
$selected=[101,112];$sha=$snapshot['source_sha256'];$source=$dir.'/source.pdf';
$sparseJob=$reader->withArchiveCapacity($sparseRoot,$quota,80,0,fn($reserve)=>$jobs->start($sparseRoot,$source,'QA-RENSTRA-SPARSE',$sha,124,$reserve,true,$selected))['job_id'];
$observations=[];
foreach($snapshot['segments'] as $segment){
    if(!array_filter($selected,static fn($p)=>$p>=$segment['start']&&$p<=$segment['end']))continue;
    $batch=json_decode(file_get_contents($dir.'/batch-'.$segment['start'].'.json'),true,96,JSON_THROW_ON_ERROR);
    foreach($batch['pages'] as $p)if(in_array($p['page'],$selected,true)){
        $o=$batch;$o['selected_pages']=[$p['page']];$o['pages']=[$p];$observations[$p['page']]=$o;
    }
}
check(array_keys($observations)===$selected,'SPARSE_RETAINED_SCOPE');
$expectedCounts=['fragments'=>0,'tables'=>0,'table_holds'=>0,'planning'=>0,'fiscal'=>0,'performance'=>0,'nomenclature'=>0];
foreach($observations as $page=>$o){
    $engine=new \App\Services\Pi\Development\UnifiedPdfEvidence;
    $catalogue=$engine->catalogue('QA-RENSTRA-SPARSE',$o);$domain=$engine->domain($catalogue,2);
    $expectedCounts['fragments']+=$catalogue['fragment_count'];$expectedCounts['tables']+=count($catalogue['coverage']['tables']);
    $expectedCounts['table_holds']+=count($catalogue['coverage']['table_holds']??[]);
    foreach(['planning','fiscal','performance','nomenclature'] as $k)$expectedCounts[$k]+=count($domain[$k]);
    $reader->withArchiveCapacity($sparseRoot,$quota,80,0,fn($reserve)=>$jobs->advance($sparseRoot,$sparseJob,$reserve,$o));
    $reader->withArchiveCapacity($sparseRoot,$quota,80,0,fn($reserve)=>$jobs->advancePersistentCatalogue($sparseRoot,$sparseJob,$reserve));
}
$worker->request($sparseRoot,$sparseJob,'RUN');check($worker->tick($sparseRoot,$quota,80),'SPARSE_WORKER');
$sr=$jobs->completedReceipt($sparseRoot,$sparseJob);
check($sr['selected_pages']===$selected&&$sr['completed_pages']===2&&$sr['physical_pages']===124
    &&$sr['complete_selected_scope']&&!$sr['complete_document_scope']&&$sr['counts']===$expectedCounts,'SPARSE_RECEIPT');
check($expectedCounts['table_holds']===1&&$expectedCounts['planning']>0,'SPARSE_REAL_COUNTS');
$sa=$sr['bundle_id'];$sp=$sparseRoot.'/.pdf-job-'.$sparseJob;
check(rename($sp,$sparseRoot.'/.retained-sparse-job'),'SPARSE_HIDE');
$rr=$jobs->independentReceipt($sparseRoot,$sa,true);
check($rr['replay_state']==='EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH','SPARSE_REPLAY');
[$ar,$aj,$ss]=$jobs->independentContext($sparseRoot,$sa);
$coverage=(new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue)->workspaceCoverage($ar,$aj,$ss);
check($coverage['table_hold_count']===1&&$coverage['table_holds'][0]['page']===112,'SPARSE_HOLD');
$searchSparse=$jobs->searchIndependentArchive($sparseRoot,$sa,'lingkungan hidup',100);
foreach($searchSparse['records'] as $record)check(in_array($record['metadata']['page'],$selected,true),'SPARSE_LOCATOR');
check($searchSparse['complete_document_scope']===false,'SPARSE_NO_FULL_CLAIM');
$out['sparse_archive']=['state'=>'PASS_ACTUAL_RETAINED_SELECTED','archive_id'=>$sa,'physical_pages'=>124,'selected_pages'=>$selected,
    'counts'=>$expectedCounts,'search_matches'=>$searchSparse['match_count'],'table_hold_pages'=>[112],
    'live_job_absent'=>true,'replay'=>$rr['replay_state'],'numeric_admission'=>0,'production_admission'=>'DENIED'];
echo 'PI_REAL_SPARSE_ARCHIVE='.json_encode($out['sparse_archive'],JSON_THROW_ON_ERROR).PHP_EOL;
echo 'PI_COMPLETED_INDEX_MAINTENANCE='.json_encode($out,JSON_THROW_ON_ERROR).PHP_EOL;
file_put_contents($temp.'/persistent-completed-maintenance.json',json_encode($out,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
