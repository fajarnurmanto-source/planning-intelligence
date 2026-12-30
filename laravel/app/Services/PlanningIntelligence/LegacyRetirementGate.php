<?php
declare(strict_types=1);

namespace App\Services\PlanningIntelligence;

use PDO;
use RuntimeException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;

final class LegacyRetirementGate
{
    public const TABLES = ['jurisdictions','planning_periods','documents','document_versions','parsing_runs','source_units','regulations','audits','audit_events','app_settings'];
    public const REQUIRED_COLUMNS = [
        'jurisdictions'=>['id','name','level','created_at'],
        'planning_periods'=>['id','jurisdiction_id','name','start_year','end_year','created_at'],
        'documents'=>['id','jurisdiction_id','planning_period_id','doc_type','title','original_name','relative_path','sha256','size_bytes','version_label','uploaded_at'],
        'document_versions'=>['id','document_id','version_number','version_label','original_name','relative_path','sha256','size_bytes','mime_type','file_extension','source_kind','supersedes_version_id','uploaded_at','created_at'],
        'parsing_runs'=>['id','document_version_id','parser_name','parser_version','parser_config','parser_config_sha256','input_sha256','run_fingerprint','status','page_count','source_unit_count','result_sha256','error_message','started_at','completed_at','created_at'],
        'source_units'=>['id','parsing_run_id','document_version_id','parent_unit_id','unit_type','sequence_index','ordinal_in_parent','page_start','page_end','section_path','locator','structural_path','raw_text','normalized_text','content_sha256','unit_fingerprint','created_at'],
        'regulations'=>['id','title','regulation_type','number','year','jurisdiction_scope','sector_scope','status','valid_from','valid_to','source_url','original_name','relative_path','sha256','created_at'],
        'audits'=>['id','jurisdiction_id','planning_period_id','title','audit_type','status','created_at'],
        'audit_events'=>['id','event_type','entity_type','entity_id','message','metadata','previous_hash','event_hash','created_at'],
        'app_settings'=>['key','value','updated_at'],
    ];

    public static function assertExistingSchema(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new RuntimeException('Legacy native SQLite only',503);
        }
        foreach (self::REQUIRED_COLUMNS as $table=>$columns) {
            $actual=$pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC);
            if (array_diff($columns,array_column($actual,'name'))) {
                throw new RuntimeException('Existing legacy schema not qualified: '.$table,503);
            }
        }
    }

    public static function inventory(string $root): array
    {
        $root=rtrim(str_replace('\\','/',realpath($root)?:$root),'/');
        $files=[];$scanErrors=[];
        foreach (['app','routes','config','public','resources','scripts'] as $dir) {
            $base=$root.'/'.$dir;
            if (!is_dir($base)) { $scanErrors[]=$dir; continue; }
            try {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS)) as $f) {
                    if (!$f->isFile() || $f->isLink() || !preg_match('/\.(?:php|html?|js|mjs|ts|tsx|jsx|vue|ps1|bat|cmd|py)$/i',$f->getFilename())) {continue;}
                    $path=str_replace('\\','/',$f->getPathname());$rel=substr($path,strlen($root)+1);
                    if ($f->getExtension()==='py') {$files[$rel]=null;continue;}
                    if ($f->getSize()>12*1024*1024) {$scanErrors[]=$rel;continue;}
                    $raw=@file_get_contents($path);
                    if ($raw===false) {$scanErrors[]=$rel;continue;}
                    $files[$rel]=$raw;
                }
            } catch (\Throwable) {$scanErrors[]=$dir;}
        }
        foreach (glob($root.'/*.ps1')?:[] as $path) {
            $raw=@file_get_contents($path);$rel=basename($path);
            if ($raw===false) {$scanErrors[]=$rel;}else{$files[$rel]=$raw;}
        }
        ksort($files,SORT_STRING);
        $refs=[];$api=[];$python=[];$pys=[];$pages=[];
        $endpoint='~/(?:api/)(?:projects|documents|regulations|audits|events|settings|document-versions|parsing-runs)(?=[/?#\x22\x27`\s]|$)~i';
        foreach ($files as $rel=>$raw) {
            if ($raw===null) {$pys[]=$rel;continue;}
            if (str_starts_with($rel,'public/')&&preg_match('/\.html?$/i',$rel)) {
                $pages[]=$rel;
                preg_match_all('~<script\b[^>]*\bsrc\s*=\s*["\x27]([^"\x27]+)["\x27]~i',$raw,$matches);
                foreach ($matches[1] as $src) {
                    $src=explode('?',explode('#',$src,2)[0],2)[0];
                    if ($src===''||preg_match('~^(?:[a-z]+:|//)~i',$src)) {continue;}
                    $path=str_starts_with($src,'/')?'public/'.ltrim($src,'/'):dirname($rel).'/'.preg_replace('~^\./~','',$src);
                    $refs[$path][]=$rel;
                }
            }
            if (preg_match_all($endpoint,$raw,$m,PREG_OFFSET_CAPTURE)) {
                if (!preg_match('~(?:LegacyNative|LegacyRetirementGate|pi-legacy-native\.php)~',$rel)) {
                    foreach ($m[0] as [$match,$off]) {$api[$rel]['endpoints'][strtolower($match)]=true;$api[$rel]['count']=($api[$rel]['count']??0)+1;$api[$rel]['first_line']??=substr_count(substr($raw,0,$off),"\n")+1;}
                }
            }
            if (preg_match('~(?:\bpython(?:3|\.exe)?\b|\.py\b)~i',$raw,$m,PREG_OFFSET_CAPTURE)) {
                if (!preg_match('~LegacyRetirementGate\.php$~',$rel)) {$python[]=['path'=>$rel,'line'=>substr_count(substr($raw,0,$m[0][1]),"\n")+1,'scope'=>str_starts_with($rel,'scripts/')?'standalone_or_historical':'application_or_launcher'];}
            }
        }
        $consumers=[];
        foreach ($api as $rel=>$data) {
            $consumers[]=['path'=>$rel,'endpoints'=>array_keys($data['endpoints']),'hits'=>$data['count'],'first_line'=>$data['first_line'],'html_entries'=>$refs[$rel]??[],'classification'=>isset($refs[$rel])?'HTML_REFERENCED_CONSUMER':'STATIC_REFERENCE_REQUIRES_REVIEW'];
        }
        return ['files_scanned'=>count($files),'html_entries'=>count($pages),'legacy_consumers'=>$consumers,'python_sources'=>$pys,'python_call_candidates'=>$python,'scan_errors'=>$scanErrors];
    }

    public static function decision(array $audit,bool $dbOk,string $driver,bool $oldPort,bool $legacyEnabled): array
    {
        if ($legacyEnabled || !$dbOk || !in_array($driver,['sqlite','mysql'],true) || $audit['scan_errors']) {
            return ['install_candidate'=>false,'state'=>'CANDIDATE_PREFLIGHT_HOLD','retirement'=>'HOLD'];
        }
        if ($oldPort) {
            return ['install_candidate'=>false,'state'=>'LEGACY_PORT_ACTIVE_REVIEW_REQUIRED','retirement'=>'HOLD'];
        }
        $state=$audit['legacy_consumers']?'LEGACY_CONSUMERS_PRESENT_REPLACEMENT_DISABLED':'LEGACY_OFFLINE_NO_STATIC_CONSUMER_PROOF';
        return ['install_candidate'=>true,'state'=>$state,'retirement'=>'HOLD'];
    }
}
