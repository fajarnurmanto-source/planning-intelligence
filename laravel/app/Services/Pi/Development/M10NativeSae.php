<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Area-level Fay-Herriot REML with parametric refit bootstrap. */
final class M10NativeSae
{
    private static function number(mixed $x):bool {return (is_float($x)||is_int($x))&&is_finite((float)$x);}
    private static function require(bool $ok,string $reason):void {if(!$ok){throw new RuntimeException($reason);}}
    private static function dot(array $a,array $b):float {$s=0.;foreach($a as $i=>$v){$s+=$v*$b[$i];}return $s;}
    private static function fitAt(array $y,array $x,array $d,float $a):array {
        $p=count($x[0]);$mat=array_fill(0,$p,array_fill(0,$p,0.));$rhs=array_fill(0,$p,0.);$ld=0.;
        foreach($y as $i=>$v){$w=1/($d[$i]+$a);$ld+=log($d[$i]+$a);for($j=0;$j<$p;$j++){$rhs[$j]+=$x[$i][$j]*$w*$v;for($k=0;$k<=$j;$k++){$mat[$j][$k]+=$x[$i][$j]*$w*$x[$i][$k];}}}
        // Positive-definite weighted normal matrix, with explicit near-singular hold.
        $l=array_fill(0,$p,array_fill(0,$p,0.));$diag=0.;for($i=0;$i<$p;$i++){
            for($j=0;$j<=$i;$j++){$s=$mat[$i][$j];for($k=0;$k<$j;$k++){$s-=$l[$i][$k]*$l[$j][$k];}
                if($i===$j){self::require($s>1e-13*max(1e-300,$mat[$i][$i]),'FH design rank');$l[$i][$j]=sqrt($s);$diag+=log($s);}else{$l[$i][$j]=$s/$l[$j][$j];}
            }
        }
        $z=[];for($i=0;$i<$p;$i++){$s=$rhs[$i];for($j=0;$j<$i;$j++){$s-=$l[$i][$j]*$z[$j];}$z[$i]=$s/$l[$i][$i];}
        $beta=array_fill(0,$p,0.);for($i=$p-1;$i>=0;$i--){$s=$z[$i];for($j=$i+1;$j<$p;$j++){$s-=$l[$j][$i]*$beta[$j];}$beta[$i]=$s/$l[$i][$i];}
        $mu=[];$rss=0.;$pred=[];foreach($y as $i=>$v){$mu[$i]=self::dot($x[$i],$beta);$rss+=($v-$mu[$i])**2/($d[$i]+$a);$gamma=$a/($a+$d[$i]);$pred[]=$gamma*$v+(1-$gamma)*$mu[$i];}
        return ['objective'=>.5*($ld+$diag+$rss),'mu'=>$mu,'pred'=>$pred,'A'=>$a];
    }
    private static function fit(array $y,array $x,array $d):array {
        $m=array_sum($y)/count($y);$variance=array_sum(array_map(fn($v)=>($v-$m)**2,$y))/count($y);
        $lo=0.;$hi=max($variance*20,max($d)*20,1e-6);self::require(is_finite($hi),'FH variance');$phi=(sqrt(5)-1)/2;
        $a=$hi-$phi*($hi-$lo);$b=$lo+$phi*($hi-$lo);$fa=self::fitAt($y,$x,$d,$a);$fb=self::fitAt($y,$x,$d,$b);
        for($i=0;$i<90&&$hi-$lo>1e-8*max(1.,abs($a),abs($b));$i++){
            if($fa['objective']<$fb['objective']){$hi=$b;$b=$a;$fb=$fa;$a=$hi-$phi*($hi-$lo);$fa=self::fitAt($y,$x,$d,$a);}
            else{$lo=$a;$a=$b;$fa=$fb;$b=$lo+$phi*($hi-$lo);$fb=self::fitAt($y,$x,$d,$b);}
        }
        $best=$fa['objective']<$fb['objective']?$fa:$fb;$zero=self::fitAt($y,$x,$d,0.);
        return $zero['objective']<=$best['objective']?$zero:$best;
    }
    private static function q(array $v,float $prob):float {sort($v,SORT_NUMERIC);$i=(count($v)-1)*$prob;$l=(int)floor($i);$h=(int)ceil($i);return $v[$l]+($i-$l)*($v[$h]-$v[$l]);}
    public static function calculate(array $p):array {
        $y=$p['direct']??null;$x=$p['covariates']??null;$d=$p['sampling_variance']??null;$reps=$p['reps']??99;
        self::require(is_array($y)&&array_is_list($y)&&is_array($x)&&array_is_list($x)&&is_array($d)&&array_is_list($d)&&count($y)===count($x)&&count($y)===count($d)&&count($y)<=100&&count($y)>=4&&is_int($reps)&&$reps>=20&&$reps<=199,'FH design');
        $n=count($y);$cols=is_array($x[0])?count($x[0]):0;self::require($cols>0&&$n>$cols+2,'FH design');
        foreach($y as $i=>$v){self::require(self::number($v)&&self::number($d[$i])&&$d[$i]>0&&is_array($x[$i])&&array_is_list($x[$i])&&count($x[$i])===$cols,'FH design');foreach($x[$i] as $z){self::require(self::number($z),'FH design');}}
        // Same bounded REML/refit estimator, portable local random stream instead of NumPy PCG64.
        $deadline=microtime(true)+20;$fit=self::fit($y,$x,$d);$a=$fit['A'];
        if($a<=1e-10){return ['A'=>$a,'pred'=>$y,'mse'=>$d,'lower'=>array_map(fn($v,$s)=>$v-1.96*sqrt($s),$y,$d),'upper'=>array_map(fn($v,$s)=>$v+1.96*sqrt($s),$y,$d),'method'=>'DIRECT_FALLBACK_AT_BOUNDARY','reps'=>$reps];}
        $state=20261225;$normal=static function()use(&$state):float {
            $state=($state*48271)%2147483647;$u=$state/2147483647;$state=($state*48271)%2147483647;$v=$state/2147483647;return sqrt(-2*log($u))*cos(2*M_PI*$v);
        };
        $errors=array_fill(0,$n,[]);
        for($r=0;$r<$reps;$r++){
            self::require(microtime(true)<$deadline,'SAE native resource limit');$theta=[];$direct=[];
            for($i=0;$i<$n;$i++){$theta[]=$fit['mu'][$i]+sqrt($a)*$normal();}
            for($i=0;$i<$n;$i++){$direct[]=$theta[$i]+sqrt($d[$i])*$normal();}
            $refit=self::fit($direct,$x,$d);foreach($theta as $i=>$v){$errors[$i][]=$refit['pred'][$i]-$v;}
        }
        $mse=[];$lower=[];$upper=[];foreach($errors as $i=>$e){$mse[]=array_sum(array_map(fn($v)=>$v*$v,$e))/$reps;$lower[]=$fit['pred'][$i]-self::q($e,.975);$upper[]=$fit['pred'][$i]-self::q($e,.025);}
        $result=['A'=>$a,'pred'=>$fit['pred'],'mse'=>$mse,'lower'=>$lower,'upper'=>$upper,'method'=>'PARAMETRIC_BOOTSTRAP_REFIT','reps'=>$reps];json_encode($result,JSON_THROW_ON_ERROR);return $result;
    }
}
