<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10SubstantiveEvidence {
 public static function index(string $cache): array {
  $idx=[]; foreach(glob($cache.'/bps-*.json')?:[] as $p){if(!preg_match('/-([a-f0-9]{64})\.json$/',basename($p),$m))continue;if(hash_file('sha256',$p)===$m[1])$idx[$m[1]]=$p;}return $idx;
 }
 public static function replay(array $r,array $idx): bool {
  $h=$r['sha256']??'';$loc=$r['locator']??'';if(!isset($idx[$h])||!preg_match('~^/datacontent/([0-9]+)$~D',$loc,$m))return false;
  $d=json_decode(file_get_contents($idx[$h]),true);$v=$d['datacontent'][$m[1]]??null;$expected=$r['actual']??$r['value']??null;
  return is_numeric($v)&&is_numeric($expected)&&abs((float)$v-(float)$expected)<1e-9;
 }
 public static function audit(array $forecast,array $evaluation,array $idx):array {
  $count=0;$failed=[];$period=[];foreach($forecast['rows']??[] as $r){if(self::replay($r,$idx))$count++;else $failed[]=$r['key']??null;$p=$r['metadata']['turtahun']['label']??'UNKNOWN';$period[$p]=($period[$p]??0)+1;}
  $targets=[];foreach($evaluation['rows']??[] as $r){if(!isset($r['diagnostic_actual']))continue;$n=0;foreach($r['candidate_evidence']??[] as $c)if(self::replay($c,$idx))$n++;$targets[]=['indicator'=>$r['indicator'],'year'=>$r['year'],'candidate'=>$r['diagnostic_actual'],'replayed_sources'=>$n,'source_count'=>count($r['candidate_evidence']??[]),'period_certified'=>false];}
  return ['status'=>'SOURCE_VALUE_REPLAY_ONLY','forecast_replayed'=>$count,'forecast_failed'=>$failed,'period_labels'=>$period,'m10a_candidates'=>$targets,'formal_m10'=>'PARTIAL','production_admission'=>false];
 }
}
