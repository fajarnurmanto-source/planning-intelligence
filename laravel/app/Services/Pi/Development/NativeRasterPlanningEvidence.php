<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/**
 * Composition of the existing native word inventory and independently detected
 * raster cell partition. No new renderer, OCR, grid detector, or value parser.
 * Candidate-only, for a verified origin-zero unrotated media/crop frame.
 */
final class NativeRasterPlanningEvidence
{
    public function reconstruct(array $native,array $grid,array $frame):array
    {
        $sha=$native['source_sha256']??null;$p=$native['pages'][0]??null;
        if(($native['schema']??null)!=='PI_PDF_COORDINATE_V1'||($native['state']??null)!=='CANDIDATE_ONLY'
            ||!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||count($native['pages']??[])!==1
            ||($native['numeric_admission']??null)!==0||($native['production_admission']??null)!=='DENIED'
            ||!is_array($p)||($p['state']??null)!=='GEOMETRY_CANDIDATE'
            ||($frame['source_sha256']??null)!==$sha||($frame['page']??null)!==$p['page']
            ||($frame['rotation']??null)!==0||($frame['origin']??null)!==[0,0]
            ||($grid['state']??null)!=='CLOSED_RECTANGULAR_GRID_CANDIDATE'
            ||($grid['raster_sha256']??null)!==($frame['raster_sha256']??false)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',(string)($frame['raster_sha256']??''))
            ||($frame['size']??null)!==[$grid['width']??null,$grid['height']??null])
            throw new RuntimeException('PI_NATIVE_RASTER_FRAME_HOLD');
        $w=$grid['width'];$h=$grid['height'];$pw=$p['width'];$ph=$p['height'];
        if(!is_int($w)||!is_int($h)||$w<100||$h<100||$w>8000||$h>8000||$w*$h>20000000
            ||!is_numeric($pw)||!is_numeric($ph)||$pw<=0||$ph<=0
            ||abs($w/$h-$pw/$ph)>0.015||($frame['native_size']??null)!==[$pw,$ph]
            ||($frame['media_crop_equal']??null)!==true)
            throw new RuntimeException('PI_NATIVE_RASTER_DIMENSION_HOLD');
        $xs=$grid['x_edges']??null;$ys=$grid['y_edges']??null;
        foreach([[$xs,$w],[$ys,$h]] as [$edges,$limit]){
            if(!is_array($edges)||!array_is_list($edges)||count($edges)<3||count($edges)>101)
                throw new RuntimeException('PI_NATIVE_RASTER_EDGE_HOLD');
            $prev=-20;
            foreach($edges as $v){
                if(!is_int($v)||$v<0||$v>=$limit||$v-$prev<12)throw new RuntimeException('PI_NATIVE_RASTER_EDGE_HOLD');
                $prev=$v;
            }
        }
        $nr=count($ys)-1;$nc=count($xs)-1;$rects=$grid['cell_rectangles']??null;
        if($nr*$nc>1000||!is_array($rects)||!array_is_list($rects)||count($rects)>$nr*$nc)
            throw new RuntimeException('PI_NATIVE_RASTER_PARTITION_HOLD');
        $cells=[];$covered=[];
        foreach($rects as $z){
            foreach(['row','row_end','column','column_end'] as $key)if(!is_int($z[$key]??null))throw new RuntimeException('PI_NATIVE_RASTER_PARTITION_HOLD');
            [$r,$re,$c,$ce]=[$z['row'],$z['row_end'],$z['column'],$z['column_end']];
            if($r<1||$re<$r||$re>$nr||$c<1||$ce<$c||$ce>$nc)throw new RuntimeException('PI_NATIVE_RASTER_PARTITION_HOLD');
            for($y=$r;$y<=$re;$y++)for($x=$c;$x<=$ce;$x++){
                $k=$y.':'.$x;if(isset($covered[$k]))throw new RuntimeException('PI_NATIVE_RASTER_PARTITION_HOLD');$covered[$k]=true;
            }
            $cells[$r.':'.$c]=['row'=>$r,'row_end'=>$re,'column'=>$c,'column_end'=>$ce,
                'box'=>[$xs[$c-1],$ys[$r-1],$xs[$ce],$ys[$re]],'word_ids'=>[],'boundary_word_ids'=>[],'text'=>''];
        }
        if(count($covered)!==$nr*$nc)throw new RuntimeException('PI_NATIVE_RASTER_PARTITION_HOLD');
        $words=$p['words']??null;$lines=$p['lines']??null;
        if(!is_array($words)||!array_is_list($words)||!$words||count($words)>5000
            ||($native['word_count']??null)!==count($words)||!is_array($lines))
            throw new RuntimeException('PI_NATIVE_RASTER_WORD_HOLD');
        $index=[];
        foreach($words as $i=>$word){
            $loc='pdf#page='.$p['page'].'/word='.($i+1);$id=strtoupper(hash('sha256',$sha."\0".$loc));$b=$word['box']??null;
            if(($word['locator']??null)!==$loc||($word['evidence_id']??null)!==$id||isset($index[$id])
                ||!is_string($word['text']??null)||$word['text']===''
                ||($word['text_sha256']??null)!==strtoupper(hash('sha256',$word['text']))
                ||!is_array($b)||count($b)!==4||count(array_filter($b,'is_numeric'))!==4
                ||array_filter($b,static fn($v)=>!is_finite((float)$v))
                ||$b[0]<-1||$b[1]<-1||$b[2]>$pw+1||$b[3]>$ph+1||$b[2]<=$b[0]||$b[3]<=$b[1])
                throw new RuntimeException('PI_NATIVE_RASTER_WORD_HOLD');
            $index[$id]=$word;
        }
        if(PdfCoordinateEvidence::reviewFlags($words)['state']!=='GEOMETRY_CANDIDATE')
            throw new RuntimeException('PI_NATIVE_RASTER_WORD_REVIEW_HOLD');
        $ordered=[];
        foreach($lines as $line)foreach($line['word_ids']??[] as $id){
            if(!isset($index[$id])||isset($ordered[$id]))throw new RuntimeException('PI_NATIVE_RASTER_ORDER_HOLD');
            $ordered[$id]=true;
        }
        if(count($ordered)!==count($words))throw new RuntimeException('PI_NATIVE_RASTER_ORDER_HOLD');
        $mapped=0;$held=[];$edgeRecoveries=[];
        foreach($ordered as $id=>$_){
            $word=$index[$id];[$a,$b,$c,$d]=$word['box'];$box=[$a/$pw*$w,$b/$ph*$h,$c/$pw*$w,$d/$ph*$h];$hits=[];$overlap=[];
            foreach($cells as $key=>$cell){
                $v=$cell['box'];
                if($box[0]>$v[0]&&$box[1]>$v[1]&&$box[2]<$v[2]&&$box[3]<$v[3])$hits[]=$key;
                if($box[0]<$v[2]&&$box[2]>$v[0]&&$box[1]<$v[3]&&$box[3]>$v[1])$overlap[]=$key;
            }
            // A raster rule is quantized to an integer pixel. Recover only
            // one-edge overshoot <= one pixel, with >=90% word area contained
            // and a unique interior owner. Never move or trim the source box.
            if(!$hits){
                $recovery=[];$area=($box[2]-$box[0])*($box[3]-$box[1]);
                if($area>0)foreach($overlap as $k){
                    $v=$cells[$k]['box'];
                    $ex=[max(0,$v[0]-$box[0]),max(0,$v[1]-$box[1]),max(0,$box[2]-$v[2]),max(0,$box[3]-$v[3])];
                    if(count(array_filter($ex,static fn($x)=>$x>0))!==1||max($ex)>1.0)continue;
                    $cx=($box[0]+$box[2])/2;$cy=($box[1]+$box[3])/2;
                    if($cx<=$v[0]||$cx>=$v[2]||$cy<=$v[1]||$cy>=$v[3])continue;
                    $intersection=max(0,min($box[2],$v[2])-max($box[0],$v[0]))*max(0,min($box[3],$v[3])-max($box[1],$v[1]));
                    if($intersection/$area<0.90)continue;
                    $recovery[$k]=['word_id'=>$id,'native_box'=>$word['box'],'raster_box'=>$box,'cell_box'=>$v,
                        'edge_overshoot_pixels'=>max($ex),'contained_fraction'=>$intersection/$area,
                        'basis'=>'UNIQUE_ONE_PIXEL_RASTER_RULE_QUANTIZATION'];
                }
                if(count($recovery)===1){$hits=[array_key_first($recovery)];$edgeRecoveries[]=reset($recovery);}
            }
            if(count($hits)!==1){$held[]=$id;foreach($overlap as $k)$cells[$k]['boundary_word_ids'][]=$id;continue;}
            $cells[$hits[0]]['word_ids'][]=$id;$mapped++;
        }
        foreach($cells as &$cell){
            $cell['text']=implode(' ',array_map(static fn($id)=>$index[$id]['text'],$cell['word_ids']));
            $cell['state']=$cell['boundary_word_ids']?'BOUNDARY_REVIEW_REQUIRED':($cell['word_ids']?'NATIVE_CELL_CANDIDATE':'NO_NATIVE_WORDS_UNVERIFIED');
        }unset($cell);
        if($mapped+count($held)!==count($words))throw new RuntimeException('PI_NATIVE_RASTER_DENOMINATOR_HOLD');
        $sem=$this->selectedPlanningTargets($cells,$nr,$nc,$words);
        return ['schema'=>'PI_NATIVE_RASTER_PLANNING_V1','source_sha256'=>$sha,'raster_sha256'=>$frame['raster_sha256'],
            'page'=>$p['page'],'state'=>$mapped?'POSITION_CANDIDATE':'HOLD','rows'=>$nr,'columns'=>$nc,'physical_cells'=>count($cells),
            'word_count'=>count($words),'mapped_words'=>$mapped,'held_words'=>count($held),'held_word_ids'=>$held,
            'cells'=>array_values($cells),'edge_recoveries'=>$edgeRecoveries,'semantic'=>$sem,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function selectedPlanningTargets(array $cells,int $nr,int $nc,array $words):array
    {
        $hold=static fn($why)=>['state'=>'HOLD','reason'=>$why,'relations'=>[]];
        $clean=static fn($s)=>mb_strtoupper(trim(preg_replace('/\s+/u',' ',$s)??''),'UTF-8');
        $safe=static fn($c)=>is_array($c)&&$c['state']==='NATIVE_CELL_CANDIDATE';
        $numbered=[];
        // Dynamic width. A complete observed sequence is required, never a guessed column count.
        for($r=2;$r<$nr;$r++){
            $ok=true;
            for($c=1;$c<=$nc;$c++){
                $v=$cells[$r.':'.$c]??null;
                if(!$safe($v)||$v['row_end']!==$r||$v['column_end']!==$c
                    ||!preg_match('/\A(?:\(\s*0*(\d{1,3})\s*\)|0*(\d{1,3}))\z/D',$v['text'],$m)
                    ||(int)($m[1]!==''?$m[1]:$m[2])!==$c){$ok=false;break;}
            }
            if($ok)$numbered[]=$r;
        }
        if(count($numbered)!==1)return $hold('NUMBERED_HEADER_NOT_UNIQUE');
        $end=$numbered[0];$headers=array_values(array_filter($cells,static fn($c)=>$c['row_end']<$end));
        $codeCols=[];$indicatorCols=[];
        foreach($headers as $v){
            if(!$safe($v)||$v['column']!==$v['column_end'])continue;
            $s=$clean($v['text']);
            if(str_contains($s,'PROGRAM')&&str_contains($s,'SUBKEGIATAN'))$codeCols[]=$v['column'];
            if(preg_match('/\AINDIKATOR(?: OUTCOME)?\s*\/\s*OUTPUT\z/uD',$s))$indicatorCols[]=$v['column'];
        }
        if(count($codeCols)!==1||count($indicatorCols)!==1||$codeCols[0]===$indicatorCols[0])return $hold('IDENTITY_HEADER_HOLD');
        [$codeCol,$indicatorCol]=[$codeCols[0],$indicatorCols[0]];
        $roles=[];$ambiguous=[];
        foreach($headers as $yr){
            if(!$safe($yr)||$yr['column_end']!==$yr['column']+1||!preg_match('/\A20\d{2}\z/D',$yr['text']))continue;
            $parents=array_values(array_filter($headers,static fn($h)=>$safe($h)&&$h['row_end']<$yr['row']&&$h['column']<=$yr['column']
                &&$h['column_end']>=$yr['column_end']&&$clean($h['text'])==='TARGET DAN PAGU INDIKATIF TAHUN'));
            if(count($parents)!==1)continue;
            $roleRow=$yr['row_end']+1;$target=$cells[$roleRow.':'.$yr['column']]??null;$pagu=$cells[$roleRow.':'.$yr['column_end']]??null;
            if(!$safe($target)||!$safe($pagu)||$target['row_end']!==$roleRow||$pagu['row_end']!==$roleRow
                ||$target['column_end']!==$target['column']||$pagu['column_end']!==$pagu['column']
                ||$clean($pagu['text'])!=='PAGU')continue;
            // Reuse existing role recognizer. Narrow same-cell wrapped header
            // recovery, with original source words retained; no arbitrary OCR correction.
            $base=(new PlanningHeaderColumnEvidence)->bindVectorCell(['column'=>$target['column'],'column_end'=>$target['column'],'text'=>'','word_ids'=>[]],[$target],$words);
            if(($base['role_candidate']??null)!=='TARGET'&&preg_replace('/\s+/u','',$clean($target['text']))!=='TARGET')continue;
            $year=(int)$yr['text'];$col=$target['column'];
            if(isset($roles[$col])){$ambiguous[$col]=true;continue;}
            $roles[$col]=['year'=>$year,'header_word_ids'=>array_values(array_unique(array_merge($parents[0]['word_ids'],$yr['word_ids'],$target['word_ids'],$pagu['word_ids']))),
                'year_basis'=>'EXPLICIT_CONTAINED_YEAR_AND_TARGET_PAGU_SIBLINGS'];
        }
        foreach($ambiguous as $col=>$_)unset($roles[$col]);
        if(!$roles)return $hold('TARGET_PERIOD_HEADER_HOLD');
        $relations=[];
        $pattern='/\A(\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4})(?:\s|-|\z)/uD';
        // Only immediate following unmerged output row with an explicit unit.
        // Never propagate a code across another anchor, page, or unresolved rowspan.
        for($r=$end+1;$r<$nr;$r++){
            $anchor=$cells[$r.':'.$codeCol]??null;$empty=$cells[$r.':'.$indicatorCol]??null;
            if(!$safe($anchor)||$anchor['row_end']!==$r||$anchor['column_end']!==$codeCol
                ||!preg_match($pattern,$anchor['text'],$m)||!is_array($empty)||$empty['row_end']!==$r||$empty['word_ids']||$empty['boundary_word_ids'])continue;
            $row=$r+1;$desc=$cells[$row.':'.$codeCol]??null;$indicator=$cells[$row.':'.$indicatorCol]??null;
            if(!$safe($desc)||$desc['row_end']!==$row||preg_match('/\A\d\.\d{2}\./u',$desc['text'])
                ||!$safe($indicator)||$indicator['row_end']!==$row||$indicator['column_end']!==$indicatorCol
                ||!preg_match('/\((Kelompok|Dokumen|Laporan|Orang|Unit|Kegiatan|Paket)\)\s*\z/iuD',$indicator['text'],$unit))continue;
            foreach($roles as $col=>$role){
                $anchorValue=$cells[$r.':'.$col]??null;$value=$cells[$row.':'.$col]??null;
                if(!is_array($anchorValue)||$anchorValue['row_end']!==$r||$anchorValue['word_ids']||$anchorValue['boundary_word_ids']
                    ||!$safe($value)||$value['row_end']!==$row||$value['column_end']!==$col
                    ||!preg_match('/\A\d+(?:,\d+)?\z/D',$value['text']))continue;
                $relations[]=['code'=>$m[1],'year'=>$role['year'],'role'=>'TARGET','unit_raw'=>$unit[1],'raw'=>$value['text'],
                    'anchor_row'=>$r,'value_row'=>$row,'column'=>$col,'indicator_raw'=>$indicator['text'],
                    'code_word_ids'=>$anchor['word_ids'],'indicator_word_ids'=>$indicator['word_ids'],'value_word_ids'=>$value['word_ids'],
                    'header_word_ids'=>$role['header_word_ids'],'year_basis'=>$role['year_basis'],'state'=>'SCOPED_TARGET_LITERAL_CANDIDATE',
                    'numeric_value'=>null];
            }
        }
        return ['state'=>$relations?'SCOPED_TARGET_CANDIDATES_ONLY':'HOLD','reason'=>$relations?'EXPLICIT_NUMBERED_HEADER_AND_ADJACENT_OUTPUT':'NO_UNAMBIGUOUS_OUTPUT_ROWS',
            'numbered_header_row'=>$end,'relations'=>$relations];
    }
}
