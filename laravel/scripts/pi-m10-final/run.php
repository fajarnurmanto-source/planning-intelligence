<?php
declare(strict_types=1);
use App\Services\Pi\Development\M10FinalConsolidated as F;
use App\Services\Pi\Development\M10R4Data as D;
if(PHP_SAPI!=='cli'||$argc!==4)exit(64);
[$self,$root,$bundle,$out]=$argv;
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$e=$bundle.'/evidence';$s=$root.'/storage/app/pi-m10';
$errors=[];$reports=[];
$run=function($name,$fn)use(&$errors,&$reports,$out){try{$reports[$name]=$fn();F::write($out.'/'.$name.'.json',$reports[$name]);}catch(Throwable $x){$errors[$name]=get_class($x);}};
$history=F::read($s.'/temporal-source.json');$f=F::read($s.'/forecast-calibration-2026.json');$prior=F::read($s.'/forecast-actual-coverage.json');$m=F::read($s.'/extended-read-model.json');
$raw=[];$acq=[];$key=\App\Services\Pi\Development\BpsCredential::resolve();
if($key==='')throw new RuntimeException('CANONICAL_BPS_CREDENTIAL_REQUIRED');
$cache=$s.'/r5-runtime-cache';if(!is_dir($cache)&&!mkdir($cache,0700,true))throw new RuntimeException('CACHE_DIR_HOLD');
foreach([$e.'/r4-catalog',$e.'/r5-cache',$e.'/r6-replay'] as $seed){foreach(glob($seed.'/*.json')?:[] as $file){$name=basename($file);$raw=file_get_contents($file);if(!str_ends_with($name,hash('sha256',$raw).'.json')||str_contains($raw,$key))continue;if(!is_file($cache.'/'.$name)&&!copy($file,$cache.'/'.$name))throw new RuntimeException('CACHE_SEED_HOLD');}}unset($raw);
$catalog=[];$series=[];
foreach(['0000','3400'] as $domain){$catalog[$domain]=D::discover((string)$domain,$key,$out,$cache);}
F::write($out.'/r4-catalogue.json',$catalog);
$fetch=function($domain,$id,$year)use($key,$out,$cache,&$series,&$acq){$k="$domain/$id/$year";if(array_key_exists($k,$series))return $series[$k];try{$series[$k]=D::capture($domain,$id,$year,$key,$out,$cache);$acq[$k]=['status'=>'ACQUIRED_CANDIDATE','rows'=>count($series[$k])];}catch(Throwable $x){$series[$k]=[];$acq[$k]=['status'=>'ACQUISITION_HOLD','error_type'=>get_class($x)];}return $series[$k];};
foreach($f['candidates'] as $c){$k=$c['key'];$fetch((string)$k[0],$k[1],126);}
foreach($catalog as $domain=>$cat){foreach($cat['candidates'] as $kind=>$items){foreach(array_slice($items,0,12) as $item){$years=$domain==='0000'?match($kind){'rse'=>[124],'ipm'=>[123,126],'poverty_p0'=>[124,126],default=>[126]}:($kind==='growth'?[124,125,126]:[126]);foreach($years as $year)$fetch((string)$domain,$item['id'],$year);}}}
$raw=[];foreach($series as $rows){foreach($rows as $row)$raw[]=$row;}unset($rows,$row);
F::write($out.'/runtime-memory.json',['limit'=>ini_get('memory_limit'),'peak_bytes'=>memory_get_peak_usage(true),'retained_rows'=>count($raw),'cache_files'=>count(glob($cache.'/*.json')?:[])]);
F::write($out.'/acquisition.json',$acq);
$run('forecast-coverage',function()use($f,$prior,$raw,$history,$out){$r=F::coverage($f,$prior,$raw,$history);$r['coverage_regression_pass']=($r['unique_diagnostic_counts'][621]??0)>=460 && !$r['conflicts'];if(!$r['coverage_regression_pass']){F::write($out.'/forecast-coverage-hold.json',$r);throw new RuntimeException('FORECAST_COVERAGE_REGRESSION_HOLD');}return $r;});
$run('forecast-independent',fn()=>F::historical($history));
$run('sae',fn()=>F::sae(F::read($s.'/sae-province-frame-source.json'),F::read($e.'/sae-aceh.json'),F::read($e.'/identity-BPS_domains.json')));
// Optional real BPS district direct/RSE/IPM series IDs. Never infer a variance from population.
$run('sae-national-district',function()use($series,$e){
 $groups=['direct'=>[],'rse'=>[],'ipm'=>[]];foreach($series as $k=>$rows){if(!str_starts_with($k,'0000/'))continue;foreach($rows as $r){$kind=D::classify($r['indicator']);if($kind==='poverty_p0')$kind='direct';if(isset($groups[$kind]))$groups[$kind][]=$r;}}
 return F::districtSae($groups['direct'],$groups['rse'],$groups['ipm'],F::read($e.'/identity-BPS_domains.json'));
});
$run('r4-target-candidates',fn()=>['status'=>'CANDIDATE_REVIEW_ONLY','rows'=>D::targetCandidates($m['evaluation'],$raw),'admission'=>false]);
$run('spatial',fn()=>F::spatial(F::read($s.'/local-moran-actual.json')));
$run('m10a',fn()=>\App\Services\Pi\Development\M10R5Evaluation::evaluate($m,$raw,(int)gmdate('Y')));
$run('m10c',fn()=>F::recommendation($m,$reports['m10a']));
F::write($out.'/computations.json',['status'=>$errors?'TECHNICAL_HOLD':'COMPUTATIONS_COMPLETED_SCOPED','errors'=>$errors,'reports'=>array_map(fn($r)=>$r['status'],$reports),'formal_m10'=>'PARTIAL','production_admission'=>false]);
$html='<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>M10 Consolidated</title><style>body{font:16px system-ui;max-width:960px;margin:32px auto;padding:0 20px}section{border-bottom:1px solid #ddd;padding:12px 0}pre{white-space:pre-wrap;overflow-wrap:anywhere}table{border-collapse:collapse}td,th{padding:8px;border-bottom:1px solid #ddd;text-align:left}</style><h1>PI M10 — hasil perhitungan</h1><p>Formal M10: PARTIAL; tidak ada production admission.</p>';
$esc=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
foreach($reports as $n=>$r)$html.='<section><h2>'.$esc($n).'</h2><p>'.$esc($r['status']).'</p><a href="'.$esc($n).'.json">Receipt JSON</a></section>';
if(isset($reports['m10a'])){$html.='<h2>Target dan realisasi Kota Yogyakarta</h2><table><tr><th>Indikator</th><th>Tahun</th><th>Target</th><th>Realisasi</th><th>Gap</th></tr>';foreach($reports['m10a']['rows'] as $r)$html.='<tr><td>'.$esc($r['indicator']).'</td><td>'.$esc($r['year']).'</td><td>'.$esc(implode(' – ',$r['target'])).'</td><td>'.$esc($r['actual']??'Belum tersedia').'</td><td>'.$esc($r['recomputed_gap']??'–').'</td></tr>';$html.='</table>';}
file_put_contents($out.'/REPORT.html',$html);
exit($errors?1:0);
