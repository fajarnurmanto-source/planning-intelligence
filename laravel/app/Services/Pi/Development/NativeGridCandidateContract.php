<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/** Validate supplemental geometry, never infer table semantics or admit values. */
final class NativeGridCandidateContract
{
    private static function require(bool $condition):void
    {
        if(!$condition)throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
    }

    private static function rect(mixed $value):array
    {
        self::require(is_array($value)&&array_is_list($value)&&count($value)===4);
        foreach($value as $n)self::require((is_int($n)||is_float($n))&&is_finite((float)$n));
        self::require($value[0]<$value[2]&&$value[1]<$value[3]);
        return $value;
    }

    private static function contains(array $outer,array $inner):bool
    {
        return $outer[0]<=$inner[0]&&$outer[1]<=$inner[1]&&$outer[2]>=$inner[2]&&$outer[3]>=$inner[3];
    }

    private static function edge(array &$edges,int $i,float $v):void
    {
        if(isset($edges[$i]))self::require(abs($edges[$i]-$v)<0.000001);
        else $edges[$i]=$v;
    }

    private static function ordered(array $edges,int $count):void
    {
        ksort($edges,SORT_NUMERIC);
        self::require(array_keys($edges)===range(0,$count));
        $previous=null;
        foreach($edges as $v){
            self::require($previous===null||$v>$previous);
            $previous=$v;
        }
    }

    /** Bind read-only trace records to previously validated candidate cells.
     * Text draw operations are observations, not authoritative replacement. */
    public static function validateTrace(array $trace,array $candidate):array
    {
        self::require(($trace['schema']??null)==='PI_NATIVE_GRID_TRACE_REVIEW_V1'
            &&($trace['source_sha256']??null)===$candidate['source_sha256']
            &&($trace['physical_page']??null)===$candidate['physical_page']
            &&($trace['engine_version']??null)===$candidate['engine_version']
            &&($trace['replacement_authorized']??null)===false
            &&($trace['numeric_admission']??null)===0
            &&($trace['production_admission']??null)==='DENIED'
            &&is_array($trace['records']??null)&&array_is_list($trace['records'])
            &&count($trace['records'])<=1280);
        $expected=[];
        foreach($candidate['tables'] as $table){
            $flags=[];
            foreach($table['warnings'] as $warning)
                if($warning['reason']==='WORD_BBOX_CROSSES_CELL')$flags[$warning['word_index']]=true;
            foreach($table['cells'] as $cell){
                foreach($cell['words'] as $word){
                    if(!isset($flags[$word['source_word_index']]))continue;
                    $key=$table['locator'].':'.($cell['r']+1).':'.($cell['c']+1);
                    $expected[$key]=$cell;break;
                }
            }
        }
        $seen=[];$glyphCount=0;
        foreach($trace['records'] as $record){
            self::require(is_array($record)&&is_string($record['table_locator']??null)
                &&is_int($record['row']??null)&&is_int($record['column']??null));
            $key=$record['table_locator'].':'.$record['row'].':'.$record['column'];
            self::require(isset($expected[$key])&&!isset($seen[$key]));
            $cell=$expected[$key];$box=self::rect($record['bbox']??null);
            self::require($box===$cell['bbox']
                &&($record['source_word_indices']??null)===array_column($cell['words'],'source_word_index')
                &&($record['state']??null)==='SUPPLEMENTAL_TRACE_REVIEW_REQUIRED'
                &&is_array($record['trace_glyphs']??null)&&array_is_list($record['trace_glyphs'])
                &&is_int($record['ambiguous_glyphs_in_table_focus']??null)&&$record['ambiguous_glyphs_in_table_focus']>=0
                &&$record['ambiguous_glyphs_in_table_focus']<=100000);
            $glyphCount+=count($record['trace_glyphs']);
            self::require($glyphCount<=100000);
            $boundary=0;$positions=[];
            foreach($record['trace_glyphs'] as $glyph){
                self::require(is_array($glyph)&&is_string($glyph['text']??null)
                    &&preg_match('/\A.\z/usD',$glyph['text'])===1
                    &&is_int($glyph['seqno']??null)&&$glyph['seqno']>=0
                    &&is_int($glyph['span_position']??null)&&$glyph['span_position']>=0);
                $gb=self::rect($glyph['bbox']??null);
                $mx=($gb[0]+$gb[2])/2;$my=($gb[1]+$gb[3])/2;
                self::require($mx>=$box[0]&&$mx<$box[2]&&$my>=$box[1]&&$my<$box[3]);
                if(!self::contains($box,$gb))$boundary++;
            }
            self::require(($record['boundary_glyph_count']??null)===$boundary);
            foreach(['trace_only_characters','original_only_characters'] as $field){
                self::require(is_array($record[$field]??null)&&count($record[$field])<=100000);
                foreach($record[$field] as $char=>$count)
                    self::require(preg_match('/\A.\z/usD',(string)$char)===1&&is_int($count)&&$count>0&&$count<=100000);
            }
            $seen[$key]=true;
        }
        self::require(count($seen)===count($expected));
        return ['records'=>count($seen),'glyphs'=>$glyphCount,'state'=>'TRACE_SCOPE_VERIFIED_REVIEW_REQUIRED'];
    }

    /** Bound text-alignment observation to the exact user-selected clip.
     * Engine coordinates are float32, so allow only sub-millipoint rounding. */
    public static function validateBorderless(array $candidate,array $clip,string $strategy='TEXT_ALIGNMENT_ONLY'):void
    {
        $expected=self::rect($clip);$observed=self::rect($candidate['selected_clip']??null);
        self::require(($candidate['schema']??null)==='PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1'
            &&in_array($strategy,['TEXT_ALIGNMENT_ONLY','WHITESPACE_GUTTERS_ONLY'],true)
            &&($candidate['strategy']??null)===$strategy
            &&($candidate['rule_absence']??null)==='NOT_ESTABLISHED'
            &&($candidate['semantic_binding']??null)==='NOT_ESTABLISHED'
            &&!isset($candidate['trace_supplement'])
            &&is_array($candidate['tables']??null)&&array_is_list($candidate['tables'])&&count($candidate['tables'])<=20);
        foreach($expected as $i=>$n)self::require(abs($n-$observed[$i])<=0.001);
        foreach($candidate['tables'] as $table)self::require(self::contains($observed,self::rect($table['bbox']??null)));
    }

    /** Supplemental candidates only, using validated native word geometry.
     * No independent parser claim, no merged cells, boundary words, or
     * horizontal-only joins. Original words and archive remain unchanged. */
    public static function reviewSplitCells(array $table,int $page,int $index):array
    {
        self::validate($table,$page,$index);
        $out=['state'=>'NATIVE_SELECTED_SPLIT_CELL_REVIEW','table_locator'=>$table['locator'],
            'candidates'=>[],'truncated'=>false,'independent_parser_match'=>'NOT_ASSESSED',
            'row_binding'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $engine=new MultilineFiscalTableReconstructor;
        foreach($table['cells'] as $cell){
            if($cell['rs']!==1||$cell['cs']!==1||count($cell['words'])!==2)continue;
            [$a,$b]=$cell['words'];
            if(!$a['fully_contained']||!$b['fully_contained']||$a['block']!==$b['block']||$a['line']===$b['line'])continue;
            // Distinct, vertically ordered lines with overlapping horizontal
            // extents; no join across columns or disjoint text runs.
            $ab=$a['bbox'];$bb=$b['bbox'];
            if($ab[3]>$bb[1]+0.25||$bb[1]-$ab[3]>12
                ||min($ab[2],$bb[2])<=max($ab[0],$bb[0]))continue;
            if(strlen($a['text'])>100||strlen($b['text'])>8||preg_match('/\s/u',$a['text'].$b['text']))continue;
            $raw=$a['text']."\n".$b['text'];
            $check=$engine->reviewSplitCellLiteral($raw);
            if($check['state']!=='SPLIT_CELL_LITERAL_REVIEW_REQUIRED')continue;
            if(count($out['candidates'])>=128){$out['truncated']=true;break;}
            $out['candidates'][]=['row'=>$cell['r']+1,'column'=>$cell['c']+1,'bbox'=>$cell['bbox'],
                'source_word_indices'=>[$a['source_word_index'],$b['source_word_index']],
                'raw_literal'=>$raw,'geometry_basis'=>'NATIVE_SINGLE_SLOT_TWO_VERTICAL_WORDS_ONLY']+$check;
        }
        return $out;
    }

    /** Physical slot fallback for a numeric literal whose horizontal text
     * placement differs from an explicit role header. No inferred year,
     * unit, merged body cell, semantic binding or numeric admission. */
    public static function reviewShiftedRoleSlots(array $table,int $page,int $index):array
    {
        self::validate($table,$page,$index);
        $out=['state'=>'SELECTED_PHYSICAL_ROLE_SLOT_REVIEW','table_locator'=>$table['locator'],
            'candidates'=>[],'truncated'=>false,'independent_parser_match'=>'NOT_ASSESSED',
            'header_binding'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $headers=[];
        foreach($table['cells'] as $c){
            if($c['r']>=5||$c['cs']!==1||!$c['words'])continue;
            if(in_array(false,array_column($c['words'],'fully_contained'),true))continue;
            $text=implode(' ',array_column($c['words'],'text'));
            if(!preg_match('/\A(Target|Realisasi|Capaian|Pagu|Anggaran)(?:\h*\((?:Rp|%)\))?\z/iuD',$text,$m))continue;
            $headers[$c['c']][]=['cell'=>$c,'role'=>strtoupper($m[1]),'literal'=>$text];
        }
        $bands=[];
        foreach($headers as $items)if(count($items)===1)$bands[$items[0]['cell']['r']][$items[0]['role']]=true;
        $qualified=array_keys(array_filter($bands,static fn($roles)=>count($roles)>=2));
        if(count($qualified)!==1)return $out;
        $headerRow=$qualified[0];$headerEnd=$headerRow+1;
        foreach($headers as $items)if(count($items)===1&&$items[0]['cell']['r']===$headerRow)
            $headerEnd=max($headerEnd,$headerRow+$items[0]['cell']['rs']);
        foreach($table['cells'] as $c){
            if($c['rs']!==1||$c['cs']!==1||count($c['words'])!==1||count($headers[$c['c']]??[])!==1)continue;
            $h=$headers[$c['c']][0];$hc=$h['cell'];$w=$c['words'][0];
            if($hc['r']!==$headerRow||$c['r']<$headerEnd||!$w['fully_contained']||strlen($w['text'])>32)continue;
            if(!preg_match('/\A-?(?:(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{1,2})?|\d+\.\d{1,2})\z/D',$w['text']))continue;
            $hb=$hc['bbox'];$cb=$c['bbox'];$wb=$w['bbox'];
            if(abs($hb[0]-$cb[0])>0.000001||abs($hb[2]-$cb[2])>0.000001)continue;
            $left=min(array_map(static fn($x)=>$x['bbox'][0],$hc['words']));
            $right=max(array_map(static fn($x)=>$x['bbox'][2],$hc['words']));
            $shift=(($wb[0]+$wb[2])-($left+$right))/2;
            if(abs($shift)<3)continue;
            if(count($out['candidates'])>=128){$out['truncated']=true;break;}
            $out['candidates'][]=['row'=>$c['r']+1,'column'=>$c['c']+1,'role_literal'=>$h['role'],
                'header_row'=>$hc['r']+1,'header_row_span'=>$hc['rs'],'header_literal'=>$h['literal'],
                'header_bbox'=>$hb,'header_text_x'=>[$left,$right],
                'cell_bbox'=>$cb,'literal'=>$w['text'],'literal_sha256'=>strtoupper(hash('sha256',$w['text'])),
                'word_bbox'=>$wb,'horizontal_center_shift_points'=>$shift,
                'source_word_index'=>$w['source_word_index'],'geometry_basis'=>'EXACT_SINGLE_COLUMN_SLOT_NOT_TEXT_ALIGNMENT',
                'semantic_binding'=>'NOT_ESTABLISHED'];
        }
        return $out;
    }

    public static function validateFilledRuleMode(array $candidate,bool $requested):void
    {
        if(!$requested){
            self::require(!array_key_exists('filled_rule_supplement',$candidate));
            return;
        }
        $s=$candidate['filled_rule_supplement']??null;
        self::require(is_array($s)&&($s['strategy']??null)==='THIN_FILLED_VECTOR_LINES_STRICT'
            &&is_int($s['segment_count']??null)&&$s['segment_count']>=0&&$s['segment_count']<=10000
            &&($s['independent_parser_match']??null)==='NOT_ASSESSED'
            &&($s['replacement_authorized']??null)===false
            &&!array_key_exists('selected_clip',$candidate)&&!array_key_exists('trace_supplement',$candidate)
            &&is_array($candidate['tables']??null)&&($s['segment_count']>0||$candidate['tables']===[]));
    }

    public static function validate(array $table,int $page,int $index):array
    {
        $rows=$table['rows']??null;$cols=$table['columns']??null;
        $words=$table['native_words_total']??null;$assigned=$table['assigned_words']??null;
        self::require(($table['locator']??null)==='pdf#page='.$page.'/native-grid='.$index
            &&($table['structure_state']??null)==='NATIVE_GEOMETRY_CANDIDATE_REVIEW_REQUIRED'
            &&is_int($rows)&&$rows>=1&&$rows<=10000&&is_int($cols)&&$cols>=1&&$cols<=200
            &&$rows*$cols<=200000
            &&is_int($words)&&$words>=0&&$words<=50000
            &&is_int($assigned)&&$assigned>=0&&$assigned<=$words);
        foreach(['cells','warnings','outside_word_indices'] as $k)
            self::require(is_array($table[$k]??null)&&array_is_list($table[$k]));
        self::require(count($table['cells'])>0&&count($table['cells'])<=10000
            &&count($table['warnings'])<=$words&&count($table['outside_word_indices'])<=$words);
        $bounds=self::rect($table['bbox']??null);
        $covered=[];$seen=[];$crossing=[];$xs=[];$ys=[];
        foreach($table['cells'] as $cell){
            self::require(is_array($cell));
            foreach(['r','c','rs','cs'] as $k)self::require(is_int($cell[$k]??null));
            [$r,$c,$rs,$cs]=[$cell['r'],$cell['c'],$cell['rs'],$cell['cs']];
            self::require($r>=0&&$r<$rows&&$c>=0&&$c<$cols&&$rs>=1&&$rs<=$rows-$r&&$cs>=1&&$cs<=$cols-$c);
            $box=self::rect($cell['bbox']??null);
            self::require(self::contains($bounds,$box));
            self::edge($xs,$c,(float)$box[0]);self::edge($xs,$c+$cs,(float)$box[2]);
            self::edge($ys,$r,(float)$box[1]);self::edge($ys,$r+$rs,(float)$box[3]);
            for($y=$r;$y<$r+$rs;$y++)for($x=$c;$x<$c+$cs;$x++){
                $slot=$y*$cols+$x;
                self::require(!isset($covered[$slot]));
                $covered[$slot]=true;
            }
            self::require(is_array($cell['words']??null)&&array_is_list($cell['words']));
            $previous=-1;
            foreach($cell['words'] as $word){
                self::require(is_array($word));
                $n=$word['source_word_index']??null;
                self::require(is_int($n)&&$n>=0&&$n<$words&&$n>$previous&&!isset($seen[$n])
                    &&is_string($word['text']??null)&&is_bool($word['fully_contained']??null));
                foreach(['block','line','word'] as $k)self::require(is_int($word[$k]??null)&&$word[$k]>=0);
                $wb=self::rect($word['bbox']??null);
                $mx=($wb[0]+$wb[2])/2;$my=($wb[1]+$wb[3])/2;
                self::require($mx>=$box[0]&&$mx<=$box[2]&&$my>=$box[1]&&$my<=$box[3]);
                self::require($word['fully_contained']===self::contains($box,$wb));
                if(!$word['fully_contained'])$crossing[$n]=true;
                $seen[$n]=true;$previous=$n;
            }
        }
        self::ordered($xs,$cols);self::ordered($ys,$rows);
        self::require(count($seen)===$assigned);
        $outside=[];$ambiguous=[];$warned=[];
        foreach($table['outside_word_indices'] as $n){
            self::require(is_int($n)&&$n>=0&&$n<$words&&!isset($seen[$n],$outside[$n])&&!isset($seen[$n])&&!isset($outside[$n]));
            $outside[$n]=true;
        }
        foreach($table['warnings'] as $warning){
            self::require(is_array($warning));
            $n=$warning['word_index']??null;
            self::require(is_int($n)&&$n>=0&&$n<$words&&!isset($warned[$n])&&!isset($outside[$n]));
            $reason=$warning['reason']??null;
            if($reason==='WORD_BBOX_CROSSES_CELL')self::require(isset($crossing[$n]));
            elseif($reason==='AMBIGUOUS_WORD_CELL'){
                self::require(!isset($seen[$n])&&is_int($warning['matches']??null)&&$warning['matches']>=0&&$warning['matches']!==1);
                $ambiguous[$n]=true;
            }else self::require(false);
            $warned[$n]=true;
        }
        self::require(!array_diff_key($crossing,$warned)&&count($seen)+count($outside)+count($ambiguous)===$words);
        return ['logical_positions'=>$rows*$cols,'covered_positions'=>count($covered),
            'uncovered_positions'=>$rows*$cols-count($covered),'assigned_words'=>$assigned,
            'outside_words'=>count($outside),'ambiguous_words'=>count($ambiguous),
            'boundary_crossing_words'=>count($crossing),'state'=>'GEOMETRY_CONTRACT_VERIFIED_NOT_SEMANTIC_ADMISSION'];
    }
}
