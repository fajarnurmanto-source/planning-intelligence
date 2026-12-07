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
    private function isHeldUnifiedCell(array $catalogue,array $record):bool
    {
        if(($record['kind']??null)!=='pdf_engine_unverified_cell')return false;
        if(($catalogue['coverage']['scope']??null)!=='UNIFIED_PDF_ENGINE'
            ||!preg_match('~\Apdf#page=([1-9]\d*)/block=([1-9]\d*)/engine-cell=([1-9]\d*)\z~D',$record['locator'],$m)
            ||($record['metadata']['page']??null)!==(int)$m[1]
            ||($record['metadata']['engine_cell_index']??null)!==(int)$m[3]
            ||($record['metadata']['structure_state']??null)!=='STRUCTURE_REVIEW_REQUIRED'
            ||($record['metadata']['table_locator']??null)!=='pdf#page='.$m[1].'/block='.$m[2])
            throw new \RuntimeException('IDENTITY_LOCATOR_HOLD');
        foreach($catalogue['coverage']['table_holds']??[] as $hold){
            if(($hold['locator']??null)===$record['metadata']['table_locator']
                &&($hold['page']??null)===(int)$m[1]
                &&($hold['state']??null)==='STRUCTURE_REVIEW_REQUIRED'
                &&is_int($hold['reported_cells']??null)&&(int)$m[3]<=$hold['reported_cells'])return true;
        }
        throw new \RuntimeException('IDENTITY_LOCATOR_HOLD');
    }

    public function fromCatalogue(array $catalogue,string $expectedSha):array
    {
        $sha=strtoupper($expectedSha);
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||($catalogue['source_sha256']??null)!==$sha||($catalogue['format']??null)!=='pdf'||!in_array($catalogue['coverage']['scope']??null,['ALL_NATIVE_TEXT_LINES','NATIVE_PREFIX_PAGE_SAMPLE','UNIFIED_PDF_ENGINE'],true))throw new \RuntimeException('IDENTITY_CATALOGUE_HOLD');
        // Existing search validates fragment hashes, IDs and locator uniqueness, including nonmatches.
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->search($catalogue,'nomor',1);
        $pages=[];$locators=[];
        $unified=($catalogue['coverage']['scope']??null)==='UNIFIED_PDF_ENGINE';
        foreach($catalogue['records'] as $r){
            if($unified&&($r['kind']??null)==='pdf_engine_table_row')continue;
            if($unified&&$this->isHeldUnifiedCell($catalogue,$r))continue;
            if($unified){
                if(($r['kind']??null)!=='pdf_engine_text'||!preg_match('~\Apdf#page=([1-9]\d*)/block=([1-9]\d*)\z~D',$r['locator'],$m)
                    ||($r['metadata']['page']??null)!==(int)$m[1])throw new \RuntimeException('IDENTITY_LOCATOR_HOLD');
                if(\App\Services\Pi\Development\PdfCoordinateEvidence::encodingSignals($r['text']))continue;
            }else{
                if(($r['kind']??null)!=='pdf_native_text_line'||!preg_match('~\Apdf#page=([1-9]\d*)/line=([1-9]\d*)\z~D',$r['locator'],$m))throw new \RuntimeException('IDENTITY_LOCATOR_HOLD');
                if(($r['metadata']['page_quality']??null)!=='UNVERIFIED_TEXT_AVAILABLE')continue;
            }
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

    /**
     * Link explicit single-line local instrument citations to a bounded set of
     * existing byte-pinned catalogues. No acquisition, title similarity,
     * jurisdiction inference, version selection or legal-effect certification.
     */
    public function explicitReferences(array $source,array $targets):array
    {
        $reader=new \App\Services\Pi\Development\DocumentEvidenceCatalogue;
        $quality=static fn(array $r):bool=>(($r['metadata']['page_quality']??null)==='UNVERIFIED_TEXT_AVAILABLE'||($r['kind']??null)==='pdf_engine_text')
            &&!\App\Services\Pi\Development\PdfCoordinateEvidence::encodingSignals($r['text']);
        $contract=static function(array $c):void{
            if(($c['format']??null)!=='pdf'||!preg_match('/\A[A-F0-9]{64}\z/D',$c['source_sha256']??'')
                ||(!(
                    ($c['coverage']['scope']??null)==='UNIFIED_PDF_ENGINE'
                    &&($c['coverage']['complete_document_scope']??false)===true
                )&&(
                    ($c['coverage']['scope']??null)!=='ALL_NATIVE_TEXT_LINES'
                    ||($c['coverage']['native_line_count']??null)!==($c['fragment_count']??null)
                    ||($c['coverage']['omitted_native_lines']??null)!==0
                )))
                throw new \RuntimeException('PI_REFERENCE_CATALOGUE_SCOPE_HOLD');
        };
        $contract($source);
        if(!array_is_list($targets)||count($targets)>20)throw new \RuntimeException('PI_REFERENCE_TARGET_LIMIT_HOLD');
        $reader->search($source,'nomor',1);
        $index=[];$seen=[$source['source_sha256']=>true];$records=$source['fragment_count'];$bytes=0;
        foreach($source['records'] as $r)$bytes+=strlen($r['text']);
        if($bytes>48000000)throw new \RuntimeException('PI_REFERENCE_RESOURCE_HOLD');
        $targetHolds=[];
        foreach($targets as $c){
            $contract($c);$sha=$c['source_sha256'];
            if(isset($seen[$sha]))throw new \RuntimeException('PI_REFERENCE_DUPLICATE_SOURCE_HOLD');
            $seen[$sha]=true;$records+=$c['fragment_count'];
            if($records>50000)throw new \RuntimeException('PI_REFERENCE_RESOURCE_HOLD');
            $identity=$this->fromCatalogue($c,$sha);
            $byLocator=[];
            foreach($c['records'] as $r){
                $bytes+=strlen($r['text']);$byLocator[$r['locator']]=$r;
            }
            if($bytes>48000000)throw new \RuntimeException('PI_REFERENCE_RESOURCE_HOLD');
            if($identity['state']!=='CONTENT_HEADER_CANDIDATE'){
                $targetHolds[]=['source_sha256'=>$sha,'reason'=>'IDENTITY_REVIEW_HOLD'];continue;
            }
            $h=$identity['headings'][0];$clean=true;$evidence=[];
            foreach($h['locators'] as $loc){
                if(!isset($byLocator[$loc])||!$quality($byLocator[$loc])){$clean=false;break;}
                $evidence[]=$byLocator[$loc]['evidence_id'];
            }
            if(!$clean||!$evidence){
                $targetHolds[]=['source_sha256'=>$sha,'reason'=>'TARGET_HEADER_REVIEW_HOLD'];continue;
            }
            $index[$h['identity_key']][]=['document_id'=>$c['document_id'],'source_sha256'=>$sha,
                'heading_page'=>$h['page'],'heading_evidence_ids'=>$evidence,'heading_sha256'=>$h['heading_sha256']];
        }
        $relations=[];$unreviewed=0;
        $pattern='/\b(PERATURAN\h+(?:DAERAH|WALI\h*KOTA|BUPATI|GUBERNUR)|KEPUTUSAN\h+(?:WALI\h*KOTA|BUPATI|GUBERNUR|KEPALA\h+[A-Z ]{2,70}))\h+([A-Z][A-Z .-]{2,80}?)\h+NOMOR\h+([0-9][0-9A-Z.\/-]{0,30})\h+TAHUN\h+(20\d{2})\b/iu';
        foreach($source['records'] as $r){
            if(($source['coverage']['scope']??null)==='UNIFIED_PDF_ENGINE'&&($r['kind']??null)==='pdf_engine_table_row')continue;
            if($this->isHeldUnifiedCell($source,$r)){$unreviewed++;continue;}
            if(!in_array($r['kind']??null,['pdf_native_text_line','pdf_engine_text'],true))throw new \RuntimeException('PI_REFERENCE_SOURCE_KIND_HOLD');
            if(!$quality($r)){$unreviewed++;continue;}
            preg_match_all($pattern,$r['text'],$hits,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
            foreach($hits as $m){
                if(count($relations)>=10000)throw new \RuntimeException('PI_REFERENCE_RELATION_LIMIT_HOLD');
                $key=['instrument'=>mb_strtoupper($m[1][0]),'issuer_text'=>mb_strtoupper(trim($m[2][0])),
                    'number'=>ctype_digit($m[3][0])?(ltrim($m[3][0],'0')?:'0'):$m[3][0],
                    'instrument_year'=>(int)$m[4][0]];
                $identityKey=hash('sha256',json_encode($key,JSON_THROW_ON_ERROR));
                $matches=$index[$identityKey]??[];
                $state=count($matches)===1?'EXPLICIT_REFERENCE_CANDIDATE':(count($matches)>1?'MULTIPLE_TARGETS_REVIEW_REQUIRED':'UNRESOLVED_TARGET_HOLD');
                $relations[]=['identity'=>$key,'identity_key'=>$identityKey,'source_evidence_id'=>$r['evidence_id'],
                    'source_locator'=>$r['locator'],'source_text_sha256'=>$r['text_sha256'],
                    'citation_raw'=>$m[0][0],'character_offset'=>mb_strlen(substr($r['text'],0,$m[0][1]),'UTF-8'),
                    'state'=>$state,'targets'=>$matches,'relation_admission'=>'NOT_PERFORMED','legal_effect'=>'NOT_ASSESSED'];
            }
        }
        return ['schema'=>'PI_EXPLICIT_DOCUMENT_REFERENCES_V1','source_sha256'=>$source['source_sha256'],
            'target_scope_count'=>count($targets),'target_holds'=>$targetHolds,'unreviewed_source_lines'=>$unreviewed,
            'relations'=>$relations,'scope'=>'SINGLE_LINE_EXPLICIT_LOCAL_INSTRUMENT_IDENTITY_ONLY',
            'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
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
