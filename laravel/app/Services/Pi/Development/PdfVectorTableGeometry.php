<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

/** Map only uniquely contained words to actual cells; merged cells retain spans. */
final class PdfVectorTableGeometry
{
    public function reconstruct(array $page,array $grid,bool $allowIndicatorPlaceholder=false):array
    {
        $n=count($page['words']);$hold=static fn($reason)=>['page'=>$page['page'],'state'=>'HOLD','reason'=>$reason,'mapped_words'=>0,'held_words'=>$n,'bands'=>[]];
        if($page['state']!=='GEOMETRY_CANDIDATE'||$grid['state']!=='GRID_CANDIDATE'||$n>5000)return $hold('VECTOR_NOT_QUALIFIED');
        if(PdfCoordinateEvidence::reviewFlags($page['words'])['state']!=='GEOMETRY_CANDIDATE')return $hold('VECTOR_NOT_QUALIFIED');
        $rect=$grid['rectangles'];$cells=[];$held=[];$wordDiagnostics=[];
        foreach($page['words'] as $w){
            $b=$w['box'];$hits=[];
            foreach($rect as $i=>$r){
                $a=$r['box'];
                if($b[0]>=$a[0]-0.25&&$b[1]>=$a[1]-0.25&&$b[2]<=$a[2]+0.25&&$b[3]<=$a[3]+0.25)$hits[]=$i;
            }
            if(count($hits)!==1){$held[]=$w['evidence_id'];$wordDiagnostics[$w['evidence_id']]=count($hits)===0?'NO_RECTANGLE':'MULTIPLE_RECTANGLES';continue;}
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
        // First preserve exact matches. Recover contained subcells only for a unique code interval.
        // Never associate a cell spanning two code rows or conflicting with an occupied column.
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
        $recovered=0;$verticalHolds=0;
        foreach($positionCells as $c){
            if(!$c['word_ids']||array_filter($c['word_ids'],static fn($id)=>isset($used[$id])))continue;
            // Only a strict subset of a code interval is eligible, never a shared rowspan.
            // All code-column rectangles (including unrecognized codes) are barriers.
            if($c['column']<=2||$c['column']!==$c['column_end'])continue;
            $owners=[];
            foreach($positionCells as $anchor){
                if($anchor['column']!==2||$anchor['column_end']!==2)continue;
                $overlap=min($c['box'][3],$anchor['box'][3])-max($c['box'][1],$anchor['box'][1]);
                if($overlap>0.5)$owners[]=$anchor;
            }
            if(count($owners)!==1){$verticalHolds++;continue;}
            $owner=$owners[0];
            if($c['box'][1]<$owner['box'][1]-0.5||$c['box'][3]>$owner['box'][3]+0.5){$verticalHolds++;continue;}
            $matches=[];
            foreach($bands as $i=>$band)if($band['code_word_ids']===$owner['word_ids'])$matches[]=$i;
            if(count($matches)!==1){$verticalHolds++;continue;}
            $i=$matches[0];$conflict=false;
            // A shorter cell can describe a distinct indicator. Preserve the interval
            // rather than assigning a semantic role or combining multiple amounts.
            foreach($bands[$i]['cells'] as $existing){
                if($existing['column']<=$c['column']&&$existing['column_end']>=$c['column']&&$existing['word_ids']){$conflict=true;break;}
            }
            // Reject competing nonempty cells in the same column and owner interval.
            foreach($positionCells as $other){
                if($other['path_index']===$c['path_index']||!$other['word_ids'])continue;
                if($other['column']<=$c['column']&&$other['column_end']>=$c['column']
                    &&min($other['box'][3],$owner['box'][3])-max($other['box'][1],$owner['box'][1])>0.5){$conflict=true;break;}
            }
            if($conflict){$verticalHolds++;continue;}
            $c['row_binding']='UNIQUE_CONTAINED_INTERVAL';
            $c['semantic_binding']='NOT_ASSESSED';
            $bands[$i]['cells'][]=$c;
            foreach($c['word_ids'] as $id)$used[$id]=true;
            $recovered+=count($c['word_ids']);
        }
        // Logical continuation: one immediately adjacent physical row, with an
        // explicitly empty code cell and independently evidenced indicator and budget.
        // Do not infer a continuation across a gap, page boundary, or occupied code cell.
        $logicalRecovered=0;$logicalRecords=[];$logicalHolds=[];
        $sameInterval=static fn($a,$b)=>abs($a['box'][1]-$b['box'][1])<=0.5&&abs($a['box'][3]-$b['box'][3])<=0.5;
        $moneyPattern='/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D';
        foreach($bands as $i=>$band){
            if(!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$band['code']))continue;
            $key=$band['code_evidence_id'];
            $logicalHolds[$key]=['code'=>$band['code'],'code_evidence_id'=>$key,'reason'=>'ANCHOR_NOT_UNIQUE'];
            $anchors=array_values(array_filter($rows,static fn($c)=>$c['word_ids']===$band['code_word_ids']));
            if(count($anchors)!==1)continue;
            $anchor=$anchors[0];
            $logicalHolds[$key]['reason']='ADJACENT_CODE_CELL_MISSING_OR_OCCUPIED';
            $next=array_values(array_filter($positionCells,static fn($c)=>$c['column']===2&&$c['column_end']===2&&abs($c['box'][1]-$anchor['box'][3])<=0.5));
            if(count($next)!==1||$next[0]['word_ids']||$next[0]['text']!=='')continue;
            $blank=$next[0];
            $logicalHolds[$key]['reason']='CODE_CELL_NOT_PROVEN_EMPTY';
            $logicalHolds[$key]['anchor_box']=$anchor['box'];$logicalHolds[$key]['continuation_box']=$blank['box'];
            // Blank means geometrically empty, not merely no uniquely assigned words.
            $blocked=false;
            foreach($page['words'] as $w){
                $b=$w['box'];$a=$blank['box'];
                if(min($b[2],$a[2])-max($b[0],$a[0])>0.25&&min($b[3],$a[3])-max($b[1],$a[1])>0.25){$blocked=true;break;}
            }
            if($blocked)continue;
            $logicalHolds[$key]['reason']='OVERLAPPING_CODE_BARRIER';
            foreach($positionCells as $c){
                if($c['path_index']===$blank['path_index']||$c['column']>2||$c['column_end']<2)continue;
                if(min($c['box'][3],$blank['box'][3])-max($c['box'][1],$blank['box'][1])>0.5){$blocked=true;break;}
            }
            if($blocked)continue;
            $physical=array_values(array_filter($positionCells,static fn($c)=>$sameInterval($c,$blank)));
            $byColumn=[];
            foreach($physical as $c){
                if($c['column']!==$c['column_end'])continue;
                $byColumn[$c['column']][]=$c;
            }
            // Require an explicit indicator (column 4), and an actual amount (9 or 16).
            $logicalHolds[$key]['reason']='INDICATOR_NOT_QUALIFIED';
            $indicator=$byColumn[4]??[];
            if(count($indicator)!==1||!$indicator[0]['word_ids'])continue;
            $placeholder=$allowIndicatorPlaceholder&&$indicator[0]['text']==='0'&&count($indicator[0]['word_ids'])===1
                &&count($byColumn[8]??[])===1&&$byColumn[8][0]['text']==='3 0'&&count($byColumn[8][0]['word_ids'])===2
                &&count($byColumn[11]??[])===1&&$byColumn[11][0]['word_ids']&&count($byColumn[17]??[])===1&&$byColumn[17][0]['word_ids'];
            if(!preg_match('/\p{L}/u',$indicator[0]['text'])&&!$placeholder)continue;
            $logicalHolds[$key]['reason']='MONEY_NOT_QUALIFIED';
            $validMoney=false;
            foreach([9,16] as $col){
                $m=$byColumn[$col]??[];
                if(count($m)===1&&preg_match($moneyPattern,$m[0]['text']))$validMoney=true;
            }
            if(!$validMoney)continue;
            // Require the title on the anchor and no existing populated fiscal cells.
            $logicalHolds[$key]['reason']='TITLE_NOT_QUALIFIED';
            $title=array_values(array_filter($band['cells'],static fn($c)=>$c['column']===3&&in_array($c['column_end'],[3,17],true)&&$c['word_ids']&&$sameInterval($c,$anchor)));
            if(count($title)!==1)continue;
            // SIPD title-only rows can merge columns 3..17. This is a title span,
            // not evidence that every fiscal column is occupied. Require text-only
            // nomenclature, and all words to lie within the title/indicator region.
            $logicalHolds[$key]['reason']='TITLE_SPAN_CONTENT_HOLD';
            $titleCell=$title[0];
            if($titleCell['column_end']===17){
                if(!preg_match('/\p{L}/u',$titleCell['text'])||preg_match('/\d[.,]\d/u',$titleCell['text']))continue;
                $titleWords=array_fill_keys($titleCell['word_ids'],true);
                // A merged title may extend beyond the nominal indicator column.
                // Qualify the entire text stream, not an arbitrary right edge.
                // Require a unique left-origin line, and reject detached numeric
                // tokens or fiscal-looking fragments anywhere in the title.
                $tw=array_values(array_filter($page['words'],static fn($w)=>isset($titleWords[$w['evidence_id']])));
                $extended=(bool)array_filter($tw,static fn($w)=>$w['box'][2]>$header[3]['box'][2]+0.25);
                if($extended){
                usort($tw,static fn($a,$b)=>$a['box'][0]<=>$b['box'][0]);
                if(!$tw||$tw[0]['box'][0]>$header[3]['box'][2]+0.25)continue;
                $prior=null;
                foreach($tw as $w){
                    if(preg_match('/\A[\d.,+\-]+\z/u',$w['text'])&&preg_match('/[.,]/u',$w['text'])){$blocked=true;break;}
                    if($prior!==null){
                        $gap=$w['box'][0]-$prior['box'][2];
                        $height=max($w['box'][3]-$w['box'][1],$prior['box'][3]-$prior['box'][1]);
                        $overlap=min($w['box'][3],$prior['box'][3])-max($w['box'][1],$prior['box'][1]);
                        if($overlap<$height*0.5||$gap>max(12.0,$height*2.0)||$gap< -0.5){$blocked=true;break;}
                    }
                    $prior=$w;
                }
                }
                if($blocked)continue;
            }
            $occupied=[];
            foreach($band['cells'] as $c){
                if(!$c['word_ids'])continue;
                if($c['path_index']===$titleCell['path_index']){$occupied[3]=true;continue;}
                for($col=$c['column'];$col<=$c['column_end'];$col++)$occupied[$col]=true;
            }
            $logicalHolds[$key]['reason']='CONTINUATION_CELL_CONFLICT';
            $add=[];
            foreach($physical as $c){
                if(!$c['word_ids'])continue;
                if($c['column']<=3||$c['column']!==$c['column_end']||count($byColumn[$c['column']]??[])!==1||isset($occupied[$c['column']])||array_filter($c['word_ids'],static fn($id)=>isset($used[$id]))){$blocked=true;break;}
                // Overlapping nonempty cells with different row intervals are competing evidence.
                foreach($positionCells as $other){
                    if($other['path_index']===$c['path_index']||!$other['word_ids'])continue;
                    if($other['column']<=$c['column']&&$other['column_end']>=$c['column']&&min($other['box'][3],$c['box'][3])-max($other['box'][1],$c['box'][1])>0.5){$blocked=true;break;}
                }
                if($blocked)break;
                $c['row_binding']='ADJACENT_EMPTY_CODE_CONTINUATION';
                $c['semantic_binding']='NOT_ASSESSED';
                $c['continuation_code_cell']=['box'=>$blank['box'],'path_index'=>$blank['path_index'],'svg_sha256'=>$blank['svg_sha256']];
                $add[]=$c;
            }
            if($blocked||!$add)continue;
            foreach($add as $c){
                $bands[$i]['cells'][]=$c;
                foreach($c['word_ids'] as $id){$used[$id]=true;$logicalRecovered++;}
            }
            unset($logicalHolds[$key]);
            $logicalRecords[]=['code'=>$band['code'],'code_word_ids'=>$band['code_word_ids'],'anchor_box'=>$anchor['box'],'continuation_box'=>$blank['box'],'columns'=>array_column($add,'column')];
        }
        foreach($bands as &$band)usort($band['cells'],static fn($a,$b)=>$a['column']<=>$b['column']);
        unset($band);
        $cellDiagnostics=[];$budgetDiagnostics=[];
        foreach($positionCells as $c){
            if(!$c['word_ids'])continue;
            $owners=[];
            foreach($rows as $anchor){
                if(min($c['box'][3],$anchor['box'][3])-max($c['box'][1],$anchor['box'][1])>0.5)$owners[]=$anchor['text'];
            }
            $mappedCount=count(array_filter($c['word_ids'],static fn($id)=>isset($used[$id])));
            if($mappedCount===count($c['word_ids']))continue;
            $reason=count($owners)===0?'NO_RECOGNIZED_CODE_INTERVAL':(count($owners)>1?'MULTIPLE_CODE_INTERVALS':'UNRESOLVED_SINGLE_INTERVAL');
            if($c['column']!==$c['column_end'])$reason='MERGED_COLUMN_SPAN';
            if($c['column']===2)$reason='UNRECOGNIZED_CODE_CELL';
            $cellDiagnostics[]=['column'=>$c['column'],'column_end'=>$c['column_end'],'box'=>$c['box'],'text'=>$c['text'],'word_ids'=>$c['word_ids'],'candidate_codes'=>$owners,'reason'=>$reason,'path_index'=>$c['path_index'],'svg_sha256'=>$c['svg_sha256']];
            foreach($c['word_ids'] as $id)if(!isset($used[$id]))$wordDiagnostics[$id]=$reason;
        }
        foreach($bands as $band){
            if(!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$band['code']))continue;
            foreach([9,16] as $column){
                $found=array_values(array_filter($band['cells'],static fn($c)=>$c['column']===$column&&$c['column_end']===$column&&$c['word_ids']));
                $valid=count($found)===1&&preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$found[0]['text']);
                $near=array_values(array_filter($cellDiagnostics,static fn($c)=>$c['column']<=$column&&$c['column_end']>=$column&&in_array($band['code'],$c['candidate_codes'],true)));
                $budgetDiagnostics[]=['code'=>$band['code'],'code_word_ids'=>$band['code_word_ids'],'column'=>$column,'state'=>$valid?'MONEY_POSITION_CANDIDATE':(count($found)>0?'NONCANONICAL_OR_MULTIPLE_VALUE':($near?'UNBOUND_CELL_PRESENT':'NO_NONEMPTY_BOUND_CELL')),'bound_cells'=>$found,'unbound_cells'=>$near];
            }
        }
        $counts=[];
        foreach($page['words'] as $w){
            $id=$w['evidence_id'];
            $reason=isset($used[$id])?'MAPPED':($wordDiagnostics[$id]??'OUTSIDE_QUALIFIED_BODY_OR_HEADER');
            $counts[$reason]=($counts[$reason]??0)+1;
        }
        $mapped=count($used);
        return ['page'=>$page['page'],'state'=>$mapped?'POSITION_CANDIDATE':'HOLD','reason'=>$mapped?'VECTOR_EXACT_ROW_INTERVAL':'VECTOR_NO_CODE_ROWS',
            'mapped_words'=>$mapped,'held_words'=>$n-$mapped,'bands'=>$bands,'rectangle_count'=>count($rect),'logical_recovered_words'=>$logicalRecovered,'logical_records'=>$logicalRecords,'logical_holds'=>array_values($logicalHolds),'vertical_recovered_words'=>$recovered,'vertical_held_cells'=>$verticalHolds,'position_cells'=>$positionCells,'header_geometry'=>array_column($header,'box'),'mapped_word_ids'=>array_keys($used),'word_diagnostic_counts'=>$counts,'unmapped_cells'=>$cellDiagnostics,'subactivity_budget_diagnostics'=>$budgetDiagnostics];
    }
}
