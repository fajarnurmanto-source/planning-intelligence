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
        ];
    }
    public function get(string $id):array
    {
        foreach($this->seeds() as $seed)if($seed['id']===$id)return $seed;
        throw new \InvalidArgumentException('UNKNOWN_OFFICIAL_SEED');
    }
}
