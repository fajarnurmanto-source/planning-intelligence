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
 private function setupArchive():void {Storage::fake('local');config(['pi.document_evidence.enabled'=>true]);$this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));}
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

}
