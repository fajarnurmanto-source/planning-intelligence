<?php
declare(strict_types=1);
namespace App\Services\PlanningIntelligence;

use PDO;
use RuntimeException;
use Throwable;
use DateTimeImmutable;
use DateTimeZone;

final class LegacyNativeBackend
{
    public function __construct(private PDO $db,private string $dataRoot,private string $provider='NO_AI')
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new RuntimeException('Legacy native SQLite only',503);
        }
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }
    public const ENDPOINTS=[
        ['GET','/health','health'],['GET','/api/projects','projects'],['POST','/api/projects','createProject'],
        ['GET','/api/documents','documents'],['POST','/api/documents','upload'],
        ['GET','/api/documents/{id}/versions','versions'],['POST','/api/documents/{id}/versions','uploadVersion'],
        ['POST','/api/document-versions/{id}/parse','parse'],['GET','/api/document-versions/{id}/parsing-runs','runs'],
        ['GET','/api/parsing-runs/{id}','run'],['GET','/api/parsing-runs/{id}/source-units','units'],
        ['GET','/api/regulations','regulations'],['POST','/api/regulations','createRegulation'],
        ['GET','/api/audits','audits'],['POST','/api/audits','createAudit'],['GET','/api/events','events'],
        ['GET','/api/settings','settings'],['PUT','/api/settings/{id}','setting']
    ];
    public static function uuid(): string {$b=random_bytes(16);$b[6]=chr(ord($b[6])&15|64);$b[8]=chr(ord($b[8])&63|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
    private static function now(): string {return (new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');}
    private static function iso(?string $value): ?string {if($value===null){return null;}$d=new DateTimeImmutable($value);return $d->format('Y-m-d\TH:i:s').($d->format('u')==='000000'?'':'.'.$d->format('u')).$d->format('P');}
    private function rows(string $sql,array $args=[]): array {$s=$this->db->prepare($sql);$s->execute($args);return $s->fetchAll();}
    private function one(string $sql,array $args=[]): ?array {return $this->rows($sql,$args)[0]??null;}
    private function exec(string $sql,array $args=[]): void {$s=$this->db->prepare($sql);$s->execute($args);}
    private function insert(string $table,array $d): void {$cols=array_keys($d);$this->exec('INSERT INTO '.$table.' ('.implode(',',$cols).') VALUES ('.implode(',',array_fill(0,count($cols),'?')).')',array_values($d));}
    private function update(string $table,array $d,string $id): void {$this->exec('UPDATE '.$table.' SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($d))).' WHERE id=?',[...array_values($d),$id]);}
    private function requireRow(string $table,string $id,string $label): array
    {
        if(!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD',$id)){throw new RuntimeException('Invalid UUID',422);}
        return $this->one('SELECT * FROM '.$table.' WHERE id=?',[$id])??throw new RuntimeException($label.' not found',404);
    }
    private function tx(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $r=$fn();$this->db->commit();return $r;
        }catch(Throwable $e){if($this->db->inTransaction()){$this->db->rollBack();}throw $e;}
    }
    public static function eventHash(string $type,string $message,?string $entity,?string $id,array $meta,?string $previous): string
    {
        return hash('sha256',LegacyNativeParser::canonical(['event_type'=>$type,'entity_type'=>$entity,'entity_id'=>$id,'message'=>$message,'metadata'=>(object)$meta,'previous_hash'=>$previous],true));
    }
    private function event(string $type,string $message,string $entity,string $id,array $meta): void
    {
        $previous=$this->one('SELECT event_hash FROM audit_events ORDER BY id DESC LIMIT 1')['event_hash']??null;
        $this->insert('audit_events',['event_type'=>$type,'entity_type'=>$entity,'entity_id'=>$id,'message'=>$message,'metadata'=>LegacyNativeParser::canonical((object)$meta),'previous_hash'=>$previous,'event_hash'=>self::eventHash($type,$message,$entity,$id,$meta,$previous),'created_at'=>self::now()]);
    }
    private static function pick(array $r,string $fields): array {return array_intersect_key($r,array_flip(explode(' ',$fields)));}
    private static function cast(array $r): array
    {
        foreach(['id','version_number','latest_version_number','size_bytes','start_year','end_year','year','page_count','source_unit_count','sequence_index','ordinal_in_parent','page_start','page_end'] as $k){if(isset($r[$k])&&is_numeric($r[$k])&&($k!=='id'||ctype_digit((string)$r[$k]))){$r[$k]=(int)$r[$k];}}
        foreach(['created_at','uploaded_at','started_at','completed_at'] as $k){if(array_key_exists($k,$r)){$r[$k]=self::iso($r[$k]);}}
        foreach(['section_path','locator','metadata'] as $k){if(isset($r[$k])&&is_string($r[$k])){$r[$k]=json_decode($r[$k],false,512,JSON_THROW_ON_ERROR);}}
        return $r;
    }
    private function list(string $sql,array $args,string $fields): array {return array_map(fn($r)=>self::cast(self::pick($r,$fields)),$this->rows($sql,$args));}
    public function health(): array {return ['status'=>'ok','version'=>'0.1.0-alpha.2','ai_provider'=>$this->provider,'capability'=>'DETERMINISTIC_DOCUMENT_PARSING'];}
    public function projects(): array {
        $r=$this->list('SELECT * FROM jurisdictions ORDER BY created_at DESC',[],'id name level');
        foreach($r as &$j){$j['periods']=$this->list('SELECT * FROM planning_periods WHERE jurisdiction_id=? ORDER BY start_year',[$j['id']],'id name start_year end_year');}return $r;
    }
    public function createProject(array $p): array
    {
        if($p['end_year']<$p['start_year']){throw new RuntimeException('End year must be >= start year',400);}
        return $this->tx(function()use($p){
            $name=trim($p['jurisdiction_name']);$level=$p['jurisdiction_level']??'CITY';$period=trim($p['period_name']);
            $j=$this->one('SELECT * FROM jurisdictions WHERE lower(name)=lower(?) AND level=? ORDER BY created_at ASC LIMIT 1',[$name,$level]);
            $jid=$j['id']??self::uuid();if(!$j){$this->insert('jurisdictions',['id'=>$jid,'name'=>$name,'level'=>$level,'created_at'=>self::now()]);}
            $existing=$this->one('SELECT id FROM planning_periods WHERE jurisdiction_id=? AND lower(name)=lower(?) AND start_year=? AND end_year=?',[$jid,$period,$p['start_year'],$p['end_year']]);
            if($existing){return ['jurisdiction_id'=>$jid,'period_id'=>$existing['id'],'created'=>false];}
            $pid=self::uuid();$this->insert('planning_periods',['id'=>$pid,'jurisdiction_id'=>$jid,'name'=>$period,'start_year'=>$p['start_year'],'end_year'=>$p['end_year'],'created_at'=>self::now()]);
            $this->event('PROJECT_CREATED',"Project ".($j['name']??$name)." / $period created",'jurisdiction',$jid,['period_id'=>$pid]);return ['jurisdiction_id'=>$jid,'period_id'=>$pid,'created'=>true];
        });
    }
    public function documents(): array {return $this->list('SELECT d.*, (SELECT v.id FROM document_versions v WHERE v.document_id=d.id ORDER BY version_number DESC LIMIT 1) AS latest_version_id, (SELECT v.version_number FROM document_versions v WHERE v.document_id=d.id ORDER BY version_number DESC LIMIT 1) AS latest_version_number FROM documents d ORDER BY uploaded_at DESC',[],'id title doc_type original_name sha256 size_bytes jurisdiction_id planning_period_id uploaded_at latest_version_id latest_version_number');}
    public function versions(string $id): array {$this->requireRow('documents',$id,'Document');return $this->list('SELECT * FROM document_versions WHERE document_id=? ORDER BY version_number ASC',[$id],'id document_id version_number version_label original_name relative_path sha256 size_bytes mime_type file_extension source_kind supersedes_version_id uploaded_at');}
    public static function safeName(string $name): string
    {
        $name=substr(preg_replace('/[^A-Za-z0-9._ -]/','_',basename(str_replace('\\','/',$name))),0,180);
        if($name===''||$name==='.'||$name==='..'||preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i',$name)||rtrim($name," .")!==$name){throw new RuntimeException('Unsafe filename',422);}
        return $name;
    }
    public function sourcePath(string $relative): string
    {
        $rel=str_replace('\\','/',$relative);
        if(!preg_match('~^(?:files|regulations)/[A-Za-z0-9._ /-]+$~D',$rel)||preg_match('~(?:^|/)\.\.?(?:/|$)~',$rel)){throw new RuntimeException('Invalid source path',409);}
        $root=realpath($this->dataRoot);$path=realpath($this->dataRoot.'/'.$rel);
        if(!$root||!$path||!is_file($path)||!str_starts_with(str_replace('\\','/',$path),rtrim(str_replace('\\','/',$root),'/').'/')){throw new RuntimeException('Document-version file is missing from local storage',409);}
        return $path;
    }
    private function save(array $file,string $dir): array
    {
        $name=self::safeName($file['name']);$root=realpath($this->dataRoot);
        if(!$root||!is_file($file['tmp'])||filesize($file['tmp'])>80*1024*1024){throw new RuntimeException('Invalid upload',422);}
        $folder=$root.'/'.$dir;if(!is_dir($folder)&&!mkdir($folder,0700,true)){throw new RuntimeException('Upload storage unavailable',503);}
        $resolved=realpath($folder);if(!$resolved||!str_starts_with(str_replace('\\','/',$resolved),str_replace('\\','/',$root).'/')){throw new RuntimeException('Invalid storage path',409);}
        $base=pathinfo($name,PATHINFO_FILENAME);$ext=pathinfo($name,PATHINFO_EXTENSION);$i=0;
        do{$candidate=$i===0?$name:$base.'_'.$i.($ext!==''?'.'.$ext:'');$path=$folder.'/'.$candidate;++$i;if($i>10000){throw new RuntimeException('Upload name limit',409);}$out=@fopen($path,'xb');}while($out===false&&file_exists($path));
        if($out===false){throw new RuntimeException('Upload storage unavailable',503);}
        try{$in=fopen($file['tmp'],'rb');if(!$in){throw new RuntimeException('Upload read failed');}try{$n=stream_copy_to_stream($in,$out);}finally{fclose($in);}if($n!==filesize($file['tmp'])){throw new RuntimeException('Upload copy failed');}}catch(Throwable $e){fclose($out);@unlink($path);throw $e;}fclose($out);
        return ['original_name'=>$candidate,'relative_path'=>$dir.'/'.$candidate,'sha256'=>hash_file('sha256',$path),'size_bytes'=>filesize($path)];
    }
    public function upload(array $p,array $file,?string $id=null): array
    {
        $saved=null;
        try{return $this->tx(function()use($p,$file,$id,&$saved){
            $doc=$id!==null?$this->requireRow('documents',$id,'Document'):null;$jid=$doc['jurisdiction_id']??$p['jurisdiction_id'];$this->requireRow('jurisdictions',$jid,'Jurisdiction');
            if(!$doc&&!empty($p['planning_period_id'])){$this->requireRow('planning_periods',$p['planning_period_id'],'Planning period');}
            $did=$id??self::uuid();$saved=$this->save($file,'files/'.$jid);$label=$p['version_label']??null;
            if($doc){$dup=$this->one('SELECT * FROM document_versions WHERE document_id=? AND sha256=?',[$did,$saved['sha256']]);
                if($dup){unlink($this->sourcePath($saved['relative_path']));$saved=null;return ['id'=>$dup['id'],'document_id'=>$did,'version_number'=>(int)$dup['version_number'],'sha256'=>$dup['sha256'],'created'=>false,'reason'=>'IDENTICAL_VERSION_ALREADY_REGISTERED'];}}
            $previous=$doc?$this->one('SELECT * FROM document_versions WHERE document_id=? ORDER BY version_number DESC LIMIT 1',[$did]):null;
            $number=(int)($previous['version_number']??0)+1;$vid=self::uuid();$now=self::now();
            if(!$doc){$this->insert('documents',['id'=>$did,'jurisdiction_id'=>$jid,'planning_period_id'=>$p['planning_period_id']??null,'doc_type'=>$p['doc_type'],'title'=>$p['title'],'uploaded_at'=>$now,'version_label'=>$label]+$saved);}
            else{$this->update('documents',$saved+['version_label'=>$label],$did);}
            $this->insert('document_versions',['id'=>$vid,'document_id'=>$did,'version_number'=>$number,'version_label'=>$label,'mime_type'=>$file['mime']??null,'file_extension'=>strtolower(pathinfo($saved['original_name'],PATHINFO_EXTENSION))?:null,'source_kind'=>'UPLOAD','supersedes_version_id'=>$previous['id']??null,'uploaded_at'=>$now,'created_at'=>$now]+$saved);
            if(!$doc){$this->event('DOCUMENT_UPLOADED','Document uploaded: '.$p['title'],'document',$did,['sha256'=>$saved['sha256'],'doc_type'=>$p['doc_type'],'document_version_id'=>$vid,'version_number'=>1]);return ['id'=>$did,'document_version_id'=>$vid,'version_number'=>1,'sha256'=>$saved['sha256']];}
            $this->event('DOCUMENT_VERSION_UPLOADED',"Document version $number uploaded: ".$doc['title'],'document_version',$vid,['document_id'=>$did,'version_number'=>$number,'sha256'=>$saved['sha256'],'supersedes_version_id'=>$previous['id']??null]);return ['id'=>$vid,'document_id'=>$did,'version_number'=>$number,'sha256'=>$saved['sha256'],'created'=>true];
        });}catch(Throwable $e){if($saved){@unlink($this->sourcePath($saved['relative_path']));}throw $e;}
    }
    private const RUN_FIELDS='id document_version_id parser_name parser_version parser_config_sha256 input_sha256 run_fingerprint status page_count source_unit_count result_sha256 error_message started_at completed_at created_at';
    public function run(string $id,bool $reused=false): array {return self::cast(self::pick($this->requireRow('parsing_runs',$id,'Parsing run'),self::RUN_FIELDS))+['reused'=>$reused];}
    public function runs(string $id): array {$this->requireRow('document_versions',$id,'Document version');return array_map(fn($r)=>$r+['reused'=>false],$this->list('SELECT * FROM parsing_runs WHERE document_version_id=? ORDER BY created_at DESC',[$id],self::RUN_FIELDS));}
    public function units(string $id,int $offset=0,int $limit=200): array {$this->requireRow('parsing_runs',$id,'Parsing run');$offset=max(0,$offset);$limit=min(1000,max(1,$limit));return $this->list("SELECT * FROM source_units WHERE parsing_run_id=? ORDER BY sequence_index LIMIT $limit OFFSET $offset",[$id],'id parsing_run_id document_version_id parent_unit_id unit_type sequence_index ordinal_in_parent page_start page_end section_path locator structural_path raw_text normalized_text content_sha256 unit_fingerprint');}
    public function parse(string $id,bool $force=false): array
    {
        $v=$this->requireRow('document_versions',$id,'Document version');$path=$this->sourcePath($v['relative_path']);$sha=strtolower($v['sha256']);
        if(!hash_equals($sha,hash_file('sha256',$path))){throw new RuntimeException('Document-version checksum mismatch. Parsing refused to protect provenance integrity.',409);}
        $fp=LegacyNativeParser::fingerprint($sha);
        if(!$force){$old=$this->one("SELECT id FROM parsing_runs WHERE document_version_id=? AND run_fingerprint=? AND status='SUCCEEDED' ORDER BY completed_at DESC LIMIT 1",[$id,$fp]);if($old){return $this->run($old['id'],true);}}
        $rid=self::uuid();$now=self::now();$config=LegacyNativeParser::CONFIG;$name=LegacyNativeParser::NAME;$version=LegacyNativeParser::VERSION;
        $this->tx(fn()=> $this->insert('parsing_runs',['id'=>$rid,'document_version_id'=>$id,'parser_name'=>$name,'parser_version'=>$version,'parser_config'=>LegacyNativeParser::canonical($config),'parser_config_sha256'=>LegacyNativeParser::digest($config),'input_sha256'=>$sha,'run_fingerprint'=>$fp,'status'=>'RUNNING','started_at'=>$now,'created_at'=>$now]));
        try{
            $result=(new LegacyNativeParser)->parse($path,$sha,$v['file_extension']??pathinfo($path,PATHINFO_EXTENSION));
            return $this->tx(function()use($result,$rid,$id,$fp,$force,$name,$version){
                $ids=[];foreach($result['units'] as $u){$uid=self::uuid();$ids[$u['sequence_index']]=$uid;$parent=$u['parent_sequence_index'];unset($u['parent_sequence_index']);$u['section_path']=LegacyNativeParser::canonical($u['section_path']);$u['locator']=LegacyNativeParser::canonical($u['locator']);$this->insert('source_units',['id'=>$uid,'parsing_run_id'=>$rid,'document_version_id'=>$id,'parent_unit_id'=>$parent===null?null:$ids[$parent],'created_at'=>self::now()]+$u);}
                $data=self::pick($result,'page_count source_unit_count result_sha256');$this->update('parsing_runs',$data+['status'=>'SUCCEEDED','completed_at'=>self::now()],$rid);
                $this->event('DOCUMENT_PARSED','Document version parsed deterministically with '.$result['source_unit_count'].' source units','parsing_run',$rid,['document_version_id'=>$id,'parser_name'=>$name,'parser_version'=>$version,'run_fingerprint'=>$fp,'force'=>$force]+$data);
                return $this->run($rid);
            });
        }catch(Throwable $e){$reason=$e instanceof RuntimeException&&!$e instanceof \PDOException?$e->getMessage():'Native parser failed';$this->tx(function()use($rid,$id,$reason,$name,$version){$this->update('parsing_runs',['status'=>'FAILED','error_message'=>substr($reason,0,8000),'completed_at'=>self::now()],$rid);$this->event('DOCUMENT_PARSE_FAILED','Deterministic document parsing failed','parsing_run',$rid,['document_version_id'=>$id,'parser_name'=>$name,'parser_version'=>$version,'error'=>substr($reason,0,1000)]);});throw new RuntimeException('Deterministic parsing failed: '.$reason,422);}
    }
    public function regulations(): array {return $this->list('SELECT * FROM regulations ORDER BY created_at DESC',[],'id title regulation_type number year jurisdiction_scope sector_scope status sha256');}
    public function createRegulation(array $p,?array $file): array {
        $saved=null;try{return $this->tx(function()use($p,$file,&$saved){
            $p+=['jurisdiction_scope'=>'NATIONAL','sector_scope'=>'GENERAL','status'=>'DRAFT','number'=>null,'year'=>null,'valid_from'=>null,'valid_to'=>null,'source_url'=>null];$p['title']=trim($p['title']);
            $found=$this->one('SELECT id FROM regulations WHERE lower(title)=lower(?) AND regulation_type=? AND (number=? OR (number IS NULL AND CAST(? AS TEXT) IS NULL)) AND (year=? OR (year IS NULL AND CAST(? AS INTEGER) IS NULL)) AND jurisdiction_scope=? ORDER BY created_at ASC LIMIT 1',[$p['title'],$p['regulation_type'],$p['number'],$p['number'],$p['year'],$p['year'],$p['jurisdiction_scope']]);
            if($found){return ['id'=>$found['id'],'created'=>false];}
            $id=self::uuid();if($file){$saved=$this->save($file,'regulations');}$d=$saved?self::pick($saved,'original_name relative_path sha256'):['original_name'=>null,'relative_path'=>null,'sha256'=>null];$this->insert('regulations',['id'=>$id,'created_at'=>self::now()]+self::pick($p,'title regulation_type number year jurisdiction_scope sector_scope status valid_from valid_to source_url')+$d);
            $this->event('REGULATION_REGISTERED','Regulation registered: '.$p['title'],'regulation',$id,['status'=>$p['status'],'sha256'=>$d['sha256']]);return ['id'=>$id,'created'=>true];
        });}catch(Throwable $e){if($saved){@unlink($this->sourcePath($saved['relative_path']));}throw $e;}
    }
    public function audits(): array {return $this->list('SELECT * FROM audits ORDER BY created_at DESC',[],'id title audit_type status jurisdiction_id planning_period_id created_at');}
    public function createAudit(array $p): array {return $this->tx(function()use($p){$this->requireRow('jurisdictions',$p['jurisdiction_id'],'Jurisdiction');if(!empty($p['planning_period_id'])){$this->requireRow('planning_periods',$p['planning_period_id'],'Planning period');}$id=self::uuid();$this->insert('audits',['id'=>$id,'jurisdiction_id'=>$p['jurisdiction_id'],'planning_period_id'=>$p['planning_period_id']??null,'title'=>$p['title'],'audit_type'=>$p['audit_type']??'FOUNDATION_TEST','status'=>'DRAFT','created_at'=>self::now()]);$this->event('AUDIT_CREATED','Audit created: '.$p['title'],'audit',$id,['audit_type'=>$p['audit_type']??'FOUNDATION_TEST']);return ['id'=>$id];});}
    public function events(int $limit=100): array {$limit=min(500,max(1,$limit));return $this->list("SELECT * FROM audit_events ORDER BY id DESC LIMIT $limit",[],'id event_type entity_type entity_id message metadata previous_hash event_hash created_at');}
    public function settings(): object {$r=[];foreach($this->rows('SELECT * FROM app_settings') as $s){$r[$s['key']]=$s['value'];}$r['AI_PROVIDER']??=$this->provider;return (object)$r;}
    public function setting(string $key,string $value): array {return $this->tx(function()use($key,$value){$this->exec('INSERT INTO app_settings (key,value,updated_at) VALUES (?,?,?) ON CONFLICT (key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',[$key,$value,self::now()]);$this->event('SETTING_CHANGED',"Setting $key updated",'setting',$key,['value'=>$value]);return ['key'=>$key,'value'=>$value];});}
}
