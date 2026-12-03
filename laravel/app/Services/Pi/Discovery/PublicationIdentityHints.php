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
    /** Budget version candidate: same jurisdiction, fiscal year, family, distinct hash and explicit prior citation.
     * A legal amendment/consolidation decision is deliberately not inferred from a reference.
     */
    public function versionCandidate(array $base,array $amend,string $baseSha,string $amendSha):array
    {
        $a=$this->fromCatalogue($base,$baseSha);$b=$this->fromCatalogue($amend,$amendSha);
        $x=$a['headings'][0]??[];$y=$b['headings'][0]??[];
        $hold=['state'=>'VERSION_RELATION_HOLD','relation_admission'=>'NOT_PERFORMED','production_admission'=>'DENIED'];
        if($a['state']!=='CONTENT_HEADER_CANDIDATE'||$b['state']!=='CONTENT_HEADER_CANDIDATE'||$a['source_sha256']===$b['source_sha256']||$x['identity_key']===$y['identity_key']||$x['instrument']!==$y['instrument']||$x['issuer_text']!==$y['issuer_text']||!is_int($x['fiscal_year'])||$x['fiscal_year']!==$y['fiscal_year']||$x['instrument_year']>$y['instrument_year']||!in_array('APBD',$x['title_hints']['type_candidates'],true)||!in_array('APBD',$y['title_hints']['type_candidates'],true)||$x['title_hints']['version_hint']==='AMENDMENT_CANDIDATE'||$y['title_hints']['version_hint']!=='AMENDMENT_CANDIDATE')return $hold;
        $lines=[];$loc=[];
        foreach($amend['records'] as $r){
            if(($r['metadata']['page_quality']??null)!=='UNVERIFIED_TEXT_AVAILABLE'||!preg_match('~\Apdf#page=([1-3])/line=([1-9]\d*)\z~D',$r['locator'],$m))continue;
            $lines[(int)$m[1]][(int)$m[2]]=$r['text'];$loc[(int)$m[1]][(int)$m[2]]=$r['locator'];
        }
        ksort($lines);$all=[];$locators=[];
        foreach($lines as $p=>$v){ksort($v);foreach($v as $n=>$s){$all[]=$s;$locators[]=$loc[$p][$n];}}
        $text=trim(preg_replace('/\s+/u',' ',implode(' ',$all))??'');
        if(strlen($text)>40000||!preg_match('/\bMengingat\b\s*:?\s*(.*?)\bMEMUTUSKAN\b/iu',$text,$pre))return $hold;
        $citation=preg_quote($x['instrument'].' '.$x['issuer_text'],'~').'\s+NOMOR\s+0*'.preg_quote($x['number'],'~').'\s+TAHUN\s+'.(int)$x['instrument_year'].'\b';
        if(!preg_match('~'.$citation.'~iu',$pre[1],$match))return $hold;
        return ['state'=>'EXPLICIT_CITED_BUDGET_VERSION_CANDIDATE','base'=>$x,'amendment'=>$y,'citation_sha256'=>hash('sha256',$match[0]),'citation_sample_locators'=>$locators,'relation_admission'=>'NOT_PERFORMED','legal_effect'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
    }
    /**
     * Generic Perkada annex headers are not instrument aliases by default.
     * Require an explicit source-text bridge in the parent explanatory page,
     * exact number/year, date, jurisdiction and fiscal year in the annex header.
     */
    public function perkadaAnnexCandidate(array $parent,array $annex,string $parentSha,string $annexSha):array
    {
        $p=$this->fromCatalogue($parent,$parentSha);$a=$this->fromCatalogue($annex,$annexSha);
        $hold=['state'=>'ANNEX_RELATION_HOLD','relation_admission'=>'NOT_PERFORMED','production_admission'=>'DENIED'];
        $h=$p['headings'][0]??[];
        if($p['state']!=='CONTENT_HEADER_CANDIDATE'||$p['source_sha256']===$a['source_sha256']||($h['instrument']??null)!=='PERATURAN BUPATI'||!is_int($h['fiscal_year']??null)||!in_array('APBD',$h['title_hints']['type_candidates']??[],true))return $hold;
        $firstPage=static function(array $c):array{
            $lines=[];$loc=[];
            foreach($c['records'] as $r){
                if(($r['metadata']['page_quality']??null)!=='UNVERIFIED_TEXT_AVAILABLE'||!preg_match('~\Apdf#page=1/line=([1-9]\d*)\z~D',$r['locator'],$m)||(int)$m[1]>30)continue;
                $lines[(int)$m[1]]=$r['text'];$loc[(int)$m[1]]=$r['locator'];
            }
            ksort($lines);ksort($loc);
            return ['text'=>trim(preg_replace('/\s+/u',' ',implode(' ',$lines))??''),'locators'=>array_values($loc)];
        };
        $parentPage=$firstPage($parent);$annexPage=$firstPage($annex);
        $issuer=preg_quote($h['issuer_text'],'~');$number=preg_quote($h['number'],'~');$year=(int)$h['instrument_year'];$fy=(int)$h['fiscal_year'];
        // A generic designation is accepted only with the publisher's explicit bridge.
        $bridge='~\bPeraturan Kepala Daerah\s+yaitu\s+Peraturan Bupati\s+'.$issuer.'\s+Nomor\s+0*'.$number.'\s+Tahun\s+'.$year.'\s+pada tanggal\s+([0-9]{1,2}\s+[A-Za-z]+\s+'.$year.')\b~iu';
        if(!preg_match($bridge,$parentPage['text'],$m))return $hold;
        $date=preg_quote($m[1],'~');
        $pattern='~\A\s*(?:Lampiran\s+I\s*:?\s*)Peraturan Kepala Daerah\s+Nomor\s*:?\s*0*'.$number.'\s+Tahun\s+'.$year.'\s+Tanggal\s*:?\s*'.$date.'\s+KABUPATEN\s+'.$issuer.'\s+RINGKASAN\s+APBD\b.{0,350}?\bTAHUN ANGGARAN\s+'.$fy.'\b~iu';
        if(!preg_match($pattern,$annexPage['text'],$n))return $hold;
        return ['state'=>'EXPLICIT_PERKADA_BRIDGE_ANNEX_CANDIDATE','parent'=>$h,'annex_source_sha256'=>$a['source_sha256'],'annex_label'=>'LAMPIRAN I','annex_page'=>1,'date'=>$m[1],'parent_bridge_sha256'=>hash('sha256',$m[0]),'annex_heading_sha256'=>hash('sha256',$n[0]),'parent_bridge_locators'=>$parentPage['locators'],'annex_header_locators'=>$annexPage['locators'],'relation_admission'=>'NOT_PERFORMED','legal_authenticity'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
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
        $types=['KUA'=>'\bkua\b|kebijakan umum (?:anggaran|apbd)','PPAS'=>'\bppas\b|prioritas dan plafon anggaran','RPJPN'=>'\brpjpn\b|rencana pembangunan jangka panjang nasional','RPJMN'=>'\brpjmn\b|rencana pembangunan jangka menengah nasional','RPJPD'=>'\brpjpd\b|rencana pembangunan jangka panjang daerah','RKP'=>'\brkp\b|rencana kerja pemerintah(?!\s+daerah)\b','APBN'=>'\bapbn\b|anggaran pendapatan dan belanja negara','RPJMD'=>'\brpjmd\b|rencana pembangunan jangka menengah daerah','RKPD'=>'\brkpd\b|rencana kerja pemerintah daerah','RENJA'=>'\brenja\b|rencana kerja perangkat daerah','RENSTRA'=>'\brenstra\b|rencana strategis','DIP'=>'\bdaftar informasi publik\b','RKA'=>'\brka\b','DPA'=>'\bdpa\b','LKPD'=>'\blkpd\b|laporan keuangan pemerintah daerah','APBD'=>'\bapbd\b|anggaran pendapatan dan belanja daerah','LRA'=>'\blra\b|laporan realisasi anggaran','LPPD'=>'\blppd\b|laporan penyelenggaraan pemerintah(?:an)? daerah','LAKIP'=>'\blakip\b|\blkjip\b|laporan akuntabilitas','RUP'=>'\brup\b|rencana umum pengadaan'];
        $hits=[];foreach($types as $type=>$pattern)if(preg_match('~'.$pattern.'~u',$s))$hits[]=$type;
        // A KUA/PPAS title can legitimately contain APBD; do not collapse KUA and PPAS.
        if(in_array('KUA',$hits,true)||in_array('PPAS',$hits,true))$hits=array_values(array_diff($hits,['APBD']));
        $hint=mb_strtolower($label.' '.rawurldecode(parse_url($url,PHP_URL_PATH)??''));
        return ['type_candidates'=>$hits,'version_hint'=>preg_match('/\bperubahan\b|\bp-ppas\b|\bp-kua\b/u',$hint)?'AMENDMENT_CANDIDATE':'UNRESOLVED','label_year_hints'=>array_values(array_unique(preg_match_all('/\b20\d{2}\b/u',$label,$m)?$m[0]:[])),'identity_state'=>'LABEL_HINT_ONLY','annex_hint'=>(bool)preg_match('/\blampiran\b/u',$hint)];
    }
}
