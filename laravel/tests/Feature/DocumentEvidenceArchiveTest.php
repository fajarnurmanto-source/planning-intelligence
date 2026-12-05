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
 private function setupArchive():void {Storage::fake('local');config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.archive_quota_bytes'=>134217728,'pi.document_evidence.backup_quota_bytes'=>134217728,'pi.document_evidence.warning_percent'=>80]);$this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));}
 private function upload(){return $this->postJson('/api/document-evidence',['file'=>UploadedFile::fake()->createWithContent('planning.csv',"Indikator,Target 2026,Satuan\nLayanan,12,orang\n"),'document_id'=>'QA-CSV','local_processing_rights'=>true]);}
 public function test_original_catalogue_persist_replay_backup_restore_and_retention_without_admission():void {
  $this->setupArchive();$a=$this->upload()->assertCreated()->assertJsonPath('numeric_admission',0)->assertJsonPath('production_admission','DENIED')->assertJsonPath('minimum_retention_days',365)->json();$id=$a['bundle_id'];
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
    'file'=>UploadedFile::fake()->createWithContent($name,$html),'document_id'=>'QA-HTML',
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
    'file'=>UploadedFile::fake()->createWithContent('test.html','<table><tr><td>x</td></tr></table>'),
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

}
