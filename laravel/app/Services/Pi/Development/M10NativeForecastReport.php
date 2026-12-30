<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10NativeForecastReport {
    private static function minimize(callable $f,float $l,float $h):float {
        $best=$l;$bv=$f($l);$step=($h-$l)/80;for($i=1;$i<=80;$i++){$x=$l+$i*$step;$v=$f($x);if($v<$bv){$best=$x;$bv=$v;}}
        $a=max($l,$best-$step);$b=min($h,$best+$step);for($i=0;$i<70;$i++){$x=$a+($b-$a)/3;$y=$b-($b-$a)/3;if($f($x)<$f($y)){$b=$y;}else{$a=$x;}}$x=($a+$b)/2;return $f($x)<$bv?$x:$best;
    }
    public static function predict(string $model,array $v,int $h):array {
        $S=M10NativeStatisticalPipeline::class;$S::need(count($v)>=8&&$h>=1&&$h<=5&&count(array_filter($v,[$S,'number']))===count($v),'forecast input HOLD');$last=end($v);if($model==='Naive'){return array_fill(0,$h,$last);}
        if($model==='ETS'){
            $profile=static function($a)use($v){$w=1.;$c=0.;$num=$den=0.;$terms=[];foreach($v as $y){$terms[]=[$w,$y-$c];$num+=$w*($y-$c);$den+=$w*$w;$w*=1-$a;$c=$a*$y+(1-$a)*$c;}$init=$num/$den;$ss=0.;foreach($terms as [$weight,$z]){$ss+=($z-$weight*$init)**2;}return [$ss,$c+$w*$init];};
            $a=self::minimize(fn($x)=>$profile($x)[0],0.,1.);return array_fill(0,$h,$profile($a)[1]);
        }
        $S::need($model==='ARIMA','model HOLD');
        $profile=static function($p)use($v){$w=1-$p*$p;$a=1-$p;$den=$w;$num=$w*$v[0];$n=count($v);for($i=1;$i<$n;$i++){$num+=$a*($v[$i]-$p*$v[$i-1]);$den+=$a*$a;}$mu=$num/$den;$ss=$w*($v[0]-$mu)**2;for($i=1;$i<$n;$i++){$ss+=($v[$i]-$p*$v[$i-1]-$a*$mu)**2;}return [$ss>1e-20?$n*log($ss/$n)-log($w):INF,$mu];};
        $p=self::minimize(fn($x)=>$profile($x)[0],-.999999,.999999);[$obj,$mu]=$profile($p);$S::need(is_finite($obj)&&abs($p)<.999998,'ARIMA convergence HOLD');return array_map(fn($i)=>$mu+$p**$i*($last-$mu),range(1,$h));
    }
    private static function metrics(array $e):array {return ['folds'=>count($e),'MAE'=>array_sum(array_map('abs',$e))/count($e),'RMSE'=>sqrt(array_sum(array_map(fn($x)=>$x*$x,$e))/count($e))];}
    public static function universal(array $years,array $v,int $h):array {
        M10NativeStatisticalPipeline::need(count($v)>=12&&$years===range($years[0],$years[0]+count($v)-1)&&$h>=1&&$h<=5,'invalid periods or horizon');$names=['Naive','ETS','ARIMA'];$results=[];
        for($j=1;$j<=$h;$j++){$errors=[];for($i=8;$i<=count($v)-$j;$i++){try{$pred=[];foreach($names as $m){$pred[$m]=self::predict($m,array_slice($v,0,$i),$j);}}catch(\Throwable){continue;}foreach($pred as $m=>$p){$errors[$m][]=$p[$j-1]-$v[$i+$j-1];}}$results[$j]=array_map([self::class,'metrics'],$errors);}
        try{$future=[];foreach($names as $m){$future[$m]=self::predict($m,$v,$h);}}catch(\Throwable){$future=[];}
        return ['backtest'=>$results,'forecast'=>$future,'selection'=>'HOLD_SMALL_SAMPLE','interval'=>'NOT_VALIDATED'];
    }
    public static function compare(array $f,array $t):array {
        foreach(['region','indicator','unit','year'] as $k){if(!isset($f[$k],$t[$k])||$f[$k]!==$t[$k])return ['status'=>'HOLD_IDENTITY'];}
        $S=M10NativeStatisticalPipeline::class;foreach([$f['value']??null,$t['lower']??null,$t['upper']??null] as $v){if(!$S::number($v))return ['status'=>'HOLD_DATA'];}
        $v=$f['value'];$l=$t['lower'];$u=$t['upper'];if($l>$u)return ['status'=>'HOLD_DATA'];return ['status'=>$v<$l?'BELOW_RANGE':($v>$u?'ABOVE_RANGE':'WITHIN_RANGE'),'gap_lower'=>max(0,$l-$v),'gap_upper'=>max(0,$v-$u),'probability'=>'HOLD_UNCALIBRATED'];
    }
    public static function run(string $dl):array {
        $S=M10NativeStatisticalPipeline::class;$folder=$dl.'/PI_M10B5';$years=range(2011,2025);$universal=[];$rows=[];$regions=[3400,3401,3402,3403,3404,3471];$series=$sources=[];
        foreach($years as $yr){$t=$yr-1900;$file="Growth-$t.json";[$j,$sha]=$S::bps("$folder/$file",383,$yr,'Persen');$S::need(($j['status']??null)==='OK'&&str_contains($j['var'][0]['label']??'','Konstan 2010'),'growth metadata HOLD');
            foreach($regions as $r){$matching=array_values(array_filter($j['vervar'],fn($x)=>$x['val']===$r));$S::need(count($matching)===1&&($r!==3471||$matching[0]['label']==='Kota Yogyakarta'),'growth identity HOLD');$key="{$r}3830{$t}0";$v=$S::val($j,$r,383,0,$yr);$series[$r][]=$v;$sources[$r][]=['sha256'=>$sha,'key'=>$key,'file'=>$file];if($r===3471){$rows[]=['year'=>$yr,'value'=>$v,'sha256'=>$sha,'locator'=>$key,'source'=>$file];}}}
        $v=$series[3471];$models=[];foreach(['Naive','ETS','ARIMA'] as $m){try{$folds=$e=[];for($i=8;$i<count($v);$i++){$p=self::predict($m,array_slice($v,0,$i),1)[0];$e[]=$err=$v[$i]-$p;$folds[]=['year'=>$years[$i],'actual'=>$v[$i],'prediction'=>$p,'error'=>$err];}$metrics=self::metrics($e);$models[$m]=['mae'=>$metrics['MAE'],'rmse'=>$metrics['RMSE'],'folds'=>$folds,'forecast'=>array_combine(range(2026,2029),self::predict($m,$v,4))];}catch(\Throwable $e){$models[$m]=['hold'=>$e->getMessage()];}}
        $S::need(isset($models['Naive']['mae'],$models['ETS']['forecast']),'forecast model HOLD');$report=['rows'=>$rows,'models'=>$models,'selection'=>'HOLD_SMALL_SAMPLE','numeric_admission'=>0,'validation'=>'rolling one-step; seven folds; multi-step accuracy not established'];
        foreach($regions as $r){$universal[$r]=['sources'=>$sources[$r]]+self::universal($years,$series[$r],4);}$universal['synthetic']=self::universal(range(2000,2014),array_map(fn($i)=>10+$i*.2+sin($i),range(0,14)),2);
        $targets=$S::ranges($S::pdfPage($dl.'/PI_M10A_Official/RPJMD.pdf',308),true);$gap=[];foreach(range(2026,2029) as $yr){$id=['region'=>'3471','indicator'=>'PDRB_ADHK_GROWTH','unit'=>'percent','year'=>$yr];$f=$id+['value'=>$models['ETS']['forecast'][$yr]];$t=$id+['lower'=>$targets[$yr][0],'upper'=>$targets[$yr][1]];$gap[]=['forecast'=>$f,'target'=>$t,'result'=>self::compare($f,$t),'source'=>['sha256'=>M10NativeReconciliation::PDF_SHA,'page'=>308,'table'=>177],'forecast_origin'=>'live ETS execution; exploratory candidate'];}
        $S::write("$folder/Forecast.json",$report);$S::write("$folder/Universal.json",$universal);$S::write("$dl/PI_M10B5_TargetGap.json",$gap);return ['case'=>$report,'universal'=>$universal,'target_gap'=>$gap];
    }
}
