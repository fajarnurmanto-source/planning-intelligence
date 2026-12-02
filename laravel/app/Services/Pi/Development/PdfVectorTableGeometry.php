<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

/** Map only uniquely contained words to actual cells; merged cells retain spans. */
final class PdfVectorTableGeometry
{
    public function reconstruct(array $page,array $grid):array
    {
        $n=count($page['words']);$hold=static fn($reason)=>['page'=>$page['page'],'state'=>'HOLD','reason'=>$reason,'mapped_words'=>0,'held_words'=>$n,'bands'=>[]];
        if($page['state']!=='GEOMETRY_CANDIDATE'||$grid['state']!=='GRID_CANDIDATE'||$n>5000)return $hold('VECTOR_NOT_QUALIFIED');
        $rect=$grid['rectangles'];$cells=[];$held=[];
        foreach($page['words'] as $w){
            $b=$w['box'];$hits=[];
            foreach($rect as $i=>$r){
                $a=$r['box'];
                if($b[0]>=$a[0]-0.25&&$b[1]>=$a[1]-0.25&&$b[2]<=$a[2]+0.25&&$b[3]<=$a[3]+0.25)$hits[]=$i;
            }
            if(count($hits)!==1){$held[]=$w['evidence_id'];continue;}
            $cells[$hits[0]][]=$w;
        }
        // Require 17 adjacent numbered header cells with a common vertical extent.
        $profiles=[];
        foreach($cells as $i=>$ws){
            if(count($ws)!==1||$ws[0]['text']!=='1')continue;
            $a=$rect[$i]['box'];$row=[];
            foreach($cells as $j=>$vs){
                $b=$rect[$j]['box'];
                if(abs($b[1]-$a[1])<0.5&&abs($b[3]-$a[3])<0.5&&count($vs)===1)$row[]=['index'=>$j,'box'=>$b,'text'=>$vs[0]['text']];
            }
            usort($row,fn($a,$b)=>$a['box'][0]<=>$b['box'][0]);
            if(array_column($row,'text')!==array_map('strval',range(1,17)))continue;
            $ok=true;
            for($j=1;$j<17;$j++)if(abs($row[$j-1]['box'][2]-$row[$j]['box'][0])>0.5)$ok=false;
            if($ok)$profiles[]=$row;
        }
        if(count($profiles)!==1)return $hold('VECTOR_HEADER_NOT_UNIQUE');
        $header=$profiles[0];$bottom=$header[0]['box'][3];
        $rows=[];$mapped=0;$positionCells=[];
        foreach($rect as $i=>$r){
            $b=$r['box'];if($b[1]<$bottom-0.5)continue;
            $starts=[];$ends=[];
            foreach($header as $j=>$h){
                if(abs($h['box'][0]-$b[0])<0.5)$starts[]=$j+1;
                if(abs($h['box'][2]-$b[2])<0.5)$ends[]=$j+1;
            }
            if(count($starts)!==1||count($ends)!==1||$starts[0]>$ends[0])continue;
            $ws=$cells[$i]??[];
            usort($ws,fn($a,$b)=>($a['box'][1]<=>$b['box'][1])?:($a['box'][0]<=>$b['box'][0]));
            $c=['column'=>$starts[0],'column_end'=>$ends[0],'text'=>implode(' ',array_column($ws,'text')),
                'word_ids'=>array_column($ws,'evidence_id'),'box'=>$b,'path_index'=>$r['path_index'],'svg_sha256'=>$r['svg_sha256'],'state'=>'POSITION_CANDIDATE'];
            // Split code recovery is restricted to the dedicated code cell.
            // Preserve raw text and every source word; never concatenate across cells.
            if($starts[0]===2&&$ends[0]===2&&count($ws)>1){
                $parts=array_column($ws,'text');
                $joined=implode('',$parts);
                if(count($parts)<=5&&count(array_filter($parts,static fn($part)=>preg_match('/\A[0-9.]+\z/D',$part)))===count($parts)
                    &&preg_match('/\A\d\.\d{2}\.\d{2}(?:\.\d\.\d{2}(?:\.\d{4})?)?\z/D',$joined)){
                    // Each fragment boundary must touch a dot; do not join unrelated digits.
                    $safe=true;
                    for($k=1;$k<count($parts);$k++)if(!str_ends_with($parts[$k-1],'.')&&!str_starts_with($parts[$k],'.'))$safe=false;
                    if($safe){$c['raw_text']=$c['text'];$c['text']=$joined;$c['code_recovery']='SAME_CELL_DOT_BOUNDARY';}
                }
            }
            $positionCells[]=$c;
            if($starts[0]===2&&$ends[0]===2&&preg_match('/\A\d\.\d{2}\.\d{2}(?:\.\d\.\d{2}(?:\.\d{4})?)?\z/D',$c['text']))$rows[]=$c;
        }
        // Associate exact common vertical cell intervals; never borrow a value from another row.
        $bands=[];$used=[];
        foreach($rows as $code){
            $cs=[];
            foreach($positionCells as $c){
                if(abs($c['box'][1]-$code['box'][1])>0.5||abs($c['box'][3]-$code['box'][3])>0.5)continue;
                foreach($c['word_ids'] as $id){if(isset($used[$id]))return $hold('VECTOR_ROW_CONFLICT');$used[$id]=true;}
                $cs[]=$c;
            }
            usort($cs,fn($a,$b)=>$a['column']<=>$b['column']);
            $bands[]=['code'=>$code['text'],'code_evidence_id'=>$code['word_ids'][0],'code_word_ids'=>$code['word_ids'],'cells'=>$cs];
        }
        $mapped=count($used);
        return ['page'=>$page['page'],'state'=>$mapped?'POSITION_CANDIDATE':'HOLD','reason'=>$mapped?'VECTOR_EXACT_ROW_INTERVAL':'VECTOR_NO_CODE_ROWS',
            'mapped_words'=>$mapped,'held_words'=>$n-$mapped,'bands'=>$bands,'rectangle_count'=>count($rect),'position_cells'=>$positionCells];
    }
}
