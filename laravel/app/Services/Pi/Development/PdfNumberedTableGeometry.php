<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Numbered-header geometry: candidate columns, never inferred semantic cells. */
final class PdfNumberedTableGeometry
{
    public function reconstruct(array $inventory):array
    {
        $sha=$inventory['source_sha256']??'';
        if(($inventory['schema']??null)!=='PI_PDF_COORDINATE_V1'
            ||($inventory['state']??null)!=='CANDIDATE_ONLY'||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)
            ||($inventory['numeric_admission']??null)!==0||($inventory['production_admission']??null)!=='DENIED'
            ||!is_array($inventory['pages']??null)||count($inventory['pages'])!==($inventory['physical_pages']??null))
            throw new RuntimeException('PI_GEOMETRY_CONTRACT_HOLD');
        $first=$inventory['first_page']??1;$last=$inventory['last_page']??count($inventory['pages']);
        $documentPages=$inventory['document_physical_pages']??count($inventory['pages']);
        if(!is_int($first)||!is_int($last)||!is_int($documentPages)||$first<1||$last!==$first+count($inventory['pages'])-1
            ||$last>$documentPages||$documentPages>10000)throw new RuntimeException('PI_GEOMETRY_RANGE_HOLD');
        $results=[];$total=0;$mapped=0;$holds=0;
        foreach($inventory['pages'] as $i=>$p){
            if($p['page']!==$first+$i||!is_array($p['words']))throw new RuntimeException('PI_GEOMETRY_PAGE_HOLD');
            foreach($p['words'] as $j=>$word){
                $loc='pdf#page='.($first+$i).'/word='.($j+1);
                $b=$word['box']??null;
                if(($word['locator']??null)!==$loc||!is_string($word['text']??null)
                    ||($word['text_sha256']??null)!==strtoupper(hash('sha256',$word['text']))
                    ||($word['evidence_id']??null)!==strtoupper(hash('sha256',$sha."\0".$loc))
                    ||!is_array($b)||count($b)!==4||!array_is_list($b))throw new RuntimeException('PI_GEOMETRY_WORD_HOLD');
                foreach($b as $v)if(!is_numeric($v)||!is_finite((float)$v))throw new RuntimeException('PI_GEOMETRY_BOX_HOLD');
                if($b[0]<-1||$b[1]<-1||$b[2]>$p['width']+1||$b[3]>$p['height']+1||$b[2]<=$b[0]||$b[3]<=$b[1])
                    throw new RuntimeException('PI_GEOMETRY_BOX_HOLD');
                if(++$total>250000)throw new RuntimeException('PI_GEOMETRY_LIMIT_HOLD');
            }
            // Never trust a supplied candidate state over the raw geometry.
            $flags=PdfCoordinateEvidence::reviewFlags($p['words']);
            if($flags['state']!=='GEOMETRY_CANDIDATE')$p['state']=$flags['state'];
            $r=$this->page($p);
            $mapped+=$r['mapped_words'];$holds+=$r['held_words'];
            $results[]=$r;
        }
        if($total!==($inventory['word_count']??null)||$total!==$mapped+$holds)
            throw new RuntimeException('PI_GEOMETRY_DENOMINATOR_HOLD');
        return ['schema'=>'PI_NUMBERED_TABLE_GEOMETRY_V1','source_sha256'=>$sha,'physical_pages'=>count($results),
            'first_page'=>$first,'last_page'=>$last,'document_physical_pages'=>$documentPages,
            'word_count'=>$total,'mapped_words'=>$mapped,'held_words'=>$holds,'pages'=>$results,
            'semantic_binding'=>'NOT_PERFORMED','grid_detection'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function page(array $p):array
    {
        $words=$p['words'];$n=count($words);
        $hold=static fn($reason)=>['page'=>$p['page'],'state'=>'HOLD','reason'=>$reason,'mapped_words'=>0,'held_words'=>$n,'bands'=>[]];
        if($p['state']!=='GEOMETRY_CANDIDATE'||$n>5000)return $hold('PAGE_NOT_QUALIFIED');
        // Regroup by vertical midpoint, independent of PDF reading order.
        usort($words,static fn($a,$b)=>self::cy($a)<=>self::cy($b)?:$a['box'][0]<=>$b['box'][0]);
        $bands=[];
        foreach($words as $w){
            $y=self::cy($w);$last=count($bands)-1;
            if($last>=0&&abs($y-$bands[$last]['y'])<=2.0)$bands[$last]['words'][]=$w;
            else $bands[]=['y'=>$y,'words'=>[$w]];
        }
        foreach($bands as &$band)usort($band['words'],static fn($a,$b)=>$a['box'][0]<=>$b['box'][0]);
        unset($band);
        $profiles=[];
        foreach($bands as $j=>$band){
            if(array_column($band['words'],'text')!==array_map('strval',range(1,17)))continue;
            $centers=array_map(static fn($v)=>($v['box'][0]+$v['box'][2])/2,$band['words']);
            $ok=true;
            for($k=1;$k<17;$k++)if($centers[$k]-$centers[$k-1]<5)$ok=false;
            if($ok)$profiles[]=['band'=>$j,'centers'=>$centers,'header_word_ids'=>array_column($band['words'],'evidence_id')];
        }
        if(count($profiles)!==1)return $hold('NO_UNIQUE_17_COLUMN_HEADER');
        $profile=$profiles[0];$c=$profile['centers'];$bounds=[];
        for($j=0;$j<17;$j++)$bounds[$j+1]=[
            $j===0?max(0,$c[0]-($c[1]-$c[0])/2):($c[$j-1]+$c[$j])/2,
            $j===16?min($p['width'],$c[16]+($c[16]-$c[15])/2):($c[$j]+$c[$j+1])/2
        ];
        $out=[];$mapped=0;$active=false;
        // Only map bands containing an explicit SIPD program/activity code.
        // Multiline continuation, headers, totals and footer remain held.
        foreach($bands as $j=>$band){
            if($j<=$profile['band'])continue;
            $codes=array_values(array_filter($band['words'],static fn($w)=>preg_match('/\A\d\.\d{2}\.\d{2}(?:\.\d\.\d{2}(?:\.\d{4})?)?\z/D',$w['text'])===1
                &&$w['box'][0]>=$bounds[2][0]&&$w['box'][2]<=$bounds[2][1]));
            if(count($codes)!==1)continue;
            $cells=[];$unassigned=[];
            foreach($band['words'] as $w){
                $hits=[];
                foreach($bounds as $col=>[$l,$r])if($w['box'][0]>=$l&&$w['box'][2]<=$r)$hits[]=$col;
                if(count($hits)!==1){$unassigned[]=$w['evidence_id'];continue;}
                $cells[$hits[0]][]=$w;
            }
            $records=[];
            foreach($cells as $col=>$ws){
                $ids=array_column($ws,'evidence_id');$text=implode(' ',array_column($ws,'text'));
                $records[]=['column'=>$col,'text'=>$text,'word_ids'=>$ids,'state'=>'POSITION_CANDIDATE'];
                $mapped+=count($ids);
            }
            $out[]=['y'=>$band['y'],'code'=>$codes[0]['text'],'code_evidence_id'=>$codes[0]['evidence_id'],
                'cells'=>$records,'unassigned_word_ids'=>$unassigned];
        }
        return ['page'=>$p['page'],'state'=>$mapped?'POSITION_CANDIDATE':'HOLD','reason'=>$mapped?'NUMBERED_HEADER_CODE_ANCHORED_BANDS':'NO_CODE_ANCHORED_BANDS',
            'mapped_words'=>$mapped,'held_words'=>$n-$mapped,'header_word_ids'=>$profile['header_word_ids'],
            'column_bounds'=>$bounds,'bands'=>$out];
    }

    private static function cy(array $w):float{return ($w['box'][1]+$w['box'][3])/2;}
}
