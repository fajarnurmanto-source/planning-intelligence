<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Private tenant-scoped original+analysis snapshots. No reviewer or numeric admission. */
final class DocumentEvidenceArchiveController extends Controller
{
    private function root(Request $r,bool $backup=false):string
    {
        abort_unless(config('pi.document_evidence.enabled',false)===true,503,'DOCUMENT_STORAGE_NOT_ENABLED');
        abort_unless(in_array($r->user()->role,['viewer','analyst','reviewer','institution_admin'],true),403);
        if(config('filesystems.disks.local.driver')!=='local')throw new RuntimeException('PI_ARCHIVE_PRIVATE_LOCAL_DISK_HOLD');
        $relative=($backup?'document-evidence-backups/':'document-evidence/').hash('sha256',(string)$r->user()->tenant_id);
        $root=Storage::disk('local')->path($relative);
        if(is_link($root))throw new RuntimeException('PI_ARCHIVE_ROOT_HOLD');
        if(!is_dir($root)&&!mkdir($root,0700,true))throw new RuntimeException('PI_ARCHIVE_ROOT_HOLD');
        return $root;
    }
    public function store(Request $r,DocumentEvidenceReplay $s)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $v=$r->validate(['file'=>['required','file','max:20480'],'document_id'=>['required','regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D'],
            'local_processing_rights'=>['required','accepted'],'pdf_pages'=>['nullable','integer','min:1','max:10000']]);
        $ext=strtolower($r->file('file')->getClientOriginalExtension());
        abort_unless(in_array($ext,['pdf','docx','xlsx','csv','tsv','json','xml','html','htm'],true),422);
        abort_if($ext==='pdf'&&!isset($v['pdf_pages']),422);
        $root=$this->root($r);$tmp=$root.DIRECTORY_SEPARATOR.'.upload-'.bin2hex(random_bytes(16)).'.'.$ext;
        try{
            $r->file('file')->move($root,basename($tmp));
            $result=$s->archiveDocument($root,$tmp,$v['document_id'],strtoupper(hash_file('sha256',$tmp)),isset($v['pdf_pages'])?(int)$v['pdf_pages']:null);
            return response()->json($result,201)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_UNAVAILABLE','numeric_admission'=>0,'production_admission'=>'DENIED'],503);}
        finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
    }
    public function show(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        try{return response()->json($s->inspectDocument($this->root($r),$id,$r->boolean('replay')))->header('Cache-Control','private, no-store');}
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_INTEGRITY_OR_ACCESS_HOLD','numeric_admission'=>0,'production_admission'=>'DENIED'],409);}
    }
    public function backup(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        try{return response()->json($s->copyDocument($this->root($r),$this->root($r,true),$id))->header('Cache-Control','private, no-store');}
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_BACKUP_HOLD'],409);}
    }

    public function restore(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        try{return response()->json($s->copyDocument($this->root($r,true),$this->root($r),$id))->header('Cache-Control','private, no-store');}
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_RESTORE_HOLD'],409);}
    }
    public function original(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        try{$root=$this->root($r);$b=$s->inspectDocument($root,$id);
        return response()->download($root.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'source.'.$b['format'],'source.'.$b['format'],
            ['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);}
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_INTEGRITY_OR_ACCESS_HOLD'],409);}
    }
}
