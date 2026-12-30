<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use Illuminate\Support\Facades\Http;
final class M10R5Runtime {
 private static float $last=0.;
 public static function request(string $url,string $key,string $cache):string {
  $cool=$cache.'/cooldown.txt';
  if(is_file($cool)&&(int)file_get_contents($cool)>time())throw new \RuntimeException('HTTP_429');
  $wait=1.5-(microtime(true)-self::$last);if($wait>0)usleep((int)($wait*1000000));
  self::$last=microtime(true);
  $r=Http::timeout(60)->connectTimeout(15)->withOptions(['allow_redirects'=>false])->get($url.'/key/'.$key.'/');
  if($r->status()===429){$retry=$r->header('Retry-After');$delay=is_numeric($retry)?(int)$retry:max(0,(int)strtotime((string)$retry)-time());file_put_contents($cool,(string)(time()+max(120,$delay)),LOCK_EX);throw new \RuntimeException('HTTP_429');}
  if($r->status()!==200)throw new \RuntimeException('HTTP_'.$r->status());
  $raw=$r->body();if(strlen($raw)>8000000||str_contains($raw,$key))throw new \RuntimeException('RESPONSE_HOLD');return $raw;
 }
 public static function cached(string $prefix,string $cache,string $key):?string {
  foreach(glob($cache.'/'.$prefix.'-*.json')?:[] as $f){$s=file_get_contents($f);if(is_string($s)&&str_ends_with($f,hash('sha256',$s).'.json')&&!str_contains($s,$key)){try{$d=json_decode($s,true,128,JSON_THROW_ON_ERROR);if(($d['status']??null)==='OK')return $s;}catch(\Throwable $e){}}}return null;
 }
 public static function save(string $prefix,string $raw,string $cache):string {
  $name=$prefix.'-'.hash('sha256',$raw).'.json';$p=$cache.'/'.$name;if(!is_file($p)){ $tmp=$p.'.tmp';if(file_put_contents($tmp,$raw,LOCK_EX)!==strlen($raw)||!rename($tmp,$p))throw new \RuntimeException('CACHE_WRITE_HOLD');}return $name;
 }
 public static function rows(array $d,string $domain,string $sha):\Generator {
  $axes=['vervar','var','turvar','tahun','turtahun'];$maps=[];
  foreach($axes as $axis){$items=$d[$axis]??[];if(isset($items['val']))$items=[$items];$map=[];foreach($items as $v){if(isset($v['val'],$v['label'])&&preg_match('/^\d+$/D',(string)$v['val']))$map[(string)$v['val']][]=$v;}$maps[]=$map;}
  foreach($d['datacontent']??[] as $key=>$value){$key=(string)$key;if(!is_numeric($value)||!is_finite((float)$value)){yield null;continue;}$hits=[];$steps=0;
   $walk=function($i,$offset,$path)use(&$walk,&$hits,&$steps,$maps,$axes,$key){if(count($hits)>1)return;if(++$steps>100000){$hits=[null,null];return;}if($i===5){if($offset===strlen($key))$hits[]=$path;return;}for($len=1;$len<=strlen($key)-$offset-(4-$i);$len++){foreach($maps[$i][substr($key,$offset,$len)]??[] as $v){$walk($i+1,$offset+$len,$path+[$axes[$i]=>$v]);if(count($hits)>1)return;}}};
   $walk(0,0,[]);if(count($hits)!==1){yield null;continue;}$a=$hits[0];yield ['indicator'=>$a['var']['label'],'indicator_id'=>$a['var']['val'],'unit'=>$a['var']['unit']??null,'domain'=>$domain,'category'=>$a['vervar']['label'],'category_axis'=>$d['labelvervar']??null,'dimensions'=>$a,'period'=>$a['tahun']['label'],'value'=>$value,'sha256'=>$sha,'locator'=>'/datacontent/'.$key,'state'=>'CANDIDATE_ONLY'];
  }
 }
}
