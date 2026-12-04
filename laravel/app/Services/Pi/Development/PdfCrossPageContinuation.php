<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

/** Conservative SIPD page-break recovery. Candidate evidence only. */
final class PdfCrossPageContinuation
{
    public function recover(array $left,array $right,array $lp,array $rp,bool $allowIndicatorPlaceholder=false):array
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
        $placeholder=$by[4]['text']==='0'&&count($by[4]['word_ids'])===1;
        if(!preg_match('/\p{L}/u',$by[4]['text'])&&!($allowIndicatorPlaceholder&&$placeholder&&$by[8]['text']==='3 0'
            &&count($by[8]['word_ids'])===2&&$by[11]['word_ids']&&$by[17]['word_ids']))return $hold('INDICATOR_MISSING');
        foreach([9,16] as $col)if(!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$by[$col]['text']))return $hold('BUDGET_FORMAT');
        // No nonempty competing cell may overlap the continuation row.
        foreach($rc as $c){
            if(!$c['word_ids']||$same($c['box'],$blank['box']))continue;
            if(min($c['box'][3],$blank['box'][3])-max($c['box'][1],$blank['box'][1])>0.5)return $hold('ROW_COMPETING_CELL');
        }
        return ['state'=>'POSITION_CANDIDATE','code'=>$anchor['text'],'code_word_ids'=>$anchor['word_ids'],'code_page'=>$lp['page'],'value_page'=>$rp['page'],'anchor_box'=>$anchor['box'],'continuation_box'=>$blank['box'],'printed_pages'=>[$lf[1],$rf[1]],'print_stamp'=>$lf[0],'cells'=>array_values($by),'word_ids'=>array_keys($ids),'row_binding'=>'CROSS_PAGE_EMPTY_CODE_CONTINUATION','indicator_state'=>$placeholder?'PLACEHOLDER_UNRESOLVED':'TEXT_PRESENT','semantic_binding'=>'NOT_ASSESSED'];
    }

    /** Add a separate continuation candidate only if all recovered words are still held.
     * Existing page-level allocations and baseline tuples are immutable.
     */
    public function supplement(array $left,array $right,array $lp,array $rp):array
    {
        $r=$this->recover($left,$right,$lp,$rp,true);
        if($r['state']!=='POSITION_CANDIDATE')return $r;
        $hold=static fn(string $reason):array=>['state'=>'HOLD','reason'=>$reason];
        $index=static function(array $page):array{
            $map=[];
            foreach($page['words'] as $word){
                $id=$word['evidence_id']??null;
                if(!is_string($id)||!preg_match('/\A[A-F0-9]{64}\z/D',$id)||isset($map[$id])
                    ||!is_string($word['text']??null)||($word['text_sha256']??null)!==strtoupper(hash('sha256',$word['text'])))
                    throw new \RuntimeException('PI_CROSS_PAGE_WORD_INTEGRITY_HOLD');
                $map[$id]=$word;
            }
            return $map;
        };
        $l=$index($lp);$rightWords=$index($rp);
        $mapped=static function(array $result,array $words):array{
            $ids=[];
            foreach($result['bands'] as $band)foreach($band['cells'] as $c)foreach($c['word_ids'] as $id){
                if(!isset($words[$id])||isset($ids[$id]))throw new \RuntimeException('PI_CROSS_PAGE_BASELINE_WORD_HOLD');
                $ids[$id]=true;
            }
            if(count($ids)!==$result['mapped_words']||count($words)-count($ids)!==$result['held_words'])
                throw new \RuntimeException('PI_CROSS_PAGE_BASELINE_DENOMINATOR_HOLD');
            return $ids;
        };
        $lm=$mapped($left,$l);$rm=$mapped($right,$rightWords);
        foreach($r['code_word_ids'] as $id)if(!isset($lm[$id]))return $hold('ANCHOR_NOT_IN_BASELINE');
        $recovered=[];
        foreach($r['cells'] as $c){
            $tokens=[];
            foreach($c['word_ids'] as $id){
                if(!isset($rightWords[$id])||isset($rm[$id])||isset($recovered[$id]))return $hold('SUPPLEMENT_EVIDENCE_CONFLICT');
                $word=$rightWords[$id];$b=$word['box'];$a=$c['box'];
                if($b[0]<$a[0]-0.25||$b[1]<$a[1]-0.25||$b[2]>$a[2]+0.25||$b[3]>$a[3]+0.25)
                    return $hold('SUPPLEMENT_BOX_CONFLICT');
                $recovered[$id]=true;$tokens[]=$word['text'];
            }
            if(implode(' ',$tokens)!==$c['text'])return $hold('SUPPLEMENT_TEXT_CONFLICT');
        }
        if(!$recovered||array_keys($recovered)!==$r['word_ids'])return $hold('SUPPLEMENT_DENOMINATOR_HOLD');
        return $r+['additional_word_count'=>count($recovered),'baseline_mutation'=>false,
            'right_baseline_held_words'=>$right['held_words'],'right_remaining_held_words'=>$right['held_words']-count($recovered),
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }



    /** Recover a same-page placeholder row without changing existing allocations.
     * Reuse the vector engine with its narrow explicit placeholder route. */
    public function samePagePlaceholder(array $base,array $alternate,array $page):array
    {
        $hold=static fn(string $reason):array=>['state'=>'HOLD','reason'=>$reason];
        if(($base['page']??null)!==$page['page']||($alternate['page']??null)!==$page['page'])return $hold('PAGE_SEQUENCE');
        $before=[];$after=[];
        foreach($base['bands'] as $b)$before[$b['code_evidence_id']]=$b;
        foreach($alternate['bands'] as $b)$after[$b['code_evidence_id']]=$b;
        if(array_keys($before)!==array_keys($after))return $hold('BASELINE_ANCHOR_DRIFT');
        $changed=[];
        foreach($before as $id=>$b){
            $a=$after[$id];if($a===$b)continue;
            if($a['code']!==$b['code']||$a['code_word_ids']!==$b['code_word_ids'])return $hold('BASELINE_ANCHOR_DRIFT');
            $added=[];
            foreach($b['cells'] as $c)if(!in_array($c,$a['cells'],true))return $hold('BASELINE_CELL_DRIFT');
            foreach($a['cells'] as $c)if(!in_array($c,$b['cells'],true))$added[]=$c;
            $changed[]=[$b,$added];
        }
        if(count($changed)!==1)return $hold('PLACEHOLDER_ANCHOR_NOT_UNIQUE');
        [$b,$cells]=$changed[0];
        $pending=array_values(array_filter($base['logical_holds']??[],static fn($h)=>$h['code_evidence_id']===$b['code_evidence_id']&&$h['reason']==='INDICATOR_NOT_QUALIFIED'));
        if(count($pending)!==1)return $hold('PLACEHOLDER_ANCHOR_NOT_PENDING');
        $by=[];$ids=[];$used=array_fill_keys($base['mapped_word_ids'],true);$words=array_column($page['words'],null,'evidence_id');
        foreach($cells as $c){
            if($c['column']!==$c['column_end']||isset($by[$c['column']])||($c['row_binding']??null)!=='ADJACENT_EMPTY_CODE_CONTINUATION')return $hold('PLACEHOLDER_CELL_CONFLICT');
            $by[$c['column']]=$c;$raw=[];
            foreach($c['word_ids'] as $id){
                if(isset($used[$id])||isset($ids[$id])||!isset($words[$id]))return $hold('PLACEHOLDER_EVIDENCE_REUSE');
                $w=$words[$id];if($w['text_sha256']!==strtoupper(hash('sha256',$w['text'])))return $hold('PLACEHOLDER_TEXT_HASH');
                $raw[]=$w['text'];$ids[$id]=true;
            }
            if(implode(' ',$raw)!==$c['text'])return $hold('PLACEHOLDER_TEXT_DRIFT');
        }
        if(($by[4]['text']??null)!=='0'||($by[8]['text']??null)!=='3 0'||!isset($by[9],$by[16],$by[11],$by[17]))return $hold('PLACEHOLDER_CONTEXT');
        foreach([9,16] as $col)if(!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$by[$col]['text']))return $hold('BUDGET_FORMAT');
        if(count($ids)!==$alternate['mapped_words']-$base['mapped_words']||count($ids)>$base['held_words'])return $hold('PLACEHOLDER_DENOMINATOR');
        return ['state'=>'POSITION_CANDIDATE','code'=>$b['code'],'code_word_ids'=>$b['code_word_ids'],
            'code_page'=>$page['page'],'value_page'=>$page['page'],'cells'=>$cells,'word_ids'=>array_keys($ids),
            'row_binding'=>'SAME_PAGE_PLACEHOLDER_CONTINUATION','indicator_state'=>'PLACEHOLDER_UNRESOLVED',
            'semantic_binding'=>'NOT_ASSESSED','additional_word_count'=>count($ids),'baseline_mutation'=>false,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Reconcile supplementary rows against the exact existing anchor/column scope.
     * Source-local code word IDs disambiguate repeated codes. No baseline promotion or deletion.
     */
    public function reconcile(array $diagnostics,array $attempts):array
    {
        $slots=[];$anchors=[];$baseline=0;
        foreach($diagnostics as $page){
            foreach($page['subactivity_budgets']??[] as $s){
                $ids=$s['code_word_ids']??[];$col=$s['column']??null;
                if(!$ids||!in_array($col,[9,16],true)||!is_int($page['page']??null))
                    throw new \RuntimeException('PI_CROSS_SCOPE_CONTRACT_HOLD');
                foreach($ids as $id)if(!is_string($id)||!preg_match('/\A[A-F0-9]{64}\z/D',$id))
                    throw new \RuntimeException('PI_CROSS_SCOPE_ID_HOLD');
                $anchor=$page['page'].':'.implode(',',$ids);$key=$anchor.':'.$col;
                if(isset($slots[$key]))throw new \RuntimeException('PI_CROSS_SCOPE_DUPLICATE_HOLD');
                $slots[$key]=['code'=>$s['code'],'column'=>$col,'code_page'=>$page['page'],'code_word_ids'=>$ids,
                    'baseline_state'=>$s['state'],'state'=>$s['state']==='MONEY_POSITION_CANDIDATE'?'BASELINE_POSITION_CANDIDATE':'UNRESOLVED',
                    'supplement'=>null];
                $anchors[$anchor][$col]=$key;
                if($s['state']==='MONEY_POSITION_CANDIDATE')$baseline++;
            }
        }
        foreach($anchors as $cols)if(count($cols)!==2)throw new \RuntimeException('PI_CROSS_SCOPE_PAIR_HOLD');
        $recovered=0;$rows=0;$used=[];$held=[];$seen=[];
        foreach($attempts as $r){
            if(($r['state']??null)!=='POSITION_CANDIDATE')continue;
            $a=$r['code_page'].':'.implode(',',$r['code_word_ids']);
            if(isset($seen[$a]))throw new \RuntimeException('PI_CROSS_SCOPE_REPEAT_ANCHOR_HOLD');
            $seen[$a]=true;
            if(!isset($anchors[$a])||!($r['value_page']===$r['code_page']+1||($r['value_page']===$r['code_page']&&($r['row_binding']??null)==='SAME_PAGE_PLACEHOLDER_CONTINUATION'))){
                $held[]=['anchor'=>$a,'reason'=>'OUTSIDE_EXISTING_SCOPE'];continue;
            }
            $pending=[];$reason=null;
            foreach([9,16] as $col){
                $key=$anchors[$a][$col];$s=$slots[$key];
                if($s['code']!==$r['code']||$s['baseline_state']!=='NO_NONEMPTY_BOUND_CELL'){
                    $reason='BASELINE_SLOT_CONFLICT';break;
                }
                $cells=array_values(array_filter($r['cells'],static fn($c)=>$c['column']===$col&&$c['column_end']===$col));
                if(count($cells)!==1||!$cells[0]['word_ids']||!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$cells[0]['text'])){
                    $reason='SUPPLEMENT_SLOT_HOLD';break;
                }
                $c=$cells[0];$pending[$key]=['value_page'=>$r['value_page'],'raw'=>$c['text'],'word_ids'=>$c['word_ids'],
                    'semantic_binding'=>'NOT_ASSESSED','row_binding'=>$r['row_binding']??'CROSS_PAGE_EMPTY_CODE_CONTINUATION','indicator_state'=>$r['indicator_state']??'NOT_ASSESSED'];
            }
            $local=[];
            foreach($pending as $p)foreach($p['word_ids'] as $id){
                if(isset($used[$id])||isset($local[$id]))$reason='SUPPLEMENT_SLOT_EVIDENCE_REUSE';
                $local[$id]=true;
            }
            if($reason!==null){$held[]=['anchor'=>$a,'reason'=>$reason];continue;}
            foreach($pending as $key=>$p){$slots[$key]['state']='CROSS_PAGE_POSITION_CANDIDATE';$slots[$key]['supplement']=$p;$recovered++;}
            $used+=$local;$rows++;
        }
        return ['schema'=>'PI_CROSS_PAGE_SCOPE_RECONCILIATION_V1','anchor_count'=>count($anchors),'slot_count'=>count($slots),
            'baseline_position_slots'=>$baseline,'cross_page_position_slots'=>$recovered,'cross_page_anchors'=>$rows,
            'remaining_slots'=>count($slots)-$baseline-$recovered,'holds'=>$held,'slots'=>array_values($slots),
            'baseline_mutation'=>false,'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

}
