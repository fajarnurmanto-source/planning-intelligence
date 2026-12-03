<?php
declare(strict_types=1);
// This script runs only in a disposable hosted fixture, never the owner runtime.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||getenv('DB_DATABASE')!==':memory:')throw new RuntimeException('FIXTURE_ENV_HOLD');
$root=getcwd();
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$mode=$argv[1]??'';
if(!in_array($mode,['disabled','enabled'],true))throw new RuntimeException('SMOKE_MODE_HOLD');
$expected=$mode==='enabled';
if((bool)config('pi_discovery.enabled')!==$expected||(bool)config('pi_discovery.scheduled')!==$expected||config('pi_discovery.scheduled_quarantine'))throw new RuntimeException('SCHEDULE_FLAGS_HOLD');
$schedule=$app->make(\Illuminate\Console\Scheduling\Schedule::class);
$events=[];
foreach($schedule->events() as $e){
    $command=$e->command??'';
    $description=$e->description??'';
    if(str_contains($command,'pi:discovery:')||str_starts_with($description,'pi-discovery:'))$events[]=['command'=>$command,'description'=>$description,'expression'=>$e->expression];
}
if(!$expected&&count($events)!==0)throw new RuntimeException('DISABLED_SCHEDULE_HOLD');
if($expected&&count($events)!==count((new \App\Services\Pi\Discovery\OfficialSourceRegistry)->seeds())+3)throw new RuntimeException('ENABLED_SCHEDULE_COUNT_HOLD');
$exit=\Illuminate\Support\Facades\Artisan::call('pi:discovery:coverage');
if($exit!==0)throw new RuntimeException('COVERAGE_COMMAND_HOLD');
$r=json_decode(trim(\Illuminate\Support\Facades\Artisan::output()),true,64,JSON_THROW_ON_ERROR);
if($r['administrative_denominator']!==552||$r['jurisdictions_with_historical_hash_verified_urls']!==0||$r['scope_complete']!==false||$r['production_admission']!=='DENIED')throw new RuntimeException('EMPTY_COVERAGE_CONTRACT_HOLD');
$routes=\Illuminate\Support\Facades\Route::getRoutes();
foreach(['auth.login','auth.setup-status','auth.session','auth.logout'] as $name)if(!$routes->getByName($name))throw new RuntimeException('AUTH_ROUTE_HOLD');
echo 'PI_M01_OWNER_SMOKE='.json_encode(['mode'=>$mode,'schedule_events'=>count($events),'coverage_denominator'=>$r['administrative_denominator'],'acquired_jurisdictions'=>0,'auth_routes'=>'PASS','network_executed'=>false,'runtime_deployment'=>'NONE'],JSON_THROW_ON_ERROR).PHP_EOL;
