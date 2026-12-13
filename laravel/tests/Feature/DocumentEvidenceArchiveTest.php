<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
final class DocumentEvidenceArchiveTest extends TestCase
{
 use LazilyRefreshDatabase;
 private function setupArchive():void {Storage::fake('local');config(['filesystems.disks.local.root'=>Storage::disk('local')->path(''),'pi.document_evidence.enabled'=>true,'pi.document_evidence.archive_quota_bytes'=>134217728,'pi.document_evidence.backup_quota_bytes'=>134217728,'pi.document_evidence.warning_percent'=>80]);$this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));}
 // Windows fake tmpfile handles remain open after unlink and can appear delete-pending.
 // A closed upload path exercises the real move/cleanup contract on both platforms.
 private function closedUpload(string $name,string $bytes):UploadedFile {
  $path=tempnam(sys_get_temp_dir(),'pi-archive-upload-');
  if($path===false||file_put_contents($path,$bytes)!==strlen($bytes))throw new \RuntimeException('QA_UPLOAD_WRITE_HOLD');
  return new UploadedFile($path,$name,null,null,true);
 }
 public function test_incremental_routing_index_bounded_rebuild_and_new_manifest_detection():void {
  $this->setupArchive();
  $service=new \App\Services\Pi\Development\DocumentEvidenceReplay;
  $root=$service->tenantArchiveRoot('QA-INDEX',false,true);
  config(['pi.document_evidence.archive_index_enabled'=>true,'cache.stores.file.path'=>Storage::disk('local')->path('index-cache')]);
  app('cache')->forgetDriver('file');
  $put=static function(int $i)use($root):string{
   $raw=json_encode(['schema'=>'PI_DOCUMENT_ARCHIVE_QUARANTINE_V1','source_sha256'=>strtoupper(hash('sha256',(string)$i))],JSON_THROW_ON_ERROR);
   $id=strtoupper(hash('sha256',$raw));mkdir($root.DIRECTORY_SEPARATOR.$id,0700);
   file_put_contents($root.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'bundle.json',$raw);return $id;
  };
  for($i=0;$i<513;$i++)$last=$put($i);
  $read=static fn()=>iterator_to_array((new \ReflectionMethod($service,'quarantineManifests'))->invoke($service,$root));
  try{$read();self::fail('cold incomplete inventory must not be used');}
  catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_INDEX_BUILD_PENDING',$e->getMessage());}
  self::assertCount(513,$read());
  self::assertCount(513,$read());
  $extra=$put(513);self::assertCount(514,$read());
  file_put_contents($root.DIRECTORY_SEPARATOR.$extra.DIRECTORY_SEPARATOR.'bundle.json','corrupted');
  try{$read();self::fail('changed manifest must be held');}
  catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD',$e->getMessage());}
  // Restore exact fixture bytes, then actually exercise a cold rebuild.
  $raw=json_encode(['schema'=>'PI_DOCUMENT_ARCHIVE_QUARANTINE_V1','source_sha256'=>strtoupper(hash('sha256','513'))],JSON_THROW_ON_ERROR);
  file_put_contents($root.DIRECTORY_SEPARATOR.$extra.DIRECTORY_SEPARATOR.'bundle.json',$raw);
  \Illuminate\Support\Facades\Cache::store('file')->forget('pi:archive-routing-v1:'.hash('sha256',$root));
  try{$read();self::fail('evicted index must rebuild without admitting a partial inventory');}
  catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_INDEX_BUILD_PENDING',$e->getMessage());}
  self::assertCount(514,$read());
 }
 public function test_capacity_streaming_refusal_and_live_recheck_never_use_routing_cache():void {
  $this->setupArchive();$s=new \App\Services\Pi\Development\DocumentEvidenceReplay;
  $root=$s->tenantArchiveRoot('QA-CAPACITY-STREAM',false,true);
  config(['pi.document_evidence.archive_index_enabled'=>true]);
  mkdir($root.DIRECTORY_SEPARATOR.'.stage-forensic',0700);
  $file=$root.DIRECTORY_SEPARATOR.'.stage-forensic'.DIRECTORY_SEPARATOR.'original.bin';
  file_put_contents($file,str_repeat('x',1024));
  $walk=new \ReflectionMethod($s,'archiveUsage');
  try{$walk->invoke($s,$root,1023);self::fail('lower bound must reject');}
  catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_CAPACITY_LIMIT_HOLD',$e->getMessage());}
  self::assertSame(1024,$s->archiveCapacityStatus($root,1024,80)['logical_bytes']);
  try{
   $s->withArchiveCapacity($root,2048,80,0,static function($reserve)use($file):array{
    $reserve(1024);
    // Controlled out-of-band growth inside the same callback. A cached or
    // cumulative estimate would miss this; the next positive reservation
    // must see actual bytes, including forensic data.
    file_put_contents($file,str_repeat('y',1500));
    $reserve(1024);return ['unexpected'=>true];
   });self::fail('live quota recheck must reject');
  }catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_CAPACITY_LIMIT_HOLD',$e->getMessage());}
  self::assertSame(1500,$s->archiveCapacityStatus($root,2048,80)['logical_bytes']);
  self::assertSame(str_repeat('y',1500),file_get_contents($file));
  $r=$s->withArchiveCapacity($root,2048,80,0,static fn($reserve)=>['state'=>'NO_WRITE']);
  self::assertSame(1500,$r['capacity']['logical_bytes']);
 }
 public function test_shared_capacity_wait_does_not_consume_durable_retry_and_missing_completion_is_not_ready():void {
  $this->setupArchive();$s=new \App\Services\Pi\Development\DocumentEvidenceReplay;
  $tenant='QA-RECOVERY';$s->tenantArchiveRoot($tenant,false,true);
  config(['cache.stores.file.path'=>Storage::disk('local')->path('recovery-cache')]);app('cache')->forgetDriver('file');
  $key=(new \ReflectionMethod($s,'continuationKey'))->invoke($s,'qualification',$tenant,str_repeat('A',64));
  $run=new \ReflectionMethod($s,'runContinuation');$state=new \ReflectionMethod($s,'continuationState');
  $out=$run->invoke($s,$key,static function(){throw new \RuntimeException('PI_ARCHIVE_CAPACITY_LIMIT_HOLD');});
  self::assertSame('COOLDOWN',$out['state']);self::assertSame(0,$out['attempts']);self::assertFalse($out['terminal']);
  \Illuminate\Support\Facades\Cache::store('file')->forget($key);
  self::assertSame(0,$state->invoke($s,$key)['attempts']);self::assertSame('COOLDOWN',$state->invoke($s,$key)['state']);
  $other=(new \ReflectionMethod($s,'continuationKey'))->invoke($s,'qualification',$tenant,str_repeat('B',64));
  self::assertSame('TICK_OBSERVED',$run->invoke($s,$other,static fn()=>['result'=>'CONTROLLED'])['state']);
  self::assertSame('COMPLETE',$state->invoke($s,$other)['state']);
 }
 public function test_history_link_rejects_wrong_predecessor_identity_without_network():void {
  $this->setupArchive();$disk=Storage::disk('local');$catalogue=new \App\Services\Pi\Discovery\PublicationCandidateCatalogue;
  $seed='test-seed';$url='https://example.go.id/a.pdf';$item=hash('sha256','DOCUMENT'."\0".$url);
  $first=['sha256'=>str_repeat('a',64),'state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','public_source_policy'=>['classification'=>'PUBLIC_OFFICIAL_INTERNAL_USE']];
  $row=['kind'=>'DOCUMENT','url'=>$url];$old=$catalogue->persistObservation($seed,$item,$row,$first,100,$disk);
  $row['last_success']=$first+['observation_receipt_path'=>$old];
  $second=['sha256'=>str_repeat('b',64),'state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','public_source_policy'=>['classification'=>'PUBLIC_OFFICIAL_INTERNAL_USE']];
  $new=$catalogue->persistObservation($seed,$item,$row,$second,200,$disk);
  $link=$catalogue->verifiedHistoryLink($new,$seed,$item,$second['sha256'],200,$disk);
  self::assertSame($old,$link['previous']);self::assertSame($first['sha256'],$link['prior_sha256']);
  self::assertSame(100,$catalogue->verifiedHistoryLink($old,$seed,$item,$link['prior_sha256'],$link['observed_at'],$disk)['observed_at']);
  $this->expectExceptionMessage('PUBLIC_HISTORY_BINDING_HOLD');
  $catalogue->verifiedHistoryLink($old,$seed,$item,$second['sha256'],200,$disk);
 }
 private function upload(){return $this->postJson('/api/document-evidence',['file'=>$this->closedUpload('planning.csv',"Indikator,Target 2026,Satuan\nLayanan,12,orang\n"),'document_id'=>'QA-CSV']);}
 public function test_original_catalogue_persist_replay_backup_restore_and_retention_without_admission():void {
  $this->setupArchive();$a=$this->upload()->assertCreated()->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED')->assertJsonPath('minimum_retention_days',365)->assertJsonPath('source_rights','ACCOUNT_AUTHORIZED_LOCAL_PROCESSING_NOT_LEGAL_ADMISSION')->json();$id=$a['bundle_id'];
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk()->assertJsonPath('state','REPLAY_MATCH')->assertJsonCount(6,'catalogue.records');
  $this->get('/api/document-evidence/'.$id.'/original')->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
  $this->postJson('/api/document-evidence/'.$id.'/backup')->assertOk();
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  rename($root.'/'.$id,$root.'/'.$id.'-forensic');
  $this->postJson('/api/document-evidence/'.$id.'/restore')->assertOk()->assertJsonPath('bundle_id',$id);
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk();
  file_put_contents($root.'/'.$id.'/bundle.json','tampered');
  $this->getJson('/api/document-evidence/'.$id)->assertStatus(409)->assertJsonPath('code','DOCUMENT_ARCHIVE_INTEGRITY_OR_ACCESS_HOLD');
  $this->postJson('/api/document-evidence/'.$id.'/restore')->assertStatus(409); // Do not overwrite forensic evidence.
  $this->deleteJson('/api/document-evidence/'.$id)->assertStatus(405);
 }
 public function test_role_tenant_rights_and_disabled_route_fail_closed():void {
  $this->getJson('/api/document-evidence/'.str_repeat('A',64))->assertUnauthorized();$this->setupArchive();
  $id=$this->upload()->assertCreated()->json('bundle_id');
  $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));$this->upload()->assertForbidden();
  $this->getJson('/api/document-evidence/'.$id)->assertOk();$this->postJson('/api/document-evidence/'.$id.'/backup')->assertForbidden();
  $this->actingAs(User::factory()->create(['tenant_id'=>'OTHER','role'=>'institution_admin']));$this->getJson('/api/document-evidence/'.$id)->assertForbidden();
  config(['pi.tenant_id'=>'OTHER']);$this->getJson('/api/document-evidence/'.$id)->assertStatus(409);
  config(['pi.document_evidence.enabled'=>false]);$this->upload()->assertStatus(503);
 }

 public function test_archive_private_modes_and_linked_namespace_hold():void {
  if(DIRECTORY_SEPARATOR==='\\'){$this->markTestSkipped('POSIX mode and symlink control; Windows ACL is an operator gate');}
  $this->setupArchive();
  $id=$this->upload()->assertCreated()->json('bundle_id');
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  self::assertSame(0,fileperms($root)&0077);
  self::assertSame(0,fileperms($root.'/'.$id.'/source.csv')&0077);
  self::assertSame(0,fileperms($root.'/'.$id.'/bundle.json')&0077);
  $this->postJson('/api/document-evidence/'.$id.'/backup')->assertOk();
  $backup=Storage::disk('local')->path('document-evidence-backups/'.hash('sha256','ID-DIY-YOG')).'/'.$id;
  self::assertSame(0,fileperms($backup.'/source.csv')&0077);
  $namespace=dirname($root);$held=$namespace.'-forensic';
  rename($namespace,$held);
  try{
   symlink($held,$namespace);
   $this->getJson('/api/document-evidence/'.$id)->assertStatus(409);
  }finally{unlink($namespace);rename($held,$namespace);}
 }

 public function test_capacity_requires_explicit_policy_and_preserves_orphan_and_existing_evidence():void {
  $this->setupArchive();
  config(['pi.document_evidence.archive_quota_bytes'=>null]);
  $this->upload()->assertStatus(503);
  config(['pi.document_evidence.archive_quota_bytes'=>134217728]);
  $receipt=$this->upload()->assertCreated()->assertJsonPath('capacity.state','WITHIN_LIMIT')->json();
  $id=$receipt['bundle_id'];
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  $bytes=filesize($root.'/'.$id.'/source.csv')+filesize($root.'/'.$id.'/bundle.json');
  self::assertSame($bytes,$receipt['capacity']['logical_bytes']);
  mkdir($root.'/.stage-forensic',0700);
  file_put_contents($root.'/.stage-forensic/retained.bin',str_repeat('x',1024));
  config(['pi.document_evidence.archive_quota_bytes'=>$bytes+1024]);
  $this->upload()->assertStatus(503);
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk();
  self::assertSame(1024,filesize($root.'/.stage-forensic/retained.bin'));
  config(['pi.document_evidence.backup_quota_bytes'=>1]);
  $this->postJson('/api/document-evidence/'.$id.'/backup')->assertStatus(409);
  config(['pi.document_evidence.backup_quota_bytes'=>134217728,'pi.document_evidence.warning_percent'=>1]);
  $this->postJson('/api/document-evidence/'.$id.'/backup')->assertOk();
  // The archive at quota cannot restore an extra copy, and no original or
  // forensic data is removed to make space.
  rename($root.'/'.$id,$root.'/'.$id.'-forensic');
  $this->postJson('/api/document-evidence/'.$id.'/restore')->assertStatus(409);
  self::assertFileExists($root.'/'.$id.'-forensic/bundle.json');
  self::assertFileExists($root.'/.stage-forensic/retained.bin');
 }
 public function test_capacity_warning_reports_usage_without_purge():void {
  $this->setupArchive();
  $a=$this->upload()->assertCreated()->json();
  $bytes=$a['capacity']['logical_bytes'];
  config(['pi.document_evidence.backup_quota_bytes'=>$bytes,'pi.document_evidence.warning_percent'=>80]);
  $this->postJson('/api/document-evidence/'.$a['bundle_id'].'/backup')->assertOk()
    ->assertJsonPath('capacity.state','WARNING')->assertJsonPath('capacity.logical_bytes',$bytes)
    ->assertJsonPath('capacity.automatic_deletion',false);
 }

 public function test_explicit_html_table_archive_replays_original_and_reports_partial_scope():void {
  $this->setupArchive();
  $html='<!doctype html><html><body><p>Outside table</p><table><tr><th>Indikator</th><th>Target</th></tr><tr><td>Layanan</td><td>12</td></tr></table></body></html>';
  $upload=fn($scope,$name='test.html')=>$this->postJson('/api/document-evidence',[
    'file'=>$this->closedUpload($name,$html),'document_id'=>'QA-HTML',
    'local_processing_rights'=>true,'extraction_scope'=>$scope]);
  $native=$upload('NATIVE_DEFAULT')->assertCreated()->assertJsonPath('catalogue.coverage.scope','PARSED_DOM_NODES_AND_ATTRIBUTES')->json();
  $a=$upload('HTML_TABLES')->assertCreated()->assertJsonPath('extraction_scope','HTML_TABLES')
    ->assertJsonPath('catalogue.coverage.complete_document_scope',false)
    ->assertJsonPath('catalogue.coverage.non_table_content','NOT_CATALOGUED')
    ->assertJsonCount(4,'catalogue.records')->json();
  self::assertNotSame($native['bundle_id'],$a['bundle_id']);
  self::assertSame($native['source_sha256'],$a['source_sha256']);
  self::assertSame(['Indikator','Target','Layanan','12'],array_column($a['catalogue']['records'],'text'));
  $id=$a['bundle_id'];
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk()
    ->assertJsonPath('state','REPLAY_MATCH')->assertJsonPath('extraction_scope','HTML_TABLES');
  $this->postJson('/api/document-evidence/'.$id.'/backup')->assertOk();
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  rename($root.'/'.$id,$root.'/'.$id.'-forensic');
  $this->postJson('/api/document-evidence/'.$id.'/restore')->assertOk()->assertJsonPath('extraction_scope','HTML_TABLES');
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk()->assertJsonPath('state','REPLAY_MATCH');
  $upload('HTML_TABLES','test.csv')->assertStatus(422);
  // Three store requests used the real per-account minute budget.
  $upload('UNSUPPORTED')->assertStatus(429);
 }
 public function test_invalid_extraction_scope_rejected_with_fresh_rate_budget():void {
  $this->setupArchive();
  $this->postJson('/api/document-evidence',[
    'file'=>$this->closedUpload('test.html','<table><tr><td>x</td></tr></table>'),
    'document_id'=>'QA-HTML','local_processing_rights'=>true,'extraction_scope'=>'UNSUPPORTED'
  ])->assertStatus(422);
 }
 public function test_readonly_capacity_observation_counts_preserved_bytes_without_writes():void {
  $this->setupArchive();
  $a=$this->upload()->assertCreated()->json();
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  $engine=new \App\Services\Pi\Development\DocumentEvidenceReplay;
  $before=scandir($root);
  $status=$engine->archiveCapacityStatus($root,$a['capacity']['logical_bytes'],80);
  self::assertSame('WARNING',$status['state']);
  self::assertSame($a['capacity']['logical_bytes'],$status['logical_bytes']);
  self::assertSame('READ_ONLY_NON_ATOMIC_OBSERVATION',$status['observation']);
  self::assertSame('DENIED',$status['production_admission']);
  self::assertSame($before,scandir($root));
  mkdir($root.'/.stage-forensic',0700);
  file_put_contents($root.'/.stage-forensic/retained.bin','held');
  $status=$engine->archiveCapacityStatus($root,$a['capacity']['logical_bytes'],80);
  self::assertSame('OVER_LIMIT_REVIEW_REQUIRED',$status['state']);
  self::assertSame(4+$a['capacity']['logical_bytes'],$status['logical_bytes']);
  self::assertSame('held',file_get_contents($root.'/.stage-forensic/retained.bin'));
  $this->getJson('/api/document-evidence/'.$a['bundle_id'])->assertOk();
 }

 public function test_reference_request_preserves_non_pdf_archive_and_tenant_boundary():void {
  $this->setupArchive();$a=$this->upload()->assertCreated()->json();$id=$a['bundle_id'];
  $this->getJson('/api/document-evidence/'.$id.'?references=1')->assertOk()
    ->assertJsonPath('internal_table_references.state','FORMAT_SCOPE_HOLD')
    ->assertJsonCount(0,'internal_table_references.relations')
    ->assertJsonPath('internal_table_references.numeric_admission',0);
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk()->assertJsonPath('state','REPLAY_MATCH');
  $this->actingAs(User::factory()->create(['tenant_id'=>'OTHER','role'=>'institution_admin']));
  $this->getJson('/api/document-evidence/'.$id.'?references=1')->assertForbidden();
 }

 public function test_explicit_cross_document_selection_validates_limits_and_preserves_non_pdf():void {
  $this->setupArchive();$a=$this->upload()->assertCreated()->json();$id=$a['bundle_id'];
  $url='/api/document-evidence/'.$id;
  $target=str_repeat('A',64);
  $this->getJson($url.'?reference_targets[]='.$target)->assertOk()
    ->assertJsonPath('cross_document_references.state','FORMAT_SCOPE_HOLD')
    ->assertJsonCount(0,'cross_document_references.relations')
    ->assertJsonPath('cross_document_references.production_admission','DENIED');
  $this->getJson($url.'?reference_targets[]='.$id)->assertStatus(422);
  $this->getJson($url.'?reference_targets[]='.$target.'&reference_targets[]='.$target)->assertStatus(422);
  $this->getJson($url.'?reference_targets[]=../private')->assertStatus(422);
  $this->getJson($url.'?reference_targets[]='.$target.'&reference_targets[]='.str_repeat('B',64).'&reference_targets[]='.str_repeat('C',64))->assertStatus(422);
  $this->getJson($url.'?replay=1')->assertOk()->assertJsonPath('state','REPLAY_MATCH');
  $this->actingAs(User::factory()->create(['tenant_id'=>'OTHER','role'=>'institution_admin']));
  $this->getJson($url.'?reference_targets[]='.$target)->assertForbidden();
 }

 /** Synthetic already-catalogued PDF fixture, independent of installed Poppler.
  * Exercises tenant archive bytes + manifest + resolver + HTTP, not decoding. */
 private function referenceFixture(string $tenant,string $id,array $lines):string {
  $stream="BT /F1 10 Tf 24 750 Td 14 TL\n";
  foreach($lines as $line)$stream.='('.str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$line).") Tj T*\n";
  $stream.="ET\n";
  $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
   '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
   '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
   "<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream"];
  $pdf="%PDF-1.4\n";$offsets=[];
  foreach($objects as $i=>$object){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$object."\nendobj\n";}
  $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
  foreach($offsets as $n)$pdf.=sprintf("%010d 00000 n \n",$n);
  $pdf.="trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
  $sha=strtoupper(hash('sha256',$pdf));
  $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory($id,
      (new \App\Services\Pi\Development\FullDocumentInventory)->inventory(implode("\n",$lines)."\n\f",1,true)+['source_sha256'=>$sha]);
  $raw=json_encode(['schema'=>'PI_DOCUMENT_ARCHIVE_V1','source_sha256'=>$sha,'format'=>'pdf','document_id'=>$id,
      'expected_pages'=>1,'created_at'=>'2026-12-05T00:00:00Z','minimum_retention_days'=>365,
      'catalogue'=>$c,'numeric_admission'=>0,'production_admission'=>'DENIED'],
      JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
  $bundle=strtoupper(hash('sha256',$raw));
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256',$tenant));
  if(!is_dir($root))mkdir($root,0700,true);
  chmod(dirname($root),0700);
  mkdir($root.'/'.$bundle,0700);
  file_put_contents($root.'/'.$bundle.'/source.pdf',$pdf);
  file_put_contents($root.'/'.$bundle.'/bundle.json',$raw);
  chmod($root.'/'.$bundle.'/source.pdf',0600);
  chmod($root.'/'.$bundle.'/bundle.json',0600);
  return $bundle;
 }
 public function test_selected_pdf_archive_reference_binds_unique_target_and_holds_foreign_or_ambiguous_targets():void {
  $this->setupArchive();
  $source=$this->referenceFixture('ID-DIY-YOG','QA-RENJA',[
      'Rencana kerja perangkat daerah untuk pelayanan masyarakat',
      'Peraturan Daerah Kota Yogyakarta Nomor 10 Tahun 2024',
      'Rujukan eksplisit untuk penyusunan rencana pembangunan daerah']);
  $heading=['PERATURAN DAERAH KOTA YOGYAKARTA','NOMOR 10 TAHUN 2024','TENTANG','RENCANA PEMBANGUNAN DAERAH DAN PELAYANAN MASYARAKAT'];
  $target=$this->referenceFixture('ID-DIY-YOG','QA-REG',$heading);
  $duplicate=$this->referenceFixture('ID-DIY-YOG','QA-REG-REPRESENTATION',[...$heading,'Representasi kedua untuk kontrol ambiguitas']);
  $foreign=$this->referenceFixture('OTHER','QA-FOREIGN',[...$heading,'Dokumen institusi berbeda']);
  $url='/api/document-evidence/'.$source.'?reference_targets[]=';
  $this->getJson($url.$target)->assertOk()
    ->assertJsonPath('cross_document_references.state','CANDIDATES_ONLY')
    ->assertJsonCount(1,'cross_document_references.relations')
    ->assertJsonPath('cross_document_references.relations.0.state','EXPLICIT_REFERENCE_CANDIDATE')
    ->assertJsonPath('cross_document_references.relations.0.targets.0.document_id','QA-REG')
    ->assertJsonPath('cross_document_references.relations.0.relation_admission','NOT_PERFORMED')
    ->assertJsonPath('cross_document_references.numeric_admission',0);
  $this->getJson($url.$target.'&reference_targets[]='.$duplicate)->assertOk()
    ->assertJsonPath('cross_document_references.relations.0.state','MULTIPLE_TARGETS_REVIEW_REQUIRED');
  foreach([$foreign,str_repeat('F',64)] as $unavailable){
   $this->getJson($url.$unavailable)->assertOk()
    ->assertJsonPath('cross_document_references.state','REFERENCE_SCOPE_OR_TARGET_HOLD')
    ->assertJsonCount(0,'cross_document_references.relations');
  }
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  file_put_contents($root.'/'.$target.'/source.pdf','changed');
  $this->getJson($url.$target)->assertOk()
    ->assertJsonPath('cross_document_references.state','REFERENCE_SCOPE_OR_TARGET_HOLD');
  $this->getJson('/api/document-evidence/'.$source)->assertOk()->assertJsonPath('state','INTEGRITY_VERIFIED');
 }


 public function test_explicit_separate_local_backup_disk_and_operator_capacity_do_not_claim_disaster_recovery():void {
  $this->setupArchive();config(['filesystems.disks.archive_backup.driver'=>'local']);Storage::fake('archive_backup');config(['filesystems.disks.archive_backup.root'=>Storage::disk('archive_backup')->path(''),'pi.document_evidence.backup_disk'=>'archive_backup']);
  $receipt=$this->upload()->assertCreated()->json();$id=$receipt['bundle_id'];
  $this->postJson('/api/document-evidence/'.$id.'/backup')->assertOk();
  $suffix=hash('sha256','ID-DIY-YOG').'/'.$id;
  Storage::disk('archive_backup')->assertExists('document-evidence-backups/'.$suffix.'/bundle.json');
  Storage::disk('local')->assertMissing('document-evidence-backups/'.$suffix.'/bundle.json');
  $this->getJson('/api/document-evidence/capacity')->assertOk()->assertJsonPath('automatic_deletion',false)
   ->assertJsonPath('backup_scope','CONFIGURED_LOCAL_FILESYSTEM_COPY; PHYSICAL_INDEPENDENCE_AND_ENCRYPTION_NOT_PROVEN');
  $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
  rename($root.'/'.$id,$root.'/'.$id.'-retained-forensic');
  $this->postJson('/api/document-evidence/'.$id.'/restore')->assertOk();
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk()->assertJsonPath('source_sha256',$receipt['source_sha256']);
  $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
  $this->getJson('/api/document-evidence/capacity')->assertForbidden();
 }
 public function test_remote_or_missing_backup_disk_is_not_an_automatic_paid_or_network_fallback():void {
  $this->setupArchive();$id=$this->upload()->assertCreated()->json('bundle_id');
  foreach(['undefined_disk','s3','../local'] as $disk){config(['pi.document_evidence.backup_disk'=>$disk]);$this->postJson('/api/document-evidence/'.$id.'/backup')->assertStatus(409);}
  $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertOk();
 }
 public function test_capacity_observation_does_not_initialize_unapproved_storage():void {
  $this->setupArchive();
  $this->getJson('/api/document-evidence/capacity')->assertStatus(503)
   ->assertJsonPath('code','ARCHIVE_CAPACITY_POLICY_OR_STORAGE_HOLD');
  Storage::disk('local')->assertMissing('document-evidence');
  Storage::disk('local')->assertMissing('document-evidence-backups');
 }
 public function test_capacity_observation_does_not_create_the_filesystem_adapter_root():void {
  $this->setupArchive();
  $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'pi-capacity-readonly-'.bin2hex(random_bytes(12));
  Storage::forgetDisk('local');config(['filesystems.disks.local.root'=>$root]);
  $this->getJson('/api/document-evidence/capacity')->assertStatus(503);
  self::assertDirectoryDoesNotExist($root);
 }
 public function test_all_read_paths_and_missing_copy_source_leave_namespaces_uninitialized():void {
  $this->setupArchive();
  $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'pi-archive-readonly-'.bin2hex(random_bytes(12));
  $backup=$root.'-backup';
  Storage::forgetDisk('local');
  config(['filesystems.disks.local.root'=>$root,'filesystems.disks.qa_backup'=>['driver'=>'local','root'=>$backup],
      'pi.document_evidence.backup_disk'=>'qa_backup']);
  $id=str_repeat('A',64);$url='/api/document-evidence/'.$id;
  try{
   $this->getJson($url)->assertStatus(409);
   $this->getJson($url.'?replay=1')->assertStatus(409);
   $this->getJson($url.'/original')->assertStatus(409);
   $this->getJson('/api/document-evidence/capacity')->assertStatus(503);
   $this->postJson($url.'/backup')->assertStatus(409);
   $this->postJson($url.'/restore')->assertStatus(409);
   self::assertFalse(file_exists($root));self::assertFalse(file_exists($backup));
   // Existing private root alone does not authorize namespace creation.
   mkdir($root,0700);
   $this->getJson($url)->assertStatus(409);
   $this->getJson($url.'/original')->assertStatus(409);
   $this->postJson($url.'/backup')->assertStatus(409);
   self::assertSame(['.','..'],scandir($root));self::assertFalse(file_exists($backup));
  }finally{if(is_dir($root))rmdir($root);}
 }
 public function test_invalid_storage_policy_or_public_root_never_creates_planned_directory():void {
  $this->setupArchive();
  $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'pi-archive-policy-'.bin2hex(random_bytes(12));
  Storage::forgetDisk('local');
  config(['filesystems.disks.local.root'=>$root,'pi.document_evidence.archive_quota_bytes'=>null]);
  $this->upload()->assertStatus(503);
  self::assertFalse(file_exists($root));
  $public=public_path('pi-archive-reject-'.bin2hex(random_bytes(12)));
  config(['filesystems.disks.local.root'=>$public,'pi.document_evidence.archive_quota_bytes'=>134217728]);
  $this->upload()->assertStatus(503);
  self::assertFalse(file_exists($public));
 }

 public function test_public_source_policy_is_exact_server_pin_not_filename_or_user_flag():void {
  $this->setupArchive();
  $registry=new \App\Services\Pi\Discovery\OfficialSourceRegistry;
  $sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
  self::assertSame('PUBLIC_OFFICIAL_INTERNAL_USE',$registry->publicInternalUseDocument($sha)['classification']);
  self::assertFalse($registry->publicInternalUseDocument($sha)['manual_rights_review_required_for_internal_use']);
  self::assertNull($registry->publicInternalUseDocument(str_repeat('A',64)));
  $bad=$this->postJson('/api/document-evidence',['file'=>$this->closedUpload('Renstra.pdf','not the official document'),'document_id'=>'DLH-RENSTRA',
   'pdf_pages'=>124,'source_policy'=>'PUBLIC_OFFICIAL_INTERNAL_USE']);
  self::assertContains($bad->status(),[422,503]);
 }
 public function test_pdf_upload_derives_physical_pages_without_rights_or_client_metadata():void {
  $this->setupArchive();
  $finder=new \Symfony\Component\Process\ExecutableFinder;
  if(!$finder->find('pdfinfo')||!$finder->find('pdftotext'))$this->markTestSkipped('Local Poppler not available in this runner');
  // Minimal real two-page PDF, built with exact cross-reference offsets.
  $stream="BT /F1 12 Tf 50 700 Td (Planning evidence) Tj ET\n";
  $objects=[
   '<< /Type /Catalog /Pages 2 0 R >>',
   '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
   '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 6 0 R >> >> /Contents 5 0 R >>',
   '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 6 0 R >> >> /Contents 5 0 R >>',
   "<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream",
   '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
  $pdf="%PDF-1.4\n";$offsets=[0];
  foreach($objects as $i=>$object){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$object."\nendobj\n";}
  $xref=strlen($pdf);$pdf.="xref\n0 7\n0000000000 65535 f \n";
  foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
  $pdf.="trailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
  $receipt=$this->postJson('/api/document-evidence',['file'=>$this->closedUpload('real.pdf',$pdf),'document_id'=>'QA-PDF-AUTO'])
   ->assertCreated()->assertJsonPath('physical_pages',2)->assertJsonPath('source_rights','ACCOUNT_AUTHORIZED_LOCAL_PROCESSING_NOT_LEGAL_ADMISSION')->json();
  $this->getJson('/api/document-evidence/'.$receipt['bundle_id'].'?replay=1')->assertOk()->assertJsonPath('physical_pages',2)->assertJsonPath('state','REPLAY_MATCH');
  $this->postJson('/api/document-evidence',['file'=>$this->closedUpload('real.pdf',$pdf),'document_id'=>'QA-PDF-RANGE','extraction_scope'=>'PDF_NATIVE_TABLES','native_table_pages'=>[3]])
   ->assertStatus(422);
 }
 public function test_native_table_selection_does_not_allow_wrong_format_or_out_of_scope_pages():void {
  $this->setupArchive();
  $this->postJson('/api/document-evidence',['file'=>$this->closedUpload('test.csv','a,b'),'document_id'=>'QA',
   'local_processing_rights'=>true,'extraction_scope'=>'PDF_NATIVE_TABLES','native_table_pages'=>[1]])->assertStatus(422);
  $bad=$this->postJson('/api/document-evidence',['file'=>$this->closedUpload('test.pdf','invalid'),'document_id'=>'QA',
   'local_processing_rights'=>true,'pdf_pages'=>2,'extraction_scope'=>'PDF_NATIVE_TABLES','native_table_pages'=>[3]]);
  self::assertContains($bad->status(),[422,503]);
 }


 public function test_docx_note_supplement_is_private_and_preserves_retained_archive():void {
  $this->setupArchive();
  $path=tempnam(sys_get_temp_dir(),'pi-note-');$docx=$path.'.docx';rename($path,$docx);
  $zip=new \ZipArchive;
  self::assertTrue($zip->open($docx,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
  $parts=[
   '[Content_Types].xml'=>'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
   'word/document.xml'=>'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Outer</w:t></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Inner</w:t><w:footnoteReference w:id="1"/></w:r></w:p></w:tc></w:tr></w:tbl></w:tc></w:tr></w:tbl></w:body></w:document>',
   'word/_rels/document.xml.rels'=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footnotes" Target="footnotes.xml"/></Relationships>',
   'word/footnotes.xml'=>'<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:footnote w:id="1"><w:p><w:r><w:t>Note source</w:t></w:r></w:p></w:footnote></w:footnotes>'
  ];
  foreach($parts as $name=>$xml)self::assertTrue($zip->addFromString($name,$xml));
  self::assertTrue($zip->close());
  try{
   $s=new \App\Services\Pi\Development\DocumentEvidenceReplay;
   $root=$s->tenantArchiveRoot('ID-DIY-YOG',false,true);
   $b=$s->withArchiveCapacity($root,134217728,80,0,fn($reserve)=>$s->archiveDocument($root,$docx,'QA-DOCX-NOTES',strtoupper(hash_file('sha256',$docx)),null,$reserve));
   $id=$b['bundle_id'];$before=$s->inspectDocument($root,$id,true);
   $url='/api/document-evidence/'.$id.'/office-notes';
   $this->getJson($url)->assertOk()->assertJsonPath('schema','PI_ARCHIVED_OFFICE_NOTE_REVIEW_V1')
    ->assertJsonPath('baseline_unchanged',true)->assertJsonPath('nested_cells',1)
    ->assertJsonPath('footnote_review.notes.0.text','Note source')
    ->assertJsonPath('footnote_review.notes.0.reference_locators.0','word/document.xml#table=1/row=1/cell=1/table=1/row=1/cell=1')
    ->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED');
   self::assertSame($before,$s->inspectDocument($root,$id,true));
   $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
   $this->getJson($url)->assertForbidden();
   $this->actingAs(User::factory()->create(['tenant_id'=>'QA-OTHER','role'=>'institution_admin']));
   $this->getJson($url)->assertForbidden();
  }finally{if(is_file($docx))unlink($docx);}
 }

}
