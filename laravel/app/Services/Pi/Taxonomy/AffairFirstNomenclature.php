<?php

namespace App\Services\Pi\Taxonomy;

use JsonException;
use RuntimeException;

/**
 * Read-only affairs-first classifier; contains no network, database, promotion or legal verdict.
 */
final class AffairFirstNomenclature
{
    public function __construct(private readonly string $path) {}

    /** @return array<string, mixed> */
    public function catalogue(): array
    {
        $data = $this->load();
        return [
            'schema' => 'PI_AFFAIRS_CATALOGUE_V1',
            'affairs' => $data['affairs'],
            'nomenclature' => $data['nomenclature'],
            'sources' => $data['sources'],
            'official_version_inventory' => $data['official_version_inventory']??null,
            'selected_indicator_definition_formula_evidence' => $data['selected_indicator_definition_formula_evidence']??[],
            'coverage' => [
                'concurrent_affair_categories' => 32,
                'local_observations' => count($data['nomenclature']),
                'national_master_codes_verified' => 0,
                'national_nomenclature_complete' => false,
            ],
            'gates' => $data['gates'],
        ];
    }

    /** Match the exact pinned source and full normalized indicator label.
     * This is not a cross-jurisdiction definition or an indicator crosswalk. */
    public function reviewPinnedIndicatorDefinition(string $sha,string $indicator):array
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||strlen($indicator)>2000||!preg_match('//u',$indicator))
            throw new RuntimeException('PI_INDICATOR_DEFINITION_QUERY_HOLD');
        $norm=static fn(string $s):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$s)??''));
        $matches=[];
        foreach($this->load()['selected_indicator_definition_formula_evidence']??[] as $receipt){
            if($receipt['source_sha256']!==$sha)continue;
            foreach($receipt['observations'] as $obs){
                if($norm($obs['indicator']['literal'])!==$norm($indicator))continue;
                $matches[]=['source_sha256'=>$sha,'source_url'=>$receipt['source_url'],'page'=>$receipt['page'],'jurisdiction'=>$receipt['jurisdiction'],'observation'=>$obs];
            }
        }
        return ['schema'=>'PI_PINNED_INDICATOR_DEFINITION_REVIEW_V1',
            'state'=>count($matches)===1?'UNIQUE_PINNED_DEFINITION_FORMULA_CANDIDATE':($matches?'AMBIGUOUS_PINNED_DEFINITION_CANDIDATES':'NO_PINNED_DEFINITION_FORMULA_MATCH'),
            'matches'=>$matches,'indicator_identity'=>'NOT_ESTABLISHED','measurement_applicability'=>'NOT_ESTABLISHED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function assertIndicatorDefinitionFormulaEvidence(array $data):void
    {
        $items=$data['selected_indicator_definition_formula_evidence']??[];
        $hold=static function():never{throw new RuntimeException('PI_INDICATOR_DEFINITION_FORMULA_EVIDENCE_HOLD');};
        if(!is_array($items)||!array_is_list($items)||count($items)>32)$hold();
        $seen=[];
        $cell=static function(mixed $c)use($hold):array{
            if(!is_array($c)||!is_int($c['row']??null)||$c['row']<1||$c['row']>10000
                ||!is_int($c['column']??null)||$c['column']<1||$c['column']>200
                ||!is_string($c['literal']??null)||trim($c['literal'])===''||strlen($c['literal'])>4000
                ||($c['literal_sha256']??null)!==strtoupper(hash('sha256',$c['literal']))
                ||!is_array($c['bbox']??null)||!array_is_list($c['bbox'])||count($c['bbox'])!==4)$hold();
            $b=$c['bbox'];foreach($b as $v)if(!is_numeric($v)||!is_finite((float)$v))$hold();
            if($b[0]>=$b[2]||$b[1]>=$b[3])$hold();
            return $b;
        };
        foreach($items as $r){
            if(!is_array($r)||($r['schema']??null)!=='PI_SELECTED_INDICATOR_DEFINITION_FORMULA_RECEIPT_V1'
                ||!preg_match('/\A[A-F0-9]{64}\z/D',$r['source_sha256']??'')
                ||!$this->safeSource($r['source_url']??null)||($r['jurisdiction']??null)!=='YOGYAKARTA'
                ||!is_int($r['physical_pages']??null)||!is_int($r['page']??null)||$r['page']<1||$r['page']>$r['physical_pages']
                ||!is_string($r['observed_on']??null)||!$this->validDate($r['observed_on'])
                ||($r['indicator_identity']??null)!=='NOT_ESTABLISHED'||($r['numeric_admission']??null)!==0||($r['production_admission']??null)!=='DENIED'
                ||!is_array($r['observations']??null)||!array_is_list($r['observations'])||!$r['observations']||count($r['observations'])>32)$hold();
            foreach($r['observations'] as $o){
                if(($o['state']??null)!=='EXACT_SELECTED_DEFINITION_FORMULA_CELL_SCOPE'
                    ||($o['indicator_identity']??null)!=='NOT_ESTABLISHED'||($o['measurement_applicability']??null)!=='NOT_ESTABLISHED'
                    ||!is_array($o['headers']??null)||count($o['headers'])!==3)$hold();
                $i=$cell($o['indicator']??null);$def=$cell($o['definition']??null);$f=$cell($o['formula']??null);
                foreach(['Indikator Kinerja','Definisi Operasional','Formula Perhitungan'] as $j=>$name){
                    $h=$o['headers'][$j];$hb=$cell($h);
                    $body=[$i,$def,$f][$j];
                    if($h['literal']!==$name||$h['row']>=[$o['indicator'],$o['definition'],$o['formula']][$j]['row']
                        ||abs($hb[0]-$body[0])>2||abs($hb[2]-$body[2])>2)$hold();
                }
                if(abs($i[2]-$def[0])>2||abs($def[2]-$f[0])>2||abs($i[1]-$def[1])>2
                    ||abs($i[3]-$def[3])>2||abs($i[1]-$f[1])>2||$f[3]>$i[3]+2)$hold();
                $k=$r['source_sha256'].'|'.$r['page'].'|'.$o['indicator']['row'].'|'.$o['indicator']['column'];
                if(isset($seen[$k]))$hold();$seen[$k]=true;
            }
        }
    }

    /** @return array<string, mixed> */
    public function classify(string $code, int $year): array
    {
        if (! preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/', $code)
            || $year < 2000 || $year > 2100) {
            throw new RuntimeException('INVALID_CODE_OR_YEAR');
        }
        return $this->classifyLoaded($code, $year, $this->load());
    }

    private function classifyLoaded(string $code, int $year, array $data): array
    {
        // Resolve temporal scope before selecting a record. Registry order is
        // not evidence of precedence or of a legal amendment.
        $exactRows=[];$prefixRows=[];
        foreach ($data['nomenclature'] as $item) {
            if ($item['code'] === $code) $exactRows[]=$item;
            elseif (str_starts_with($code,$item['code'].'.')) $prefixRows[]=$item;
        }
        // A historical exact code blocks substitution by a parent. Expose
        // same-year parent hints separately rather than inventing continuity.
        $pool=$exactRows ?: $prefixRows;
        $matchType=$exactRows?'EXACT':($prefixRows?'PREFIX':'NONE');
        $parentHints=array_values(array_filter($prefixRows,static fn($item)=>$item['year']===$year));
        if($parentHints){
            $longest=max(array_map(static fn($item)=>strlen($item['code']),$parentHints));
            $parentHints=array_values(array_filter($parentHints,static fn($item)=>strlen($item['code'])===$longest));
        }
        $sameYear=array_values(array_filter($pool,static fn($item)=>$item['year']===$year));
        if ($matchType==='PREFIX' && $sameYear) {
            $length=max(array_map(static fn($item)=>strlen($item['code']),$sameYear));
            $sameYear=array_values(array_filter($sameYear,static fn($item)=>strlen($item['code'])===$length));
        }
        $sort=static function(array $a,array $b):int {
            return [$a['year'],$a['version'],$a['code']] <=> [$b['year'],$b['version'],$b['code']];
        };
        usort($sameYear,$sort);usort($pool,$sort);usort($parentHints,$sort);
        $match=count($sameYear)===1?$sameYear[0]:null;
        $status= !$pool?'ABSTAIN_UNMAPPED':(!$sameYear?'YEAR_SCOPE_REVIEW_REQUIRED':
            (count($sameYear)>1?'VERSION_SCOPE_REVIEW_REQUIRED':
            ($matchType==='PREFIX'?'PARENT_PREFIX_CANDIDATE':
            ($match['status']==='PREFIX_DERIVED_REVIEW_REQUIRED'?'PREFIX_DERIVED_REVIEW_REQUIRED':'EXACT_LOCAL_OBSERVATION'))));
        $sectoral = [];
        if ($match !== null) {
            foreach ($data['sectoral_triggers'] as $trigger) {
                if ($trigger['affair_id'] === $match['affair_id']
                    && ($code === $trigger['code_prefix']
                        || str_starts_with($code, $trigger['code_prefix'].'.'))) {
                    $sectoral[] = $trigger;
                }
            }
        }

        return [
            'schema' => 'PI_AFFAIR_FIRST_CLASSIFICATION_V1',
            'code' => $code, 'document_year' => $year, 'status' => $status,
            'match_type' => $matchType,
            'same_year_candidates' => $sameYear,
            'same_year_parent_review'=>['state'=>count($parentHints)===1?'LONGEST_PREFIX_HINT_ONLY':($parentHints?'AMBIGUOUS_LONGEST_PREFIX_HINTS':'NO_SAME_YEAR_PARENT_HINT'),
                'candidates'=>$parentHints,'hierarchy_membership'=>'NOT_VERIFIED','substitution_authorized'=>false],
            'other_year_observations' => array_values(array_filter($pool,static fn($item)=>$item['year']!==$year)),
            'match' => $match, 'sectoral_discovery_candidates' => $sectoral,
            'national_master_verified' => false, 'authority' => 'NOT_ASSESSED',
            'legal_applicability' => 'NOT_ASSESSED', 'production_admission' => 'DENIED',
        ];
    }

    /** Official selected rows are a documentary hierarchy candidate, not an
     * effective-year resolution. Never infer national coverage or substitute
     * a historical instrument for the target year's nomenclature. */
    private function officialHierarchyReview(array $data,string $code):array
    {
        $out=['state'=>'NO_SELECTED_OFFICIAL_HIERARCHY_MATCH','observations'=>[],
            'effective_version_selected'=>false,'hierarchy_membership'=>'NOT_VERIFIED',
            'national_master_verified'=>false,'legal_applicability'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $e=$data['selected_official_hierarchy_evidence']??null;
        if($e===null)return $out;
        $matches=array_values(array_filter($e['observations'],static fn($r)=>$r['code']===$code||str_starts_with($code,$r['code'].'.')));
        if(!$matches)return $out;
        return array_replace($out,['state'=>'EXACT_SELECTED_OFFICIAL_HIERARCHY_LITERAL_REVIEW_REQUIRED',
            'source_url'=>$e['source_url'],'source_sha256'=>$e['source_sha256'],'instrument_id'=>$e['instrument_id'],
            'observed_on'=>$e['observed_on'],'qualification_receipt'=>$e['qualification_receipt'],'observations'=>$matches]);
    }

    private function assertOfficialHierarchyEvidence(array $data):void
    {
        if(!array_key_exists('selected_official_hierarchy_evidence',$data))return;
        $e=$data['selected_official_hierarchy_evidence'];
        $hold=static function():void{throw new RuntimeException('OFFICIAL_HIERARCHY_LITERAL_HOLD');};
        if(!is_array($e)||($e['schema']??null)!=='PI_SELECTED_OFFICIAL_HIERARCHY_EVIDENCE_V1'
            ||!is_string($e['observed_on']??null)||!$this->validDate($e['observed_on'])
            ||!is_string($e['qualification_receipt']??null)||!preg_match('~\Aqualification/[a-z0-9-]+/[a-z0-9-]+\.json\z~D',$e['qualification_receipt'])
            ||($e['national_master_verified']??null)!==false||($e['hierarchy_membership']??null)!=='NOT_VERIFIED'
            ||($e['legal_applicability']??null)!=='NOT_ASSESSED'||($e['numeric_admission']??null)!==0||($e['production_admission']??null)!=='DENIED'
            ||!is_array($e['observations']??null)||!array_is_list($e['observations'])||count($e['observations'])!==3)$hold();
        $instruments=array_values(array_filter($data['official_version_inventory']['instruments']??[],static fn($v)=>$v['id']===($e['instrument_id']??null)));
        $pin=$instruments[0]['source_pdf_pin']??null;
        if(count($instruments)!==1||!is_array($pin)||($e['source_url']??null)!==$pin['url']||($e['source_sha256']??null)!==$pin['sha256'])$hold();
        $previous=null;$page=null;$lastRow=null;
        foreach($e['observations'] as $i=>$r){
            if(!is_array($r)||($r['kind']??null)!==['PROGRAM','ACTIVITY','SUBACTIVITY'][$i]
                ||($r['state']??null)!=='EXACT_DUAL_PARSER_SELECTED_ROW'||!is_int($r['page']??null)||$r['page']<1||$r['page']>$pin['physical_pages']
                ||!is_int($r['row']??null)||$r['row']<1||!is_string($r['code']??null)
                ||!is_array($r['cells']??null)||!array_is_list($r['cells'])||count($r['cells'])!==$i+4)$hold();
            if($previous!==null&&(!str_starts_with($r['code'],$previous.'.')||$r['page']!==$page||$r['row']!==$lastRow+1))$hold();
            $parts=[];$lastCol=0;
            foreach($r['cells'] as $j=>$c){
                if(!is_int($c['column']??null)||$c['column']<=$lastCol||!is_string($c['literal']??null)||trim($c['literal'])===''
                    ||($c['literal_sha256']??null)!==strtoupper(hash('sha256',$c['literal']))
                    ||!is_array($c['bbox']??null)||count($c['bbox'])!==4)$hold();
                foreach($c['bbox'] as $v)if(!is_int($v)&&!is_float($v))$hold();
                if($c['bbox'][0]>=$c['bbox'][2]||$c['bbox'][1]>=$c['bbox'][3])$hold();
                if($j<count($r['cells'])-1){
                    if(!preg_match('/\A\d+(?:\.\d+)*\z/D',$c['literal']))$hold();
                    $parts[]=$c['literal'];
                }
                $lastCol=$c['column'];
            }
            if(implode('.',$parts)!==$r['code'])$hold();
            $previous=$r['code'];$page=$r['page'];$lastRow=$r['row'];
        }
    }

    /** Compare a planning target year to the existing local reference
     * registry. This is not the document issue year, a PIT reconstruction,
     * or a legal determination of an effective nomenclature version. */
    private function annualPolicyEvidence(array $data):array
    {
        $e=$data['selected_annual_policy_source_evidence']??null;
        if($e!==['schema'=>'PI_ANNUAL_POLICY_SOURCE_EVIDENCE_V1','observed_on'=>'2026-12-17','coverage'=>'FOUR_SELECTED_OFFICIAL_PUBLIC_COPIES_NOT_EXHAUSTIVE','documents'=>[['id'=>'RKPD2026','family'=>'RKPD','target_year'=>2026,'instrument'=>'Permendagri 10/2025','publication_year'=>2025,'number'=>10,'stage'=>'PUBLISHED_COPY','issue_date'=>'2025-06-23','promulgation_date'=>'2025-06-23','declared_effective_date'=>'2025-06-23','effective_basis'=>'PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY','observed_on'=>'2026-12-17','metadata_url'=>'https://peraturan.bpk.go.id/Details/321470/permendagri-no-10-tahun-2025','source_url'=>'https://peraturan.bpk.go.id/Download/383215/Permendagri%20Nomor%2010%20Tahun%202025.pdf','sha256'=>'31ca28ddfa4ca837e8209a6c72f82159fb88ae7f3e82a2a3c83fd23524660274','bytes'=>2630845,'pages'=>133,'signature_authentication'=>'NOT_PERFORMED','date_metadata_note'=>'PRINTED_DATE_TEXT_OBSERVED','cover'=>['page'=>1,'normalized_text_sha256'=>'aff3c6a8028bf5629dd632651b61b0c6762b6321e86935a5b49533ed20bb90c8','marker'=>'NOMOR 10 TAHUN 2025'],'issue'=>['page'=>12,'normalized_text_sha256'=>'7918d567c11f1dc4f37aab8eb7f6fea3bc9f6c0fe3faacfd3bc6d911085891b6','marker'=>'23 Juni 2025'],'promulgation'=>['page'=>12,'normalized_text_sha256'=>'7918d567c11f1dc4f37aab8eb7f6fea3bc9f6c0fe3faacfd3bc6d911085891b6','marker'=>'23 Juni 2025'],'effect'=>['page'=>11,'normalized_text_sha256'=>'959a9ceb6dd213163d52a340259cb8524b9635a5be10f70c101590e81110c160','marker'=>'mulai berlaku'],'annex'=>['page'=>13,'normalized_text_sha256'=>'0d222ffae42214a7986e9c2c13a81bfdf50d5c58d33ed7e2ad0a300d70e072e3','marker'=>'LAMPIRAN'],'clauses'=>[['topic'=>'RPJMD_BASIS','locator'=>'Pasal 2 ayat (1)','meaning'=>'Berpedoman visi, misi dan program kepala daerah terpilih dalam RPJMD 2025–2029.','witness'=>['page'=>4,'normalized_text_sha256'=>'f8af8d4bf074c7b152c608ebdb695167d42c6a3eb39a669caf361e9ea9a04a8b','marker'=>'RPJMD 2025-2029']],['topic'=>'RENJA_BASIS','locator'=>'Pasal 3 ayat (1)','meaning'=>'RKPD menjadi pedoman bagi Renja perangkat daerah.','witness'=>['page'=>5,'normalized_text_sha256'=>'aef59aa9b66ea139253f2e1576e3710a16a9446ec94c2186d1e684eca758f07b','marker'=>'menjadi pedoman penyusunan Renja Perangkat']],['topic'=>'NOMENCLATURE','locator'=>'Pasal 3 ayat (3)','meaning'=>'Program, kegiatan dan subkegiatan merujuk ketentuan nomenklatur.','witness'=>['page'=>5,'normalized_text_sha256'=>'aef59aa9b66ea139253f2e1576e3710a16a9446ec94c2186d1e684eca758f07b','marker'=>'klasifikasi, kodefikasi dan nomenklatur']],['topic'=>'PROVINCE_DIY_EXCEPTION','locator'=>'Pasal 2 ayat (6)','meaning'=>'Khusus Provinsi DIY, rujukan RPJMD 2022–2027; jangan perluas ke Kota Yogyakarta.','witness'=>['page'=>5,'normalized_text_sha256'=>'aef59aa9b66ea139253f2e1576e3710a16a9446ec94c2186d1e684eca758f07b','marker'=>'berpedoman pada RPJMD Tahun 2022-2027']],['topic'=>'ANNEX_SCOPE','locator'=>'Lampiran I, pendahuluan','meaning'=>'Lampiran membahas komponen substansi rencana, termasuk indikator dan pagu indikatif.','witness'=>['page'=>13,'normalized_text_sha256'=>'0d222ffae42214a7986e9c2c13a81bfdf50d5c58d33ed7e2ad0a300d70e072e3','marker'=>'indikator kinerja, pagu indikatif']]]],['id'=>'RKPD2027','family'=>'RKPD','target_year'=>2027,'instrument'=>'Permendagri 14/2026','publication_year'=>2026,'number'=>14,'stage'=>'PUBLISHED_COPY','issue_date'=>'2026-06-11','promulgation_date'=>'2026-06-17','declared_effective_date'=>'2026-06-17','effective_basis'=>'PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY','observed_on'=>'2026-12-17','metadata_url'=>'https://peraturan.bpk.go.id/Details/357698/permendagri-no-14-tahun-2026-pedoman-penyusunan-rencana-kerja-pemerintah-daerah','source_url'=>'https://peraturan.bpk.go.id/Download/421769/permendagri_no_14_tahun_2026.pdf','sha256'=>'6175d5dfdeaff3bebbc16d32b1a8b3612624b733459c72647535bf08388778cb','bytes'=>1439306,'pages'=>116,'signature_authentication'=>'NOT_PERFORMED','date_metadata_note'=>'PRINTED_DATE_TEXT_OBSERVED','cover'=>['page'=>1,'normalized_text_sha256'=>'922cfd275c01571df627f82b69a8f5419e76858919de404cf8d05df4a09ea3f9','marker'=>'NOMOR 14 TAHUN 2026'],'issue'=>['page'=>14,'normalized_text_sha256'=>'78ba527c7b70cfa67389f80c3662a9c878159f0f57cb63b6b750347fa76d81fe','marker'=>'11 Juni 2026'],'promulgation'=>['page'=>14,'normalized_text_sha256'=>'78ba527c7b70cfa67389f80c3662a9c878159f0f57cb63b6b750347fa76d81fe','marker'=>'17 Juni 2026'],'effect'=>['page'=>13,'normalized_text_sha256'=>'e0381633056a9416a92e53cd5c328e1f026e9855a55112550cd256a8236a30c6','marker'=>'mulai berlaku'],'annex'=>['page'=>15,'normalized_text_sha256'=>'64f072b0e592c83efb348da84315452f9f80caf7bcb831f34e0c6b99fb48249c','marker'=>'LAMPIRAN'],'clauses'=>[['topic'=>'RPJMD_BASIS','locator'=>'Pasal 2 ayat (1)','meaning'=>'Rujukan RPJMD 2025–2029 dan evaluasi hasil RKPD 2025.','witness'=>['page'=>4,'normalized_text_sha256'=>'5189e80f21057bfca863b849a41e876334033f06999695911f02085fbc415006','marker'=>'berdasarkan evaluasi terhadap hasil RKPD Tahun 2025']],['topic'=>'RENJA_BASIS','locator'=>'Pasal 2 ayat (3)','meaning'=>'RKPD menjadi pedoman bagi Renja perangkat daerah.','witness'=>['page'=>5,'normalized_text_sha256'=>'cd23b56a5334ff5fdb34fbd460205a14c925be706d180b9da9203d7bbf7a6f01','marker'=>'menjadi pedoman penyusunan Renja Perangkat Daerah']],['topic'=>'NOMENCLATURE','locator'=>'Pasal 3 ayat (1)','meaning'=>'Program, kegiatan dan subkegiatan merujuk ketentuan nomenklatur.','witness'=>['page'=>5,'normalized_text_sha256'=>'cd23b56a5334ff5fdb34fbd460205a14c925be706d180b9da9203d7bbf7a6f01','marker'=>'klasifikasi, kodefikasi dan nomenklatur']],['topic'=>'PROVINCE_DIY_EXCEPTION','locator'=>'Pasal 2 ayat (4)','meaning'=>'Khusus Provinsi DIY, rujukan RPJMD 2022–2027; jangan perluas ke Kota Yogyakarta.','witness'=>['page'=>5,'normalized_text_sha256'=>'cd23b56a5334ff5fdb34fbd460205a14c925be706d180b9da9203d7bbf7a6f01','marker'=>'berpedoman pada RPJMD Tahun 2022-2027']],['topic'=>'ANNEX_SCOPE','locator'=>'Lampiran I, pendahuluan','meaning'=>'Lampiran mencakup sistematika RKPD/Renja, perubahan dan fasilitasi.','witness'=>['page'=>15,'normalized_text_sha256'=>'64f072b0e592c83efb348da84315452f9f80caf7bcb831f34e0c6b99fb48249c','marker'=>'SISTEMATIKA RKPD DAN RENJA PERANGKAT DAERAH']],['topic'=>'EVALUATION_FEEDBACK','locator'=>'Pasal 5 ayat (1)','meaning'=>'Evaluasi hasil RKPD 2025 menghasilkan rekomendasi output/outcome dan pencapaian sasaran.','witness'=>['page'=>6,'normalized_text_sha256'=>'82a7bdd6845eded0ae2f52ca2b4fcd80949a2ee39f05ea62e067fcb63aa81a55','marker'=>'efektifitas output dalam pencapaian outcome']]]],['id'=>'APBD2026','family'=>'APBD','target_year'=>2026,'instrument'=>'Permendagri 14/2025','publication_year'=>2025,'number'=>14,'stage'=>'PUBLISHED_COPY','issue_date'=>'2025-09-17','promulgation_date'=>'2025-09-30','declared_effective_date'=>'2025-09-30','effective_basis'=>'PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY','observed_on'=>'2026-12-17','metadata_url'=>'https://peraturan.bpk.go.id/Details/331189/permendagri-no-14-tahun-2025','source_url'=>'https://peraturan.bpk.go.id/Download/393217/Permendagri%20No.%2014%20Tahun%202025.pdf','sha256'=>'113adaeb8436987cef99333e8bbda48e66f289f9db61137f1c05b855e4f8b205','bytes'=>6482512,'pages'=>316,'signature_authentication'=>'NOT_PERFORMED','date_metadata_note'=>'PRINTED_DATE_TEXT_OBSERVED','cover'=>['page'=>1,'normalized_text_sha256'=>'f2108a6ce35dfdab989731f9694d257cae8ff744716d2271db8cd972d57ca26c','marker'=>'NOMOR 14 TAHUN 2025'],'issue'=>['page'=>4,'normalized_text_sha256'=>'25e942b2e5628fa721fc9b27820a81a95dbce4d84c67da3d8d5a4e8a7a70a18d','marker'=>'17 September 2025'],'promulgation'=>['page'=>4,'normalized_text_sha256'=>'25e942b2e5628fa721fc9b27820a81a95dbce4d84c67da3d8d5a4e8a7a70a18d','marker'=>'30 September 2025'],'effect'=>['page'=>3,'normalized_text_sha256'=>'732e75fc693bc88f581cbb82ac4b5e6a5fb6f4b7343070d6688c19651e3e8b1a','marker'=>'mulai berlaku'],'annex'=>['page'=>5,'normalized_text_sha256'=>'3e93e618acf32f9cc4569e3d1de8e8718596575bedf0d8613fcdf22073b537f5','marker'=>'LAMPIRAN'],'clauses'=>[['topic'=>'ANNUAL_GUIDANCE','locator'=>'Pasal 2 ayat (1)','meaning'=>'APBD tahun anggaran 2026 menggunakan pedoman tahun anggaran 2026.','witness'=>['page'=>2,'normalized_text_sha256'=>'f0e41e4132c96d930677db827b0657193a016e277be81cb20b2ca77badc13ae2','marker'=>'Pedoman Penyusunan APBD Tahun Anggaran 2026']],['topic'=>'RKPD_ALIGNMENT','locator'=>'Pasal 3 ayat (1)','meaning'=>'KUA/PPAS dan target kinerja diselaraskan dengan kebijakan makro/fiskal serta kegiatan RKPD.','witness'=>['page'=>3,'normalized_text_sha256'=>'732e75fc693bc88f581cbb82ac4b5e6a5fb6f4b7343070d6688c19651e3e8b1a','marker'=>'kegiatan dan subkegiatan yang tercantum dalam rencana kerja']],['topic'=>'THEMATIC_TAGGING','locator'=>'Pasal 3 ayat (3)','meaning'=>'Perhatikan pengaturan penandaan melalui SIPD-RI.','witness'=>['page'=>3,'normalized_text_sha256'=>'732e75fc693bc88f581cbb82ac4b5e6a5fb6f4b7343070d6688c19651e3e8b1a','marker'=>'penandaan yang diformulasikan melalui SIPD-RI']],['topic'=>'ANNEX_SCOPE','locator'=>'Lampiran I','meaning'=>'Lampiran menguraikan sinkronisasi daerah dengan pemerintah pusat.','witness'=>['page'=>5,'normalized_text_sha256'=>'3e93e618acf32f9cc4569e3d1de8e8718596575bedf0d8613fcdf22073b537f5','marker'=>'SINKRONISASI KEBIJAKAN PEMERINTAH DAERAH']]]],['id'=>'APBD2027','family'=>'APBD','target_year'=>2027,'instrument'=>'Permendagri 17/2026','publication_year'=>2026,'number'=>17,'stage'=>'PUBLISHED_COPY','issue_date'=>'2026-08-27','promulgation_date'=>'2026-08-31','declared_effective_date'=>'2026-08-31','effective_basis'=>'PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY','observed_on'=>'2026-12-17','metadata_url'=>'https://jdih.pasuruankota.go.id/PublicPage/ProdukHukum/detail/67v50d86c5ca4.59317676','source_url'=>'https://bpbd.kalbarprov.go.id/files/PERMENDAGRI%20NOMOR%2017%20TAHUN%202026%20TTG%20PEDOMAN%20PENYUSUNAN%20APBD%202027.pdf','sha256'=>'1000d0b3b5b04e09ddb8ae08f0575be9e491447096f3ab1a303b78875dc6df0e','bytes'=>1411670,'pages'=>308,'signature_authentication'=>'NOT_PERFORMED','date_metadata_note'=>'SECONDARY_METADATA_CONFLICT_PRINTED_PAGE_VISUALLY_REVIEWED','cover'=>['page'=>1,'normalized_text_sha256'=>'4230a87d940bdde793e45dcd79da1e66d777443759358fb1dc36064eaabb912a','marker'=>'NOMOR 17 TAHUN 2026'],'issue'=>['page'=>7,'normalized_text_sha256'=>'e5724180a460d6f204124ca813221294a4afc0dd50e65119e902427dc9009127','marker'=>'27 Agustus 2026'],'promulgation'=>['page'=>7,'normalized_text_sha256'=>'e5724180a460d6f204124ca813221294a4afc0dd50e65119e902427dc9009127','marker'=>'31 Agustus 2026'],'effect'=>['page'=>6,'normalized_text_sha256'=>'46f6e49dc6e868722e7f2ae4cb6da5bc6aa25b0f1eb428ade32bf2622135ecbc','marker'=>'mulai berlaku'],'annex'=>['page'=>8,'normalized_text_sha256'=>'035b0c2efe3602afc1d0f5c6f5a7eef514ca2e8c5981329885382d5f12d7584f','marker'=>'LAMPIRAN'],'clauses'=>[['topic'=>'ANNUAL_GUIDANCE','locator'=>'Pasal 2 ayat (1)','meaning'=>'APBD tahun anggaran 2027 menggunakan pedoman tahun anggaran 2027.','witness'=>['page'=>2,'normalized_text_sha256'=>'d5f036384d2ab59cbd6306ce8278f4a787b3a4bdbe56fd5d45595cd98e437dea','marker'=>'Pedoman Penyusunan APBD Tahun Anggaran 2027']],['topic'=>'RKPD_ALIGNMENT','locator'=>'Pasal 3 ayat (1)','meaning'=>'Sinkronisasi merujuk RPJMD 2025–2029, KEM PPKF 2027, dan RKPD 2027.','witness'=>['page'=>3,'normalized_text_sha256'=>'5eaac7656e3ea5a2184c9abd91fc3c310a35d1006a0cb96851fd582a67afb8df','marker'=>'kerangka ekonomi makro dan pokok-pokok kebijakan fiskal tahun 2027']],['topic'=>'THEMATIC_TAGGING','locator'=>'Pasal 6 ayat (1)–(2)','meaning'=>'Penandaan tematik disusun berbasis bukti dan diformulasikan melalui SIPD.','witness'=>['page'=>4,'normalized_text_sha256'=>'174071b1355388ed49ab27c5cbaa5e86d8bace5fb39aeaf68d787bb733907180','marker'=>'disusun berbasis bukti dengan melibatkan']],['topic'=>'ANNEX_SCOPE','locator'=>'Lampiran 1','meaning'=>'Lampiran menempatkan RKP 2027, KEM PPKF dan karakteristik/kemampuan daerah dalam sinkronisasi.','witness'=>['page'=>8,'normalized_text_sha256'=>'035b0c2efe3602afc1d0f5c6f5a7eef514ca2e8c5981329885382d5f12d7584f','marker'=>'serta mempertimbangkan karakteristik dan kemampuan keuangan daerah']]]]],'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'])throw new RuntimeException('PI_ANNUAL_POLICY_EVIDENCE_PIN_HOLD');
        return $e;
    }

    /** Scope only: do not select an effective legal version or infer a document's cutoff. */
    public function reviewAnnualPolicy(int $targetYear,string $family,?string $asOf=null,?string $priorSourceHash=null,?int $draftReferenceYear=null,?string $documentStage=null):array
    {
        if($targetYear<2000||$targetYear>2100||!in_array($family,['RKPD','APBD'],true)
            ||($asOf!==null&&!$this->validDate($asOf))
            ||($priorSourceHash!==null&&!preg_match('/\A[a-f0-9]{64}\z/D',$priorSourceHash))
            ||($draftReferenceYear!==null&&($draftReferenceYear<2000||$draftReferenceYear>2100))
            ||($documentStage!==null&&!in_array($documentStage,['DRAFT','FINAL','UNKNOWN'],true)))
            throw new RuntimeException('PI_ANNUAL_POLICY_QUERY_HOLD');
        $e=$this->annualPolicyEvidence($this->load());
        $matches=array_values(array_filter($e['documents'],static fn($d)=>$d['family']===$family&&$d['target_year']===$targetYear&&$d['stage']==='PUBLISHED_COPY'));
        $d=count($matches)===1?$matches[0]:null;
        $state='PENDING_TARGET_YEAR_GUIDANCE';$version='NOT_COMPARED';
        if(count($matches)>1)$state='MULTIPLE_PUBLISHED_CANDIDATES_HOLD';
        if($d!==null){
            if($asOf===null)$state='REVIEW_CUTOFF_REQUIRED';
            elseif($asOf>$e['observed_on'])$state='AFTER_OBSERVATION_CUTOFF_HOLD';
            elseif($asOf<$d['declared_effective_date'])$state='PENDING_AS_OF_CUTOFF';
            else $state='SOURCE_CANDIDATE_REVIEW_REQUIRED';
            if($priorSourceHash!==null)$version=hash_equals($d['sha256'],$priorSourceHash)?'SAME_OBSERVED_BYTES':'SOURCE_HASH_CHANGED_REVALIDATION_REQUIRED';
        }
        $reference='NOT_ASSESSED';
        if($documentStage==='DRAFT'&&$draftReferenceYear!==null)
            $reference=$draftReferenceYear===$targetYear?'TARGET_YEAR_REFERENCE_CANDIDATE':'WRONG_TARGET_YEAR_REFERENCE_HOLD';
        elseif($documentStage==='FINAL'||$documentStage==='UNKNOWN')$reference='NOT_DRAFT_REVIEW';
        return ['schema'=>'PI_ANNUAL_POLICY_YEAR_REVIEW_V1','family'=>$family,'target_year'=>$targetYear,'as_of'=>$asOf,'state'=>$state,
            'source'=>$d,'version_review'=>$version,'draft_reference_year'=>$draftReferenceYear,'document_stage'=>$documentStage,'draft_reference_review'=>$reference,
            'effective_version_selected'=>false,'legal_applicability'=>'NOT_ASSESSED','legal_harmonization'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Explicit on-demand observation only. No writes, scheduling or legal verdict. */
    public function checkAnnualPolicyOnDemand(int $year,?callable $transport=null):array
    {
        if($year<2000||$year>2100)throw new RuntimeException('PI_ANNUAL_DEMAND_YEAR_HOLD');
        $docs=array_values(array_filter($this->annualPolicyEvidence($this->load())['documents'],
            static fn($d)=>$d['target_year']===$year));
        $r=['schema'=>'PI_ANNUAL_POLICY_ON_DEMAND_V1','target_year'=>$year,'trigger'=>'EXPLICIT_USER_REQUEST',
            'scope'=>'PINNED_YEAR_GUIDANCE_ONLY','observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),'records'=>[],
            'target_review'=>'TARGET_YEAR_SOURCE_SCOPE_PENDING','legal_applicability'=>'NOT_ASSESSED',
            'effective_version_selected'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(!$docs)return $r;
        $jobs=[];
        foreach($docs as $d){
            $jobs[$d['id'].':pdf']=['url'=>$d['source_url'],'pdf'=>true];
            $jobs[$d['id'].':metadata']=['url'=>$d['metadata_url'],'pdf'=>false];
        }
        try{$out=$transport!==null?$transport($jobs):$this->annualDemandFetch($jobs);}
        catch(\Throwable $e){$out=[];}
        $changed=false;$held=false;
        foreach($docs as $d){
            $p=$out[$d['id'].':pdf']??null;$m=$out[$d['id'].':metadata']??null;
            $hash=is_array($p)&&($p['ok']??false)===true&&str_starts_with($p['prefix']??'','%PDF-')
                &&is_string($p['sha256']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$p['sha256'])?$p['sha256']:null;
            $source=$hash===null?'SOURCE_UNAVAILABLE_HOLD':(hash_equals($d['sha256'],$hash)?'SAME_OBSERVED_BYTES':'SOURCE_HASH_CHANGED_REVALIDATION_REQUIRED');
            $links=null;
            if(is_array($m)&&($m['ok']??false)===true&&is_string($m['body']??null))
                $links=$this->annualDemandMetadata($d,$m['body']);
            $n=$links===null?0:count($links);
            $metadata=$links===null?'METADATA_UNAVAILABLE_HOLD':($n>0?'OTHER_PDF_LINKS_REVIEW_REQUIRED':'METADATA_OBSERVED_NO_OTHER_LINKS');
            $changed=$changed||$source==='SOURCE_HASH_CHANGED_REVALIDATION_REQUIRED'||$n>0;
            $held=$held||$source==='SOURCE_UNAVAILABLE_HOLD'||$links===null;
            $r['records'][]=['id'=>$d['id'],'family'=>$d['family'],'baseline_sha256'=>$d['sha256'],
                'observed_sha256'=>$hash,'source_state'=>$source,'metadata_state'=>$metadata,'candidate_count'=>$n];
        }
        $r['observed_at']=gmdate('Y-m-d\TH:i:s\Z');
        $r['target_review']=$changed?'REVALIDATION_REQUIRED':($held?'SOURCE_EVIDENCE_HOLD':'SAME_TRACKED_BYTES_NOT_LEGAL_VERDICT');
        return $r;
    }

    private function annualDemandUrlAllowed(string $u):bool
    {
        $p=parse_url($u);
        return is_array($p)&&($p['scheme']??null)==='https'&&in_array(strtolower($p['host']??''),['bpbd.kalbarprov.go.id','jdih.pasuruankota.go.id','peraturan.bpk.go.id'],true)
            &&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['fragment'])&&(!isset($p['port'])||$p['port']===443)
            &&strlen($u)<=2048;
    }

    private function annualDemandMetadata(array $d,string $html):?array
    {
        if(strlen($html)>2*1024*1024||!str_contains(substr($html,0,8192),'<'))return null;
        $clean=preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is',' ',$html)??'';
        $text=mb_strtolower(html_entity_decode(strip_tags($clean),ENT_QUOTES|ENT_HTML5,'UTF-8'));
        $text=preg_replace('/\s+/u',' ',$text)??'';
        if(!preg_match('/(?:nomor|no\.?)\s*'.preg_quote((string)$d['number'],'/').'\s*(?:tahun|\/)\s*'.preg_quote((string)$d['publication_year'],'/').'\b/u',$text)
            ||!str_contains($text,(string)$d['target_year'])||!str_contains($text,'pedoman'))return null;
        $base=parse_url($d['metadata_url']);$links=[];
        preg_match_all('~<a\b[^>]*\bhref\s*=\s*(["\x27])([^"\x27]+)\1~i',$clean,$matches);
        foreach(array_slice($matches[2]??[],0,300) as $href){
            $u=html_entity_decode($href,ENT_QUOTES|ENT_HTML5,'UTF-8');
            if(str_starts_with($u,'/')&&!str_starts_with($u,'//'))$u='https://'.$base['host'].$u;
            if(!$this->annualDemandUrlAllowed($u)||rawurldecode($u)===rawurldecode($d['source_url']))continue;
            $path=strtolower(parse_url($u,PHP_URL_PATH)??'');
            if(str_ends_with($path,'.pdf')||str_starts_with($path,'/download/'))$links[$u]=true;
            if(count($links)>=8)break;
        }
        return array_keys($links);
    }

    /** Four bounded public GETs maximum; only exact trusted URLs, no redirects, cookies or proxy. */
    private function annualDemandFetch(array $jobs):array
    {
        if(!function_exists('curl_multi_init')||count($jobs)>4)return [];
        $multi=curl_multi_init();$entries=[];$handles=[];$result=[];$statuses=[];
        try{
            foreach($jobs as $key=>$j){
                if(!$this->annualDemandUrlAllowed($j['url']))continue;
                $pdf=$j['pdf'];$limit=$pdf?32*1024*1024:2*1024*1024;
                $entries[$key]=['bytes'=>0,'prefix'=>'','body'=>'','hash'=>hash_init('sha256')];
                $ch=curl_init($j['url']);
                if($ch===false)continue;
                curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_SSL_VERIFYPEER=>true,
                    CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',CURLOPT_USERAGENT=>'PI-Annual-Policy-OnDemand/1.0',
                    CURLOPT_HTTPHEADER=>['Accept: '.($pdf?'application/pdf':'text/html'),'Accept-Encoding: identity'],
                    CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$entries,$key,$limit,$pdf):int{
                        $n=strlen($chunk);$v=&$entries[$key];
                        if($v['bytes']+$n>$limit)return 0;
                        $v['bytes']+=$n;
                        if(strlen($v['prefix'])<8)$v['prefix']=substr($v['prefix'].$chunk,0,8);
                        hash_update($v['hash'],$chunk);
                        if(!$pdf)$v['body'].=$chunk;
                        return $n;
                    }]);
                $handles[$key]=$ch;curl_multi_add_handle($multi,$ch);
            }
            $deadline=microtime(true)+27;
            do{
                do{$rc=curl_multi_exec($multi,$running);}while($rc===CURLM_CALL_MULTI_PERFORM);
                while($info=curl_multi_info_read($multi))$statuses[spl_object_id($info['handle'])]=$info['result'];
                if($rc!==CURLM_OK||!$running||microtime(true)>$deadline)break;
                if(curl_multi_select($multi,0.5)===-1)usleep(10000);
            }while(true);
            foreach($handles as $key=>$ch){
                $v=$entries[$key];
                if(($statuses[spl_object_id($ch)]??null)!==CURLE_OK||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200||$v['bytes']===0)continue;
                $result[$key]=['ok'=>true,'prefix'=>$v['prefix'],'body'=>$v['body'],'sha256'=>hash_final($v['hash'])];
            }
            return $result;
        }finally{
            foreach($handles as $ch){curl_multi_remove_handle($multi,$ch);curl_close($ch);}
            curl_multi_close($multi);
        }
    }

    private function annualPolicyContext(array $data,int $year):array
    {
        $e=$this->annualPolicyEvidence($data);
        $by=[];foreach($e['documents'] as $d)$by[$d['family']][$d['target_year']]=$d;
        $changes=[];
        foreach($by as $family=>$years){
            $prev=$years[2026]??null;$next=$years[2027]??null;if($prev===null||$next===null)continue;
            $a=array_column($prev['clauses'],null,'topic');$b=array_column($next['clauses'],null,'topic');
            foreach(array_unique(array_merge(array_keys($a),array_keys($b))) as $topic){
                $l=$a[$topic]??null;$r=$b[$topic]??null;
                $state=$l===null||$r===null?'NO_COUNTERPART_IN_SELECTED_SAMPLE':($l['meaning']===$r['meaning']?'SAME_SELECTED_TOPIC_CONTEXT':'SELECTED_CONTEXT_CHANGED_REVIEW_REQUIRED');
                $changes[]=['family'=>$family,'topic'=>$topic,'state'=>$state,'earlier'=>$l,'later'=>$r];
            }
        }
        return ['schema'=>'PI_ANNUAL_POLICY_CONTEXT_V1','target_year'=>$year,'observed_on'=>$e['observed_on'],'coverage'=>$e['coverage'],
            'reviews'=>[$this->reviewAnnualPolicy($year,'RKPD'),$this->reviewAnnualPolicy($year,'APBD')],
            'source_evidence'=>$e['documents'],'selected_cross_year_context'=>$changes,
            'actual_document_cutoff'=>null,'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function reviewPlanningPeriod(string $code, int $year): array
    {
        if (!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D', $code)
            || $year < 2000 || $year > 2100) {
            throw new RuntimeException('INVALID_CODE_OR_YEAR');
        }
        $data=$this->load();
        $snapshot=$data['snapshot_date']??null;
        if(!is_string($snapshot)||!$this->validDate($snapshot))throw new RuntimeException('AFFAIRS_SNAPSHOT_DATE_INVALID');
        $r=$this->classifyLoaded($code,$year,$data);
        $m=$r['match'];
        $match=$m===null?null:array_intersect_key($m,array_flip([
            'code','label','level','parent_code','affair_id','year','version','status','source_url','locator','sha256'
        ]));
        $pinned=$m!==null&&is_string($m['sha256']??null)&&preg_match('/\A[a-fA-F0-9]{64}\z/D',$m['sha256'])===1;
        $inventory=$data['official_version_inventory']??null;
        $versions=$inventory['instruments']??[];
        $latest=$versions?end($versions):null;
        return ['schema'=>'PI_PLANNING_PERIOD_NOMENCLATURE_REVIEW_V1',
            'state'=>$r['status'],'code'=>$code,'target_year'=>$year,
            'registry_snapshot_date'=>$snapshot,'registry_scope'=>'BOUNDED_LOCAL_YOG_OBSERVATIONS',
            'temporal_basis'=>'TARGET_YEAR_LOOKUP_NOT_DOCUMENT_YEAR_OR_LEGAL_VALIDITY',
            'document_jurisdiction'=>'NOT_VERIFIED','historical_knowledge_cutoff'=>'NOT_ASSESSED',
            'match_type'=>$r['match_type'],'match'=>$match,'same_year_count'=>count($r['same_year_candidates']),
            'same_year_parent_review'=>$r['same_year_parent_review'],
            'other_year_count'=>count($r['other_year_observations']),
            'source_bytes_pinned'=>$pinned,'national_master_verified'=>false,
            'official_version_discovery'=>['observed_on'=>$inventory['observed_on']??null,'instrument_count'=>count($versions),
                'pdf_pinned_count'=>count(array_filter($versions,static fn($v)=>$v['source_pdf_pin']!==null)),
                'latest_observed_number'=>$latest['number']??null,'latest_observed_document_year'=>$latest['document_year']??null,
                'observed_pdf_count'=>count(array_filter($versions,static fn($v)=>$v['source_pdf_pin']!==null||isset($v['source_acquisition']))),
                'native_heading_candidate_count'=>count(array_filter($versions,static fn($v)=>($v['source_acquisition']['state']??null)==='PDF_BYTES_OBSERVED_COVER_MATCH')),
                'effective_version_selected'=>false,
                'version_lineage_review'=>$this->versionLineageReview($versions,$year),
                'temporal_clause_review'=>$this->temporalClauseHints($versions,$year)],
            'official_implementation_context'=>$this->implementationContextReview($data,$year),
            'regulatory_transition_context'=>$this->transitionContextReview($data,$year),
            'selected_861_annex_row_review'=>$this->selected861AnnexRowReview($data,$code),
            'selected_861_ministry_provenance'=>$this->ministry861ByteReview($data),
            'selected_861_primary_visual_context'=>$this->primary861VisualContext($data,$code,$year),
            'annual_policy_review'=>$this->annualPolicyContext($data,$year),
            'selected_official_hierarchy_review'=>$this->officialHierarchyReview($data,$code),
            'hierarchy_membership'=>'NOT_VERIFIED','legal_applicability'=>'NOT_ASSESSED',
            'cross_document_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Same-code documentary hierarchy review for an actual planning pair.
     * A shared registry observation is not independent corroboration.
     */
    public function reviewPairHierarchy(string $code,int $year):array
    {
        $r=$this->reviewPlanningPeriod($code,$year);
        $official=$r['selected_official_hierarchy_review'];
        $rows=$official['observations'];
        $exact=array_values(array_filter($rows,static fn(array $v):bool=>$v['code']===$code));
        $parents=array_values(array_filter($rows,static fn(array $v):bool=>$v['code']!==$code));
        return ['schema'=>'PI_PAIR_HIERARCHY_REVIEW_V1','code'=>$code,'target_year'=>$year,
            'registry_state'=>$r['state'],'same_year_count'=>$r['same_year_count'],
            'same_year_parent_review'=>$r['same_year_parent_review'],
            'official_exact_rows'=>$exact,'official_prefix_rows'=>$parents,
            'official_source_sha256'=>$official['source_sha256']??null,
            'official_instrument_id'=>$official['instrument_id']??null,
            'version_lineage_review'=>$r['official_version_discovery']['version_lineage_review'],
            'official_implementation_context'=>$r['official_implementation_context'],
            'regulatory_transition_context'=>$r['regulatory_transition_context'],
            'selected_861_annex_row_review'=>$r['selected_861_annex_row_review'],
            'selected_861_ministry_provenance'=>$r['selected_861_ministry_provenance'],
            'selected_861_primary_visual_context'=>$r['selected_861_primary_visual_context'],
            'annual_policy_review'=>$r['annual_policy_review'],
            'temporal_clause_review'=>$r['official_version_discovery']['temporal_clause_review'],
            'registry_shared_not_independent'=>true,
            'effective_version_selected'=>false,'hierarchy_membership'=>'NOT_VERIFIED',
            'legal_applicability'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /**
     * Compare observations in the same local registry scope, not legal identities.
     * A repeated code or label alone cannot establish a continuing program.
     * Registry observations are not a national master or indicator evidence.
     */
    public function comparePeriods(string $sourceCode, int $sourceYear, string $targetCode, int $targetYear, ?string $asOf = null): array
    {
        $source = $this->classify($sourceCode, $sourceYear);
        $target = $this->classify($targetCode, $targetYear);
        $status = 'ABSTAIN_MISSING_COMPARISON_VERSION';
        $reason = 'An exact local observation is required for both requested years; a prefix or historical observation is insufficient.';
        $signals = [];
        if ($targetYear <= $sourceYear) {
            $status = 'ABSTAIN_INVALID_FORWARD_PERIOD';
            $reason = 'The planning target must follow the reference period.';
        } elseif (in_array('VERSION_SCOPE_REVIEW_REQUIRED', [$source['status'], $target['status']], true)) {
            $status = 'ABSTAIN_AMBIGUOUS_COMPARISON_VERSION';
            $reason = 'Multiple observations in a requested year require an explicit source/version decision.';
        } elseif ($source['status'] === 'EXACT_LOCAL_OBSERVATION' && $target['status'] === 'EXACT_LOCAL_OBSERVATION') {
            $a = $source['match'];
            $b = $target['match'];
            $normalize = static fn(string $v): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $v) ?? ''));
            $signals = [
                'same_code' => $sourceCode === $targetCode,
                'same_normalized_label' => $normalize($a['label']) === $normalize($b['label']),
                'same_affair' => $a['affair_id'] === $b['affair_id'],
                'same_level' => $a['level'] === $b['level'],
                'same_parent_code' => ($a['parent_code'] ?? null) === ($b['parent_code'] ?? null),
                'source_bytes_pinned' => is_string($a['sha256'] ?? null) && preg_match('/\A[a-fA-F0-9]{64}\z/D', $a['sha256']) === 1,
                'target_bytes_pinned' => is_string($b['sha256'] ?? null) && preg_match('/\A[a-fA-F0-9]{64}\z/D', $b['sha256']) === 1,
            ];
            if (!$signals['same_affair'] || !$signals['same_level']) {
                $status = 'ABSTAIN_STRUCTURAL_SCOPE_DIFFERENCE';
                $reason = 'Different affairs or hierarchy levels cannot be assumed to represent the same planning object.';
            } else {
                $status = 'CANDIDATE_REVIEW_REQUIRED';
                $reason = 'Local documentary observations exist in both periods. Check substantive scope, official version lineage, jurisdiction, operational indicator definitions and applicable authority before any continuity or equivalence decision.';
            }
        }
        return [
            'schema' => 'PI_LOCAL_NOMENCLATURE_CONTINUITY_CANDIDATE_V1',
            'scope' => 'SAME_LOCAL_REGISTRY_ONLY_NOT_NATIONAL_MASTER',
            'status' => $status,
            'reference_year' => $sourceYear,
            'reference_code' => $sourceCode,
            'comparison_year' => $targetYear,
            'comparison_code' => $targetCode,
            'source' => $source,
            'target' => $target,
            'signals' => $signals,
            'planning_document_evidence' => $this->planningEvidence($sourceCode, $sourceYear, $targetCode, $targetYear, $asOf),
            'cross_document_evidence' => $this->crossDocumentEvidence($sourceCode, $sourceYear, $targetCode, $targetYear, $asOf),
            'target_plan_evidence' => $this->targetPlanningEvidence($targetCode, $sourceYear, $targetYear, $asOf),
            'reason' => $reason,
            'equivalence_asserted' => false,
            'continuity_asserted' => false,
            'national_master_verified' => false,
            'legal_applicability' => 'NOT_ASSESSED',
            'numeric_comparison' => 'BLOCKED',
            'production_admission' => 'DENIED',
        ];
    }

    /**
     * A target object can already be present even when the reference code differs.
     * Return only exact code/year observations, never an official duplicate verdict.
     */
    private function targetPlanningEvidence(string $targetCode, int $sourceYear, int $targetYear, ?string $asOf): array
    {
        $result = [
            'status' => 'ABSTAIN_NO_SCOPED_TARGET_OBSERVATION',
            'target_code' => $targetCode, 'target_year' => $targetYear,
            'as_of' => $asOf, 'observations' => [],
            'duplicate_asserted' => false, 'official_adoption_asserted' => false,
            'numeric_comparison' => 'BLOCKED', 'production_admission' => 'DENIED',
        ];
        if ($asOf === null || !$this->validDate($asOf) || $targetYear <= $sourceYear) {
            return $result;
        }
        foreach ($this->load()['planning_observations'] ?? [] as $row) {
            if ($row['code'] !== $targetCode || $row['observed_on'] > $asOf) {
                continue;
            }
            $periods = array_column($row['periods'], null, 'year');
            if (!isset($periods[$targetYear])) {
                continue;
            }
            $row['periods'] = [$periods[$targetYear]];
            $result['observations'][] = $this->scopeSelectedLiteralEvidence($row, $asOf);
        }
        if ($result['observations']) {
            $result['status'] = 'TARGET_PLAN_OBSERVED_REVIEW_REQUIRED';
        }
        return $result;
    }

    /**
     * A multi-year planning table is evidence of stated intention only.
     * Never substitute it for an annual nomenclature observation or a realised result.
     */
    private function planningEvidence(string $sourceCode, int $sourceYear, string $targetCode, int $targetYear, ?string $asOf): array
    {
        $result = [
            'status' => 'ABSTAIN_NO_SCOPED_PLANNING_OBSERVATION',
            'as_of' => $asOf,
            'observations' => [],
            'actual_results_asserted' => false,
            'annual_plan_adoption_asserted' => false,
            'numeric_comparison' => 'BLOCKED',
        ];
        if ($asOf === null || !$this->validDate($asOf) || $targetYear <= $sourceYear || $sourceCode !== $targetCode) {
            return $result;
        }
        foreach ($this->load()['planning_observations'] ?? [] as $row) {
            if ($row['artifact_type'] !== 'RENSTRA' || $row['code'] !== $sourceCode || $row['observed_on'] > $asOf) {
                continue;
            }
            $periods = array_column($row['periods'], null, 'year');
            if (!isset($periods[$sourceYear], $periods[$targetYear])) {
                continue;
            }
            $row['periods'] = [$periods[$sourceYear], $periods[$targetYear]];
            $result['observations'][] = $this->scopeSelectedLiteralEvidence($row, $asOf);
        }
        if (count($result['observations']) === 1) {
            $result['status'] = 'PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED';
        } elseif (count($result['observations']) > 1) {
            $result['status'] = 'PLANNING_ARTIFACT_VERSION_REVIEW_REQUIRED';
        }
        return $result;
    }

    /**
     * Compare the literal targets of distinct planning artifacts in the SAME
     * year and object scope. Stage/definition/adoption remain independent holds.
     * Never subtract, divide, aggregate, rank or prefer one document's value.
     */
    private function crossDocumentEvidence(string $sourceCode, int $sourceYear, string $targetCode, int $targetYear, ?string $asOf): array
    {
        $result = ['status'=>'ABSTAIN_NO_SCOPED_ARTIFACT_PAIR','comparisons'=>[],
            'as_of'=>$asOf,'numeric_comparison'=>'BLOCKED','legal_harmonization'=>'NOT_ASSESSED',
            'contradiction_asserted'=>false,'operational_equivalence_asserted'=>false,
            'final_version_asserted'=>false,'actual_results_asserted'=>false,'production_admission'=>'DENIED'];
        if ($asOf === null || !$this->validDate($asOf) || $targetYear <= $sourceYear) return $result;
        return $this->compareArtifactScopes($result,$this->load()['planning_observations']??[],
            [['REFERENCE',$sourceCode,$sourceYear],['TARGET',$targetCode,$targetYear]],$asOf);
    }

    private function compareArtifactScopes(array $result,array $rows,array $scopes,string $asOf):array
    {
        $normalize = static fn(string $v): string => mb_strtolower(trim(preg_replace('/\s+/u',' ',$v) ?? ''));
        foreach ($scopes as [$side,$code,$year]) {
            $byScope=[];
            foreach ($rows as $row) {
                if ($row['code'] !== $code || $row['observed_on'] > $asOf) continue;
                foreach ($row['periods'] as $period) {
                    if ($period['year'] !== $year) continue;
                    // Explicit local organization and jurisdiction, not label-only cross-region matching.
                    $scope=$row['jurisdiction_id'].'|'.$row['organization_label'].'|'.$row['code'];
                    $byScope[$scope][$row['artifact_type']][]=$row+['selected_period'=>$period];
                }
            }
            foreach ($byScope as $artifacts) {
                $a=$artifacts['RENSTRA']??[];$b=$artifacts['RENJA']??[];
                if (!$a || !$b) continue;
                $pair=['side'=>$side,'year'=>$year,'code'=>$code,'status'=>'ARTIFACT_VERSION_REVIEW_REQUIRED',
                    'observations'=>array_merge($a,$b),'same_indicator_text'=>null,'same_unit'=>null,
                    'same_target_literal'=>null,'numeric_comparison'=>'BLOCKED','stage_review_required'=>true];
                if(count($a)===1&&count($b)===1){
                    $x=$a[0];$y=$b[0];
                    $pair['same_indicator_text']=isset($x['indicator_text'],$y['indicator_text']) && $normalize($x['indicator_text'])===$normalize($y['indicator_text']);
                    $pair['same_unit']=$normalize($x['unit'])===$normalize($y['unit']);
                    if($x['source_url']===$y['source_url']||!$pair['same_indicator_text']||!$pair['same_unit']||$x['parent_code']!==$y['parent_code']||$x['level']!==$y['level']){
                        $pair['status']='ARTIFACT_SCOPE_REVIEW_REQUIRED';
                    }else{
                        $pair['same_target_literal']=$x['selected_period']['target_literal']===$y['selected_period']['target_literal'];
                        $pair['status']=$pair['same_target_literal']?'SAME_TARGET_LITERAL_REVIEW_REQUIRED':'TARGET_LITERAL_DIFFERENCE_REVIEW_REQUIRED';
                    }
                }
                // Return only the selected period for every document. Do not
                // accidentally display another year's target as the comparator.
                foreach($pair['observations'] as &$observation) {
                    $observation['periods']=[$observation['selected_period']];
                    $observation=$this->scopeSelectedLiteralEvidence($observation,$asOf);
                }
                unset($observation);
                $pair['source_evidence_scopes']=array_map(static function(array $o):array{
                    $e=$o['selected_literal_evidence']??$o['selected_region_evidence']??null;
                    return ['observation_id'=>$o['id'],'state'=>$e['state']??'UNPINNED_VISUAL_OBSERVATION',
                        'source_sha256'=>$e['source_sha256']??null,'page'=>$e['page']??null,
                        'header_continuation'=>$e['header_continuation']??'NOT_ASSESSED'];
                },$pair['observations']);
                $result['comparisons'][]=$pair;
            }
        }
        if($result['comparisons'])$result['status']='SCOPED_ARTIFACT_COMPARISON_REVIEW_REQUIRED';
        return $result;
    }

    /** Bounded, explicit multi-period inventory. Reuse the existing artifact
     * comparator and observation cutoff. Missing years remain missing; no
     * interpolation, cross-jurisdiction joins or automatic continuity.
     */
    public function reviewPlanningTimeline(string $code,array $years,string $asOf):array
    {
        if(!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$code)
            ||!$this->validDate($asOf)||!array_is_list($years)||count($years)<1||count($years)>12)
            throw new RuntimeException('PI_PLANNING_TIMELINE_QUERY_HOLD');
        foreach($years as $year)if(!is_int($year)||$year<2000||$year>2100)
            throw new RuntimeException('PI_PLANNING_TIMELINE_QUERY_HOLD');
        if(count(array_unique($years))!==count($years))
            throw new RuntimeException('PI_PLANNING_TIMELINE_QUERY_HOLD');
        sort($years,SORT_NUMERIC);
        $rows=$this->load()['planning_observations']??[];
        $periods=[];$scopes=[];
        foreach($years as $year){
            $observations=[];
            foreach($rows as $row){
                if($row['code']!==$code||$row['observed_on']>$asOf)continue;
                foreach($row['periods'] as $period){
                    if($period['year']!==$year)continue;
                    $copy=$row;$copy['periods']=[$period];
                    $observations[]=$this->scopeSelectedLiteralEvidence($copy,$asOf);
                }
            }
            $periods[]=['year'=>$year,'state'=>$observations?'OBSERVED_LITERAL_REVIEW_REQUIRED':'NO_SCOPED_OBSERVATION',
                'observations'=>$observations];
            $scopes[]=['TIMELINE',$code,$year];
        }
        $pairs=$this->compareArtifactScopes(['status'=>'ABSTAIN_NO_SCOPED_ARTIFACT_PAIR','comparisons'=>[]],$rows,$scopes,$asOf);
        return ['schema'=>'PI_PLANNING_TIMELINE_REVIEW_V1','code'=>$code,'as_of'=>$asOf,
            'scope'=>'BOUNDED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY',
            'periods'=>$periods,'same_year_artifact_review'=>$pairs,
            'continuity_asserted'=>false,'actual_results_asserted'=>false,'legal_applicability'=>'NOT_ASSESSED',
            'semantic_identity'=>'NOT_ESTABLISHED','numeric_comparison'=>'BLOCKED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Build a bounded relationship review over already-scoped documentary
     * observations. No assumption that matching literals establish identity.
     * All admitted nodes require a selected evidence source pin.
     */
    public function reviewTimelineRelationships(array $periods,array $pins):array
    {
        if(!array_is_list($pins)||count($pins)<1||count($pins)>12||count(array_unique($pins))!==count($pins)
            ||!array_is_list($periods)||count($periods)>12)throw new RuntimeException('PI_RELATIONSHIP_SCOPE_HOLD');
        foreach($pins as $pin)if(!is_string($pin)||!preg_match('/\A[A-F0-9]{64}\z/D',$pin))
            throw new RuntimeException('PI_RELATIONSHIP_SCOPE_HOLD');
        $nodes=[];$seen=[];
        foreach($periods as $p){
            foreach($p['observations'] as $o){
                $e=$o['selected_literal_evidence']??$o['selected_region_evidence']??null;
                if($e===null||!in_array($e['source_sha256'],$pins,true))continue;
                $period=$o['periods'][0]??null;
                if(count($o['periods'])!==1||$period['year']!==$p['year']||count($nodes)>=100)
                    throw new RuntimeException('PI_RELATIONSHIP_SCOPE_HOLD');
                $id=hash('sha256',json_encode([$e['source_sha256'],$o['id'],$p['year']],JSON_THROW_ON_ERROR));
                if(isset($seen[$id]))throw new RuntimeException('PI_RELATIONSHIP_SCOPE_HOLD');
                $seen[$id]=true;
                $nodes[]=['node_id'=>$id,'observation_id'=>$o['id'],'source_sha256'=>$e['source_sha256'],
                    'page'=>$e['page'],'artifact_type'=>$o['artifact_type'],'year'=>$p['year'],
                    'jurisdiction_id'=>$o['jurisdiction_id'],'organization_label'=>$o['organization_label'],
                    'code'=>$o['code'],'indicator_text'=>$o['indicator_text'],'unit'=>$o['unit'],
                    'target_literal'=>$period['target_literal']];
            }
        }
        $edges=[];$normalize=static fn(string $v):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$v)??''));
        foreach($nodes as $i=>$a)foreach(array_slice($nodes,$i+1) as $b){
            if($a['jurisdiction_id']!==$b['jurisdiction_id']||$a['organization_label']!==$b['organization_label']
                ||$a['code']!==$b['code']||$normalize($a['indicator_text'])!==$normalize($b['indicator_text'])
                ||$normalize($a['unit'])!==$normalize($b['unit']))continue;
            if($a['year']===$b['year']&&$a['source_sha256']!==$b['source_sha256'])
                $kind='SAME_YEAR_DISTINCT_SOURCE_LITERAL_REVIEW';
            elseif($a['year']!==$b['year']&&$a['source_sha256']===$b['source_sha256']&&$a['observation_id']===$b['observation_id'])
                $kind='SAME_SOURCE_MULTI_PERIOD_LITERAL_REVIEW';
            else continue;
            $edges[]=['from'=>$a['node_id'],'to'=>$b['node_id'],'kind'=>$kind,
                'same_target_literal'=>$a['target_literal']===$b['target_literal'],
                'semantic_identity'=>'NOT_ESTABLISHED','numeric_comparison'=>'BLOCKED'];
        }
        return ['schema'=>'PI_SCOPED_RELATIONSHIP_REVIEW_V1','nodes'=>$nodes,'edges'=>$edges,
            'state'=>$edges?'LITERAL_RELATIONSHIPS_REVIEW_REQUIRED':'ABSTAIN_NO_SCOPED_RELATIONSHIPS',
            'source_count'=>count(array_unique(array_column($nodes,'source_sha256'))),
            'continuity_asserted'=>false,'legal_applicability'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Attach a current registry comparison only after the focused target
     * matches independently qualified literal evidence from the same bytes.
     * No historical cutoff, arithmetic, effective-version or identity claim. */
    public function reviewPinnedPlanningTarget(string $sha,int $page,string $code,int $year,
        string $indicator,string $unit,string $raw):array
    {
        $result=['schema'=>'PI_PINNED_TARGET_ARTIFACT_REVIEW_V1','status'=>'ABSTAIN_NO_PINNED_TARGET_MATCH',
            'scope'=>'CURRENT_LOCAL_REGISTRY_NOT_HISTORICAL_PIT','source_match'=>null,'comparisons'=>[],
            'registry_observation_cutoff'=>null,'numeric_comparison'=>'BLOCKED','legal_harmonization'=>'NOT_ASSESSED',
            'contradiction_asserted'=>false,'operational_equivalence_asserted'=>false,'final_version_asserted'=>false,
            'actual_results_asserted'=>false,'cross_document_identity'=>'NOT_ESTABLISHED','production_admission'=>'DENIED'];
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||$page<1||$page>10000
            ||!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$code)||$year<2000||$year>2100
            ||strlen($indicator)>65536||strlen($unit)>256||strlen($raw)>256)return $result;
        $rows=$this->load()['planning_observations']??[];
        $normalize=static fn(string $v):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$v)??''));
        $matches=[];$cutoff=null;
        foreach($rows as $row){
            $e=$row['selected_literal_evidence']??null;
            $date=max($row['observed_on'],$e['observed_on']??$row['observed_on'],$row['selected_region_evidence']['observed_on']??$row['observed_on'],$row['legal_annex_literal_evidence']['observed_on']??$row['observed_on'],$row['stated_artifact_relation_evidence']['observed_on']??$row['observed_on']);
            if($cutoff===null||$date>$cutoff)$cutoff=$date;
            if($e===null||$e['source_sha256']!==$sha||$e['page']!==$page||$row['code']!==$code
                ||$normalize($row['indicator_text'])!==$normalize($indicator)||$row['unit']!==$unit)continue;
            foreach($e['periods'] as $p)if($p['year']===$year&&$p['target_literal']===$raw)$matches[]=[$row,$e,$p];
        }
        $result['registry_observation_cutoff']=$cutoff;
        if(count($matches)>1){$result['status']='ABSTAIN_AMBIGUOUS_PINNED_TARGET_MATCH';return $result;}
        if(!$matches)return $result;
        [$row,$e,$p]=$matches[0];
        $result['source_match']=['observation_id'=>$row['id'],'source_sha256'=>$sha,'page'=>$page,'code'=>$code,
            'year'=>$year,'target_literal'=>$raw,'unit'=>$unit,'qualification_receipt'=>$e['qualification_receipt']];
        $scoped=array_values(array_filter($rows,static fn($r)=>$r['jurisdiction_id']===$row['jurisdiction_id']
            &&$r['organization_label']===$row['organization_label']&&$r['code']===$code));
        $result['status']='PINNED_TARGET_MATCH_NO_ARTIFACT_PAIR';
        return $this->compareArtifactScopes($result,$scoped,[['FOCUSED_TARGET',$code,$year]],$cutoff);
    }

    /** Preserve the legacy visual observation; independently qualified literal
     * evidence is scoped to the requested periods, not the whole document. */
    private function scopeSelectedLiteralEvidence(array $row,string $asOf):array
    {
        $years=array_column($row['periods'],'year');
        foreach(['selected_literal_evidence','selected_region_evidence'] as $key){
            $e=$row[$key]??null;unset($row[$key]);
            if($e===null||$e['observed_on']>$asOf)continue;
            $e['periods']=array_values(array_filter($e['periods'],static fn($p)=>in_array($p['year'],$years,true)));
            if($e['periods'])$row[$key]=$e;
        }
        $legal=$row['legal_annex_literal_evidence']??null;unset($row['legal_annex_literal_evidence']);
        // The matching literal is only a candidate, not a legal target/year binding.
        if($legal!==null&&$legal['observed_on']<=$asOf&&in_array($legal['candidate_year'],$years,true))
            $row['legal_annex_literal_evidence']=$legal;
        $relation=$row['stated_artifact_relation_evidence']??null;unset($row['stated_artifact_relation_evidence']);
        if($relation!==null&&$relation['observed_on']<=$asOf)$row['stated_artifact_relation_evidence']=$relation;
        return $row;
    }

    private function assertStatedArtifactRelationEvidence(array $row):void
    {
        if(!array_key_exists('stated_artifact_relation_evidence',$row))return;
        $e=$row['stated_artifact_relation_evidence'];
        $hold=static function():never{throw new RuntimeException('PI_STATED_ARTIFACT_RELATION_EVIDENCE_HOLD');};
        if(!is_array($e)||$row['artifact_type']!=='RENJA'||($e['schema']??null)!=='PI_STATED_PLANNING_ARTIFACT_RELATION_RECEIPT_V1'
            ||($e['source']??null)!==$row['source_url']||($e['source_sha256']??null)!==($row['selected_region_evidence']['source_sha256']??null)
            ||($e['source_sha256_expected']??null)!==$e['source_sha256']
            ||!is_string($e['observed_on']??null)||!$this->validDate($e['observed_on'])||$e['observed_on']<$row['observed_on']
            ||($e['state']??null)!=='PINNED_RELATION_AND_VERSION_REVIEW'
            ||($e['stated_artifact_relation']??null)!=='RENSTRA_AND_RKPD_REFERENCES_OBSERVED'
            ||($e['version_warning']??null)!=='UNFILLED_DOCUMENT_FIELDS_OBSERVED'
            ||($e['target_year_warning']??null)!=='PRIOR_YEAR_REFERENCE_OBSERVED'
            ||($e['referenced_artifact_bytes_identity']??null)!=='NOT_ESTABLISHED'
            ||($e['artifact_identity']??null)!=='NOT_ESTABLISHED'||($e['legal_adoption']??null)!=='NOT_ASSESSED'
            ||($e['numeric_admission']??null)!==0||($e['production_admission']??null)!=='DENIED'
            ||!is_array($e['references']??null)||!array_is_list($e['references'])||count($e['references'])!==4)$hold();
        $pages=['UNFILLED_PREFACE_DATE'=>3,'RENSTRA_REFERENCE'=>81,'RKPD_REFERENCE'=>81,'YEAR_REFERENCE_REVIEW'=>81];
        $seen=[];$pageHashes=[];
        foreach($e['references'] as $ref){
            $k=$ref['kind']??null;
            if(!is_string($k)||!isset($pages[$k])||isset($seen[$k])||($ref['page']??null)!==$pages[$k]
                ||($ref['state']??null)!=='DUAL_PARSER_LITERAL_OBSERVED')$hold();
            foreach(['literal_sha256','native_text_sha256','independent_text_sha256'] as $h)
                if(!is_string($ref[$h]??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$ref[$h]))$hold();
            $pair=[$ref['native_text_sha256'],$ref['independent_text_sha256']];
            if(isset($pageHashes[$ref['page']])&&$pageHashes[$ref['page']]!==$pair)$hold();
            $pageHashes[$ref['page']]=$pair;$seen[$k]=true;
        }
    }

    private function assertLegalAnnexLiteralEvidence(array $row):void
    {
        if(!array_key_exists('legal_annex_literal_evidence',$row))return;
        $e=$row['legal_annex_literal_evidence'];
        if(!is_array($e)||$row['artifact_type']!=='RENJA'||($e['schema']??null)!=='PI_LEGAL_ANNEX_LITERAL_CANDIDATE_V1'
            ||($e['state']??null)!=='DUAL_PARSER_SELECTED_LITERAL_MATCH'
            ||!is_string($e['observed_on']??null)||!$this->validDate($e['observed_on'])||$e['observed_on']<$row['observed_on']
            ||($e['original_sha256']??null)!==($row['selected_region_evidence']['source_sha256']??null)
            ||!is_string($e['source_sha256']??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$e['source_sha256'])
            ||$e['source_sha256']===$e['original_sha256']||!$this->safeSource($e['source_url']??null)
            ||!is_int($e['page']??null)||$e['page']<1||$e['page']>10000
            ||!is_int($e['row']??null)||$e['row']<1||!is_int($e['column']??null)||$e['column']<1
            ||!is_int($e['candidate_year']??null)||!is_string($e['literal']??null)
            ||($e['indicator']??null)!==$row['indicator_text']
            ||!is_string($e['literal_sha256']??null)||$e['literal_sha256']!==strtoupper(hash('sha256',$e['literal']))
            ||!is_string($e['qualification_receipt']??null)||!preg_match('~\Aqualification/[a-z0-9-]+/[a-z0-9-]+\.json\z~D',$e['qualification_receipt'])
            ||($e['code_year_binding']??null)!=='NOT_ESTABLISHED'||($e['legal_adoption']??null)!=='NOT_ASSESSED'
            ||($e['numeric_admission']??null)!==0||($e['production_admission']??null)!=='DENIED')
            throw new RuntimeException('PLANNING_LEGAL_ANNEX_LITERAL_HOLD');
        $periods=array_column($row['periods'],null,'year');
        if(!isset($periods[$e['candidate_year']])||$e['literal']!==$periods[$e['candidate_year']]['target_literal'].' '.$row['unit'])
            throw new RuntimeException('PLANNING_LEGAL_ANNEX_LITERAL_HOLD');
        if(isset($e['selected_components'])){
            $g=$e['selected_components'];
            $hold=static function():void{throw new RuntimeException('PLANNING_LEGAL_TARGET_COMPONENT_HOLD');};
            if(!is_array($g)||($g['state']??null)!=='SELECTED_CONTIGUOUS_COLUMN_REVIEW_REQUIRED'
                ||($g['physical_column_continuation']??null)!=='NOT_ESTABLISHED'||($g['semantic_identity']??null)!=='NOT_ESTABLISHED'
                ||($g['numeric_admission']??null)!==0||($g['production_admission']??null)!=='DENIED'
                ||!is_array($g['pages']??null)||!array_is_list($g['pages'])||count($g['pages'])!==9
                ||!is_array($g['code_candidate']['references']??null)||count($g['code_candidate']['references'])!==5
                ||($g['code_candidate']['binding']??null)!=='ADJACENT_ROW_REVIEW_REQUIRED'
                ||($g['code_candidate']['literal']??null)!==$row['code']
                ||($g['target_literal']['literal']??null)!==$e['literal']
                ||($g['target_literal']['page']??null)!==$e['page']||($g['target_literal']['row']??null)!==$e['row']
                ||($g['target_literal']['column']??null)!==$e['column']
                ||($g['header_year_role']['literal']??null)!=='Target '.$e['candidate_year']
                ||($g['header_year_role']['column']??null)!==$e['column']
                ||($g['header_year_role']['page']??null)!==$e['page']-8)$hold();
            $parts=[];$lastColumn=0;
            foreach($g['code_candidate']['references'] as $v){
                if(($v['page']??null)!==$e['page']||($v['row']??null)!==$e['row']-1
                    ||!is_int($v['column']??null)||$v['column']<=$lastColumn
                    ||!is_string($v['literal']??null)||!preg_match('/\A\d+(?:\.\d+)*\z/D',$v['literal']))$hold();
                $parts[]=$v['literal'];$lastColumn=$v['column'];
            }
            if(implode('.',$parts)!==$row['code'])$hold();
            $pass=0;$held=0;
            foreach($g['pages'] as $i=>$p){
                if(($p['page']??null)!==$e['page']-8+$i)$hold();
                if(($p['state']??null)==='EXACT_SELECTED_COLUMN_CELLS'&&($p['columns']??null)===[$e['column']])$pass++;
                elseif(($p['state']??null)==='TABLE_SCOPE_HOLD')$held++;
                else $hold();
            }
            if($pass!==4||$held!==5)$hold();
            if(isset($e['axis_supplement'])){
                $axis=$e['axis_supplement'];
                if(!is_array($axis)||($axis['schema']??null)!=='PI_LEGAL_TARGET_AXIS_SUPPLEMENT_RECEIPT_V1'
                    ||($axis['source_sha256']??null)!==$e['source_sha256']||($axis['source_url']??null)!==$e['source_url']
                    ||($axis['header_binding']??null)!=='NOT_ESTABLISHED'||($axis['semantic_identity']??null)!=='NOT_ESTABLISHED'
                    ||($axis['numeric_admission']??null)!==0||($axis['production_admission']??null)!=='DENIED'
                    ||!is_array($axis['selected_pages']??null)||count($axis['selected_pages'])!==9)$hold();
                $axisMatches=0;
                foreach($axis['selected_pages'] as $i=>$p){
                    $prior=$g['pages'][$i];
                    if(($p['page']??null)!==$prior['page']||($p['state']??null)!==$prior['state'])$hold();
                    if($p['state']==='EXACT_SELECTED_COLUMN_CELLS'){
                        if(($p['columns']??null)!==$prior['columns']||($p['exact_cells']??null)!==$prior['exact_cells'])$hold();
                        continue;
                    }
                    $v=$p['independent_axis_review']??null;
                    if(!is_array($v)||($v['state']??null)!=='DUAL_PARSER_SELECTED_AXIS_STROKE_CANDIDATE'
                        ||($v['header_binding']??null)!=='NOT_ESTABLISHED'
                        ||!is_numeric($v['common_vertical_extent']??null)||$v['common_vertical_extent']<100
                        ||!is_array($v['x_positions']??null)||count($v['x_positions'])!==2
                        ||!is_array($v['common_y_intervals']??null)||!$v['common_y_intervals'])$hold();
                    $xs=$v['x_positions'];$box=$g['target_literal']['bbox'];
                    if(abs($xs[0]-$box[0])>1||abs($xs[1]-$box[2])>1)$hold();
                    $sum=0;$end=null;
                    foreach($v['common_y_intervals'] as $interval){
                        if(!is_array($interval)||count($interval)!==2||!is_numeric($interval[0])||!is_numeric($interval[1])
                            ||$interval[1]<=$interval[0]||($end!==null&&$interval[0]<$end))$hold();
                        $sum+=$interval[1]-$interval[0];$end=$interval[1];
                    }
                    if(abs($sum-$v['common_vertical_extent'])>0.01)$hold();
                    $axisMatches++;
                }
                if($axisMatches!==5)$hold();
            }
            if(isset($e['cell_parity_supplement'])){
                $cp=$e['cell_parity_supplement'];
                if(!is_array($cp)||($cp['schema']??null)!=='PI_LEGAL_TARGET_CELL_PARITY_SUPPLEMENT_V1'
                    ||($cp['source_sha256']??null)!==$e['source_sha256']||($cp['source_url']??null)!==$e['source_url']
                    ||($cp['full_table_partition']??null)!=='NOT_ESTABLISHED'
                    ||($cp['header_binding']??null)!=='NOT_ESTABLISHED'||($cp['semantic_identity']??null)!=='NOT_ESTABLISHED'
                    ||($cp['numeric_admission']??null)!==0||($cp['production_admission']??null)!=='DENIED'
                    ||!is_array($cp['pages']??null)||!array_is_list($cp['pages'])||count($cp['pages'])!==5)$hold();
                $heldPages=array_column(array_values(array_filter($g['pages'],static fn($p)=>$p['state']==='TABLE_SCOPE_HOLD')),'page');
                $total=0;
                foreach($cp['pages'] as $i=>$p){
                    $q=$p['cell_parity']??null;
                    if(($p['page']??null)!==$heldPages[$i]||($p['original_state']??null)!=='TABLE_SCOPE_HOLD'
                        ||!is_array($q)||($p['strict_parity']??null)!==$q
                        ||($q['native_tables']??null)!==1||($q['reference_tables']??null)!==1
                        ||!is_int($q['reference_cells']??null)||$q['reference_cells']<1||$q['reference_cells']>10000
                        ||($q['exact_geometry_and_literal']??null)!==$q['reference_cells']
                        ||($q['geometry_only']??null)!==0||($q['unmatched']??null)!==0||($q['ambiguous']??null)!==0
                        ||!is_array($q['selected_target_column']??null)||!$q['selected_target_column'])$hold();
                    $total+=$q['reference_cells'];
                    $seen=[];
                    foreach($q['selected_target_column'] as $cell){
                        if(($cell['reference_table']??null)!==1||($cell['native_table']??null)!==1
                            ||($cell['reference_column']??null)!==$e['column']||($cell['native_column']??null)!==$e['column']
                            ||!is_int($cell['reference_row']??null)||$cell['reference_row']<1
                            ||!is_int($cell['native_row']??null)||$cell['native_row']<1
                            ||isset($seen[$cell['reference_row']])
                            ||!preg_match('/\A[A-F0-9]{64}\z/D',$cell['literal_sha256']??'')
                            ||!is_array($cell['bbox']??null)||count($cell['bbox'])!==4)$hold();
                        $box=$cell['bbox'];foreach($box as $v)if(!is_numeric($v)||!is_finite((float)$v))$hold();
                        if($box[1]>=$box[3]||abs($box[0]-$g['target_literal']['bbox'][0])>1||abs($box[2]-$g['target_literal']['bbox'][2])>1)$hold();
                        $seen[$cell['reference_row']]=true;
                    }
                }
                if($total!==707||($cp['totals']??null)!==['refs'=>$total,'exact'=>$total,'unmatched'=>0,'ambiguous'=>0,'geometry_only'=>0])$hold();
            }
        }
    }

    private function assertSelectedLiteralEvidence(array $row):void
    {
        if(!array_key_exists('selected_literal_evidence',$row))return;
        $e=$row['selected_literal_evidence'];
        if(!is_array($e)||($e['schema']??null)!=='PI_SELECTED_LITERAL_EVIDENCE_V1'
            ||($e['state']??null)!=='INDEPENDENT_SELECTED_SCOPE_MATCH'
            ||!is_string($e['source_sha256']??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$e['source_sha256'])
            ||($e['source_url']??null)!==$row['source_url']
            ||($e['code']??null)!==$row['code']||($e['unit']??null)!==$row['unit']
            ||($e['indicator_text']??null)!==$row['indicator_text']
            ||($e['document_stage']??null)!==$row['artifact_stage']
            ||($e['source_policy']??null)!=='PUBLIC_OFFICIAL_INTERNAL_USE'
            ||!is_string($e['observed_on']??null)||!$this->validDate($e['observed_on'])||$e['observed_on']<$row['observed_on']
            ||!is_int($e['page']??null)||$e['page']<1||$e['page']>10000
            ||!is_string($e['archive_bundle_id']??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$e['archive_bundle_id'])
            ||!is_string($e['qualification_receipt']??null)||!preg_match('~\Aqualification/[a-z0-9-]+/[a-z0-9-]+\.json\z~D',$e['qualification_receipt'])
            ||($e['numeric_admission']??null)!==0||($e['production_admission']??null)!=='DENIED'
            ||!is_array($e['periods']??null)||!array_is_list($e['periods'])||!$e['periods'])
            throw new RuntimeException('PLANNING_LITERAL_EVIDENCE_SCOPE_HOLD');
        foreach(['fresh_run','replay_run','archive_run'] as $key)
            if(!is_int($e[$key]??null)||$e[$key]<1)throw new RuntimeException('PLANNING_LITERAL_EVIDENCE_SCOPE_HOLD');
        $periods=array_column($row['periods'],null,'year');$seen=[];
        foreach($e['periods'] as $p){
            $y=$p['year']??null;
            if(!is_int($y)||isset($seen[$y])||!isset($periods[$y])
                ||($p['target_literal']??null)!==$periods[$y]['target_literal']
                ||!is_array($p['value_word_ids']??null)||!array_is_list($p['value_word_ids'])||!$p['value_word_ids']
                ||count($p['value_word_ids'])>128)
                throw new RuntimeException('PLANNING_LITERAL_EVIDENCE_PERIOD_HOLD');
            foreach(['anchor_row','value_row','column'] as $key)
                if(!is_int($p[$key]??null)||$p[$key]<0)throw new RuntimeException('PLANNING_LITERAL_EVIDENCE_PERIOD_HOLD');
            foreach($p['value_word_ids'] as $id)
                if(!is_string($id)||!preg_match('/\A[A-F0-9]{64}\z/D',$id))throw new RuntimeException('PLANNING_LITERAL_EVIDENCE_PERIOD_HOLD');
            $seen[$y]=true;
        }
    }

    /** A selected coordinate receipt is distinct from an automatic table
     * reconstruction or archive replay. All nine frozen region checks are
     * required; the split code and separately located header are explicit. */
    private function assertSelectedRegionEvidence(array $row):void
    {
        if(!array_key_exists('selected_region_evidence',$row))return;
        $e=$row['selected_region_evidence'];
        if(!is_array($e)||($e['schema']??null)!=='PI_SELECTED_REGION_LITERAL_EVIDENCE_V1'
            ||($e['state']??null)!=='INDEPENDENT_SELECTED_REGION_MATCH'||$row['artifact_type']!=='RENJA'
            ||!is_string($e['source_sha256']??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$e['source_sha256'])
            ||($e['source_url']??null)!==$row['source_url']||($e['code']??null)!==$row['code']
            ||($e['unit']??null)!==$row['unit']||($e['indicator_text']??null)!==$row['indicator_text']
            ||($e['document_stage']??null)!==$row['artifact_stage']
            ||!is_string($e['observed_on']??null)||!$this->validDate($e['observed_on'])||$e['observed_on']<$row['observed_on']
            ||!is_int($e['physical_pages']??null)||$e['physical_pages']<1||$e['physical_pages']>10000
            ||!is_int($e['page']??null)||!is_int($e['header_page']??null)||$e['header_page']<1
            ||$e['header_page']>=$e['page']||$e['page']>$e['physical_pages']
            ||!is_int($e['qualification_run']??null)||$e['qualification_run']<1
            ||!is_int($e['qualification_job']??null)||$e['qualification_job']<1
            ||!is_string($e['qualification_commit']??null)||!preg_match('/\A[a-f0-9]{40}\z/D',$e['qualification_commit'])
            ||!is_string($e['qualification_receipt']??null)||!preg_match('~\Aqualification/[a-z0-9-]+/[a-z0-9-]+\.json\z~D',$e['qualification_receipt'])
            ||($e['qualification_scope']??null)!=='FROZEN_VISUAL_REGIONS_NATIVE_WORD_MATCH'
            ||($e['header_continuation']??null)!=='MANUALLY_REFERENCED_NOT_AUTOMATICALLY_VERIFIED'
            ||($e['archive_replay']??null)!=='NOT_QUALIFIED'
            ||($e['numeric_admission']??null)!==0||($e['production_admission']??null)!=='DENIED'
            ||!is_array($e['periods']??null)||!array_is_list($e['periods'])||count($e['periods'])!==1
            ||!is_array($e['regions']??null)||!array_is_list($e['regions'])||count($e['regions'])!==9)
            throw new RuntimeException('PLANNING_REGION_EVIDENCE_SCOPE_HOLD');
        $p=$e['periods'][0];$expected=$row['periods'][0];
        if(($p['year']??null)!==$expected['year']||($p['target_literal']??null)!==$expected['target_literal']
            ||!is_int($p['column']??null)||$p['column']<1||$p['column']>200)
            throw new RuntimeException('PLANNING_REGION_EVIDENCE_PERIOD_HOLD');
        $parts=explode('.',$row['code']);
        if(count($parts)!==6)throw new RuntimeException('PLANNING_REGION_EVIDENCE_CODE_HOLD');
        $expectedRegions=['code_1'=>$parts[0],'code_2'=>$parts[1],'code_3'=>$parts[2],
            'code_4'=>$parts[3].'.'.$parts[4],'code_5'=>$parts[5],
            'indicator'=>$row['indicator_text'],'target'=>$p['target_literal'].' '.$row['unit'],
            'year_role_header'=>'Target '.$p['year'],'header_number'=>(string)$p['column']];
        $seen=[];$wordIds=[];
        $normal=static fn(string $v):string=>mb_strtolower(preg_replace('/\s+/u','',trim($v))??'');
        foreach($e['regions'] as $r){
            $id=$r['id']??null;
            if(!is_string($id)||!isset($expectedRegions[$id])||isset($seen[$id])
                ||($r['state']??null)!=='SELECTED_REGION_MATCH'
                ||($r['page']??null)!==(in_array($id,['year_role_header','header_number'],true)?$e['header_page']:$e['page'])
                ||!is_string($r['actual']??null)||$normal($r['actual'])!==$normal($expectedRegions[$id])
                ||($r['boundary_word_ids']??null)!==[]
                ||!is_array($r['word_ids']??null)||!array_is_list($r['word_ids'])||!$r['word_ids']||count($r['word_ids'])>128
                ||!is_array($r['preview_box']??null)||!array_is_list($r['preview_box'])||count($r['preview_box'])!==4)
                throw new RuntimeException('PLANNING_REGION_EVIDENCE_CHECK_HOLD');
            foreach($r['preview_box'] as $v)if(!is_int($v)||$v<0||$v>10000)throw new RuntimeException('PLANNING_REGION_EVIDENCE_BOX_HOLD');
            [$x1,$y1,$x2,$y2]=$r['preview_box'];
            if($x2<=$x1||$y2<=$y1)throw new RuntimeException('PLANNING_REGION_EVIDENCE_BOX_HOLD');
            foreach($r['word_ids'] as $w){
                if(!is_string($w)||!preg_match('/\A[A-F0-9]{64}\z/D',$w)||isset($wordIds[$w]))
                    throw new RuntimeException('PLANNING_REGION_EVIDENCE_WORD_HOLD');
                $wordIds[$w]=true;
            }
            $seen[$id]=true;
        }
    }

    /** Metadata discovery is not a verified legal timeline. The existing
     * catalogue exposes candidates for acquisition but never chooses a version
     * by target year or promotes an unpinned source. */
    private function assertOfficialVersionInventory(array $data):void
    {
        if(!array_key_exists('official_version_inventory',$data))return;
        $v=$data['official_version_inventory'];
        if(!is_array($v)||($v['schema']??null)!=='PI_OFFICIAL_NOMENCLATURE_VERSION_DISCOVERY_V1'
            ||!is_string($v['observed_on']??null)||!$this->validDate($v['observed_on'])
            ||($v['scope']??null)!=='OFFICIAL_SOURCE_DISCOVERY_NOT_EFFECTIVE_VERSION_SELECTION'
            ||($v['national_master_verified']??null)!==false||($v['legal_applicability']??null)!=='NOT_ASSESSED'
            ||($v['production_admission']??null)!=='DENIED'
            ||!is_array($v['instruments']??null)||!array_is_list($v['instruments'])
            ||count($v['instruments'])<2||count($v['instruments'])>30)
            throw new RuntimeException('NOMENCLATURE_VERSION_INVENTORY_HOLD');
        $seen=[];$base=null;$priorYear=0;$ordinal=0;
        $safe=static function(mixed $url):bool{
            if(!is_string($url)||strlen($url)>2048||!filter_var($url,FILTER_VALIDATE_URL))return false;
            $p=parse_url($url);
            return is_array($p)&&($p['scheme']??null)==='https'&&!isset($p['user'],$p['pass'])&&!isset($p['port'])
                &&!isset($p['user'])&&!isset($p['pass'])&&in_array($p['host']??'',[
                    'bapperida.kepulauanselayarkab.go.id','bappeda.bengkaliskab.go.id',
                    'bpkad.sumbarprov.go.id','bapperida.purworejokab.go.id','rkpd.salatiga.go.id','bpkad.padang.go.id','bapperida.jambikota.go.id'
                ],true);
        };
        foreach($v['instruments'] as $i=>$r){
            if(!is_array($r)||!is_string($r['id']??null)||!preg_match('/\A[A-Z0-9-]{1,80}\z/D',$r['id'])||isset($seen[$r['id']])
                ||!is_string($r['number']??null)||!preg_match('/\A[0-9.-]{1,60}\z/D',$r['number'])
                ||!is_int($r['document_year']??null)||$r['document_year']<$priorYear||$r['document_year']>2100
                ||$r['document_year']>(int)substr($v['observed_on'],0,4)
                ||!array_key_exists('effective_date',$r)||$r['effective_date']!==null
                ||!array_key_exists('applicable_planning_periods',$r)||$r['applicable_planning_periods']!==null
                ||($r['legal_version_selection']??null)!=='NOT_PERFORMED'
                ||!is_array($r['source_discovery']??null)||!array_is_list($r['source_discovery'])||!$r['source_discovery']||count($r['source_discovery'])>5
                ||!array_key_exists('source_pdf_pin',$r)||!array_key_exists('amends',$r)||!array_key_exists('amendment_ordinal',$r))
                throw new RuntimeException('NOMENCLATURE_VERSION_ENTRY_HOLD');
            if($i===0){
                if($r['kind']!=='REGULATORY_FRAMEWORK'||$r['amends']!==null||$r['amendment_ordinal']!==null)
                    throw new RuntimeException('NOMENCLATURE_VERSION_LINEAGE_HOLD');
            }elseif($i===1){
                if($r['kind']!=='BASE_DECISION'||$r['amends']!==null||$r['amendment_ordinal']!==0)
                    throw new RuntimeException('NOMENCLATURE_VERSION_LINEAGE_HOLD');
                $base=$r['id'];
            }elseif($r['kind']!=='AMENDMENT'||$r['amends']!==$base||$r['amendment_ordinal']!==++$ordinal){
                throw new RuntimeException('NOMENCLATURE_VERSION_LINEAGE_HOLD');
            }
            foreach($r['source_discovery'] as $d)
                if(($d['kind']??null)!=='OFFICIAL_GOVERNMENT_METADATA'||!$safe($d['url']??null))
                    throw new RuntimeException('NOMENCLATURE_VERSION_SOURCE_HOLD');
            if(($p=$r['source_pdf_pin'])!==null){
                if(!is_array($p)||!$safe($p['url']??null)||!is_string($p['sha256']??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$p['sha256'])
                    ||!is_int($p['physical_pages']??null)||$p['physical_pages']<1||$p['physical_pages']>10000
                    ||!is_array($p['selected_pages']??null)||!array_is_list($p['selected_pages'])||!$p['selected_pages']||count($p['selected_pages'])>100
                    ||!is_int($p['qualification_run']??null)||$p['qualification_run']<1
                    ||($p['scope']??null)!=='SELECTED_PAGE_PERSISTENT_REFERENCE_MATCH_NOT_COMPLETE_MASTER')
                    throw new RuntimeException('NOMENCLATURE_VERSION_PIN_HOLD');
                $pages=[];foreach($p['selected_pages'] as $page){
                    if(!is_int($page)||$page<1||$page>$p['physical_pages']||isset($pages[$page]))throw new RuntimeException('NOMENCLATURE_VERSION_PIN_HOLD');
                    $pages[$page]=true;
                }
            }
            if(isset($r['source_acquisition']))$this->assertSourceByteObservation($r['source_acquisition'],$v['observed_on'],$safe);
            if(isset($r['ocr_clause_observation']))$this->assertOcrClauseObservation($r['ocr_clause_observation'],$v['observed_on']);
            $seen[$r['id']]=true;$priorYear=$r['document_year'];
        }
    }

    /** Transport observation is not an archived master, legal effective date
     * or accepted nomenclature code. Validate the bounded receipt separately. */
    private function assertSourceByteObservation(array $a,string $cutoff,callable $safe):void
    {
        $hash=static fn($v)=>is_string($v)&&preg_match('/\A[A-F0-9]{64}\z/D',$v)===1;
        if(($a['schema']??null)!=='PI_NOMENCLATURE_BYTE_OBSERVATION_V1'
            ||!is_string($a['observed_on']??null)||!$this->validDate($a['observed_on'])||$a['observed_on']>$cutoff
            ||!is_int($a['run_id']??null)||$a['run_id']<1||!is_int($a['job_id']??null)||$a['job_id']<1
            ||!in_array($a['state']??null,['PDF_BYTES_OBSERVED_COVER_MATCH','PDF_BYTES_OBSERVED_IDENTITY_HOLD'],true)
            ||!$safe($a['url']??null)||!$hash($a['source_sha256']??null)
            ||!is_int($a['bytes']??null)||$a['bytes']<5||$a['bytes']>80*1024*1024
            ||!is_int($a['physical_pages']??null)||$a['physical_pages']<1||$a['physical_pages']>10000
            ||($a['original_retention']??null)!=='DISPOSABLE_RUNNER_BYTES_NOT_ARCHIVED'
            ||($a['rights']??null)!=='NOT_ASSESSED'||($a['production_admission']??null)!=='DENIED'
            ||!array_key_exists('effective_date',$a)||$a['effective_date']!==null
            ||!array_key_exists('applicable_planning_periods',$a)||$a['applicable_planning_periods']!==null
            ||!is_array($a['observed_pages']??null)||!array_is_list($a['observed_pages'])||count($a['observed_pages'])>8
            ||!is_array($a['clause_candidates']??null)||!array_is_list($a['clause_candidates'])||count($a['clause_candidates'])>20)
            throw new RuntimeException('NOMENCLATURE_SOURCE_OBSERVATION_HOLD');
        $pages=[];
        foreach($a['observed_pages'] as $p){
            if(!is_int($p['page']??null)||$p['page']<1||$p['page']>min(8,$a['physical_pages'])||isset($pages[$p['page']])
                ||!$hash($p['text_sha256']??null)||!is_bool($p['nonempty']??null))
                throw new RuntimeException('NOMENCLATURE_SOURCE_PAGE_HOLD');
            $pages[$p['page']]=$p;
        }
        if($a['state']==='PDF_BYTES_OBSERVED_COVER_MATCH'){
            $p=$a['cover_page']??null;
            if(!in_array($p,[1,2],true)||!($pages[$p]['nonempty']??false)||($a['cover_identity']??null)!=='LITERAL_HEADING_CANDIDATE')
                throw new RuntimeException('NOMENCLATURE_SOURCE_COVER_HOLD');
        }elseif(($a['cover_page']??null)!==null||($a['cover_identity']??null)!=='NOT_ESTABLISHED')
            throw new RuntimeException('NOMENCLATURE_SOURCE_COVER_HOLD');
        foreach($a['clause_candidates'] as $c){
            if(!is_int($c['page']??null)||!isset($pages[$c['page']])||$c['text_sha256']!==$pages[$c['page']]['text_sha256']
                ||!$pages[$c['page']]['nonempty']||!is_string($c['literal']??null)||mb_strlen($c['literal'])>280
                ||($c['state']??null)!=='LITERAL_REVIEW_REQUIRED')
                throw new RuntimeException('NOMENCLATURE_SOURCE_CLAUSE_HOLD');
        }
    }

    private function assertOcrClauseObservation(array $a,string $cutoff):void
    {
        $hash=static fn($v)=>is_string($v)&&preg_match('/\A[A-F0-9]{64}\z/D',$v)===1;
        $url=$a['url']??null;
        $p=is_string($url)?parse_url($url):false;
        if(($a['schema']??null)!=='PI_NOMENCLATURE_OCR_CLAUSE_OBSERVATION_V1'
            ||!is_array($p)||($p['scheme']??null)!=='https'||($p['host']??null)!=='dinsos.tarakankota.go.id'
            ||isset($p['user'])||isset($p['pass'])||isset($p['port'])
            ||!$hash($a['source_sha256']??null)||!is_int($a['run_id']??null)||$a['run_id']<1
            ||!is_int($a['job_id']??null)||$a['job_id']<1||!is_string($a['observed_on']??null)
            ||!$this->validDate($a['observed_on'])||$a['observed_on']>$cutoff
            ||!is_int($a['physical_pages']??null)||$a['physical_pages']<1||$a['physical_pages']>10000
            ||!is_int($a['bytes']??null)||$a['bytes']<5||$a['bytes']>80*1024*1024
            ||($a['cover_identity']??null)!=='OCR_HEADING_CANDIDATE'
            ||($a['source_scope']??null)!=='SELECTED_OCR_CLAUSES_NOT_VISUALLY_CERTIFIED'
            ||!array_key_exists('effective_date',$a)||$a['effective_date']!==null
            ||!array_key_exists('applicable_planning_periods',$a)||$a['applicable_planning_periods']!==null
            ||($a['legal_applicability']??null)!=='NOT_ASSESSED'||($a['numeric_admission']??null)!==0
            ||($a['production_admission']??null)!=='DENIED'||!is_array($a['clause_candidates']??null)
            ||!array_is_list($a['clause_candidates'])||count($a['clause_candidates'])>20)
            throw new RuntimeException('NOMENCLATURE_OCR_CLAUSE_HOLD');
        foreach($a['clause_candidates'] as $c){
            if(!is_int($c['page']??null)||$c['page']<1||$c['page']>min(4,$a['physical_pages'])
                ||!$hash($c['text_sha256']??null)||!$hash($c['raster_sha256']??null)
                ||!is_int($c['line_start']??null)||$c['line_start']<1||!is_int($c['line_end']??null)
                ||$c['line_end']<$c['line_start']||$c['line_end']-$c['line_start']>10
                ||!is_string($c['literal']??null)||trim($c['literal'])===''||mb_strlen($c['literal'])>280
                ||($c['basis']??null)!=='OCR_NOT_VISUALLY_CERTIFIED'||($c['state']??null)!=='LITERAL_REVIEW_REQUIRED')
                throw new RuntimeException('NOMENCLATURE_OCR_CLAUSE_HOLD');
        }
    }

    /** Inventory lineage is not a determination of effective law. */
    private function assertOfficialImplementationContext(array $data):void
    {
        if(!array_key_exists('official_implementation_context',$data))return;
        $c=$data['official_implementation_context'];
        $hold=static function():never{throw new RuntimeException('PI_OFFICIAL_IMPLEMENTATION_CONTEXT_HOLD');};
        if(!is_array($c)||($c['schema']??null)!=='PI_OFFICIAL_IMPLEMENTATION_CONTEXT_V1'
            ||!is_string($c['observed_on']??null)||!$this->validDate($c['observed_on'])
            ||($c['state']??null)!=='SECONDARY_OFFICIAL_CONTEXT_REVIEW_REQUIRED'
            ||($c['primary_text_verified']??null)!==false||($c['effective_version_selected']??null)!==false
            ||($c['legal_applicability']??null)!=='NOT_ASSESSED'||($c['numeric_admission']??null)!==0
            ||($c['production_admission']??null)!=='DENIED'||!is_array($c['items']??null)
            ||!array_is_list($c['items'])||count($c['items'])!==3)$hold();
        $spec=[
            'REPORTED_EFFECTIVE_DATE'=>['https://simfoni.kaltimprov.go.id/berita-dan-informasi/perhitungan-mandatory-spending-belanja-pegawai-daerah','REGIONAL_FINANCE_EXPLANATION'],
            'REPORTED_PLANNING_IMPLEMENTATION_YEAR'=>['https://bapperida.purworejokab.go.id/sosialisasi-kepmendagri-no-9001861-tahun-2026-','SOCIALIZATION_PLANNING_AND_BUDGETING'],
            'OFFICIAL_DOWNLOAD_REFERRAL'=>['https://bpkad.denpasarkota.go.id/page/portal-penyusunan-rka','PUBLIC_LINK_ONLY_BYTES_NOT_ACQUIRED']
        ];
        $seen=[];
        foreach($c['items'] as $item){
            $kind=$item['kind']??null;
            if(!is_string($kind)||!isset($spec[$kind])||isset($seen[$kind])
                ||($item['instrument_id']??null)!=='KMD-861-2026'
                ||($item['source_url']??null)!==$spec[$kind][0]||($item['scope']??null)!==$spec[$kind][1]
                ||!array_key_exists('reported_date',$item)||!array_key_exists('reported_year',$item))$hold();
            if($kind==='REPORTED_EFFECTIVE_DATE'){
                if($item['reported_date']!=='2026-05-07'||$item['reported_year']!==null||isset($item['download_url']))$hold();
            }elseif($kind==='REPORTED_PLANNING_IMPLEMENTATION_YEAR'){
                if($item['reported_date']!==null||$item['reported_year']!==2027||isset($item['download_url']))$hold();
            }elseif($item['reported_date']!==null||$item['reported_year']!==null
                ||($item['download_url']??null)!=='https://drive.google.com/file/d/1Sx7K3AAC245CFEpj1Kl0K34XlRVhP9Ee/view?usp=drive_link')$hold();
            $seen[$kind]=true;
        }
        if(!in_array('KMD-861-2026',array_column($data['official_version_inventory']['instruments']??[],'id'),true))$hold();
    }

    /** This receipt records a bounded visual reading of an unauthenticated
     * public copy. Its year references are not a code-level applicability rule.
     * Only the retained observation shape is admitted; no legal promotion.
     */
    private function assertRegulatoryTransitionContext(array $data):void
    {
        if(!array_key_exists('selected_regulatory_transition_context',$data))return;
        $c=$data['selected_regulatory_transition_context'];
        $hold=static function():never{throw new RuntimeException('PI_REGULATORY_TRANSITION_CONTEXT_HOLD');};
        if(!is_array($c)||($c['schema']??null)!=='PI_REGULATORY_VISUAL_CLAUSE_REVIEW_V1'
            ||($c['observed_on']??null)!=='2026-12-15'
            ||($c['instrument_id']??null)!=='KMD-861-2026'
            ||($c['state']??null)!=='PUBLIC_COPY_VISUAL_REVIEW_NOT_BYTE_PINNED'
            ||($c['source_url']??null)!=='https://samsatwamena.id/download.php?id=19'
            ||($c['official_referral']??null)!=='https://bappeda.bengkaliskab.go.id/web/download/produk-hukum'
            ||($c['official_download_candidate']??null)!=='https://bappeda.bengkaliskab.go.id/web/unduh/449/17139305681KEPMENDAGRI_NOMOR_900.1-861_TAHUN_2026.pdf'
            ||!array_key_exists('source_sha256',$c)||$c['source_sha256']!==null)$hold();
        $expected=[
            ['page'=>4,'clause'=>'KEEMPAT a','role'=>'PLANNING_DEACTIVATION','year_from'=>2026,'year_to'=>null,'annex_binding_required'=>true],
            ['page'=>4,'clause'=>'KEEMPAT b','role'=>'BUDGET_DEACTIVATION','years'=>[2026,2027],'annex_binding_required'=>true],
            ['page'=>4,'clause'=>'KEEMPAT c','role'=>'REPORTING_DEACTIVATION','years'=>[2027,2028],'annex_binding_required'=>true],
            ['page'=>5,'clause'=>'KEENAM','role'=>'COMMENCEMENT_AT_STIPULATION','reported_date'=>'2026-05-07']
        ];
        $qualification=['visual_pages'=>[4,5],'official_download_bytes_verified'=>false,
            'copy_provenance'=>'PUBLIC_COPY_NOT_AUTHENTICATED','annex_code_membership'=>'NOT_VERIFIED',
            'effective_version_selected'=>false,'legal_applicability'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(($c['observations']??null)!==$expected||($c['qualification']??null)!==$qualification
            ||!in_array('KMD-861-2026',array_column($data['official_version_inventory']['instruments']??[],'id'),true))$hold();
    }

    private function assertSelected861AnnexRow(array $data):void
    {
        if(!array_key_exists('selected_861_annex_row_evidence',$data))return;
        $r=$data['selected_861_annex_row_evidence'];
        $hold=static function():never{throw new RuntimeException('PI_SELECTED_861_ANNEX_ROW_HOLD');};
        if(!is_array($r)||($r['schema']??null)!=='PI_861_ANNEX_ROW_REVIEW_V1'
            ||($r['instrument_id']??null)!=='KMD-861-2026'
            ||($r['source_url']??null)!=='https://samsatwamena.id/download.php?id=19'
            ||($r['source_sha256']??null)!=='B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD'
            ||($r['source_provenance']??null)!=='PUBLIC_COPY_NOT_AUTHENTICATED'
            ||($r['page']??null)!==1675||($r['physical_pages']??null)!==2684||($r['page_rotation']??null)!==0
            ||($r['target_code']??null)!=='2.11.11.2.01.0004'
            ||($r['state']??null)!=='EXACT_SELECTED_ROW_LITERAL_PARITY_REVIEW_REQUIRED'
            ||($r['primary_text_verified']??null)!==false||($r['annex_code_membership']??null)!=='NOT_VERIFIED'
            ||($r['deactivation_status']??null)!=='NOT_VERIFIED'||($r['legal_applicability']??null)!=='NOT_ASSESSED'
            ||($r['numeric_admission']??null)!==0||($r['production_admission']??null)!=='DENIED'
            ||($r['workflow_run']??null)!==49442528833||($r['workflow_job']??null)!==152195315213
            ||($r['observed_on']??null)!=='2026-12-15'||($r['http']??null)!=='200'||($r['curl_exit']??null)!==0
            ||!isset($data['selected_regulatory_transition_context'])
            ||!is_array($r['rows']??null)||!array_is_list($r['rows'])||count($r['rows'])!==1)$hold();
        $row=$r['rows'][0];
        if(!is_array($row)||($row['table']??null)!==1||($row['row']??null)!==3||($row['all_cells_exact']??null)!==true
            ||!is_array($row['cells']??null)||!array_is_list($row['cells'])||count($row['cells'])!==9
            ||($row['header_candidates']??null)!==[
                ['KODE','','','','','NOMENKLATUR URUSAN KABUPATEN/KOTA','KINERJA','INDIKATOR','SATUAN'],
                ['URUSAN / UNSUR','BIDANG URUSAN/ BIDANG UNSUR','PROGRAM','KEGIATAN','SUB KEGIATAN','','','','']])$hold();
        $expected=['2','11','11','2.01','0004',
            'Peningkatan Peran Serta Masyarakat dalam Pengelolaan Persampahan',
            'Meningkatnya Pemahaman, Kesadaran, Kepedulian, dan Peran Aktif Masyarakat dan Para Pihak Lainnya dalam Pengelolaan Sampah',
            'Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat','Kelompok'];
        $prior=null;
        foreach($row['cells'] as $i=>$cell){
            $literal=$expected[$i];$hash=strtoupper(hash('sha256',$literal));
            if(!is_array($cell)||($cell['column']??null)!==$i+1||($cell['state']??null)!=='EXACT_LITERAL_PARITY'
                ||($cell['native_literal']??null)!==$literal||($cell['poppler_literal']??null)!==$literal
                ||($cell['native_sha256']??null)!==$hash||($cell['poppler_sha256']??null)!==$hash
                ||!is_array($cell['bbox']??null)||!array_is_list($cell['bbox'])||count($cell['bbox'])!==4)$hold();
            $b=$cell['bbox'];foreach($b as $v)if((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||$v<0||$v>20000)$hold();
            if($b[0]>=$b[2]||$b[1]>=$b[3]||($prior!==null&&($prior[2]!==$b[0]||$prior[1]!==$b[1]||$prior[3]!==$b[3])))$hold();
            $prior=$b;
        }
    }

    private function assert861MinistryByteProvenance(array $data):void
    {
        if(!array_key_exists('selected_861_ministry_byte_provenance',$data))return;
        $r=$data['selected_861_ministry_byte_provenance'];
        $pin='B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD';
        $hold=static function():never{throw new RuntimeException('PI_861_MINISTRY_PROVENANCE_HOLD');};
        if(!is_array($r)||($r['schema']??null)!=='PI_861_MINISTRY_BYTE_PROVENANCE_V1'
            ||($r['instrument_id']??null)!=='KMD-861-2026'
            ||($r['source_url']??null)!=='https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf'
            ||($r['metadata_url']??null)!=='https://bappelitbangda.bulukumbakab.go.id/lampiran-peraturan'
            ||($r['source_sha256']??null)!==$pin||($r['compared_public_copy_sha256']??null)!==$pin
            ||($r['exact_public_copy_byte_match']??null)!==true
            ||($r['physical_pages']??null)!==2684||($r['bytes']??null)!==10375591||($r['http']??null)!=='200'
            ||($r['cover_identity']??null)!=='OCR_HEADING_CANDIDATE'||($r['cover_page']??null)!==1
            ||($r['observed_on']??null)!=='2026-12-15'||($r['workflow_run']??null)!==49447806776
            ||($r['workflow_job']??null)!==152213402378
            ||($r['signature_authentication']??null)!=='NOT_PERFORMED'||($r['legal_applicability']??null)!=='NOT_ASSESSED'
            ||($r['numeric_admission']??null)!==0||($r['production_admission']??null)!=='DENIED'
            ||($data['selected_861_annex_row_evidence']['source_sha256']??null)!==$pin
            ||($r['cover_evidence']??null)!==[
                'page'=>1,'raster_sha256'=>'9E3666D9D17636AB503DEBCB5445C6D427AD1838989C7C048DF9A6E958BFAEAE',
                'ocr_text_sha256'=>'3521C6D8C1E97F99E587B717B08FFA57EEB88E21A27F763A0121FC0AEB7E9B37',
                'heading_match'=>true,'basis'=>'TESSERACT_IND_180_DPI_NOT_VISUALLY_CERTIFIED'])$hold();
    }

    private function ministry861ByteReview(array $data):array
    {
        $r=$data['selected_861_ministry_byte_provenance']??null;
        return ['schema'=>'PI_861_MINISTRY_BYTE_REVIEW_V1',
            'state'=>$r?'MINISTRY_DOMAIN_EXACT_BYTE_MATCH_OCR_HEADING_REVIEW_REQUIRED':'NO_MINISTRY_BYTE_RECEIPT',
            'receipt'=>$r,'same_original_not_independent'=>true,
            'signature_authentication'=>'NOT_PERFORMED','effective_version_selected'=>false,
            'legal_applicability'=>'NOT_ASSESSED','deactivation_status'=>'NOT_VERIFIED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function selected861AnnexRowReview(array $data,string $code):array
    {
        $r=$data['selected_861_annex_row_evidence']??null;
        $match=$r!==null&&$r['target_code']===$code;
        return ['schema'=>'PI_SELECTED_861_ANNEX_ROW_REVIEW_V1','code'=>$code,
            'state'=>$match?'EXACT_PUBLIC_COPY_ROW_LITERAL_PARITY_REVIEW_REQUIRED':'NO_SELECTED_PUBLIC_COPY_ROW_MATCH',
            'receipt'=>$match?$r:null,'registry_shared_not_independent'=>true,
            'effective_version_selected'=>false,'primary_text_verified'=>false,'annex_code_membership'=>'NOT_VERIFIED',
            'deactivation_status'=>'NOT_VERIFIED','legal_applicability'=>'NOT_ASSESSED',
            'semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function primary861VisualContext(array $data,string $code,int $year):array
    {
        $expected=['schema'=>'PI_861_PRIMARY_VISUAL_CONTEXT_V1','instrument_id'=>'KMD-861-2026','source_url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','previous_hosted_source_sha256'=>'B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD','hash_basis'=>'PRIOR_HOSTED_PIN_NOT_REHASHED_IN_VISUAL_REVIEW','observed_on'=>'2026-12-15','visual_pages'=>[1,4,5,6,1674,1675],'declared_effective_date'=>'2026-05-07','authority_reference'=>'Permendagri 90/2019 Pasal 6 dan Lampiran Huruf A angka 4 (Menimbang a)','authority_page'=>1,'effective_date_page'=>5,'copy_mark_page'=>6,'copy_mark'=>'SALINAN_BERTANDA_PENGESAHAN_TERLIHAT','signature_authentication'=>'NOT_PERFORMED','transition_page'=>4,'transition_scope'=>'DEACTIVATION_ONLY_IF_ANNEX_BINDS_CODE','transition'=>['planning_from'=>2026,'budget_years'=>[2026,2027],'reporting_years'=>[2027,2028]],'hierarchy'=>['program_code'=>'2.11.11','program_label'=>'Program Pengelolaan Persampahan','activity_code'=>'2.11.11.2.01','activity_label'=>'Pengelolaan Sampah','parent_page'=>1674,'subactivity_code'=>'2.11.11.2.01.0004','subactivity_label'=>'Peningkatan Peran Serta Masyarakat dalam Pengelolaan Persampahan','unit'=>'Kelompok','subactivity_page'=>1675,'section'=>'UPDATE_ANNEX_NOT_DEACTIVATION_LIST'],'planning_deactivation_example'=>['code'=>'1.01.02.2.01.0002','label'=>'Penambahan Ruang Kelas Baru','page'=>2562,'jurisdiction_level'=>'KABUPATEN_KOTA','annex_section'=>'II.C','role'=>'PLANNING','from_year'=>2026],'authority_metadata'=>['instrument'=>'Permendagri 90/2019','url'=>'https://peraturan.bpk.go.id/Details/139075/permendagri-no-90-tahun-2019','declared_effective_date'=>'2020-01-01','basis'=>'OFFICIAL_METADATA_NOT_FULL_PROVISION_VERIFICATION'],'code_deactivation_status'=>'NOT_VERIFIED','legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $r=$data['selected_861_primary_visual_context']??null;
        if($r===null)return ['state'=>'NO_PRIMARY_VISUAL_CONTEXT','receipt'=>null,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if($r!==$expected||($data['selected_861_ministry_byte_provenance']['source_sha256']??null)!==$r['previous_hosted_source_sha256'])
            throw new RuntimeException('PI_861_PRIMARY_VISUAL_CONTEXT_HOLD');
        if($code===$r['planning_deactivation_example']['code'])return ['schema'=>'PI_861_PRIMARY_VISUAL_CONTEXT_REVIEW_V1',
            'state'=>'PRIMARY_PLANNING_DEACTIVATION_ROW_REVIEW_ONLY','receipt'=>$r,'target_year'=>$year,
            'planning_year_match'=>$year >= $r['planning_deactivation_example']['from_year'],
            'budget_reporting_relation'=>'NOT_ESTABLISHED_FOR_PLANNING_CODE','effective_version_selected'=>false,
            'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        if($code!==$r['hierarchy']['subactivity_code'])return ['state'=>'OUTSIDE_SELECTED_CODE_SCOPE','receipt'=>null,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        return ['schema'=>'PI_861_PRIMARY_VISUAL_CONTEXT_REVIEW_V1','state'=>'PRIMARY_PUBLIC_COPY_VISUAL_REVIEW_ONLY','receipt'=>$r,'target_year'=>$year,
            'year_mentions'=>['planning'=>$year >= $r['transition']['planning_from'],
                'budget'=>in_array($year,$r['transition']['budget_years'],true),
                'reporting'=>in_array($year,$r['transition']['reporting_years'],true)],
            'hierarchy_membership'=>'VISUAL_ANNEX_ROW_CANDIDATE','effective_version_selected'=>false,
            'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function reviewSelectedNomenclatureRule(string $code,int $year,string $role,string $jurisdictionLevel,?string $asOf):array
    {
        if(!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$code)||$year<2000||$year>2100
            ||!in_array($role,['PLANNING','BUDGET','REPORTING'],true)
            ||!in_array($jurisdictionLevel,['KABUPATEN_KOTA','PROVINSI','UNKNOWN'],true)
            ||($asOf!==null&&(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$asOf)||!checkdate((int)substr($asOf,5,2),(int)substr($asOf,8,2),(int)substr($asOf,0,4)))))
            throw new RuntimeException('PI_NORMATIVE_QUERY_INVALID');
        $data=$this->load();$root=$data['selected_nomenclature_normative_root']??null;
        if($root!==['schema'=>'PI_NOMENCLATURE_NORMATIVE_ROOT_V1','observed_on'=>'2026-12-16','instrument'=>'Permendagri 90/2019','metadata_url'=>'https://peraturan.bpk.go.id/Details/139075/permendagri-no-90-tahun-2019','text_url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','alternate_text_url'=>'https://stunting.go.id/wp-content/uploads/2021/02/Permendagri-No-90-Tahun-2019-Klasifikasi-Kodefikasi-dan-Nomenklatur.pdf','basis'=>'OFFICIAL_INDEXED_PDF_TEXT_AND_METADATA_NOT_BYTE_OR_VISUAL_VERIFIED','effective_date'=>'2020-01-01','provisions'=>[['article'=>'2(2)','page'=>3,'meaning'=>'Klasifikasi digunakan sepanjang tahap perencanaan dan pengelolaan keuangan daerah; daftar tahapan berlanjut pada halaman 4.'],['article'=>'3(4)','page'=>4,'meaning'=>'Klasifikasi organisasi mengikuti susunan perangkat daerah.'],['article'=>'3(7)','page'=>5,'meaning'=>'Rekening memiliki enam jenjang kode dari akun hingga subrincian objek.'],['article'=>'4(2)','page'=>5,'meaning'=>'Nomenklatur menjadi acuan baku penyusunan dokumen daerah.'],['article'=>'6(1)-(2)','page'=>6,'meaning'=>'Menteri memutakhirkan nomenklatur melalui verifikasi dan validasi berdasarkan usulan, perubahan kebijakan atau peraturan.'],['article'=>'7(1)','page'=>6,'meaning'=>'Tim pemutakhiran dibentuk dengan keputusan Menteri.'],['article'=>'8','page'=>6,'meaning'=>'Penyesuaian bertahap terhadap nomenklatur rencana jangka menengah yang ditetapkan sebelumnya; lanjutan pada halaman 7.'],['article'=>'10','page'=>7,'meaning'=>'Tanggal mulai berlaku 1 Januari 2020.']],'linked_instrument'=>'KMD-861-2026','linked_instrument_basis'=>'MENIMBANG_A_REFERS_TO_PASAL_6_AND_LAMPIRAN_A_4_VISUAL_P1','signature_authentication'=>'NOT_PERFORMED','legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'])throw new RuntimeException('PI_NORMATIVE_ROOT_PIN_HOLD');
        $p=$this->primary861VisualContext($data,$code,$year);$receipt=$p['receipt'];
        $base=['schema'=>'PI_SCOPED_NOMENCLATURE_RULE_REVIEW_V1','code'=>$code,'target_year'=>$year,'role'=>$role,
            'jurisdiction_level'=>$jurisdictionLevel,'as_of'=>$asOf,'date_basis'=>'REQUESTED_REVIEW_CUTOFF_NOT_DOCUMENT_DATE',
            'root'=>$root,'annex_page'=>null,'declared_effective_date'=>'2026-05-07',
            'legal_applicability'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED','effective_version_selected'=>false,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $state='OUTSIDE_SELECTED_CODE_SCOPE';$page=null;
        if($receipt!==null){
            $isDeactivated=$p['state']==='PRIMARY_PLANNING_DEACTIVATION_ROW_REVIEW_ONLY';
            $page=$isDeactivated?$receipt['planning_deactivation_example']['page']:$receipt['hierarchy']['subactivity_page'];
            if($jurisdictionLevel!=='KABUPATEN_KOTA')$state='JURISDICTION_SCOPE_HOLD';
            elseif($asOf===null)$state='REVIEW_CUTOFF_REQUIRED';
            elseif($asOf<$receipt['declared_effective_date'])$state='BEFORE_DECLARED_EFFECTIVE_DATE';
            elseif($asOf>$root['observed_on'])$state='AFTER_OBSERVATION_CUTOFF_HOLD';
            elseif(!$isDeactivated)$state='UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE';
            elseif($role!=='PLANNING')$state='ROLE_ANNEX_NOT_BOUND';
            elseif($year<$receipt['planning_deactivation_example']['from_year'])$state='BEFORE_PLANNING_TRANSITION_YEAR';
            else $state='POTENTIAL_CONFLICT_REVIEW';
        }
        $base['annex_page']=$page;$base['state']=$state;
        return $base;
    }

    public function reviewSelectedDocumentTemporalContext(array $targets,string $code,int $year):array
    {
        $e=$this->load()['selected_gki_document_temporal_observations']??null;
        if($e!==['schema'=>'PI_GKI_DOCUMENT_TEMPORAL_OBSERVATIONS_V1','observed_on'=>'2026-12-16','basis'=>'LIVE_OFFICIAL_PDF_VISUAL_NOT_BYTE_MATCHED_TO_LOCAL_ARCHIVE','documents'=>[['artifact'=>'RENSTRA','expected_archive_source_sha256'=>'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD','url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf','date_page'=>2,'date_role'=>'PREFACE_DATE','precision'=>'DAY','earliest'=>'2025-09-15','latest'=>'2025-09-15','literal'=>'Yogyakarta, 15 September 2025','references'=>[]],['artifact'=>'RENJA','expected_archive_source_sha256'=>'4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901','url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf','date_page'=>3,'date_role'=>'PREFACE_YEAR_WITH_UNFILLED_DAY_MONTH','precision'=>'YEAR','earliest'=>'2025-01-01','latest'=>'2025-12-31','literal'=>'Yogyakarta, … 2025','references'=>[['page'=>3,'instrument_literal'=>'900.1.15.5-3406 Tahun 2024','ordinal_literal'=>'Perubahan Kedua'],['page'=>7,'instrument_literal'=>'900.1.15.5-1317 Tahun 2024','ordinal_literal'=>'Perubahan Kedua']]]],'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'])throw new RuntimeException('PI_TEMPORAL_EVIDENCE_PIN_HOLD');
        $result=[];
        foreach($targets as $t){
            $sha=$t['source_sha256']??null;
            $matches=array_values(array_filter($e['documents'],static fn($d)=>$d['expected_archive_source_sha256']===$sha));
            if(count($matches)!==1||($t['code']??null)!==$code||($t['year']??null)!==$year){
                $result[]=['artifact'=>null,'state'=>'NO_SCOPED_DATE_OBSERVATION','observation'=>null,'adoption_date'=>null];continue;
            }
            $d=$matches[0];
            $lo=$this->reviewSelectedNomenclatureRule($code,$year,'PLANNING','KABUPATEN_KOTA',$d['earliest']);
            $hi=$this->reviewSelectedNomenclatureRule($code,$year,'PLANNING','KABUPATEN_KOTA',$d['latest']);
            $refs=array_unique(array_column($d['references'],'instrument_literal'));
            $result[]=['artifact'=>$d['artifact'],'state'=>'LIVE_COPY_TEMPORAL_CONTEXT_ONLY','observation'=>$d,
                'adoption_date'=>null,'archive_visual_identity'=>'NOT_VERIFIED',
                'range_state'=>$lo['state']===$hi['state']?$lo['state']:'DATE_PRECISION_SCOPE_HOLD',
                'reference_state'=>count($refs)>1?'DISTINCT_INSTRUMENT_REFERENCES_REVIEW_REQUIRED':'NO_REFERENCE_CONFLICT_OBSERVED_IN_SELECTED_PAGES',
                'legal_applicability'=>'NOT_ASSESSED'];
        }
        return ['schema'=>'PI_GKI_TEMPORAL_REVIEW_V1','observed_on'=>$e['observed_on'],'documents'=>$result,
            'review_case'=>$this->reviewSelectedNomenclatureRule($code,$year,'PLANNING','KABUPATEN_KOTA',$e['observed_on']),
            'review_date_basis'=>'FIXED_SOURCE_OBSERVATION_CUTOFF_NOT_ADOPTION_DATE',
            'legal_applicability'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function selectedDocumentBindingReview(array $sides,string $code,int $year):array
    {
        $base=['schema'=>'PI_GKI_DOCUMENT_BINDING_REVIEW_V1','numeric_admission'=>0,'production_admission'=>'DENIED',
            'legal_applicability'=>'NOT_ASSESSED','legal_adoption'=>'NOT_ESTABLISHED','semantic_identity'=>'NOT_ESTABLISHED',
            'document_cutoff'=>null,'effective_version_selected'=>false];
        if($code!=='2.11.11.2.01.0004'||$year!==2026||count($sides)!==2||!in_array('RENSTRA',$sides,true)||!in_array('RENJA',$sides,true))
            return $base+['state'=>'OUTSIDE_SELECTED_PLANNING_PAIR','evidence'=>null];
        $e=$this->load()['selected_gki_document_binding_visual']??null;
        if($e!==['schema'=>'PI_GKI_DOCUMENT_BINDING_VISUAL_V1','scope_code'=>'2.11.11.2.01.0004','year'=>2026,'jurisdiction'=>'ID-DIY-YOG','reviewed_on'=>'2026-12-17','receipt_name'=>'PI_M07_document_binding_1797509107265140700.json','receipt_sha256'=>'F4B820A2101FD9684C1BC02CB28F1829C31C2DD7725DBDCE8A3408732AC336D1','bundle_sha256'=>'5E0B48693B9F04242DDF3B070B4FCBBC41C933126DBD0485E5C031EC76C44C01','basis'=>'OWNER_HASH_PINNED_PDF_RENDER_REVIEW_13_JPEG_HASHES_MATCH','documents'=>[['artifact'=>'RENSTRA','source_sha256'=>'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD','archive'=>'963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8','url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf','date_role'=>'PREFACE_DATE','date_literal'=>'15 September 2025','date_precision'=>'DAY','date_visual'=>['page'=>2,'jpeg_sha256'=>'2B4DCCE784FC2740292E8D29FBAF27E001B6CCF283F4F85FF203F739E9437DD3'],'target_visual'=>['page'=>101,'jpeg_sha256'=>'3B6F149A11774FA2DE3339D9BB3C25A75863E6DFC4ECA11B0F5CEF75A08A798B'],'target_raw'=>'45','unit'=>'Kelompok','target_role'=>'2026_TARGET_HEADER_VISUALLY_CONFIRMED','adoption_date'=>null,'references'=>[]],['artifact'=>'RENJA','source_sha256'=>'4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901','archive'=>'83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6','url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf','date_role'=>'PREFACE_YEAR_WITH_UNFILLED_DAY_MONTH','date_literal'=>'2025 (hari dan bulan kosong)','date_precision'=>'YEAR','date_visual'=>['page'=>3,'jpeg_sha256'=>'A53C72EEBBC35EA948E8D833B3EC4C161CABEFF31BEB915B5DE824ECC94A30F1'],'target_visual'=>['page'=>58,'jpeg_sha256'=>'D818E93F3E32F194806EE7ECEA9B6F5B3856711B8CF65A4FF7C3C426CBD2EABE'],'target_raw'=>'27','unit'=>'Kelompok','target_role'=>'SELECTED_ROW_LITERAL_COLUMN_HEADER_NOT_IN_RENDER','adoption_date'=>null,'references'=>[['literal'=>'900.1.15.5-3406 Tahun 2024','visual'=>['page'=>3,'jpeg_sha256'=>'A53C72EEBBC35EA948E8D833B3EC4C161CABEFF31BEB915B5DE824ECC94A30F1']],['literal'=>'900.1.15.5-1317 Tahun 2024','visual'=>['page'=>7,'jpeg_sha256'=>'58FD0AAC0F0F1E4766F6525A0AE113AEB1056B154A44DA325164817B20C9876F']]]]],'annex_observations'=>[['instrument'=>'Perwali 47/2025','source_sha256'=>'10FF7F1CF7353B3CF6BDABB9AA3C1BCE62639720DA894877601C2C988010F224','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf','instrument_date_literal'=>'2025-09-15','date_basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL','visual'=>['page'=>1390,'jpeg_sha256'=>'963A04A3338AE823609FE63E6735FA9C59191F068545938B442A7ACE1B3F951B'],'relation'=>'EXACT_SELECTED_PAGE_TEXT_AND_VISUAL_MATCH','matches_document'=>'RENSTRA','target_raw'=>'45','target_role'=>'TARGET_2026','unit'=>'Kelompok','annual_before_raw'=>null,'annual_after_raw'=>null,'amount_observations'=>[['role'=>'PAGU_INDIKATIF_2026','raw'=>'1.404.846.250']]],['instrument'=>'Perwali 42/2025','source_sha256'=>'6594EF5EDC6B439DAC4A5D19735F9B34E911980C5AA33C6B2F5EC7BE85E5938F','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','instrument_date_literal'=>'2025-08-07','date_basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL','visual'=>['page'=>2027,'jpeg_sha256'=>'01B697C21D4DD4FDC2ECA2B87546E033EDB0D7177E23BEE517516944BF805492'],'relation'=>'EXACT_SELECTED_ROW_TEXT_AND_VISUAL_MATCH','matches_document'=>'RENJA','target_raw'=>'27','target_role'=>'SELECTED_ROW_LITERAL_COLUMN_HEADER_NOT_IN_RENDER','unit'=>'Kelompok','annual_before_raw'=>null,'annual_after_raw'=>null,'amount_observations'=>[['role'=>'ROW_AMOUNT_COLUMN_HEADER_NOT_IN_RENDER','raw'=>'1.143.846.250,00']]],['instrument'=>'Perwali 42/2025','source_sha256'=>'6594EF5EDC6B439DAC4A5D19735F9B34E911980C5AA33C6B2F5EC7BE85E5938F','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','instrument_date_literal'=>'2025-08-07','date_basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL','visual'=>['page'=>2058,'jpeg_sha256'=>'7E2C6688AE4437C3EF3BC401841B3467EA3393589CB3C49EFFE87FCC7D0C8CAE'],'relation'=>'DISTINCT_TABLE_OBSERVATION_SAME_CODE_DO_NOT_MERGE','matches_document'=>null,'target_raw'=>'45','target_role'=>'ROW_LITERAL_COLUMN_HEADER_NOT_IN_RENDER','unit'=>'Kelompok','annual_before_raw'=>null,'annual_after_raw'=>null,'amount_observations'=>[['role'=>'ROW_AMOUNT_COLUMN_HEADER_NOT_IN_RENDER','raw'=>'1.404.846.250,00'],['role'=>'OTHER_ROW_AMOUNT_COLUMN_HEADER_NOT_IN_RENDER','raw'=>'1.143.846.250,00']]],['instrument'=>'Kepwal 304/2026','source_sha256'=>'8E716BCDFEEAC0060FECB10346A6D3C907C8D77637AD5AB4C27ED2F69B96D3AD','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf','instrument_date_literal'=>'2026-08-27','date_basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL','visual'=>['page'=>929,'jpeg_sha256'=>'DF9089F946351D7F6B1486498A8736FF4793430FA26218D1F9D6ABF503CC51DF'],'narrative_visual'=>['page'=>916,'jpeg_sha256'=>'B8FCCF4C9B07C3CD1E3FBDE8B8E61DC330C04D642FE3DA4C14A5C681C54066D9'],'relation'=>'SPLIT_SUFFIX_VISUAL_ROW_ROLE_CONFIRMED_NO_ANNUAL_TARGET','matches_document'=>null,'target_raw'=>'45','target_role'=>'TARGET_AKHIR_PERIODE_RENSTRA_OPD','unit'=>'Kelompok','annual_before_raw'=>null,'annual_after_raw'=>null,'annual_cell_basis'=>'BOTH_2026_TARGET_CELLS_VISUALLY_BLANK_NOT_ZERO','amount_observations'=>[['role'=>'RKPD_2026','raw'=>'1.404.846.250'],['role'=>'APBD_2026','raw'=>'1,020,366,250'],['role'=>'RKPD_PERUBAHAN_2026','raw'=>'1,014,941,250']]]],'normative_root'=>['instrument'=>'Permendagri 90/2019','source_sha256'=>'B76974E6FFB8DB0A6B54F594C045F374B98A98790003DF531393CCD2F231FAAC','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','visuals'=>[['page'=>6,'jpeg_sha256'=>'C93F9BBE9E42426EE82AFA20E48DE019067EC662488FC8E1094ED46E6C8E0EC5'],['page'=>7,'jpeg_sha256'=>'56916ED8E70D79EBA3DD582D65D8A512870587C6AA30E121938142CD7045C4D9'],['page'=>8,'jpeg_sha256'=>'193C89A8B3D929FD6F915BE8370CC695F38E6130063C5483DBDC13AB61015CF1']],'visual_confirmed'=>['Pasal 6','Pasal 7','Pasal 8','Pasal 9','Pasal 10'],'effective_date_literal'=>'2020-01-01','enactment_date_literal'=>'2019-10-18','promulgation_date_literal'=>'2019-11-12','signature_authentication'=>'NOT_PERFORMED'],'legal_adoption'=>'NOT_ESTABLISHED','document_cutoff'=>null,'legal_applicability'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'])throw new RuntimeException('PI_DOCUMENT_BINDING_EVIDENCE_PIN_HOLD');
        return $base+['state'=>'SOURCE_BOUND_VISUAL_CONTEXT_REVIEW_REQUIRED','evidence'=>$e];
    }

    private function selectedHistoricalHarmonization(array $sides,string $code,int $year):?array
    {
        $binding=$this->selectedDocumentBindingReview($sides,$code,$year);
        if($binding['state']!=='SOURCE_BOUND_VISUAL_CONTEXT_REVIEW_REQUIRED')return null;
        $out=['schema'=>'PI_GKI_HISTORICAL_HARMONIZATION_V1','state'=>'SCOPED_REVIEW_REQUIRED','scope_code'=>'2.11.11.2.01.0004','year'=>2026,'jurisdiction'=>'ID-DIY-YOG','document_cutoff'=>null,'legal_adoption'=>'NOT_ESTABLISHED','effective_version_selected'=>false,'legal_applicability'=>'NOT_ASSESSED','legal_harmonization'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED','reviewer_status'=>'NO_ACTIVE_DECISION','timeline'=>[['as_of'=>'2025-08-07','date_basis'=>'TANGGAL_INSTRUMEN_PW42','source'=>['instrument'=>'Perwali 42/2025','locator'=>'Tanggal instrumen (kontrol teks header)','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','page'=>null,'basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL'],'rule_state'=>'BEFORE_DECLARED_EFFECTIVE_DATE'],['as_of'=>'2025-09-15','date_basis'=>'TANGGAL_INSTRUMEN_PW47_DAN_KATA_PENGANTAR_RENSTRA','source'=>['instrument'=>'Perwali 47/2025','locator'=>'Tanggal instrumen (kontrol teks header)','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf','page'=>null,'basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL'],'rule_state'=>'BEFORE_DECLARED_EFFECTIVE_DATE'],['as_of'=>'2026-05-06','date_basis'=>'SKENARIO_SEHARI_SEBELUM_TANGGAL_BERLAKU_861','source'=>['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],'rule_state'=>'BEFORE_DECLARED_EFFECTIVE_DATE'],['as_of'=>'2026-05-07','date_basis'=>'TANGGAL_BERLAKU_TERTULIS_861','source'=>['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],'rule_state'=>'UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE'],['as_of'=>'2026-08-27','date_basis'=>'TANGGAL_INSTRUMEN_KW304','source'=>['instrument'=>'Kepwal 304/2026','locator'=>'Tanggal instrumen (kontrol teks header)','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf','page'=>null,'basis'=>'OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL'],'rule_state'=>'UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE'],['as_of'=>'2026-12-16','date_basis'=>'CUTOFF_OBSERVASI_NORMA','source'=>['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],'rule_state'=>'UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE']],'actual_findings'=>[['id'=>'VERTICAL_APPLICABILITY','relation'=>'NORMATIVE_ROOT_TO_LOCAL_PLANNING','state'=>'ABSTAIN','reason'=>'Tanggal instrumen dan kata pengantar tidak menetapkan tanggal adopsi arsip; baris pemutakhiran bukan penonaktifan.','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Perwali 47/2025','locator'=>'Halaman 1390','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf','page'=>1390,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Perwali 42/2025','locator'=>'Halaman 2027','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','page'=>2027,'basis'=>'OWNER_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'RENSTRA','locator'=>'Halaman 2','url'=>'/api/document-evidence/963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8/original','page'=>2,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'RENJA','locator'=>'Halaman 3','url'=>'/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original','page'=>3,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepwal 304/2026','locator'=>'Halaman 929','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf','page'=>929,'basis'=>'OWNER_VISUAL_REVIEW']],'missing_dimensions'=>['ADOPTION_DATE','COMPLETE_AMENDMENT_CHAIN','ACTUAL_DOCUMENT_CUTOFF'],'uncertainty_score'=>3,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>false],['id'=>'HORIZONTAL_LITERAL_TARGET','relation'=>'RENSTRA_RENJA_RKPD_SCOPE','state'=>'ABSTAIN','reason'=>'Literal berbeda tidak membuktikan kewajiban yang sama; peran kolom RENJA dan perubahan RKPD belum sebanding.','evidence'=>[['instrument'=>'Permendagri 86/2017','locator'=>'Pasal 13 ayat (1) dan (2)','url'=>'https://peraturan.bpk.go.id/Download/372669/Permendagri%20Nomor%2086%20Tahun%202017.pdf','page'=>16,'basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED'],['instrument'=>'RENSTRA','locator'=>'Halaman 101','url'=>'/api/document-evidence/963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8/original','page'=>101,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'RENJA','locator'=>'Halaman 58','url'=>'/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original','page'=>58,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Perwali 42/2025','locator'=>'Halaman 2027','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','page'=>2027,'basis'=>'OWNER_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Perwali 42/2025','locator'=>'Halaman 2058','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','page'=>2058,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepwal 304/2026','locator'=>'Halaman 929','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf','page'=>929,'basis'=>'OWNER_VISUAL_REVIEW']],'missing_dimensions'=>['COMPARABLE_COLUMN_ROLE','SEMANTIC_IDENTITY','EFFECTIVE_VERSION'],'uncertainty_score'=>3,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>false],['id'=>'HORIZONTAL_REFERENCE','relation'=>'RENJA_INSTRUMENT_REFERENCES','state'=>'ABSTAIN','reason'=>'Dua referensi instrumen berbeda dengan ordinal sama perlu ditelaah; tidak otomatis bertentangan.','evidence'=>[['instrument'=>'RENJA','locator'=>'Halaman 3','url'=>'/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original','page'=>3,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'RENJA','locator'=>'Referensi instrumen pada halaman 7','url'=>'/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original','page'=>7,'basis'=>'OWNER_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Perwali 42/2025','locator'=>'Halaman 2027','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf','page'=>2027,'basis'=>'OWNER_VISUAL_REVIEW']],'missing_dimensions'=>['REFERENCED_INSTRUMENT_BINDING','AMENDMENT_CHAIN','ADOPTION_DATE'],'uncertainty_score'=>3,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>false]],'controlled_scenarios'=>[['code'=>'1.01.02.2.01.0002','target_year'=>2026,'role'=>'PLANNING','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>'2026-05-06','rule_state'=>'BEFORE_DECLARED_EFFECTIVE_DATE','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'NO_FINDING','reason'=>'Cutoff sebelum tanggal berlaku tertulis: tidak ada temuan dari aturan 861 yang diuji, bukan jaminan kepatuhan.','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'1.01.02.2.01.0002','target_year'=>2026,'role'=>'PLANNING','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>'2026-05-07','rule_state'=>'POTENTIAL_CONFLICT_REVIEW','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'POTENTIAL_CONFLICT_REVIEW','reason'=>'Skenario penggunaan kode perencanaan yang tercatat pada contoh penonaktifan, setelah tanggal berlaku tertulis dan mulai tahun transisi.','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'1.01.02.2.01.0002','target_year'=>2026,'role'=>'BUDGET','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>'2026-05-07','rule_state'=>'ROLE_ANNEX_NOT_BOUND','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'ABSTAIN','reason'=>'Prasyarat ruang lingkup aturan tidak terpenuhi: ROLE_ANNEX_NOT_BOUND','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'1.01.02.2.01.0002','target_year'=>2025,'role'=>'PLANNING','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>'2026-05-07','rule_state'=>'BEFORE_PLANNING_TRANSITION_YEAR','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'NO_FINDING','reason'=>'Tahun skenario mendahului tahun transisi tertulis: tidak ada temuan dari aturan yang diuji, bukan jaminan kepatuhan.','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'1.01.02.2.01.0002','target_year'=>2026,'role'=>'PLANNING','jurisdiction_level'=>'PROVINSI','as_of'=>'2026-05-07','rule_state'=>'JURISDICTION_SCOPE_HOLD','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'ABSTAIN','reason'=>'Prasyarat ruang lingkup aturan tidak terpenuhi: JURISDICTION_SCOPE_HOLD','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'1.01.02.2.01.0002','target_year'=>2026,'role'=>'PLANNING','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>null,'rule_state'=>'REVIEW_CUTOFF_REQUIRED','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'ABSTAIN','reason'=>'Prasyarat ruang lingkup aturan tidak terpenuhi: REVIEW_CUTOFF_REQUIRED','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'1.01.02.2.01.0002','target_year'=>2026,'role'=>'PLANNING','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>'2026-12-17','rule_state'=>'AFTER_OBSERVATION_CUTOFF_HOLD','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'ABSTAIN','reason'=>'Prasyarat ruang lingkup aturan tidak terpenuhi: AFTER_OBSERVATION_CUTOFF_HOLD','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Menimbang a','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Tanggal berlaku tertulis','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>5,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Ketentuan transisi','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>4,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW'],['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran penonaktifan perencanaan','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>2562,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]],['code'=>'2.11.11.2.01.0005','target_year'=>2026,'role'=>'PLANNING','jurisdiction_level'=>'KABUPATEN_KOTA','as_of'=>'2026-05-07','rule_state'=>'OUTSIDE_SELECTED_CODE_SCOPE','finding'=>['id'=>'RULE_SCENARIO','relation'=>'NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW','state'=>'ABSTAIN','reason'=>'Prasyarat ruang lingkup aturan tidak terpenuhi: OUTSIDE_SELECTED_CODE_SCOPE','evidence'=>[['instrument'=>'Permendagri 90/2019','locator'=>'Pasal 6(1)-(2)','url'=>'https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf','page'=>6,'basis'=>'OWNER_VISUAL_REVIEW']],'counter_evidence'=>[['instrument'=>'Kepmendagri 861/2026','locator'=>'Lampiran pemutakhiran','url'=>'https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf','page'=>1675,'basis'=>'SELECTED_PRIMARY_VISUAL_REVIEW']],'missing_dimensions'=>['ACTUAL_DOCUMENT_NOT_PROVIDED','COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED'],'uncertainty_score'=>2,'uncertainty_scale'=>'COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY','reviewer_status'=>'NO_ACTIVE_DECISION','controlled_scenario'=>true]]]];
        foreach($out['timeline'] as &$row){
            $r=$this->reviewSelectedNomenclatureRule($code,$year,'PLANNING','KABUPATEN_KOTA',$row['as_of']);
            if($r['state']!==$row['rule_state']||$r['effective_version_selected']!==false||$r['numeric_admission']!==0||$r['legal_applicability']!=='NOT_ASSESSED')
                throw new RuntimeException('PI_HARMONIZATION_TIMELINE_HOLD');
            $row['rule_state']=$r['state'];
        }
        unset($row);
        foreach($out['controlled_scenarios'] as &$scenario){
            $r=$this->reviewSelectedNomenclatureRule($scenario['code'],$scenario['target_year'],$scenario['role'],$scenario['jurisdiction_level'],$scenario['as_of']);
            if($r['state']!==$scenario['rule_state']||$r['effective_version_selected']!==false||$r['numeric_admission']!==0||$r['legal_applicability']!=='NOT_ASSESSED')
                throw new RuntimeException('PI_HARMONIZATION_CONTROL_HOLD');
            $scenario['rule_state']=$r['state'];
        }
        unset($scenario);
        return $out;
    }

    public function reviewScopedAuthorityCrosswalk(array $left,array $right):array
    {
        $base=['schema'=>'PI_GKI_SCOPED_AUTHORITY_REVIEW_V1','numeric_admission'=>0,
            'production_admission'=>'DENIED','legal_applicability'=>'NOT_ASSESSED',
            'semantic_identity'=>'NOT_ESTABLISHED','organization_identity'=>'DOCUMENT_CONTEXT_ONLY',
            'fiscal_organization_binding'=>'NOT_ESTABLISHED'];
        $expected=['schema'=>'PI_GKI_SCOPED_AUTHORITY_EVIDENCE_V1','observed_on'=>'2026-12-15','jurisdiction'=>'ID-DIY-YOG','scope_code'=>'2.11.11.2.01.0004','year'=>2026,'planning'=>['source_sha256'=>'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD','source_url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf','archive'=>'963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8','target_page'=>101,'hierarchy_page'=>105,'organization_page'=>13,'source_basis'=>'PRIOR_OWNER_HASH_AND_LIVE_PAGE_REVIEW_NOT_REHASHED','organization'=>'Dinas Lingkungan Hidup Kota Yogyakarta','indicator_unit'=>'Kelompok','indicator'=>'Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat','artifact'=>'RENSTRA'],'provisions'=>[['id'=>'UU23_212_4','instrument'=>'UU 23/2014','locator'=>'Pasal 212 ayat (4)','url'=>'https://jdih.kemenkeu.go.id/api/download/fulltext/2014/23TAHUN2014UU.htm','basis'=>'OFFICIAL_HTML_ORIGINAL_VERSION','meaning'=>'Pengaturan rincian organisasi dan tugas perangkat daerah melalui Perkada.','page'=>null],['id'=>'PP18_4','instrument'=>'PP 18/2016','locator'=>'Pasal 4','url'=>'https://peraturan.bpk.go.id/Download/27237/PP%20Nomor%2018%20Tahun%202016.pdf','basis'=>'OFFICIAL_PDF_PAGE_TEXT_OBSERVED_NOT_BYTE_PINNED','meaning'=>'Perkada menetapkan kedudukan, susunan, tugas, fungsi dan tata kerja perangkat daerah.','page'=>6],['id'=>'PW37_48_49_50','instrument'=>'Perwali Yogyakarta 37/2023','locator'=>'Pasal 48–50','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'DLH mempunyai bidang pengelolaan persampahan dan tugas serta fungsi lingkungan hidup.','page'=>18],['id'=>'PW37_102','instrument'=>'Perwali Yogyakarta 37/2023','locator'=>'Pasal 102 huruf j','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'Pencabutan Perwali 104/2021; penutup daftar pada halaman 37.','page'=>36],['id'=>'PW37_103','instrument'=>'Perwali Yogyakarta 37/2023','locator'=>'Pasal 103','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'Tanggal berlaku tertulis 1 Januari 2023; penetapan dan pengundangan 27 April 2023.','page'=>37],['id'=>'PW17_I','instrument'=>'Perwali Yogyakarta 17/2024','locator'=>'Pasal I','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2024pw3405017.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'Perubahan terbatas Lampiran I angka I dan VII serta Lampiran III angka V; tidak menyebut Pasal 48–50 atau Lampiran X.','page'=>2],['id'=>'PW17_II','instrument'=>'Perwali Yogyakarta 17/2024','locator'=>'Pasal II','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2024pw3405017.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'Mulai berlaku pada pengundangan 7 Februari 2024.','page'=>3],['id'=>'PM90_METADATA','instrument'=>'Permendagri 90/2019','locator'=>'Metadata JDIH BPK','url'=>'https://peraturan.bpk.go.id/Details/139075/permendagri-no-90-tahun-2019','basis'=>'OFFICIAL_METADATA_ONLY_PDF_ACCESS_HOLD','meaning'=>'Tercatat berlaku 1 Januari 2020; teks primer Pasal 6 belum diverifikasi.','page'=>null],['id'=>'UU23_272_273_277','instrument'=>'UU 23/2014','locator'=>'Pasal 272, 273, 277','url'=>'https://jdih.kemenkeu.go.id/api/download/fulltext/2014/23TAHUN2014UU.htm','basis'=>'OFFICIAL_HTML_ORIGINAL_VERSION','meaning'=>'Renstra dan Renja perangkat daerah serta pendelegasian tata cara perencanaan kepada Peraturan Menteri. Rantai perubahan UU belum diverifikasi seluruhnya.','page'=>null],['id'=>'PM86_13','instrument'=>'Permendagri 86/2017','locator'=>'Pasal 13 ayat (1) dan (2)','url'=>'https://peraturan.bpk.go.id/Download/372669/Permendagri%20Nomor%2086%20Tahun%202017.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'Renstra berpedoman pada RPJMD; Renja berpedoman pada Renstra dan RKPD.','page'=>16],['id'=>'PM86_15','instrument'=>'Permendagri 86/2017','locator'=>'Pasal 15 ayat (1)','url'=>'https://peraturan.bpk.go.id/Download/372669/Permendagri%20Nomor%2086%20Tahun%202017.pdf','basis'=>'OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED','meaning'=>'Perangkat daerah menyusun Renstra dan Renja.','page'=>17]],'fiscal'=>[['instrument'=>'PERWALI74_2025','source_sha256'=>'E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24','heading_page'=>384,'state'=>'PRIOR_OWNER_RECONCILIATION_SELECTED_SECTION','rows'=>[['code'=>'5.1.02.01.001.00025','page'=>384,'text_sha256'=>'D40B2FF96498F56C61FA09AB179C8B5CAB9511565AE8287BD6C931E067D07B60'],['code'=>'5.1.02.01.001.00026','page'=>384,'text_sha256'=>'F052EF8AB7FC294A030FD1407DF98FED18C4D3730F95FC5F909F65EE3E400C7F'],['code'=>'5.1.02.01.001.00052','page'=>384,'text_sha256'=>'70F02E2F16AC689429D6E6B723B545FF1BA025D4B0C4C2440B4E8E73D35936CB'],['code'=>'5.1.02.02.001.00086','page'=>384,'text_sha256'=>'24D11211795C93E532B10869DB1FFEF452397B8547A1774E14B51FB433E418D3'],['code'=>'5.1.02.02.009.00013','page'=>385,'text_sha256'=>'74765F96FB1AF90A1AE2A2DF718BF243807F23CADFF5543B4EDDC851AFFC4FA7'],['code'=>'5.1.02.05.002.00001','page'=>385,'text_sha256'=>'5056108FDCD269C7B0C9FF50607AE4A3527F082B116B040B8B50676CD87E478E']],'archive'=>'11872792020C4D46559756BA613B35AE01BC569AE8BCDD5F52CC2F858F06287F'],['instrument'=>'PERWALI12_2026','source_sha256'=>'4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA','heading_page'=>561,'state'=>'PRIOR_OWNER_RECONCILIATION_SELECTED_SECTION','rows'=>[['code'=>'5.1.02.01.001.00025','page'=>561,'text_sha256'=>'B7F9E08F965052495DCA3E10D484DA8A5DABB35101CA8A4E77FA4584E5CB566D'],['code'=>'5.1.02.01.001.00026','page'=>561,'text_sha256'=>'A3B9F22751FA3354CBC928EA6CCFF80158D22D8A6CA61C38BEF4D8926B99738A'],['code'=>'5.1.02.01.001.00052','page'=>561,'text_sha256'=>'6C8C9CE426DAE0C11C442DE630CA9CE660485DDA20FED4346124CD9110573372'],['code'=>'5.1.02.02.001.00086','page'=>561,'text_sha256'=>'125DB3B27F901002C9C29193C065BF4A357ADC4F86B8333CC9CF41337DF6BEF6'],['code'=>'5.1.02.02.009.00013','page'=>561,'text_sha256'=>'71B9BB5707BE7796F1681D5148A4FE15F337996516377633DEEA4A0A04A59E1A'],['code'=>'5.1.02.05.002.00001','page'=>561,'text_sha256'=>'B5A107C236A8A2BA359384A6238272FE7C0CF913FC61A31C2C1CE72BE586747C']],'archive'=>'BD0C8E334104AC062A39EC5BFF743FC12FCF08D935B212B34FBA356F4930CD20']],'fiscal_basis'=>'PRIOR_OWNER_RECEIPT_NOT_LIVE_REPLAY_NO_OPD_BINDING','legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED','comparators'=>[['artifact'=>'RENJA','sha256'=>'4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901','page'=>58,'archive'=>'83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6'],['artifact'=>'RKPD','sha256'=>'56397218C338B0C44915141D58E5733B653B466BC5F54C78C06372C1D5C68E90','page'=>572,'archive'=>'066BA2A79D949D2E3114A7E1FCAA41948D431F39FC40FE69602A929B9DC60874']]];
        $r=$this->load()['selected_scoped_authority_crosswalk']??null;
        if($r===null)return $base+['state'=>'NO_SCOPED_EVIDENCE','evidence'=>null];
        if($r!==$expected)throw new RuntimeException('PI_GKI_AUTHORITY_EVIDENCE_HOLD');
        $norm=static fn(string $s):string=>strtolower(trim(preg_replace('/\s+/u',' ',preg_replace('/\s*\([^()]+\)\s*$/u','',$s)??'')??''));
        $known=[$r['planning']['source_sha256']=>['artifact'=>'RENSTRA','page'=>$r['planning']['target_page']]];
        foreach($r['comparators'] as $x)$known[$x['sha256']]=$x;
        $sides=[];
        foreach([$left,$right] as $x){
            $p=$known[$x['source_sha256']??'']??null;
            if($p===null||($x['code']??null)!==$r['scope_code']||($x['year']??null)!==$r['year']
                ||($x['unit']??null)!==$r['planning']['indicator_unit']||($x['value_reference']['page']??null)!==$p['page']
                ||!is_string($x['indicator']??null)||$norm($x['indicator'])!==$norm($r['planning']['indicator']))
                return $base+['state'=>'OUTSIDE_EXACT_SOURCE_SCOPE','evidence'=>null];
            $sides[]=$p['artifact'];
        }
        if($sides[0]===$sides[1]||!in_array('RENSTRA',$sides,true))return $base+['state'=>'OUTSIDE_EXACT_SOURCE_SCOPE','evidence'=>null];
        // The normative graph states document-type requirements, not evidence of fulfillment.
        $edges=[
            ['from'=>'UU23_212_4','to'=>'PW37_48_49_50','type'=>'AUTHORITY_CONTEXT','state'=>'PROVISION_REVIEW_REQUIRED'],
            ['from'=>'PP18_4','to'=>'PW37_48_49_50','type'=>'AUTHORITY_CONTEXT','state'=>'PROVISION_REVIEW_REQUIRED'],
            ['from'=>'PW37_102','to'=>'PERWALI104_2021','type'=>'REVOKES','state'=>'DECLARED_IN_VISUAL_SOURCE'],
            ['from'=>'PW17_I','to'=>'PERWALI37_2023','type'=>'AMENDS_LIMITED_ANNEX','state'=>'DECLARED_IN_VISUAL_SOURCE'],
            ['from'=>'UU23_272_273_277','to'=>'PM86_13','type'=>'NORMATIVE_CONTEXT','state'=>'PROVISION_REVIEW_REQUIRED'],
            ['from'=>'RENSTRA','to'=>'RPJMD','type'=>'REQUIRED_REFERENCE','state'=>'DOCUMENT_TYPE_RULE_NOT_COMPLIANCE'],
            ['from'=>'RENJA','to'=>'RENSTRA','type'=>'REQUIRED_REFERENCE','state'=>'DOCUMENT_TYPE_RULE_NOT_COMPLIANCE'],
            ['from'=>'RENJA','to'=>'RKPD','type'=>'REQUIRED_REFERENCE','state'=>'DOCUMENT_TYPE_RULE_NOT_COMPLIANCE'],
            ['from'=>'RENSTRA','to'=>'DLH','type'=>'ORGANIZATION_CONTEXT','state'=>'DOCUMENT_CONTEXT_ONLY'],
            ['from'=>$r['scope_code'],'to'=>'FISCAL_SELECTED_ACCOUNTS','type'=>'SAME_CODE_SECTION_EVIDENCE','state'=>'HISTORICAL_RECEIPT_NO_OPD_BINDING']];
        $context=$this->load()['selected_fiscal_organization_context']??null;
        $expectedContext=['schema'=>'PI_GKI_OPD_CONTEXT_RECONCILED_V1','scope_code'=>'2.11.11.2.01.0004','year'=>2026,'jurisdiction'=>'ID-DIY-YOG','organization_code'=>'2.11.0.00.0.00.01.0000','basis'=>'OWNER_REPORTED_HASH_PINNED_TEXT_LAYER_CONTEXT_NOT_PDF_GEOMETRY','source_receipt'=>'PI_GKI_OPD_context_v2_1797353935631708800.json','source_paste_sha256'=>'1724eca4c888dc59496aff4f299e8099030ffd16c633b63b23a56a396775d964','versions'=>[['instrument'=>'PERWALI74_2025','archive'=>'11872792020C4D46559756BA613B35AE01BC569AE8BCDD5F52CC2F858F06287F','source_sha256'=>'E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24','headers'=>[['page'=>376,'line'=>49,'literal'=>'Organisasi            : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup','line_sha256'=>'EBA18692EA1928A3A5C89E69E87EF434DE4F7808B8BA5710926E6B4ED0DC23C4','kind'=>'EXPLICIT_ORGANIZATION_HEADER','role'=>'Organisasi','codes'=>['2.11.0.00.0.00.01.0000'],'dlh'=>true,'label'=>'2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup'],['page'=>376,'line'=>51,'literal'=>'Unit Organisasi       : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup','line_sha256'=>'6FD565C1333AE2C74520C1290D6040F40D753744E78054030B8A0FDF032C785A','kind'=>'EXPLICIT_ORGANIZATION_HEADER','role'=>'Unit Organisasi','codes'=>['2.11.0.00.0.00.01.0000'],'dlh'=>true,'label'=>'2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup']],'target_page'=>384,'target_line'=>61,'section_end'=>[385,11],'source_prefix'=>[1,386],'rows'=>[['code'=>'5.1.02.01.001.00025','page'=>384,'text_sha256'=>'D40B2FF96498F56C61FA09AB179C8B5CAB9511565AE8287BD6C931E067D07B60'],['code'=>'5.1.02.01.001.00026','page'=>384,'text_sha256'=>'F052EF8AB7FC294A030FD1407DF98FED18C4D3730F95FC5F909F65EE3E400C7F'],['code'=>'5.1.02.01.001.00052','page'=>384,'text_sha256'=>'70F02E2F16AC689429D6E6B723B545FF1BA025D4B0C4C2440B4E8E73D35936CB'],['code'=>'5.1.02.02.001.00086','page'=>384,'text_sha256'=>'24D11211795C93E532B10869DB1FFEF452397B8547A1774E14B51FB433E418D3'],['code'=>'5.1.02.02.009.00013','page'=>385,'text_sha256'=>'74765F96FB1AF90A1AE2A2DF718BF243807F23CADFF5543B4EDDC851AFFC4FA7'],['code'=>'5.1.02.05.002.00001','page'=>385,'text_sha256'=>'5056108FDCD269C7B0C9FF50607AE4A3527F082B116B040B8B50676CD87E478E']],'no_intervening_recognized_organization_marker'=>true,'prior_page_text_pin'=>'PASS'],['instrument'=>'PERWALI12_2026','archive'=>'BD0C8E334104AC062A39EC5BFF743FC12FCF08D935B212B34FBA356F4930CD20','source_sha256'=>'4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA','headers'=>[['page'=>539,'line'=>53,'literal'=>'Organisasi           : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup','line_sha256'=>'766B2B2868AD64301BEFFAC2792185E8B2DA5B956BA2AC30D6BDB6D351132717','kind'=>'EXPLICIT_ORGANIZATION_HEADER','role'=>'Organisasi','codes'=>['2.11.0.00.0.00.01.0000'],'dlh'=>true,'label'=>'2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup'],['page'=>539,'line'=>55,'literal'=>'Unit Organisasi      : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup','line_sha256'=>'653DCF9161F91C734B359E99684C92948CEDAA4968D17F50666692BD7A22E35B','kind'=>'EXPLICIT_ORGANIZATION_HEADER','role'=>'Unit Organisasi','codes'=>['2.11.0.00.0.00.01.0000'],'dlh'=>true,'label'=>'2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup']],'target_page'=>561,'target_line'=>17,'section_end'=>[561,83],'source_prefix'=>[1,563],'rows'=>[['code'=>'5.1.02.01.001.00025','page'=>561,'text_sha256'=>'B7F9E08F965052495DCA3E10D484DA8A5DABB35101CA8A4E77FA4584E5CB566D'],['code'=>'5.1.02.01.001.00026','page'=>561,'text_sha256'=>'A3B9F22751FA3354CBC928EA6CCFF80158D22D8A6CA61C38BEF4D8926B99738A'],['code'=>'5.1.02.01.001.00052','page'=>561,'text_sha256'=>'6C8C9CE426DAE0C11C442DE630CA9CE660485DDA20FED4346124CD9110573372'],['code'=>'5.1.02.02.001.00086','page'=>561,'text_sha256'=>'125DB3B27F901002C9C29193C065BF4A357ADC4F86B8333CC9CF41337DF6BEF6'],['code'=>'5.1.02.02.009.00013','page'=>561,'text_sha256'=>'71B9BB5707BE7796F1681D5148A4FE15F337996516377633DEEA4A0A04A59E1A'],['code'=>'5.1.02.05.002.00001','page'=>561,'text_sha256'=>'B5A107C236A8A2BA359384A6238272FE7C0CF913FC61A31C2C1CE72BE586747C']],'no_intervening_recognized_organization_marker'=>true,'prior_page_text_pin'=>'PASS']],'numeric_admission'=>0,'legal_applicability'=>'NOT_ASSESSED','semantic_identity'=>'NOT_ESTABLISHED','production_admission'=>'DENIED'];
        if($context!==$expectedContext)throw new RuntimeException('PI_GKI_OPD_CONTEXT_PIN_HOLD');
        $rules=[
            'actual_case'=>$this->reviewSelectedNomenclatureRule($r['scope_code'],$r['year'],'PLANNING','KABUPATEN_KOTA',null),
            'controls'=>[
                $this->reviewSelectedNomenclatureRule($r['scope_code'],2026,'PLANNING','KABUPATEN_KOTA','2026-05-07'),
                $this->reviewSelectedNomenclatureRule('1.01.02.2.01.0002',2026,'PLANNING','KABUPATEN_KOTA','2026-05-06'),
                $this->reviewSelectedNomenclatureRule('1.01.02.2.01.0002',2026,'PLANNING','KABUPATEN_KOTA','2026-05-07'),
                $this->reviewSelectedNomenclatureRule('1.01.02.2.01.0002',2026,'BUDGET','KABUPATEN_KOTA','2026-05-07')]];
        return $base+['state'=>'SCOPED_TYPED_CROSSWALK_REVIEW_REQUIRED','sides'=>$sides,'evidence'=>$r,'edges'=>$edges,
            'fiscal_organization_context'=>$context,'normative_rule_review'=>$rules,
            'temporal_review'=>$this->reviewSelectedDocumentTemporalContext([$left,$right],$r['scope_code'],$r['year']),
            'document_binding_review'=>$this->selectedDocumentBindingReview($sides,$r['scope_code'],$r['year']),
            'historical_harmonization'=>$this->selectedHistoricalHarmonization($sides,$r['scope_code'],$r['year'])];
    }

    private function transitionContextReview(array $data,int $year):array
    {
        $c=$data['selected_regulatory_transition_context']??null;
        $items=$c['observations']??[];
        foreach($items as &$item){
            // Range/explicit-year correspondence is only a review hint. In
            // particular a reporting calendar year is not a budget year.
            $item['requested_year_mention_match']=match($item['role']){
                'PLANNING_DEACTIVATION'=>$year >= $item['year_from'],
                'BUDGET_DEACTIVATION','REPORTING_DEACTIVATION'=>in_array($year,$item['years'],true),
                default=>null
            };
            $item['year_relation_state']='ROLE_SPECIFIC_LITERAL_CONTEXT_ONLY';
        }
        unset($item);
        return ['schema'=>'PI_REGULATORY_TRANSITION_CONTEXT_REVIEW_V1','target_year'=>$year,
            'instrument_id'=>$c['instrument_id']??null,'observed_on'=>$c['observed_on']??null,
            'source_url'=>$c['source_url']??null,'official_referral'=>$c['official_referral']??null,
            'source_sha256'=>null,'items'=>$items,
            'state'=>$items?'PUBLIC_COPY_VISUAL_REVIEW_NOT_BYTE_PINNED':'NO_TRANSITION_CONTEXT_OBSERVED',
            'primary_text_verified'=>false,'annex_code_membership'=>'NOT_VERIFIED',
            'effective_version_selected'=>false,'legal_applicability'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function implementationContextReview(array $data,int $year):array
    {
        $c=$data['official_implementation_context']??null;
        $items=$c['items']??[];
        foreach($items as &$item)$item['requested_year_match']=$item['reported_year']===null?null:$item['reported_year']===$year;
        unset($item);
        return ['schema'=>'PI_OFFICIAL_IMPLEMENTATION_CONTEXT_REVIEW_V1','target_year'=>$year,
            'observed_on'=>$c['observed_on']??null,'items'=>$items,
            'state'=>$items?'SECONDARY_OFFICIAL_CONTEXT_REVIEW_REQUIRED':'NO_OFFICIAL_CONTEXT_OBSERVED',
            'primary_text_verified'=>false,'effective_version_selected'=>false,
            'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function versionLineageReview(array $versions,int $year):array
    {
        $items=[];
        foreach($versions as $v){
            $p=$v['source_pdf_pin'];$a=$v['source_acquisition']??null;$o=$v['ocr_clause_observation']??null;
            $items[]=['instrument_id'=>$v['id'],'number'=>$v['number'],'document_year'=>$v['document_year'],
                'kind'=>$v['kind'],'amends'=>$v['amends'],'amendment_ordinal'=>$v['amendment_ordinal'],
                'document_year_relation'=>$v['document_year']<$year?'EARLIER_DOCUMENT_YEAR':($v['document_year']===$year?'SAME_DOCUMENT_YEAR':'LATER_DOCUMENT_YEAR'),
                'evidence_state'=>$p!==null?'SELECTED_PAGE_PIN':($o!==null?'OCR_CLAUSE_CANDIDATE':($a['state']??'METADATA_ONLY')),
                'source_sha256'=>$p['sha256']??$o['source_sha256']??$a['source_sha256']??null,
                'effective_date'=>null,'applicable_planning_periods'=>null,'legal_version_selection'=>'NOT_PERFORMED'];
        }
        return ['schema'=>'PI_VERSION_LINEAGE_REVIEW_V1','target_year'=>$year,
            'state'=>$items?'INVENTORY_LINEAGE_REVIEW_REQUIRED':'NO_VERSION_INVENTORY',
            'items'=>$items,'effective_version_selected'=>false,'legal_applicability'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Candidate temporal roles are hints, never legal applicability. */
    private function temporalClauseHints(array $versions,int $year):array
    {
        $items=[];
        foreach($versions as $v){
            $a=$v['ocr_clause_observation']??null;
            if($a===null)continue;
            foreach($a['clause_candidates'] as $c){
                $literal=mb_strtolower($c['literal']);
                preg_match_all('/\b(?:19|20)\d{2}\b/u',$literal,$matches);
                $years=array_values(array_unique(array_map('intval',$matches[0])));
                $roles=[];
                if(preg_match('/berlaku pada tanggal|mulai berlaku/u',$literal))$roles[]='EFFECTIVE_DATE_CLAUSE_HINT';
                if(preg_match('/penganggaran daerah|penyusunan dokumen/u',$literal))$roles[]='BUDGET_PREPARATION_HINT';
                if(preg_match('/laporan keuangan|keterbandingan|penyajian laporan|disandingkan/u',$literal))$roles[]='REPORTING_COMPARABILITY_HINT';
                if(!$roles)$roles[]='CONTEXT_REVIEW_REQUIRED';
                // Bind only explicit adjacent year expressions, never every
                // year in a multi-role OCR window to every role in that window.
                $roleYears=[];
                foreach([
                    'BUDGET_PREPARATION_YEAR'=> '/(?:penganggaran daerah|penyusunan dokumen penganggaran daerah)\s+tahun anggaran\s+((?:19|20)\d{2})\b/u',
                    'REPORTING_BUDGET_YEAR'=> '/laporan keuangan(?: pemerintah daerah)?\s+tahun anggaran\s+((?:19|20)\d{2})\b/u',
                    'REPORT_PRESENTATION_YEAR'=> '/disajikan pada tahun anggaran\s+((?:19|20)\d{2})\b/u',
                    'UNSCOPED_COMMENCEMENT_YEAR'=> '/diberlakukan mulai dari tahun\s+((?:19|20)\d{2})\b/u',
                ] as $role=>$pattern){
                    preg_match_all($pattern,$literal,$found);
                    foreach(array_unique($found[1]) as $y)$roleYears[]=['role'=>$role,'year'=>(int)$y,
                        'requested_year_match'=>(int)$y===$year,'state'=>'ADJACENT_OCR_LITERAL_HINT_ONLY'];
                }

                $items[]=['instrument_id'=>$v['id'],'source_sha256'=>$a['source_sha256'],'observed_on'=>$a['observed_on'],
                    'page'=>$c['page'],'line_start'=>$c['line_start'],'line_end'=>$c['line_end'],
                    'text_sha256'=>$c['text_sha256'],'raster_sha256'=>$c['raster_sha256'],'literal'=>$c['literal'],
                    'year_mentions'=>$years,'requested_year_mentioned'=>in_array($year,$years,true),
                    'role_hints'=>$roles,'role_year_hints'=>$roleYears,'state'=>'OCR_LITERAL_REVIEW_REQUIRED'];
            }
        }
        return ['state'=>$items?'TEMPORAL_ROLE_HINTS_REVIEW_REQUIRED':'NO_OCR_CLAUSE_OBSERVATION',
            'items'=>$items,'effective_date'=>null,'applicable_planning_periods'=>null,
            'effective_version_selected'=>false,'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function validDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Future batches are validated and reported, never persisted or promoted.
     * @param list<array<string, mixed>> $batch
     * @return array<string, mixed>
     */
    public function stageBatch(array $batch): array
    {
        $data = $this->load();
        $known = [];
        foreach ($data['nomenclature'] as $item) {
            $known[$item['version'].'|'.$item['year'].'|'.$item['code']] = true;
        }
        $results = [];
        foreach ($batch as $candidate) {
            if (! is_array($candidate)
                || ! is_string($candidate['code'] ?? null)
                || ! preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/', $candidate['code'])
                || ! is_string($candidate['label'] ?? null) || trim($candidate['label']) === ''
                || ! is_string($candidate['version'] ?? null) || trim($candidate['version']) === ''
                || ! is_int($candidate['year'] ?? null) || $candidate['year'] < 2000 || $candidate['year'] > 2100
                || ! is_string($candidate['locator'] ?? null) || trim($candidate['locator']) === ''
                || ! $this->safeSource($candidate['source_url'] ?? null)) {
                throw new RuntimeException('NOMENCLATURE_BATCH_INVALID');
            }
            $key = $candidate['version'].'|'.$candidate['year'].'|'.$candidate['code'];
            $results[] = [
                'code' => $candidate['code'],
                'status' => isset($known[$key]) ? 'COLLISION_REVIEW_REQUIRED' : 'STAGED_UNVERIFIED',
                'source_url' => $candidate['source_url'],
                'locator' => $candidate['locator'],
            ];
            $known[$key] = true;
        }

        return [
            'schema' => 'PI_NOMENCLATURE_STAGING_V1', 'entries' => $results,
            'persisted' => false, 'promoted' => false,
            'national_master_verified' => false, 'production_admission' => 'DENIED',
        ];
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        if (! is_file($this->path) || ! is_readable($this->path)
            || filesize($this->path) > 512 * 1024) {
            throw new RuntimeException('AFFAIRS_SOURCE_UNAVAILABLE');
        }
        try {
            $data = json_decode((string) file_get_contents($this->path), true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('AFFAIRS_INVALID_JSON', 0, $e);
        }
        if (! is_array($data)
            || ($data['schema'] ?? null) !== 'PI_AFFAIR_FIRST_NOMENCLATURE_SEED_V1'
            || ! is_array($data['affairs'] ?? null) || count($data['affairs']) !== 32
            || ! is_array($data['nomenclature'] ?? null)
            || ! is_array($data['sectoral_triggers'] ?? null)
            || ! is_array($data['gates'] ?? null)) {
            throw new RuntimeException('AFFAIRS_SCHEMA_INVALID');
        }
        $this->assertOfficialVersionInventory($data);
        $this->assertOfficialImplementationContext($data);
        $this->assertRegulatoryTransitionContext($data);
        $this->assertSelected861AnnexRow($data);
        $this->assert861MinistryByteProvenance($data);
        $this->assertOfficialHierarchyEvidence($data);
        $this->assertIndicatorDefinitionFormulaEvidence($data);
        $groups = array_count_values(array_column($data['affairs'], 'group'));
        if (($groups['BASIC'] ?? 0) !== 6 || ($groups['NON_BASIC'] ?? 0) !== 18
            || ($groups['OPTIONAL'] ?? 0) !== 8) {
            throw new RuntimeException('AFFAIRS_CATEGORY_COUNTS_INVALID');
        }
        $ids = [];
        foreach ($data['affairs'] as $item) {
            if (! is_string($item['id'] ?? null) || isset($ids[$item['id']])
                || ! is_string($item['provision'] ?? null)
                || ! $this->safeSource($item['source_url'] ?? null)) {
                throw new RuntimeException('AFFAIRS_ENTRY_INVALID');
            }
            $ids[$item['id']] = true;
        }
        $seen = [];
        foreach ($data['nomenclature'] as $item) {
            $key = ($item['version'] ?? '').'|'.($item['year'] ?? '').'|'.($item['code'] ?? '');
            if (! isset($ids[$item['affair_id'] ?? '']) || isset($seen[$key])
                || ! is_int($item['year'] ?? null)
                || ! is_string($item['code'] ?? null)
                || ! preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/D', $item['code'])
                || ! is_string($item['label'] ?? null) || trim($item['label']) === ''
                || ! is_string($item['version'] ?? null) || trim($item['version']) === ''
                || ! is_string($item['level'] ?? null) || trim($item['level']) === ''
                || ! is_string($item['locator'] ?? null) || trim($item['locator']) === ''
                || $item['year'] < 2000 || $item['year'] > 2100
                || ! $this->safeSource($item['source_url'] ?? null)) {
                throw new RuntimeException('NOMENCLATURE_ENTRY_INVALID');
            }
            $seen[$key] = true;
        }
        $observations = $data['planning_observations'] ?? [];
        if (!is_array($observations) || !array_is_list($observations)) {
            throw new RuntimeException('PLANNING_OBSERVATION_SCHEMA_INVALID');
        }
        $observationIds = [];
        foreach ($observations as $row) {
            if (!is_array($row)) throw new RuntimeException('PLANNING_OBSERVATION_INVALID');
            foreach (['id','organization_label','document_label','document_version','locator','hierarchy_locator','code','parent_code','label','indicator_label_summary','unit','scope_note'] as $field) {
                if (!is_string($row[$field] ?? null) || trim($row[$field]) === '') {
                    throw new RuntimeException('PLANNING_OBSERVATION_FIELD_INVALID');
                }
            }
            if (isset($observationIds[$row['id']])
                || ($row['jurisdiction_id'] ?? null) !== 'ID-DIY-YOG'
                || !in_array($row['artifact_type'] ?? null,['RENSTRA','RENJA'],true)
                || !in_array($row['table_stage'] ?? null,['INDICATIVE_TARGET_TABLE_OBSERVED','RANCANGAN_AWAL_LABEL_OBSERVED'],true)
                || !is_string($row['indicator_text'] ?? null) || trim($row['indicator_text']) === ''
                || ($row['artifact_type'] === 'RENJA' && $row['table_stage'] !== 'RANCANGAN_AWAL_LABEL_OBSERVED')
                || ($row['artifact_type'] === 'RENSTRA' && $row['table_stage'] !== 'INDICATIVE_TARGET_TABLE_OBSERVED')
                || ($row['artifact_stage'] ?? null) !== 'UNVERIFIED_PUBLIC_COPY'
                || ($row['indicator_role'] ?? null) !== 'PLANNED_OUTPUT'
                || ($row['level'] ?? null) !== 'SUB_KEGIATAN'
                || ($row['evidence_state'] ?? null) !== 'OFFICIAL_PUBLIC_PDF_VISUAL_OBSERVATION_UNPINNED'
                || ($row['rights'] ?? null) !== 'NOT_ASSESSED'
                || !array_key_exists('source_sha256',$row) || $row['source_sha256'] !== null
                || !preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/D',$row['code'])
                || !str_starts_with($row['code'],$row['parent_code'].'.')
                || !is_string($row['observed_on'] ?? null) || !$this->validDate($row['observed_on'])
                || !$this->safeSource($row['source_url'] ?? null)
                || !is_array($row['periods'] ?? null) || !array_is_list($row['periods']) || ($row['artifact_type'] === 'RENSTRA' ? count($row['periods']) < 2 : count($row['periods']) !== 1)) {
                throw new RuntimeException('PLANNING_OBSERVATION_SCOPE_INVALID');
            }
            $observationIds[$row['id']] = true;
            $years = [];
            foreach ($row['periods'] as $period) {
                if (!is_array($period) || !is_int($period['year'] ?? null) || $period['year'] < 2000 || $period['year'] > 2100
                    || isset($years[$period['year']]) || !is_string($period['target_literal'] ?? null)
                    || !preg_match('/\A\d+(?:[.,]\d+)?\z/D',$period['target_literal'])) {
                    throw new RuntimeException('PLANNING_OBSERVATION_PERIOD_INVALID');
                }
                $years[$period['year']] = true;
            }
            $this->assertSelectedLiteralEvidence($row);
            $this->assertSelectedRegionEvidence($row);
            $this->assertLegalAnnexLiteralEvidence($row);
            $this->assertStatedArtifactRelationEvidence($row);
        }
        foreach ($data['sectoral_triggers'] as $trigger) {
            if (! isset($ids[$trigger['affair_id'] ?? ''])) {
                throw new RuntimeException('SECTORAL_TRIGGER_INVALID');
            }
            foreach ($trigger['source_candidates'] as $candidate) {
                if (! $this->safeSource($candidate['url'] ?? null)) {
                    throw new RuntimeException('SECTORAL_SOURCE_INVALID');
                }
            }
        }
        if (($data['gates']['legal_harmonization'] ?? null) !== 'NOT_ASSESSED'
            || ($data['gates']['production_admission'] ?? null) !== 'DENIED') {
            throw new RuntimeException('AFFAIRS_GATES_INVALID');
        }
        return $data;
    }

    private function safeSource(mixed $url): bool
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && in_array(strtolower((string) ($parts['host'] ?? '')), [
                'jdih.kemenkeu.go.id', 'jdih.jogjakota.go.id',
                'peraturan.bpk.go.id', 'peraturan.go.id', 'www.peraturan.go.id',
                'bkad.kepriprov.go.id', 'lingkunganhidup.jogjakota.go.id',
            ], true);
    }
}
