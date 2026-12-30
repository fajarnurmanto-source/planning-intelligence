<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use Illuminate\Support\Facades\Http;
use RuntimeException;
final class M10StatisticalAcquisition {
 private function get(string $url): string {
  $r=Http::timeout(60)->connectTimeout(15)->withOptions(['allow_redirects'=>false])->get($url);
  if($r->status()!==200) throw new RuntimeException('HTTP_'.$r->status());
  $s=$r->body(); if(strlen($s)>8000000) throw new RuntimeException('SIZE_HOLD'); return $s;
 }
 private function json(string $s): array {return json_decode($s,true,128,JSON_THROW_ON_ERROR);}
 public function bps(string $domain,int $var,int $period,string $key): array {
  if(!preg_match('/^\d{4}$/D',$domain)||$var<1||$period<1||!preg_match('/^[A-Za-z0-9_-]+$/D',$key)) throw new RuntimeException('BPS_INPUT_HOLD');
  $path="https://webapi.bps.go.id/v1/api/list/model/data/lang/ind/domain/$domain/var/$var/th/$period";
  $raw=$this->get($path.'/key/'.$key.'/'); if(str_contains($raw,$key)) throw new RuntimeException('SECRET_RESPONSE_HOLD');
  $d=$this->json($raw); if(($d['status']??null)!=='OK') throw new RuntimeException('BPS_STATUS_HOLD');
  return ['source'=>$path,'format'=>'json','raw'=>$raw,'entries'=>count((array)($d['datacontent']??[]))];
 }
 public function local(string $q,int $rows=10):array {
  $d=$this->json($this->get('https://dataset.jogjakota.go.id/api/3/action/package_search?'.http_build_query(['q'=>$q,'rows'=>max(1,min(100,$rows))])));
  if(($d['success']??false)!==true)throw new RuntimeException('CKAN_HOLD'); return $d['result'];
 }
 public function national(string $q):array {
  $html=$this->get('https://data.go.id/dataset?'.http_build_query(['q'=>$q]));
  preg_match_all('~/dataset/dataset/[a-zA-Z0-9_-]+~',$html,$m);return array_values(array_unique($m[0]));
 }
 public function nationalResources(string $path):array {
  if(!preg_match('~^/dataset/dataset/[a-zA-Z0-9_-]+$~D',$path))throw new RuntimeException('PATH_HOLD');
  $html=$this->get('https://data.go.id'.$path);preg_match_all('~self\.__next_f\.push\(\[1,("(?:\\\\.|[^"\\\\])*")\]\)~s',$html,$m);
  $decoded='';foreach($m[1] as $chunk){$decoded.=json_decode($chunk,true,128,JSON_THROW_ON_ERROR);}
  preg_match_all('~"(?:download|url)"\s*:\s*("(?:\\\\.|[^"\\\\])*")~s',$decoded,$links);
  $out=[];foreach($links[1] as $link){$u=json_decode($link,true,128,JSON_THROW_ON_ERROR);if(is_string($u)&&preg_match('~\.xlsx(?:\?|$)~i',$u))$out[]=$u;}return array_values(array_unique($out));
 }
 public function download(string $url):array {
  $p=parse_url($url);if(($p['scheme']??'')!=='https'||!in_array($p['host']??'',['dataset.jogjakota.go.id','data.mukomukokab.go.id'],true)||isset($p['user'])||isset($p['pass'])||isset($p['port']))throw new RuntimeException('SOURCE_ALLOWLIST_HOLD');
  return ['source'=>$url,'format'=>'xlsx','raw'=>$this->get(str_replace(' ','%20',$url))];
 }
 public function read(array $item,string $dir):array {
  $sha=strtoupper(hash('sha256',$item['raw']));$id='stat-'.$sha;$path=$dir.DIRECTORY_SEPARATOR.$id.'.'.$item['format'];
  if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('DIR_HOLD');
  if(!is_file($path)&&file_put_contents($path,$item['raw'],LOCK_EX)!==strlen($item['raw']))throw new RuntimeException('WRITE_HOLD');
  $r=$item['format']==='xlsx'?(new UniversalNativeDocumentAcquisition)->acquire($id,$path,$sha):(new UniversalStructuredAcquisition)->acquire($id,$path,$sha);
  $receipt=['source'=>$item['source'],'sha256'=>$sha,'state'=>$r['state'],'records'=>count($r['records']??[]),'numeric_admission'=>0,'acquired_at'=>gmdate('c')];
  file_put_contents($path.'.'.hash('sha256',$item['source']).'.receipt.json',json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),LOCK_EX);return $receipt;
 }
}
