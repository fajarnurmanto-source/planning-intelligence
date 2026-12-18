<?php
namespace App\Services\Pi\Regulatory;

/** Read-only candidate discovery and scoped clause screening; no legal admission. */
final class AnnualGuidanceReview
{
    public function discover(int $year, string $family, callable $search, ?callable $fetch = null, ?callable $pdfFetch = null): array
    {
        if ($year < 2000 || $year > 2100 || !in_array($family,['RKPD','APBD'],true)) throw new \InvalidArgumentException('PI_GUIDANCE_INPUT_HOLD');
        $query='Pedoman Penyusunan '.($family==='RKPD'?'Rencana Kerja Pemerintah Daerah':'Anggaran Pendapatan dan Belanja Daerah').' '.$year;
        $result=['schema'=>'PI_M07_GUIDANCE_DISCOVERY_V1','target_year'=>$year,'family'=>$family,'query'=>$query,'items'=>[],'state'=>'DISCOVERY_HOLD','census_complete'=>false,'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        try {
            $known=['RKPD'=>[2026=>'Permendagri 10 Tahun 2025',2027=>'Permendagri 14 Tahun 2026'],'APBD'=>[2026=>'Permendagri 14 Tahun 2025',2027=>'Permendagri 17 Tahun 2026']];
            $query=$known[$family][$year]??$query;
            $result['query']=$query;
            $found=$search($query,'jdih_bpk');
            if (($found['result_status']??null)!=='DISCOVERY_ONLY'||!is_array($found['items']??null)) throw new \RuntimeException('DISCOVERY_HOLD');
            foreach (array_slice($found['items'],0,15) as $item) {
                $url=$item['official_metadata_url']??'';
                if (!is_string($url)||!preg_match('~^https://peraturan\\.bpk\\.go\\.id/Details/[0-9]+/[a-zA-Z0-9_-]+$~D',$url)||!is_string($item['title']??null)) continue;
                $slug=strtolower(basename($url));
                if (!preg_match('/^permendagri-no-([0-9]+)-tahun-([0-9]{4})(?:-[a-z0-9_-]+)?$/D',$slug,$identity)) continue;
                $identitySlug='permendagri-no-'.$identity[1].'-tahun-'.$identity[2];
                $title=$item['title'];
                $familyPattern=$family==='RKPD'?'(?:RKPD|Rencana Kerja Pemerintah Daerah)':'(?:APBD|Anggaran Pendapatan dan Belanja Daerah)';
                $exact=isset($known[$family][$year]) && strtolower($identitySlug)===strtolower(str_replace(' Tahun ','-tahun-',str_replace('Permendagri ','permendagri-no-',$known[$family][$year])));
                if ($exact && preg_match('/(?:RKPD|APBD|Rencana Kerja Pemerintah Daerah|Anggaran Pendapatan dan Belanja Daerah)\s+Tahun(?:\s+Anggaran)?\s+(20\d{2})/iu',$title,$target) && (int)$target[1]!==$year) continue;
                if (!$exact && (!preg_match('/'.$familyPattern.'/iu',$title)||!preg_match('/\b'.$year.'\b/u',$title)||!preg_match('/pedoman/iu',$title))) continue;
                if (preg_match('/\b(?:kabupaten|kota|provinsi)\s+(?!dan\b|atau\b)[\pL]+/iu',$title)) continue;
                $result['items'][$url]=['title'=>$item['title'],'official_metadata_url'=>$url,'state'=>'UNVERIFIED_CANDIDATE','identity_match'=>$exact?'EXACT_CATALOGUE_IDENTITY':'SUBJECT_CANDIDATE'];
            }
            $result['items']=array_values($result['items']);
            $result['state']=$result['items']?'CANDIDATES_REVIEW_REQUIRED':'NO_CANDIDATES_OBSERVED_NOT_EXHAUSTIVE';
        } catch (\Throwable $e) { /* preserve primary hold */ }
        if (!$result['items'] && preg_match('/^Permendagri (\d+) Tahun (\d+)$/D',$result['query'],$m)) {
            try {
                $fetch ??= static function(string $url): array {
                    $r=\Illuminate\Support\Facades\Http::withOptions(['allow_redirects'=>false])->connectTimeout(3)->timeout(8)->get($url);
                    return ['status'=>$r->status(),'body'=>$r->body()];
                };
                $result['alternative']=(new RegulatoryAlternativeSourceDiscovery())->discover('PERMENDAGRI-'.$m[1].'-'.$m[2],$fetch);
                foreach ($result['alternative']['sources']??[] as $candidate) {
                    if (!in_array($candidate['component_role']??'', ['BODY_CANDIDATE','UNSPECIFIED_CANDIDATE'],true)) continue;
                    $result['pdf_probe']=(new RegulatoryCandidateProbe())->probe($candidate['url'],$pdfFetch??[RegulatoryCandidateProbe::class,'fetch']);
                    $result['pdf_probe']['url']=$candidate['url']; break;
                }
            } catch (\Throwable) { $result['alternative']=['state'=>'ALTERNATIVE_HOLD']; }
        }
        return $result;
    }

    public function screen(array $review,string $jurisdiction): array
    {
        if (!in_array($jurisdiction,['KABUPATEN_KOTA','PROVINSI_DIY','PROVINSI_LAIN'],true)) throw new \InvalidArgumentException('PI_JURISDICTION_HOLD');
        $out=['schema'=>'PI_M07_CLAUSE_SCREEN_V1','jurisdiction'=>$jurisdiction,'state'=>'EVIDENCE_HOLD','clauses'=>[],'legal_applicability'=>'NOT_ASSESSED','effective_version_selected'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $out['guidance_diagnostic']=['review_state'=>$review['state']??null,'freshness_state'=>$review['freshness_state']??null,'observation'=>$review['freshness_observation']??null];
        $source=$review['source']??null;
        if (($review['state']??null)!=='SOURCE_CANDIDATE_REVIEW_REQUIRED'||!is_array($source)||($source['family']??null)!==($review['family']??null)||($source['target_year']??null)!==($review['target_year']??null)) return $out;
        $out['stored_source']=['instrument'=>$source['instrument']??null,'target_year'=>$source['target_year'],'family'=>$source['family'],'source_url'=>$source['source_url']??null,'sha256'=>$source['sha256']??null,'declared_effective_date'=>$source['declared_effective_date']??null,'as_of'=>$review['as_of']??null,'state'=>'PINNED_EVIDENCE_NOT_CURRENT_VERSION'];
        try {
            if (!preg_match('~^Permendagri (\d+)/(\d{4})$~iD',(string)($source['instrument']??''),$m)) throw new \RuntimeException('IDENTITY_HOLD');
            $out['timeline']=(new NormativeVersionTimeline())->resolve([['id'=>'PERMENDAGRI-'.$m[1].'-'.$m[2],'effective_date'=>$source['declared_effective_date']??null,'amendment_census'=>'NOT_EXHAUSTIVELY_VERIFIED']],[],(string)($review['as_of']??''));
        } catch (\Throwable) { $out['timeline']=['status'=>'TIMELINE_HOLD']; }
        foreach ($source['clauses']??[] as $clause) {
            $scope=($clause['topic']??null)==='PROVINCE_DIY_EXCEPTION' ? ($jurisdiction==='PROVINSI_DIY'?'SCOPE_CANDIDATE':'OUTSIDE_EXPLICIT_PROVINCE_SCOPE'):'GENERAL_SCOPE_REVIEW_REQUIRED';
            $out['clauses'][]=['topic'=>$clause['topic'],'locator'=>$clause['locator'],'meaning'=>$clause['meaning'],'witness'=>$clause['witness'],'source_url'=>$source['source_url'],'source_sha256'=>$source['sha256'],'scope_screen'=>$scope];
        }
        $out['state']=$out['clauses']?'CLAUSE_REVIEW_REQUIRED':'EVIDENCE_HOLD';
        return $out;
    }
}
