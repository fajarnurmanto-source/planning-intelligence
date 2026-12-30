<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Exact native GEOS topology via GDAL's SQLite spatial SQL, no Python subprocess. */
final class M10NativeSpatial
{
    private static function need(bool $ok,string $reason):void {if(!$ok){throw new RuntimeException($reason);}}
    private static function text(array $p,array $keys):void {foreach($keys as $k){self::need(is_string($p[$k]??null)&&trim($p[$k])!=='','required context: '.$k);}}
    private static function number(mixed $v):bool{return (is_int($v)||is_float($v))&&is_finite((float)$v);}
    private static function query(string $path,string $sql):array {
        $bin=getenv('PI_OGRINFO')?:($_ENV['PI_OGRINFO']??$_SERVER['PI_OGRINFO']??'ogrinfo');
        $p=new Process([$bin,'-ro','-json','-features','-geom','NO','-dialect','SQLite','-sql',$sql,$path]);
        $p->setTimeout(22);$p->mustRun();
        $raw=$p->getOutput();self::need(strlen($raw)<8000000,'topology output limit');
        $j=json_decode($raw,true,64,JSON_THROW_ON_ERROR);$layer=$j['layers'][0]??null;self::need(is_array($layer)&&is_array($layer['features']??null)&&($layer['featureCount']??null)===count($layer['features']),'invalid topology response');
        return array_column($layer['features'],'properties');
    }
    public static function calculate(array $geo,array $bridge,?array $values):array {
        self::text($bridge,['vintage','scope','authority','crs','reference_locator']);self::need($bridge['crs']==='EPSG:4326','explicit WGS84 geometry required');
        $fs=$geo['features']??null;$rows=$bridge['rows']??null;self::need(is_array($rows)&&array_is_list($rows)&&is_array($fs)&&array_is_list($fs)&&count($fs)>=3&&count($fs)<=100&&count($rows)===count($fs),'complete shape mapping');
        $map=[];foreach($rows as $r){$sid=$r['shape_id']??null;self::need((is_string($sid)||is_int($sid))&&!isset($map[(string)$sid]),'duplicate shape mapping');$map[(string)$sid]=$r;}
        $ids=[];$features=[];$seen=[];$coords=0;
        foreach($fs as $f){
            $sid=$f['properties']['shapeID']??null;self::need((is_string($sid)||is_int($sid))&&!isset($seen[(string)$sid])&&isset($map[(string)$sid]),'duplicate/unbound shape');$seen[(string)$sid]=true;$r=$map[(string)$sid];self::text($r,['reference_locator']);self::need(($r['vintage']??null)===$bridge['vintage'],'vintage mismatch');
            if(($r['status']??null)==='EXCLUSION_REVIEWED'){continue;}
            self::need(($r['status']??null)==='REVIEWED'&&is_string($r['code']??null)&&$r['code']!==''&&!in_array($r['code'],$ids,true),'unreviewed shape');
            $g=$f['geometry']??null;$type=$g['type']??null;self::need(in_array($type,['Polygon','MultiPolygon'],true)&&is_array($g['coordinates']??null),'invalid WGS84 geometry');
            $polys=$type==='Polygon'?[$g['coordinates']]:$g['coordinates'];self::need(count($polys)>0,'invalid polygon');
            foreach($polys as &$rings){self::need(is_array($rings)&&count($rings)>0,'invalid polygon');foreach($rings as &$ring){self::need(is_array($ring)&&count($ring)>=4,'invalid ring');foreach($ring as &$xy){self::need(is_array($xy)&&count($xy)>=2&&self::number($xy[0])&&self::number($xy[1])&&abs($xy[0])<=180&&abs($xy[1])<=90&&++$coords<=100000,'invalid WGS84 geometry');$xy=[(float)$xy[0],(float)$xy[1]];}unset($xy);if($ring[0]!==end($ring)){$ring[]=$ring[0];}}unset($ring);}unset($rings);
            $features[]=['type'=>'Feature','properties'=>['pi_id'=>count($ids)],'geometry'=>['type'=>$type,'coordinates'=>$type==='Polygon'?$polys[0]:$polys]];$ids[]=$r['code'];
        }
        $n=count($ids);self::need($n>=3,'unique administrative domain');$dir=sys_get_temp_dir().'/pi-spatial-'.bin2hex(random_bytes(12));self::need(mkdir($dir,0700),'temporary topology directory');$path=$dir.'/pi_geometry.geojson';
        $adj=array_fill(0,$n,[]);
        try{
            $bytes=json_encode(['type'=>'FeatureCollection','features'=>$features],JSON_THROW_ON_ERROR);self::need(file_put_contents($path,$bytes)===strlen($bytes),'topology input write');
            $valid=self::query($path,'SELECT pi_id, ST_IsValid(geometry) AS valid, ST_Area(geometry) AS area FROM pi_geometry');$seenValid=[];
            foreach($valid as $r){$i=$r['pi_id']??null;self::need(is_int($i)&&$i>=0&&$i<$n&&!isset($seenValid[$i])&&($r['valid']??null)===1&&self::number($r['area']??null)&&$r['area']>0,'invalid WGS84 geometry');$seenValid[$i]=1;}
            self::need(count($seenValid)===$n,'geometry coverage');
            // Return every unordered pair, including disjoint ones, so SQL NULL cannot hide a failure.
            $pairs=self::query($path,'SELECT a.pi_id AS a_id,b.pi_id AS b_id, ST_Intersects(a.geometry,b.geometry) AS hit, ST_Touches(a.geometry,b.geometry) AS touch, CASE WHEN ST_Intersects(a.geometry,b.geometry)=1 THEN ST_Area(ST_Intersection(a.geometry,b.geometry)) ELSE 0.0 END AS overlap FROM pi_geometry a JOIN pi_geometry b ON a.pi_id<b.pi_id');
            $seenPairs=[];foreach($pairs as $p){$a=$p['a_id']??null;$b=$p['b_id']??null;self::need(is_int($a)&&is_int($b)&&0<=$a&&$a<$b&&$b<$n&&!isset($seenPairs["$a:$b"])&&in_array($p['hit']??null,[0,1],true)&&in_array($p['touch']??null,[0,1],true)&&self::number($p['overlap']??null),'invalid topology pair');$seenPairs["$a:$b"]=1;self::need($p['overlap']==0,'positive polygon overlap');if($p['touch']===1){self::need($p['hit']===1,'inconsistent topology');$adj[$a][]=$b;$adj[$b][]=$a;}}
            self::need(count($seenPairs)===$n*($n-1)/2,'topology pair coverage');
        }finally{if(is_file($path)){unlink($path);}rmdir($dir);}
        $seen=[];$components=[];$islands=[];$weights=[];$edges=0;
        foreach($adj as $i=>&$neighbors){sort($neighbors,SORT_NUMERIC);$weights[$ids[$i]]=array_map(fn($j)=>$ids[$j],$neighbors);$edges+=count($neighbors);if(!$neighbors){$islands[]=$ids[$i];}}unset($neighbors);
        for($i=0;$i<$n;$i++){if(isset($seen[$i])){continue;}$q=[$i];$seen[$i]=true;$count=0;while($q){$j=array_pop($q);$count++;foreach($adj[$j] as $k){if(!isset($seen[$k])){$seen[$k]=true;$q[]=$k;}}}$components[]=$count;}rsort($components);
        $out=['nodes'=>$n,'edges'=>intdiv($edges,2),'components'=>$components,'islands'=>$islands,'weights'=>(object)$weights,'method'=>'QUEEN_TOUCHES_EXACT_GEOMETRY','actual_inference'=>'HOLD','identity_admission'=>0,'numeric_admission'=>0];
        if($values===null){return $out+['moran_status'=>'HOLD_NUMERIC_SOURCE_MISSING'];}
        self::text($values,['indicator','unit','period','vintage','scope']);$v=$values['values']??null;self::need(($values['vintage']??null)===$bridge['vintage']&&($values['scope']??null)===$bridge['scope']&&is_array($v)&&count($v)===$n,'numeric domain mismatch');
        $x=[];foreach($ids as $id){self::need(self::number($v[$id]??null),'numeric domain mismatch');$x[]=$v[$id];}
        if(count($components)>1){return $out+['moran_status'=>'HOLD_DISCONNECTED_WEIGHTS_POLICY'];}
        $m=array_sum($x)/$n;$z=array_map(fn($a)=>$a-$m,$x);$den=array_sum(array_map(fn($a)=>$a*$a,$z));self::need($den>0&&is_finite($den),'zero variation');
        $mi=static function(array $v)use($adj,$den){$s=0.;foreach($adj as $i=>$a){$lag=0.;foreach($a as $j){$lag+=$v[$j];}$s+=$v[$i]*$lag/count($a);}return $s/$den;};
        $obs=$mi($z);$exp=-1/($n-1);$state=20261225;$hit=0;
        for($b=0;$b<999;$b++){$p=$z;for($i=$n-1;$i>0;$i--){$state=($state*48271)%2147483647;$j=$state%($i+1);[$p[$i],$p[$j]]=[$p[$j],$p[$i]];}if(abs($mi($p)-$exp)>=abs($obs-$exp)){$hit++;}}
        return $out+['moran_status'=>'PERMUTATION_EXPLORATORY_REVIEW_REQUIRED','moran'=>['observed'=>$obs,'expected'=>$exp,'permutations'=>999,'p_two_sided'=>($hit+1)/1000]];
    }
}
