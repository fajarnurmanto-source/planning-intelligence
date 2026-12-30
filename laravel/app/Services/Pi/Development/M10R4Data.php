<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use Illuminate\Support\Facades\Http;
final class M10R4Data {
 public static function classify(string $title): ?string {
  $t=strtolower(strip_tags($title));
  if(str_contains($t,'miskin') && preg_match('/\brse\b|relative standard error|kesalahan baku relatif/',$t))return 'rse';
  if(preg_match('/indeks pembangunan manusia|\bipm\b/',$t)&&!preg_match('/komponen|pertumbuhan|peringkat|menurut jenis kelamin/',$t))return 'ipm';
  if(preg_match('/tingkat pengangguran terbuka|\btpt\b/',$t))return 'tpt';
  if(preg_match('/persentase penduduk miskin/',$t))return 'poverty_p0';
  if(preg_match('/(laju|pertumbuhan).* (pdrb|ekonomi|produk domestik regional bruto)/',$t))return 'growth';
  return null;
 }
 public static function discover(string $domain,string $key,string $out, ?string $cache=null):array {
  if(!preg_match('/^\d{4}$/D',$domain)||!preg_match('/^[A-Za-z0-9_-]+$/D',$key))throw new \RuntimeException('INPUT_HOLD');
  $found=[];$pages=0;$complete=false;$failure=null;$cached=0;$failed=[];
  for($p=1;$p<=200;$p++){
   try{$url="https://webapi.bps.go.id/v1/api/list/model/var/lang/ind/domain/$domain/page/$p";
    $raw=null;$d=null;
    if($cache!==null){foreach(glob("$cache/catalog-$domain-$p-*.json")?:[] as $file){$candidate=file_get_contents($file);if(!is_string($candidate)||!str_ends_with($file,hash('sha256',$candidate).'.json')||str_contains($candidate,$key))continue;try{$d=self::catalogDecode($candidate);$raw=$candidate;$cached++;break;}catch(\Throwable $ignored){}}}
    if($raw===null){for($attempt=0;$attempt<3;$attempt++){try{$candidate=M10R5Runtime::request($url,$key,$cache??$out);if(str_contains($candidate,$key))throw new \RuntimeException('SECRET_RESPONSE_HOLD');$d=self::catalogDecode($candidate);$raw=$candidate;break;}catch(\Throwable $ex){$failure=$ex instanceof \RuntimeException && preg_match('/^(HTTP_[0-9]+|CATALOG_[A-Z_]+|SECRET_RESPONSE_HOLD)$/D',$ex->getMessage())?$ex->getMessage():get_class($ex);if($failure==='HTTP_429')break;if($attempt<2)usleep(1000000*(1+$attempt));}}}
    if($raw===null){$failed[]=$p;continue;}
    $sha=hash('sha256',$raw);M10R5Runtime::save("catalog-$domain-$p",$raw,$cache??$out);file_put_contents("$out/catalog-$domain-$p-$sha.json",$raw,LOCK_EX);$pages++;
    foreach($d['data'][1] as $v){$id=(int)($v['var_id']??0);$title=(string)($v['title']??'');$kind=self::classify($title);if($id>0&&$kind!==null)$found[$kind][$id]=['id'=>$id,'title'=>$title,'sha256'=>$sha,'page'=>$p];}
    $max=(int)($d['data'][0]['pages']??0);if($max>0&&$p>=$max){$complete=!$failed;break;}
    if(!$d['data'][1])break;
   }catch(\Throwable $e){$failure=get_class($e);break;}
  }
  return ['domain'=>$domain,'pages'=>$pages,'complete'=>$complete,'failure'=>$failed?$failure:null,'failed_pages'=>$failed,'cached_pages'=>$cached,'candidates'=>array_map('array_values',$found)];
 }
 public static function catalogDecode(string $raw):array {
  if(strlen($raw)>8000000)throw new \RuntimeException('CATALOG_SIZE_HOLD');
  $d=json_decode($raw,true,128,JSON_THROW_ON_ERROR);
  if(($d['status']??null)!=='OK'||!is_array($d['data'][0]??null)||!is_array($d['data'][1]??null))throw new \RuntimeException('CATALOG_SCHEMA_HOLD');return $d;
 }
 public static function capture(string $domain,int $var,int $year,string $key,string $out,string $cache):array {
  $prefix="bps-$domain-$var-$year";$source="https://webapi.bps.go.id/v1/api/list/model/data/lang/ind/domain/$domain/var/$var/th/$year";
  $raw=M10R5Runtime::cached($prefix,$cache,$key);$cached=$raw!==null;
  if(!$cached)$raw=M10R5Runtime::request($source,$key,$cache);
  $data=json_decode($raw,true,128,JSON_THROW_ON_ERROR);if(($data['status']??null)!=='OK')throw new \RuntimeException('BPS_STATUS_HOLD');
  $name=M10R5Runtime::save($prefix,$raw,$cache);$sha=hash('sha256',$raw);$path="$out/$name";if(!copy("$cache/$name",$path))throw new \RuntimeException('EVIDENCE_WRITE_HOLD');unset($raw);
  $rows=[];$holds=0;$total=0;foreach(M10R5Runtime::rows($data,$domain,$sha) as $r){if($r===null){$holds++;continue;}$total++;
   $a=$r['dimensions'];$kind=self::classify($r['indicator']);$code=(string)$a['vervar']['val'];$period=(string)$r['period'];
   // Keep only rows consumed by existing forecast, SAE and target evaluators.
   if(($period==='2026'&&in_array((int)$a['var']['val'],[621,383],true))||($code==='3471'&&$kind!==null)||($domain==='0000'&&preg_match('/^\d{4}$/D',$code)&&substr($code,2)!=='00'&&in_array($kind,['poverty_p0','rse','ipm'],true)&&in_array($period,['2023','2024'],true)&&(string)$a['turvar']['val']==='0'&&(string)$a['turtahun']['val']==='0'))$rows[]=$r;
  }
  M10FinalConsolidated::write($path.'.receipt.json',['source'=>$source,'sha256'=>$sha,'rows'=>$total,'retained_rows'=>count($rows),'holds'=>$holds,'cache_replay'=>$cached,'processed_at'=>gmdate('c'),'freshness_certified'=>false]);return $rows;
 }
 public static function targetCandidates(array $evaluation,array $raw):array {
  $out=[];foreach($evaluation as $r){if($r['actual']!==null)continue;$year=(int)$r['year'];$matches=[];
   foreach($raw as $x){$d=$x['dimensions'];if((string)$d['vervar']['val']!=='3471'||strtoupper(trim(strip_tags($x['category'])))!=='KOTA YOGYAKARTA'||(int)$x['period']!==$year||self::classify($x['indicator'])!==$r['indicator']||(string)$d['turvar']['val']!=='0'||(string)$d['turtahun']['val']!=='0')continue;
    $unit=strtolower(trim((string)$x['unit']));if($r['indicator']==='ipm'?!in_array($unit,['indeks','index',''],true):!in_array($unit,['persen','percent','%'],true))continue;
    $matches[]=['value'=>$x['value'],'domain'=>$x['domain'],'indicator'=>$x['indicator'],'sha256'=>$x['sha256'],'locator'=>$x['locator'],'dimensions'=>$d];}
   $out[]=['indicator'=>$r['indicator'],'year'=>$year,'status'=>$matches?'HOLD_DEFINITION_PERIOD_REVIEW':'HOLD_NO_ACTUAL','candidates'=>$matches,'admission'=>false];
  }return $out;
 }
}
