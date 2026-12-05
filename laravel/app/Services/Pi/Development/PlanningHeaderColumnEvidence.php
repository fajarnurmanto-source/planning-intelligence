<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;

/** Conservative spatial candidates from immutable adaptive receipts, never numeric admission. */
final class PlanningHeaderColumnEvidence
{
    private function matches(string $pattern,string $text): array
    {
        preg_match_all($pattern,$text,$m,PREG_OFFSET_CAPTURE);
        return array_map(static fn($v)=>['text'=>$v[0],'start'=>mb_strlen(substr($text,0,$v[1]),'UTF-8'),'end'=>mb_strlen(substr($text,0,$v[1]),'UTF-8')+mb_strlen($v[0],'UTF-8')],$m[0]);
    }
    private function checked(array $line): string
    {
        if(($line['truncated']??true)!==false||strtoupper(hash('sha256',$line['text']))!==$line['sha256'])throw new RuntimeException('PI_RDI03C_LINE_HOLD');
        return $line['text'];
    }
    public function map(array $row): array
    {
        $years=[];$roles=[];$yearLine=null;$roleLine=null;$ambiguous=false;
        foreach($row['header_signals'] as $h){
            if($h['line']>=$row['line'])throw new RuntimeException('PI_RDI03C_HEADER_LOCATOR_HOLD');
            if($h['truncated'])continue;
            $text=$this->checked($h);
            $y=$this->matches('/(?<!\d)20(?:2[4-9]|30)(?!\d)/u',$text);
            $r=$this->matches('/\b(?:TARGET|PAGU)(?:\h+INDIKATIF(?:\h*\(Rp\))?)?\b/iu',$text);
            if(count($y)>=2){
                if($years&&array_column($years,'text')!==array_column($y,'text'))$ambiguous=true;
                $years=$y;$yearLine=$h['line'];
            }
            if(count($r)>=2){
                // Repeated, spatially separated labels only, not narrative captions.
                $spread=$r[count($r)-1]['start']-$r[0]['start'];
                if($spread>=40){$roles=$r;$roleLine=$h['line'];}
            }
        }
        $columns=[];$status='HEADER_HOLD';
        if(!$ambiguous&&$years&&$roles&&$yearLine<$roleLine&&count($roles)===2*count($years)){
            $ok=true;
            foreach($years as $i=>$y){
                $a=$roles[2*$i];$b=$roles[2*$i+1];
                if(strtoupper($a['text'])!=='TARGET'||!str_starts_with(strtoupper($b['text']),'PAGU')||$y['start']<$a['start']-15||$y['start']>$b['end']+15){$ok=false;break;}
                foreach([$a,$b] as $j=>$v)$columns[]=['year'=>(int)$y['text'],'role'=>$j?'PAGU':'TARGET','start'=>$v['start'],'end'=>$v['end']];
            }
            if($ok&&count(array_unique(array_column($years,'text')))===count($years))$status='PAIRED_YEAR_ROLE_CANDIDATE';
            else $columns=[];
        }
        $window=[];foreach($row['window'] as $w)$window[$w['line']]=$w;
        $mapped=[];$groups=[];$counts=[];
        foreach($row['token_rows'] as $tr){
            $w=$window[$tr['line']]??null;if(!$w)throw new RuntimeException('PI_RDI03C_TOKEN_LOCATOR_HOLD');
            if($w['truncated']){ $counts['TRUNCATED_LINE_HOLD']=($counts['TRUNCATED_LINE_HOLD']??0)+count($tr['tokens']);continue; }
            $raw=$this->checked($w);$shift=0;
            if($tr['offset_basis']==='AFTER_CODE'){
                if(!preg_match('/^\h*(?:\d{1,3}\.\h+)?'.preg_quote($row['code'],'/').'(?=\h|$)/u',$raw,$m))throw new RuntimeException('PI_RDI03C_CODE_HOLD');
                $shift=mb_strlen($m[0],'UTF-8');
            }elseif($tr['offset_basis']!=='FULL_LINE')throw new RuntimeException('PI_RDI03C_OFFSET_HOLD');
            $group=[];
            foreach($tr['tokens'] as $t){
                $x=$shift+$t['offset'];$len=mb_strlen($t['raw'],'UTF-8');
                if(mb_substr($raw,$x,$len,'UTF-8')!==$t['raw'])throw new RuntimeException('PI_RDI03C_TOKEN_DRIFT:page='.$row['page'].':anchor='.$row['line'].':line='.$tr['line'].':basis='.$tr['offset_basis'].':offset='.$x);
                $end=$x+$len;$hits=[];
                foreach($columns as $c){
                    // Right-aligned table cells: only near header right edge, no nearest-column guess.
                    if(abs($end-$c['end'])<=4)$hits[]=$c;
                }
                $hit=count($hits)===1?$hits[0]:null;
                $state=$hit?'COLUMN_POSITION_CANDIDATE':'COLUMN_HOLD';
                $counts[$state]=($counts[$state]??0)+1;
                $mapped[]=['line'=>$tr['line'],'raw'=>$t['raw'],'start'=>$x,'end'=>$end,'column'=>$hit,'state'=>$state,'numeric_value'=>null];
                $group[]=['raw'=>$t['raw'],'start'=>$x,'end'=>$end];
            }
            if(count($group)>=2){$key=hash('sha256',json_encode($group,JSON_THROW_ON_ERROR));$groups[$key][]=$tr['line'];}
        }
        $repeat=array_values(array_filter($groups,static fn($v)=>count($v)>1));
        return ['page'=>$row['page'],'line'=>$row['line'],'code'=>$row['code'],'page_sha256'=>$row['page_sha256'],'header_status'=>$status,'year_header_line'=>$yearLine,'role_header_line'=>$roleLine,'columns'=>$columns,'tokens'=>$mapped,'token_counts'=>$counts,'identical_positional_groups'=>$repeat,'boundary'=>$row['boundary'],'continuation_state'=>$row['boundary']==='PAGE_END'?'CROSS_PAGE_HOLD':($row['boundary']==='LIMIT_HOLD'?'LIMIT_HOLD':'NOT_ASSESSED'),'agency_identity'=>'UNRESOLVED','column_semantics'=>'NOT_CERTIFIED','numeric_comparison'=>'BLOCKED'];
    }
    public function build(array $doc): array
    {
        if(($doc['schema']??null)!=='PI_RDI03B_ADAPTIVE_TABLE_EVIDENCE_V1'||($doc['numeric_admission']??null)!==0||($doc['production_admission']??null)!=='DENIED'||count($doc['records'])!==$doc['occurrences'])throw new RuntimeException('PI_RDI03C_RECEIPT_HOLD');
        $records=[];$counts=[];$tokens=[];$samples=[];$seen=[];
        foreach($doc['records'] as $row){
            $key=$row['page'].':'.$row['line'];if(isset($seen[$key]))throw new RuntimeException('PI_RDI03C_DUPLICATE_HOLD');$seen[$key]=true;
            $r=$this->map($row);$records[]=$r;
            foreach([$r['header_status'],$r['continuation_state']] as $k)$counts[$k]=($counts[$k]??0)+1;
            if($r['identical_positional_groups'])$counts['IDENTICAL_GROUP_CANDIDATE']=($counts['IDENTICAL_GROUP_CANDIDATE']??0)+1;
            foreach($r['token_counts'] as $k=>$v)$tokens[$k]=($tokens[$k]??0)+$v;
            if(!isset($samples[$r['header_status']]))$samples[$r['header_status']]=$r;
        }
        return ['schema'=>'PI_RDI03C_HEADER_COLUMN_EVIDENCE_V1','source'=>$doc['source'],'source_sha256'=>$doc['source_sha256'],'occurrences'=>count($records),'counts'=>$counts,'token_counts'=>$tokens,'samples'=>$samples,'records'=>$records,'numeric_admission'=>0,'numeric_comparison'=>'BLOCKED','production_admission'=>'DENIED'];
    }

    /** Classify an explicitly evidenced vector header path; no positional hard-coded year.
     * Ancestor labels must be actual spanning rectangles. Values remain raw strings.
     */
    public function bindVectorCell(array $cell,array $headerPath,array $sourceWords):array
    {
        $index=[];
        foreach($sourceWords as $w){
            $id=$w['evidence_id']??null;
            if(!is_string($id)||isset($index[$id])||!is_string($w['text']??null)
                ||($w['text_sha256']??null)!==strtoupper(hash('sha256',$w['text'])))
                throw new RuntimeException('PI_VECTOR_SEMANTIC_WORD_HOLD');
            $index[$id]=$w;
        }
        $raw=$cell['text'];$col=$cell['column'];
        if($col!==$cell['column_end'])return ['state'=>'MERGED_VALUE_HOLD','raw'=>$raw,'numeric_value'=>null];
        $roles=[];$years=[];$units=[];$evidence=[];$labels=[];$yearBasis='EXPLICIT_HEADER_PATH';$fundingGroups=[];
        foreach($headerPath as $h){
            if($h['column']>$col||$h['column_end']<$col||!$h['word_ids'])continue;
            $tokens=[];
            foreach($h['word_ids'] as $id){
                if(!isset($index[$id]))throw new RuntimeException('PI_VECTOR_SEMANTIC_HEADER_HOLD');
                $tokens[]=$index[$id]['text'];$evidence[$id]=true;
            }
            $text=implode(' ',$tokens);
            if($text!==$h['text'])throw new RuntimeException('PI_VECTOR_SEMANTIC_HEADER_TEXT_HOLD');
            $label=mb_strtoupper(trim(preg_replace('/\s+/u',' ',$text)),'UTF-8');$labels[]=$label;
            if($label==='CAPAIAN KINERJA DAN KERANGKA PENDANAAN'&&$h['column']<$col&&$h['column_end']>=$col)$fundingGroups[]=$h;
            if($h['column']===$col&&$h['column_end']===$col){
                if(preg_match('/\APAGU(?: INDIKATIF)?(?:\s*\(RP\))?\z/uD',$label))$roles['PAGU_INDIKATIF']=true;
                elseif(preg_match('/\ATARGET(?:\s+20\d{2})?\z/uD',$label))$roles['TARGET']=true;
                elseif($label==='TARGET AKHIR PERIODE RENSTRA OPD')$roles['TARGET_AKHIR_RENSTRA']=true;
                elseif(preg_match('/\APRAKIRAAN CAPAIAN TARGET RENJA OPD TAHUN (20\d{2})\z/uD',$label,$m)){
                    $roles['PRAKIRAAN_CAPAIAN_TARGET']=true;$years[$m[1]]=true;
                }
                elseif(preg_match('/\AREALISASI(?: CAPAIAN RENJA OPD)?(?: (?:TAHUN )?20\d{2})?\z/uD',$label))$roles['REALISASI']=true;
                if(preg_match('/\(RP\)/u',$label))$units['IDR']=true;
                if(preg_match('/\A(?:TARGET|REALISASI(?: CAPAIAN RENJA OPD)?)(?: TAHUN)? (20\d{2})\z/uD',$label,$m))$years[$m[1]]=true;
            }
            if(preg_match('/\A(?:PRAKIRAAN MAJU RENCANA TAHUN |TAHUN )(20\d{2})\z/uD',$label,$m))$years[$m[1]]=true;
        }

        // This exact named funding group has one target year shared by its
        // target and pagu children. Require actual contained header rectangles,
        // a unique explicit target-year sibling, no other year-bearing child,
        // and no overlap/contradiction. Do not apply to arbitrary neighbor labels.
        if(!$years&&count($roles)===1&&isset($roles['PAGU_INDIKATIF'])&&count($fundingGroups)===1){
            $group=$fundingGroups[0];$target=[];$conflict=false;
            if(isset($group['box'])){
                foreach($headerPath as $h){
                    if($h['column']<$group['column']||$h['column_end']>$group['column_end']
                        ||!isset($h['box'])||$h['box'][1]<$group['box'][3]-0.5
                        ||$h['box'][0]<$group['box'][0]-0.5||$h['box'][2]>$group['box'][2]+0.5||!$h['word_ids'])continue;
                    $tokens=[];
                    foreach($h['word_ids'] as $id){
                        if(!isset($index[$id]))throw new RuntimeException('PI_VECTOR_SEMANTIC_HEADER_HOLD');
                        $tokens[]=$index[$id]['text'];
                    }
                    $text=implode(' ',$tokens);
                    if($text!==$h['text'])throw new RuntimeException('PI_VECTOR_SEMANTIC_HEADER_TEXT_HOLD');
                    $label=mb_strtoupper(trim(preg_replace('/\s+/u',' ',$text)),'UTF-8');
                    if($h['column']===$group['column']&&$h['column_end']===$h['column']
                        &&preg_match('/\ATARGET (20\d{2})\z/uD',$label,$m))$target[]=['year'=>$m[1],'header'=>$h,'label'=>$label];
                    elseif(preg_match('/(?<!\d)20\d{2}(?!\d)/u',$label))$conflict=true;
                }
                if(!$conflict&&count($target)===1&&$col===$group['column']+1){
                    $years[$target[0]['year']]=true;$yearBasis='NAMED_FUNDING_GROUP_UNIQUE_TARGET_YEAR';
                    $labels[]=$target[0]['label'];foreach($target[0]['header']['word_ids'] as $id)$evidence[$id]=true;
                }
            }
        }
        // Explicitly printed target quantity unit, not a guessed conversion.
        if(count($roles)===1&&(isset($roles['TARGET'])||isset($roles['REALISASI']))&&!$units
            &&preg_match('/\A\d+(?:,\d+)?\h+(Laporan|Dokumen|Paket|Orang|Orang\/bulan|Persen|%|Unit|Kegiatan)\z/iuD',$raw,$m)){
            $units[mb_strtoupper($m[1],'UTF-8')]=true;
        }
        $valueState=match(true){
            $raw===''&&empty($cell['word_ids'])=>'EXPLICIT_EMPTY_CELL',
            in_array(trim($raw),['-','–','—'],true)=>'DASH_MEANING_UNRESOLVED',
            preg_match('/\A-?0(?:,0+)?\z/D',$raw)===1=>'EXPLICIT_ZERO_LEXEME',
            $units&&preg_match('/\A0(?:,0+)?\h+(Laporan|Dokumen|Paket|Orang|Orang\/bulan|Persen|%|Unit|Kegiatan)\z/iuD',$raw)===1=>'EXPLICIT_ZERO_WITH_UNIT_LEXEME',
            default=>'NONEMPTY_RAW'
        };
        $role=count($roles)===1?array_key_first($roles):null;$year=count($years)===1?(int)array_key_first($years):null;
        $unit=count($units)===1?array_key_first($units):null;
        $state=$role!==null&&$year!==null&&$unit!==null&&$valueState!=='DASH_MEANING_UNRESOLVED'&&$valueState!=='EXPLICIT_EMPTY_CELL'
            ?'EXPLICIT_HEADER_CONTEXT_CANDIDATE':'CONTEXT_OR_VALUE_HOLD';
        if($state==='EXPLICIT_HEADER_CONTEXT_CANDIDATE'&&$unit==='IDR'&&!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$raw))$state='CONTEXT_OR_VALUE_HOLD';
        return ['state'=>$state,'raw'=>$raw,'value_state'=>$valueState,'role_candidate'=>$role,'year_candidate'=>$year,
            'unit_candidate'=>$unit,'year_evidence_basis'=>$year!==null?$yearBasis:null,'header_labels'=>$labels,'header_word_ids'=>array_keys($evidence),'numeric_value'=>null,
            'semantic_certification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }


    /** Actual vector header rectangles only; ambiguous overlaps are held, never synthesized. */
    public function vectorHeaderPath(array $page,array $grid,array $numbered):array
    {
        if(count($numbered)!==17||($grid['state']??null)!=='GRID_CANDIDATE')return [];
        $top=$numbered[0][1];$out=[];
        foreach($grid['rectangles'] as $rect){
            $b=$rect['box'];if($b[3]>$top+0.5||$b[1]<$top-100)continue;
            $starts=[];$ends=[];
            foreach($numbered as $i=>$n){if(abs($b[0]-$n[0])<0.5)$starts[]=$i+1;if(abs($b[2]-$n[2])<0.5)$ends[]=$i+1;}
            if(count($starts)!==1||count($ends)!==1||$starts[0]>$ends[0])continue;
            $words=[];
            foreach($page['words'] as $w){
                $a=$w['box'];
                if($a[0]>=$b[0]-0.25&&$a[1]>=$b[1]-0.25&&$a[2]<=$b[2]+0.25&&$a[3]<=$b[3]+0.25)$words[]=$w;
            }
            if(!$words)continue;
            // Sort by vertical line, then horizontal coordinate, as in existing vector engine.
            usort($words,static fn($a,$b)=>$a['box'][1]<=>$b['box'][1]?:$a['box'][0]<=>$b['box'][0]);
            $out[]=['column'=>$starts[0],'column_end'=>$ends[0],'text'=>implode(' ',array_column($words,'text')),
                'word_ids'=>array_column($words,'evidence_id'),'box'=>$b];
        }
        $seen=[];foreach($out as $h)foreach($h['word_ids'] as $id){if(isset($seen[$id]))return [];$seen[$id]=true;}
        return $out;
    }


    /** Explicit first-row header and same-row indicator only, for closed raster grids.
     * OCR strings remain candidates. No semantic claim about no-word cells.
     */
    public function bindRasterTable(array $table,array $inventory):array
    {
        $reconstructed=(new VisualDocumentEvidence)->reconstructGrid($inventory);
        if($reconstructed!==$table||$table['state']!=='POSITION_CANDIDATE')throw new RuntimeException('PI_RASTER_SEMANTIC_SOURCE_HOLD');
        $catalogue=(new DocumentEvidenceCatalogue)->fromInventory('RASTER-TABLE',$inventory);
        $words=$catalogue['records'];$header=[];$rows=[];
        $anchor=array_values(array_filter($table['cells'],static fn($c)=>$c['row']===1&&$c['column']===1&&$c['column_end']===1));
        if(count($anchor)!==1||mb_strtoupper(trim($anchor[0]['text']),'UTF-8')!=='INDIKATOR'||!$anchor[0]['word_ids'])
            return ['state'=>'HEADER_SCOPE_HOLD','relations'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $headerEnd=$anchor[0]['row_end']??1;
        foreach($table['cells'] as $c){
            $end=$c['row_end']??$c['row'];
            if($c['row']<=$headerEnd){
                if($end>$headerEnd)return ['state'=>'HEADER_SCOPE_HOLD','relations'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
                $header[]=$c;
            }else $rows[$c['row']][$c['column']]=$c;
        }
        $relations=[];
        foreach($rows as $n=>$row){
            $indicator=$row[1]??null;
            if(!$indicator||$indicator['column_end']!==1||($indicator['row_end']??$n)!==$n||!$indicator['word_ids']||!preg_match('/\p{L}/u',$indicator['text']))continue;
            foreach($row as $col=>$cell){
                if($col===1)continue;
                $r=$this->bindVectorCell($cell,$header,$words);
                if(($cell['row_end']??$n)!==$n||$cell['column_end']!==$col){
                    $r['state']='MERGED_VALUE_HOLD';$r['numeric_value']=null;
                }
                if(!$cell['word_ids']){$r['state']='OCR_NO_WORDS_REVIEW_REQUIRED';$r['value_state']='NO_OCR_WORDS_UNVERIFIED';}
                $relations[]=['row'=>$n,'column'=>$col,'indicator_raw'=>$indicator['text'],'indicator_word_ids'=>$indicator['word_ids'],
                    'value_word_ids'=>$cell['word_ids'],'source_sha256'=>$table['source_sha256'],'raster_sha256'=>$table['raster_sha256'],
                    'page'=>$table['page']]+$r;
            }
        }
        return ['state'=>'SEMANTIC_CANDIDATES_ONLY','relations'=>$relations,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

}
