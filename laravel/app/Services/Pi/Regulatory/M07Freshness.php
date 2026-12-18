<?php
namespace App\Services\Pi\Regulatory;
final class M07Freshness {
 public static function refresh(array $review, callable $observe): array {
  if (($review['state']??null)!=='AFTER_OBSERVATION_CUTOFF_HOLD') return $review;
  $s=$review['source']??[]; $date=$review['as_of']??'';
  $review['freshness_state']='SOURCE_UNAVAILABLE_HOLD';
  try {
   $zone=new \DateTimeZone(function_exists('config')?(string)config('app.timezone','Asia/Jakarta'):'Asia/Jakarta');
   $today=(new \DateTimeImmutable('now',$zone))->format('Y-m-d');
  } catch (\Throwable) {$zone=new \DateTimeZone('Asia/Jakarta');$today=(new \DateTimeImmutable('now',$zone))->format('Y-m-d');}
  if (!$date || $date>$today || $date<($s['declared_effective_date']??'9999') || empty($s['sha256'])) return $review;
  try {$o=$observe((int)$review['target_year']);} catch (\Throwable) {return $review;}
  $stamp=$o['observed_at']??null;
  if(!is_string($stamp)||preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$stamp)!==1)return $review;
  try {$observed=(new \DateTimeImmutable($stamp))->setTimezone($zone)->format('Y-m-d');}
  catch (\Throwable) {return $review;}
  if (($o['target_year']??null)!==$review['target_year'] || $observed<$date) return $review;
  foreach ($o['records']??[] as $r) {
   if (($r['id']??null)!==($s['id']??null)||($r['family']??null)!==$review['family']||($r['baseline_sha256']??null)!==$s['sha256']) continue;
   $review['freshness_state']=$r['source_state']??'SOURCE_UNAVAILABLE_HOLD';
   $review['freshness_observation']=['observed_at'=>$o['observed_at'],'observed_local_date'=>$observed,'metadata_state'=>$r['metadata_state']??null,'observed_sha256'=>$r['observed_sha256']??null];
   if ($review['freshness_state']==='SAME_OBSERVED_BYTES' && hash_equals($s['sha256'],(string)($r['observed_sha256']??''))) $review['state']='SOURCE_CANDIDATE_REVIEW_REQUIRED';
   break;
  }
  return $review;
 }
}
