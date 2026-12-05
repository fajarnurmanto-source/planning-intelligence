<?php
declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Opt-in real-source qualification; never included in ordinary regression. */
final class OfficialCrossDocumentQualificationTest extends Tests\TestCase
{
    public function test_official_selected_reference_through_authenticated_archive_http(): void
    {
        $reference=json_decode(file_get_contents(__DIR__.'/frozen-reference.json'),true,512,JSON_THROW_ON_ERROR);
        $paths=[getenv('PI_CROSSDOC_SOURCE'),getenv('PI_CROSSDOC_TARGET')];
        foreach($paths as $path)self::assertTrue(is_string($path)&&is_file($path),'Supply original PDFs via PI_CROSSDOC_SOURCE/TARGET');
        foreach(['source','target'] as $i=>$key)self::assertSame($reference[$key]['sha256'],strtoupper(hash_file('sha256',$paths[$i])));
        // No migrations, account writes or connection to an existing database.
        self::assertSame(':memory:',config('database.connections.sqlite.database'));
        // Short isolated path also avoids Windows legacy MAX_PATH metadata limits.
        $qaRoot=sys_get_temp_dir().'/pi-cd-'.bin2hex(random_bytes(4));
        mkdir($qaRoot,0700);
        Storage::set('local',Storage::build(['driver'=>'local','root'=>$qaRoot]));
        clearstatcache();
        config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.archive_quota_bytes'=>134217728,
            'pi.document_evidence.backup_quota_bytes'=>134217728,'pi.document_evidence.warning_percent'=>80]);
        $this->actingAs(new User(['id'=>123456789,'tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        $bundles=[];
        foreach(['source','target'] as $i=>$key){
            // Real closed-file upload copy: an open tmpfile fixture on Windows
            // remains delete-pending and would distort capacity enumeration.
            $uploadPath=$qaRoot.'/upload-'.$key.'.pdf';
            copy($paths[$i],$uploadPath);
            $response=$this->postJson('/api/document-evidence',[
                'file'=>new UploadedFile($uploadPath,$key.'.pdf','application/pdf',null,true),
                'document_id'=>'OFFICIAL-CROSSDOC-'.strtoupper($key),'local_processing_rights'=>true,
                'pdf_pages'=>$reference[$key]['pages']]);
            $response->assertCreated();$bundles[]=$response->json();
        }
        $url='/api/document-evidence/'.$bundles[0]['bundle_id'];
        $response=$this->getJson($url.'?reference_targets[]='.$bundles[1]['bundle_id'])->assertOk();
        $result=$response->json();$relations=$result['cross_document_references'];
        self::assertSame('CANDIDATES_ONLY',$relations['state']);
        $selected=array_values(array_filter($relations['relations'],static fn(array $r):bool=>
            $r['identity']['instrument']==='PERATURAN DAERAH'&&$r['identity']['issuer_text']==='KOTA YOGYAKARTA'
            &&$r['identity']['number']==='4'&&$r['identity']['instrument_year']===2024
            &&str_starts_with($r['source_locator'],'pdf#page=7/line=')));
        self::assertCount(1,$selected);$actual=$selected[0];
        self::assertSame('EXPLICIT_REFERENCE_CANDIDATE',$actual['state']);
        self::assertCount(1,$actual['targets']);
        self::assertSame($reference['target']['sha256'],$actual['targets'][0]['source_sha256']);
        self::assertSame(1,$actual['targets'][0]['heading_page']);
        self::assertSame('NOT_PERFORMED',$actual['relation_admission']);
        self::assertSame(0,$relations['numeric_admission']);
        self::assertSame('DENIED',$relations['production_admission']);
        $this->getJson($url.'?reference_targets[]='.str_repeat('F',64))->assertOk()
            ->assertJsonPath('cross_document_references.state','REFERENCE_SCOPE_OR_TARGET_HOLD')
            ->assertJsonCount(0,'cross_document_references.relations');
        $this->actingAs(new User(['id'=>123456790,'tenant_id'=>'OTHER','role'=>'institution_admin']));
        $this->getJson($url)->assertForbidden();
        $this->actingAs(new User(['id'=>123456789,'tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        $root=Storage::disk('local')->path('document-evidence/'.hash('sha256','ID-DIY-YOG'));
        file_put_contents($root.'/'.$bundles[1]['bundle_id'].'/source.pdf','qualification tamper control');
        $this->getJson($url.'?reference_targets[]='.$bundles[1]['bundle_id'])->assertOk()
            ->assertJsonPath('cross_document_references.state','REFERENCE_SCOPE_OR_TARGET_HOLD');
        $this->getJson($url)->assertOk()->assertJsonPath('state','INTEGRITY_VERIFIED');
        $receipt=['schema'=>'PI_OFFICIAL_CROSSDOC_HTTP_QUALIFICATION_V1','state'=>'PASS',
            'frozen_reference_sha256'=>strtoupper(hash_file('sha256',__DIR__.'/frozen-reference.json')),
            'source_sha256'=>$reference['source']['sha256'],'target_sha256'=>$reference['target']['sha256'],
            'expected_selected'=>1,'exact_selected'=>1,'selected'=>$actual,
            'source_fragments'=>$bundles[0]['fragment_count'],'target_fragments'=>$bundles[1]['fragment_count'],
            'all_relations'=>count($relations['relations']),'other_relations_accuracy'=>'NOT_ASSESSED',
            'negative_controls'=>['missing_target'=>'HOLD','foreign_tenant'=>'403','tampered_target'=>'HOLD','source_preserved'=>true],
            'source_code_sha256'=>array_combine(['controller','replay','identity'],array_map('hash_file',['sha256','sha256','sha256'],[
                base_path('app/Http/Controllers/Api/DocumentEvidenceArchiveController.php'),
                base_path('app/Services/Pi/Development/DocumentEvidenceReplay.php'),base_path('app/Services/Pi/Discovery/PublicationIdentityHints.php')])),
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        file_put_contents(__DIR__.'/http-receipt.json',json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
    }
}
