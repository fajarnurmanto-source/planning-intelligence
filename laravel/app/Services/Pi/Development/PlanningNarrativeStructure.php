<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/** Candidate structure of planning narratives, not a legal or numeric interpretation. */
final class PlanningNarrativeStructure
{
    public function build(array $c):array
    {
        $unified=($c['coverage']['scope']??null)==='UNIFIED_PDF_ENGINE';
        if(($c['schema']??null)!=='PI_DOCUMENT_EVIDENCE_CATALOGUE_V1'
            ||($c['format']??null)!=='pdf'||(!$unified&&($c['coverage']['scope']??null)!=='ALL_NATIVE_TEXT_LINES')
            ||($c['numeric_admission']??null)!==0||($c['production_admission']??null)!=='DENIED'
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$c['source_sha256']??'')
            ||!is_array($c['records']??null)||!array_is_list($c['records'])
            ||count($c['records'])>25000||count($c['records'])!==($c['fragment_count']??null)
            ||(!$unified&&(count($c['records'])!==($c['coverage']['native_line_count']??null)
            ||($c['coverage']['omitted_native_lines']??null)!==0))){
            throw new RuntimeException('PI_PLAN_STRUCTURE_INPUT_HOLD');
        }
        $nodes=[];$observations=[];$assignments=[];$counts=[];$seen=[];
        $page=0;$line=0;$chapter=null;$section=null;$program=null;$zone='UNRESOLVED';$sectionCode=null;$chapterNumber=null;$sections=[];$firstContent=[];
        foreach($c['records'] as $r){
            $loc=$r['locator']??'';$raw=$r['text']??null;
            $row=$unified&&($r['kind']??null)==='pdf_engine_table_row';
            $held=$unified&&UnifiedPdfEvidence::isHeldCell($c,$r);
            if(!is_string($loc)||!preg_match($unified?'~\Apdf#page=([1-9]\d*)/block=([1-9]\d*)(?:/(?:row|engine-cell)=([1-9]\d*))?\z~D':'~\Apdf#page=([1-9]\d*)/line=([1-9]\d*)\z~D',$loc,$m)
                ||!is_string($raw)||strlen($raw)>65536||!preg_match('//u',$raw)
                ||($r['document_id']??null)!==$c['document_id']
                ||($r['source_sha256']??null)!==$c['source_sha256']
                ||($r['status']??null)!=='EXTRACTED_CANDIDATE'
                ||($unified?!in_array($r['kind']??null,['pdf_engine_text','pdf_engine_table_row','pdf_engine_unverified_cell'],true):($r['kind']??null)!=='pdf_native_text_line')
                ||(($r['kind']??null)==='pdf_engine_unverified_cell'&&!$held)
                ||($unified&&!$held&&str_contains($loc,'/engine-cell='))
                ||($r['text_sha256']??null)!==strtoupper(hash('sha256',$raw))
                ||(!$unified&&($r['metadata']['original_line_sha256']??null)!==$r['text_sha256'])
                ||($r['evidence_id']??null)!==strtoupper(hash('sha256',$c['source_sha256']."\0".$loc))){
                throw new RuntimeException('PI_PLAN_STRUCTURE_LINE_HOLD');
            }
            $p=(int)$m[1];$n=(int)$m[2];
            if($unified){
                if($p<$page||($r['metadata']['page']??null)!==$p||!in_array($p,$c['coverage']['selected_pages'],true))throw new RuntimeException('PI_PLAN_STRUCTURE_ORDER_HOLD');
                if($p!==$page){$program=null;if($p!==$page+1){$chapter=$section=$sectionCode=$chapterNumber=null;$zone='UNRESOLVED';}$n=1;}else $n=$line+1;
            }elseif($p===$page){if($n!==$line+1)throw new RuntimeException('PI_PLAN_STRUCTURE_ORDER_HOLD');}
            elseif($p!==$page+1||$n!==1){throw new RuntimeException('PI_PLAN_STRUCTURE_ORDER_HOLD');}
            else{$program=null;} // no inferred program continuity across page boundaries
            $page=$p;$line=$n;
            $text=trim($raw);
            if(!$held&&$text!==''&&!isset($firstContent[$p])){$firstContent[$p]=$n;}
            $atPageStart=($firstContent[$p]??null)===$n;$kind='UNCLASSIFIED_TEXT';$parent=null;$nodeKind=null;$label=null;
            $quality=$unified?'UNVERIFIED_TEXT_AVAILABLE':($r['metadata']['page_quality']??'UNKNOWN');
            if($held){$kind='STRUCTURE_REVIEW_REQUIRED';$program=null;}
            elseif($row){$kind='TABLE_LAYOUT_CANDIDATE';}
            elseif($text===''){$kind='BLANK';}
            elseif($quality!=='UNVERIFIED_TEXT_AVAILABLE'||PdfCoordinateEvidence::encodingSignals($raw)){
                $kind='VISUAL_REVIEW_REQUIRED';$chapter=$section=$program=$sectionCode=null;$zone='UNRESOLVED';
            }elseif(preg_match('/^DAFTAR\h+(?:ISI|TABEL|GAMBAR)$/iu',$text)){
                $kind='CONTENTS_HEADING';$zone='CONTENTS';$chapter=$section=$program=$sectionCode=null;
            }elseif($atPageStart&&preg_match('/^BAB\h+([IVXLCDM]+|\d+)(?:\h+[^.…]{1,100})?$/iu',$text,$h)
                &&!preg_match('/(?:\.{3,}|…)/u',$text)){
                $kind='CHAPTER';$nodeKind=$kind;$label=strtoupper($h[1]);$zone='BODY_CANDIDATE';
                $chapter=$section=$program=$sectionCode=null;$sections=[];
                $chapterNumber=$this->chapterNumber($label);
            }elseif($zone==='CONTENTS'){
                $kind='CONTENTS_TEXT';
            }elseif(preg_match('/^Rencana Kerja Perangkat Daerah .{1,100} Tahun \d{4}$/iu',$text)
                &&preg_match('/^ {0,5}\S/u',$raw)){
                $kind='POSSIBLE_RUNNING_HEADER_FOOTER';
            }elseif($zone==='BODY_CANDIDATE'&&$chapterNumber!==null
                &&preg_match('/^(\d{1,2}(?:\.\d{1,2}){1,3})\.?\h+([\p{L}].{1,140})$/u',$text,$h)
                &&(int)explode('.',$h[1])[0]===$chapterNumber
                &&!preg_match('/^(?:persen|rupiah|orang|unit|kali|tahun|bulan|hari)\b/iu',$h[2])
                &&!preg_match('/\h{3,}\S+\h{3,}\S/u',$text)){
                $kind='SECTION';$nodeKind=$kind;$label=$h[1];
                $prefix=substr($label,0,strrpos($label,'.'));
                $parent=str_contains($prefix,'.')?($sections[$prefix]??null):$chapter;
                $section=$program=null;$sectionCode=$label;
                if(preg_match('/^Sistematika\s+Penulisan\b/iu',$h[2])){$zone='OUTLINE';}
            }elseif($zone==='OUTLINE'){
                $kind='OUTLINE_TEXT';
            }elseif($zone==='BODY_CANDIDATE'&&preg_match('/^[A-Z]\.\h+(Program\h+.{3,180})$/u',$text,$h)){
                $kind='PROGRAM_HEADING';$nodeKind=$kind;$label=$h[1];$parent=$section??$chapter;$program=null;
            }elseif(preg_match('/^Tabel\h+\d+(?:\.\d+)+\b/iu',$text)){
                $kind='TABLE_CAPTION_CANDIDATE';$parent=$section??$chapter;
            }elseif(preg_match('/\S\h{3,}\S\h{3,}\S/u',$raw)){
                $kind='TABLE_LAYOUT_CANDIDATE'; // never infer cell semantics from whitespace
            }elseif($zone==='BODY_CANDIDATE'){
                $kind='NARRATIVE';$parent=$program??$section??$chapter;
            }
            $id=$r['evidence_id'];
            if($nodeKind!==null){
                $key=($parent??'ROOT').'|'.$nodeKind.'|'.mb_strtolower($label,'UTF-8');
                $state=isset($seen[$key])||($nodeKind!=='CHAPTER'&&$parent===null)?'AMBIGUOUS_REVIEW_REQUIRED':'CANDIDATE_ONLY';
                if(isset($seen[$key])){$nodes[$seen[$key]]['state']='AMBIGUOUS_REVIEW_REQUIRED';}
                $seen[$key]=$id;
                $nodes[$id]=['id'=>$id,'kind'=>$nodeKind,'label'=>$label,'locator'=>$loc,'text_sha256'=>$r['text_sha256'],
                    'parent_candidate'=>$parent,'state'=>$state];
                if($nodeKind==='CHAPTER')$chapter=$id;
                elseif($nodeKind==='SECTION'){$section=$id;$sections[$label]=$id;}
                else $program=$id;
            }
            $assignments[]=['evidence_id'=>$id,'locator'=>$loc,'kind'=>$kind,'context_candidate'=>$parent];
            $counts[$kind]=($counts[$kind]??0)+1;
            if(in_array($kind,['NARRATIVE','TABLE_LAYOUT_CANDIDATE'],true)){
                // Preserve only explicit lexical signals; no association of amounts to roles or years.
                preg_match_all('/\b(?:indikator|target|realisasi|capaian|anggaran|pendanaan|pagu)\b/iu',$text,$signals);
                preg_match_all('/\bRp\h*[\d.]+(?:,\d+)?|\b\d+(?:[.,]\d+)?\h*(?:persen|%)/iu',$text,$tokens);
                if($signals[0]||$tokens[0])$observations[]=['evidence_id'=>$id,'locator'=>$loc,
                    'text_sha256'=>$r['text_sha256'],'signals'=>$signals[0],'raw_tokens'=>$tokens[0],
                    'context_candidate'=>$parent,'state'=>'UNINTERPRETED_EVIDENCE'];
            }
        }
        if(!$unified&&$page!==($c['coverage']['physical_pages']??null))throw new RuntimeException('PI_PLAN_STRUCTURE_PAGE_HOLD');
        foreach($nodes as &$node){
            $parent=$node['parent_candidate'];
            if($parent!==null&&($nodes[$parent]['state']??null)!=='CANDIDATE_ONLY')$node['state']='AMBIGUOUS_REVIEW_REQUIRED';
            if($node['state']!=='CANDIDATE_ONLY')$node['parent_candidate']=null;
        }
        unset($node);
        foreach($assignments as &$a){if($a['context_candidate']!==null&&($nodes[$a['context_candidate']]['state']??null)!=='CANDIDATE_ONLY')$a['context_candidate']=null;}unset($a);
        foreach($observations as &$o){if($o['context_candidate']!==null&&($nodes[$o['context_candidate']]['state']??null)!=='CANDIDATE_ONLY')$o['context_candidate']=null;}unset($o);
        return ['schema'=>'PI_PLANNING_NARRATIVE_STRUCTURE_V1','source_sha256'=>$c['source_sha256'],
            'document_id'=>$c['document_id'],'physical_pages'=>$unified?$c['coverage']['physical_pages']:$page,'line_count'=>count($assignments),
            'classification_counts'=>$counts,'nodes'=>array_values($nodes),'line_assignments'=>$assignments,
            'observations'=>$observations,'structure_verification'=>'NOT_PERFORMED','table_reconstruction'=>'NOT_PERFORMED',
            'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Explicit same-document table references. No fuzzy matching, inferred
     * cross-page continuation, table contents, or numeric/legal admission. */
    public function tableReferences(array $c):array
    {
        $structure=$this->build($c);
        $index=[];$positions=[];$mentions=[];$relations=[];$blockedPages=[];
        $key=static fn(string $label):string=>'TABEL '.$label;
        $page=static fn(array $r):int=>(int)explode('/',substr($r['locator'],9),2)[0];
        $clean=static fn(array $r):bool=>(($r['metadata']['page_quality']??null)==='UNVERIFIED_TEXT_AVAILABLE'||($r['kind']??null)==='pdf_engine_text')
            &&!PdfCoordinateEvidence::encodingSignals($r['text']);
        // Do not infer body from the absence of a TOC marker on an individual line.
        // A known contents or outline page is unavailable to the local fallback.
        foreach($structure['line_assignments'] as $i=>$a){
            $r=$c['records'][$i];$positions[$r['evidence_id']]=$i;
            if(in_array($a['kind'],['CONTENTS_HEADING','CONTENTS_TEXT','OUTLINE_TEXT'],true))
                $blockedPages[$page($r)]=true;
        }
        foreach($structure['line_assignments'] as $i=>$assignment){
            $r=$c['records'][$i];$raw=$r['text'];
            if(in_array($r['kind']??null,['pdf_engine_table_row','pdf_engine_unverified_cell'],true))continue;
            if($assignment['kind']==='TABLE_CAPTION_CANDIDATE'
                &&preg_match('/\A\s*Tabel\h+(\d{1,2}(?:\.\d{1,3}){1,3})\h*[.:]?\h+([\p{L}].{1,240})\s*\z/iuD',$raw,$m)
                &&!preg_match('/(?:\.{3,}|…|\h{3,}\d+\s*$)/u',$raw)){
                $index[$key($m[1])][]=['evidence_id'=>$r['evidence_id'],'locator'=>$r['locator'],
                    'text_sha256'=>$r['text_sha256'],'caption_raw'=>$raw,
                    'context_candidate'=>$assignment['context_candidate']];
            }
            $global=$assignment['kind']==='NARRATIVE'&&$assignment['context_candidate']!==null;
            $local=in_array($assignment['kind'],['NARRATIVE','TABLE_LAYOUT_CANDIDATE','UNCLASSIFIED_TEXT'],true)
                &&!isset($blockedPages[$page($r)])&&$clean($r);
            if(!$global&&!$local)continue;
            // "Sebagaimana Tabel ..." is a real explicit cue in planning
            // documents. Local fallback additionally requires a following caption.
            preg_match_all('/\b(?:lihat|pada|dalam|merujuk\h+pada|sebagaimana(?:\h+(?:tercantum|disajikan|ditunjukkan)\h+(?:pada|dalam))?)\h+Tabel\h+(\d{1,2}(?:\.\d{1,3}){1,3})(?![\d.]|\h*[-–]\h*\d)/iu',$raw,$hits,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
            foreach($hits as $m){
                if(count($mentions)>=10000)throw new RuntimeException('PI_PLAN_TABLE_REFERENCE_LIMIT_HOLD');
                $tail=substr($raw,$m[0][1]+strlen($m[0][0]));
                $forward=$local&&preg_match('/\A\h*(?:berikut\h*:?)?\h*\z/iuD',$tail)===1;
                if(!$global&&!$forward)continue;
                $mentions[]=['label'=>$key($m[1][0]),'citation_raw'=>$m[0][0],
                    'character_offset'=>mb_strlen(substr($raw,0,$m[0][1]),'UTF-8'),
                    'source_evidence_id'=>$r['evidence_id'],'source_locator'=>$r['locator'],
                    'source_text_sha256'=>$r['text_sha256'],'global_context'=>$global,'forward_caption'=>$forward];
            }
        }
        foreach($mentions as $m){
            $targets=$index[$m['label']]??[];$local=false;
            if(count($targets)===1&&$m['forward_caption']){
                $a=$positions[$m['source_evidence_id']];$b=$positions[$targets[0]['evidence_id']];
                $p=$page($c['records'][$a]);
                // Adjacent same-page caption, allowing only blank lines or a
                // wrapped "berikut:" connector. Never skip another content line.
                $local=$b>$a&&$b-$a<=6&&$page($c['records'][$b])===$p&&!isset($blockedPages[$p]);
                if($local)for($i=$a+1;$i<$b;$i++){
                    $r=$c['records'][$i];
                    if(!$clean($r)||$page($r)!==$p||!preg_match('/\A\h*(?:berikut\h*:?)?\h*\z/iuD',$r['text'])){
                        $local=false;break;
                    }
                }
            }
            // Non-global local observations that do not establish adjacency
            // remain explicit HOLD; do not present them as a resolved link.
            $state=count($targets)===0?'UNRESOLVED_CAPTION_HOLD':
                (count($targets)>1?'AMBIGUOUS_CAPTION_HOLD':
                ($local||($m['global_context']&&$targets[0]['context_candidate']!==null)?
                    'EXPLICIT_TABLE_REFERENCE_CANDIDATE':'CAPTION_CONTEXT_HOLD'));
            $basis=$local?'EXPLICIT_FORWARD_SAME_PAGE_ADJACENT_CAPTION':
                ($m['global_context']&&$state==='EXPLICIT_TABLE_REFERENCE_CANDIDATE'?'EXPLICIT_NARRATIVE_CONTEXT_UNIQUE_CAPTION':'UNRESOLVED');
            unset($m['global_context'],$m['forward_caption']);
            $relations[]=$m+['targets'=>$targets,'state'=>$state,'binding_basis'=>$basis,'relation_admission'=>'NOT_PERFORMED'];
        }
        return ['schema'=>'PI_INTERNAL_TABLE_REFERENCES_V1','source_sha256'=>$c['source_sha256'],
            'scope'=>'EXPLICIT_NARRATIVE_CUE_AND_NUMBERED_TABLE_CAPTION_ONLY',
            'caption_count'=>array_sum(array_map('count',$index)),'relations'=>$relations,
            'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function chapterNumber(string $label):?int
    {
        if(ctype_digit($label)){return (int)$label;}
        $roman=['I'=>1,'V'=>5,'X'=>10,'L'=>50,'C'=>100,'D'=>500,'M'=>1000];
        $sum=0;$last=0;
        foreach(array_reverse(str_split($label)) as $ch){
            $v=$roman[$ch]??null;if($v===null)return null;
            $sum+=$v<$last?-$v:$v;$last=max($last,$v);
        }
        return $sum>0&&$sum<=99?$sum:null;
    }

}
