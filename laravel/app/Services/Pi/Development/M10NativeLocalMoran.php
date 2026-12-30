<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

final class M10NativeLocalMoran {
    public const COVERAGE_SHA='805cf7a70d6e8267d819bce128de9c38a502b364642448932cb436befd996688';
    private static function need(bool $ok,string $why):void{if(!$ok)throw new \RuntimeException($why);}
    private static function norm(string $v):string{
        return trim(preg_replace('/[^A-Z0-9]+/',' ',strtoupper($v)));
    }
    private static function read(string $path):array{
        self::need(is_file($path)&&filesize($path)>0,'SOURCE_MISSING: '.basename($path));
        $s=file_get_contents($path);self::need(is_string($s),'SOURCE_READ_HOLD');
        return json_decode(preg_replace('/^\xEF\xBB\xBF/','',$s),true,512,JSON_THROW_ON_ERROR);
    }
    private static function domains(array $x,array &$out):void{
        if(isset($x['domain_id'],$x['domain_name'],$x['domain_url'])){
            $id=(string)$x['domain_id'];$sig=self::norm((string)$x['domain_name']).'|'.trim((string)$x['domain_url']);
            $out[$id][$sig]=true;return;
        }
        foreach($x as $v)if(is_array($v))self::domains($v,$out);
    }
    public static function bind(array $geo,array $original,array $cw,array $catalog,array $coverage):array{
        self::need(($geo['type']??null)==='FeatureCollection'&&isset($geo['features'])&&isset($original['rows'],$original['boundary_year'])&&is_int($original['boundary_year'])&&$original['boundary_year']>=1900&&$original['boundary_year']<=2026,'GEOMETRY_CONTRACT_HOLD');
        self::need(($coverage['schema']??null)==='PI_M10_FORECAST_ACTUAL_COVERAGE_V1'&&($coverage['pass']??false)===true&&($coverage['new_matched']??0)===27&&($coverage['forecast_admission']??true)===false,'COVERAGE_CONTRACT_HOLD');
        $values=[];$labels=[];
        foreach($coverage['rows'] as $r)if(($r['source_id']??null)==='jabar_gov'){
            $id=$r['key'][2];self::need($r['key']===['0000',621,$id,'0','0']&&$r['year']===2026&&is_numeric($r['actual_percent'])&&!isset($values[$id]),'ACTUAL_ID_HOLD');
            $values[$id]=(float)$r['actual_percent'];$labels[$id]=$r['source_label'];
        }
        $expected=array_merge(range(3201,3218),range(3271,3279));$ids=array_keys($values);sort($ids);self::need($ids===$expected,'JABAR_FRAME_HOLD');
        $orig=[];$map=[];$features=[];$dom=[];
        foreach($original['rows'] as $r){$s=(string)$r['shapeID'];self::need($s!==''&&!isset($orig[$s]),'ORIGINAL_ID_HOLD');$orig[$s]=$r;}
        foreach($cw as $r){$s=(string)$r['shapeID'];self::need(isset($orig[$s])&&!isset($map[$s]),'CROSSWALK_ID_HOLD');$map[$s]=$r;}
        self::need(count($map)===count($orig),'CROSSWALK_COVERAGE_HOLD');
        foreach($geo['features'] as $f){$s=(string)($f['properties']['shapeID']??'');self::need(isset($orig[$s])&&!isset($features[$s]),'SHAPE_ID_HOLD');$features[$s]=$f;}
        self::need(count($features)===count($orig),'GEOMETRY_COVERAGE_HOLD');
        self::domains($catalog,$dom);
        $selected=[];$rows=[];$bound=[];$vintage=(string)$original['boundary_year'];
        foreach($map as $s=>$r){
            $a=$r['candidate']??[];$id=(string)($a['domain_id']??'');if(!isset($values[$id]))continue;
            $sig=self::norm((string)($a['domain_name']??'')).'|'.trim((string)($a['domain_url']??''));
            $source=self::norm($labels[$id]);$name=self::norm((string)($a['domain_name']??''));
            $city=str_starts_with($source,'KOTA ');$district=str_starts_with($source,'KABUPATEN ');
            self::need(($city&&str_starts_with($id,'327'))||($district&&str_starts_with($id,'32')&&!str_starts_with($id,'327')),'SOURCE_TYPE_HOLD: '.$id);
            $base=preg_replace('/^(KOTA|KABUPATEN) /','',$source);
            $shape=$features[$s];$shapeName=self::norm((string)($shape['properties']['shapeName']??''));
            $origName=self::norm((string)($orig[$s]['shapeName']??''));
            $cwName=self::norm((string)($r['shapeName']??''));
            self::need($shapeName===$cwName&&$shapeName===$origName,'SHAPE_NAME_HOLD: '.$id);
            $shapeTyped=$city?($shapeName===$source):in_array($shapeName,[$base,$source,'KAB '.$base],true);
            self::need($shapeTyped,'SHAPE_ADMIN_TYPE_HOLD: '.$id);
            $originalCandidate=false;
            foreach(($orig[$s]['candidates']??[]) as $oc){
                $os=self::norm((string)($oc['domain_name']??'')).'|'.trim((string)($oc['domain_url']??''));
                if((string)($oc['domain_id']??'')===$id&&$os===$sig)$originalCandidate=true;
            }
            // BPS catalogue omits "Kota"/"Kabupaten". Allow the exact short name only
            // with original candidate corroboration, typed geometry name and exact BPS host.
            $officialUrl='https://'.strtolower(str_replace(' ','',$base)).($city?'kota':'kab').'.bps.go.id';
            $shortAlias=($name===$base||(!$city&&$name==='KAB '.$base))&&trim((string)($a['domain_url']??''))===$officialUrl;
            self::need(in_array($r['status']??null,['HOLD_REVIEW','TYPE_MATCH_CANDIDATE'],true)&&!isset($bound[$id])&&count($dom[$id]??[])===1&&isset($dom[$id][$sig])&&$originalCandidate&&($name===$source||$shortAlias),'CANDIDATE_ID_HOLD: '.$id);
            $selected[]=$shape;$rows[]=['shape_id'=>$s,'code'=>$id,'vintage'=>$vintage,'status'=>'REVIEWED','reference_locator'=>'Crosswalk_R2.json exact candidate and catalogue; exploratory only'];$bound[$id]=true;
        }
        self::need(count($bound)===27,'ACTUAL_SHAPE_BINDING_HOLD');
        return [['type'=>'FeatureCollection','features'=>$selected],['vintage'=>$vintage,'scope'=>'JABAR_27_CANDIDATE_2026','authority'=>'EXPLORATORY_CATALOGUE_MATCH_NOT_BOUNDARY_CERTIFICATION','crs'=>'EPSG:4326','reference_locator'=>'Crosswalk.json and Crosswalk_R2.json','rows'=>$rows],$values];
    }
    public static function bh(array $p):array{
        $n=count($p);self::need($n>0,'EMPTY_FAMILY');foreach($p as $v)self::need(is_numeric($v)&&is_finite((float)$v)&&$v>=0&&$v<=1,'P_VALUE_HOLD');
        asort($p,SORT_NUMERIC);$keys=array_keys($p);$q=[];$min=1.;
        for($i=$n-1;$i>=0;$i--){$k=$keys[$i];$min=min($min,$p[$k]*$n/($i+1));$q[$k]=$min;}
        return $q;
    }
    public static function evaluate(array $weights,array $values,int $reps=999):array{
        $n=count($values);self::need($n>=3&&$n<=100&&count($weights)===$n&&$reps===999,'DOMAIN_HOLD');
        $ids=array_keys($values);sort($ids,SORT_STRING);$x=[];
        foreach($ids as $id){$v=$values[$id];self::need((is_float($v)||is_int($v))&&is_finite((float)$v),'VALUE_HOLD');$x[$id]=(float)$v;}
        $mu=array_sum($x)/$n;$z=array_map(fn($v)=>$v-$mu,$x);$m2=array_sum(array_map(fn($v)=>$v*$v,$z))/$n;
        self::need($m2>0&&is_finite($m2),'VARIANCE_HOLD');
        foreach($ids as $id){
            $a=$weights[$id]??null;self::need(is_array($a)&&count($a)>0,'ISLAND_HOLD');
            $a=array_map('strval',$a);self::need(count(array_unique($a))===count($a)&&!in_array((string)$id,$a,true),'ADJACENCY_HOLD');
            foreach($a as $j)self::need(isset($values[$j],$weights[$j])&&in_array((string)$id,array_map('strval',$weights[$j]),true),'ASYMMETRY_HOLD');
            $weights[$id]=$a;
        }
        $seen=[];$todo=[$ids[0]];while($todo){$k=array_pop($todo);if(isset($seen[$k]))continue;$seen[$k]=true;foreach($weights[$k] as $j)if(!isset($seen[$j]))$todo[]=$j;}
        self::need(count($seen)===$n,'DISCONNECTED_HOLD');
        $rows=[];$p=[];$state=20261227;
        foreach($ids as $id){
            $a=$weights[$id];$d=count($a);$lag=array_sum(array_map(fn($j)=>$z[$j],$a))/$d;
            $obs=$z[$id]*$lag/$m2;$exp=-$z[$id]**2/(($n-1)*$m2);$pool=array_values(array_diff($ids,[$id]));$hit=0;
            for($b=0;$b<$reps;$b++){
                $draw=$pool;$sum=0.;
                for($i=0;$i<$d;$i++){$state=($state*48271)%2147483647;$j=$i+$state%($n-1-$i);[$draw[$i],$draw[$j]]=[$draw[$j],$draw[$i]];$sum+=$z[$draw[$i]];}
                $sim=$z[$id]*($sum/$d)/$m2;
                if(abs($sim-$exp)+1e-12>=abs($obs-$exp))$hit++;
            }
            $p[$id]=($hit+1)/($reps+1);
            $quadrant=$z[$id]==0||$lag==0?'ZERO':($z[$id]>0?($lag>0?'HH':'HL'):($lag>0?'LH':'LL'));
            $rows[$id]=['code'=>(string)$id,'value'=>$x[$id],'degree'=>$d,'local_I'=>$obs,'conditional_expected'=>$exp,'lag_centered'=>$lag,'quadrant'=>$quadrant,'p_two_sided'=>$p[$id]];
        }
        $q=self::bh($p);foreach($rows as $id=>&$r){$r['q_bh']=$q[$id];$r['bh_reject_005']=$q[$id]<=.05;}unset($r);
        return ['nodes'=>$n,'global_I_from_local_mean'=>array_sum(array_column($rows,'local_I'))/$n,'permutations'=>$reps,'method'=>'CONDITIONAL_RANDOMIZATION_TWO_SIDED_AROUND_EXPECTATION','fdr'=>'BENJAMINI_HOCHBERG_EXPLORATORY','fdr_dependence_certified'=>false,'rows'=>array_values($rows),'significant_count'=>count(array_filter($rows,fn($r)=>$r['bh_reject_005']))];
    }
    /** GDAL owns all coordinate buffers; PHP only receives bounded scalar JSON. */
    private static function ogr(string $path,array $args):array{
        $bin=getenv('PI_OGRINFO')?:($_ENV['PI_OGRINFO']??$_SERVER['PI_OGRINFO']??'ogrinfo');
        $p=new \Symfony\Component\Process\Process(array_merge([$bin,'-ro','-json'],$args,[$path]));
        $p->setTimeout(180);$p->mustRun();
        $raw=$p->getOutput();self::need(strlen($raw)<8000000,'OGR_RESPONSE_LIMIT');
        $j=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        self::need(($j['driverShortName']??null)==='GeoJSON'&&count($j['layers']??[])===1,'OGR_LAYER_HOLD');
        return $j['layers'][0];
    }
    private static function sql(string $path,string $sql):array{
        $l=self::ogr($path,['-features','-geom','NO','-dialect','SQLite','-sql',$sql]);
        self::need(is_array($l['features']??null)&&($l['featureCount']??null)===count($l['features']),'OGR_ROW_COUNT_HOLD');
        $out=[];foreach($l['features'] as $f){self::need(is_array($f['properties']??null)&&($f['geometry']??null)===null,'OGR_SCALAR_CONTRACT_HOLD');$out[]=$f['properties'];}
        return $out;
    }
    public static function metadata(string $path):array{
        $l=self::ogr($path,['-so','-al']);$name=$l['name']??null;
        self::need(is_string($name)&&$name!==''&&strlen($name)<=255&&!preg_match('/[\x00-\x1f]/',$name),'LAYER_NAME_HOLD');
        $gf=$l['geometryFields']??[];$crs=$gf[0]['coordinateSystem']['projjson']['id']??[];
        self::need(count($gf)===1&&($crs['authority']??null)==='EPSG'&&($crs['code']??null)===4326,'CRS_HOLD');
        $table='"'.str_replace('"','""',$name).'"';
        $rs=self::sql($path,'SELECT CAST("shapeID" AS TEXT) AS shape_id, "shapeName" AS shape_name FROM '.$table);
        self::need(count($rs)>=3&&count($rs)===($l['featureCount']??null),'METADATA_COVERAGE_HOLD');
        $geo=['type'=>'FeatureCollection','features'=>[]];
        foreach($rs as $r){self::need(is_string($r['shape_id']??null)&&is_string($r['shape_name']??null),'SHAPE_METADATA_HOLD');$geo['features'][]=['type'=>'Feature','properties'=>['shapeID'=>$r['shape_id'],'shapeName'=>$r['shape_name']]];}
        return [$geo,$table];
    }
    public static function fileTopology(string $path,string $table,array $bridge,array $values):array{
        // Quoted table identifier is produced solely by metadata().
        self::need(preg_match('/^"(?:[^"\x00-\x1f]|"")+"$/D',$table)===1,'LAYER_IDENTIFIER_HOLD');
        $map=[];$ids=[];$literals=[];
        foreach($bridge['rows'] as $r){
            $sid=(string)$r['shape_id'];$id=(string)$r['code'];
            self::need($sid!==''&&strlen($sid)<=255&&!preg_match('/[\x00-\x1f]/',$sid)&&!isset($map[$sid])&&!in_array($id,$ids,true),'BOUND_ID_HOLD');
            $map[$sid]=$id;$ids[]=$id;$literals[]="'".str_replace("'","''",$sid)."'";
        }
        $n=count($ids);self::need($n>=3&&$n<=100&&count($values)===$n,'TOPOLOGY_DOMAIN_HOLD');
        $cte='WITH selected AS MATERIALIZED (SELECT CAST("shapeID" AS TEXT) AS sid, geometry FROM '.$table.' WHERE CAST("shapeID" AS TEXT) IN ('.implode(',',$literals).')) ';
        $valid=self::sql($path,$cte.'SELECT sid, ST_IsValid(geometry) AS valid, ST_Area(geometry) AS area, GeometryType(geometry) AS geom_type, MbrMinX(geometry) AS minx, MbrMaxX(geometry) AS maxx, MbrMinY(geometry) AS miny, MbrMaxY(geometry) AS maxy FROM selected');
        $seen=[];
        foreach($valid as $r){
            $sid=$r['sid']??null;self::need(is_string($sid)&&isset($map[$sid])&&!isset($seen[$sid])&&($r['valid']??null)===1&&in_array($r['geom_type']??null,['POLYGON','MULTIPOLYGON'],true)&&is_numeric($r['area']??null)&&is_finite((float)$r['area'])&&$r['area']>0,'INVALID_GEOMETRY_HOLD: '.($map[$sid]??'unknown'));
            foreach(['minx'=>180,'maxx'=>180,'miny'=>90,'maxy'=>90] as $k=>$limit)self::need(is_numeric($r[$k]??null)&&is_finite((float)$r[$k])&&abs((float)$r[$k])<=$limit,'GEOMETRY_BOUNDS_HOLD');$seen[$sid]=true;
        }
        self::need(count($seen)===$n,'VALID_GEOMETRY_COVERAGE_HOLD');
        $pairs=self::sql($path,$cte.'SELECT a.sid AS a_id,b.sid AS b_id, ST_Intersects(a.geometry,b.geometry) AS hit, ST_Touches(a.geometry,b.geometry) AS touch, CASE WHEN ST_Intersects(a.geometry,b.geometry)=1 THEN ST_Area(ST_Intersection(a.geometry,b.geometry)) ELSE 0.0 END AS overlap FROM selected a JOIN selected b ON a.sid<b.sid');
        $adj=array_fill_keys($ids,[]);$seen=[];$edges=0;$overlaps=[];
        foreach($pairs as $r){
            $a=$r['a_id']??null;$b=$r['b_id']??null;self::need(is_string($a)&&is_string($b)&&isset($map[$a],$map[$b])&&strcmp($a,$b)<0,'PAIR_ID_HOLD');
            $k=json_encode([$a,$b],JSON_THROW_ON_ERROR);self::need(!isset($seen[$k])&&in_array($r['hit']??null,[0,1],true)&&in_array($r['touch']??null,[0,1],true)&&is_numeric($r['overlap']??null)&&is_finite((float)$r['overlap']),'PAIR_CONTRACT_HOLD');
            if((float)$r['overlap']!==0.0)$overlaps[]=['a'=>$map[$a],'b'=>$map[$b],'overlap_square_degrees'=>(float)$r['overlap']];$seen[$k]=true;
            if($r['touch']===1){self::need($r['hit']===1,'PAIR_TOUCH_HOLD');$adj[$map[$a]][]=$map[$b];$adj[$map[$b]][]=$map[$a];$edges++;}
        }
        $pairCount=count($seen);self::need($pairCount===$n*($n-1)/2,'PAIR_COVERAGE_HOLD');self::need(!$overlaps,'POSITIVE_POLYGON_OVERLAP_HOLD: '.json_encode($overlaps,JSON_THROW_ON_ERROR));
        $index=array_flip($ids);$islands=[];foreach($adj as $id=>&$neighbors){usort($neighbors,fn($a,$b)=>$index[$a]<=>$index[$b]);if(!$neighbors)$islands[]=(string)$id;}unset($neighbors);
        $seen=[];$components=[];
        foreach($ids as $id){if(isset($seen[$id]))continue;$q=[$id];$seen[$id]=true;$count=0;while($q){$j=array_pop($q);$count++;foreach($adj[$j] as $k)if(!isset($seen[$k])){$seen[$k]=true;$q[]=$k;}}$components[]=$count;}rsort($components);
        self::need(count($components)===1&&!$islands,'DISCONNECTED_WEIGHTS_HOLD: '.json_encode(['components'=>$components,'islands'=>$islands],JSON_THROW_ON_ERROR));
        $x=[];foreach($ids as $id){self::need(isset($values[$id])&&is_numeric($values[$id])&&is_finite((float)$values[$id]),'NUMERIC_DOMAIN_HOLD');$x[]=(float)$values[$id];}
        $mu=array_sum($x)/$n;$z=array_map(fn($v)=>$v-$mu,$x);$den=array_sum(array_map(fn($v)=>$v*$v,$z));self::need($den>0&&is_finite($den),'ZERO_VARIANCE_HOLD');
        $mi=static function(array $v)use($ids,$adj,$index,$den){$s=0.;foreach($ids as $i=>$id){$lag=0.;foreach($adj[$id] as $j)$lag+=$v[$index[$j]];$s+=$v[$i]*$lag/count($adj[$id]);}return $s/$den;};
        $obs=$mi($z);$exp=-1/($n-1);$state=20261225;$hit=0;
        for($b=0;$b<999;$b++){$p=$z;for($i=$n-1;$i>0;$i--){$state=($state*48271)%2147483647;$j=$state%($i+1);[$p[$i],$p[$j]]=[$p[$j],$p[$i]];}if(abs($mi($p)-$exp)>=abs($obs-$exp))$hit++;}
        return ['nodes'=>$n,'edges'=>$edges,'components'=>$components,'islands'=>$islands,'weights'=>(object)$adj,'method'=>'QUEEN_TOUCHES_EXACT_GEOMETRY','adapter'=>'GDAL_FILE_BACKED_SCALAR_SQL','pairs_checked'=>$pairCount,'actual_inference'=>'HOLD','identity_admission'=>0,'numeric_admission'=>0,'moran_status'=>'PERMUTATION_EXPLORATORY_REVIEW_REQUIRED','moran'=>['observed'=>$obs,'expected'=>$exp,'permutations'=>999,'p_two_sided'=>($hit+1)/1000]];
    }
    public static function run(string $coverage,string $dir):array{
        self::need(is_file($coverage)&&hash_file('sha256',$coverage)===self::COVERAGE_SHA,'COVERAGE_HASH_HOLD');
        $files=['Indonesia_ADM2.geojson','Crosswalk.json','Crosswalk_R2.json','BPS_domains.json'];$hash=[];
        foreach($files as $f){$path=$dir.DIRECTORY_SEPARATOR.$f;self::need(is_file($path),'SOURCE_MISSING: '.$f);$hash[$f]=hash_file('sha256',$path);}
        $original=self::read($dir.'/Crosswalk.json');self::need(strtolower((string)($original['geometry_sha256']??''))===$hash['Indonesia_ADM2.geojson'],'GEOMETRY_HASH_HOLD');
        $geometry=$dir.'/Indonesia_ADM2.geojson';
        [$meta,$table]=self::metadata($geometry);
        [$geo,$bridge,$value]=self::bind($meta,$original,self::read($dir.'/Crosswalk_R2.json'),self::read($dir.'/BPS_domains.json'),self::read($coverage));
        $top=self::fileTopology($geometry,$table,$bridge,$value);
        self::need(($top['moran_status']??null)==='PERMUTATION_EXPLORATORY_REVIEW_REQUIRED','TOPOLOGY_OR_GLOBAL_HOLD');
        $local=self::evaluate((array)$top['weights'],$value);
        self::need(abs($local['global_I_from_local_mean']-$top['moran']['observed'])<1e-10,'GLOBAL_LOCAL_PARITY_HOLD');
        foreach($hash as $f=>$sha)self::need(hash_file('sha256',$dir.'/'.$f)===$sha,'SOURCE_CHANGED_HOLD');
        self::need(hash_file('sha256',$coverage)===self::COVERAGE_SHA,'COVERAGE_CHANGED_HOLD');
        return ['pass'=>true,'schema'=>'PI_M10_NATIVE_LOCAL_MORAN_ACTUAL_V1','status'=>'JABAR_EXPLORATORY_SPATIAL_PASS','coverage_sha256'=>self::COVERAGE_SHA,'source_hashes'=>$hash,'boundary_vintage'=>$bridge['vintage'],'candidate_identity_count'=>27,'boundary_certified'=>false,'identity_admission'=>0,'numeric_admission'=>0,'production_admission'=>false,'actual_inference'=>'HOLD','m09'=>'CLOSED','formal_m10'=>'PARTIAL','topology'=>$top,'local'=>$local];
    }
}
