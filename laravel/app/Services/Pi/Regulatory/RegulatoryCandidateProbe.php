<?php
namespace App\Services\Pi\Regulatory;
/** Bounded transient acquisition; never admits or persists a candidate. */
final class RegulatoryCandidateProbe {
 public const MAX=16777216;
 public function probe(string $url, callable $fetch): array {
  $out=['state'=>'SOURCE_HOLD','observed_sha256'=>null,'identity'=>'NOT_VERIFIED','legal_effect'=>'NOT_ASSESSED'];
  if(!preg_match('~^https://(?:www\.)?peraturan\.go\.id/files/[A-Za-z0-9_.-]+\.pdf$~D',$url))return $out;
  try{$r=$fetch($url);}catch(\Throwable){return array_replace($out,['state'=>'TRANSPORT_HOLD']);}
  $status=$r['status']??0;
  if($status!==200)return array_replace($out,['state'=>$status===429?'RATE_LIMIT_HOLD':'HTTP_HOLD','http_status'=>$status]);
  $b=$r['body']??null;
  if(!is_string($b)||strlen($b)>self::MAX||strlen($b)<128||!str_starts_with($b,'%PDF-')||!str_contains(substr($b,-4096),'%%EOF'))return array_replace($out,['state'=>'PDF_BYTES_HOLD']);
  return array_replace($out,['state'=>'PDF_BYTES_OBSERVED','observed_sha256'=>hash('sha256',$b),'size'=>strlen($b)]);
 }
 public static function fetch(string $url): array {
  $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>8,'follow_location'=>0,'max_redirects'=>0,'ignore_errors'=>true,'header'=>"Accept: application/pdf\r\nUser-Agent: PI-Regulatory-Review/1.0\r\n"],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
  $f=@fopen($url,'rb',false,$ctx);if(!$f)return ['status'=>0];
  try{$meta=stream_get_meta_data($f);$status=0;foreach($meta['wrapper_data']??[] as $h)if(preg_match('~^HTTP/\S+ (\d{3})~',$h,$m))$status=(int)$m[1];if($status!==200)return ['status'=>$status];$b=stream_get_contents($f,self::MAX+1);if(!feof($f)||stream_get_meta_data($f)['timed_out'])return ['status'=>0];return ['status'=>200,'body'=>$b];}finally{fclose($f);}
 }
}
