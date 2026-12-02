<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Explicit seeds only; no implicit permission to crawl arbitrary hosts. */
final class OfficialSourceRegistry
{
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
        return ['source_commit'=>$roster['source_commit'],'map'=>$map];
    }
    public function administrativeCoverage():array
    {
        $roster=$this->administrativeRoster();$map=$roster['map'];
        $byName=[];
        foreach($map as $row)$byName[$row['name']][]=$row['code'];
        $mapped=[];$unmapped=[];
        foreach($this->seeds() as $seed){
            $matches=$byName[$seed['jurisdiction']]??[];
            if(count($matches)!==1){$unmapped[]=$seed['id'];continue;}
            $mapped[$matches[0]][]=$seed['id'];
        }
        return ['state'=>'DERIVED_ADMINISTRATIVE_ROSTER_ONLY','source_commit'=>$roster['source_commit'],'administrative_units'=>count($map),'registered_jurisdictions'=>count($mapped),'registered_seed_count'=>count($this->seeds()),'registered_seed_map'=>$mapped,'unmapped_seeds'=>$unmapped,'unregistered_administrative_units'=>count($map)-count($mapped),'official_roster_reconciliation'=>'OPEN','autonomous_scope'=>'UNASSESSED','actual_acquisition_coverage'=>'NOT_COMPUTED_FROM_REGISTRATION','production_admission'=>'DENIED'];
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
        return ['state'=>$matched?'DIRECTORY_DISCOVERY_PARTIAL':'DIRECTORY_DISCOVERY_HOLD','administrative_units'=>count($roster['map']),'matched_portals'=>count($matched),'https_candidates'=>count($https),'http_only_holds'=>count($matched)-count($https),'unmatched_codes'=>$missing,'portal_candidates'=>array_values($matched),'attempts'=>$attempts,'index_receipts'=>$receipts,'acquisition_coverage'=>'NOT_ASSESSED','official_roster_reconciliation'=>'OPEN','production_admission'=>'DENIED'];
    }
    public function get(string $id):array
    {
        foreach($this->seeds() as $seed)if($seed['id']===$id)return $seed;
        throw new \InvalidArgumentException('UNKNOWN_OFFICIAL_SEED');
    }
}
