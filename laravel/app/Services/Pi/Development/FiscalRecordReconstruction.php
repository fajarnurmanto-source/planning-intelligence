<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/** RDI receipt-bound fiscal candidate reconstruction. No inferred suffix,
 * cross-page ownership, OPD identity, column certification or fiscal admission.
 */
final class FiscalRecordReconstruction
{
    public function reconstruct(array $document, bool $amendment): array
    {
        $layout=$document['layout_candidates']??[];
        $sha=$document['source_sha256']??'';
        if (!preg_match('/\A[A-F0-9]{64}\z/D',$sha)
            || !in_array($layout['schema']??null,['PI_RDI_LAYOUT_CANDIDATES_V1','PI_RDI_LAYOUT_CANDIDATES_V2'],true)
            || ($layout['numeric_admission']??null)!==0
            || ($layout['production_admission']??null)!=='DENIED'
            || ($document['expected_pages']??null)!==($layout['pages']??null)
            || count($document['pages']??[])!==($layout['pages']??null)) {
            throw new RuntimeException('PI_RDI_FISCAL_INPUT_HOLD');
        }
        $records=[];$keys=[];$counts=[];$lastPage=0;
        foreach($layout['account_fragment_pages'] as $group){
            $page=$group['page'];
            if(!is_int($page)||$page<=$lastPage||$page>$layout['pages'])throw new RuntimeException('PI_RDI_FISCAL_PAGE_HOLD');
            $lastPage=$page;$lastLine=0;
            $sourcePage=$document['pages'][$page-1];
            if(($sourcePage['pdf_page']??null)!==$page)throw new RuntimeException('PI_RDI_FISCAL_LOCATOR_HOLD');
            $markers=[];
            foreach($sourcePage['markers'] as $m){$markers[$m['line']]=$m;}
            foreach($group['rows'] as $row){
                $line=$row['line'];$code=$row['code_fragment'];$sub=$row['subactivity_same_page'];
                if(!is_int($line)||$line<=$lastLine||($row['page']??null)!==$page
                    ||!preg_match('/\A\d(?:\.\d+){4}\.(?:\d{3}|\d{5})\z/D',$code)
                    ||!preg_match('/\A[A-F0-9]{64}\z/D',$row['line_sha256']??'')
                    ||($markers[$line]['line_sha256']??null)!==$row['line_sha256']
                    ||!is_array($row['money_tokens']??null))throw new RuntimeException('PI_RDI_FISCAL_FRAGMENT_HOLD:page='.$page.':line='.$line);
                $lastLine=$line;
                $reasons=[];$values=[];$full=strlen(substr(strrchr($code,'.'),1))===5;
                if(!$full)$reasons[]='SPLIT_CODE_NEEDS_CONTINUATION';
                if(($layout['schema']??null)==='PI_RDI_LAYOUT_CANDIDATES_V1')$reasons[]='LEGACY_SCOPE_REEXTRACTION_REQUIRED';
                if($sub===null||!preg_match('/\A\d+(?:\.\d+){5}\z/D',$sub))$reasons[]='SUBACTIVITY_CONTEXT_UNRESOLVED';
                else {
                    $nearest=null;
                    foreach($markers as $ml=>$m){
                        if($ml>=$line)break;
                        if($m['kind']==='SUBACTIVITY_MARKER'&&preg_match('/Sub\h*Kegiatan\h*:\h*(\d+(?:\.\d+){5})(?![\d.])/iu',$m['excerpt'],$hit))$nearest=$hit[1];
                    }
                    if($nearest!==$sub)$reasons[]='SUBACTIVITY_MARKER_NOT_CORROBORATED';
                }
                if(count($row['money_tokens'])!==($amendment?3:1))$reasons[]='COLUMN_TOKEN_COUNT_UNRESOLVED';
                else {
                    foreach($row['money_tokens'] as $token){
                        $v=$this->minorUnits($token);
                        if($v===null){$reasons[]='AMOUNT_FORMAT_OR_RANGE_HOLD';break;}
                        $values[]=$v;
                    }
                    if(count($values)===($amendment?3:1)){
                        if($values[0]<0||($amendment&&$values[1]<0))$reasons[]='NEGATIVE_ALLOCATION_HOLD';
                        if($amendment&&$values[1]-$values[0]!==$values[2])$reasons[]='POSITIONAL_DELTA_MISMATCH';
                    }
                }
                $id='p'.$page.'l'.$line;
                $key=$full&&$sub!==null&&preg_match('/\A\d+(?:\.\d+){5}\z/D',$sub)?$sub.'|'.$code:null;
                $records[$id]=['id'=>$id,'source_sha256'=>$sha,'page'=>$page,'line'=>$line,
                    'line_sha256'=>$row['line_sha256'],'subactivity_candidate'=>$sub,
                    'account_code_candidate'=>$full?$code:null,'code_fragment'=>$code,
                    'raw_money_tokens'=>$row['money_tokens'],'positional_minor_units'=>$values,
                    'column_semantics'=>'NOT_CERTIFIED','opd_identity'=>'UNRESOLVED',
                    'state'=>$reasons?'HOLD':'ROW_SHAPE_CANDIDATE','reasons'=>$reasons];
                if($key!==null)$keys[$key][]=$id;
            }
        }
        if(count($records)!==($layout['account_fragments']??null))throw new RuntimeException('PI_RDI_FISCAL_COUNT_HOLD');
        foreach($keys as $ids){
            if(count($ids)<2)continue;
            foreach($ids as $id){$records[$id]['state']='HOLD';$records[$id]['reasons'][]='REPEATED_SUBACTIVITY_ACCOUNT_IDENTITY';}
        }
        $eligible=0;
        foreach($records as $r){
            if($r['state']==='ROW_SHAPE_CANDIDATE')$eligible++;
            foreach($r['reasons'] as $reason)$counts[$reason]=($counts[$reason]??0)+1;
        }
        return ['schema'=>'PI_RDI_FISCAL_RECORD_CANDIDATES_V1','source_sha256'=>$sha,
            'fragment_count'=>count($records),'row_shape_candidates'=>$eligible,'held_fragments'=>count($records)-$eligible,
            'hold_reason_counts'=>$counts,'records'=>array_values($records),
            'full_record_reconstruction'=>'OPEN','cross_version_comparison'=>'BLOCKED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /**
     * Compare an explicitly selected contiguous component interval against
     * its immediately following literal subtotal, within one physical table.
     * Arithmetic equality is not proof of hierarchy or completeness.
     */
    public function reviewSubtotal(array $catalogue,string $table,int $first,int $last,int $column):array
    {
        (new DocumentEvidenceCatalogue)->search($catalogue,'integrity-check',1);
        if(!preg_match('/\Apdf#page=[1-9]\d{0,4}\/block=[1-9]\d{0,4}\z/D',$table)
            ||$first<1||$last<$first||$last-$first>199||$last>9999||$column<2||$column>200)
            throw new RuntimeException('PI_SUBTOTAL_SCOPE_HOLD');
        $out=['state'=>'SUBTOTAL_COMPONENT_REVIEW_REQUIRED','source_sha256'=>$catalogue['source_sha256'],
            'table_locator'=>$table,'selected_component_rows'=>[$first,$last],'column'=>$column,
            'components'=>[],'subtotal'=>null,'computed_minor_units'=>null,
            'difference_minor_units'=>null,'coverage'=>'EXPLICIT_SELECTED_INTERVAL_ONLY',
            'hierarchy_complete'=>'NOT_ESTABLISHED','unit_verified'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(($catalogue['coverage']['scope']??null)!=='UNIFIED_PDF_ENGINE'||!preg_match('/\A[A-F0-9]{64}\z/D',$catalogue['source_sha256']??''))
            return $out+['reason'=>'UNSUPPORTED_CATALOGUE_SCOPE'];
        foreach($catalogue['coverage']['table_holds']??[] as $hold)
            if(($hold['locator']??null)===$table)return $out+['reason'=>'TABLE_STRUCTURE_HOLD'];
        $rows=[];
        foreach($catalogue['records'] as $r){
            if(($r['metadata']['table_locator']??null)!==$table)continue;
            $row=$r['metadata']['row']??null;
            if(!is_int($row)||$row<$first||$row>$last+1)continue;
            if(isset($rows[$row])||$r['kind']!=='pdf_engine_table_row'
                ||$r['locator']!==$table.'/row='.$row||!is_array($r['metadata']['cells']??null)
                ||!is_array($r['metadata']['cell_anchors']??null))return $out+['reason'=>'ROW_SCOPE_CONFLICT'];
            $rows[$row]=$r;
        }
        $sum=0;$width=null;
        for($row=$first;$row<=$last+1;$row++){
            if(!isset($rows[$row]))return $out+['reason'=>'MISSING_PHYSICAL_ROW'];
            $r=$rows[$row];$cells=$r['metadata']['cells'];
            $width??=count($cells);
            if(count($cells)!==$width||!isset($cells[$column-1])||implode("\t",$cells)!==$r['text'])
                return $out+['reason'=>'ROW_STRUCTURE_CONFLICT'];
            // The selected numeric cell must be a literal single-cell anchor,
            // not a value copied into a merged or continuation position.
            $anchors=array_values(array_filter($r['metadata']['cell_anchors'],static fn($c)=>
                ($c['r']??null)===$row-1&&($c['c']??null)===$column-1&&($c['rs']??null)===1&&($c['cs']??null)===1));
            if(count($anchors)!==1||($anchors[0]['text']??null)!==$cells[$column-1])
                return $out+['reason'=>'AMOUNT_ANCHOR_HOLD'];
            $labels=array_filter(array_slice($cells,0,$column-1),static fn($v)=>trim($v)!=='');
            $labelIndex=array_key_last($labels);$label=$labelIndex===null?'':trim((string)$labels[$labelIndex]);
            // A vertically inherited label is not a subtotal or component
            // observed in this physical row. Horizontal merges are allowed
            // only when their same-row anchor stops before the amount column.
            if($labelIndex!==null){
                $labelAnchors=array_values(array_filter($r['metadata']['cell_anchors'],static fn($c)=>
                    ($c['r']??null)===$row-1&&($c['rs']??null)===1&&is_int($c['c']??null)&&is_int($c['cs']??null)
                    &&$c['cs']>=1&&$c['c']<=$labelIndex&&$c['c']+$c['cs']>$labelIndex
                    &&$c['c']+$c['cs']<=$column-1&&trim((string)($c['text']??''))===$label));
                if(count($labelAnchors)!==1)return $out+['reason'=>'LABEL_ANCHOR_HOLD'];
            }
            $total=preg_match('/\A(?:jumlah|subtotal|total)(?:\h+[\p{L}\p{N}][\p{L}\p{N}\h().\/-]{0,120})?\z/iuD',$label)===1;
            if($label===''||$total!==($row===$last+1))return $out+['reason'=>'EXPLICIT_TOTAL_BOUNDARY_HOLD'];
            $raw=trim($cells[$column-1]);$value=$this->minorUnits($raw);
            if($value===null)return $out+['reason'=>'LOCALE_OR_RANGE_HOLD'];
            $item=['locator'=>$r['locator'],'evidence_id'=>$r['evidence_id'],'label'=>$label,'raw'=>$cells[$column-1],'minor_units'=>$value];
            if($total){$out['subtotal']=$item;break;}
            // Each value is limited to 15 digits and there are at most 200
            // components, keeping exact arithmetic within signed 64-bit.
            $sum+=$value;$out['components'][]=$item;
        }
        $out['computed_minor_units']=$sum;
        $out['difference_minor_units']=$out['subtotal']['minor_units']-$sum;
        $out['state']=$out['difference_minor_units']===0?'SELECTED_SUBTOTAL_ARITHMETIC_MATCH_REVIEW_REQUIRED':'SELECTED_SUBTOTAL_ARITHMETIC_DIFFERENCE_REVIEW_REQUIRED';
        return $out;
    }

    private function minorUnits(string $token): ?int
    {
        if(!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$token))return null;
        $digits=str_replace(['-','.',','],'',$token);
        // Exact integer hundredths of rupiah; bound subtraction against overflow.
        if(strlen($digits)>15)return null;
        return (str_starts_with($token,'-')?-1:1)*(int)$digits;
    }
}
