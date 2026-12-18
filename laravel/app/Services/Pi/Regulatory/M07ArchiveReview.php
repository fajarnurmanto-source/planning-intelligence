<?php
declare(strict_types=1);
namespace App\Services\Pi\Regulatory;

use RuntimeException;

/** Literal requirement checks only, never an official compliance conclusion. */
final class M07ArchiveReview
{
    private function norm(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(["–","—"], "-", $s)) ?? '');
    }

    private function matches(array $pages, string $pattern, int $limit=8): array
    {
        $out=[];$seenMatches=[];
        foreach($pages as $i=>$page){
            $s=$this->norm($page);
            if(preg_match_all($pattern,$s,$ms,PREG_SET_ORDER)){
                foreach($ms as $m){
                $excerpt=$m[0];$key=$i."|".$excerpt;if(isset($seenMatches[$key]))continue;$seenMatches[$key]=true;
                $out[]=['page'=>$i+1,'literal'=>$excerpt,'excerpt_sha256'=>hash('sha256',$excerpt)];
                if(count($out)>=$limit)break 2;
                }
            }
        }
        return $out;
    }

    public function review(array $screen,array $doc,int $year,string $family,string $jurisdiction,?array $prior=null): array
    {
        $out=['schema'=>'PI_M07_ARCHIVE_REVIEW_V1','state'=>'EVIDENCE_HOLD','legal_applicability'=>'NOT_ASSESSED','compliance'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED','findings'=>[],'checks'=>[],
            'current_version_selected'=>false,'closure'=>'NOT_PROMOTED'];
        $pages=$doc['pages']??null;
        if(!is_array($pages)||!array_is_list($pages)||!$pages||count($pages)>1500||
           !preg_match('/^[a-f0-9]{64}$/iD',$doc['sha256']??'')||
           !preg_match('/^[A-F0-9]{64}$/D',$doc['archive_id']??''))return $out;
        foreach($pages as $p)if(!is_string($p)||strlen($p)>200000)return $out;
        $observed=$doc['observed_pages']??range(1,count($pages));
        if(!is_array($observed)||!array_is_list($observed)||!$observed)return $out;
        $seen=[];
        foreach($observed as $n){if(!is_int($n)||$n<1||$n>count($pages)||isset($seen[$n]))return $out;$seen[$n]=true;}
        foreach($pages as $i=>$p)if(!isset($seen[$i+1])&&$p!=='')return $out;
        $complete=count($seen)===count($pages);
        $out['document']=['archive_id'=>$doc['archive_id'],'sha256'=>strtolower($doc['sha256']),
            'page_count'=>count($pages),'observed_page_count'=>count($seen),'coverage'=>$complete?'FULL_PHYSICAL_PAGE_SCAN_NOT_SEMANTIC_COVERAGE':'PARTIAL_RETAINED_OBSERVATIONS','text_basis'=>$doc['text_basis']??'VERIFIED_ARCHIVE_ORIGINAL',
            'document_id'=>$doc['document_id']??null];
        // Cover evidence only: years mentioned elsewhere are not the document's target year.
        $pattern=$family==='RKPD'?'(?:Rencana Kerja Pemerintah Daerah|RKPD)':'(?:Anggaran Pendapatan dan Belanja Daerah|APBD)';
        $cover=array_slice($pages,0,3);
        $titles=$this->matches($cover,'~'.$pattern.'\s*(?:Tahun\s*(?:Anggaran\s*)?)?(20\d{2})\b~iu');
        $years=[];
        foreach($titles as $w){preg_match('/20\d{2}$/D',$w['literal'],$m);if($m)$years[]=(int)$m[0];}
        $years=array_values(array_unique($years));
        $stage=$this->matches(array_slice($pages,0,2),'~\bRANCANGAN(?:\s+(?:AWAL|AKHIR))?\b~iu',2);
        $out['document']['stage']=$stage?'DRAFT_LITERAL_CANDIDATE':'STAGE_NOT_ESTABLISHED';
        $out['document']['stage_witness']=$stage;
        $out['checks']['target_period']=['state'=>count($years)!==1?'TARGET_IDENTITY_HOLD':($years[0]===$year?'TARGET_YEAR_LITERAL_MATCH':'WRONG_TARGET_YEAR_HOLD'),'years'=>$years,'witnesses'=>$titles];
        $source=$screen['stored_source']??null;
        if(!is_array($source)||($source['family']??null)!==$family||($source['target_year']??null)!==$year||
           !preg_match('/^[a-f0-9]{64}$/iD',$source['sha256']??'')||($screen['state']??null)!=='CLAUSE_REVIEW_REQUIRED'){
            $out['state']='TARGET_GUIDANCE_HOLD';return $out;
        }
        $out['source']=$source;
        $out['revalidation']=['state'=>'FIRST_REVIEW','prior_source_sha256'=>$prior['sha256']??null,'current_source_sha256'=>$source['sha256']];
        if($prior!==null){
            $out['revalidation']['state']=hash_equals(strtolower($prior['sha256']),strtolower($source['sha256']))?'SAME_OBSERVED_SOURCE_REVIEW_REPEATED':'SOURCE_CHANGED_REVALIDATION_REQUIRED';
            $before=array_column($prior['clauses']??[],null,'topic');
            foreach($screen['clauses'] as $c){
                $old=$before[$c['topic']]??null;
                $out['revalidation']['topics'][]=['topic'=>$c['topic'],'state'=>$old===null?'NEW_SELECTED_TOPIC':(($old['meaning']??null)===$c['meaning']?'SAME_SELECTED_MEANING':'SELECTED_MEANING_CHANGED')];
            }
        }
        if($out['checks']['target_period']['state']!=='TARGET_YEAR_LITERAL_MATCH'){
            $out['state']=$out['checks']['target_period']['state'];return $out;
        }
        // Only explicit bounded literals are compared; a reference is not legal conformity.
        $expected=['RKPD'=>[2026=>'10/2025',2027=>'14/2026'],'APBD'=>[2026=>'14/2025',2027=>'17/2026']];
        $references=$this->matches($pages,'~(?:Permendagri|Peraturan Menteri Dalam Negeri)\s*(?:Nomor|No\.?)?\s*(\d+)\s*(?:Tahun|/)\s*(20\d{2})\b~iu',40);
        $known=[];
        foreach($references as $w){
            if(preg_match('~(\d+)\s*(?:Tahun|/)\s*(20\d{2})$~iu',$w['literal'],$m)){
                $identity=$m[1].'/'.$m[2];
                if(in_array($identity,$expected[$family]??[],true)){$w['identity']=$identity;$known[]=$w;}
            }
        }
        $current=$expected[$family][$year]??null;
        $same=array_values(array_filter($known,fn($w)=>$w['identity']===$current));
        $other=array_values(array_filter($known,fn($w)=>$w['identity']!==$current));
        $out['checks']['annual_reference']=['state'=>$same&&$other?'MULTIPLE_PERIOD_REFERENCES_REVIEW_REQUIRED':($same?'EXPECTED_REFERENCE_LITERAL_FOUND':($other?'OTHER_PERIOD_REFERENCE_REVIEW_REQUIRED':'REFERENCE_NOT_OBSERVED')),'expected'=>$current,'witnesses'=>$known];
        // Specific RPJMD period: do not apply the provincial exception to kota.
        if($family==='RKPD'&&in_array($year,[2026,2027],true)){
            $period=$jurisdiction==='PROVINSI_DIY'?'2022-2027':'2025-2029';
            $w=$this->matches($pages,'~\bRPJMD\s*(?:Tahun\s*)?(20\d{2})\s*-\s*(20\d{2})\b~iu',20);
            $equal=[];$different=[];
            foreach($w as $v){
                preg_match('/(20\d{2})\s*-\s*(20\d{2})$/D',$v['literal'],$m);
                if(($m[1].'-'.$m[2])===$period)$equal[]=$v;else $different[]=$v;
            }
            $out['checks']['rpjmd_period']=['expected'=>$period,'state'=>$equal&&$different?'MIXED_PERIOD_WITNESSES_REVIEW_REQUIRED':($equal?'EXPECTED_PERIOD_LITERAL_FOUND':($different?'OTHER_PERIOD_LITERAL_REVIEW_REQUIRED':'PERIOD_NOT_OBSERVED')),'witnesses'=>array_merge($equal,$different)];
        }
        // Reuse witness engine on bounded batches, preserving physical page numbers.
        $all=[];
        foreach(array_chunk($pages,300) as $batch=>$chunk){
            $witness=(new RegulatoryDraftReview())->review($screen,['target_year'=>$year,'family'=>$family,'sha256'=>$doc['sha256'],'pages'=>$chunk],$year,$family);
            foreach($witness['findings'] as $f){
                $topic=$f['topic'];
                if(!isset($all[$topic])){$all[$topic]=$f;$all[$topic]['evidence_candidates']=[];}
                foreach($f['evidence_candidates'] as $m){
                    $m['page']+=$batch*300;
                    // Witness offsets are byte offsets; repair invalid UTF-8 without altering the raw document.
                    $m['excerpt']=(string)iconv('UTF-8','UTF-8//IGNORE',$m['excerpt']);
                    $all[$topic]['evidence_candidates'][]=$m;
                }
            }
        }
        foreach($all as &$f){
            usort($f['evidence_candidates'],fn($a,$b)=>$b['score']<=>$a['score']?:$a['page']<=>$b['page']);
            $f['evidence_candidates']=array_slice($f['evidence_candidates'],0,5);
            $f['evidence_state']=$f['evidence_candidates']?'LEXICAL_WITNESS_REVIEW_REQUIRED':'NO_LEXICAL_WITNESS_NOT_NONCOMPLIANCE';
        }unset($f);
        $out['findings']=array_values($all);
        if(($out['revalidation']['state']??null)==='SOURCE_CHANGED_REVALIDATION_REQUIRED')$out['revalidation']['state']='SOURCE_CHANGED_SELECTED_RULES_REEVALUATED';
        $out['state']=$complete?'ARCHIVE_BOUND_SUBSTANTIVE_SCREEN_REVIEW_REQUIRED':'PARTIAL_ARCHIVE_SCREEN_REVIEW_REQUIRED';
        return $out;
    }
}
