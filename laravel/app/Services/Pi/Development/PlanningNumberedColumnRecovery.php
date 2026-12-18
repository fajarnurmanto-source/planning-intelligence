<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Numbered SIPD header candidate, verified against the same-page raw layout.
 * No numeric admission; no assumption that other 17-column tables share this schema. */
final class PlanningNumberedColumnRecovery
{
    public function recover(array $pageLines,array $row,array $primary):array
    {
        $attempt=['method'=>'NUMBERED_SIPD_HEADER','state'=>'HOLD','reason'=>'PROFILE_NOT_FOUND'];
        if(($primary['header_status']??null)!=='HEADER_HOLD'){
            $attempt['state']='SKIPPED';$attempt['reason']='PRIMARY_HEADER_AVAILABLE';
            return ['mapping'=>$primary,'attempt'=>$attempt];
        }
        $return=static fn($a)=>['mapping'=>$primary,'attempt'=>$a];
        $limit=min(100,$row['line']-1);
        $profiles=[];
        for($i=1;$i<=$limit;$i++){
            $s=$pageLines[$i]??null;
            if(!is_string($s)||!preg_match('/^\h*1(?:\h+\d+){16}\h*$/D',$s))continue;
            preg_match_all('/\d+/',$s,$m,PREG_OFFSET_CAPTURE);
            if(array_map('intval',array_column($m[0],0))!==range(1,17))continue;
            $centers=[];
            foreach($m[0] as [$v,$off])$centers[]=mb_strlen(substr($s,0,$off),'UTF-8')+mb_strlen($v,'UTF-8')/2;
            $ok=true;
            for($j=1;$j<17;$j++)if($centers[$j]-$centers[$j-1]<5)$ok=false;
            if(!$ok)continue;
            $head=implode("\n",array_map(fn($n)=>$pageLines[$n]??'',range(max(1,$i-18),$i-1)));
            $flat=preg_replace('/\s+/u',' ',mb_strtoupper($head,'UTF-8'));
            // Labels must be supported individually at the expected horizontal slots.
            // Do not treat a mere numbered row as a profile.
            if(!str_contains($flat,'INDIKATOR PROGRAM')||!str_contains($flat,'RENSTRA')
                ||!str_contains($flat,'REALISASI')||!str_contains($flat,'PRAKIRAAN')
                ||!str_contains($flat,'PAGU INDIKATIF')||!str_contains($flat,'SUMBER DANA')
                ||!str_contains($flat,'PENANGGUNG JAWAB'))continue;
            $bounds=[];
            for($j=0;$j<17;$j++)$bounds[$j+1]=[
                $j===0?0:($centers[$j-1]+$centers[$j])/2,
                $j===16?$centers[$j]+($centers[$j]-$centers[$j-1])/2:($centers[$j]+$centers[$j+1])/2
            ];
            $parts=[];
            for($k=max(1,$i-18);$k<$i;$k++){
                $raw=$pageLines[$k]??'';
                preg_match_all('/\S+(?:[ ]\S+)*/u',$raw,$chunks,PREG_OFFSET_CAPTURE);
                foreach($chunks[0] as [$v,$off]){
                    $a=mb_strlen(substr($raw,0,$off),'UTF-8');$b=$a+mb_strlen($v,'UTF-8');
                    $mid=($a+$b)/2;
                    foreach($bounds as $col=>[$l,$r])if($mid>=$l&&$mid<$r){$parts[$col][]=$v;break;}
                }
            }
            $label=static fn($n)=>mb_strtoupper(implode(' ',$parts[$n]??[]),'UTF-8');
            if(!str_contains($label(4),'INDIKATOR')||!str_contains($label(5),'RENSTRA')
                ||!str_contains($label(6),'REALISASI')||!str_contains($label(7),'PRAKIRAAN')
                ||!str_contains($label(8),'TARGET')||!str_contains($label(9),'PAGU')
                ||!str_contains($label(15),'TARGET')||!str_contains($label(16),'PAGU'))continue;
            $years=[];
            foreach([6,7,8,15] as $col){
                preg_match_all('/\b20\d{2}\b/',$label($col),$ym);
                $ys=array_values(array_unique($ym[0]));
                if(count($ys)!==1){$ok=false;break;}
                $years[$col]=(int)$ys[0];
            }
            // A merged year heading may be unassignable: HOLD, never invent it.
            if(!$ok||$years[7]!==$years[6]+1||$years[8]!==$years[7]+1||$years[15]!==$years[8]+1)continue;
            $profiles[]=['line'=>$i,'bounds'=>$bounds,'years'=>$years];
        }
        if(count($profiles)!==1)return $return($attempt);
        $p=$profiles[0];$roles=[5=>['TARGET_RENSTRA',null],6=>['REALISASI',$p['years'][6]],7=>['PRAKIRAAN_CAPAIAN',$p['years'][7]],8=>['TARGET',$p['years'][8]],9=>['PAGU',$p['years'][8]],15=>['TARGET',$p['years'][15]],16=>['PAGU',$p['years'][15]]];
        $mapped=$primary['tokens'];$byLine=[];$count=0;
        foreach($mapped as $idx=>$t){
            if($t['line']<$row['line']||$t['state']!=='COLUMN_HOLD')continue;
            $raw=$pageLines[$t['line']]??null;
            if(!is_string($raw)||mb_substr($raw,$t['start'],$t['end']-$t['start'],'UTF-8')!==$t['raw'])throw new RuntimeException('PI_NUMBERED_COLUMN_SOURCE_HOLD');
            $hits=[];
            foreach($roles as $col=>[$role,$year]){
                [$l,$r]=$p['bounds'][$col];
                if($t['start']>=$l&&$t['end']<=$r)$hits[]=$col;
            }
            if(count($hits)===1)$byLine[$t['line']][$hits[0]][]=$idx;
        }
        // Map only singleton occupants; no order-only mapping or duplicate assignment.
        foreach($byLine as $group)foreach($group as $col=>$indices){
            if(count($indices)!==1)continue;
            $idx=$indices[0];[$role,$year]=$roles[$col];
            $mapped[$idx]['column']=['number'=>$col,'role'=>$role,'year'=>$year,'bounds'=>$p['bounds'][$col]];
            $mapped[$idx]['state']='COLUMN_POSITION_CANDIDATE';$count++;
        }
        if(!$count){$attempt['reason']='NO_UNAMBIGUOUS_OCCUPANCY';return $return($attempt);}
        $primary['tokens']=$mapped;$primary['header_status']='NUMBERED_SIPD_HEADER_CANDIDATE';
        $primary['columns']=array_map(fn($col)=>['number'=>$col,'role'=>$roles[$col][0],'year'=>$roles[$col][1],'bounds'=>$p['bounds'][$col]],array_keys($roles));
        $primary['role_header_line']=$p['line'];
        $counts=[];foreach($mapped as $t)$counts[$t['state']]=($counts[$t['state']]??0)+1;
        if(isset($primary['token_counts']['TRUNCATED_LINE_HOLD']))$counts['TRUNCATED_LINE_HOLD']=$primary['token_counts']['TRUNCATED_LINE_HOLD'];
        $primary['token_counts']=$counts;
        return ['mapping'=>$primary,'attempt'=>['method'=>'NUMBERED_SIPD_HEADER','state'=>'RECOVERED_CANDIDATE','reason'=>'NUMBERED_PROFILE_AND_UNIQUE_OCCUPANCY','header_line'=>$p['line'],'mapped_tokens'=>$count]];
    }
}
