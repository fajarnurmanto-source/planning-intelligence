<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Exploratory estimators only; no model, causal, numeric or production admission. */
final class M10NativeAdvanced
{
    private static function require(bool $ok,string $reason):void { if(!$ok){throw new RuntimeException($reason);} }
    private static function number(mixed $x):bool {return (is_float($x)||is_int($x))&&is_finite((float)$x);}
    private static function mean(array $a):float {return array_sum($a)/count($a);}
    private static function dot(array $a,array $b):float {$s=0.;foreach($a as $i=>$v){$s+=$v*$b[$i];}return $s;}
    private static function variance(array $a):float {$m=self::mean($a);return array_sum(array_map(fn($v)=>($v-$m)**2,$a))/(count($a)-1);}
    // Lanczos log-gamma and continued fraction for the regularized incomplete beta.
    private static function lgamma(float $z):float {
        $c=[676.5203681218851,-1259.1392167224028,771.3234287776531,-176.6150291621406,12.507343278686905,-.13857109526572012,9.984369578019572e-6,1.5056327351493116e-7];
        if($z<.5){return log(M_PI)-log(sin(M_PI*$z))-self::lgamma(1-$z);}
        $z-=1;$x=.99999999999980993;foreach($c as $i=>$v){$x+=$v/($z+$i+1);}$t=$z+7.5;return .5*log(2*M_PI)+($z+.5)*log($t)-$t+log($x);
    }
    private static function betaFraction(float $a,float $b,float $x):float {
        $tiny=1e-300;$qab=$a+$b;$qap=$a+1;$qam=$a-1;$c=1.;$d=1-$qab*$x/$qap;$d=1/(abs($d)<$tiny?$tiny:$d);$h=$d;
        for($m=1;$m<=250;$m++){
            $m2=2*$m;$aa=$m*($b-$m)*$x/(($qam+$m2)*($a+$m2));
            $d=1+$aa*$d;$c=1+$aa/$c;$d=1/(abs($d)<$tiny?$tiny:$d);if(abs($c)<$tiny){$c=$tiny;}$h*=$d*$c;
            $aa=-($a+$m)*($qab+$m)*$x/(($a+$m2)*($qap+$m2));$d=1+$aa*$d;$c=1+$aa/$c;$d=1/(abs($d)<$tiny?$tiny:$d);if(abs($c)<$tiny){$c=$tiny;}$delta=$d*$c;$h*=$delta;
            if(abs($delta-1)<3e-14){return $h;}
        }throw new RuntimeException('t quantile convergence');
    }
    private static function beta(float $a,float $b,float $x):float {
        if($x<=0){return 0.;}if($x>=1){return 1.;}
        $f=exp(self::lgamma($a+$b)-self::lgamma($a)-self::lgamma($b)+$a*log($x)+$b*log1p(-$x));
        return $x<($a+1)/($a+$b+2)?$f*self::betaFraction($a,$b,$x)/$a:1-$f*self::betaFraction($b,$a,1-$x)/$b;
    }
    public static function fTail(float $f,int $d1,int $d2):float {return self::beta($d2/2,$d1/2,$d2/($d2+$d1*$f));}
    private static function t975(float $df):float {
        $lo=0.;$hi=20.;for($i=0;$i<80;$i++){$m=($lo+$hi)/2;$tail=.5*self::beta($df/2,.5,$df/($df+$m*$m));if($tail>.025){$lo=$m;}else{$hi=$m;}}return ($lo+$hi)/2;
    }
    public static function did(array $p):array {
        $rows=$p['rows']??null;self::require(is_array($rows)&&array_is_list($rows)&&count($rows)<=400,'panel rows');$pairs=[];
        foreach($rows as $r){
            self::require(is_array($r)&&is_string($r['unit']??null)&&$r['unit']!==''&&in_array($r['treated']??null,[0,1],true)&&in_array($r['post']??null,[0,1],true)&&self::number($r['outcome']??null),'panel cell');
            $u=$r['unit'];$t=$r['post'];self::require(!isset($pairs[$u][$t]),'duplicate cell');$pairs[$u][$t]=[$r['treated'],$r['outcome']];
        }
        $a=[];$b=[];foreach($pairs as $x){self::require(count($x)===2&&isset($x[0],$x[1])&&$x[0][0]===$x[1][0],'panel consistency');$d=$x[1][1]-$x[0][1];if($x[0][0]){$a[]=$d;}else{$b[]=$d;}}
        self::require(count($a)>=3&&count($b)>=3,'insufficient groups');$est=self::mean($a)-self::mean($b);$va=self::variance($a)/count($a);$vb=self::variance($b)/count($b);$se=sqrt($va+$vb);$interval=null;
        if($se>0){$df=($va+$vb)**2/($va**2/(count($a)-1)+$vb**2/(count($b)-1));$width=self::t975($df)*$se;$interval=[$est-$width,$est+$width];}
        return ['estimate'=>$est,'treated'=>count($a),'control'=>count($b),'welch_se'=>$se,'interval'=>$interval,'identification'=>'NOT_ESTABLISHED','warning'=>'Two-period change comparison; no pretrend, interference, assignment or confounding validation.'];
    }
    public static function portfolio(array $p):array {
        $items=$p['items']??null;$budget=$p['budget']??null;
        self::require(is_array($items)&&array_is_list($items)&&count($items)>0&&count($items)<=50&&self::number($budget)&&$budget>=0,'budget/cost');
        $ids=[];$n=count($items);foreach($items as $i=>$r){
            self::require(is_array($r)&&is_string($r['id']??null)&&$r['id']!==''&&!isset($ids[$r['id']])&&self::number($r['cost']??null)&&$r['cost']>=0&&self::number($r['benefit']??null)&&is_string($r['category']??''),'unique items or cost');$ids[$r['id']]=$i;
        }
        $caps=$p['category_budgets']??[];self::require(is_array($caps),'category cap');foreach($caps as $v){self::require(self::number($v)&&$v>=0,'category cap');}
        $constraints=[];foreach(['exclusive_pairs','requires'] as $k){$list=$p[$k]??[];self::require(is_array($list)&&array_is_list($list),'constraint list');foreach($list as $pair){
            self::require(is_array($pair)&&array_is_list($pair)&&count($pair)===2&&is_string($pair[0])&&is_string($pair[1])&&isset($ids[$pair[0]],$ids[$pair[1]])&&$pair[0]!==$pair[1],'invalid pair');$constraints[]=[$k,$ids[$pair[0]],$ids[$pair[1]]];
        }}
        $required=$p['mandatory']??[];self::require(is_array($required)&&array_is_list($required),'mandatory list');$mandatory=[];foreach($required as $id){self::require(is_string($id)&&isset($ids[$id]),'mandatory item');$mandatory[$ids[$id]]=true;}
        $order=range(0,$n-1);usort($order,function($i,$j)use($items){$f=fn($k)=>$items[$k]['cost']>0?$items[$k]['benefit']/$items[$k]['cost']:($items[$k]['benefit']>0?INF:0);return ($f($j)<=>$f($i))?:($i<=>$j);});
        $best=-INF;$bestCost=0.;$bestSet=[];$nodes=0;$deadline=microtime(true)+18;$limited=false;
        $search=function(int $i,array $set,float $cost,float $score,array $cat)use(&$search,&$best,&$bestCost,&$bestSet,&$nodes,&$limited,$deadline,$items,$caps,$order,$n,$budget,$mandatory,$constraints){
            if(++$nodes>1000000||microtime(true)>$deadline){$limited=true;return;}
            foreach($constraints as [$kind,$a,$b]){
                if(($set[$a]??null)===1&&(($kind==='exclusive_pairs'&&($set[$b]??null)===1)||($kind==='requires'&&($set[$b]??null)===0))){return;}
            }
            if($i===$n){if($score>$best){$best=$score;$bestCost=$cost;$bestSet=$set;}return;}
            // Fractional relaxation is an upper bound even with additional constraints.
            $room=max(0.,$budget+1e-9-$cost);$upper=$score;
            for($k=$i;$k<$n;$k++){$r=$items[$order[$k]];if($r['benefit']<=0){continue;}if($r['cost']==0){$upper+=$r['benefit'];continue;}$amount=min($room,$r['cost']);$upper+=$r['benefit']*$amount/$r['cost'];$room-=$amount;}
            if(is_finite($best)&&($upper===$best||$upper<$best-1e-9*max(1.,abs($best)))){return;}
            $j=$order[$i];$r=$items[$j];$c=$r['category']??'';self::require(is_string($c),'category');$next=$cost+$r['cost'];$cc=($cat[$c]??0)+$r['cost'];
            if($next<=$budget+1e-9&&(!isset($caps[$c])||$cc<=$caps[$c]+1e-9)){$s=$set;$s[$j]=1;$nc=$cat;$nc[$c]=$cc;$search($i+1,$s,$next,$score+$r['benefit'],$nc);}
            if(!$limited&&!isset($mandatory[$j])){$set[$j]=0;$search($i+1,$set,$cost,$score,$cat);}
        };
        $search(0,[],0.,0.,[]);
        if($limited||!is_finite($best)){return ['status'=>'HOLD','message'=>$limited?'Native search limit; optimality not established':'Infeasible constraints','selection'=>[]];}
        $sel=[];foreach($items as $i=>$r){if(($bestSet[$i]??0)===1){$sel[]=$r['id'];}}
        return ['status'=>'OPTIMAL_FOR_SUPPLIED_INPUT_ONLY','selection'=>$sel,'cost'=>$bestCost,'objective'=>$best,'mip_gap'=>0.,'scope'=>'NOT_FISCAL_OR_POLICY_APPROVAL'];
    }
    public static function panel(array $p,bool $all=false):array {
        $rows=$p['rows']??null;self::require(is_array($rows)&&array_is_list($rows)&&count($rows)>=12&&count($rows)<=400,'panel sample bounds');
        $groups=[];$years=[];foreach($rows as $r){self::require(is_string($r['entity']??null)&&$r['entity']!==''&&is_int($r['year']??null)&&self::number($r['outcome']??null)&&self::number($r['x']??null),'panel rows');$e=$r['entity'];$t=$r['year'];self::require(!isset($groups[$e][$t]),'unique panel domain');$groups[$e][$t]=[$r['x'],$r['outcome']];$years[$t]=true;}
        $g=count($groups);$t=count($years);$n=count($rows);self::require($g>=3&&$t>=3&&$n===$g*$t,'balanced panel required');
        $x=array_column($rows,'x');$y=array_column($rows,'outcome');$mx=self::mean($x);$my=self::mean($y);
        $fit=function(array $a,array $b,float $shift=1.)use($n):array {
            $ma=self::mean($a);$mb=self::mean($b);$den=0.;$num=0.;$ss=0.;
            foreach($a as $i=>$v){$den+=($v-$ma)**2;$num+=($v-$ma)*($b[$i]-$mb);$ss+=($b[$i]-$mb)**2;}
            self::require($den>1e-20&&$shift>1e-12,'rank');$slope=$num/$den;$inter=($mb-$slope*$ma)/$shift;$rss=0.;foreach($a as $i=>$v){$rss+=($b[$i]-$shift*$inter-$slope*$v)**2;}
            return ['status'=>'EXPLORATORY_MODEL_FIT','coefficients'=>['const'=>$inter,'x'=>$slope],'r2'=>$ss>0?1-$rss/$ss:0.,'nobs'=>$n];
        };
        $cem=$fit($x,$y);self::require(is_finite($cem['coefficients']['x']),'rank');
        $models=['CEM'=>$cem];
        if($all){
            $byE=[];$byT=[];
            foreach($rows as $r){$e=$r['entity'];$yr=$r['year'];$byE[$e][0][]=$r['x'];$byE[$e][1][]=$r['outcome'];$byT[$yr][0][]=$r['x'];$byT[$yr][1][]=$r['outcome'];}
            $em=[];$tm=[];foreach($byE as $e=>$v){$em[$e]=[self::mean($v[0]),self::mean($v[1])];}foreach($byT as $yr=>$v){$tm[$yr]=[self::mean($v[0]),self::mean($v[1])];}
            $ax=[];$ay=[];$tx=[];$ty=[];foreach($rows as $r){[$ex,$ey]=$em[$r['entity']];[$zx,$zy]=$tm[$r['year']];$ax[]=$r['x']-$ex+$mx;$ay[]=$r['outcome']-$ey+$my;$tx[]=$r['x']-$ex-$zx+2*$mx;$ty[]=$r['outcome']-$ey-$zy+2*$my;}
            foreach(['FEM'=>[$ax,$ay],'FEM_YEAR'=>[$tx,$ty]] as $key=>[$u,$v]){
                try{$models[$key]=$fit($u,$v);}catch(\Throwable){$models[$key]=['status'=>'HOLD_MODEL_ELIGIBILITY_OR_FIT'];}
            }
            try{
                $within=$fit($ax,$ay);$bw=$within['coefficients'];$rss=0.;foreach($ax as $i=>$v){$rss+=($ay[$i]-$bw['const']-$bw['x']*$v)**2;}
                $s2e=$rss/($n-$g-1);
                $betweenX=array_column($em,0);$betweenY=array_column($em,1);$between=$fit($betweenX,$betweenY)['coefficients'];$rssB=0.;foreach($betweenX as $i=>$v){$rssB+=($betweenY[$i]-$between['const']-$between['x']*$v)**2;}
                $s2u=max(0.,$rssB/($g-2)-$s2e/$t);self::require($t*$s2u+$s2e>0,'random effects variance');
                $theta=1-sqrt($s2e/($t*$s2u+$s2e));$rx=[];$ry=[];foreach($rows as $r){[$ex,$ey]=$em[$r['entity']];$rx[]=$r['x']-$theta*$ex;$ry[]=$r['outcome']-$theta*$ey;}
                $models['REM']=$fit($rx,$ry,1-$theta);
            }catch(\Throwable){$models['REM']=['status'=>'HOLD_MODEL_ELIGIBILITY_OR_FIT'];}
            $models=['CEM'=>$models['CEM'],'FEM'=>$models['FEM'],'REM'=>$models['REM'],'FEM_YEAR'=>$models['FEM_YEAR']];
        }
        return ['models'=>$models,'scope'=>'EXPLORATORY_CONVENTIONAL_COVARIANCE_NO_MODEL_SELECTION'];
    }
    public static function typed(string $m,array $p):array {
        $required=match($m){'DID'=>['indicator','unit','treatment_definition','assignment_source','comparison_definition','pre_period','post_period'],'PORTFOLIO'=>['budget_authority','budget_locator','benefit_definition','benefit_unit','cost_unit','period'],'SAE'=>['indicator','unit','period','sampling_design','variance_source','covariate_source'],default=>[]};
        foreach($required as $k){self::require(is_string($p[$k]??null)&&trim($p[$k])!=='','required context: '.$k);}
        if($m==='DID'){self::require($p['pre_period']!==$p['post_period'],'period distinct');foreach($p['rows']??[] as $r){self::require(($r['period']??null)===(($r['post']??null)===1?$p['post_period']:$p['pre_period']),'panel cell');}return self::did($p);}
        if($m==='PORTFOLIO'){
            self::require(($p['budget_status']??null)==='APPROVED_DECLARED','approved budget declaration required');foreach($p['items']??[] as $i){foreach(['id','cost_locator','benefit_locator','eligibility_locator'] as $k){self::require(is_string($i[$k]??null)&&trim($i[$k])!=='','required item context');}self::require(($i['eligible']??null)===true&&($i['benefit_unit']??null)===$p['benefit_unit']&&($i['cost_unit']??null)===$p['cost_unit'],'cost benefit eligibility/unit');}return self::portfolio($p);
        }
        if($m==='SAE'){
            $ids=$p['area_ids']??null;self::require(is_array($ids)&&array_is_list($ids)&&count($ids)===count($p['direct']??[])&&($p['variance_area_ids']??null)===$ids&&($p['covariate_area_ids']??null)===$ids,'explicit aligned IDs');$seen=[];foreach($ids as $id){self::require(is_string($id)&&$id!==''&&!isset($seen[$id]),'area vector alignment');$seen[$id]=true;}
            $p['reps']=199;return M10NativeSae::calculate($p);
        }
        if($m==='OLS'||$m==='PANEL'){return self::panel($p,$m==='PANEL');}
        throw new RuntimeException('method not available');
    }
}
