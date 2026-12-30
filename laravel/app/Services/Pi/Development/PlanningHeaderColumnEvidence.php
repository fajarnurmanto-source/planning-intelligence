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


    /** Read explicit structured-table cells through existing acquisition engines.
     * No formula evaluation, style inference, merged-value propagation or inferred periods. */
    public function readStructuredTables(string $id,string $path,string $sha,bool $isolateHtmlTables=false):array
    {
        $format=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if(in_array($format,['html','htm'],true)){
            $acq=(new UniversalStructuredAcquisition)->acquire($id,$path,$sha,$isolateHtmlTables);
            $records=$acq['records'];$source=$acq['source_sha256'];$route=$acq['state'];$coverage=[];
        }elseif(in_array($format,['docx','xlsx','csv','tsv'],true)){
            $acq=(new DocumentEvidenceCatalogue)->read($id,$path,$sha);
            $records=$acq['records'];$source=$acq['source_sha256'];$route='CANDIDATE_ONLY';$coverage=$acq['coverage'];
        }else throw new RuntimeException('PI_STRUCTURED_SEMANTIC_FORMAT_HOLD');
        $base=['schema'=>'PI_STRUCTURED_SEMANTIC_V1','document_id'=>$id,'source_sha256'=>$source,
            'format'=>$format,'source_record_count'=>count($records),'numeric_admission'=>0,'production_admission'=>'DENIED',
            'semantic_accuracy'=>'NOT_ASSESSED','source_rights'=>'NOT_ASSESSED','acquisition_table_holds'=>$acq['table_holds']??[]];
        if($route!=='CANDIDATE_ONLY')return $base+['state'=>'ACQUISITION_HOLD','relations'=>[],'table_receipts'=>[],'unbound_source_records'=>count($records)];
        $groups=[];$seen=[];$ids=[];$unbound=0;
        foreach($records as $rec){
            $loc=$rec['locator'];$text=$rec['text'];$eid=$rec['evidence_id'];
            if(isset($seen[$loc])||$eid!==strtoupper(hash('sha256',$source."\0".$loc))||$rec['text_sha256']!==strtoupper(hash('sha256',$text))
                ||$rec['source_sha256']!==$source||$rec['document_id']!==$id)
                throw new RuntimeException('PI_STRUCTURED_SEMANTIC_SOURCE_HOLD');
            $seen[$loc]=true;$ids[$eid]=$rec;$m=$rec['metadata']??[];$g=null;$unsafe=false;
            if(in_array($format,['csv','tsv'],true)){
                $g='delimited';$row=$m['row'];$col=$m['column'];$ce=$col;$re=$row;
            }elseif(in_array($format,['html','htm'],true)){
                $g=$m['table_locator'];$row=$m['row_start'];$re=$m['row_end'];$col=$m['column_start'];$ce=$m['column_end'];
            }elseif($format==='docx'&&$rec['kind']==='table_cell'){
                $g=$m['table_locator'];$row=$m['row'];$re=$row;$col=$m['column_start'];$ce=$m['column_end'];
                $unsafe=($m['vertical_merge']??'none')!=='none'||($m['nested_table_count']??0)>0;
            }elseif($format==='xlsx'){
                $g=$m['sheet'];$sheet=$coverage['sheets'][$g]??null;
                if(!$sheet||!preg_match('/\A([A-Z]{1,3})([1-9]\d{0,6})\z/D',$m['cell'],$z))
                    throw new RuntimeException('PI_STRUCTURED_SEMANTIC_COORDINATE_HOLD');
                $row=(int)$z[2];$re=$row;$col=0;foreach(str_split($z[1]) as $l)$col=$col*26+ord($l)-64;$ce=$col;
                // Merged spreadsheets retain structural evidence but are not flattened.
                $unsafe=($sheet['merged_range_count']??0)>0||$sheet['visibility']!=='visible'||$m['formula_present']||$m['storage_type']==='e';
            }
            if($g===null){$unbound++;continue;}
            if(!is_string($g)||!is_int($row)||!is_int($re)||!is_int($col)||!is_int($ce)||$row<1||$re<$row||$col<1||$ce<$col)
                throw new RuntimeException('PI_STRUCTURED_SEMANTIC_COORDINATE_HOLD');
            $groups[$g][]=['row'=>$row,'row_end'=>$re,'column'=>$col,'column_end'=>$ce,'text'=>$text,
                'word_ids'=>[$eid],'locator'=>$loc,'unsafe'=>$unsafe,'kind'=>$rec['kind']];
        }
        $relations=[];$receipts=[];$allocated=0;
        foreach($groups as $name=>$cells){
            $occupied=[];$unsafe=false;$header=[];$rows=[];$headerEnd=1;$anchor=null;$slots=0;
            foreach($cells as $c){
                $unsafe=$unsafe||$c['unsafe'];
                $area=($c['row_end']-$c['row']+1)*($c['column_end']-$c['column']+1);
                if(($slots+=$area)>250000)throw new RuntimeException('PI_STRUCTURED_SEMANTIC_LIMIT_HOLD');
                for($y=$c['row'];$y<=$c['row_end'];$y++)for($x=$c['column'];$x<=$c['column_end'];$x++){
                    $key=$y.':'.$x;if(isset($occupied[$key]))$unsafe=true;$occupied[$key]=true;
                }
                if($c['row']===1&&$c['column']===1&&$c['column_end']===1&&mb_strtoupper(trim($c['text']),'UTF-8')==='INDIKATOR'){
                    $anchor=$c;$headerEnd=$c['row_end'];
                }
            }
            if(!$unsafe&&($explicit=$this->bindProvincialPeriodRows($cells,$ids)??$this->bindExplicitUnitRows($cells,$ids))!==null){
                foreach($explicit['relations'] as $relation)$relations[]=['table'=>(string)$name]+$relation;
                $allocated+=$explicit['used'];
                $receipts[]=['table'=>(string)$name,'state'=>$explicit['relations']?'RELATIONS_CANDIDATE_ONLY':'NO_RELATIONS_HOLD',
                    'source_cells'=>count($cells),'relation_count'=>count($explicit['relations']),'referenced_source_cells'=>$explicit['used']];
                continue;
            }
            if($unsafe||$anchor===null){
                $receipts[]=['table'=>(string)$name,'state'=>$unsafe?'STRUCTURE_OR_FORMULA_HOLD':'HEADER_SCOPE_HOLD','source_cells'=>count($cells),'relation_count'=>0];
                continue;
            }
            foreach($cells as $c){
                if($c['row']<=$headerEnd){if($c['row_end']>$headerEnd)$unsafe=true;$header[]=$c;}
                else $rows[$c['row']][$c['column']]=$c;
            }
            if($unsafe){$receipts[]=['table'=>(string)$name,'state'=>'HEADER_SPAN_HOLD','source_cells'=>count($cells),'relation_count'=>0];continue;}
            $tableCount=0;$tableIds=[];$words=array_values(array_intersect_key($ids,array_fill_keys(array_merge(...array_column($cells,'word_ids')),true)));
            foreach($rows as $n=>$row){
                $indicator=$row[1]??null;
                if(!$indicator||$indicator['row_end']!==$n||$indicator['column_end']!==1||!preg_match('/\p{L}/u',$indicator['text']))continue;
                foreach($row as $col=>$cell){
                    if($col===1)continue;
                    $r=$this->bindVectorCell($cell,$header,$words);
                    if($cell['text']===''){$r['state']='CONTEXT_OR_VALUE_HOLD';$r['value_state']='EXPLICIT_EMPTY_CELL';}
                    if($cell['row_end']!==$n||$cell['column_end']!==$col){$r['state']='MERGED_VALUE_HOLD';}
                    $r['numeric_value']=null;
                    $relations[]=['table'=>(string)$name,'indicator_locator'=>$indicator['locator'],'indicator_raw'=>$indicator['text'],
                        'value_locator'=>$cell['locator'],'value_evidence_id'=>$cell['word_ids'][0],
                        'indicator_evidence_id'=>$indicator['word_ids'][0],'indicator_header_evidence_id'=>$anchor['word_ids'][0]]+$r;
                    $tableIds[$anchor['word_ids'][0]]=true;$tableIds[$indicator['word_ids'][0]]=true;$tableIds[$cell['word_ids'][0]]=true;
                    foreach($r['header_word_ids']??[] as $eid)$tableIds[$eid]=true;
                    $tableCount++;
                }
            }
            $allocated+=count($tableIds);
            $receipts[]=['table'=>(string)$name,'state'=>$tableCount?'RELATIONS_CANDIDATE_ONLY':'NO_RELATIONS_HOLD',
                'source_cells'=>count($cells),'relation_count'=>$tableCount,'referenced_source_cells'=>count($tableIds)];
        }
        if($allocated>count($records))throw new RuntimeException('PI_STRUCTURED_SEMANTIC_DENOMINATOR_HOLD');
        return $base+['state'=>$relations?'SEMANTIC_CANDIDATES_ONLY':'NO_RELATIONS_HOLD','relations'=>$relations,
            'table_receipts'=>$receipts,'unbound_source_records'=>count($records)-$allocated,'referenced_source_records'=>$allocated];
    }


    /** Bind target parent and explicit Satuan/Jumlah descendants in the same row.
     * Year remains unresolved unless explicitly on the header. */
    public function bindTargetPairs(array $view,array $base):array
    {
        $profile=$view['profile']??'GRID_CLEANED_DEFAULT';
        if(!in_array($profile,['GRID_CLEANED_DEFAULT','ORIGINAL_GRAYSCALE'],true)
            ||($view['state']??null)!=='ALTERNATE_CANDIDATES_ONLY'||$view['source_sha256']!==$base['source_sha256']
            ||$view['page']!==$base['page']||$view['input_sha256']!==($profile==='ORIGINAL_GRAYSCALE'?$base['raster_sha256']:$base['ocr_input_raster_sha256']))
            throw new RuntimeException('PI_TARGET_PAIR_VIEW_HOLD');
        $cells=$view['cells'];$norm=static fn($v)=>mb_strtoupper(trim(preg_replace('/\s+/u',' ',$v)),'UTF-8');
        $label=static function(array $c,string $wanted)use($norm):?array{
            // Limited OCR confusable in a closed header vocabulary. Never
            // applies to numbers, arbitrary prose, or an inferred column.
            $clean=static fn($v)=>trim($norm($v)," |[]");
            $exact=[];$alias=[];
            foreach([[$c['text'],$c['word_ids']],[$c['whole_page_text'],$c['whole_page_word_ids']]] as [$raw,$ids]){
                if(!$ids)continue;
                $key=$clean($raw);
                if($key===$wanted)$exact[]=['raw'=>$raw,'ids'=>$ids];
                elseif($wanted==='JUMLAH'&&$key==='JUMIAH')$alias[]=['raw'=>$raw,'ids'=>$ids];
            }
            if($exact)return ['state'=>'EXACT_HEADER_LEXEME','evidence'=>$exact];
            if($alias)return ['state'=>'BOUNDED_OCR_I_L_CONFUSABLE_HEADER_CANDIDATE','evidence'=>$alias];
            return null;
        };
        $pairs=[];
        foreach($cells as $p){
$ph=$label($p,'TARGET');if($ph===null)continue;
            foreach($cells as $u)foreach($cells as $j){
$uh=$label($u,'SATUAN');$jh=$label($j,'JUMLAH');if($uh===null||$jh===null)continue;
                if($u['row']!==$j['row']||$u['row']!==$p['row_end']+1||$u['column']!==$p['column']
                    ||$j['column_end']!==$p['column_end']||$u['column_end']+1!==$j['column'])continue;
                $pairs[]=[$p,$u,$j,$ph,$uh,$jh];
            }
        }
        if(count($pairs)!==1)return ['state'=>'HEADER_BINDING_HOLD','pairs'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
        [$p,$u,$j,$ph,$uh,$jh]=$pairs[0];$start=max($u['row_end'],$j['row_end'])+1;$numberBand=null;
        $band=array_values(array_filter($cells,static fn($c)=>$c['row']===$start));
        usort($band,static fn($a,$b)=>$a['column']<=>$b['column']);
        $parentBand=array_values(array_filter($band,static fn($c)=>$c['column']===$p['column']&&$c['column_end']===$p['column_end']));
        if(count($parentBand)===1&&count($band)>=3){
            // Numbering row is structurally distinct: full parent span plus
            // at least three successive numbered header markers in sibling cells.
            $markers=[];$sequence=1;
            foreach($band as $c){
                if($c['column']>=$p['column'])break;
                $matched=false;
                foreach([[$c['text'],$c['word_ids']],[$c['whole_page_text'],$c['whole_page_word_ids']]] as [$raw,$ids]){
                    $clean=trim($raw," |");
                    if($ids&&preg_match('/\A[\(\{\[]?([1-9]\d?)[\)\}\]]?\z/D',$clean,$m)
                        &&(int)$m[1]===$sequence&&preg_match('/[\(\{\[\)\}\]]/D',$clean)){
                        $markers[]=['raw'=>$raw,'word_ids'=>$ids];$matched=true;break;
                    }
                }
                if(!$matched)break;
                $sequence++;
            }
            if(count($markers)>=3){
                $numberBand=['row'=>$start,'state'=>'STRUCTURAL_NUMBERING_BAND_CANDIDATE','marker_evidence'=>$markers,
                    'parent_raw'=>$parentBand[0]['text'],'parent_word_ids'=>$parentBand[0]['word_ids']];
                $start=$parentBand[0]['row_end']+1;
            }
        }
        // A merged band spanning the unit/quantity parent cannot be a
        // physical data row. If its numbering text is not independently
        // recognized, keep its identity unresolved rather than shift ordinals.
        // Preserve historical default replay; the explicit alternate view holds.
        if($profile==='ORIGINAL_GRAYSCALE'&&count($parentBand)===1&&$numberBand===null)
            return ['state'=>'NUMBERING_BAND_REVIEW_HOLD','pairs'=>[],
                'header_binding'=>['target'=>$ph,'unit'=>$uh,'quantity'=>$jh],
                'unresolved_physical_row'=>$start,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $out=[];
        for($r=$start;$r<=$base['rows'];$r++){
            $find=static fn($header)=>array_values(array_filter($cells,static fn($c)=>$c['row']===$r&&$c['row_end']===$r
                &&$c['column']===$header['column']&&$c['column_end']===$header['column_end']));
            $uc=$find($u);$jc=$find($j);
            if(count($uc)!==1||count($jc)!==1){$out[]=['row'=>$r,'state'=>'ROW_STRUCTURE_HOLD'];continue;}
            $a=$uc[0];$b=$jc[0];
            // Use both independently observed strings; do not choose conflicting
            // syntactically valid numbers by confidence, expected value or arithmetic.
            $pick=static function(array $c,string $pattern)use($norm):array{
                $seen=[];
                foreach([[$c['text'],$c['word_ids'],'CELL'],[$c['whole_page_text'],$c['whole_page_word_ids'],'WHOLE_PAGE']] as [$raw,$ids,$mode]){
                    if(!$ids)continue;
                    $clean=trim($raw," |[]");
                    if(preg_match($pattern,$clean)){
                        $key=$norm($clean);$seen[$key]=isset($seen[$key])?
                            ['raw'=>$seen[$key]['raw'],'ids'=>array_values(array_unique(array_merge($seen[$key]['ids'],$ids))),'mode'=>'AGREEMENT']:
                            ['raw'=>$clean,'ids'=>$ids,'mode'=>$mode];
                    }
                }
                return count($seen)===1?array_values($seen)[0]:['raw'=>null,'ids'=>[],'mode'=>count($seen)>1?'CONFLICT_HOLD':'NO_VALID_VIEW_HOLD'];
            };
            $unit=$pick($a,'/\A(?:PERSEN|INDEKS|UNIT|LAPORAN|DOKUMEN|PAKET|ORANG|KEGIATAN|%)\z/iuD');
            $value=$pick($b,'/\A-?\d+(?:[.,]\d+)?\z/D');
            $ok=$unit['ids']&&$value['ids'];
            $out[]=['row'=>$r,'state'=>$ok?'TARGET_POSITION_CANDIDATE':'UNIT_OR_VALUE_HOLD','unit_raw'=>$unit['raw'],'raw'=>$value['raw'],'unit_view'=>$unit['mode'],'value_view'=>$value['mode'],
                'unit_word_ids'=>$unit['ids'],'value_word_ids'=>$value['ids'],'header_word_ids'=>array_values(array_unique(array_merge($p['word_ids'],$u['word_ids'],$j['word_ids'],$p['whole_page_word_ids'],$u['whole_page_word_ids'],$j['whole_page_word_ids']))),
                'year_candidate'=>null,'indicator_binding'=>'NOT_ASSESSED','numeric_value'=>null];
        }
        return ['state'=>'TARGET_PAIRS_CANDIDATE_ONLY','pairs'=>$out,'header_binding'=>['target'=>$ph,'unit'=>$uh,'quantity'=>$jh],'numbering_band'=>$numberBand,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }



    /** Provincial indicator series with explicit two-row period groups.
     * National descriptor is separate evidence, never a fallback identifier.
     * Baseline without a printed year remains HOLD. No conversion/comparison. */
    private function bindProvincialPeriodRows(array $cells,array $ids):?array
    {
        $norm=static fn(string $x):string=>mb_strtoupper(trim(preg_replace('/\s+/u',' ',$x)),'UTF-8');
        $top=[];$child=[];$rows=[];$named=[];$years=[];
        foreach($cells as $c){
            if($c['row']===1){
                $top[$c['column']]=$c;$label=$norm($c['text']);
                if(in_array($label,['KODE INDIKATOR','NAMA INDIKATOR NASIONAL','NAMA INDIKATOR PROVINSI','SATUAN','BASELINE'],true)){
                    if(isset($named[$label])||$c['row_end']!==2||$c['column_end']!==$c['column'])return null;
                    $named[$label]=$c;
                }elseif(preg_match('/\A(?:19|20)\d{2}\z/D',$label)){
                    if(isset($years[$label])||$c['row_end']!==1||$c['column_end']!==$c['column']+1)return null;
                    $years[$label]=$c;
                }
            }elseif($c['row']===2)$child[$c['column']]=$c;
            else $rows[$c['row']][$c['column']]=$c;
        }
        foreach(['KODE INDIKATOR','NAMA INDIKATOR NASIONAL','NAMA INDIKATOR PROVINSI','SATUAN','BASELINE'] as $key)
            if(!isset($named[$key]))return null;
        if(!$years||count($years)>30)return null;
        $roles=[];$usedChild=[];
        foreach($years as $year=>$p){
            $seen=[];
            for($col=$p['column'];$col<=$p['column_end'];$col++){
                $h=$child[$col]??null;
                if(!$h||$h['row_end']!==2||$h['column_end']!==$col)return null;
                $role=$norm($h['text']);
                if(!in_array($role,['TARGET','REALISASI'],true)||isset($seen[$role]))return null;
                $seen[$role]=true;$usedChild[$col]=true;
                $roles[$col]=['role'=>$role,'year'=>(int)$year,'headers'=>array_merge($p['word_ids'],$h['word_ids'])];
            }
        }
        if(count($child)!==count($usedChild))return null;
        $b=$named['BASELINE'];$roles[$b['column']]=['role'=>'BASELINE','year'=>null,'headers'=>$b['word_ids']];
        ksort($roles);
        $relations=[];$used=[];
        $valid=static fn(?array $c,int $row):bool=>$c!==null&&$c['row']===$row&&$c['row_end']===$row&&$c['column_end']===$c['column']&&!PdfCoordinateEvidence::encodingSignals($c['text']);
        $codeHeader=$named['KODE INDIKATOR'];$nationalHeader=$named['NAMA INDIKATOR NASIONAL'];$provHeader=$named['NAMA INDIKATOR PROVINSI'];$unitHeader=$named['SATUAN'];
        foreach($rows as $n=>$row){
            $code=$row[$codeHeader['column']]??null;$national=$row[$nationalHeader['column']]??null;
            $prov=$row[$provHeader['column']]??null;$unit=$row[$unitHeader['column']]??null;
            $identity=$valid($code,$n)&&$valid($prov,$n)&&$valid($national,$n)
                &&preg_match('/\A\d+(?:\.\d+){2,5}(?:\.\([a-z]\))?\*?\z/iuD',trim($code['text']))===1
                &&preg_match('/\p{L}/u',$prov['text'])===1;
            $u=$valid($unit,$n)?trim($unit['text']):'';
            $unitOk=$u!==''&&!in_array($norm($u),['-','–','—','NA','N/A','PM'],true);
            foreach($roles as $col=>$role){
                $v=$row[$col]??null;
                if($v===null)continue; // Missing physical cell is not blank.
                $raw=$v['text'];$trim=trim($raw);
                $valueState=match(true){
                    $raw==='' => 'EXPLICIT_EMPTY_CELL',
                    in_array($trim,['-','–','—'],true) => 'DASH_MEANING_UNRESOLVED',
                    in_array($norm($trim),['NA','N/A','PM'],true) => 'SOURCE_MARKER_MEANING_UNRESOLVED',
                    preg_match('/\A-?0(?:[.,]0+)?\z/D',$trim)===1 => 'EXPLICIT_ZERO_LEXEME',
                    default => 'NONEMPTY_RAW'
                };
                // Retain punctuation exactly. This only recognizes a numeric-like
                // lexeme; a locale, scale or arithmetic value is not established.
                $lexical=preg_match('/\A-?\d+(?:[.,]\d+)*\z/D',$trim)===1;
                $ok=$identity&&$unitOk&&$valid($v,$n)&&$lexical&&$role['year']!==null;
                $headerIds=array_values(array_unique(array_merge($role['headers'],$codeHeader['word_ids'],$nationalHeader['word_ids'],$provHeader['word_ids'],$unitHeader['word_ids'])));
                $ev=array_values(array_unique(array_merge($headerIds,$code['word_ids']??[],$national['word_ids']??[],$prov['word_ids']??[],$unit['word_ids']??[],$v['word_ids'])));
                foreach($ev as $eid){if(!isset($ids[$eid]))throw new RuntimeException('PI_PROVINCIAL_ROW_EVIDENCE_HOLD');$used[$eid]=true;}
                $relations[]=['indicator_scope'=>'PROVINCIAL_EXPLICIT_COLUMN','indicator_code_raw'=>$code['text']??null,
                    'indicator_code_evidence_id'=>$code['word_ids'][0]??null,
                    'national_indicator_raw'=>$national['text']??null,'national_indicator_evidence_id'=>$national['word_ids'][0]??null,
                    'indicator_equivalence'=>'NOT_ASSESSED',
                    'indicator_locator'=>$prov['locator']??null,'indicator_raw'=>$prov['text']??null,'indicator_evidence_id'=>$prov['word_ids'][0]??null,
                    'value_locator'=>$v['locator'],'value_evidence_id'=>$v['word_ids'][0],
                    'unit_evidence_id'=>$unit['word_ids'][0]??null,'unit_header_evidence_id'=>$unitHeader['word_ids'][0],
                    'indicator_header_evidence_id'=>$provHeader['word_ids'][0],'header_word_ids'=>$headerIds,
                    'role_candidate'=>$role['role'],'year_candidate'=>$role['year'],'unit_candidate'=>$identity&&$unitOk?$norm($u):null,'unit_raw'=>$unit['text']??null,
                    'raw'=>$raw,'value_state'=>$valueState,'state'=>$ok?'EXPLICIT_HEADER_CONTEXT_CANDIDATE':'CONTEXT_OR_VALUE_HOLD',
                    'numeric_value'=>null,'semantic_certification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
            }
        }
        return ['relations'=>$relations,'used'=>count($used)];
    }

    /** A separate unit column and explicit year-bearing role headers.
     * Exact printed strings only; no conversion or semantic certification. */
    private function bindExplicitUnitRows(array $cells,array $ids):?array
    {
        $header=array_values(array_filter($cells,static fn($c)=>$c['row']===1&&$c['row_end']===1&&$c['column']===$c['column_end']));
        $norm=static fn($x)=>mb_strtoupper(trim(preg_replace('/\s+/u',' ',$x)),'UTF-8');
        $indicator=[];$unit=[];$roles=[];
        foreach($header as $c){
            $label=$norm($c['text']);
            if(in_array($label,['INDIKATOR','INDIKATOR KINERJA'],true))$indicator[]=$c;
            if($label==='SATUAN')$unit[]=$c;
            if(preg_match('/\A(BASELINE|TARGET|REALISASI) (?:TAHUN )?(20\d{2})\z/D',$label,$m))
                $roles[]=['header'=>$c,'role'=>$m[1],'year'=>(int)$m[2]];
            elseif(preg_match('/\APAGU (20\d{2}) \(RP\)\z/D',$label,$m))
                $roles[]=['header'=>$c,'role'=>'PAGU','year'=>(int)$m[1]];
        }
        if(count($indicator)!==1||count($unit)>1||!$roles)return null;
        if(!$unit&&$indicator[0]['column']===1)return null; // Keep existing combined-value route for first-column indicator tables.
        $ic=$indicator[0];$uc=$unit[0]??null;$rows=[];$relations=[];$used=[];
        foreach($cells as $c)if($c['row']>1)$rows[$c['row']][$c['column']]=$c;
        foreach($rows as $row=>$r){
            $i=$r[$ic['column']]??null;$u=$uc===null?null:($r[$uc['column']]??null);
            foreach($roles as $role){
                $h=$role['header'];$v=$r[$h['column']]??null;
                if(!$v)continue; // Missing physical cell is not an explicit blank.
                $ok=$i!==null;
                foreach($uc===null?[$i,$v]:[$i,$u,$v] as $c)if(!$c||$c['row_end']!==$row||$c['column_end']!==$c['column'])$ok=false;
                $ok=$ok&&preg_match('/\p{L}/u',$i['text']??'')&&($uc===null||trim($u['text']??'')!=='');
                $raw=$v['text'];$state=match(true){
                    $raw==='' => 'EXPLICIT_EMPTY_CELL',
                    trim($raw)==='-' => 'DASH_MEANING_UNRESOLVED',
                    preg_match('/\A-?0(?:[.,]0+)?\z/D',$raw)===1 => 'EXPLICIT_ZERO_LEXEME',
                    default => 'NONEMPTY_RAW'
                };
                $inlinePercent=$uc===null&&preg_match('/\A-?\d+(?:[.,]\d+)*\h*%\z/uD',$raw)===1;
                $lexical=$inlinePercent||($uc!==null&&preg_match('/\A-?\d+(?:[.,]\d+)*\z/D',$raw)===1);
                $unitRaw=$uc===null?($inlinePercent?'%':null):($u['text']??null);
                if($role['role']==='PAGU'){$unitRaw='Rp';$lexical=preg_match('/\A\d+(?:[.,]\d+)*\z/D',$raw)===1;}
                $ev=array_values(array_unique(array_merge($ic['word_ids'],$uc['word_ids']??[],$h['word_ids'],$i['word_ids']??[],$u['word_ids']??[],$v['word_ids'])));
                foreach($ev as $eid){if(!isset($ids[$eid]))throw new RuntimeException('PI_UNIT_ROW_EVIDENCE_HOLD');$used[$eid]=true;}
                $relations[]=['indicator_locator'=>$i['locator']??null,'indicator_raw'=>$i['text']??null,
                    'value_locator'=>$v['locator'],'value_evidence_id'=>$v['word_ids'][0],
                    'indicator_evidence_id'=>$i['word_ids'][0]??null,'unit_evidence_id'=>$role['role']==='PAGU'?$h['word_ids'][0]:($inlinePercent?$v['word_ids'][0]:($u['word_ids'][0]??null)),
                    'unit_header_evidence_id'=>$uc['word_ids'][0]??null,'indicator_header_evidence_id'=>$ic['word_ids'][0],
                    'header_word_ids'=>$h['word_ids'],'role_candidate'=>$role['role'],'year_candidate'=>$role['year'],
                    'unit_candidate'=>$ok&&$unitRaw!==null?$norm($unitRaw):null,'unit_raw'=>$unitRaw,'raw'=>$raw,'value_state'=>$state,
                    'state'=>$ok&&$lexical?'EXPLICIT_HEADER_CONTEXT_CANDIDATE':'CONTEXT_OR_VALUE_HOLD',
                    'numeric_value'=>null,'semantic_certification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
            }
        }
        return ['relations'=>$relations,'used'=>count($used)];
    }


    /** Explicit scoped workbook planning header, not an interpretation of the entire sheet.
     * Formulas and merged/conflicted data cells are held individually. The legacy
     * whole-sheet semantic route retains its stricter exclusion rules. */
    public function readWorkbookPlanTargets(string $id,string $path,string $sha):array
    {
        if(strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='xlsx')throw new RuntimeException('PI_PLAN_WORKBOOK_FORMAT_HOLD');
        $c=(new DocumentEvidenceCatalogue)->read($id,$path,$sha);
        $base=['schema'=>'PI_WORKBOOK_PLAN_TARGETS_V1','source_sha256'=>$c['source_sha256'],'document_id'=>$id,
            'source_record_count'=>count($c['records']),'scope'=>'EXPLICIT_MERGED_PLAN_HEADER_TARGET_ONLY',
            'numeric_admission'=>0,'production_admission'=>'DENIED','source_rights'=>'NOT_ASSESSED'];
        $sheets=[];$norm=static fn($x)=>mb_strtoupper(trim(preg_replace('/\s+/u',' ',$x)),'UTF-8');
        foreach($c['records'] as $v){
            $m=$v['metadata'];
            if(!preg_match('/\A([A-Z]{1,3})([1-9]\d{0,6})\z/D',$m['cell'],$match)
                ||$v['source_sha256']!==$c['source_sha256']||$v['document_id']!==$id
                ||$v['evidence_id']!==strtoupper(hash('sha256',$c['source_sha256']."\0".$v['locator']))
                ||$v['text_sha256']!==strtoupper(hash('sha256',$v['text'])))
                throw new RuntimeException('PI_PLAN_WORKBOOK_RECORD_HOLD');
            $col=0;foreach(str_split($match[1]) as $l)$col=$col*26+ord($l)-64;
            $row=(int)$match[2];$sheets[$m['sheet']][$row][$col]=$v;
        }
        $relations=[];$receipts=[];
        foreach($sheets as $name=>$rows){
            $sheet=$c['coverage']['sheets'][$name];$merges=$sheet['merged_ranges'];
            if($sheet['visibility']!=='visible'){$receipts[]=['sheet'=>$name,'state'=>'HIDDEN_SHEET_HOLD'];continue;}
            $usable=static fn($v)=>$v!==null&&!$v['metadata']['formula_present']&&$v['metadata']['storage_type']!=='e';
            $span=static function($row,$col)use($merges){
                foreach($merges as $m)if($row>=$m['row_start']&&$row<=$m['row_end']&&$col>=$m['column_start']&&$col<=$m['column_end'])return $m;
                return null;
            };
            $anchors=[];
            foreach($rows as $r=>$cells){
                if($r>50)continue; // Bounded explicit top header search.
                foreach($cells as $col=>$parent){
                    if(!$usable($parent)||!preg_match('/\ARENCANA (20\d{2})\z/D',$norm($parent['text']),$y))continue;
                    $p=$span($r,$col);
                    if(!$p||$p['row_start']!==$r||$p['row_end']!==$r||$p['column_start']!==$col
                        ||$p['column_end']<=$col||$p['state']!=='EXPLICIT_MERGE_CANDIDATE')continue;
                    $target=[];$indicator=[];
                    foreach($rows[$r+1]??[] as $k=>$v){
                        if($k>=$p['column_start']&&$k<=$p['column_end']&&$usable($v)&&$norm($v['text'])==='TARGET CAPAIAN KINERJA'&&!$span($r+1,$k))
                            $target[]=[$k,$v];
                    }
                    foreach($cells as $k=>$v){
                        if($k>=$p['column_start']||!$usable($v)||!in_array($norm($v['text']),['INDIKATOR KINERJA PROGRAM/KEGIATAN','INDIKATOR KINERJA'],true))continue;
                        $i=$span($r,$k);
                        if($i&&$i['row_start']===$r&&$i['row_end']===$r+1&&$i['column_start']===$k&&$i['column_end']===$k&&$i['state']==='EXPLICIT_MERGE_CANDIDATE')
                            $indicator[]=[$k,$v];
                    }
                    if(count($target)===1&&count($indicator)===1)$anchors[]=['row'=>$r,'year'=>(int)$y[1],'parent'=>$parent,
                        'indicator'=>$indicator[0],'target'=>$target[0]];
                }
            }
            if(count($anchors)!==1){$receipts[]=['sheet'=>$name,'state'=>'UNIQUE_PLAN_HEADER_HOLD'];continue;}
            $h=$anchors[0];[$ic,$ih]=$h['indicator'];[$tc,$th]=$h['target'];$n=0;$held=0;
            foreach($rows as $row=>$cells){
                if($row<=$h['row']+1)continue;
                $i=$cells[$ic]??null;$v=$cells[$tc]??null;
                if(!$i||!$v||trim($i['text'])===''||!preg_match('/\p{L}/u',$i['text']))continue;
                $raw=$v['text'];$unit=null;
                if(preg_match('/\A\d+(?:[.,]\d+)?\h+(Dokumen|Laporan|Paket|Orang|Orang\/bulan|Persen|Unit|Kegiatan)\z/iuD',$raw,$m))
                    $unit=$norm($m[1]);
                $ok=$usable($i)&&$usable($v)&&!$span($row,$ic)&&!$span($row,$tc)&&$unit!==null;
                // Raw number without an explicit unit, formulas, errors, and merged
                // data cells never become an explicit-context candidate.
                if(!$ok)$held++;
                $relations[]=['sheet'=>$name,'row'=>$row,'indicator_raw'=>$i['text'],'indicator_locator'=>$i['locator'],
                    'indicator_evidence_id'=>$i['evidence_id'],'value_locator'=>$v['locator'],'value_evidence_id'=>$v['evidence_id'],
                    'header_evidence_ids'=>[$ih['evidence_id'],$h['parent']['evidence_id'],$th['evidence_id']],
                    'role_candidate'=>'TARGET','year_candidate'=>$h['year'],'unit_candidate'=>$ok?$unit:null,'raw'=>$raw,
                    'state'=>$ok?'EXPLICIT_HEADER_CONTEXT_CANDIDATE':'CONTEXT_OR_VALUE_HOLD','numeric_value'=>null,
                    'formula_or_error_hold'=>!$usable($i)||!$usable($v),'numeric_admission'=>0,'production_admission'=>'DENIED'];
                $n++;
            }
            $receipts[]=['sheet'=>$name,'state'=>'SCOPED_TARGET_CANDIDATES_ONLY','header_row'=>$h['row'],'year'=>$h['year'],
                'relation_count'=>$n,'held_relations'=>$held];
        }
        return $base+['state'=>$relations?'SEMANTIC_CANDIDATES_ONLY':'NO_RELATIONS_HOLD','relations'=>$relations,
            'table_receipts'=>$receipts,'semantic_accuracy'=>'NOT_ASSESSED'];
    }

}
