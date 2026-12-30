<?php
namespace App\Services\Pi\Development;
final class M10ForecastPeriod {
 public static function acquire(array $sources,string $cache):array {
  if(!is_dir($cache)&&!mkdir($cache,0700,true))throw new \RuntimeException('CACHE_HOLD');
  $out=[];foreach($sources as $s){$url=$s['url'];$id=hash('sha256',$url);$path="$cache/$id.html";
   try {if(!is_file($path)){ $r=\Illuminate\Support\Facades\Http::withOptions(['allow_redirects'=>['max'=>5,'protocols'=>['https']]])->withHeaders(['User-Agent'=>'PI Statistical Evidence/2.0','Accept'=>'text/html,application/pdf'])->connectTimeout(10)->timeout(45)->get($url);if(!$r->successful()||strlen($r->body())>5000000)throw new \RuntimeException('HTTP_HOLD status='.$r->status().' bytes='.strlen($r->body()));file_put_contents($path,$r->body(),LOCK_EX);sleep(2);}
    $body=file_get_contents($path);$text=html_entity_decode(strip_tags($body),ENT_QUOTES|ENT_HTML5,'UTF-8');$text=preg_replace('/\s+/u',' ',$text);$matches=[];foreach($s['markers'] as $m)$matches[]=stripos($text,$m)!==false;
    $out[]=$s+['sha256'=>hash('sha256',$body),'cache_file'=>basename($path),'markers_found'=>$matches,'status'=>!in_array(false,$matches,true)?'METADATA_CONTEXT_FOUND':'METADATA_REVIEW_HOLD'];
   }catch(\Throwable $e){$out[]=$s+['status'=>'ACQUISITION_HOLD','error_type'=>get_class($e),'error_message'=>substr($e->getMessage(),0,500)];}
  }return $out;
 }
 public static function pdfLinks(string $html):array {
  $html=html_entity_decode(str_replace('\\/','/',$html),ENT_QUOTES|ENT_HTML5,'UTF-8');
  preg_match_all('~https://(?:web-api|webapi)\.bps\.go\.id/download\.php\?f=[A-Za-z0-9_%+=/-]+~i',$html,$m);
  return array_values(array_unique($m[0]));
 }
 public static function extract(string $url,string $cache):array {
  $id=hash('sha256',$url);$path="$cache/$id.pdf";
  try {
   if(!in_array(parse_url($url,PHP_URL_HOST),['web-api.bps.go.id','webapi.bps.go.id'],true))throw new \RuntimeException('HOST_HOLD');
   if(!is_file($path)){ $r=\Illuminate\Support\Facades\Http::withOptions(['allow_redirects'=>false,'sink'=>$path.'.part'])->connectTimeout(10)->timeout(120)->get($url);if(!$r->successful())throw new \RuntimeException('HTTP '.$r->status());if(filesize($path.'.part')>100000000||file_get_contents($path.'.part',false,null,0,5)!=='%PDF-')throw new \RuntimeException('PDF_FORMAT_HOLD');rename($path.'.part',$path);sleep(2); }
   if(file_get_contents($path,false,null,0,5)!=='%PDF-')throw new \RuntimeException('PDF_FORMAT_HOLD');
   $bin=getenv('PI_PDFTOTEXT_PATH')?:'pdftotext';$txt=$path.'.txt';
   $proc=proc_open([$bin,'-layout','-enc','UTF-8',$path,$txt],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new \RuntimeException('EXTRACTOR_UNAVAILABLE');fclose($pipes[0]);stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0||!is_file($txt))throw new \RuntimeException('EXTRACTOR_HOLD '.substr($err,0,200));
   $pages=explode("\f",file_get_contents($txt));$hits=[];foreach($pages as $i=>$page){if(preg_match('/kemiskinan|penduduk miskin/i',$page)&&preg_match('/Maret|Susenas/i',$page))$hits[]=['page'=>$i+1,'text'=>substr($page,0,20000)];}
   return ['url'=>$url,'sha256'=>hash_file('sha256',$path),'text_sha256'=>hash_file('sha256',$txt),'pages'=>count($pages),'candidates'=>$hits,'status'=>'EXTRACTED_REVIEW_CANDIDATES'];
  }catch(\Throwable $e){if(is_file($path.'.part'))unlink($path.'.part');return ['url'=>$url,'status'=>'PDF_EXTRACTION_HOLD','error'=>substr($e->getMessage(),0,300)];}
 }
 public static function tableRows(array $doc,string $cache,string $archive,array $observations):array {
  if(($doc['status']??'')!=='EXTRACTED_REVIEW_CANDIDATES')return [];
  $base=hash('sha256',$doc['url']).'.pdf';$path=$cache.'/'.$base;$txt=$path.'.txt';
  if(!is_file($path)||!is_file($txt)||hash_file('sha256',$path)!==$doc['sha256']||hash_file('sha256',$txt)!==$doc['text_sha256'])return [];
  if(!is_dir($archive))mkdir($archive,0700,true);
  foreach([$path,$txt] as $file){if(!copy($file,$archive.'/'.basename($file)))throw new \RuntimeException('ARCHIVE_COPY_HOLD');}
  $pages=explode("\f",file_get_contents($txt));$years=[];
  foreach(array_slice($pages,0,25) as $page){$flat=preg_replace('/\s+/u',' ',str_replace("-\r\n",'', $page));if(preg_match('/Sumber data yang digunakan untuk menghitung kemiskinan di tingkat\s+kabupaten\s*\/\s*kota tahun (20\d\d).*?Maret\s+\1/is',$flat,$m))$years[$m[1]]=true;}
  if(count($years)!==1)return [];$year=(string)array_key_first($years);
  $norm=static fn($v)=>strtolower(preg_replace('/[^a-zA-Z0-9]/','',$v));$index=[];
  foreach($observations as $o){$m=$o['metadata']??[];$name=$norm($m['vervar']['label']??'');$code=(string)($m['vervar']['val']??'');if(strlen($code)===4&&$name!=='')$index[$name][$code]=true;}
  $out=[];foreach($pages as $i=>$page){if(!preg_match('/Tabel\s+2(?:\.1)?(?![\d.])/i',$page)||!preg_match('/Persentase/i',$page)||!preg_match('/Kabupaten\s*\/\s*Kota/i',$page)||!preg_match('/\bP1\b/i',$page)||!preg_match('/\bP2\b/i',$page)||!preg_match('/Garis/i',$page))continue;
   foreach(explode("\n",$page) as $line){if(!preg_match('/^\s*\d{1,3}\s+(.+?)\s{2,}([\d.,]+)\s+([\d.,]+)\s+([\d.,]+)\s+([\d.,]+)\s+([\d.,]+)\s*$/u',$line,$m))continue;
    $name=$norm($m[1]);$codes=array_keys($index[$name]??[]);if(count($codes)!==1)continue;
    if(!preg_match('/^\d{1,2},\d{1,3}$/',$m[3]))continue;$value=(float)str_replace(',','.',$m[3]);if($value<0||$value>100)continue;
    $out[]=['status'=>'TABLE_ROW_REVIEW_CANDIDATE','year'=>$year,'region'=>(string)$codes[0],'indicator'=>'P0','unit'=>'Persen','value'=>$value,'period'=>$year.'-03','sha256'=>$doc['sha256'],'locator'=>$base.'#page='.($i+1),'source_line'=>trim($line),'identity_method'=>'unique exact API label in observed frame'];
   }
  }return $out;
 }
 public static function qualify(array $row,array $evidence):array {
  $m=$row['metadata']??[];$year=(string)($m['tahun']['label']??'');$region=(string)($m['vervar']['val']??'');$matches=[];
  foreach($evidence as $e){if(($e['status']??'')!=='VERIFIED_TABLE_ROW')continue;if((string)$e['year']!==$year||(string)$e['region']!==$region||($e['indicator']??'')!=='P0'||($e['unit']??'')!=='Persen'||!is_numeric($e['value']??null)||!is_numeric($row['actual']??null)||abs($e['value']-$row['actual'])>1e-9||!preg_match('/^[a-f0-9]{64}$/D',$e['sha256']??'')||empty($e['locator']))continue;$matches[]=$e;}
  $periods=array_unique(array_column($matches,'period'));$valid=($m['var']['val']??null)==621&&($m['var']['unit']??'')==='Persen'&&count($periods)===1&&reset($periods)===$year.'-03';
  return ['key'=>$row['key']??null,'year'=>$year,'region'=>$region,'actual_period_certified'=>$valid,'historical_period_certified'=>false,'admission'=>false,'status'=>$valid?'ACTUAL_PERIOD_ONLY':'HOLD_EXPLICIT_ROW_PERIOD','evidence'=>$matches];
 }
}
