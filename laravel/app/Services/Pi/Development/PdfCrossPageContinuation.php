<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

/** Conservative SIPD page-break recovery. Candidate evidence only. */
final class PdfCrossPageContinuation
{
    public function recover(array $left,array $right,array $lp,array $rp):array
    {
        $hold=static fn(string $reason):array=>['state'=>'HOLD','reason'=>$reason];
        if($rp['page']!==$lp['page']+1||$left['page']!==$lp['page']||$right['page']!==$rp['page'])return $hold('PAGE_SEQUENCE');
        $lh=$left['header_geometry']??[];$rh=$right['header_geometry']??[];
        if(count($lh)!==17||count($rh)!==17||abs($lp['width']-$rp['width'])>0.5||abs($lp['height']-$rp['height'])>0.5)return $hold('FRAME_MISSING');
        foreach($lh as $i=>$b)if(abs($b[0]-$rh[$i][0])>0.5||abs($b[2]-$rh[$i][2])>0.5)return $hold('COLUMN_DRIFT');
        $header=static function(array $p,array $h):array{
            $top=$h[0][1];$tokens=[];
            foreach($p['words'] as $w)if($w['box'][1]>=$top-70&&$w['box'][3]<=$top+0.5)$tokens[]=$w['text'];
            sort($tokens,SORT_STRING);return $tokens;
        };
        $a=$header($lp,$lh);$b=$header($rp,$rh);
        if(count($a)<20||$a!==$b)return $hold('HEADER_TEXT_DRIFT');
        $footer=static function(array $p):?array{
            $words=array_values(array_filter($p['words'],static fn($w)=>$w['box'][1]>$p['height']-40));
            usort($words,static fn($a,$b)=>$a['box'][0]<=>$b['box'][0]);
            $text=implode(' ',array_column($words,'text'));
            if(!preg_match('/\ASIPD-RI\s*:\s*dicetak pada (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) Halaman (\d+)\z/uD',$text,$m))return null;
            return [$m[1],(int)$m[2]];
        };
        $lf=$footer($lp);$rf=$footer($rp);
        if(!$lf||!$rf||$lf[0]!==$rf[0]||$rf[1]!==$lf[1]+1)return $hold('PRINT_SEQUENCE');
        $lc=$left['position_cells']??[];$rc=$right['position_cells']??[];
        if(!$lc||!$rc)return $hold('BODY_MISSING');
        $same=static fn($x,$y)=>abs($x[1]-$y[1])<=0.5&&abs($x[3]-$y[3])<=0.5;
        $bottom=max(array_map(static fn($c)=>$c['box'][3],$lc));
        $last=array_values(array_filter($lc,static fn($c)=>$c['column']===2&&$c['column_end']===2&&abs($c['box'][3]-$bottom)<=0.5));
        if(count($last)!==1||!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$last[0]['text'])||!$last[0]['word_ids'])return $hold('LAST_CODE_NOT_QUALIFIED');
        $anchor=$last[0];$id=$anchor['word_ids'][0];
        $pending=array_values(array_filter($left['logical_holds']??[],static fn($h)=>$h['code_evidence_id']===$id&&$h['reason']==='ADJACENT_CODE_CELL_MISSING_OR_OCCUPIED'));
        if(count($pending)!==1)return $hold('ANCHOR_NOT_PENDING');
        $title=array_values(array_filter($lc,static fn($c)=>$c['column']===3&&$c['column_end']===17&&$same($c['box'],$anchor['box'])&&$c['word_ids']));
        if(count($title)!==1||!preg_match('/\p{L}/u',$title[0]['text'])||preg_match('/\d[.,]\d/u',$title[0]['text']))return $hold('TITLE_NOT_QUALIFIED');
        foreach($lc as $c)if($same($c['box'],$anchor['box'])&&$c['column']>=4&&$c['word_ids'])return $hold('ANCHOR_ALREADY_HAS_VALUES');
        $first=array_values(array_filter($rc,static fn($c)=>$c['column']===2&&$c['column_end']===2&&abs($c['box'][1]-$rh[0][3])<=0.5));
        if(count($first)!==1||$first[0]['word_ids']||$first[0]['text']!=='')return $hold('FIRST_CODE_NOT_EMPTY');
        $blank=$first[0];
        foreach($rp['words'] as $w){
            $x=$w['box'];$y=$blank['box'];
            if(min($x[2],$y[2])-max($x[0],$y[0])>0.25&&min($x[3],$y[3])-max($x[1],$y[1])>0.25)return $hold('FIRST_CODE_WORD_OVERLAP');
        }
        $row=array_values(array_filter($rc,static fn($c)=>$same($c['box'],$blank['box'])));
        $by=[];$used=array_fill_keys($right['mapped_word_ids']??[],true);$ids=[];
        foreach($row as $c){
            if($c['column']!==$c['column_end']||isset($by[$c['column']]))return $hold('ROW_GEOMETRY_CONFLICT');
            $by[$c['column']]=$c;
            if($c['column']<=3&&$c['word_ids'])return $hold('ROW_NEW_IDENTITY');
            foreach($c['word_ids'] as $word){
                if(isset($used[$word])||isset($ids[$word]))return $hold('EVIDENCE_REUSE');
                $ids[$word]=true;
            }
        }
        if(count($by)!==17)return $hold('ROW_INCOMPLETE');
        if(!preg_match('/\p{L}/u',$by[4]['text']))return $hold('INDICATOR_MISSING');
        foreach([9,16] as $col)if(!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$by[$col]['text']))return $hold('BUDGET_FORMAT');
        // No nonempty competing cell may overlap the continuation row.
        foreach($rc as $c){
            if(!$c['word_ids']||$same($c['box'],$blank['box']))continue;
            if(min($c['box'][3],$blank['box'][3])-max($c['box'][1],$blank['box'][1])>0.5)return $hold('ROW_COMPETING_CELL');
        }
        return ['state'=>'POSITION_CANDIDATE','code'=>$anchor['text'],'code_word_ids'=>$anchor['word_ids'],'code_page'=>$lp['page'],'value_page'=>$rp['page'],'anchor_box'=>$anchor['box'],'continuation_box'=>$blank['box'],'printed_pages'=>[$lf[1],$rf[1]],'print_stamp'=>$lf[0],'cells'=>array_values($by),'word_ids'=>array_keys($ids),'row_binding'=>'CROSS_PAGE_EMPTY_CODE_CONTINUATION','semantic_binding'=>'NOT_ASSESSED'];
    }
}
