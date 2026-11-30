<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Bounded fallback for explicit, spatially separated, single-line role headers.
 * Does not infer merged year headers or certify figures. */
final class PlanningColumnRecovery
{
    public function recover(array $row,array $primary):array
    {
        $attempt=['method'=>'EXPLICIT_ROLE_HEADER','state'=>'HOLD','reason'=>'NO_UNIQUE_HEADER'];
        if(($primary['header_status']??null)!=='HEADER_HOLD'){
            $attempt['state']='SKIPPED';$attempt['reason']='PRIMARY_HEADER_AVAILABLE';
            return ['mapping'=>$primary,'attempt'=>$attempt];
        }
        $profiles=[];
        foreach($row['header_signals'] as $h){
            if($h['line']>=$row['line']||$h['truncated'])continue;
            $text=$h['text'];
            if(strtoupper(hash('sha256',$text))!==$h['sha256'])throw new RuntimeException('PI_COLUMN_RECOVERY_SOURCE_HOLD');
            // Require explicit indicator label and at least two distinct numeric roles.
            if(!preg_match('/\bIndikator\b/iu',$text))continue;
            preg_match_all('/\b(?:Target|Realisasi|Capaian|Pagu|Anggaran)\b(?:\h*\((?:Rp|%)\))?/iu',$text,$m,PREG_OFFSET_CAPTURE);
            $cols=[];
            foreach($m[0] as [$label,$offset]){
                $start=mb_strlen(substr($text,0,$offset),'UTF-8');
                $role=strtoupper(explode(' ',trim($label))[0]);
                $role=preg_replace('/\(.*/','',$role);
                $cols[]=['role'=>$role,'start'=>$start,'end'=>$start+mb_strlen($label,'UTF-8'),'year'=>null];
            }
            if(count($cols)<2||count(array_unique(array_column($cols,'role')))!==count($cols))continue;
            $ok=true;
            for($i=1;$i<count($cols);$i++){if($cols[$i]['start']-$cols[$i-1]['end']<8){$ok=false;break;}}
            if(!$ok)continue;
            $profiles[json_encode($cols,JSON_THROW_ON_ERROR)]=['line'=>$h['line'],'columns'=>$cols];
        }
        if(count($profiles)!==1)return ['mapping'=>$primary,'attempt'=>$attempt];
        $profile=array_values($profiles)[0];$columns=$profile['columns'];
        // Conservative right-edge matching; reject duplicate occupancy and partial rows.
        $byLine=[];
        foreach($primary['tokens'] as $i=>$t)$byLine[$t['line']][$i]=$t;
        $mapped=$primary['tokens'];$accepted=0;
        foreach($byLine as $tokens){
            if(count($tokens)!==count($columns))continue;
            $hits=[];$used=[];$ok=true;
            foreach($tokens as $i=>$t){
                $possible=[];
                foreach($columns as $j=>$c){if(abs($t['end']-$c['end'])<=4)$possible[]=$j;}
                if(count($possible)!==1||isset($used[$possible[0]])){$ok=false;break;}
                $j=$possible[0];$used[$j]=true;$hits[$i]=$columns[$j];
            }
            if(!$ok||count($used)!==count($columns))continue;
            foreach($hits as $i=>$c){$mapped[$i]['column']=$c;$mapped[$i]['state']='COLUMN_POSITION_CANDIDATE';$accepted++;}
        }
        $method='RIGHT_EDGE_ALIGNMENT';
        if(!$accepted){
            // Alternative: centered header labels. Require every token to occupy
            // exactly one disjoint midpoint interval and remain near its label.
            // Never use mere token order, even if the counts agree.
            $method='CENTERED_HEADER_ALIGNMENT';
            foreach($byLine as $tokens){
                if(count($tokens)!==count($columns))continue;
                $hits=[];$used=[];$ok=true;
                foreach($tokens as $i=>$t){
                    $possible=[];
                    foreach($columns as $j=>$c){
                        $center=($c['start']+$c['end'])/2;
                        $left=$j===0?$c['start']-6:($columns[$j-1]['end']+$c['start'])/2;
                        $right=$j===count($columns)-1?$c['end']+6:($c['end']+$columns[$j+1]['start'])/2;
                        if($t['start']>=$left&&$t['end']<=$right
                            &&abs(($t['start']+$t['end'])/2-$center)<=3)$possible[]=$j;
                    }
                    if(count($possible)!==1||isset($used[$possible[0]])){$ok=false;break;}
                    $j=$possible[0];$used[$j]=true;$hits[$i]=$columns[$j];
                }
                if(!$ok||count($used)!==count($columns))continue;
                foreach($hits as $i=>$c){$mapped[$i]['column']=$c;$mapped[$i]['state']='COLUMN_POSITION_CANDIDATE';$accepted++;}
            }
        }
        if(!$accepted){$attempt['reason']='NO_COMPLETE_ALIGNED_ROW';$attempt['methods_tried']=['RIGHT_EDGE_ALIGNMENT','CENTERED_HEADER_ALIGNMENT'];return ['mapping'=>$primary,'attempt'=>$attempt];}
        $primary['tokens']=$mapped;$primary['columns']=$columns;$primary['role_header_line']=$profile['line'];
        $primary['header_status']='EXPLICIT_ROLE_HEADER_CANDIDATE';
        $counts=[];foreach($mapped as $t){$k=$t['state'];$counts[$k]=($counts[$k]??0)+1;}
        // Preserve tokens skipped by primary mapping because their lines were truncated.
        if(isset($primary['token_counts']['TRUNCATED_LINE_HOLD']))$counts['TRUNCATED_LINE_HOLD']=$primary['token_counts']['TRUNCATED_LINE_HOLD'];
        $primary['token_counts']=$counts;
        $attempt=['method'=>'EXPLICIT_ROLE_HEADER','state'=>'RECOVERED_CANDIDATE','reason'=>'UNIQUE_HEADER_AND_COMPLETE_ALIGNED_ROW','alignment_method'=>$method,'methods_tried'=>$method==='RIGHT_EDGE_ALIGNMENT'?[$method]:['RIGHT_EDGE_ALIGNMENT',$method],'mapped_tokens'=>$accepted,'header_line'=>$profile['line']];
        return ['mapping'=>$primary,'attempt'=>$attempt];
    }
}
