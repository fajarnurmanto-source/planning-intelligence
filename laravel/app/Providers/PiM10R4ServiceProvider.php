<?php
namespace App\Providers;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
class PiM10R4ServiceProvider extends ServiceProvider {
    public function boot(): void {
        if ($this->app->environment('local')) {
            Route::get('/pi-m10-r5/evaluation',function(){return view('pi-m10-r5.evaluation');})
                ->middleware(['web','auth',\App\Http\Middleware\EnsurePiTenantAccess::class])->name('pi.m10.r5.evaluation');
        }
        if ($this->app->environment('local')) {
            Route::get('/pi-m10-r15/evaluation-results',function(){
                $path=resource_path('pi-m10-r15/evaluation-results.html');
                $body=is_file($path)?file_get_contents($path):false;
                if ($body===false||hash('sha256',$body)!=='eebf6e2b68b210faa19c3cdf54311af03398d402d97302e11b12af5fc0694d30') return response('Evidence snapshot unavailable',503);
                return response()->stream(static function() use ($body): void { echo $body; },200,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'"]);
            })->middleware(['web','auth',\App\Http\Middleware\EnsurePiTenantAccess::class])->name('pi.m10.r15.evaluation.results');
        }
        if ($this->app->environment('local')) {
            Route::get('/pi-m10-r19/analysis',function(Request $r) {
                abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
                return response()->view('pi-m10-r19.task')->header('Cache-Control','private, no-store');
            })->middleware(['web','auth',\App\Http\Middleware\EnsurePiTenantAccess::class])->name('pi.m10.r19.analysis');
            Route::post('/api/pi-m10-r19/task',function(Request $r) {
                abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
                $guard=['status'=>'HOLD','actual_inference'=>'HOLD','production_admission'=>false];
                try {
                    $input=json_encode($r->json()->all(),JSON_THROW_ON_ERROR);
                    if(strlen($input)>100000) return response()->json($guard,422);
                    $data=base_path('scripts/pi-m10-r19/public_receipts.json');
                    if(!is_file($data)||hash_file('sha256',$data)!=='3b8407b9940cb8774122283b450f2d8dc931c03d1fb3af0dbbddc1189edef839') return response()->json($guard,503);
                    $j=\App\Services\Pi\Development\M10NativeTask::dispatch($r->json()->all(),$data);
                    if(($j['actual_inference']??null)!=='HOLD'||($j['production_admission']??true)!==false) throw new \RuntimeException('Contract');
                    return response()->json($j,($j['status']??null)==='OK'?200:422)->header('Cache-Control','private, no-store');
                } catch(\Throwable $e) {return response()->json($guard,422)->header('Cache-Control','private, no-store');}
            })->middleware(['web','auth',\App\Http\Middleware\EnsurePiTenantAccess::class,'throttle:5,1'])->name('pi.m10.r19.task');
        }
        // Diagnostic feature only, local environment. No server-side dataset lookup or file paths from user.
        if (!$this->app->environment('local')) return;
        Route::post('/api/pi-m10-r4/diagnostic',function(Request $r) {
            $op=$r->input('operation');$payload=$r->input('payload');
            if (!is_string($op)||!in_array($op,['forecast_r3','sae','did','portfolio'],true)||!is_array($payload)) return response()->json(['status'=>'HOLD'],422);
            $n=match($op) {
                'forecast_r3'=>is_array($payload['values']??null)?count($payload['values']):0,
                'sae'=>is_array($payload['direct']??null)?count($payload['direct']):0,
                'did'=>is_array($payload['rows']??null)?count($payload['rows']):0,
                'portfolio'=>is_array($payload['items']??null)?count($payload['items']):0,
            };
            $max=match($op){'forecast_r3'=>150,'sae'=>100,'did'=>400,'portfolio'=>50};
            if ($n<1||$n>$max) return response()->json(['status'=>'HOLD'],422);
            if ($op==='sae') $payload['reps']=99;
            try {
                $input=json_encode(['operation'=>$op,'payload'=>$payload],JSON_THROW_ON_ERROR);
                if(strlen($input)>100000) return response()->json(['status'=>'HOLD'],422);
                if ($op==='forecast_r3') {
                    $j=['operation'=>$op,'result'=>\App\Services\Pi\Development\M10NativeRollingForecast::calculate($payload['values'],$payload['horizon']??1,$payload['season']??null),'actual_inference'=>'HOLD','production_admission'=>false];
                } else {
                    $result=match($op){
                        'sae'=>\App\Services\Pi\Development\M10NativeSae::calculate($payload),
                        'did'=>\App\Services\Pi\Development\M10NativeAdvanced::did($payload),
                        'portfolio'=>\App\Services\Pi\Development\M10NativeAdvanced::portfolio($payload),
                    };
                    $j=['operation'=>$op,'result'=>$result,'actual_inference'=>'HOLD','production_admission'=>false];
                }
                if(($j['operation']??null)!==$op||($j['actual_inference']??null)!=='HOLD'||($j['production_admission']??true)!==false) throw new \RuntimeException('Contract');
                return response()->json($j);
            } catch(\Throwable $e) { return response()->json(['status'=>'HOLD','message'=>'Diagnostic execution unavailable'],422); }
        })->middleware(['web','auth',\App\Http\Middleware\EnsurePiTenantAccess::class,'throttle:5,1'])->name('pi.m10.r4.diagnostic');
    }
}
