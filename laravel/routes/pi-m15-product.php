<?php
declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Services\Pi\Development\M12Integration as PlanningContext;
use App\Services\Pi\Security\SecurityPolicy;
use App\Services\Pi\Development\M15DraftStore as StudyStore;

Route::get('/pi/planning', function (Request $request) {
    abort_unless(app()->environment('local') && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1','::1'], true), 403);
    $user = $request->user();
    abort_unless($user && SecurityPolicy::identity($user->tenant_id ?? null, config('pi.tenant_id'), $user->role ?? null),403);
    $input = $request->validate([
        'section'=>'sometimes|in:home,workspace,evidence,analysis,evaluation,recommendation,report',
        'area'=>'sometimes|in:home,workspace,evidence,analysis,evaluation,recommendation,report',
        'region'=>'sometimes|string|regex:/^[0-9]{4}$/D',
        'year'=>'sometimes|integer|min:1900|max:2100',
        'mode'=>'sometimes|in:guided,professional',
        'work'=>'sometimes|in:shared,auditor,planner',
        'study'=>'sometimes|string|regex:/^[a-f0-9]{32}$/D',
        'remember'=>'sometimes|in:1',
    ]);
    try {
        $remembered=$request->hasSession()?$request->session()->get('pi-fe04-context-'.hash('sha256',(string)$user->tenant_id.':'.(string)$user->getAuthIdentifier()),[]):[];
        $region=$input['region']??($remembered['region']??'3471');
        $context=PlanningContext::context(['region'=>$region,'year'=>$input['year']??($remembered['year']??2025),'scope'=>PlanningContext::scopeFor($region)]);
    } catch (\InvalidArgumentException) {
        abort(422,'Konteks wilayah tidak valid.');
    }
    // Keep legacy section-only bookmarks inside the kajian pipeline.
    // Global area and local stage are separate navigational states.
    $section=$input['section']??'home';
    $area=$input['area']??($section==='home'?'home':'workspace');
    if($area==='workspace') {
        if($section==='home') $section='workspace';
    } else {
        $section=$area;
    }
    // Bare application entry is shared; legacy deep links without work remain Auditor.
    $work=$input['work']??($area==='home'?'shared':'auditor');
    if($work==='shared'){
        // Shared exploration has no private pipeline, recommendations or reports.
        abort_unless(in_array($area,['home','workspace','evidence','analysis','evaluation'],true),422);
        $section=$area;
    }elseif(in_array($area,['evidence','analysis'],true)){
        // Previous exploration bookmarks remain functional within the professional study.
        $section=$area;$area='workspace';
    }
    $study=$input['study']??'';$studyTitle='';
    if($study!==''){
        abort_unless($work!=='shared'&&in_array($user->role,['analyst','institution_admin'],true),403);
        $key=StudyStore::registryKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$work);
        $entry=StudyStore::findStudy(storage_path('app/pi-m15-private-drafts'),$key,$study);
        abort_unless($entry!==null,404);
        abort_unless($entry['region']===$context['region']&&(int)$entry['year']===(int)$context['year'],422);
        $studyTitle=$entry['title'];
    }elseif(isset($input['remember'])&&$request->hasSession()){
        $request->session()->put('pi-fe04-context-'.hash('sha256',(string)$user->tenant_id.':'.(string)$user->getAuthIdentifier()),['region'=>$context['region'],'year'=>$context['year']]);
    }
    return response()->view('pi-m15-product',[
        'context'=>$context,'regions'=>StudyStore::regionCatalogue(PlanningContext::REGIONS),'study'=>$study,'studyTitle'=>$studyTitle,
        'area'=>$area,'section'=>$section,'mode'=>$input['mode']??'guided','work'=>$work,
        'canWorkspace'=>PlanningContext::permitted((string)$user->role),
        'canDraft'=>in_array($user->role,['analyst','institution_admin'],true),
        'canAdmin'=>in_array($user->role,SecurityPolicy::ADMINS,true),
        'canReview'=>in_array($user->role,['reviewer','institution_admin'],true),
    ])->header('Cache-Control','private, no-store')
      ->header('X-Content-Type-Options','nosniff')
      ->header('Referrer-Policy','no-referrer')
      ->header('Content-Security-Policy',"default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
})->middleware(['auth','pi.tenant','throttle:30,1,pi-planning-'])->name('pi.m15.planning');

// A private, explicit draft write; no engine output or official publication.
Route::match(['get','post'],'/pi/planning/draft',function(Request $request){
    abort_unless(app()->environment('local')&&in_array($request->server('REMOTE_ADDR'),['127.0.0.1','::1'],true),403);
    $user=$request->user();
    abort_unless($user&&SecurityPolicy::identity($user->tenant_id??null,config('pi.tenant_id'),$user->role??null)&&in_array($user->role,['analyst','institution_admin'],true),403);
    $v=$request->validate(['region'=>'required|string|regex:/^[0-9]{4}$/D','year'=>'required|integer|min:1900|max:2100','work'=>'sometimes|in:auditor,planner','record'=>'sometimes|in:notes,performance,studies,evidence,analytical,pob,decision','study'=>'sometimes|string|regex:/^[a-f0-9]{32}$/D']);
    try{$c=PlanningContext::context(['region'=>$v['region'],'year'=>$v['year'],'scope'=>PlanningContext::scopeFor($v['region'])]);}catch(\InvalidArgumentException){abort(422);}
    $dir=storage_path('app/pi-m15-private-drafts');
    $store=\App\Services\Pi\Development\M15DraftStore::class;
    $work=$v['work']??'auditor';$record=$v['record']??'notes';
    $study=$v['study']??'';
    $registry=$store::registryKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$work);
    if($record==='studies'){
        abort_unless($study==='',422);
        try{
            $created=null;$conflict=false;
            if($request->isMethod('post')){
                $p=$request->validate(['version'=>'required|integer|min:0|max:2147483646','title'=>'required|string|max:60']);
                $new=$store::createStudy($dir,$registry,(int)$p['version'],$p['title'],$c);
                $d=$new['draft'];$conflict=$new['conflict'];$created=$new['id'];
            }else{$d=$store::read($dir,$registry);}
            $list=[];$labels=$store::regionCatalogue(PlanningContext::REGIONS);
            foreach($store::registry($d) as $entry){
                $ctx=PlanningContext::context(['region'=>$entry['region'],'year'=>$entry['year'],'scope'=>PlanningContext::scopeFor($entry['region'])]);
                $key=$store::studyKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$ctx,$work,'notes',$entry['id']);
                $list[]=$entry+['region_name'=>$labels[$entry['region']]??'Wilayah belum terpetakan']+$store::progress($store::read($dir,$key)['notes']);
            }
            return response()->json(['work'=>$work,'record'=>'studies','version'=>$d['version'],'studies'=>$list,'created'=>$created,'conflict'=>$conflict],$conflict?409:200)->header('Cache-Control','private, no-store');
        }catch(\InvalidArgumentException){abort(422,'Judul atau batas kajian tidak valid.');}catch(\Illuminate\Validation\ValidationException $e){throw $e;}catch(\Throwable){abort(503,'Daftar kajian belum tersedia.');}
    }
    if(in_array($record,['evidence','analytical','pob','decision'],true))abort_unless($study!=='',422);
    if($study!==''){
        $entry=$store::findStudy($dir,$registry,$study);
        abort_unless($entry!==null,404);
        abort_unless($entry['region']===$c['region']&&(int)$entry['year']===(int)$c['year'],422);
        $key=$store::studyKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$c,$work,$record,$study);
    }else $key=$store::scopedKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$c,$work,$record);
    if($record==='decision'){
        try{
            $d=$store::read($dir,$key);$conflict=false;
            $getRecord=fn($r)=>$store::read($dir,$store::studyKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$c,$work,$r,$study));
            $pd=$getRecord('pob');$ed=$getRecord('evidence');$ad=$getRecord('analytical');
            $pob=$store::pobUnpack($pd['notes']);
            $archiveEnabled=config('pi.document_evidence.enabled',false)===true;
            $refs=array_values(array_filter($store::evidenceList($ed),fn($item)=>$item['kind']==='fact'||$archiveEnabled));
            $analytics=$store::analyticalList($ad);
            $digest=hash('sha256',json_encode([$c,$study,$work,$pd['version'],$pob,$ed['version'],$refs,$ad['version'],$analytics],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $current=$store::decisionUnpack($d['notes']);
            if($request->isMethod('post')){
                $p=$request->validate(['version'=>'required|integer|min:0|max:2147483646','action'=>'required|in:save,prepare,reopen','model'=>'required_if:action,save|array','source_digest'=>'required_if:action,prepare|string|regex:/^[a-f0-9]{64}$/D']);
                if($d['version']!==(int)$p['version']||($p['action']==='prepare'&&($p['source_digest']??'')!==$digest))$conflict=true;
                else{
                    $notes=$store::decisionUpdate($current,$p['action'],$p['model']??null,$pob,$refs,$analytics,$digest);
                    $saved=$store::save($dir,$key,(int)$p['version'],$notes);$d=$saved['draft'];$conflict=$saved['conflict'];$current=$store::decisionUnpack($d['notes']);
                }
            }
            $choices=array_map(fn($r)=>['key'=>$r['key'],'label'=>$r['label'],'kind'=>$r['kind']],$refs);
            foreach($analytics as $a)$choices[]=['key'=>$a['receipt_sha256'],'label'=>$a['task'].' ('.$a['source_status'].')','kind'=>'analytical'];
            return response()->json(['context'=>$c,'work'=>$work,'study'=>$study,'record'=>'decision','version'=>$d['version'],'model'=>$current['model'],'prepared'=>$current['prepared'],'events'=>$current['events'],'references'=>$choices,'nodes'=>array_values(array_filter($pob['nodes'],fn($n)=>in_array($n['type'],['indicator','outcome','output','variable'],true))),'pob_assessment'=>$store::pobAssess($pob,$refs,$analytics),'assessment'=>$store::decisionAssess($current['model'],$pob,$refs,$analytics,$digest,$current['prepared']),'conflict'=>$conflict],$conflict?409:200)->header('Cache-Control','private, no-store');
        }catch(\Illuminate\Validation\ValidationException $e){throw $e;}catch(\InvalidArgumentException){abort(422,'Periksa alternatif, sumber, sasaran dan isian tindak lanjut.');}catch(\Throwable){abort(503,'Kajian keputusan belum tersedia.');}
    }
    if($record==='pob'){
        try{
            $d=$store::read($dir,$key);$conflict=false;
            $ek=$store::studyKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$c,$work,'evidence',$study);
            $ak=$store::studyKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$c,$work,'analytical',$study);
            $archiveEnabled=config('pi.document_evidence.enabled',false)===true;
            $refs=array_values(array_filter($store::evidenceList($store::read($dir,$ek)),fn($item)=>$item['kind']==='fact'||$archiveEnabled));
            $analytics=$store::analyticalList($store::read($dir,$ak));
            if($request->isMethod('post')){
                $p=$request->validate(['version'=>'required|integer|min:0|max:2147483646','model'=>'required|array']);
                $saved=$store::save($dir,$key,(int)$p['version'],$store::pobPack($p['model']));
                $d=$saved['draft'];$conflict=$saved['conflict'];
            }
            $model=$store::pobUnpack($d['notes']);
            $choices=array_map(fn($r)=>['key'=>$r['key'],'label'=>$r['label'],'kind'=>$r['kind']],$refs);
            foreach($analytics as $a)$choices[]=['key'=>$a['receipt_sha256'],'label'=>$a['task'].' ('.$a['source_status'].')','kind'=>'analytical'];
            return response()->json(['context'=>$c,'work'=>$work,'study'=>$study,'record'=>'pob','version'=>$d['version'],'model'=>$model,'references'=>$choices,'assessment'=>$store::pobAssess($model,$refs,$analytics),'conflict'=>$conflict],$conflict?409:200)->header('Cache-Control','private, no-store');
        }catch(\Illuminate\Validation\ValidationException $e){throw $e;}catch(\InvalidArgumentException){abort(422,'Periksa hubungan, formula, kode RKA unik dan batas isian.');}catch(\Throwable){abort(503,'Peta kinerja belum tersedia.');}
    }
    if($record==='analytical'){
        try{
            $d=$store::read($dir,$key);$conflict=false;
            if($request->isMethod('post')){
                $p=$request->validate(['version'=>'required|integer|min:0|max:2147483646','action'=>'required|in:save,remove','task'=>'required|in:'.implode(',',$store::ANALYTICAL_TASKS),'receipt_sha256'=>'required_if:action,save|string|regex:/^[a-f0-9]{64}$/D','generated_at'=>'required_if:action,save|string|max:40']);
                if($d['version']!==(int)$p['version'])$conflict=true;
                else{
                    $snapshot=null;
                    if($p['action']==='save'){
                        $params=['region'=>$c['region'],'year'=>$c['year'],'scope'=>$c['scope'],'run'=>'task','task'=>$p['task'],'step'=>6,'download'=>'1'];
                        $sub=$request->duplicate($params,[]);$sub->setMethod('GET');$sub->setUserResolver($request->getUserResolver());
                        $engine=(new \App\Http\Controllers\M12WorkspaceController)($sub);
                        $snapshot=$store::analyticalSnapshot($engine->getData(true),$c,$p['task'],$p['receipt_sha256'],$p['generated_at']);
                    }
                    $saved=$store::changeAnalytical($dir,$key,(int)$p['version'],$p['task'],$snapshot);$d=$saved['draft'];$conflict=$saved['conflict'];
                }
            }
            return response()->json(['context'=>$c,'work'=>$work,'study'=>$study,'record'=>'analytical','version'=>$d['version'],'items'=>$store::analyticalList($d),'conflict'=>$conflict,'semantic_join'=>'HOLD','production_admission'=>false],$conflict?409:200)->header('Cache-Control','private, no-store');
        }catch(\Illuminate\Validation\ValidationException $e){throw $e;}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}catch(\InvalidArgumentException){abort(422,'Hasil berubah atau kedaluwarsa. Tampilkan analisis kembali.');}catch(\Throwable){abort(503,'Rujukan analisis belum tersedia.');}
    }
    // Same existing route and authorization; selected sources are re-read on the server.
    if($record==='evidence'){
        $archiveEnabled=config('pi.document_evidence.enabled',false)===true;
        try{
            $d=$store::read($dir,$key);$conflict=false;
            if($request->isMethod('post')){
                $p=$request->validate(['version'=>'required|integer|min:0|max:2147483646','action'=>'required|in:add,remove','kind'=>'required_if:action,add|in:fact,archive','source_id'=>'required_if:action,add|string|max:120','source_sha256'=>'required_if:action,add|string|regex:/^[a-f0-9]{64}$/D','row_sha256'=>'sometimes|string|regex:/^[a-f0-9]{64}$/D','query'=>'sometimes|string|max:120','remove_key'=>'required_if:action,remove|string|regex:/^[a-f0-9]{64}$/D']);
                if($d['version']!==(int)$p['version'])$conflict=true;
                else{
                    $ref=null;$remove=null;
                    if($p['action']==='remove')$remove=$p['remove_key'];
                    else {
                        $kind=$p['kind'];$query=trim($p['query']??'');$id=$p['source_id'];
                        if($kind==='archive'&&(!$archiveEnabled||!preg_match('/^[a-fA-F0-9]{64}$/D',$id)||$query===''))abort(403);
                        $params=['region'=>$c['region'],'year'=>$c['year'],'scope'=>$c['scope'],'run'=>$query===''?'analysis':'search','step'=>5,'download'=>'1'];
                        if($query!=='')$params['query']=$query;
                        if($kind==='archive')$params['archive']=$id;
                        $sub=$request->duplicate($params,[]);$sub->setMethod('GET');$sub->setUserResolver($request->getUserResolver());
                        $engine=(new \App\Http\Controllers\M12WorkspaceController)($sub);
                        $receipt=$engine->getData(true);
                        $ref=$store::evidenceReference($receipt,$c,$kind,$id,$p['source_sha256'],$p['row_sha256']??'');
                    }
                    $saved=$store::changeEvidence($dir,$key,(int)$p['version'],$ref,$remove);$d=$saved['draft'];$conflict=$saved['conflict'];
                }
            }
            $visible=array_values(array_filter($store::evidenceList($d),fn($item)=>$item['kind']==='fact'||$archiveEnabled));
            return response()->json(['context'=>$c,'work'=>$work,'record'=>'evidence','study'=>$study,'version'=>$d['version'],'items'=>$visible,'conflict'=>$conflict,'reference_only'=>true,'semantic_join'=>'HOLD','production_admission'=>false],$conflict?409:200)->header('Cache-Control','private, no-store');
        }catch(\Illuminate\Validation\ValidationException $e){throw $e;}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}catch(\InvalidArgumentException){abort(422,'Sumber berubah, tidak ditemukan, atau batas daftar tercapai.');}catch(\Throwable){abort(503,'Rujukan bukti belum tersedia.');}
    }
    $result=function(array $d,bool $conflict)use($c,$work,$record,$store,$study){
        $payload=['context'=>$c,'work'=>$work,'record'=>$record,'conflict'=>$conflict,'study'=>$study];
        if($record==='performance'){
            $p=$store::unpackPerformance($d['notes']);
            $payload+=['version'=>$d['version'],'updated_at'=>$d['updated_at'],'performance'=>$p,'assessment'=>$store::performanceAssessment($p)];
        }else{$payload['draft']=$d;}
        return response()->json($payload,$conflict?409:200)->header('Cache-Control','private, no-store');
    };
    if($request->isMethod('post')){
        if($record==='performance'){
            $rules=['version'=>'required|integer|min:0|max:2147483646','performance'=>'required|array:'.implode(',',$store::PERFORMANCE_FIELDS)];
            foreach($store::PERFORMANCE_FIELDS as $field)$rules['performance.'.$field]='nullable|string|max:150';
        }else{
            $rules=['version'=>'required|integer|min:0|max:2147483646','notes'=>'required|array:title,question,evidence,analysis,evaluation,recommendation,conclusion'];
            foreach($store::FIELDS as $field)$rules['notes.'.$field]='nullable|string|max:'.($field==='title'?100:2000);
        }
        $p=$request->validate($rules);
        try{
            $notes=$record==='performance'?$store::packPerformance($p['performance']):$p['notes'];
            $r=$store::save($dir,$key,(int)$p['version'],$notes);
            return $result($r['draft'],$r['conflict']);
        }catch(\InvalidArgumentException){abort(422,'Catatan tidak valid.');}catch(\Throwable){abort(503,'Penyimpanan draf tidak tersedia.');}
    }
    try{return $result($store::read($dir,$key),false);}catch(\Throwable){abort(503,'Draf tidak dapat dibaca.');}
})->middleware(['auth','pi.tenant','throttle:20,1,pi-planning-draft-'])->name('pi.m15.draft');
