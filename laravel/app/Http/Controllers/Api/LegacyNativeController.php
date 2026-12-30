<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;

use App\Services\PlanningIntelligence\LegacyNativeBackend;
use App\Services\PlanningIntelligence\LegacyTenantBinding;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use PDO;
use RuntimeException;

final class LegacyNativeController
{
    public static function connect(array $c, string $tenant): PDO
    {
        // Historical data must never replace the application's auth/default connection.
        $database = $c['database_path'] ?? null;
        if (!is_string($database) || !is_file($database) || ($database=realpath($database))===false) {
            throw new RuntimeException('Verified legacy database required', 503);
        }
        $default = \Illuminate\Support\Facades\DB::connection();
        $defaultPath = $default->getDriverName()==='sqlite' ? realpath((string)$default->getDatabaseName()) : false;
        $normalize = static fn(string $p): string => PHP_OS_FAMILY==='Windows' ? strtolower(str_replace('\\','/',$p)) : $p;
        if ($defaultPath!==false && $normalize($defaultPath)===$normalize($database)) {
            throw new RuntimeException('Legacy database must be separate from application database',503);
        }
        $name = 'pi_legacy_native';
        $settings = ['driver'=>'sqlite','database'=>$database,'prefix'=>'','foreign_key_constraints'=>true];
        if (config('database.connections.'.$name)!==$settings) {
            \Illuminate\Support\Facades\DB::purge($name);
            config(['database.connections.'.$name=>$settings]);
        }
        $connection = \Illuminate\Support\Facades\DB::connection($name);
        if ($connection->getDriverName()!=='sqlite' || $normalize((string)realpath($connection->getDatabaseName()))!==$normalize($database)) {
            throw new RuntimeException('Legacy connection identity HOLD',503);
        }
        $pdo = $connection->getPdo();
        \App\Services\PlanningIntelligence\LegacyRetirementGate::assertExistingSchema($pdo);
        LegacyTenantBinding::assertBound($pdo, $tenant, $c['data_root'] ?? null);
        return $pdo;
    }
    public function handle(Request $r,?string $id=null): JsonResponse
    {
        abort_unless(in_array($r->ip(),['127.0.0.1','::1'],true),403);
        abort_unless(in_array($r->user()?->role,['superadmin','institution_admin'],true),403);
        abort_unless(config('pi_legacy.enabled')===true,503,'Legacy native cutover not enabled');
        $tenant=$r->user()?->tenant_id;
        abort_unless(LegacyTenantBinding::allows($tenant, config('pi.tenant_id')),403);
        $c=config('pi_legacy');$action=$r->route()->defaults['legacy_action']??'';
        $uuid=['required','uuid'];$optUuid=['nullable','uuid'];
        $file=['required','file','max:81920'];$label=['nullable','string','max:100'];
        $v=match($action){
            'createProject'=>$r->validate(['jurisdiction_name'=>['required','string','min:2','max:255'],'jurisdiction_level'=>['sometimes','string','max:50'],'period_name'=>['required','string','min:2','max:150'],'start_year'=>['required','integer','between:1900,2200'],'end_year'=>['required','integer','between:1900,2200']]),
            'upload'=>$r->validate(['jurisdiction_id'=>$uuid,'planning_period_id'=>$optUuid,'doc_type'=>['required','string','max:80'],'title'=>['required','string','max:500'],'version_label'=>$label,'file'=>$file]),
            'uploadVersion'=>$r->validate(['version_label'=>$label,'file'=>$file]),
            'createRegulation'=>$r->validate(['title'=>['required','string','max:500'],'regulation_type'=>['required','string','max:80'],'number'=>['nullable','string','max:100'],'year'=>['nullable','integer'],'jurisdiction_scope'=>['sometimes','string','max:255'],'sector_scope'=>['sometimes','string','max:255'],'status'=>['sometimes','string','max:50'],'valid_from'=>['nullable','date_format:Y-m-d'],'valid_to'=>['nullable','date_format:Y-m-d'],'source_url'=>['nullable','string','max:4000'],'file'=>['nullable','file','max:81920']]),
            'createAudit'=>$r->validate(['jurisdiction_id'=>$uuid,'planning_period_id'=>$optUuid,'title'=>['required','string','max:500'],'audit_type'=>['sometimes','string','max:100']]),
            'setting'=>$r->validate(['value'=>['present','string','max:65536']]),
            'units'=>$r->validate(['offset'=>['sometimes','integer'],'limit'=>['sometimes','integer']]),
            'events'=>$r->validate(['limit'=>['sometimes','integer']]),
            default=>[]
        };
        $f=$r->file('file');$upload=$f?['name'=>$f->getClientOriginalName(),'tmp'=>$f->getRealPath(),'mime'=>$f->getClientMimeType()]:null;
        try {
            $b=new LegacyNativeBackend(self::connect($c,$tenant),$c['data_root'],$c['ai_provider']);
            $result=match($action){
                'health'=>$b->health(),'projects'=>$b->projects(),'createProject'=>$b->createProject($v),
                'documents'=>$b->documents(),'upload'=>$b->upload($v,$upload),'versions'=>$b->versions($id),
                'uploadVersion'=>$b->upload($v,$upload,$id),'parse'=>$b->parse($id,$r->boolean('force')),
                'runs'=>$b->runs($id),'run'=>$b->run($id),'units'=>$b->units($id,(int)($v['offset']??0),(int)($v['limit']??200)),
                'regulations'=>$b->regulations(),'createRegulation'=>$b->createRegulation($v,$upload),
                'audits'=>$b->audits(),'createAudit'=>$b->createAudit($v),'events'=>$b->events((int)($v['limit']??100)),
                'settings'=>$b->settings(),'setting'=>strlen($id)<=100?$b->setting($id,$v['value']):throw new RuntimeException('Invalid setting key',422),
                default=>throw new RuntimeException('Not found',404)
            };
            return response()->json($result)->header('Cache-Control','private, no-store');
        }catch(\PDOException $e){report($e);return response()->json(['detail'=>'Legacy database unavailable'],503);}
        catch(RuntimeException $e){$status=(int)$e->getCode();if(!in_array($status,[400,404,409,422,503],true)){$status=503;return response()->json(['detail'=>'Native backend HOLD'],$status);}return response()->json(['detail'=>$e->getMessage()],$status);}
    }
}
