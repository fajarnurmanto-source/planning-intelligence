<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Label hints are never promoted to content-verified identity. */
final class PublicationIdentityHints
{
    /**
     * Reuse native evidence catalogue, not quarantine extraction. Returns textual
     * identity candidates only. The caller supplies an existing authorized catalogue
     * and expected source byte hash; never grants rights or extraction authorization.
     */
    public function fromCatalogue(array $catalogue,string $expectedSha):array
    {
        $sha=strtoupper($expectedSha);
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||($catalogue['source_sha256']??null)!==$sha||($catalogue['format']??null)!=='pdf'||!in_array($catalogue['coverage']['scope']??null,['ALL_NATIVE_TEXT_LINES','NATIVE_PREFIX_PAGE_SAMPLE'],true))throw new \RuntimeException('IDENTITY_CATALOGUE_HOLD');
        // Existing search validates fragment hashes, IDs and locator uniqueness, including nonmatches.
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->search($catalogue,'nomor',1);
        $pages=[];$locators=[];
        foreach($catalogue['records'] as $r){
            if(($r['kind']??null)!=='pdf_native_text_line'||!preg_match('~\Apdf#page=([1-9]\d*)/line=([1-9]\d*)\z~D',$r['locator'],$m))throw new \RuntimeException('IDENTITY_LOCATOR_HOLD');
            if(($r['metadata']['page_quality']??null)!=='UNVERIFIED_TEXT_AVAILABLE')continue;
            $p=(int)$m[1];$line=(int)$m[2];
            if($line>60)continue;
            $pages[$p][$line]=$r['text'];$locators[$p][$line]=$r['locator'];
        }
        $headings=[];$annexes=[];
        foreach($pages as $p=>$lines){
            ksort($lines);
            // Official covers often precede the instrument heading with SALINAN and issuer lines.
            // Select only a heading near the start of a page, never a citation deep in the body.
            $nonempty=array_filter($lines,static fn(string $s):bool=>trim($s)!=='');
            $start=null;$prefix=[];
            foreach(array_slice($nonempty,0,12,true) as $n=>$line){
                if(preg_match('/^\s*(?:LAMPIRAN(?:\s+[IVXLCDM0-9]+)?(?:\s|$)|PERATURAN\s+(?:DAERAH|WALI\s*KOTA|BUPATI|GUBERNUR)\b|KEPUTUSAN\s+(?:WALI\s*KOTA|BUPATI|GUBERNUR|KEPALA)\b)/iu',$line)){
                    $start=$n;break;
                }
                $prefix[]=$line;
            }
            if($start===null||preg_match('/\bRANCANGAN\b/iu',implode(' ',$prefix)))continue;
            if($p>3&&!preg_match('/^\s*LAMPIRAN\b/iu',$lines[$start]))continue;
            $selected=array_filter($lines,static fn($n)=>$n>=$start,ARRAY_FILTER_USE_KEY);
            $text=trim(preg_replace('/\s+/u',' ',implode(' ',$selected))??'');
            if(strlen($text)>12000)$text=substr($text,0,12000);
            if(!preg_match('/\A(LAMPIRAN(?:\s+[IVXLCDM0-9]+)?\s+)?(PERATURAN\s+(?:DAERAH|WALI\s*KOTA|BUPATI|GUBERNUR)|KEPUTUSAN\s+(?:WALI\s*KOTA|BUPATI|GUBERNUR|KEPALA\s+[A-Z ]{2,70}))\s+([A-Z][A-Z .-]{2,80}?)\s+NOMOR\s+([0-9][0-9A-Z.\/-]{0,30})\s+TAHUN\s+(20\d{2})\b/iu',$text,$m))continue;
            $identity=['instrument'=>mb_strtoupper($m[2]),'issuer_text'=>mb_strtoupper(trim($m[3])),'number'=>ctype_digit($m[4])?(ltrim($m[4],'0')?:'0'):$m[4],'instrument_year'=>(int)$m[5]];
            $id=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
            $row=$identity+['identity_key'=>$id,'source_sha256'=>$sha,'page'=>$p,'locators'=>array_values(array_intersect_key($locators[$p],$selected)),'heading_sha256'=>hash('sha256',$m[0]),'state'=>'CONTENT_TEXT_CANDIDATE'];
            if(trim($m[1]??'')!==''){$annexes[]=$row+['annex_label'=>trim($m[1])];continue;}
            $title=preg_split('/\b(?:DENGAN RAHMAT|MENIMBANG|MENGINGAT|MEMUTUSKAN)\b/iu',substr($text,strlen($m[0])))[0]??'';
            $row['title_hints']=$this->classify($title,'');
            $row['fiscal_year']=null;
            if(preg_match('/\bTAHUN\s+ANGGARAN\s+(20\d{2})\b/iu',$title,$fy))$row['fiscal_year']=(int)$fy[1];
            $headings[$id]=$row;
        }
        $embedded=[];
        if(count($headings)===1){
            $head=reset($headings);
            foreach($annexes as $annex)if($annex['identity_key']===$head['identity_key']&&$annex['page']!==$head['page'])$embedded[]=['state'=>'EMBEDDED_EXPLICIT_HEADER_MATCH_CANDIDATE','parent_page'=>$head['page'],'annex_page'=>$annex['page'],'annex_label'=>$annex['annex_label'],'identity_key'=>$head['identity_key'],'relation_admission'=>'NOT_PERFORMED'];
        }
        return ['state'=>count($headings)===1?'CONTENT_HEADER_CANDIDATE':'IDENTITY_REVIEW_HOLD','source_sha256'=>$sha,'coverage'=>$catalogue['coverage'],'headings'=>array_values($headings),'annex_references'=>$annexes,'embedded_annex_candidates'=>$embedded,'legal_authenticity'=>'NOT_ASSESSED','rights'=>'UNASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
    /** Match explicit parent identity across different source hashes; no title/filename inference. */
    public function annexCandidate(array $parent,array $annex):array
    {
        $head=$parent['headings']??[];$refs=$annex['annex_references']??[];
        if(count($head)!==1||count($refs)!==1||($parent['source_sha256']??null)===($annex['source_sha256']??null)||($head[0]['identity_key']??null)!==($refs[0]['identity_key']??null))return ['state'=>'ANNEX_RELATION_HOLD','production_admission'=>'DENIED'];
        return ['state'=>'EXPLICIT_HEADER_MATCH_CANDIDATE','parent'=>$head[0],'annex'=>$refs[0],'relation_admission'=>'NOT_PERFORMED','production_admission'=>'DENIED'];
    }
    public function classify(string $label,string $url):array
    {
        $s=mb_strtolower($label);
        $types=['KUA'=>'\bkua\b|kebijakan umum (?:anggaran|apbd)','PPAS'=>'\bppas\b|prioritas dan plafon anggaran','RPJMD'=>'\brpjmd\b|rencana pembangunan jangka menengah daerah','RKPD'=>'\brkpd\b|rencana kerja pemerintah daerah','RENJA'=>'\brenja\b|rencana kerja perangkat daerah','RENSTRA'=>'\brenstra\b|rencana strategis','DIP'=>'\bdaftar informasi publik\b','RKA'=>'\brka\b','DPA'=>'\bdpa\b','LKPD'=>'\blkpd\b|laporan keuangan pemerintah daerah','APBD'=>'\bapbd\b|anggaran pendapatan dan belanja daerah','LRA'=>'\blra\b|laporan realisasi anggaran','LPPD'=>'\blppd\b|laporan penyelenggaraan pemerintah(?:an)? daerah','LAKIP'=>'\blakip\b|\blkjip\b|laporan akuntabilitas','RUP'=>'\brup\b|rencana umum pengadaan'];
        $hits=[];foreach($types as $type=>$pattern)if(preg_match('~'.$pattern.'~u',$s))$hits[]=$type;
        // A KUA/PPAS title can legitimately contain APBD; do not collapse KUA and PPAS.
        if(in_array('KUA',$hits,true)||in_array('PPAS',$hits,true))$hits=array_values(array_diff($hits,['APBD']));
        $hint=mb_strtolower($label.' '.rawurldecode(parse_url($url,PHP_URL_PATH)??''));
        return ['type_candidates'=>$hits,'version_hint'=>preg_match('/\bperubahan\b|\bp-ppas\b|\bp-kua\b/u',$hint)?'AMENDMENT_CANDIDATE':'UNRESOLVED','label_year_hints'=>array_values(array_unique(preg_match_all('/\b20\d{2}\b/u',$label,$m)?$m[0]:[])),'identity_state'=>'LABEL_HINT_ONLY','annex_hint'=>(bool)preg_match('/\blampiran\b/u',$hint)];
    }
}
