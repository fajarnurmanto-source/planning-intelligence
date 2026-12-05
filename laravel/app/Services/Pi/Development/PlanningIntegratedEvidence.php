<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Integrates existing fiscal/planning engines; all relationships remain candidates. */
final class PlanningIntegratedEvidence
{
    public function build(array $catalogue,bool $amendment=false):array
    {
        $structure=(new PlanningNarrativeStructure)->build($catalogue);
        $pages=[];$lookup=[];$anchors=[];$baseline=[];$contexts=[];$relations=[];$holds=[];
        $blocked=[];$nodes=array_column($structure['nodes'],null,'id');
        $assignments=array_column($structure['line_assignments'],null,'evidence_id');
        foreach($catalogue['records'] as $r){
            preg_match('/^pdf#page=(\d+)\/line=(\d+)$/D',$r['locator'],$m);
            $p=(int)$m[1];$n=(int)$m[2];$pages[$p][]=$r['text'];$lookup[$p][$n]=$r;
            $a=$assignments[$r['evidence_id']];
            if($a['kind']==='PROGRAM_HEADING'){$blocked[$p]=false;}
            if(preg_match('/^\h*(?:\d+[.)]|[a-z][.)])\h+(?:Kegiatan|Sub\h*Kegiatan)\b/iu',$r['text'])
                ||preg_match('/\b(?:anggaran|realisasi)\h+(?:pada|untuk)\h+(?:sub\h*)?kegiatan\b/iu',$r['text'])){$blocked[$p]=true;}
            if(!($blocked[$p]??false)&&in_array($a['kind'],['NARRATIVE','POSSIBLE_RUNNING_HEADER_FOOTER'],true)&&$a['context_candidate']!==null
                &&($nodes[$a['context_candidate']]['kind']??null)==='PROGRAM_HEADING'){
                $contexts[$p][$n]=$a['context_candidate'];
            }
            if(($r['metadata']['page_quality']??null)==='UNVERIFIED_TEXT_AVAILABLE'
                &&!in_array($a['kind'],['CONTENTS_TEXT','OUTLINE_TEXT','CONTENTS_HEADING','VISUAL_REVIEW_REQUIRED'],true)
                &&preg_match('/^\h*(?:\d{1,3}\.\h+)?(\d\.\d{2}\.\d{2}(?:\.\d\.\d{2}(?:\.\d{4})?)?)(?=\h|$)/u',$r['text'],$m)){
                $anchors[$p][$n]=['code'=>$m[1],'window'=>[['sha256'=>$r['text_sha256']]]];
            }
        }
        // LF reconstruction preserves line bytes and positions, not original page bytes.
        foreach($pages as $p=>$lines){$pages[$p]=implode("\n",$lines);$baseline[$p]=strtoupper(hash('sha256',$pages[$p]));}
        $text=implode("\f",$pages)."\f";
        $fiscal=(new MultilineFiscalTableReconstructor)->reconstruct($text,count($pages),$amendment);
        $adaptive=new AdaptivePlanningTableEvidence;$header=new PlanningHeaderColumnEvidence;
        $table=[];$tableCounts=[];
        foreach($pages as $p=>$body){
            if(!isset($anchors[$p]))continue;
            $batch=$adaptive->scan($body."\f",$p,$p,$baseline,$anchors);
            foreach($batch['records'] as $row){
                $primary=$header->map($row);
                $recovery=(new PlanningColumnRecovery)->recover($row,$primary);
                $map=$recovery['mapping'];
                $numbered=(new PlanningNumberedColumnRecovery)->recover(array_map(static fn($r)=>$r['text'],$lookup[$p]),$row,$map);
                $map=$numbered['mapping'];
                $evidence=[];
                foreach(array_merge($row['header_signals'],$row['window']) as $w){
                    $r=$lookup[$p][$w['line']]??null;
                    if(!$r||$r['text_sha256']!==$w['sha256'])throw new RuntimeException('PI_INTEGRATED_TABLE_SOURCE_HOLD');
                    $evidence[$r['evidence_id']]=$r['locator'];
                }
                $reviewIds=[];
                foreach($evidence as $eid=>$locator){
                    preg_match('//line=(d+)$/D',$locator,$m);
                    if(PdfCoordinateEvidence::encodingSignals($lookup[$p][(int)$m[1]]['text']))$reviewIds[]=$eid;
                }
                $table[]=['anchor'=>$lookup[$p][$row['line']]['locator'],'code'=>$row['code'],
                    'evidence'=>$evidence,'mapping'=>$map,'recovery'=>$recovery['attempt'],'numbered_recovery'=>$numbered['attempt'],
                    'state'=>$reviewIds?'ENCODING_REVIEW_REQUIRED':'UNVERIFIED_TABLE_CANDIDATE']
                    +($reviewIds?['encoding_review_evidence_ids'=>$reviewIds]:[]);
                foreach($map['token_counts'] as $k=>$v)$tableCounts[$k]=($tableCounts[$k]??0)+$v;
            }
        }
        foreach($fiscal['records'] as &$row){
            foreach($row['evidence'] as &$e){
                $r=$lookup[$row['page']][$e['line']]??null;
                if(!$r||$r['text_sha256']!==$e['sha256'])throw new RuntimeException('PI_INTEGRATED_FISCAL_SOURCE_HOLD');
                $e['evidence_id']=$r['evidence_id'];$e['locator']=$r['locator'];
                if(PdfCoordinateEvidence::encodingSignals($r['text']))$row['encoding_review_evidence_ids'][]=$r['evidence_id'];
            }unset($e);
            if(!empty($row['encoding_review_evidence_ids']))$row['evidence_review_state']='ENCODING_REVIEW_REQUIRED';
        }unset($row);
        // Same-line explicit role/value only. No propagation to another indicator,
        // no nearest-number association, and no inference across page boundaries.
        foreach($structure['observations'] as $o){
            preg_match('/^pdf#page=(\d+)\/line=(\d+)$/D',$o['locator'],$m);
            $p=(int)$m[1];$n=(int)$m[2];$r=$lookup[$p][$n];$raw=$r['text'];
            $context=$contexts[$p][$n]??null;
            if($context===null){$holds['PROGRAM_CONTEXT_HOLD']=($holds['PROGRAM_CONTEXT_HOLD']??0)+1;continue;}
            // Restrict to explicit same-clause pairs; preserve raw values and units.
            preg_match_all('/\b(target|realisasi|capaian|anggaran|pagu)(?:\h+(?:program|anggaran|kinerja|sebesar|adalah|berjumlah|untuk|ini|pada|tahun|20\d{2})){0,6}\h*[:=]?\h*(Rp\h*\d{1,3}(?:\.\d{3})+(?:,\d{2})?|\d+(?:[.,]\d+)?\h*(?:persen|%))(?!\d|[.,]\d)/iu',$raw,$hits,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
            if(!$hits){$holds['EXPLICIT_PAIR_HOLD']=($holds['EXPLICIT_PAIR_HOLD']??0)+1;continue;}
            preg_match_all('/\b20\d{2}\b/u',$raw,$years);
            $years=array_values(array_unique($years[0]));
            foreach($hits as $hit){
                $role=strtoupper($hit[1][0]);$value=$hit[2][0];$unit=preg_match('/^Rp/iu',$value)?'IDR':'PERCENT';
                if(in_array($role,['ANGGARAN','PAGU'],true)&&$unit!=='IDR'){
                    $holds['ROLE_UNIT_HOLD']=($holds['ROLE_UNIT_HOLD']??0)+1;continue;
                }
                $relations[]=['program_evidence_id'=>$context,'program_label'=>$nodes[$context]['label'],
                    'role'=>$role,'raw_value'=>$value,'unit'=>$unit,'year_candidate'=>count($years)===1?$years[0]:null,
                    'indicator_evidence_id'=>null,'indicator_state'=>'UNRESOLVED',
                    'evidence_id'=>$r['evidence_id'],'locator'=>$r['locator'],'text_sha256'=>$r['text_sha256'],
                    'character_offset'=>mb_strlen(substr($raw,0,$hit[2][1]),'UTF-8'),
                    'state'=>'EXPLICIT_ROLE_VALUE_CANDIDATE','numeric_value'=>null];
            }
        }
        $audit=(new PlanningEvidenceSelfReview)->review($catalogue,$relations);
        $relations=$audit['relations'];
        return ['schema'=>'PI_PLANNING_INTEGRATED_EVIDENCE_V1','source_sha256'=>$catalogue['source_sha256'],
            'document_id'=>$catalogue['document_id'],'physical_pages'=>count($pages),'native_lines'=>$structure['line_count'],
            'page_hash_basis'=>'RECONSTRUCTED_LF_NATIVE_LINES','structure'=>$structure,'fiscal'=>$fiscal,
            'planning_table_candidates'=>$table,'planning_table_token_counts'=>$tableCounts,
            'narrative_role_candidates'=>$relations,'narrative_hold_counts'=>$holds,
            'self_review'=>$audit,'indicator_value_binding'=>'UNRESOLVED','semantic_accuracy'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
