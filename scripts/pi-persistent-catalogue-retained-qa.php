<?php
declare(strict_types=1);
// Isolated CLI acceptance on pinned actual public Renstra retained observations.
// No owner storage, no new inference, no authentication bypass in application.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||getenv('DB_CONNECTION')!=='sqlite'||getenv('PI_PERSISTENT_CATALOGUE')!=='true')exit(2);
$temp=realpath((string)getenv('RUNNER_TEMP'));$db=realpath((string)getenv('DB_DATABASE'));
if(!$temp||!$db||!str_starts_with($db,$temp.DIRECTORY_SEPARATOR))exit(2);
$source=realpath($temp.'/renstra.pdf');
$pin='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
if(!$source||!str_starts_with($source,$temp.DIRECTORY_SEPARATOR)||strtoupper(hash_file('sha256',$source))!==$pin)exit(2);
require dirname(__DIR__).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__).'/laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$storage=realpath((string)config('filesystems.disks.local.root'));
if(!$app->environment('testing')||!$storage||!str_starts_with($storage,$temp.DIRECTORY_SEPARATOR)
    ||realpath((string)config('database.connections.sqlite.database'))!==$db)exit(2);
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$reader=new \App\Services\Pi\Development\DocumentEvidenceReplay;
$root=$reader->tenantArchiveRoot('ID-DIY-YOG',false,true);
$jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
$job=$reader->withArchiveCapacity($root,536870912,80,0,fn(callable $reserve)=>
    $jobs->start($root,$source,'QA-RENSTRA-FULL-SHARDED',$pin,124,$reserve))['job_id'];
$run=static function(string $script,string $job):void{
    $p=new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/scripts/'.$script,$job],dirname(__DIR__),null,null,180);
    $p->mustRun(static function($type,$data):void{echo $data;});
};
$run('pi-unified-shard-ci-import.php',$job);
$snapshot=$jobs->structuralSnapshot($root,$job);
check($snapshot['completed_pages']===124,'SCOPE');
$run('pi-persistent-catalogue-ci-worker.php',$job);
$index=new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue;
check($index->canExport($root,$job,$snapshot),'PERSISTENT_EXPORT_UNAVAILABLE');
$read=static function(iterable $lines):array{
    $hash=hash_init('sha256');$footer=null;$count=0;
    foreach($lines as $line){$count++;hash_update($hash,$line);$footer=json_decode($line,true,96,JSON_THROW_ON_ERROR);}
    check(($footer['schema']??null)==='PI_SEGMENTED_CATALOGUE_STREAM_END_V1','FOOTER');
    return ['sha256'=>hash_final($hash),'lines'=>$count,'footer'=>$footer];
};
$actual=$read($jobs->streamCatalogueSnapshot($root,$job,$snapshot));
putenv('PI_PERSISTENT_CATALOGUE=false');
$legacy=$read($jobs->streamCatalogueSnapshot($root,$job,$snapshot));
check($actual===$legacy,'EXPORT_BYTE_PARITY');
check($actual['footer']['counts']===['fragments'=>1790,'tables'=>78,'table_holds'=>1,'planning'=>580,'fiscal'=>0,'performance'=>0,'nomenclature'=>0],'REAL_COUNTS');
$terms=['lingkungan hidup','PU','DA','2.11.11.2.01.0004','ngku','tidakditemukanxyz'];
$search=[];foreach($terms as $term){
    putenv('PI_PERSISTENT_CATALOGUE=false');
    $t=microtime(true);$a=$jobs->searchCatalogueSnapshot($root,$job,$snapshot,$term,12);$legacyMs=(microtime(true)-$t)*1000;
    putenv('PI_PERSISTENT_CATALOGUE=true');
    $t=microtime(true);$b=$jobs->searchCatalogueSnapshot($root,$job,$snapshot,$term,12);$indexMs=(microtime(true)-$t)*1000;
    check($b['index_basis']==='VERIFIED_PERSISTENT_SEGMENTS','INDEX_NOT_USED');
    check($a['records']===$b['records']&&$a['match_count']===$b['match_count'],'SEARCH_PARITY');
    $search[]=['query'=>$term,'matches'=>$b['match_count'],'legacy_ms'=>round($legacyMs,2),'index_ms'=>round($indexMs,2),'fts_segments'=>$b['fts_segments']];
}
$expected=['planning'=>[],'fiscal'=>[],'performance'=>[],'nomenclature'=>[]];
foreach($jobs->catalogueSegments($root,$job,$snapshot) as $part)
    foreach($expected as $kind=>$unused)array_push($expected[$kind],...$part['domain'][$kind]);
$domainCounts=[];
foreach($expected as $kind=>$rows){
    $offset=0;$actualRows=[];$snapshotHash=null;
    do{
        $r=$index->domainCandidates($root,$job,$snapshot,$kind,$offset,73);
        check($r!==null&&$r['match_count']===count($rows)&&$r['numeric_admission']===0,'DOMAIN_SCOPE');
        check($snapshotHash===null||$snapshotHash===$r['snapshot_sha256'],'DOMAIN_SNAPSHOT');
        $snapshotHash=$r['snapshot_sha256'];
        array_push($actualRows,...$r['records']);
        $offset=$r['next_offset'];
    }while($offset!==null);
    check($actualRows===$rows,'DOMAIN_PAGINATION_PARITY');
    $domainCounts[$kind]=count($actualRows);
}
echo 'PI_PERSISTENT_DOMAIN_PARITY='.json_encode($domainCounts,JSON_THROW_ON_ERROR).PHP_EOL;
$cover=$index->planningCoverReview($root,$job,$snapshot);
check($cover['observed_cover_pages']===[1,2,3]&&$cover['source_sha256']===$pin
    &&$cover['identity']==='NOT_ESTABLISHED'&&$cover['legal_adoption']==='NOT_ASSESSED'
    &&$cover['numeric_admission']===0&&$cover['production_admission']==='DENIED','COVER_SCOPE');
$coverFragments=[];
foreach($jobs->catalogueSegments($root,$job,$snapshot) as $part){
    foreach($part['catalogue']['records'] as $f)if(($f['metadata']['page']??0)<=3)$coverFragments[$f['locator']]=$f;
    if(max($part['catalogue']['coverage']['selected_pages'])>=3)break;
}
$coverCount=0;
foreach(['document_type','organization_label','stage_label'] as $key)foreach($cover[$key]['candidates'] as $candidate){
    $ref=$candidate['reference'];$f=$coverFragments[$ref['locator']]??null;
    check($f!==null&&$f['kind']==='pdf_engine_text'&&$f['evidence_id']===$ref['evidence_id']
        &&$f['text_sha256']===$ref['text_sha256']&&$f['metadata']['page']===$ref['page'],'COVER_REFERENCE_PIN');
    $lines=array_map(static fn($v)=>trim(preg_replace('/\h+/u',' ',$v)??''),preg_split('/\R/u',$f['text'])?:[]);
    check(in_array($ref['literal'],$lines,true),'COVER_REFERENCE_LITERAL');$coverCount++;
}
echo 'PI_REAL_COVER_REFERENCE_PARITY='.json_encode(['source_sha256'=>$pin,'observed_pages'=>$cover['observed_cover_pages'],
    'reference_count'=>$coverCount,'types'=>array_column($cover['document_type']['candidates'],'label'),
    'organizations'=>array_column($cover['organization_label']['candidates'],'label'),
    'stages'=>array_column($cover['stage_label']['candidates'],'label'),'truncated'=>$cover['truncated'],
    'identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'],JSON_THROW_ON_ERROR).PHP_EOL;
$dir=$root.'/.pdf-job-'.$job;$bytes=0;$fts=0;
foreach($snapshot['segments'] as $seg){
    $p=$dir.'/catalogue-v1-'.$seg['start'];
    $m=json_decode(file_get_contents($p.'/manifest.json'),true,64,JSON_THROW_ON_ERROR);
    $bytes+=filesize($p.'/index.sqlite');$fts+=(int)$m['fts_trigram'];
}
check($fts>0,'FTS5_NOT_AVAILABLE_IN_QUALIFICATION');
$receipt=['state'=>'PASS_EXACT_PERSISTENT_PARITY','scope'=>'actual retained 124-page observations; actual worker ticks; CLI search/export, no new inference',
    'pages'=>124,'segments'=>count($snapshot['segments']),'counts'=>$actual['footer']['counts'],'stream_sha256'=>$actual['footer']['stream_sha256'],
    'sqlite_bytes'=>$bytes,'fts_segments'=>$fts,'search'=>$search,'php_peak_allocated_bytes'=>memory_get_peak_usage(true),
    'numeric_admission'=>0,'production_admission'=>'DENIED'];
echo 'PI_PERSISTENT_RETAINED_REAL='.json_encode($receipt,JSON_THROW_ON_ERROR).PHP_EOL;
file_put_contents($temp.'/persistent-receipt.json',json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
