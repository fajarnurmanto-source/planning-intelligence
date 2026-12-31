<?php
declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Services\Pi\Development\M12Integration as PlanningContext;
use App\Services\Pi\Security\SecurityPolicy;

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
    ]);
    try {
        $region=$input['region']??'3471';
        $context=PlanningContext::context(['region'=>$region,'year'=>$input['year']??2025,'scope'=>PlanningContext::scopeFor($region)]);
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
    return response()->view('pi-m15-product',[
        'context'=>$context,'regions'=>PlanningContext::REGIONS,
        'area'=>$area,'section'=>$section,'mode'=>$input['mode']??'guided',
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
    $v=$request->validate(['region'=>'required|string|regex:/^[0-9]{4}$/D','year'=>'required|integer|min:1900|max:2100']);
    try{$c=PlanningContext::context(['region'=>$v['region'],'year'=>$v['year'],'scope'=>PlanningContext::scopeFor($v['region'])]);}catch(\InvalidArgumentException){abort(422);}
    $dir=storage_path('app/pi-m15-private-drafts');
    $key=\App\Services\Pi\Development\M15DraftStore::ownerKey((string)$user->tenant_id,(string)$user->getAuthIdentifier(),$c);
    if($request->isMethod('post')){
        $rules=['version'=>'required|integer|min:0|max:2147483646','notes'=>'required|array:title,question,evidence,analysis,evaluation,recommendation,conclusion'];
        foreach(\App\Services\Pi\Development\M15DraftStore::FIELDS as $field)$rules['notes.'.$field]='nullable|string|max:'.($field==='title'?100:2000);
        $p=$request->validate($rules);
        try{$r=\App\Services\Pi\Development\M15DraftStore::save($dir,$key,(int)$p['version'],$p['notes']);}catch(\InvalidArgumentException){abort(422,'Catatan tidak valid.');}catch(\Throwable){abort(503,'Penyimpanan draf tidak tersedia.');}
        return response()->json(['context'=>$c,'draft'=>$r['draft'],'conflict'=>$r['conflict']],$r['conflict']?409:200)->header('Cache-Control','private, no-store');
    }
    try{$d=\App\Services\Pi\Development\M15DraftStore::read($dir,$key);}catch(\Throwable){abort(503,'Draf tidak dapat dibaca.');}
    return response()->json(['context'=>$c,'draft'=>$d,'conflict'=>false])->header('Cache-Control','private, no-store');
})->middleware(['auth','pi.tenant','throttle:20,1,pi-planning-draft-'])->name('pi.m15.draft');
