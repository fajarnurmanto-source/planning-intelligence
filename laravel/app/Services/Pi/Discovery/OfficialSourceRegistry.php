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
    public function administrativeCoverage():array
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
    public function get(string $id):array
    {
        foreach($this->seeds() as $seed)if($seed['id']===$id)return $seed;
        throw new \InvalidArgumentException('UNKNOWN_OFFICIAL_SEED');
    }
}
