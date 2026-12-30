<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

final class M10Operational {
 public const TASKS=['data'=>'Data dan sumber','trend'=>'Tren dan perbandingan','forecast'=>'Proyeksi dan validasi','sae'=>'Estimasi wilayah kecil','spatial'=>'Analisis spasial','evaluation'=>'Target dan realisasi','recommendation'=>'Kajian rekomendasi','causal'=>'Evaluasi dampak','portfolio'=>'Optimasi portofolio'];
 public static function read(string $p,?string $sha=null):array {
  $raw=file_get_contents($p); if($raw===false||($sha!==null&&!hash_equals($sha,hash('sha256',$raw))))throw new \RuntimeException('SOURCE_INTEGRITY_HOLD');
  return json_decode(preg_replace('/^\xEF\xBB\xBF/','',$raw),true,512,JSON_THROW_ON_ERROR);
 }
 private static function archive(string $base,string $name):array {
  $a=$base.'/operational';$idx=self::read($a.'/receipt-index.json','e115ee1d108b03204d33326f3d3db73c2272cd00f41840b298f359180dc91cb2');
  $file=$name.'.json';$sha=$idx['files'][$file]??null;
  if($idx['run']!=='20261228-061226-740'||!is_string($sha))throw new \RuntimeException('ARCHIVE_INDEX_HOLD');
  return self::read($a.'/'.$file,$sha);
 }
 public static function run(string $base,string $task,string $region,int $year,string $scope):array {
  if(!isset(self::TASKS[$task])||!preg_match('/^[0-9]{4}$/D',$region)||$year<1900||$year>2100||!in_array($scope,['district','province','national'],true)||($scope==='national'&&$region!=='0000')||($scope==='province'&&!preg_match('/^[1-9][0-9]00$/D',$region))||($scope==='district'&&str_ends_with($region,'00')))throw new \InvalidArgumentException('INVALID_TASK_SCOPE');
  $q=['task'=>$task,'region'=>$region,'year'=>$year,'scope'=>$scope,'status'=>'HOLD_TASK_INPUT','message'=>'Data yang memenuhi lingkup ini belum tersedia.','rows'=>[],'context'=>[],'source_mode'=>'CURRENT_LOCAL_SOURCE','formal_m10'=>'PARTIAL','production_admission'=>false,'certified'=>false];
  $p=M10Cp06Policy::query($base.'/extended-read-model.json',$base.'/product/policy.json',$region,$year,$scope);
  if($task==='data'||$task==='trend'){
   $rows=$task==='data'?array_merge($p['additional_observations'],$p['source_reported_cohorts']):array_merge($p['temporal_receipts'],$p['benchmarks']);
   $q['rows']=$rows;$q['context']=['identity_exceptions'=>$p['native_display_only'],'scope_limit'=>'Deskriptif sumber; bukan pengesahan identitas atau inferensi.'];
  } elseif($task==='forecast'){
   $h=self::read($base.'/temporal-source.json','5f4d1e6330766337f4909871269eaaecf183b21c16e64b8a7fd85130758775ed');
   $h=array_values(array_filter($h,fn($r)=>$scope==='district'&&$r['key'][2]===$region&&(int)$r['key'][4]<$year));
   // Native temporal engine only, strictly prior-year observations, no synthetic extrapolation.
   if($h){$t=(new M10NativeTemporal)->calculate($h);foreach($t['backtests'] as $r){foreach($t['trends'] as $tr)if($tr['key']===$r['key']&&max($tr['years'])===$year-1)$q['rows'][]=$r+['forecast_year'=>$year,'training_through'=>$year-1];}}
   $cov=self::archive($base,'forecast-coverage');$per=self::archive($base,'forecast-period');$ind=self::archive($base,'forecast-independent');
   $q['context']=['prior_run'=>'20261228-061226-740','raw_2026_matches'=>$cov['live_raw_matched'],'certified_2026'=>$per['certified_count'],'historical_holdout'=>$ind['metrics_by_indicator'],'limitations'=>'Proyeksi eksploratif; bukan validasi prospektif atau interval terkalibrasi.'];
  } elseif($task==='sae'){
   $a=self::archive($base,'sae');$n=self::archive($base,'sae-national-district');
   $q['source_mode']='ARCHIVED_ACTUAL_DIAGNOSTIC';
   if($year===2024&&$scope==='national')$q['rows']=$a['province']['rows'];
   if($year===2024&&$scope==='district')$q['rows']=array_values(array_filter($a['aceh_leave_area_out']['rows'],fn($r)=>$r['code']===$region));
   $q['context']=['prior_run'=>'20261228-061226-740','province_count'=>$a['province']['area_count'],'district_comparators'=>$a['district_source_matches'],'national_eligible_rows'=>count($n['rows']),'limitations'=>'Pembanding direct estimate bukan latent truth independen; tidak ada estimasi distrik nasional resmi.'];
  } elseif($task==='spatial'){
   $a=self::archive($base,'spatial');$q['source_mode']='ARCHIVED_ACTUAL_DIAGNOSTIC';
   // Do not relabel as a requested survey year: archived actual source has unresolved period.
   $q['context']=['prior_run'=>'20261228-061226-740','boundary_vintage'=>$a['boundary_vintage'],'nodes'=>$a['recomputed']['nodes'],'global_I_exploratory'=>$a['recomputed']['global_I_from_local_mean'],'by_significant_count'=>$a['by_significant_count'],'limitations'=>'Periode data dan batas belum berkualifikasi; tidak diberikan sebagai peta/inferensi tahun yang dipilih.'];
  } elseif($task==='evaluation'){
   $a=self::archive($base,'m10a');$q['source_mode']='ARCHIVED_ACTUAL_DIAGNOSTIC';
   if($scope==='district')$q['rows']=array_values(array_filter($a['rows'],fn($r)=>$r['region']===$region&&(int)$r['year']===$year));
   $q['context']=['prior_run'=>'20261228-061226-740','limitations'=>'Gap sumber dilaporkan; nilai kosong tetap kosong dan definisi/periode belum disahkan.'];
  } elseif($task==='causal'||$task==='portfolio'){
   $q['context']=['limitations'=>$task==='causal'?'Identifikasi kausal belum terbukti; gunakan diagnostik DID dengan data berpasangan.':'Tidak ada opsi dengan efek dan biaya terverifikasi; gunakan simulasi portofolio dengan batas fiskal yang dideklarasikan.','native_cli'=>'scripts/pi-m10-operational/Compute-Task.php'];
  } else {
   $a=self::archive($base,'m10c');$q['source_mode']='ARCHIVED_ACTUAL_DIAGNOSTIC';
   if($scope==='district'&&$region==='3471')$q['rows']=array_values(array_filter($a['review_packets'],fn($r)=>(int)$r['year']===$year));
   $q['context']=['prior_run'=>'20261228-061226-740','selected'=>[],'limitations'=>'Hipotesis dan opsi kajian saja; efek, biaya, kewenangan dan portofolio belum disahkan.'];
  }
  if($q['rows']){$q['status']='AVAILABLE_SCOPED';$q['message']='Hasil tersedia sesuai ruang lingkup, belum tersertifikasi.';}
  if($task==='recommendation'){$q['status']=$q['rows']?'REVIEW_ONLY_ABSTAIN':'HOLD_TASK_INPUT';$q['message']='Tidak ada rekomendasi intervensi yang disahkan.';}
  return $q;
 }
}
