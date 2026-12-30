<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

final class M10NativeRollingForecast
{
    private static function mean(array $a):float{return array_sum($a)/count($a);}
    private static function linear(array $y,int $h):float
    {
        $n=count($y);$mx=($n-1)/2;$my=self::mean($y);$num=0.;$den=0.;foreach($y as $i=>$v){$num+=($i-$mx)*($v-$my);$den+=($i-$mx)**2;}return $my+$num/$den*($n+$h-1-$mx);
    }
    private static function breakPrediction(array $y,int $h):float
    {
        // OLS with intercept, time, and one step dummy; group-demeaned common slope.
        $n=count($y);$best=INF;$prediction=null;
        for($c=4;$c<$n-3;$c++){
            $mu=[self::mean(array_slice($y,0,$c)),self::mean(array_slice($y,$c))];$mt=[($c-1)/2,($c+$n-1)/2];$num=0.;$den=0.;
            foreach($y as $i=>$v){$g=(int)($i>=$c);$num+=($i-$mt[$g])*($v-$mu[$g]);$den+=($i-$mt[$g])**2;}
            $b=$num/$den;$rss=0.;foreach($y as $i=>$v){$g=(int)($i>=$c);$rss+=($v-$mu[$g]-$b*($i-$mt[$g]))**2;}
            $score=$n*log(max($rss/$n,1e-12))+4*log($n);
            if($score<$best){$best=$score;$prediction=$mu[1]+$b*($n+$h-1-$mt[1]);}
        }
        if($prediction===null)throw new \RuntimeException('break design');return $prediction;
    }
    public static function calculate(array $y,mixed $h=1,mixed $season=null):array
    {
        $n=count($y);if(!array_is_list($y)||$n>150||!is_int($h)||$h<1||$h>4||$n<8+$h||($season!==null&&(!is_int($season)||$season<2||$season>$n)))throw new \RuntimeException('series design');
        foreach($y as $v)if(!(is_int($v)||is_float($v))||!is_finite((float)$v))throw new \RuntimeException('series design');
        $names=['naive','local_mean','drift','linear','local_linear','break'];if($season!==null)$names[]='seasonal';
        $history=[];$rows=[];$future=null;
        for($end=max(8,$season??0);$end<=$n;$end++){
            $train=array_slice($y,0,$end);$eligible=array_values(array_filter($names,fn($k)=>$k!=='break'||$end>=10));$p=[];
            foreach($eligible as $k)$p[$k]=match($k){'naive'=>(float)end($train),'local_mean'=>self::mean(array_slice($train,-4)),'drift'=>end($train)+$h*(end($train)-$train[0])/($end-1),'linear'=>self::linear($train,$h),'local_linear'=>self::linear(array_slice($train,-8),$h),'break'=>self::breakPrediction($train,$h),'seasonal'=>$train[$end-$season+($h-1)%$season]};
            $common=[];foreach($history as $o=>$pred)if($o+$h<=$end&&!array_diff($eligible,array_keys($pred)))$common[]=$o;$common=array_slice($common,-24);
            $scores=[];$chosen='naive';if(count($common)>=5){foreach($eligible as $k)$scores[$k]=self::mean(array_map(fn($o)=>abs($history[$o][$k]-$y[$o+$h-1]),$common));$order=$eligible;usort($order,fn($a,$b)=>($scores[$a]<=>$scores[$b])?:((int)($a!=='naive')<=>(int)($b!=='naive'))?:strcmp($a,$b));$chosen=$order[0];}
            $errs=[];foreach($rows as $r)if($r['target']<$end)$errs[]=abs($r['actual']-$r['prediction']);sort($errs,SORT_NUMERIC);$rank=(int)ceil((count($errs)+1)*.95);$rad=$rank<=count($errs)?$errs[$rank-1]:null;
            $r=['origin'=>$end-1,'target'=>$end+$h-1,'model'=>$chosen,'prediction'=>$p[$chosen],'naive'=>$p['naive'],'common_folds'=>count($common),'scores'=>$scores?:new \stdClass,'interval'=>$rad===null?null:[$p[$chosen]-$rad,$p[$chosen]+$rad]];
            if($end+$h-1<$n){$r['actual']=(float)$y[$end+$h-1];$rows[]=$r;$history[$end]=$p;}if($end===$n)$future=$r;
        }
        $cov=[];foreach($rows as $r)if($r['interval']!==null)$cov[]=(int)($r['interval'][0]<=$r['actual']&&$r['actual']<=$r['interval'][1]);
        return ['rows'=>$rows,'future'=>$future,'mae'=>$rows?self::mean(array_map(fn($r)=>abs($r['actual']-$r['prediction']),$rows)):null,'naive_mae'=>$rows?self::mean(array_map(fn($r)=>abs($r['actual']-$r['naive']),$rows)):null,'coverage'=>$cov?self::mean($cov):null,'interval_folds'=>count($cov),'season'=>$season,'scope'=>'EXPLORATORY_NOT_ADMITTED'];
    }
}
