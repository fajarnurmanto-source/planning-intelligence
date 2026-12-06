<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Services\Pi\Discovery\OfficialIndexParser;
use App\Services\Pi\Discovery\OfficialSourceRegistry;
use App\Services\Pi\Discovery\PublicationCandidateCatalogue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class OfficialPublicSourceIntakeTest extends TestCase
{
    use \Illuminate\Foundation\Testing\LazilyRefreshDatabase;

    public function test_receipt_bound_public_source_reuses_original_without_network_and_holds_drift():void
    {
        Storage::fake('local');$disk=Storage::disk('local');
        $catalogue=new PublicationCandidateCatalogue;
        $seed=(new OfficialSourceRegistry)->get('yogyakarta-ppid');
        $url='https://ppid-files.jogjakota.go.id/apbd.pdf';
        $receipt=(new OfficialIndexParser)->parse('<a href="'.$url.'">APBD 2026</a>',$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$receipt['candidates']);
        $receipt['seed_id']=$seed['id'];$receipt['jurisdiction']=$seed['jurisdiction'];
        $index=$catalogue->persist($receipt,$disk);
        $p=$receipt['candidates'][0]+['catalogue_receipt_path'=>$index];
        $item=['kind'=>'DOCUMENT','url'=>$url,'provenance'=>[$p]];
        // Synthetic bytes test the provenance and retention contract only.
        $bytes="%PDF-1.4\nfixture\n%%EOF\n";$sha=hash('sha256',$bytes);
        $path='pi/discovery/quarantine/'.$sha.'.pdf.bin';$disk->put($path,$bytes);
        $result=['state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','path'=>$path,'sha256'=>$sha,'size'=>strlen($bytes),
            'final_url'=>$url,'redirect_trail'=>[['url'=>$url,'status'=>200]],'rights'=>'UNASSESSED',
            'malware_scan'=>'NOT_PERFORMED','content_identity'=>'UNASSESSED','extraction_authorized'=>false];
        $policy=$catalogue->publicSourcePolicy($seed['id'],$item,$result,$disk);
        self::assertSame('PUBLIC_OFFICIAL_INTERNAL_USE',$policy['classification']);
        $unknown=$receipt;$unknown['candidates'][0]['identity_hints']['type_candidates']=[];
        $unknownItem=$item;$unknownItem['provenance'][0]['catalogue_receipt_path']=$catalogue->persist($unknown,$disk);
        $unknownPolicy=$catalogue->publicSourcePolicy($seed['id'],$unknownItem,$result,$disk);
        self::assertSame('PUBLIC_OFFICIAL_INTERNAL_USE',$unknownPolicy['classification']);
        self::assertSame('UNVERIFIED_PUBLIC_COPY',$unknownPolicy['document_stage']);
        self::assertFalse($unknownPolicy['extraction_authorized']);
        self::assertFalse($policy['manual_rights_review_required_for_internal_use']);
        self::assertFalse($policy['extraction_authorized']);
        self::assertNull($catalogue->publicSourcePolicy('unknown',$item,$result,$disk));
        self::assertNull($catalogue->publicSourcePolicy($seed['id'],array_replace($item,['provenance'=>[]]),$result,$disk));
        self::assertNull($catalogue->publicSourcePolicy($seed['id'],$item,array_replace($result,['final_url'=>'https://evil.example/a.pdf']),$disk));
        $restricted=$item;$restricted['provenance'][]=['label'=>'Data pribadi'];
        self::assertNull($catalogue->publicSourcePolicy($seed['id'],$restricted,$result,$disk));
        $result['public_source_policy']=$policy;$result['public_source_provenance']=[$p];
        $observation=$catalogue->persistObservation($seed['id'],hash('sha256','DOCUMENT'."\0".$url),$item,$result,1796500000,$disk);
        $retained=$catalogue->verifiedPublicOriginal($observation,$disk);
        self::assertSame($sha,$retained['sha256']);self::assertSame($path,$retained['path']);
        self::assertFalse($retained['network_used']);self::assertFalse($retained['extraction_authorized']);
        // Use the existing private archive and quota path, not a second store.
        $root=$disk->path('qa-archive');mkdir($root,0700);
        $backup=$disk->path('qa-backup');mkdir($backup,0700);
        $archive=new \App\Services\Pi\Development\DocumentEvidenceReplay;
        $retain=fn()=>$archive->withArchiveCapacity($root,1048576,80,0,
            fn(callable $reserve)=>$archive->archiveRetainedPublicOriginal($root,$observation,$disk,$reserve));
        $bundle=$retain();$id=$bundle['bundle_id'];
        self::assertSame('QUARANTINED_ORIGINAL_VERIFIED',$bundle['state']);
        self::assertFalse($bundle['download_authorized']);self::assertFalse($bundle['extraction_authorized']);
        self::assertSame(0,$bundle['fragment_count']);self::assertSame($id,$retain()['bundle_id']);
        try{
            $archive->withArchiveCapacity($root,1048576,80,0,
                fn(callable $reserve)=>$archive->qualifyRetainedPublicOriginal($root,$id,'clamscan',str_repeat('A',64),
                    'pdfinfo',str_repeat('B',64),'pdftotext',str_repeat('C',64),$reserve));
            self::fail('Unpinned executable must not run');
        }catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_WORKER_PIN_HOLD',$e->getMessage());}
        self::assertSame($bytes,file_get_contents($root.'/'.$id.'/source.pdf'));
        $archive->withArchiveCapacity($backup,1048576,80,0,
            fn(callable $reserve)=>$archive->copyDocument($root,$backup,$id,$reserve));
        self::assertSame($id,$archive->inspectDocument($backup,$id)['bundle_id']);
        try{$archive->inspectDocument($root,$id,true);self::fail('Quarantine replay must not parse');}
        catch(\RuntimeException $e){self::assertSame('PI_ARCHIVE_QUARANTINE_EXTRACTION_HOLD',$e->getMessage());}
        // Exercise the authenticated product route with the same synthetic source.
        config(['filesystems.disks.local.root'=>$disk->path(''),'pi.document_evidence.enabled'=>true,
            'pi.document_evidence.archive_quota_bytes'=>1048576,'pi.document_evidence.warning_percent'=>80]);
        $payload=['observation_id'=>basename($observation,'.json')];
        $route='/api/document-evidence/retain-official';
        $this->postJson($route,$payload)->assertUnauthorized();
        $this->actingAs(\App\Models\User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'viewer']));
        $this->postJson($route,$payload)->assertForbidden();
        $this->actingAs(\App\Models\User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        $this->postJson($route,['observation_id'=>'../../secret'])->assertUnprocessable();
        $httpId=$this->postJson($route,$payload)->assertCreated()
            ->assertJsonPath('state','QUARANTINED_ORIGINAL_VERIFIED')->json('bundle_id');
        self::assertSame($id,$httpId);
        // Automatic admission must not parse a merely retained raw original.
        config(['pi.document_evidence.sparse_scheduled'=>true,'pi.document_evidence.sparse_worker_approved'=>true,
            'pi.document_evidence.sparse_tenant'=>'ID-DIY-YOG','pi.document_evidence.sparse_anchor'=>null,
            'pi.document_evidence.sparse_anchors'=>null,'pi.document_evidence.sparse_auto_admit'=>true,
            'pi.document_evidence.sparse_workers'=>[
                'pdftoppm'=>['path'=>'never-executed','sha256'=>str_repeat('A',64)],
                'tesseract'=>['path'=>'never-executed','sha256'=>str_repeat('B',64)],
            ]]);
        $idle=$archive->scheduledSparseTick();
        self::assertSame('QUEUE_IDLE',$idle['state']);
        self::assertSame([],$idle['queue']);
        self::assertSame('EXISTING_QUALIFIED_TENANT_ARCHIVES',$idle['admission']);
        config(['pi.document_evidence.sparse_scheduled'=>false,'pi.document_evidence.sparse_auto_admit'=>false]);
        $this->getJson('/api/document-evidence/'.$id)->assertOk()->assertJsonPath('download_authorized',false);
        $this->getJson('/api/document-evidence/'.$id.'/original')->assertStatus(409);
        $this->getJson('/api/document-evidence/'.$id.'?replay=1')->assertStatus(409);
        // An independently retained bundle does not depend on the discovery copy.
        $disk->put($path,$bytes.'modified');
        self::assertSame($id,$archive->inspectDocument($backup,$id)['bundle_id']);
        $this->expectExceptionMessage('PUBLIC_ORIGINAL_HASH_HOLD');
        $catalogue->verifiedPublicOriginal($observation,$disk);
    }

    public function test_dynamic_public_source_revalidates_directory_navigation_and_exact_index():void
    {
        Storage::fake('local');$disk=Storage::disk('local');$c=new PublicationCandidateCatalogue;
        $r=new OfficialSourceRegistry;
        $portal=['jurisdiction_code'=>'3402','jurisdiction'=>'Kabupaten Bantul','url'=>'https://bantulkab.go.id','state'=>'DIRECTORY_PORTAL_CANDIDATE'];
        $dir=['state'=>'DISCOVERY_CANDIDATES','source_kind'=>'NATIONAL_PPID_DIRECTORY','scope'=>'REGENCY_OR_CITY',
            'requested_url'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Daerah',
            'numeric_admission'=>0,'production_admission'=>'DENIED','candidates'=>[$portal]];
        $dp=$c->persist($dir,$disk);
        $nav=$r->portalIndexCandidates($portal,'<title>Pemerintah Kabupaten Bantul</title><a href="/ipkd.html">IPKD</a>','https://bantulkab.go.id/');
        $nav['directory_receipt_path']=$dp;$np=$c->persist($nav,$disk);
        $index='https://bantulkab.go.id/ipkd.html';$url='https://bantulkab.go.id/apbd.pdf';
        $id='national-3402-'.substr(hash('sha256',$index),0,24);
        $indexSha=hash('sha256','synthetic index');
        // Synthetic receipt tests the existing navigation chain, not live acquisition.
        $candidate=['id'=>hash('sha256',$url),'url'=>$url,'label'=>'APBD 2026','index_url'=>$index,
            'index_sha256'=>$indexSha,'state'=>'PUBLIC_LINK_FOUND','identity_hints'=>['type_candidates'=>['APBD']]];
        $receipt=['state'=>'DISCOVERY_CANDIDATES','seed_id'=>$id,'jurisdiction'=>$portal['jurisdiction'],
            'requested_url'=>$index,'redirect_trail'=>[['url'=>$index,'status'=>200]],
            'navigation_binding'=>['directory_receipt_path'=>$dp,'navigation_receipt_path'=>$np,
                'jurisdiction_code'=>'3402','portal_url'=>$portal['url']],
            'index_sha256'=>$indexSha,'candidates'=>[$candidate],'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $ip=$c->persist($receipt,$disk);$p=$candidate+['catalogue_receipt_path'=>$ip];
        $item=['kind'=>'DOCUMENT','url'=>$url,'provenance'=>[$p]];
        $bytes="%PDF-1.4\nfixture\n%%EOF\n";$sha=hash('sha256',$bytes);$path='pi/discovery/quarantine/'.$sha.'.pdf.bin';
        $disk->put($path,$bytes);
        $result=['state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','path'=>$path,'sha256'=>$sha,'size'=>strlen($bytes),
            'final_url'=>$url,'redirect_trail'=>[['url'=>$url,'status'=>200]],'extraction_authorized'=>false];
        $policy=$c->publicSourcePolicy($id,$item,$result,$disk);
        self::assertSame('PUBLIC_OFFICIAL_INTERNAL_USE',$policy['classification']);
        self::assertSame($receipt['navigation_binding'],$policy['basis'][0]['navigation_binding']);
        self::assertNull($c->publicSourcePolicy('national-3401-'.substr(hash('sha256',$index),0,24),$item,$result,$disk));
        $wrong=$receipt;$wrong['requested_url']='https://bantulkab.go.id/other';
        $bad=$item;$bad['provenance'][0]['catalogue_receipt_path']=$c->persist($wrong,$disk);
        self::assertNull($c->publicSourcePolicy($id,$bad,$result,$disk));
        $result['public_source_policy']=$policy;$result['public_source_provenance']=[$p];
        $observation=$c->persistObservation($id,hash('sha256','DOCUMENT'."\0".$url),$item,$result,1796500000,$disk);
        self::assertSame($sha,$c->verifiedPublicOriginal($observation,$disk)['sha256']);
        // A dynamic publisher may serve an HTML viewer at the catalogue URL.
        // Freeze observed passive links, then validate intake with no frontier/network.
        $childUrl='https://bantulkab.go.id/resource/apbd.pdf';
        $html='<iframe src="'.$childUrl.'"></iframe>';
        $landing=['state'=>'LANDING_PAGE_RESOLVED_CANDIDATES','count'=>1,'sha256'=>hash('sha256',$html),
            'size'=>strlen($html),'final_url'=>$url,'redirect_trail'=>[['url'=>$url,'status'=>200]],
            'links'=>(new OfficialIndexParser)->landingPdfLinks($html,$url,['bantulkab.go.id']),
            'landing_provenance'=>[$p]];
        $lp=$c->persistObservation($id,hash('sha256','DOCUMENT'."\0".$url),$item,$landing,1796500001,$disk);
        $child=['kind'=>'DOCUMENT','url'=>$childUrl,'provenance'=>[['parent_url'=>$url,
            'landing_page_sha256'=>$landing['sha256'],'link_element'=>'iframe','landing_receipt_path'=>$lp]]];
        $childResult=array_replace($result,['final_url'=>$childUrl,'redirect_trail'=>[['url'=>$childUrl,'status'=>200]]]);
        unset($childResult['public_source_policy'],$childResult['public_source_provenance']);
        $childPolicy=$c->publicSourcePolicy($id,$child,$childResult,$disk);
        self::assertSame('PUBLIC_OFFICIAL_INTERNAL_USE',$childPolicy['classification']);
        self::assertSame($receipt['navigation_binding'],$childPolicy['basis'][0]['navigation_binding']);
        self::assertSame('OFFICIAL_LANDING_CHAIN',$childPolicy['basis'][1]['kind']);
        self::assertFalse($childPolicy['extraction_authorized']);
        $childResult['public_source_policy']=$childPolicy;$childResult['public_source_provenance']=$child['provenance'];
        $cp=$c->persistObservation($id,hash('sha256','DOCUMENT'."\0".$childUrl),$child,$childResult,1796500002,$disk);
        self::assertSame($sha,$c->verifiedPublicOriginal($cp,$disk)['sha256']);
        foreach(['landing_page_sha256'=>'bad','link_element'=>'object','parent_url'=>'https://bantulkab.go.id/other','landing_receipt_path'=>'missing'] as $key=>$value){
            $bad=$child;$bad['provenance'][0][$key]=$value;
            self::assertNull($c->publicSourcePolicy($id,$bad,$childResult,$disk),$key);
        }
        $bad=$child;$bad['url']='https://bantulkab.go.id/unobserved.pdf';
        self::assertNull($c->publicSourcePolicy($id,$bad,$childResult,$disk));
        $bad=$child;$bad['provenance'][]=$p;
        self::assertNull($c->publicSourcePolicy($id,$bad,$childResult,$disk));
        $unsafe=$landing;$unsafe['redirect_trail']=[['url'=>$url,'status'=>302],['url'=>'https://evil.example/detail','status'=>200]];
        $unsafe['final_url']='https://evil.example/detail';
        $bad=$child;$bad['provenance'][0]['landing_receipt_path']=$c->persistObservation($id,hash('sha256','DOCUMENT'."\0".$url),$item,$unsafe,1796500003,$disk);
        self::assertNull($c->publicSourcePolicy($id,$bad,$childResult,$disk));
        $raw=$disk->get($lp);$disk->put($lp,$raw.' ');
        self::assertNull($c->publicSourcePolicy($id,$child,$childResult,$disk));
        $disk->put($lp,$raw);
        // A nested publication index must link back to the exact observed root,
        // including an empty root catalogue that only exposes child indexes.
        $childIndex='https://bantulkab.go.id/ipkd/2026/';
        $root=$receipt;$root['state']='INDEX_SCHEMA_OR_EMPTY_HOLD';$root['candidates']=[];
        $root['index_links']=[$childIndex];$root['index_parent_provenance']=[];
        $rootPath=$c->persist($root,$disk);
        $nested=$receipt;$nested['requested_url']=$childIndex;
        $nested['redirect_trail']=[['url'=>$childIndex,'status'=>200]];
        $nested['candidates'][0]['index_url']=$childIndex;
        $nested['index_parent_provenance']=[['parent_index_receipt_path'=>$rootPath,'found_on'=>$index,'index_sha256'=>$indexSha]];
        $nestedPath=$c->persist($nested,$disk);
        $nestedItem=$item;$nestedItem['provenance']=[$nested['candidates'][0]+['catalogue_receipt_path'=>$nestedPath]];
        self::assertSame('PUBLIC_OFFICIAL_INTERNAL_USE',$c->publicSourcePolicy($id,$nestedItem,$result,$disk)['classification']);
        $bad=$nested;$bad['index_parent_provenance'][0]['index_sha256']='wrong';
        $badItem=$nestedItem;$badItem['provenance'][0]['catalogue_receipt_path']=$c->persist($bad,$disk);
        self::assertNull($c->publicSourcePolicy($id,$badItem,$result,$disk));
        $unlinked=$root;$unlinked['index_links']=[];
        $bad=$nested;$bad['index_parent_provenance'][0]['parent_index_receipt_path']=$c->persist($unlinked,$disk);
        $badItem['provenance'][0]['catalogue_receipt_path']=$c->persist($bad,$disk);
        self::assertNull($c->publicSourcePolicy($id,$badItem,$result,$disk));
        $disk->put($rootPath,$disk->get($rootPath).' ');
        self::assertNull($c->publicSourcePolicy($id,$nestedItem,$result,$disk));
        $disk->put($np,$disk->get($np).' ');
        self::assertNull($c->publicSourcePolicy($id,$item,$result,$disk));
        self::assertNull($c->publicSourcePolicy($id,$child,$childResult,$disk));
    }

    public function test_sparse_scheduler_defaults_to_disabled_and_holds_unconfigured_pilot():void
    {
        config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.sparse_scheduled'=>false]);
        $this->artisan('pi:document-evidence:sparse-tick')->expectsOutputToContain('"state":"DISABLED"')->assertExitCode(0);
        config(['pi.document_evidence.sparse_scheduled'=>true,'pi.document_evidence.sparse_worker_approved'=>false]);
        $this->artisan('pi:document-evidence:sparse-tick')->expectsOutputToContain('PI_ARCHIVE_SPARSE_WORKER_APPROVAL_HOLD')->assertExitCode(3);
        config(['pi.document_evidence.sparse_worker_approved'=>true,'pi.document_evidence.sparse_tenant'=>null,
            'pi.document_evidence.sparse_anchor'=>null]);
        $this->artisan('pi:document-evidence:sparse-tick')->expectsOutputToContain('PI_ARCHIVE_SPARSE_PILOT_CONFIG_HOLD')->assertExitCode(3);
    }

    public function test_qualification_schedule_requires_explicit_approval_and_config():void
    {
        config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.qualification_scheduled'=>false]);
        $this->artisan('pi:document-evidence:qualification-tick')->expectsOutputToContain('"state":"DISABLED"')->assertExitCode(0);
        config(['pi.document_evidence.qualification_scheduled'=>true,'pi.document_evidence.qualification_worker_approved'=>false]);
        $this->artisan('pi:document-evidence:qualification-tick')->expectsOutputToContain('PI_ARCHIVE_QUALIFICATION_WORKER_APPROVAL_HOLD')->assertExitCode(3);
        config(['pi.document_evidence.qualification_worker_approved'=>true,'pi.document_evidence.qualification_tenant'=>null]);
        $this->artisan('pi:document-evidence:qualification-tick')->expectsOutputToContain('PI_ARCHIVE_QUALIFICATION_CONFIG_HOLD')->assertExitCode(3);
    }

    public function test_native_window_schedule_requires_explicit_config_and_worker_approval():void
    {
        config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.native_window_scheduled'=>false]);
        $this->artisan('pi:document-evidence:native-window-tick')->expectsOutputToContain('"state":"DISABLED"')->assertExitCode(0);
        config(['pi.document_evidence.native_window_scheduled'=>true,'pi.document_evidence.native_window_worker_approved'=>false]);
        $this->artisan('pi:document-evidence:native-window-tick')->expectsOutputToContain('PI_ARCHIVE_NATIVE_WINDOW_WORKER_APPROVAL_HOLD')->assertExitCode(3);
        config(['pi.document_evidence.native_window_worker_approved'=>true,'pi.document_evidence.native_window_tenant'=>null]);
        $this->artisan('pi:document-evidence:native-window-tick')->expectsOutputToContain('PI_ARCHIVE_NATIVE_WINDOW_CONFIG_HOLD')->assertExitCode(3);
    }

    public function test_sparse_queue_config_and_deterministic_selection():void
    {
        $a=str_repeat('A',64);$b=str_repeat('B',64);$c=str_repeat('C',64);
        $service=\App\Services\Pi\Development\DocumentEvidenceReplay::class;
        self::assertSame($b,$service::selectSparseQueueItem([
            ['anchor'=>$a,'state'=>'READY','attempted_pages'=>4],
            ['anchor'=>$b,'state'=>'READY','attempted_pages'=>2],
            ['anchor'=>$c,'state'=>'HOLD','attempted_pages'=>0],
        ]));
        self::assertSame($a,$service::selectSparseQueueItem([
            ['anchor'=>$b,'state'=>'READY','attempted_pages'=>2],
            ['anchor'=>$a,'state'=>'READY','attempted_pages'=>2],
        ]));
        self::assertNull($service::selectSparseQueueItem([
            ['anchor'=>$a,'state'=>'NO_UNATTEMPTED_PAGES'],
            ['anchor'=>$b,'state'=>'HOLD'],
        ]));
        config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.sparse_scheduled'=>true,
            'pi.document_evidence.sparse_worker_approved'=>true,'pi.document_evidence.sparse_anchor'=>null,
            'pi.document_evidence.sparse_anchors'=>$a.','.$a]);
        $this->artisan('pi:document-evidence:sparse-tick')->expectsOutputToContain('PI_ARCHIVE_SPARSE_QUEUE_CONFIG_HOLD')->assertExitCode(3);
        config(['pi.document_evidence.sparse_anchors'=>implode(',',array_fill(0,5,$a))]);
        $this->artisan('pi:document-evidence:sparse-tick')->expectsOutputToContain('PI_ARCHIVE_SPARSE_QUEUE_CONFIG_HOLD')->assertExitCode(3);
        config(['pi.document_evidence.sparse_auto_admit'=>true,'pi.document_evidence.sparse_anchors'=>$a]);
        $this->artisan('pi:document-evidence:sparse-tick')->expectsOutputToContain('PI_ARCHIVE_SPARSE_QUEUE_CONFIG_HOLD')->assertExitCode(3);
    }

    public function test_observation_tampering_and_unknown_receipts_hold():void
    {
        Storage::fake('local');$disk=Storage::disk('local');$catalogue=new PublicationCandidateCatalogue;
        $bytes='{"schema":"PI_PUBLICATION_OBSERVATION_V1"}';
        $path='pi/discovery/observations/'.hash('sha256',$bytes).'.json';
        $disk->put($path,$bytes.'tampered');
        $this->expectExceptionMessage('PUBLIC_ORIGINAL_RECEIPT_HASH_HOLD');
        $catalogue->verifiedPublicOriginal($path,$disk);
    }
}
