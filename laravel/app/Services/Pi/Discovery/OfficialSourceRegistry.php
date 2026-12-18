<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Explicit seeds only; no implicit permission to crawl arbitrary hosts. */
final class OfficialSourceRegistry
{
    /** Server-owned exact public edition identity; no filename or user-asserted public flag. */
    public function publicInternalUseDocument(string $sha):?array
    {
        $documents=[
            '836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD'=>['source_id'=>'DLH-RENSTRA',
                'url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf','physical_pages'=>124],
            '4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901'=>['source_id'=>'DLH-RENJA',
                'url'=>'https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf','physical_pages'=>82],
        ];
        return isset($documents[$sha])?$documents[$sha]+['source_sha256'=>$sha,
            'publisher'=>'Dinas Lingkungan Hidup Kota Yogyakarta','publication_index'=>'https://lingkunganhidup.jogjakota.go.id/download/',
            'observed_on'=>'2026-12-06','classification'=>'PUBLIC_OFFICIAL_INTERNAL_USE',
            'manual_rights_review_required_for_internal_use'=>false,'document_stage'=>'UNVERIFIED_PUBLIC_COPY']:null;
    }

    public function seeds():array
    {
        return [
            ['id'=>'yogyakarta-ipkd','jurisdiction'=>'Kota Yogyakarta','kind'=>'IPKD','url'=>'https://jogjakota.go.id/ipkd',
             'alternate_indexes'=>['https://bpkad.jogjakota.go.id/page/index/indeks-pengelolaan-keuangan-daerah-ipkd'],
             'allowed_hosts'=>['jogjakota.go.id','ppid-files.jogjakota.go.id','bpkad.jogjakota.go.id','tapem.jogjakota.go.id','jdih.jogjakota.go.id','sirup.lkpp.go.id','cloud.jogjakota.go.id'],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'yogyakarta-ppid','jurisdiction'=>'Kota Yogyakarta','kind'=>'PPID','url'=>'https://ppid.jogjakota.go.id/fo/information_list?page=Berkala',
             'alternate_indexes'=>['https://ppid.jogjakota.go.id/fo/information_list?page=Tersedia-Setiap-Saat','https://bpkad.jogjakota.go.id/page/index/ppid-pelaksana','https://bpkad.jogjakota.go.id/download/index/0/0/10','https://bpkad.jogjakota.go.id/download/index/0/0/180'],
             'allowed_hosts'=>['ppid.jogjakota.go.id','ppid-files.jogjakota.go.id','bpkad.jogjakota.go.id','umum.jogjakota.go.id'],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'yogyakarta-bappeda-dip','jurisdiction'=>'Kota Yogyakarta','kind'=>'DIP','url'=>'https://bappeda.jogjakota.go.id/page/index/daftar-informasi-publik',
             'alternate_indexes'=>[],
             'allowed_hosts'=>['bappeda.jogjakota.go.id','ppid-files.jogjakota.go.id'],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'bantul-ipkd','jurisdiction'=>'Kabupaten Bantul','kind'=>'IPKD_DETAIL','url'=>'https://bantulkab.go.id/ipkd.html',
             'alternate_indexes'=>[],
             'allowed_hosts'=>['bantulkab.go.id'],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'bantul-archives-rkpd','jurisdiction'=>'Kabupaten Bantul','kind'=>'PPID','url'=>'https://dispusip.bantulkab.go.id/publication/perencanaan/rkpd/rencana-kerja-pemerintahan-daerah',
             'alternate_indexes'=>[],'allowed_hosts'=>['dispusip.bantulkab.go.id'],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'gunungkidul-ipkd','jurisdiction'=>'Kabupaten Gunungkidul','kind'=>'IPKD_ACTION','url'=>'https://gunungkidulkab.go.id/ipkd/',
             'alternate_indexes'=>[],'allowed_hosts'=>['gunungkidulkab.go.id'],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'bima-planning-budget','jurisdiction'=>'Kabupaten Bima','kind'=>'IPKD_BIMA','url'=>'https://bimakab.go.id/halaman/61-dokumen-perencanaan-dan-penganggaran-tahun-2024-2025','alternate_indexes'=>[],'allowed_hosts'=>['bimakab.go.id'],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'kulonprogo-ipkd','jurisdiction'=>'Kabupaten Kulon Progo','kind'=>'IPKD_MEASUREMENT','url'=>'https://kulonprogokab.go.id/ipkd/2025/','alternate_indexes'=>[],'allowed_hosts'=>['kulonprogokab.go.id'],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'tapteng-apbd-pair','jurisdiction'=>'Kabupaten Tapanuli Tengah','kind'=>'IPKD_RESOURCE','url'=>'https://tapteng.go.id/ipkd/v1/ta-2025-tahun-ukur-2026/perda-apbd','alternate_indexes'=>[],'allowed_hosts'=>['tapteng.go.id'],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'yogyakarta-bpk-jdih-apbd','jurisdiction'=>'Kota Yogyakarta','kind'=>'JDIH_BPK_REGULATION','url'=>'https://peraturan.bpk.go.id/Details/337637/perda-kota-yogyakarta-no-10-tahun-2024','alternate_indexes'=>[],'allowed_hosts'=>['peraturan.bpk.go.id'],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'yogyakarta-local-jdih-apbd','jurisdiction'=>'Kota Yogyakarta','kind'=>'JDIH_LOCAL_REGULATION','url'=>'https://jdih.jogjakota.go.id/home/produk_hukum/detail/3653','alternate_indexes'=>[],'observed_documents'=>[['url'=>'https://jdih.jogjakota.go.id/asset/naskah/2024pd3405010.pdf','label'=>'Perda Kota Yogyakarta Nomor 10 Tahun 2024 tentang APBD Tahun Anggaran 2025','observed_on'=>'2026-12-03','publisher_reference'=>'https://jdih.jogjakota.go.id/index.php/Pages/download_file/l6aWng70k3R3D70k3R3D','observation_scope'=>'PUBLIC_OFFICIAL_PDF_HEADER_OBSERVED_BYTES_NOT_VERIFIED']],'allowed_hosts'=>['jdih.jogjakota.go.id'],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'bappenas-jdih-national-planning','jurisdiction'=>'Kementerian PPN/Bappenas','body_scope'=>'MINISTRY','kind'=>'PPID','url'=>'https://jdih.bappenas.go.id/peraturan/undangundang','alternate_indexes'=>['https://jdih.bappenas.go.id/peraturan/peraturanpresiden'],'allowed_hosts'=>['jdih.bappenas.go.id'],'observed_documents'=>[['url'=>'https://jdih.bappenas.go.id/data/peraturan/2024uu059.pdf','label'=>'Undang-Undang Republik Indonesia Nomor 59 Tahun 2024 tentang RPJPN 2025–2045','observed_on'=>'2026-12-03','publisher_reference'=>'https://jdih.bappenas.go.id/peraturan/undangundang','observation_scope'=>'PUBLIC_OFFICIAL_SEARCH_INDEX_LINK_BYTES_NOT_VERIFIED']],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'gunungkidul-esakip-reporting','jurisdiction'=>'Kabupaten Gunungkidul','kind'=>'PPID',
             'url'=>'https://e-gov.gunungkidulkab.go.id/pelaporan','alternate_indexes'=>[],
             'allowed_hosts'=>['e-gov.gunungkidulkab.go.id'],
             'observed_documents'=>[['url'=>'https://e-gov.gunungkidulkab.go.id/uploads/2026/58_DINAS%20PERDAGANGAN%20DAN%20TENAGA%20KERJA/69b7aad14a8f2Laporan_Kinerja.pdf',
                 'label'=>'Laporan Kinerja Dinas Perdagangan dan Tenaga Kerja 2025','observed_on'=>'2026-12-06',
                 'publisher_reference'=>'https://e-gov.gunungkidulkab.go.id/pelaporan',
                 'observation_scope'=>'PUBLIC_OFFICIAL_PDF_PRIOR_HASH_VERIFIED',
                 'observed_sha256'=>'ba65a1f5700187720a7f0712c1ad072168ed61dd81fa42b091410416c124c3cf',
                 'observation_detail'=>'PUBLIC_REPORTING_AGENCY_LISTING_OBSERVED; EXACT_LISTING_LINK_NOT_REVERIFIED']],
             'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
            ['id'=>'gunungkidul-rkpd-archive','jurisdiction'=>'Kabupaten Gunungkidul','kind'=>'RKPD_ARCHIVE_ACTION','url'=>'https://gunungkidulkab.go.id/rkpd/','alternate_indexes'=>[],'allowed_hosts'=>['gunungkidulkab.go.id','e-gov.gunungkidulkab.go.id'],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION'],
        ];
    }
    private ?array $obligations=null;
    public function obligationHints(array $types):array
    {
        $path=dirname(__DIR__,4).'/resources/pi/publication-obligation-registry.json';
        $data=$this->obligations??=json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
        $result=[];
        foreach($data['provisions']??[] as $row){
            if(array_intersect($types,$row['artifact_hints']))$result[]=['id'=>$row['id'],'source'=>$row['source'],'locator'=>$row['locator'],'mode'=>$row['mode'],'state'=>'DISCOVERY_HINT_ONLY'];
        }
        return $result;
    }
    /** Date refers to the observation/assessment, never a fiscal-year label.
     * Older observations remain review-only; no retroactive application.
     */
    public function publicationServiceRules(string $asOf,string $scope):array
    {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$asOf);
        if(!$date||$date->format('Y-m-d')!==$asOf||!in_array($scope,['PROVINCE','REGENCY_OR_CITY','MINISTRY','VILLAGE'],true))throw new \InvalidArgumentException('OBLIGATION_CONTEXT_HOLD');
        $path=dirname(__DIR__,4).'/resources/pi/publication-obligation-registry.json';
        $data=$this->obligations??=json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
        if($asOf<'2026-02-02'||$asOf>($data['as_of']??''))return ['state'=>'TEMPORAL_REVIEW_REQUIRED','as_of'=>$asOf,'scope'=>$scope,'rules'=>[],'artifact_compliance'=>'NOT_ASSESSED'];
        return ['state'=>'SCOPED_PROVISION_TEXT_VERIFIED','as_of'=>$asOf,'scope'=>$scope,'rules'=>array_values(array_filter($data['service_rules']??[],static fn($r)=>$r['effective_from']<=$asOf&&in_array($scope,$r['body_scope'],true))),'artifact_compliance'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
    }
    /** Local pinned data only; administrative roster does not establish autonomous legal scope. */
    private function administrativeRoster():array
    {
        $path=dirname(__DIR__,4).'/resources/pi/publication-source-candidates.json';
        $data=json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
        $roster=$data['national_roster']??[];
        $provinces=$roster['provinces']??[];$children=$roster['regencies_and_cities']??[];
        if(count($provinces)!==38||count($children)!==514)throw new \RuntimeException('JURISDICTION_DENOMINATOR_HOLD');
        $map=[];
        foreach($provinces as $p){
            if(!preg_match('/\A\d{2}\z/D',$p['code'])||isset($map[$p['code']])||!is_string($p['name'])||$p['name']==='')throw new \RuntimeException('JURISDICTION_PROVINCE_HOLD');
            $map[$p['code']]=$p+['scope'=>'PROVINCE'];
        }
        foreach($children as $v){
            if(!preg_match('/\A\d{4}\z/D',$v['code'])||isset($map[$v['code']])||!isset($map[$v['province_code']])||strlen($v['province_code'])!==2||!str_starts_with($v['code'],$v['province_code'])||!is_string($v['name'])||$v['name']==='')throw new \RuntimeException('JURISDICTION_CHILD_HOLD');
            $map[$v['code']]=$v+['scope'=>'REGENCY_OR_CITY'];
        }
        $reconciliation=$roster['official_count_reconciliation']??[];
        $actual=[];
        foreach($children as $v){
            if(!preg_match('/\A(Kabupaten|Kota)\b/u',$v['name'],$m))throw new \RuntimeException('JURISDICTION_TYPE_HOLD');
            $code=$v['province_code'];$actual[$code]??=[0,0];$actual[$code][$m[1]==='Kabupaten'?0:1]++;
        }
        $official=$reconciliation['province_counts']??[];
        ksort($actual);ksort($official);
        if(count($actual)!==38||$actual!==$official||($reconciliation['regencies']??null)!==416||($reconciliation['cities']??null)!==98)throw new \RuntimeException('OFFICIAL_PROVINCE_COUNT_RECONCILIATION_HOLD');
        return ['source_commit'=>$roster['source_commit'],'map'=>$map,'official_count_reconciliation'=>$reconciliation];
    }
    public function administrativeCoverage():array
    {
        $roster=$this->administrativeRoster();$map=$roster['map'];
        $byName=[];
        foreach($map as $row)$byName[$row['name']][]=$row['code'];
        $mapped=[];$unmapped=[];$central=[];
        foreach($this->seeds() as $seed){
            if(($seed['body_scope']??null)==='MINISTRY'){$central[]=$seed['id'];continue;}
            $matches=$byName[$seed['jurisdiction']]??[];
            if(count($matches)!==1){$unmapped[]=$seed['id'];continue;}
            $mapped[$matches[0]][]=$seed['id'];
        }
        return ['state'=>'DERIVED_ROSTER_OFFICIAL_PROVINCE_COUNTS_RECONCILED','official_count_reconciliation'=>$roster['official_count_reconciliation'],'source_commit'=>$roster['source_commit'],'administrative_units'=>count($map),'registered_jurisdictions'=>count($mapped),'registered_seed_count'=>count($this->seeds())-count($central),'central_seed_count'=>count($central),'central_seed_ids'=>$central,'registered_seed_map'=>$mapped,'unmapped_seeds'=>$unmapped,'unregistered_administrative_units'=>count($map)-count($mapped),'official_roster_reconciliation'=>'PROVINCE_COUNTS_MATCH_INDIVIDUAL_CODES_OPEN','autonomous_scope'=>'UNASSESSED','actual_acquisition_coverage'=>'NOT_COMPUTED_FROM_REGISTRATION','production_admission'=>'DENIED'];
    }
    private function normalizedName(string $name):string
    {
        return preg_replace('/[\s\p{Z}.-]+/u','',mb_strtolower(trim($name)))??'';
    }
    /** Match directory cards to the pinned administrative roster. Never infer a domain. */
    public function directoryCandidates(string $html,string $scope,string $source):array
    {
        if(strlen($html)>8000000||!in_array($scope,['PROVINCE','REGENCY_OR_CITY'],true))throw new \RuntimeException('DIRECTORY_SCOPE_HOLD');
        $map=$this->administrativeRoster()['map'];$names=[];
        foreach($map as $row)if($row['scope']===$scope){
            $names[$this->normalizedName($row['name'])][]=$row['code'];
            if(($row['province_code']??null)==='31')$names[$this->normalizedName(str_replace(' Administrasi ',' ',$row['name']))][]=$row['code'];
        }
        if($scope==='PROVINCE'){
            $names[$this->normalizedName('DKI Jakarta')]=['31'];
            $names[$this->normalizedName('DI Yogyakarta')]=['34'];
        }
        $crawler=new \Symfony\Component\DomCrawler\Crawler($html,$source);
        $indexSha=hash('sha256',$html);
        $out=[];$unmatched=[];$ambiguous=[];$headings=0;
        foreach($crawler->filter('h5') as $heading){
            if(++$headings>1500)throw new \RuntimeException('DIRECTORY_CARD_LIMIT');
            $label=trim(preg_replace('/\s+/u',' ',$heading->textContent)??'');
            $codes=array_values(array_unique($names[$this->normalizedName($label)]??[]));
            if(count($codes)!==1){if($label!=='')$unmatched[]=mb_substr($label,0,160);continue;}
            $code=$codes[0];$urls=[];$node=$heading->parentNode;
            // Inspect the nearest card containing only this heading; never cross into another card.
            for($i=0;$i<5&&$node instanceof \DOMElement;$i++,$node=$node->parentNode){
                if($node->getElementsByTagName('h5')->length!==1)break;
                foreach((new \Symfony\Component\DomCrawler\Crawler($node))->filter('a[href]') as $link){
                    $href=trim($link->getAttribute('href'));
                    $display=trim($link->textContent);
                    if(!preg_match('~\Ahttps?://~i',$href)||!preg_match('~\Ahttps?://~i',$display)||strlen($href)>4096||preg_match('/[\x00-\x20\x7f\\\\]/',$href))continue;
                    // A visible directory URL must agree with the exact href, excluding trailing slash.
                    if(rtrim($href,'/')!==rtrim($display,'/'))continue;
                    $p=parse_url($href);$host=strtolower($p['host']??'');
                    if(!is_array($p)||!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+go\.id\z/D',$host)||isset($p['user'],$p['pass'])||isset($p['user'])||isset($p['pass'])||isset($p['port'])||isset($p['fragment'])||preg_match('~https?://~i',$p['path']??''))continue;
                    $urls[$href]=$p['scheme'];
                }
                if($urls)break;
            }
            if(count($urls)!==1){$ambiguous[$code]=count($urls)===0?'NO_ELIGIBLE_VISIBLE_LINK':'AMBIGUOUS_LINK';continue;}
            $url=array_key_first($urls);
            if(isset($out[$code])&&$out[$code]['url']!==$url){unset($out[$code]);$ambiguous[$code]='CONFLICTING_DIRECTORY_CARDS';continue;}
            if(isset($ambiguous[$code]))continue;
            $out[$code]=['jurisdiction_code'=>(string)$code,'jurisdiction'=>$map[$code]['name'],'directory_label'=>$label,'url'=>$url,'index_url'=>$source,'index_sha256'=>$indexSha,'state'=>$urls[$url]==='https'?'DIRECTORY_PORTAL_CANDIDATE':'HTTP_ONLY_HOLD','rights'=>'UNASSESSED','automated_acquisition'=>'NOT_QUALIFIED','production_admission'=>'DENIED'];
        }
        ksort($out);
        return ['state'=>$out?'DISCOVERY_CANDIDATES':'INDEX_SCHEMA_OR_EMPTY_HOLD','source_kind'=>'NATIONAL_PPID_DIRECTORY','scope'=>$scope,'index_url'=>$source,'index_sha256'=>$indexSha,'headings'=>$headings,'candidates'=>array_values($out),'unmatched_labels'=>array_values(array_unique($unmatched)),'unresolved_codes'=>$ambiguous,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
    /** Read only the two verified national directory listings, using existing secure transport. */
    public function discoverDirectory(SecurePublicationHttp $http,PublicationCandidateCatalogue $catalogue,\Illuminate\Contracts\Filesystem\Filesystem $disk):array
    {
        $sources=['PROVINCE'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Provinsi','REGENCY_OR_CITY'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Daerah'];
        $receipts=[];$matched=[];$attempts=[];
        foreach($sources as $scope=>$url){
            try{
                $r=$http->get($url,['direktori.info.go.id']);
                if($r['status']!==200||!str_starts_with(strtolower($r['headers']['content-type'][0]??''),'text/html'))throw new \RuntimeException('DIRECTORY_HTTP_OR_MEDIA_HOLD');
                $receipt=$this->directoryCandidates($r['body'],$scope,$r['final_url']);
                $receipt['redirect_trail']=$r['redirect_trail'];$receipt['requested_url']=$url;
                $path=$catalogue->persist($receipt,$disk);$receipts[]=$path;
                foreach($receipt['candidates'] as $c)$matched[$c['jurisdiction_code']]=$c;
                $attempts[]=['scope'=>$scope,'state'=>$receipt['state'],'headings'=>$receipt['headings'],'matched'=>count($receipt['candidates']),'receipt_path'=>$path,'unmatched_count'=>count($receipt['unmatched_labels']),'unresolved_count'=>count($receipt['unresolved_codes'])];
            }catch(\Throwable $e){
                $attempts[]=['scope'=>$scope,'state'=>'HOLD','reason'=>preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'DIRECTORY_UNCLASSIFIED_HOLD'];
            }
        }
        $https=array_filter($matched,static fn($v)=>$v['state']==='DIRECTORY_PORTAL_CANDIDATE');
        $roster=$this->administrativeRoster();
        $missing=array_values(array_map('strval',array_diff(array_keys($roster['map']),array_keys($matched))));
        return ['state'=>$matched?'DIRECTORY_DISCOVERY_PARTIAL':'DIRECTORY_DISCOVERY_HOLD','administrative_units'=>count($roster['map']),'matched_portals'=>count($matched),'https_candidates'=>count($https),'http_only_holds'=>count($matched)-count($https),'unmatched_codes'=>$missing,'portal_candidates'=>array_values($matched),'attempts'=>$attempts,'index_receipts'=>$receipts,'acquisition_coverage'=>'NOT_ASSESSED','official_roster_reconciliation'=>'PROVINCE_COUNTS_MATCH_INDIVIDUAL_CODES_OPEN','production_admission'=>'DENIED'];
    }
    /** Portal navigation is a source candidate only. No automatic acquisition permission. */
    public function portalIndexCandidates(array $portal,string $html,string $source):array
    {
        if(strlen($html)>8000000||($portal['state']??null)!=='DIRECTORY_PORTAL_CANDIDATE')throw new \RuntimeException('PORTAL_SCOPE_HOLD');
        $row=$this->administrativeRoster()['map'][$portal['jurisdiction_code']??'']??null;
        $host=parse_url($portal['url']??'',PHP_URL_HOST);
        if(!$row||($portal['jurisdiction']??null)!==$row['name']||!is_string($host)||!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+go\.id\z/D',$host))throw new \RuntimeException('PORTAL_IDENTITY_HOLD');
        (new SecurePublicationHttp)->host($source,[$host]);
        $crawler=new \Symfony\Component\DomCrawler\Crawler($html,$source);
        $sha=hash('sha256',$html);$metadata=[];
        foreach($crawler->filter('title,h1,meta[property="og:site_name"]') as $node){
            $value=$node->tagName==='meta'?$node->getAttribute('content'):$node->textContent;
            if(trim($value)!=='')$metadata[]=mb_substr(trim($value),0,180);
            if(count($metadata)>=10)break;
        }
        $identity=false;$name=$this->normalizedName($row['name']);
        foreach($metadata as $v){
            $norm=$this->normalizedName($v);
            if($row['scope']==='PROVINCE'){
                if(str_contains($norm,'provinsi'.$name)||str_contains($norm,'pemerintah'.$name))$identity=true;
            }elseif(str_contains($norm,$name))$identity=true;
        }
        $out=[];$seen=0;
        foreach($crawler->filter('a[href]') as $node){
            if(++$seen>5000)break;
            $label=trim(preg_replace('/\s+/u',' ',$node->textContent)??'');
            if($label===''||strlen($label)>500||!preg_match('/\b(?:IPKD|PPID|JDIH|DIP|transparansi|pengelolaan keuangan daerah|informasi publik|dokumen perencanaan|dokumen penganggaran|anggaran pendapatan dan belanja daerah|Bappeda|BPKAD|BPKPD|Badan Perencanaan Pembangunan Daerah|Badan Pengelolaan Keuangan(?: dan Aset)? Daerah)\b/iu',$label))continue;
            try{$u=\GuzzleHttp\Psr7\UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($source),new \GuzzleHttp\Psr7\Uri(trim($node->getAttribute('href'))))->withFragment('');}catch(\Throwable){continue;}
            $target=(string)$u;$h=strtolower($u->getHost());
            if($u->getScheme()!=='https'||$u->getUserInfo()!==''||$u->getPort()!==null||!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+go\.id\z/D',$h)||strlen($target)>4096||preg_match('/[\x00-\x20\x7f\\\\]/',$target)||rtrim($target,'/')===rtrim($source,'/'))continue;
            // Do not automatically add linked subdomains or cross-government hosts to allowlists.
            $out[$target]=['url'=>$target,'label'=>$label,'jurisdiction_code'=>$row['code'],'index_url'=>$source,'index_sha256'=>$sha,'state'=>$h===$host?'SAME_HOST_PUBLICATION_NAVIGATION_CANDIDATE':'CROSS_HOST_REVIEW_REQUIRED','rights'=>'UNASSESSED','automated_acquisition'=>'NOT_QUALIFIED'];
            if(count($out)>=24)break;
        }
        $same=count(array_filter($out,static fn($r)=>$r['state']==='SAME_HOST_PUBLICATION_NAVIGATION_CANDIDATE'));
        $explicit=[];
        foreach($this->seeds() as $known){
            if($known['jurisdiction']!==$row['name'])continue;
            foreach(array_merge([$known['url']],$known['alternate_indexes']) as $url)$explicit[$url]=$known;
        }
        $registeredCross=0;
        foreach($out as &$v){
            if($v['state']!=='CROSS_HOST_REVIEW_REQUIRED')continue;
            $known=$explicit[$v['url']]??null;$h=parse_url($v['url'],PHP_URL_HOST);
            if($known&&in_array($h,$known['allowed_hosts'],true)){
                $v['state']='EXPLICIT_REGISTERED_CROSS_HOST_CANDIDATE';$registeredCross++;
            }
        }unset($v);
        return ['state'=>$out?'DISCOVERY_CANDIDATES':'INDEX_SCHEMA_OR_EMPTY_HOLD','source_kind'=>'NATIONAL_PORTAL_NAVIGATION','jurisdiction_code'=>$row['code'],'jurisdiction'=>$row['name'],'index_url'=>$source,'index_sha256'=>$sha,'identity_state'=>$identity?'PORTAL_METADATA_NAME_MATCH':'PORTAL_METADATA_IDENTITY_UNRESOLVED','metadata_titles'=>$metadata,'same_host_links'=>$same,'cross_host_links'=>count($out)-$same,'candidates'=>array_values($out),'registered_cross_host_links'=>$registeredCross,'qualification'=>$identity&&($same+$registeredCross)>0?'PORTAL_NAVIGATION_EVIDENCE':'REVIEW_REQUIRED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
    /** Resume bounded navigation probes using the existing persistent frontier and immutable receipts. */
    public function probeDirectoryPortals(array $receiptPaths,SecurePublicationHttp $http,PublicationCandidateCatalogue $catalogue,PublicationFrontier $frontier,\Illuminate\Filesystem\FilesystemAdapter $disk,int $budget=4):array
    {
        if($budget<1||$budget>8||count($receiptPaths)>2)throw new \RuntimeException('PORTAL_PROBE_BUDGET_HOLD');
        return \Illuminate\Support\Facades\Cache::lock('pi-discovery:seed:national-directory-portals',1800)->block(1,function()use($receiptPaths,$http,$catalogue,$frontier,$disk,$budget){
            $seed='national-directory-portals';$state=$frontier->load($disk,$seed);$roster=$this->administrativeRoster()['map'];$now=time();
            $allowedListings=['PROVINCE'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Provinsi','REGENCY_OR_CITY'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Daerah'];
            foreach($receiptPaths as $path){
                if(!is_string($path)||!preg_match('~\Api/discovery/index/([a-f0-9]{64})\.json\z~D',$path,$m)||!$disk->exists($path))throw new \RuntimeException('DIRECTORY_RECEIPT_PATH_HOLD');
                $bytes=$disk->get($path);
                if(!is_string($bytes)||strlen($bytes)>8000000||!hash_equals($m[1],hash('sha256',$bytes)))throw new \RuntimeException('DIRECTORY_RECEIPT_HASH_HOLD');
                $r=json_decode($bytes,true,64,JSON_THROW_ON_ERROR);$scope=$r['scope']??'';
                if(($r['source_kind']??null)!=='NATIONAL_PPID_DIRECTORY'||($r['requested_url']??null)!==($allowedListings[$scope]??false)||($r['production_admission']??null)!=='DENIED'||!is_array($r['candidates']??null)||count($r['candidates'])>552)throw new \RuntimeException('DIRECTORY_RECEIPT_SCOPE_HOLD');
                foreach($r['candidates'] as $portal){
                    if(($portal['state']??null)!=='DIRECTORY_PORTAL_CANDIDATE')continue;
                    $row=$roster[$portal['jurisdiction_code']??'']??null;$url=$portal['url']??'';
                    if(!$row||$row['scope']!==$scope||$row['name']!==($portal['jurisdiction']??null)||($portal['index_sha256']??null)!==($r['index_sha256']??null))throw new \RuntimeException('DIRECTORY_CANDIDATE_BINDING_HOLD');
                    $host=parse_url($url,PHP_URL_HOST);
                    if(!is_string($host)||!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+go\.id\z/D',$host))throw new \RuntimeException('DIRECTORY_CANDIDATE_HOST_HOLD');
                    $http->host($url,[$host]);
                    $frontier->enqueue($state,'INDEX',$url,$portal+['label'=>$row['name'],'catalogue_receipt_path'=>$path]);
                }
            }
            $frontier->save($disk,$state);$attempts=[];$deadline=microtime(true)+180;
            foreach($frontier->due($state,'INDEX',$budget,$now) as $key=>$item){
                if(microtime(true)>$deadline)break;
                try{
                    $provenance=array_values($item['provenance']);
                    if(count(array_unique(array_column($provenance,'jurisdiction_code')))!==1)throw new \RuntimeException('PORTAL_JURISDICTION_AMBIGUITY');
                    $portal=end($provenance);$url=$item['url'];$host=parse_url($url,PHP_URL_HOST);
                    $r=$http->get($url,[$host]);
                    if($r['status']!==200||!str_starts_with(strtolower($r['headers']['content-type'][0]??''),'text/html'))throw new \RuntimeException('PORTAL_HTTP_OR_MEDIA_HOLD');
                    $receipt=$this->portalIndexCandidates($portal,$r['body'],$r['final_url']);
                    $receipt['directory_receipt_path']=$portal['catalogue_receipt_path'];$receipt['redirect_trail']=$r['redirect_trail'];
                    $path=$catalogue->persist($receipt,$disk);
                    $result=['state'=>'PORTAL_READ','qualification'=>$receipt['qualification'],'receipt_path'=>$path,'sha256'=>$r['sha256'],'jurisdiction_code'=>$portal['jurisdiction_code'],'same_host_links'=>$receipt['same_host_links'],'cross_host_links'=>$receipt['cross_host_links']];
                    $frontier->complete($state,$key,$result,$now);$attempts[]=$result+['url'=>$url];
                }catch(\Throwable $e){
                    $reason=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'PORTAL_PROBE_UNCLASSIFIED_HOLD';
                    $frontier->fail($state,$key,$reason,$now);$attempts[]=['url'=>$item['url'],'state'=>'HOLD','reason'=>$reason];
                }
                $frontier->save($disk,$state);
            }
            $counts=[];$qualified=[];
            foreach($state['items'] as $item){
                $counts[$item['status']]=($counts[$item['status']]??0)+1;
                $last=$item['last_success']??[];
                if(($last['qualification']??null)==='PORTAL_NAVIGATION_EVIDENCE')$qualified[$last['jurisdiction_code']]=$last['receipt_path'];
            }
            return ['state'=>'BOUNDED_PORTAL_PROBE','candidate_urls'=>count($state['items']),'frontier_counts'=>$counts,'navigation_evidence_count'=>count($qualified),'navigation_evidence'=>$qualified,'attempts'=>$attempts,'acquisition_coverage'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
        });
    }
    /** Derive source seeds solely from a successful portal observation and its bound national directory receipt. */
    public function navigationSeeds(array $portalState,PublicationCandidateCatalogue $catalogue,\Illuminate\Contracts\Filesystem\Filesystem $disk):array
    {
        $roster=$this->administrativeRoster()['map'];$seeds=[];$conflicts=[];$holds=[];
        $listings=['PROVINCE'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Provinsi','REGENCY_OR_CITY'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Daerah'];
        $directories=[];$registered=[];
        foreach($this->seeds() as $known){
            foreach(array_merge([$known['url']],$known['alternate_indexes']) as $url)$registered[$url]=$known;
        }
        foreach($portalState['items']??[] as $item){
            $last=$item['last_result']??[];
            if(($item['status']??null)!=='COMPLETE'||($last['qualification']??null)!=='PORTAL_NAVIGATION_EVIDENCE')continue;
            $code=(string)($last['jurisdiction_code']??'');$portalUrl=$item['url']??'';
            try{
                $row=$roster[$code]??null;
                if(!$row||($item['kind']??null)!=='INDEX'||count(array_unique(array_column(array_values($item['provenance']??[]),'jurisdiction_code')))!==1)throw new \RuntimeException('NAVIGATION_PORTAL_BINDING_HOLD');
                $navPath=$last['receipt_path'];$nav=$catalogue->verifiedRead($navPath,$disk);
                if(($nav['source_kind']??null)!=='NATIONAL_PORTAL_NAVIGATION'||($nav['qualification']??null)!=='PORTAL_NAVIGATION_EVIDENCE'||($nav['identity_state']??null)!=='PORTAL_METADATA_NAME_MATCH'||(string)($nav['jurisdiction_code']??'')!==$code||($nav['jurisdiction']??null)!==$row['name']||($nav['index_sha256']??null)!==($last['sha256']??null)||count($nav['candidates']??[])>24)throw new \RuntimeException('NAVIGATION_RECEIPT_SCOPE_HOLD');
                $dirPath=$nav['directory_receipt_path']??'';
                $dir=$directories[$dirPath]??=$catalogue->verifiedRead($dirPath,$disk);
                if(($dir['source_kind']??null)!=='NATIONAL_PPID_DIRECTORY'||($dir['scope']??null)!==$row['scope']||($dir['requested_url']??null)!==($listings[$row['scope']]??false)||count($dir['candidates']??[])>552)throw new \RuntimeException('NAVIGATION_DIRECTORY_SCOPE_HOLD');
                $matching=array_values(array_filter($dir['candidates']??[],static fn($v)=>(string)($v['jurisdiction_code']??'')===$code&&($v['jurisdiction']??null)===$row['name']&&($v['url']??null)===$portalUrl&&($v['state']??null)==='DIRECTORY_PORTAL_CANDIDATE'));
                if(count($matching)!==1)throw new \RuntimeException('NAVIGATION_DIRECTORY_BINDING_HOLD');
                $host=parse_url($portalUrl,PHP_URL_HOST);
                if(!is_string($host)||!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+go\.id\z/D',$host))throw new \RuntimeException('NAVIGATION_HOST_HOLD');
                $guard=new SecurePublicationHttp;$guard->host($portalUrl,[$host]);$guard->host($nav['index_url'],[$host]);
                foreach($nav['candidates']??[] as $v){
                    if(!in_array($v['state']??null,['SAME_HOST_PUBLICATION_NAVIGATION_CANDIDATE','EXPLICIT_REGISTERED_CROSS_HOST_CANDIDATE'],true))continue;
                    if((string)($v['jurisdiction_code']??'')!==$code||($v['index_url']??null)!==$nav['index_url']||($v['index_sha256']??null)!==$nav['index_sha256'])throw new \RuntimeException('NAVIGATION_CANDIDATE_BINDING_HOLD');
                    $url=$v['url'];$targetHost=parse_url($url,PHP_URL_HOST);$known=$registered[$url]??null;
                    if($v['state']==='EXPLICIT_REGISTERED_CROSS_HOST_CANDIDATE'&&(!$known||$known['jurisdiction']!==$row['name']||!in_array($targetHost,$known['allowed_hosts'],true)))throw new \RuntimeException('REGISTERED_CROSS_HOST_SCOPE_HOLD');
                    $guard->host($url,[$v['state']==='EXPLICIT_REGISTERED_CROSS_HOST_CANDIDATE'?$targetHost:$host]);
                    if(isset($seeds[$url])&&(string)$seeds[$url]['jurisdiction_code']!==$code){$conflicts[$url]=true;unset($seeds[$url]);continue;}
                    if(isset($conflicts[$url]))continue;
                    // Reuse the exact registered schema when the observed URL and jurisdiction agree.
                    // The derived seed retains the narrower exact-host policy; no inherited alternate hosts.
                    $known=$registered[$url]??null;
                    $profile=$known&&$known['jurisdiction']===$row['name']&&in_array($targetHost,$known['allowed_hosts'],true)?$known['kind']:'PPID';
                    $seeds[$url]=['id'=>'national-'.$code.'-'.substr(hash('sha256',$url),0,24),'jurisdiction'=>$row['name'],'jurisdiction_code'=>$code,'kind'=>$profile,'url'=>$url,'alternate_indexes'=>[],'allowed_hosts'=>[$targetHost],'rights'=>'UNASSESSED','obligation'=>'REQUIRES_NORMATIVE_VERIFICATION','directory_receipt_path'=>$dirPath,'navigation_receipt_path'=>$navPath,'portal_url'=>$portalUrl,'label'=>$v['label'],'state'=>'RECEIPT_BOUND_SOURCE_CANDIDATE'];
                }
            }catch(\Throwable $e){
                $holds[]=['jurisdiction_code'=>$code,'reason'=>preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'NAVIGATION_SEED_UNCLASSIFIED_HOLD'];
                // Do not retain a partially validated seed from a failing portal receipt.
                foreach($seeds as $url=>$seed)if($seed['portal_url']===$portalUrl)unset($seeds[$url]);
            }
        }
        // Explicit IPKD links first, stable order otherwise. No host guessing.
        uasort($seeds,static function($a,$b):int{
            // Known exact schema before generic links; stable ordering within each priority.
            $specific=(int)($b['kind']!=='PPID')<=>(int)($a['kind']!=='PPID');
            return $specific?:((int)preg_match('/\bIPKD\b|pengelolaan keuangan daerah/iu',$b['label'])<=>(int)preg_match('/\bIPKD\b|pengelolaan keuangan daerah/iu',$a['label']));
        });
        return ['seeds'=>$seeds,'holds'=>$holds,'conflicting_urls'=>array_keys($conflicts)];
    }
    /**
     * Local coverage status from existing checkpoint receipts, not registration counts.
     * No network or bulk re-hashing; reports last verified acquisition and retained object existence separately.
     */
    public function coverageSnapshot(PublicationFrontier $frontier,PublicationCandidateCatalogue $catalogue,\Illuminate\Filesystem\FilesystemAdapter $disk):array
    {
        $map=$this->administrativeRoster()['map'];$registration=$this->administrativeCoverage();
        $portal=$frontier->load($disk,'national-directory-portals');
        $validated=$this->navigationSeeds($portal,$catalogue,$disk);
        $rows=[];$holds=[];$sources=[];$navByCode=[];
        foreach($map as $code=>$v)$rows[$code]=['code'=>(string)$code,'name'=>$v['name'],'scope'=>$v['scope'],'portal_candidates'=>0,'portal_navigation_evidence'=>0,'source_seeds'=>0,'catalogue_observations'=>0,'document_urls'=>0,'historically_hash_verified_urls'=>0,'retained_quarantine_objects'=>0,'pending_urls'=>0,'held_urls'=>0,'latest_observation_at'=>null];
        foreach($portal['items'] as $item){
            $codes=array_values(array_unique(array_column(array_values($item['provenance']??[]),'jurisdiction_code')));
            if(count($codes)!==1||!isset($rows[$codes[0]]))continue;
            $code=$codes[0];$rows[$code]['portal_candidates']++;
        }
        foreach($validated['seeds'] as $seed){
            $code=$seed['jurisdiction_code'];$sources[$seed['id']]=$code;$navByCode[$code]=true;
        }
        foreach($navByCode as $code=>$v)$rows[$code]['portal_navigation_evidence']=1;
        foreach($registration['registered_seed_map'] as $code=>$ids)foreach($ids as $id)$sources[$id]=$code;
        $urls=[];$objects=[];
        foreach($sources as $id=>$code){
            $rows[$code]['source_seeds']++;
            try{$state=$frontier->load($disk,$id);}catch(\Throwable $e){$holds[]=['seed_id'=>$id,'reason'=>'COVERAGE_FRONTIER_HOLD'];continue;}
            foreach($state['items'] as $item){
                $last=$item['last_success']??[];$kind=$item['kind'];
                if(isset($item['last_success_at']))$rows[$code]['latest_observation_at']=max((int)($rows[$code]['latest_observation_at']??0),(int)$item['last_success_at']);
                if($kind==='INDEX'&&isset($last['receipt_path'])){
                    try{$receipt=$catalogue->verifiedRead($last['receipt_path'],$disk);
                        if(($receipt['seed_id']??null)===$id&&($receipt['state']??null)==='DISCOVERY_CANDIDATES')$rows[$code]['catalogue_observations']++;
                    }catch(\Throwable){$holds[]=['seed_id'=>$id,'reason'=>'COVERAGE_CATALOGUE_HOLD'];}
                }
                if($kind!=='DOCUMENT')continue;
                $key=hash('sha256',$item['url']);$v=$urls[$code][$key]??['verified'=>false,'pending'=>false,'held'=>false];
                if(in_array($item['status'],['PENDING','RETRY'],true))$v['pending']=true;
                if($item['status']==='HOLD')$v['held']=true;
                if(($last['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($last['extraction_authorized']??null)===false&&preg_match('/\A[a-f0-9]{64}\z/D',$last['sha256']??'')&&($last['path']??null)==='pi/discovery/quarantine/'.$last['sha256'].'.pdf.bin'){
                    $v['verified']=true;
                    if($disk->exists($last['path']))$objects[$code][$last['sha256']]=true;
                }
                $urls[$code][$key]=$v;
            }
        }
        foreach($rows as $code=>&$r){
            $u=$urls[$code]??[];$r['document_urls']=count($u);
            $r['historically_hash_verified_urls']=count(array_filter($u,static fn($v)=>$v['verified']));
            $r['pending_urls']=count(array_filter($u,static fn($v)=>$v['pending']));
            $r['held_urls']=count(array_filter($u,static fn($v)=>$v['held']));
            $r['retained_quarantine_objects']=count($objects[$code]??[]);
        }unset($r);
        $count=static fn($field)=>count(array_filter($rows,static fn($r)=>$r[$field]>0));
        return ['state'=>'LOCAL_CHECKPOINT_COVERAGE_ONLY','administrative_denominator'=>count($rows),'official_count_reconciliation'=>'ALL_38_PROVINCE_COUNTS_RECONCILED','individual_code_reconciliation'=>'OPEN','jurisdictions_with_portal_candidates'=>$count('portal_candidates'),'jurisdictions_with_navigation_evidence'=>$count('portal_navigation_evidence'),'jurisdictions_with_source_seeds'=>$count('source_seeds'),'jurisdictions_with_catalogue_observations'=>$count('catalogue_observations'),'jurisdictions_with_historical_hash_verified_urls'=>$count('historically_hash_verified_urls'),'jurisdictions_with_retained_quarantine_objects'=>$count('retained_quarantine_objects'),'retained_object_integrity'=>'NOT_REHASHED_IN_STATUS','unobserved_jurisdictions'=>count($rows)-$count('historically_hash_verified_urls'),'validation_holds'=>array_merge($validated['holds'],$holds),'rows'=>array_values($rows),'scope_complete'=>false,'production_admission'=>'DENIED'];
    }
    public function get(string $id):array
    {
        foreach($this->seeds() as $seed)if($seed['id']===$id)return $seed;
        throw new \InvalidArgumentException('UNKNOWN_OFFICIAL_SEED');
    }
}
