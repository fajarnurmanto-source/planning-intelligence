<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;
final class M10NativePanelReport {
    private static function mean(array $r):array {return array_map(fn($i)=>array_sum(array_column($r,$i))/count($r),[0,1,2]);}
    private static function fit(array $r,float $intercept=1.,int $effects=0):array {
        $n=count($r);$df=$n-3-$effects;M10NativeStatisticalPipeline::need($df>0,'panel degrees HOLD');
        // Center and scale predictors before solving the symmetric two-predictor system.
        [$mx,$mz,$my]=self::mean($r);$x=$z=$y=[];foreach($r as [$a,$b,$c]){$x[]=$a-$mx;$z[]=$b-$mz;$y[]=$c-$my;}
        $dot=fn($a,$b)=>array_sum(array_map(fn($v,$w)=>$v*$w,$a,$b));
        $xx=$dot($x,$x);$zz=$dot($z,$z);$xz=$dot($x,$z);$det=$xx*$zz-$xz*$xz;
        M10NativeStatisticalPipeline::need($xx>0&&$zz>0&&$det>1e-12*$xx*$zz&&$intercept>1e-12,'panel rank HOLD');
        $bx=($zz*$dot($x,$y)-$xz*$dot($z,$y))/$det;$bz=($xx*$dot($z,$y)-$xz*$dot($x,$y))/$det;$b0=($my-$bx*$mx-$bz*$mz)/$intercept;
        $rss=0.;$var=[0.,0.,0.];foreach($r as $i=>[$a,$b,$c]){$e=$c-$intercept*$b0-$a*$bx-$b*$bz;$rss+=$e*$e;$ix=($zz*$x[$i]-$xz*$z[$i])/$det;$iz=($xx*$z[$i]-$xz*$x[$i])/$det;$i0=(1/$n-$mx*$ix-$mz*$iz)/$intercept;foreach([$i0,$ix,$iz] as $j=>$v){$var[$j]+=$e*$e*$v*$v*$n/$df;}}
        $keys=['const','growth','log_pc'];$ss=$dot($y,$y);M10NativeStatisticalPipeline::need($ss>0,'panel variation HOLD');
        return ['coefficients'=>array_combine($keys,[$b0,$bx,$bz]),'r2'=>1-$rss/$ss,'nobs'=>$n,'df_resid'=>$df,'robust_se'=>array_combine($keys,array_map('sqrt',$var)),'rss'=>$rss,'vif'=>$xx*$zz/$det];
    }
    public static function models(array $rows):array {
        $all=$groups=$times=[];foreach($rows as $r){$g=$r['region'];$t=$r['year'];M10NativeStatisticalPipeline::need(!isset($groups[$g][$t]),'duplicate panel cell');$v=[$r['growth'],$r['log_pc'],$r['tpt']];$all[]=$v;$groups[$g][$t]=$v;$times[$t][$g]=$v;}
        $n=count($all);$g=count($groups);$t=count($times);M10NativeStatisticalPipeline::need($g>=4&&$t>=3&&$n===$g*$t,'balanced panel HOLD');
        $mu=self::mean($all);$em=array_map([self::class,'mean'],$groups);$tm=array_map([self::class,'mean'],$times);$one=$two=[];
        foreach($rows as $r){$v=[$r['growth'],$r['log_pc'],$r['tpt']];$a=$em[$r['region']];$b=$tm[$r['year']];$one[]=array_map(fn($i)=>$v[$i]-$a[$i]+$mu[$i],[0,1,2]);$two[]=array_map(fn($i)=>$v[$i]-$a[$i]-$b[$i]+2*$mu[$i],[0,1,2]);}
        $cem=self::fit($all);$fe=self::fit($one,1.,$g-1);$tw=self::fit($two,1.,$g+$t-2);
        $within=$fe['rss']/($n-$g-2);$between=self::fit(array_values($em))['rss']/($g-3);$u=max(0.,$between-$within/$t);M10NativeStatisticalPipeline::need($within>0,'REM variance HOLD');$theta=1-sqrt($within/($within+$t*$u));$re=[];
        foreach($rows as $r){$v=[$r['growth'],$r['log_pc'],$r['tpt']];$a=$em[$r['region']];$re[]=array_map(fn($i)=>$v[$i]-$theta*$a[$i],[0,1,2]);}
        $rem=self::fit($re,1-$theta);$models=['CEM'=>$cem,'FEM'=>$fe,'REM'=>$rem,'FEM_YEAR'=>$tw];
        foreach(['FEM'=>$g-1,'FEM_YEAR'=>$g+$t-2] as $k=>$df){$f=max(0.,($cem['rss']-$models[$k]['rss'])/$df/($models[$k]['rss']/$models[$k]['df_resid']));$models[$k]['poolability']=['stat'=>$f,'p'=>M10NativeAdvanced::fTail($f,$df,$models[$k]['df_resid']),'scope'=>'classical assumptions only'];}return $models;
    }
    public static function run(string $dl):array {
        $regions=[3401=>'kulonprogo',3402=>'bantul',3403=>'gunungkidul',3404=>'sleman',3471=>'yogyakarta'];$rows=[];$S=M10NativeStatisticalPipeline::class;
        for($t=120;$t<=124;$t++){$yr=1900+$t;[$a,$ha]=$S::bps("$dl/PI_M10B3/TPT-$t.json",149,$yr,'Persen');[$b,$hb]=$S::bps("$dl/PI_M10B4/var-383-th-$t.json",383,$yr,'Persen');[$c,$hc]=$S::bps("$dl/PI_M10B4/var-374-th-$t.json",374,$yr,'Ribu Rupiah');
            foreach([$a,$b,$c] as $j){$S::need(($j['status']??null)==='OK','source status HOLD');}
            $S::need(str_contains($a['var'][0]['note']??'','Sakernas')&&str_contains($a['var'][0]['note']??'','Agustus')&&str_contains($b['var'][0]['label']??'','Konstan 2010')&&count(array_filter($c['turvar'],fn($v)=>(string)$v['val']==='2'&&$v['label']==='Harga Konstan 2010'))===1,'panel axes HOLD');
            foreach($regions as $r=>$name){$ids=[];foreach([$a,$b,$c] as $j){$matches=array_values(array_filter($j['vervar'],fn($v)=>str_replace([' ','kota'],'',mb_strtolower($v['label']))===$name));$S::need(count($matches)===1,'panel region HOLD');$ids[]=$matches[0]['val'];}$S::need($ids[1]===$r&&$ids[2]===$r,'region code HOLD');
                $keys=["{$ids[0]}1490{$t}0","{$r}3830{$t}0","{$r}3742{$t}0"];$vals=[];foreach([$a,$b,$c] as $i=>$j){$v=$j['datacontent'][$keys[$i]]??null;$S::need(is_numeric($v)&&is_finite((float)$v),'panel value HOLD');$vals[]=(float)$v;}[$y,$growth,$pc]=$vals;$S::need($y>=0&&$y<=100&&$pc>0,'panel domain HOLD');$rows[]=['region'=>$r,'year'=>$yr,'tpt'=>$y,'growth'=>$growth,'log_pc'=>log($pc),'pc'=>$pc,'source'=>array_map(fn($h,$k)=>['sha256'=>$h,'locator'=>'/datacontent/'.$k],[$ha,$hb,$hc],$keys)];
            }}
        $fits=self::models($rows);$models=$diag=[];foreach($fits as $k=>$v){$models[$k]=array_intersect_key($v,array_flip(['coefficients','r2','nobs','df_resid']));$diag[$k]=array_intersect_key($v,array_flip(['coefficients','robust_se','df_resid','poolability']));}
        $sensitivity=[];foreach($regions as $r=>$name){try{$m=self::models(array_values(array_filter($rows,fn($v)=>$v['region']!==$r)));$sensitivity[$r]=array_map(fn($v)=>$v['coefficients'],$m);}catch(\Throwable $e){foreach(array_keys($models) as $k){$sensitivity[$r][$k]=['hold'=>'HOLD_MODEL_ELIGIBILITY_OR_FIT'];}}}
        $report=['rows'=>$rows,'models'=>$models,'vif_pooled'=>['growth'=>$fits['CEM']['vif'],'log_pc'=>$fits['CEM']['vif']],'scope'=>'EXPLORATORY_ONLY','limitations'=>['5 entities; conventional covariance only; inference not qualified','2019 excluded due source anomaly; 2025 unavailable for per capita','2020 population vintage comparability not established','no causal or model-selection claim'],'numeric_admission'=>0];
        $d=['models'=>$diag,'sensitivity'=>$sensitivity,'numeric_admission'=>0,'selection'=>'HOLD_SMALL_SAMPLE','inference'=>'EXPLORATORY_ONLY','limitations'=>['Five entities: cluster inference not qualified','Robust SE does not resolve serial or spatial dependence','Hausman and automatic selection withheld; no causal inference','2019 source anomaly and 2025 missing per capita; 2020 vintage comparability unresolved']];
        $S::write("$dl/PI_M10B4_Panel.json",$report);$S::write("$dl/PI_M10B4_Diagnostics.json",$d);return ['panel'=>$report,'diagnostics'=>$d];
    }
}
