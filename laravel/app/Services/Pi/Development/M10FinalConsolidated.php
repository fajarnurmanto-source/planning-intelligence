<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

final class M10FinalConsolidated
{
    public static function read(string $p): array {
        $s=file_get_contents($p);
        if($s===false)throw new \RuntimeException('Input unavailable: '.basename($p));
        return json_decode(preg_replace('/^\xEF\xBB\xBF/','',$s),true,512,JSON_THROW_ON_ERROR);
    }
    public static function write(string $p,array $v):void {
        $s=json_encode($v,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(file_put_contents($p,$s,LOCK_EX)!==strlen($s))throw new \RuntimeException('Write failed');
    }
    private static function key(array $k):string{return json_encode($k,JSON_THROW_ON_ERROR);}
    private static function need(bool $v,string $m):void{if(!$v)throw new \RuntimeException($m);}
    private static function finite($x):bool{return is_numeric($x)&&is_finite((float)$x);}
    private static function metrics(array $r):array {
        if(!$r)return ['n'=>0,'mae'=>null,'rmse'=>null,'naive_mae'=>null];
        $e=array_column($r,'error');return ['n'=>count($r),'mae'=>array_sum($e)/count($r),'rmse'=>sqrt(array_sum(array_map(fn($x)=>$x*$x,$e))/count($r)),'naive_mae'=>array_sum(array_column($r,'naive_error'))/count($r)];
    }
    // Native BPS axis parser; matching requires numeric code, all dimensions, labels, year and unit.
    public static function capture(int $var,int $yearId,string $key,string $out):array {
        $a=(new M10StatisticalAcquisition)->bps('0000',$var,$yearId,$key);
        $sha=hash('sha256',$a['raw']);$p=$out.'/bps-'.$var.'-'.$yearId.'-'.$sha.'.json';
        if(file_put_contents($p,$a['raw'],LOCK_EX)!==strlen($a['raw']))throw new \RuntimeException('Raw write failed');
        $d=json_decode($a['raw'],true,128,JSON_THROW_ON_ERROR);
        $h=(new M10StatisticalHarmonization)->bps($d,'0000',$sha);
        self::write($p.'.receipt.json',['source'=>$a['source'],'sha256'=>$sha,'acquired_at'=>gmdate('c'),'rows'=>count($h['rows']),'holds'=>count($h['holds'])]);
        return $h['rows'];
    }
    private static function norm(string $s):string{return strtoupper(trim(preg_replace('/\s+/',' ',strip_tags($s))));}
    public static function coverage(array $f,array $prior,array $actual,array $history):array {
        $last=[];foreach($history as $r){$k=$r['key'];if((int)$k[4]===2025&&($r['raw_verified']??false)===true)$last[self::key([$k[0],$k[1],$k[2],$k[3],$k[5]])]=$r;}
        $indexed=[];foreach($actual as $r){if((string)$r['period']!=='2026')continue;$a=$r['dimensions'];$k=self::key([$r['domain']??'0000',(int)$a['var']['val'],(string)$a['vervar']['val'],(string)$a['turvar']['val'],(string)$a['turtahun']['val']]);$indexed[$k][$r['sha256'].'|'.$r['locator']]=$r;}
        $prev=[];foreach($prior['rows'] as $r)$prev[self::key($r['key'])]=$r;
        $matches=[];$missing=[];$conflicts=[];
        foreach($f['candidates'] as $c){
            $k=self::key($c['key']);$rows=array_values($indexed[$k]??[]);$b=$last[$k]??null;
            if(count($rows)!==1||!$b){if(!isset($prev[$k]))$missing[]=$c['key'];continue;}
            $r=$rows[0];$unit=self::norm((string)$r['unit']);$v=$r['value'];
            $label=self::norm($r['category']);$indicator=self::norm($r['indicator']);
            $ok=(string)$r['period']==='2026'&&in_array($unit,['PERSEN','PERCENT','%'],true)&&self::finite($v)&&($r['dimensions']['turtahun']['val']??null)!==null
                &&$label===self::norm($c['label'])&&($b['receipt_sha256']??null)===$c['last_source_receipt']
                &&(($c['key'][1]===621&&str_contains($indicator,'MISKIN')&&(float)$v>=0&&(float)$v<=100)
                ||($c['key'][1]===383&&str_contains($indicator,'PERTUMBUHAN')&&(float)$v>=-100));
            if(!$ok){if(!isset($prev[$k]))$missing[]=$c['key'];continue;}
            if(isset($prev[$k])&&abs((float)$prev[$k]['actual_percent']-(float)$v)>1e-9){$conflicts[]=['key'=>$c['key'],'prior'=>$prev[$k]['actual_percent'],'live'=>(float)$v,'sha256'=>$r['sha256']];continue;}
            $matches[]=['key'=>$c['key'],'actual'=>(float)$v,'forecast'=>$c['point_candidate'],'error'=>abs((float)$v-$c['point_candidate']),'naive_error'=>abs((float)$v-(float)$b['value']),'sha256'=>$r['sha256'],'locator'=>$r['locator'],'metadata'=>$r['dimensions'],'period_certified'=>false,'admitted'=>false];
        }
        $union=$prev;foreach($matches as $r)$union[self::key($r['key'])]=$r;
        $counts=[621=>0,383=>0];foreach($union as $r)$counts[$r['key'][1]]++;
        return ['status'=>'HOLD_PERIOD_AND_PROSPECTIVE_CERTIFICATION','prior_reported'=>count($prev),'live_raw_matched'=>count($matches),'unique_diagnostic_counts'=>$counts,'eligible'=>[621=>460,383=>4],'missing_keys'=>$missing,'conflicts'=>$conflicts,'live_metrics'=>self::metrics($matches),'rows'=>$matches,'admission'=>false];
    }
    // Outer last-year holdout. The engine sees only training values, never held actual.
    public static function historical(array $history):array {
        $g=[];foreach($history as $r){if(($r['raw_verified']??false)!==true||!self::finite($r['value']))continue;$k=$r['key'];$g[self::key([$k[0],$k[1],$k[2],$k[3],$k[5]])][(int)$k[4]][]=$r;}
        $out=[];foreach($g as $key=>$years){ksort($years);$ys=array_keys($years);if(count($ys)<10||end($ys)!==2025||$ys!==range(min($ys),2025)||max(array_map('count',$years))!==1)continue;
            $v=array_map(fn($a)=>(float)$a[0]['value'],array_values($years));$actual=array_pop($v);
            $scores=['naive'=>0.0,'rolling'=>0.0];$n=0;
            for($i=9;$i<count($v);$i++){ $train=array_slice($v,0,$i);$candidate=M10NativeRollingForecast::calculate($train)['future'];$scores['naive']+=abs($v[$i]-end($train));$scores['rolling']+=abs($v[$i]-$candidate['prediction']);$n++; }
            $p=($n>0&&$scores['rolling']<$scores['naive'])?M10NativeRollingForecast::calculate($v)['future']:['prediction'=>end($v),'model'=>'naive'];$out[]=['key'=>json_decode($key,true),'training_through'=>2024,'holdout_year'=>2025,'actual'=>$actual,'prediction'=>$p['prediction'],'method'=>$p['model'],'error'=>abs($actual-$p['prediction']),'naive_error'=>abs($actual-end($v))];
        }
        $by=[];foreach($out as $r)$by[$r['key'][1]][]=$r;
        return ['status'=>'RETROSPECTIVE_OUTER_HOLDOUT_NOT_PROSPECTIVE','metrics_by_indicator'=>array_map([self::class,'metrics'],$by),'rows'=>$out,'independent_prospective'=>false,'admission'=>false];
    }
    public static function sae(array $province,array $aceh,array $catalog):array {
        $pr=M10NativeSaeProvinceFrame::evaluate($province);
        // Held area not included in training; fixed covariate specification, no latent truth assertion.
        $rows=$aceh['rows'];$out=[];
        foreach($rows as $i=>$r){$y=$x=$d=[];foreach($rows as $j=>$t){if($i===$j)continue;$y[]=$t['direct'];$x[]=[1.,($t['ipm']-75.)/10.];$d[]=$t['sampling_variance_pp2'];}
            $a=M10NativeSae::calculate(['direct'=>$y,'covariates'=>$x,'sampling_variance'=>$d,'reps'=>20])['A'];
            $sw=$sx=$sy=$sxx=$sxy=0.;foreach($y as $j=>$v){$w=1/($a+$d[$j]);$z=$x[$j][1];$sw+=$w;$sx+=$w*$z;$sy+=$w*$v;$sxx+=$w*$z*$z;$sxy+=$w*$z*$v;}
            $det=$sw*$sxx-$sx*$sx;self::need($det>0,'SAE rank');$b=($sw*$sxy-$sx*$sy)/$det;$p=($sy-$b*$sx)/$sw+$b*($r['ipm']-75.)/10.;
            $out[]=['code'=>$r['code'],'held_direct'=>$r['direct'],'prediction'=>$p,'error'=>abs($p-$r['direct']),'naive_error'=>abs($sy/$sw-$r['direct'])];
        }
        $present=array_column($rows,null,'code');$frame=[];foreach($catalog['data'][1] as $r){$id=(string)$r['domain_id'];if(!preg_match('/^\d{4}$/D',$id)||substr($id,2)==='00')continue;
            self::need(!isset($frame[$id]),'Duplicate BPS district code');$frame[$id]=['code'=>$id,'label'=>$r['domain_name'],'source_url'=>$r['domain_url'],'direct_se_covariate_available'=>isset($present[$id]),'period_vintage_certified'=>false];}
        return ['status'=>'HOLD_NATIONAL_DISTRICT_AND_INDEPENDENT_LATENT_VALIDATION','province'=>$pr,'aceh_leave_area_out'=>['metrics'=>self::metrics($out),'rows'=>$out],'catalogue_candidate_count'=>count($frame),'district_source_matches'=>count(array_filter($frame,fn($r)=>$r['direct_se_covariate_available'])),'district_frame'=>array_values($frame),'national_district_certified'=>false,'independent_latent_validation'=>false,'admission'=>false];
    }
    // District frames derived from official raw BPS axes, not from imputed variance.
    public static function districtSae(array $direct,array $rse,array $ipm,array $catalog):array {
        $index=function(array $rows,string $kind):array{
            $out=[];foreach($rows as $r){$a=$r['dimensions'];$code=(string)$a['vervar']['val'];$v=$r['value'];
                if(!preg_match('/^\d{4}$/D',$code)||substr($code,2)==='00'||!self::finite($v)||(string)$a['turvar']['val']!=='0'||(string)$a['turtahun']['val']!=='0')continue;
                $title=self::norm($r['indicator']);$unit=self::norm((string)$r['unit']);$year=(string)$r['period'];
                $ok=match($kind){
                    'direct'=>$year==='2024'&&str_contains($title,'MISKIN')&&in_array($unit,['PERSEN','PERCENT','%'],true)&&(float)$v>0&&(float)$v<=100,
                    'rse'=>$year==='2024'&&str_contains($title,'MISKIN')&&(str_contains($title,'RSE')||str_contains($title,'RELATIVE STANDARD ERROR'))&&in_array($unit,['PERSEN','PERCENT','%'],true)&&(float)$v>0&&(float)$v<=100,
                    'ipm'=>$year==='2023'&&(str_contains($title,'INDEKS PEMBANGUNAN MANUSIA')||$title==='IPM')&&in_array($unit,['INDEKS','INDEX',''],true)&&(float)$v>0&&(float)$v<=100,
                };
                if($ok)$out[$code][]=$r;
            }return $out;
        };
        $a=$index($direct,'direct');$b=$index($rse,'rse');$c=$index($ipm,'ipm');$groups=[];$missing=[];$seen=[];
        foreach($catalog['data'][1] as $x){$id=(string)$x['domain_id'];if(!preg_match('/^\d{4}$/D',$id)||substr($id,2)==='00')continue;
            if(isset($seen[$id]))throw new \RuntimeException('Duplicate catalogue identity');$seen[$id]=true;
            if(count($a[$id]??[])!==1||count($b[$id]??[])!==1||count($c[$id]??[])!==1){$missing[]=$id;continue;}
            [$p,$q,$z]=[$a[$id][0],$b[$id][0],$c[$id][0]];
            if(self::norm($p['category'])!==self::norm($q['category'])||self::norm($p['category'])!==self::norm($z['category'])){$missing[]=$id;continue;}
            $groups[substr($id,0,2)][]=['code'=>$id,'direct'=>(float)$p['value'],'variance'=>((float)$p['value']*(float)$q['value']/100)**2,'ipm'=>(float)$z['value'],'sources'=>array_map(fn($r)=>['sha256'=>$r['sha256'],'locator'=>$r['locator'],'dimensions'=>$r['dimensions']],[$p,$q,$z])];
        }
        $out=[];$hes=[];foreach($groups as $province=>$rows){
            if(count($rows)<4||count($rows)>100){$hes[$province]='ENGINE_AREA_LIMIT';continue;}
            try{$fit=M10NativeSae::calculate(['direct'=>array_column($rows,'direct'),'covariates'=>array_map(fn($r)=>[1.,($r['ipm']-75.)/10.],$rows),'sampling_variance'=>array_column($rows,'variance'),'reps'=>199]);
                foreach($rows as $i=>$r)$out[]=$r+['estimate'=>$fit['pred'][$i],'mse'=>$fit['mse'][$i],'lower'=>$fit['lower'][$i],'upper'=>$fit['upper'][$i],'province_model'=>$province,'period_certified'=>false];
            }catch(\Throwable $x){$hes[$province]='ENGINE_DESIGN_HOLD';}
        }
        return ['status'=>'DISTRICT_RAW_CANDIDATE_DIAGNOSTIC_HOLD','catalogue_count'=>count($seen),'rows'=>$out,'missing_codes'=>$missing,'model_holds'=>$hes,'national_district_certified'=>false,'independent_outcome_validation'=>false,'admission'=>false];
    }
    public static function spatial(array $r):array {
        $v=[];foreach($r['local']['rows'] as $x)$v[$x['code']]=$x['value'];
        $e=M10NativeLocalMoran::evaluate($r['topology']['weights'],$v);
        self::need(abs($e['global_I_from_local_mean']-$r['local']['global_I_from_local_mean'])<1e-10,'R3 replay mismatch');
        $h=0.;for($i=1;$i<=count($v);$i++)$h+=1/$i;
        foreach($e['rows'] as &$x){$x['q_by']=min(1.,$x['q_bh']*$h);$x['by_reject_005']=$x['q_by']<=.05;}unset($x);
        return ['status'=>'HOLD_BOUNDARY_VINTAGE_AND_PERIOD','recomputed'=>$e,'by_significant_count'=>count(array_filter($e['rows'],fn($x)=>$x['by_reject_005'])),'boundary_vintage'=>$r['boundary_vintage'],'boundary_certified'=>false,'actual_inference'=>false,'admission'=>false];
    }
    public static function evaluation(array $m):array {
        $out=[];$seen=[];foreach($m['evaluation'] as $r){$k=$r['indicator'].'/'.$r['year'];self::need(!isset($seen[$k]),'Duplicate evaluation key');$seen[$k]=true;
            [$lo,$hi]=$r['target'];self::need(self::finite($lo)&&self::finite($hi)&&$lo<=$hi&&in_array($r['direction'],['up','down'],true),'Invalid target');
            $a=$r['actual'];$gap=null;$status='HOLD_NO_ACTUAL';$sourceMatches=[];
            if($a!==null){self::need(self::finite($a)&&preg_match('/^[a-f0-9]{64}$/D',$r['actual_receipt']??''),'Missing actual receipt');$gap=max(0.,$r['direction']==='up'?$lo-$a:$a-$hi);self::need(abs($gap-$r['adverse_gap'])<1e-9,'Existing gap mismatch');
                foreach(array_merge($m['statistics'],$m['source_reported_statistics']) as $s)if($s['key'][0]==='3471'&&(int)$s['key'][1]===(int)$r['year']&&$s['key'][2]===$r['indicator']&&$s['receipt_sha256']===$r['actual_receipt']&&(float)$s['value']===(float)$a)$sourceMatches[]=$s['key'];
                $status=$sourceMatches?($gap>0?'ADVERSE_GAP_SOURCE_REPORTED':'TARGET_MET_SOURCE_REPORTED'):'HOLD_SOURCE_BINDING';}
            $out[]=$r+['region'=>'3471','recomputed_gap'=>$gap,'evaluation_status'=>$status,'matched_source_keys'=>$sourceMatches,'certified'=>false];
        }
        return ['status'=>'PARTIAL_SOURCE_REPORTED_TARGET_ACTUAL','rows'=>$out,'actual_count'=>count(array_filter($out,fn($r)=>$r['actual']!==null)),'admission'=>false];
    }
    public static function recommendation(array $m,array $ev):array {
        $out=[];foreach($ev['rows'] as $r){if($r['evaluation_status']!=='ADVERSE_GAP_SOURCE_REPORTED')continue;
            $p=array_values(array_filter($m['problems'],fn($p)=>$p['indicator']===$r['indicator']&&$p['year']===$r['year']&&$p['source_receipt']===$r['actual_receipt']));
            $c=[];if($r['indicator']==='growth')foreach($m['candidates'] as $x){if($x['reason']!=='investment administration diagnostic relevance')continue;$c[]=['code'=>$x['code'],'label'=>$x['label'],'source_sha256'=>$x['source_sha256'],'page'=>$x['page'],'pagu_reported'=>$x['pagu_2027'],'parent_present'=>$x['parent_present'],'status'=>'REVIEW_ONLY_NOT_EFFECT_OR_COST_VERIFIED'];}
            $out[]=['indicator'=>$r['indicator'],'year'=>$r['year'],'gap'=>$r['recomputed_gap'],'actual_receipt'=>$r['actual_receipt'],'hypotheses'=>$p[0]['hypotheses']??[],'options'=>$c,'next_action'=>'Verify sector diagnosis, catalogue hierarchy, causal evidence, marginal cost and effect before selection','selected'=>[]];
        }
        return ['status'=>'ABSTAIN_UNVERIFIED_CAUSAL_EFFECT_COST_AND_CATALOGUE','review_packets'=>$out,'selected'=>[],'admission'=>false];
    }
}
