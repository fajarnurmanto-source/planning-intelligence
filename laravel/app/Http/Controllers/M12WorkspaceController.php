<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Services\Pi\Development\{M12Integration as Core,M10Operational,M10NativeProductQuery,M11EvidenceBridge,M11Analysis,M11Semantics,UnifiedWorkspaceEvidence,DocumentEvidenceReplay,UnifiedPdfJob};
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class M12WorkspaceController extends Controller
{
    public function __invoke(Request $r)
    {
        abort_unless(app()->environment('local')&&in_array($r->server('REMOTE_ADDR'),['127.0.0.1','::1'],true),403);
        $role=(string)$r->user()->role;
        abort_unless(Core::permitted($role),403);
        $v=$r->validate(['region'=>'sometimes|string','year'=>'sometimes|integer','scope'=>'sometimes|string',
            'region_choice'=>'sometimes|string|max:5','region_override'=>'nullable|string|max:4','archive_override'=>'nullable|string|max:64','archive'=>'nullable|string|max:64','indicator'=>'nullable|string|max:120','query'=>'nullable|string|max:120',
            'step'=>'sometimes|integer|min:1|max:6','run'=>'sometimes|in:search,document,analysis,binding,task','task'=>'sometimes|string|max:40','download'=>'sometimes|in:1','render_check'=>'sometimes|in:1']);
        $v['archive']=$v['archive']??'';$v['indicator']=$v['indicator']??'';
        try{$c=Core::resolveSelection($v);}catch(\InvalidArgumentException){abort(422,'Konteks tidak valid.');}
        $step=(int)($v['step']??1);$query=trim($v['query']??'');$run=$v['run']??Core::defaultRun($step,$c);
        $canArchive=Core::permitted($role,true);
        $archiveEnabled=$canArchive&&config('pi.document_evidence.enabled',false)===true;
        // Deny before querying, even for a supplied ID or a search count.
        abort_if($c['archive']!==''&&!$archiveEnabled,403);
        $results=['pages'=>[],'facts'=>[],'archive'=>null,'archives'=>[],'content_search'=>[],'domains'=>[],'binding'=>null,'narrative'=>[],'charts'=>[],'task'=>null,'holds'=>[]];
        $inventory=['archives'=>[]];$archiveOptions=[];$root=null;
        if($archiveEnabled)try{
            $root=(new DocumentEvidenceReplay)->tenantArchiveRoot((string)$r->user()->tenant_id);
            $inventory=(new UnifiedPdfJob)->independentInventory($root);
            $archiveOptions=Core::archiveOptions($inventory);
        }catch(\Throwable){$results['holds'][]='Inventaris arsip tenant belum tersedia.';}
        if($inventory['truncated']??false)$results['holds'][]='Inventaris arsip mencapai batas pemindaian.';
        if($run==='search'&&$query==='')abort(422,'Kata kunci diperlukan.');
        if($run==='search'){
            $results['pages']=Core::catalog($c,$query,$role);
            if($archiveEnabled&&$root!==null)try{
                foreach($inventory['archives']??[] as $item){
                    if(($item['state']??'')!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||!Core::match($item['document_id'],$query))continue;
                    $results['archives'][]=['label'=>$item['document_id'],'archive_id'=>$item['archive_id'],'url'=>Core::link(array_replace($c,['archive'=>$item['archive_id']]),5,['run'=>'document']),'state'=>$item['state']];
                    if(count($results['archives'])>=25)break;
                }
                // Explicit selected archive is handled separately. Otherwise search a small
                // deterministic set of authorized, pinned archives; never imply exhaustive coverage.
                if($c['archive']===''){
                    $eligible=array_values(array_filter($inventory['archives']??[],fn($item)=>($item['state']??'')==='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'));
                    usort($eligible,fn($a,$b)=>(int)Core::match($b['document_id'],$query)<=>(int)Core::match($a['document_id'],$query));
                    $deadline=microtime(true)+10;
                    foreach(array_slice($eligible,0,3) as $item){
                        if(microtime(true)>$deadline)break;
                        try{
                            $search=(new UnifiedPdfJob)->searchIndependentArchive($root,$item['archive_id'],$query,10);
                            $results['content_search'][]=['archive_id'=>$item['archive_id'],'label'=>$item['document_id'],'result'=>$search,
                                'url'=>Core::link(array_replace($c,['archive'=>$item['archive_id']]),5,['run'=>'search','query'=>$query])];
                        }catch(\Throwable){$results['holds'][]='Salah satu indeks arsip kandidat belum tersedia.';}
                    }
                    $results['holds'][]='Pencarian isi tanpa pemilihan arsip dibatasi hingga tiga kandidat manifest; pilih arsip lain untuk menelusuri isinya.';
                }
            }catch(\Throwable $e){$results['holds'][]='Inventaris arsip tidak tersedia.';}
        }
        if($run==='task'){
            $task=$v['task']??'';
            abort_unless(array_key_exists($task,M10Operational::TASKS),422,'Tugas tidak valid.');
            try{
                $q=M10Operational::run(storage_path('app/pi-m10'),$task,$c['region'],$c['year'],$c['scope']);
                $rowCount=count($q['rows']??[]);
                $q['rows']=array_slice($q['rows']??[],0,50);
                $q['total_rows']=$rowCount;$q['display_limit']=50;
                $results['task']=$q;
                if($c['indicator']!=='')$results['holds'][]='Mesin tugas M10 tidak menerima filter indikator; hasil mengikuti wilayah, tahun dan tingkat.';
            }catch(\Throwable){$results['holds'][]='Tugas M10 belum dapat dibaca dari sumber lokal yang memenuhi integritas.';}
        }
        if(in_array($run,['analysis','search','binding'],true)){
            try{
                $base=storage_path('app/pi-m10');$model=$base.'/extended-read-model.json';$policy=$base.'/product/policy.json';
                $q=M10NativeProductQuery::product($model,$policy,$c['region'],$c['year'],$c['scope']);
                $q=M11EvidenceBridge::bind($q,$model,$policy,$c['region'],$c['year'],$c['scope']);
                $a=M11Semantics::enrich(M11Analysis::compose($q));
                $results['facts']=Core::facts($a,$c,$run==='search'?$query:'');
                if(!$results['facts'])$results['holds'][]='Tidak ada baris statistik terikat yang cocok pada lingkup ini.';
                $results['charts']=Core::dashboard($a,$results['facts']);
                $allowedIds=array_column($results['facts'],'id');
                $results['narrative']=M11Semantics::canonical(array_intersect_key($a['context'],array_flip($allowedIds)));
                $results['holds'][]='Statistik deskriptif; sumber penerbit, inferensi dan rekomendasi substantif tetap sesuai gate asal.';
            }catch(\Throwable $e){$results['holds'][]='Mesin M10/M11: data atau integritas sumber belum tersedia.';}
        }
        if($c['archive']!==''&&in_array($run,['search','document','binding'],true)){
            abort_unless($canArchive&&config('pi.document_evidence.enabled',false)===true,403);
            try{
                if($run==='search'){
                    $root=(new DocumentEvidenceReplay)->tenantArchiveRoot((string)$r->user()->tenant_id);
                    $results['archive']=(new UnifiedPdfJob)->searchIndependentArchive($root,$c['archive'],$query,25);
                }else{
                    $keys=$run==='binding'?array_keys(Core::APPS):[match($step){2=>'regulatory',3=>'planning',4=>'fiscal',5=>'control',6=>'evaluation',default=>'superior'}];
                    foreach($keys as $key){
                        try{
                            $params=['archive'=>$c['archive'],'limit'=>20];
                            if(in_array($key,['planning','control','evaluation','superior'],true)){
                                $params['planning_year']=$c['year'];
                                if($c['indicator']!=='')$params['planning_indicator']=$c['indicator'];
                            }
                            $sub=$r->duplicate($params,[]);
                            $sub->setUserResolver($r->getUserResolver());
                            $results['domains'][$key]=(new UnifiedWorkspaceEvidence)->read($sub,$key);
                        }catch(HttpExceptionInterface $e){if(in_array($e->getStatusCode(),[401,403],true))throw $e;$results['holds'][]='Proyeksi '.$key.' belum tersedia.';}
                        catch(\Throwable $e){$results['holds'][]='Proyeksi '.$key.' belum tersedia atau belum lolos integritas.';}
                    }
                    if($run==='binding')$results['binding']=Core::bindDocuments($results['domains'],$c);
                }
            }catch(HttpExceptionInterface $e){if(in_array($e->getStatusCode(),[401,403],true))throw $e;$results['holds'][]='Arsip yang dipilih belum dapat dibaca.';}
            catch(\Throwable $e){$results['holds'][]='Arsip yang dipilih belum tersedia atau indeks tidak lolos integritas.';}
        }elseif(in_array($run,['document','binding'],true))$results['holds'][]='Pilih ID arsip independen yang diizinkan terlebih dahulu.';
        if($run==='search')$results['holds'][]='Cakupan pencarian: katalog tindakan, judul arsip tenant, statistik terikat dalam konteks aktif dan isi satu arsip eksplisit atau hingga tiga kandidat manifest. Tidak mencakup seluruh repository, draft, atau indeks semantik.';
        if($v['download']??false){
            abort_unless(in_array($run,['analysis','binding','search','document','task'],true),422);
            $receipt=['schema'=>'PI_M12_WORKSPACE_EVIDENCE_V2','run'=>$run,'task'=>$v['task']??null,'step'=>$step,'query'=>$query,'authorized_role'=>$role,'archive_selector_count'=>count($archiveOptions),'generated_at'=>gmdate('c'),'context'=>$c,'context_sha256'=>Core::contextId($c),'results'=>$results,
                'formal_m12'=>'PARTIAL','production_admission'=>false,'semantic_join'=>'HOLD','scope'=>'CURRENT_REQUEST_AUTHORIZED_LOCAL_READ_ONLY'];
            $receipt['receipt_sha256']=Core::digest($receipt);
            return response()->json($receipt)->header('Content-Disposition','attachment; filename=PI_M12_WORKSPACE_RECEIPT.json')->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
        }
        // Explicit unique path avoids old view aliases and old compiled-view path identity.
        $viewPath=resource_path(Core::VIEW_FILE);
        $task=$v['task']??'';
        $html=view()->file($viewPath,compact('c','step','query','run','results','canArchive','archiveEnabled','archiveOptions','task'))->render();
        $contract=Core::renderContract($html,$archiveEnabled,count($results['charts']));
        abort_unless($contract['status']==='HTML_CONTRACT_PASS',500,'R3 HTML contract failed.');
        if($v['render_check']??false){
            $evidence=$contract+['schema'=>'PI_M12_R3_RENDER_RECEIPT_V1','scope'=>'AUTHENTICATED_CURRENT_REQUEST','context'=>$c,'context_sha256'=>Core::contextId($c),'run'=>$run,'step'=>$step,'task'=>$task,'facts'=>count($results['facts']),'archive_selector_count'=>count($archiveOptions),'view_sha256'=>hash_file('sha256',$viewPath),'controller_sha256'=>hash_file('sha256',__FILE__),'formal_m12'=>'PARTIAL','production_admission'=>false];
            return response()->json($evidence)->header('Content-Disposition','attachment; filename=PI_M12_R3_RENDER_RECEIPT.json')->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
        }
        return response($html)->header('X-PI-Workspace-Revision',Core::REVISION)->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')->header('X-Content-Type-Options','nosniff');
    }
}
