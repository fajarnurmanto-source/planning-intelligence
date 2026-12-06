<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Discovery\OfficialIndexParser;
use App\Services\Pi\Discovery\OfficialSourceRegistry;
use App\Services\Pi\Discovery\SecurePublicationHttp;
use PHPUnit\Framework\TestCase;
use Spatie\Crawler\UrlParsers\LinkUrlParser;
use Spatie\Robots\RobotsTxt;

final class PublicationDiscoveryTest extends TestCase
{
    public function testCombinedAdaptersAndSourceIdentity():void
    {
        $seed=(new OfficialSourceRegistry)->get('yogyakarta-ipkd');
        $html='<table><tr><th>No</th><th>Dokumen</th><th>Tanggal Penetapan</th><th>Tanggal Unggah</th><th>Unduh File</th></tr><tr><td>1</td><td>KUA</td><td>19 Juni 2025</td><td>8 Juli 2025</td><td><a href="https://bpkad.jogjakota.go.id/kua.pdf">download</a><a href="https://unapproved.example/a.pdf">other</a></td></tr></table>';
        $r=(new OfficialIndexParser)->parse($html,$seed['url'],$seed['allowed_hosts']);
        self::assertCount(1,$r['candidates']);
        self::assertSame('KUA',$r['candidates'][0]['label']);
        self::assertNull($r['candidates'][0]['fiscal_year']);
        self::assertNull($r['candidates'][0]['document_version']);
        self::assertSame('DENIED',$r['production_admission']);
        self::assertNotEmpty((new LinkUrlParser)->extractUrls($html,$seed['url']));
        self::assertFalse((new RobotsTxt("User-agent: *".PHP_EOL."Disallow: /private".PHP_EOL))->allows('https://jogjakota.go.id/private','PlanningIntelligence'));
    }
    public function testPpidLabelledPdfCandidatesOnly():void
    {
        $seed=(new OfficialSourceRegistry)->get('yogyakarta-ppid');
        $html='<p><a href="https://ppid-files.jogjakota.go.id/apbd.pdf">Penjabaran Anggaran Pendapatan dan Belanja Daerah tahun 2026</a></p>'
            .'<p><a href="https://ppid-files.jogjakota.go.id/lra.pdf">Laporan Realisasi Anggaran 2025</a></p>'
            .'<p><a href="https://ppid-files.jogjakota.go.id/dip.pdf">SK Daftar Informasi Publik 2026</a></p>'
            .'<a href="https://ppid-files.jogjakota.go.id/other.pdf">Profil pegawai</a>'
            .'<a href="https://unapproved.example/apbd.pdf">APBD</a>'
            .'<a href="https://ppid.jogjakota.go.id/fo/private">APBD</a>';
        $r=(new OfficialIndexParser)->parse($html,$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(3,$r['candidates']);
        self::assertContains('APBD',$r['candidates'][0]['identity_hints']['type_candidates']);
        self::assertContains('LRA',$r['candidates'][1]['identity_hints']['type_candidates']);
        foreach($r['candidates'] as $item){
            self::assertNull($item['fiscal_year']);
            self::assertSame('UNASSESSED',$item['rights']);
        }
        self::assertSame('DENIED',$r['production_admission']);
    }
    public function testOpdCatalogueFallbackPreservesDateAndScope():void
    {
        $seed=(new OfficialSourceRegistry)->get('yogyakarta-ppid');
        $source='https://bpkad.jogjakota.go.id/download/index/0/0/180';
        $html='<table><tr><th>#</th><th>Tentang</th><th>Deskripsi</th><th>Jenis</th><th>Tanggal</th><th>Diunduh</th><th>File / URL</th></tr>'
            .'<tr><td>1</td><td>Ringkasan DPA 2024</td><td>Ringkasan</td><td>Informasi</td><td>30 Agustus 2024</td><td>2x</td><td><a href="/download/hit/123/dpa.pdf">Unduh</a><a href="https://evil.example/a.pdf">Unduh</a></td></tr>'
            .'<tr><td>2</td><td>Profil pegawai</td><td></td><td>Informasi</td><td>30 Agustus 2024</td><td>2x</td><td><a href="/download/hit/124/profil.pdf">Unduh</a></td></tr></table>';
        $r=(new OfficialIndexParser)->parse($html,$source,$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$r['candidates']);
        $item=$r['candidates'][0];
        self::assertSame($source,$item['index_url']);
        self::assertSame('30 Agustus 2024',$item['catalogue_date']);
        self::assertNull($item['declared_upload_date']);
        self::assertNull($item['fiscal_year']);
        self::assertSame('UNASSESSED',$item['rights']);
    }
    public function testCatalogueHeaderWhitespaceAndEmptyIndexDiagnostics():void
    {
        $seed=(new OfficialSourceRegistry)->get('yogyakarta-ppid');
        $source='https://bpkad.jogjakota.go.id/download/index/0/0/180';
        $html='<table><tr><th>Tentang</th><th>Tanggal</th><th>File&nbsp;/URL</th></tr><tr><td>Perubahan APBD 2024</td><td>4 September 2024</td><td><a href="/download/hit/14858/apbd.pdf">Unduh</a></td></tr></table>';
        $parser=new OfficialIndexParser;
        $r=$parser->parse($html,$source,$seed['allowed_hosts'],'PPID');
        self::assertCount(1,$r['candidates']);
        self::assertSame(1,$r['diagnostics']['recognized_headers']);
        $empty=$parser->parse('<html><p>Empty</p></html>',$source,$seed['allowed_hosts'],'PPID');
        self::assertSame('INDEX_SCHEMA_OR_EMPTY_HOLD',$empty['state']);
        self::assertSame(0,$empty['diagnostics']['tables']);
        self::assertSame(0,$empty['diagnostics']['anchors']);
    }
    public function testStaticPpidAndScopedDipLinks():void
    {
        $registry=new OfficialSourceRegistry;
        $parser=new OfficialIndexParser;
        $seed=$registry->get('yogyakarta-ppid');
        $source='https://bpkad.jogjakota.go.id/page/index/ppid-pelaksana';
        $r=$parser->parse('<ol><li><a href="/download/hit/123">Kebijakan Umum APBD Tahun Anggaran 2021</a></li><li><a href="/assets/ppas.pdf">Prioritas dan Plafon Anggaran Sementara Tahun 2021</a></li></ol>',$source,$seed['allowed_hosts'],'PPID');
        self::assertCount(2,$r['candidates']);
        self::assertSame(['KUA'],$r['candidates'][0]['identity_hints']['type_candidates']);
        self::assertSame(['PPAS'],$r['candidates'][1]['identity_hints']['type_candidates']);
        $dip=$registry->get('yogyakarta-bappeda-dip');
        $html='<ol><li>SK Daftar Informasi Publik Tahun 2026 (<a href="/assets/dip.pdf">KLIK DISINI</a>)</li><li>Surat Undangan RKPD 2026 (<a href="/assets/undangan.pdf">KLIK DISINI</a>)</li></ol>';
        $r=$parser->parse($html,$dip['url'],$dip['allowed_hosts'],'DIP');
        self::assertCount(1,$r['candidates']);
        self::assertSame(['DIP'],$r['candidates'][0]['identity_hints']['type_candidates']);
        self::assertNull($r['candidates'][0]['fiscal_year']);
        self::assertSame('DENIED',$r['production_admission']);
    }
    public function testBantulDetailCatalogueAndProvisionHints():void
    {
        $registry=new OfficialSourceRegistry;
        $seed=$registry->get('bantul-ipkd');
        $html='<table><tr><th>Nama Dokumen</th><th>Kategori</th><th>Tahun</th><th>Tanggal</th><th>#</th></tr><tr><td>RKPD Kabupaten Bantul 2027</td><td>Perencanaan</td><td>2026</td><td>24 Jul 2026</td><td><a href="/ipkd/rincian/perencanaan/17905684864482/rkpd-kabupaten-bantul-2027.html">rincian</a></td></tr></table>';
        $r=(new OfficialIndexParser)->parse($html,$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$r['candidates']);
        $item=$r['candidates'][0];
        self::assertSame('DETAIL_PAGE',$item['candidate_kind']);
        self::assertSame('2026',$item['catalogue_year']);
        self::assertNull($item['fiscal_year']);
        $hints=$registry->obligationHints(['DIP']);
        self::assertSame('ALWAYS_AVAILABLE',$hints[0]['mode']);
        self::assertSame('DISCOVERY_HINT_ONLY',$hints[0]['state']);
        self::assertSame([],$registry->obligationHints(['UNKNOWN']));
    }
    public function testLandingPassivePdfAndArchiveFallback():void
    {
        $p=new OfficialIndexParser;
        $base='https://bantulkab.go.id/ipkd/rincian/perencanaan/123/rkpd.html';
        $r=$p->landingPdfLinks('<iframe src="/resource/a.pdf#page=1"></iframe><object data="/resource/b.pdf"></object><iframe src="https://evil.example/x.pdf"></iframe><script>fake.pdf</script>',$base,['bantulkab.go.id']);
        self::assertSame(['https://bantulkab.go.id/resource/a.pdf'=>'iframe','https://bantulkab.go.id/resource/b.pdf'=>'object'],$r);
        $seed=(new OfficialSourceRegistry)->get('bantul-archives-rkpd');
        $r=$p->parse('<a href="/storage/a.pdf">Perubahan-RKPD-Kabupaten-Bantul-2025.pdf</a>',$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$r['candidates']);
        self::assertSame(['RKPD'],$r['candidates'][0]['identity_hints']['type_candidates']);
    }
    public function testActionTableExcludesPreview():void
    {
        $seed=(new OfficialSourceRegistry)->get('gunungkidul-ipkd');
        $html='<table><tr><th>Nama Dokumen</th><th>Waktu Penetapan</th><th>Waktu Unggah</th><th>Aksi</th></tr><tr><td>APBD</td><td>31/12/2024</td><td>15/01/2025</td><td><a href="/preview">Preview</a><a href="/apbd.pdf">Download</a></td></tr></table>';
        $r=(new OfficialIndexParser)->parse($html,$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$r['candidates']);
        self::assertSame('31/12/2024',$r['candidates'][0]['declared_adoption_date']);
        self::assertNull($r['candidates'][0]['fiscal_year']);
    }
    public function testContentIdentityAndAnnexCandidateFromNativeRecords():void
    {
        $fixture=static function(string $sha,string $text):array{
            $loc='pdf#page=1/line=1';
            return ['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','format'=>'pdf','document_id'=>'qa','source_sha256'=>$sha,'fragment_count'=>1,'coverage'=>['scope'=>'ALL_NATIVE_TEXT_LINES'],'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>[['document_id'=>'qa','source_sha256'=>$sha,'locator'=>$loc,'kind'=>'pdf_native_text_line','status'=>'EXTRACTED_CANDIDATE','text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'evidence_id'=>strtoupper(hash('sha256',$sha.chr(0).$loc)),'metadata'=>['page_quality'=>'UNVERIFIED_TEXT_AVAILABLE']]]];
        };
        $i=new \App\Services\Pi\Discovery\PublicationIdentityHints;
        $a=str_repeat('A',64);$b=str_repeat('B',64);
        $p=$i->fromCatalogue($fixture($a,'PERATURAN BUPATI BANTUL NOMOR 34 TAHUN 2024 TENTANG RKPD TAHUN 2025'),$a);
        $q=$i->fromCatalogue($fixture($b,'LAMPIRAN I PERATURAN BUPATI BANTUL NOMOR 34 TAHUN 2024'),$b);
        self::assertSame('CONTENT_HEADER_CANDIDATE',$p['state']);
        self::assertSame(2024,$p['headings'][0]['instrument_year']);
        self::assertNull($p['headings'][0]['fiscal_year']);
        self::assertSame('EXPLICIT_HEADER_MATCH_CANDIDATE',$i->annexCandidate($p,$q)['state']);
        self::assertSame('ANNEX_RELATION_HOLD',$i->annexCandidate($p,$p)['state']);
        self::assertSame('DENIED',$p['production_admission']);
        $bad=$fixture($a,'PERATURAN BUPATI BANTUL NOMOR 34 TAHUN 2024');
        $bad['records'][0]['text']='modified';
        $this->expectException(\RuntimeException::class);
        $i->fromCatalogue($bad,$a);
    }
    public function testPinnedAdministrativeDenominatorIsNotAcquisitionCoverage():void
    {
        $r=(new OfficialSourceRegistry)->administrativeCoverage();
        self::assertSame(552,$r['administrative_units']);
        self::assertSame(6,$r['registered_jurisdictions']);
        self::assertSame(13,$r['registered_seed_count']);
        $report=(new OfficialSourceRegistry)->get('gunungkidul-esakip-reporting');
        self::assertSame('Kabupaten Gunungkidul',$report['jurisdiction']);
        self::assertSame('PUBLIC_OFFICIAL_PDF_PRIOR_HASH_VERIFIED',$report['observed_documents'][0]['observation_scope']);
        self::assertSame('ba65a1f5700187720a7f0712c1ad072168ed61dd81fa42b091410416c124c3cf',
            $report['observed_documents'][0]['observed_sha256']);
        self::assertSame(1,$r['central_seed_count']);
        self::assertSame('ALL_38_PROVINCE_COUNTS_RECONCILED',$r['official_count_reconciliation']['state']);
        self::assertSame(546,$r['unregistered_administrative_units']);
        self::assertSame([], $r['unmapped_seeds']);
        self::assertSame('NOT_COMPUTED_FROM_REGISTRATION',$r['actual_acquisition_coverage']);
        self::assertSame('UNASSESSED',$r['autonomous_scope']);
    }
    public function testCoverPrefixAndEmbeddedAnnexRespectPhysicalPages():void
    {
        $sha=str_repeat('A',64);$records=[];
        foreach([1=>['SALINAN','WALI KOTA YOGYAKARTA','DAERAH ISTIMEWA YOGYAKARTA','PERATURAN DAERAH KOTA YOGYAKARTA','NOMOR 10 TAHUN 2024','TENTANG APBD TAHUN ANGGARAN 2025'],13=>['LAMPIRAN I','PERATURAN DAERAH KOTA YOGYAKARTA','NOMOR 010 TAHUN 2024']] as $page=>$lines){
            foreach($lines as $i=>$text){
                $loc='pdf#page='.$page.'/line='.($i+1);
                $records[]=['document_id'=>'qa','source_sha256'=>$sha,'locator'=>$loc,'kind'=>'pdf_native_text_line','status'=>'EXTRACTED_CANDIDATE','text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'evidence_id'=>strtoupper(hash('sha256',$sha.chr(0).$loc)),'metadata'=>['page_quality'=>'UNVERIFIED_TEXT_AVAILABLE']];
            }
        }
        $c=['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','format'=>'pdf','document_id'=>'qa','source_sha256'=>$sha,'fragment_count'=>count($records),'coverage'=>['scope'=>'NATIVE_PREFIX_PAGE_SAMPLE'],'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$records];
        $r=(new \App\Services\Pi\Discovery\PublicationIdentityHints)->fromCatalogue($c,$sha);
        self::assertSame('10',$r['headings'][0]['number']);
        self::assertSame(2025,$r['headings'][0]['fiscal_year']);
        self::assertSame(13,$r['embedded_annex_candidates'][0]['annex_page']);
        self::assertSame('NOT_PERFORMED',$r['embedded_annex_candidates'][0]['relation_admission']);
    }
    public function testNationalDirectoryMatchesRosterAndDoesNotGuessHosts():void
    {
        $r=new OfficialSourceRegistry;
        $html='<div><h5>Kabupaten Gunung Kidul</h5><a href="https://gunungkidulkab.go.id">https://gunungkidulkab.go.id</a></div>'
            .'<div><h5>Kota Yogyakarta</h5><a href="https://jogjakota.go.id">https://jogjakota.go.id</a></div>'
            .'<div><h5>Kabupaten Sleman</h5><a href="http://slemankab.go.id">http://slemankab.go.id</a></div>'
            .'<div><h5>Kabupaten Bantul</h5><a href="https://evil.example">https://evil.example</a></div>'
            .'<div><h5>Kabupaten Kulon Progo</h5><a href="https://wrong.go.id">https://kulonprogokab.go.id</a></div>';
        $d=$r->directoryCandidates($html,'REGENCY_OR_CITY','https://direktori.info.go.id/search/?tipe=Pemerintah+Daerah');
        self::assertCount(3,$d['candidates']);
        self::assertSame(['3403','3404','3471'],array_column($d['candidates'],'jurisdiction_code'));
        self::assertSame('HTTP_ONLY_HOLD',$d['candidates'][1]['state']);
        self::assertSame('NOT_QUALIFIED',$d['candidates'][0]['automated_acquisition']);
        self::assertArrayHasKey(3402,$d['unresolved_codes']);
        self::assertArrayHasKey(3401,$d['unresolved_codes']);
        $p=$r->directoryCandidates('<div><h5>DI Yogyakarta</h5><a href="https://jogjaprov.go.id">https://jogjaprov.go.id</a></div>','PROVINCE','https://direktori.info.go.id/search/?tipe=Pemerintah+Provinsi');
        self::assertSame('34',$p['candidates'][0]['jurisdiction_code']);
    }
    public function testBimaSeparatePublicationAndMeasurementYearAdapters():void
    {
        $r=new OfficialSourceRegistry;$p=new OfficialIndexParser;
        $b=$r->get('bima-planning-budget');
        $html='<table><tr><th>#</th><th>Dokumen</th><th>Upload</th><th>Aksi</th></tr><tr><td>29</td><td>Konsideran Perda APBD 2025</td><td>Desember 2024</td><td><a href="/home2/download/Konsideran_Perda_APBD_2025.pdf">Unduh</a></td></tr><tr><td>27</td><td>Lampiran I Perda APBD 2025</td><td>Desember 2024</td><td><a href="/home2/download/Lampiran_I_Perda_APBD_2025.pdf">Unduh</a></td></tr><tr><td>26</td><td>APBD 2025</td><td></td><td><a href="https://evil.example/a.pdf">Unduh</a></td></tr></table>';
        $a=$p->parse($html,$b['url'],$b['allowed_hosts'],$b['kind']);
        self::assertCount(2,$a['candidates']);
        self::assertTrue($a['candidates'][1]['identity_hints']['annex_hint']);
        self::assertNull($a['candidates'][1]['document_version']);
        self::assertSame('Desember 2024',$a['candidates'][0]['declared_upload_date']);
        $k=$r->get('kulonprogo-ipkd');
        $html='<table><tr><th>No</th><th>Nama File</th><th>Tanggal Penetapan</th><th>Tanggal Upload</th><th>Lihat/ Download</th></tr><tr><td>1</td><td>Perubahan RKPD 2024</td><td>19 Juli 2024</td><td>5 Agustus 2024</td><td><a href="/files/rkpd.pdf">Download / Lihat</a></td></tr></table>';
        $a=$p->parse($html,$k['url'],$k['allowed_hosts'],$k['kind']);
        self::assertCount(1,$a['candidates']);
        self::assertSame(2025,$a['candidates'][0]['measurement_year_hint']);
        self::assertNull($a['candidates'][0]['fiscal_year']);
        self::assertSame('5 Agustus 2024',$a['candidates'][0]['declared_upload_date']);
    }
    public function testPortalNavigationRetainsCrossHostWithoutAuthorizing():void
    {
        $r=new OfficialSourceRegistry;
        $portal=['state'=>'DIRECTORY_PORTAL_CANDIDATE','jurisdiction_code'=>'3402','jurisdiction'=>'Kabupaten Bantul','url'=>'https://bantulkab.go.id'];
        $html='<title>Pemerintah Kabupaten Bantul</title><a href="/ipkd.html">IPKD</a><a href="https://ppid.bantulkab.go.id/">PPID</a><a href="https://evil.example/">IPKD</a><a href="/other">Berita</a><a href="http://bantulkab.go.id/ppid">PPID</a>';
        $d=$r->portalIndexCandidates($portal,$html,'https://bantulkab.go.id/');
        self::assertSame('PORTAL_NAVIGATION_EVIDENCE',$d['qualification']);
        self::assertSame(1,$d['same_host_links']);
        self::assertSame(1,$d['cross_host_links']);
        self::assertSame('NOT_QUALIFIED',$d['candidates'][1]['automated_acquisition']);
        self::assertSame('DENIED',$d['production_admission']);
        $d=$r->portalIndexCandidates($portal,'<title>Different publisher</title><a href="/ipkd.html">IPKD</a>','https://bantulkab.go.id/');
        self::assertSame('REVIEW_REQUIRED',$d['qualification']);
    }
    public function testScopedResourceEndpointsAndVersionEvidence():void
    {
        $seed=(new OfficialSourceRegistry)->get('tapteng-apbd-pair');
        $r=(new OfficialIndexParser)->parse('<h1>Peraturan Daerah tentang APBD</h1><a href="/ipkd/v1/download/26">Unduh</a><a href="/ipkd/v1/download/26">Unduh lagi</a><a href="/ipkd/v1/download/27">Unduh</a><a href="https://evil.example/ipkd/v1/download/28">Unduh</a>',$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(2,$r['candidates']);
        self::assertNull($r['candidates'][0]['document_version']);
        $mk=static function(string $sha,array $lines):array{
            $records=[];
            foreach($lines as $i=>$text){
                $loc='pdf#page=1/line='.($i+1);
                $records[]=['document_id'=>'qa','source_sha256'=>$sha,'locator'=>$loc,'kind'=>'pdf_native_text_line','status'=>'EXTRACTED_CANDIDATE','text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'evidence_id'=>strtoupper(hash('sha256',$sha.chr(0).$loc)),'metadata'=>['page_quality'=>'UNVERIFIED_TEXT_AVAILABLE']];
            }
            return ['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','format'=>'pdf','document_id'=>'qa','source_sha256'=>$sha,'fragment_count'=>count($records),'coverage'=>['scope'=>'NATIVE_PREFIX_PAGE_SAMPLE'],'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$records];
        };
        $i=new \App\Services\Pi\Discovery\PublicationIdentityHints;
        $base=$mk(str_repeat('A',64),['PERATURAN DAERAH KOTA YOGYAKARTA NOMOR 10 TAHUN 2024 TENTANG APBD TAHUN ANGGARAN 2025']);
        $amend=$mk(str_repeat('B',64),['PERATURAN DAERAH KOTA YOGYAKARTA NOMOR 3 TAHUN 2025 TENTANG PERUBAHAN APBD TAHUN ANGGARAN 2025','Mengingat: 5. Peraturan Daerah Kota Yogyakarta Nomor 10 Tahun 2024 tentang APBD Tahun Anggaran 2025','MEMUTUSKAN:']);
        $r=$i->versionCandidate($base,$amend,$base['source_sha256'],$amend['source_sha256']);
        self::assertSame('EXPLICIT_CITED_BUDGET_VERSION_CANDIDATE',$r['state']);
        self::assertSame('NOT_PERFORMED',$r['relation_admission']);
        $wrong=$mk(str_repeat('C',64),['PERATURAN DAERAH KOTA YOGYAKARTA NOMOR 3 TAHUN 2025 TENTANG PERUBAHAN APBD TAHUN ANGGARAN 2025','Mengingat: Peraturan Daerah Kota Yogyakarta Nomor 11 Tahun 2024 tentang APBD Tahun Anggaran 2025','MEMUTUSKAN:']);
        self::assertSame('VERSION_RELATION_HOLD',$i->versionCandidate($base,$wrong,$base['source_sha256'],$wrong['source_sha256'])['state']);
    }
    public function testNavigationSeedRequiresBoundReceiptsAndExactHost():void
    {
        $r=new OfficialSourceRegistry;
        $dir=['state'=>'DISCOVERY_CANDIDATES','source_kind'=>'NATIONAL_PPID_DIRECTORY','scope'=>'REGENCY_OR_CITY','requested_url'=>'https://direktori.info.go.id/search/?tipe=Pemerintah+Daerah','numeric_admission'=>0,'production_admission'=>'DENIED','candidates'=>[['jurisdiction_code'=>'3402','jurisdiction'=>'Kabupaten Bantul','url'=>'https://bantulkab.go.id','state'=>'DIRECTORY_PORTAL_CANDIDATE']]];
        $nav=$r->portalIndexCandidates(['state'=>'DIRECTORY_PORTAL_CANDIDATE','jurisdiction_code'=>'3402','jurisdiction'=>'Kabupaten Bantul','url'=>'https://bantulkab.go.id'],'<title>Pemerintah Kabupaten Bantul</title><a href="/ipkd.html">IPKD</a><a href="https://ppid.bantulkab.go.id/">PPID</a>','https://bantulkab.go.id/');
        $files=[];
        $put=static function(array $v)use(&$files):string{$raw=json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$p='pi/discovery/index/'.hash('sha256',$raw).'.json';$files[$p]=$raw;return $p;};
        $nav['directory_receipt_path']=$put($dir);$np=$put($nav);
        $disk=$this->createMock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->method('exists')->willReturnCallback(static function($p)use(&$files){return isset($files[$p]);});
        $disk->method('get')->willReturnCallback(static function($p)use(&$files){return $files[$p]??null;});
        $state=['items'=>[['kind'=>'INDEX','url'=>'https://bantulkab.go.id','status'=>'COMPLETE','provenance'=>[['jurisdiction_code'=>'3402']],'last_result'=>['qualification'=>'PORTAL_NAVIGATION_EVIDENCE','jurisdiction_code'=>'3402','receipt_path'=>$np,'sha256'=>$nav['index_sha256']]]]];
        $c=new \App\Services\Pi\Discovery\PublicationCandidateCatalogue;
        $x=$r->navigationSeeds($state,$c,$disk);
        self::assertCount(1,$x['seeds']);
        $s=array_values($x['seeds'])[0];self::assertSame(['bantulkab.go.id'],$s['allowed_hosts']);
        self::assertSame('https://bantulkab.go.id/ipkd.html',$s['url']);self::assertSame('UNASSESSED',$s['rights']);
        self::assertSame('IPKD_DETAIL',$s['kind']);self::assertSame([],$s['alternate_indexes']);
        $files[$np].=' ';$x=$r->navigationSeeds($state,$c,$disk);
        self::assertSame([],$x['seeds']);self::assertSame('CATALOGUE_READ_HASH_HOLD',$x['holds'][0]['reason']);
    }
    public function testGenericPerkadaAnnexRequiresExplicitSourceBridgeAndDate():void
    {
        $mk=static function(string $sha,array $pages):array{
            $records=[];
            foreach($pages as $page=>$lines)foreach($lines as $i=>$text){
                $loc='pdf#page='.$page.'/line='.($i+1);
                $records[]=['document_id'=>'qa','source_sha256'=>$sha,'locator'=>$loc,'kind'=>'pdf_native_text_line','status'=>'EXTRACTED_CANDIDATE','text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'evidence_id'=>strtoupper(hash('sha256',$sha.chr(0).$loc)),'metadata'=>['page_quality'=>'UNVERIFIED_TEXT_AVAILABLE']];
            }
            return ['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','format'=>'pdf','document_id'=>'qa','source_sha256'=>$sha,'fragment_count'=>count($records),'coverage'=>['scope'=>'NATIVE_PREFIX_PAGE_SAMPLE'],'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$records];
        };
        $a=str_repeat('A',64);$b=str_repeat('B',64);
        $parent=$mk($a,[1=>['APBD ditetapkan dengan Peraturan Kepala Daerah yaitu Peraturan Bupati Tapanuli Tengah Nomor 02 Tahun 2025 pada tanggal 23 Januari 2025.'],2=>['PERATURAN BUPATI TAPANULI TENGAH','NOMOR 2 TAHUN 2025','TENTANG ANGGARAN PENDAPATAN DAN BELANJA DAERAH TAHUN ANGGARAN 2025']]);
        $annex=$mk($b,[1=>['Lampiran I : Peraturan Kepala Daerah','Nomor : 2 Tahun 2025','Tanggal : 23 Januari 2025','KABUPATEN TAPANULI TENGAH','RINGKASAN APBD YANG DIKLASIFIKASI MENURUT KELOMPOK DAN JENIS PENDAPATAN, BELANJA, DAN','PEMBIAYAAN TAHUN ANGGARAN 2025']]);
        $i=new \App\Services\Pi\Discovery\PublicationIdentityHints;
        $r=$i->perkadaAnnexCandidate($parent,$annex,$a,$b);
        self::assertSame('EXPLICIT_PERKADA_BRIDGE_ANNEX_CANDIDATE',$r['state']);
        self::assertSame('NOT_PERFORMED',$r['relation_admission']);
        $wrong=$mk($b,[1=>['Lampiran I : Peraturan Kepala Daerah','Nomor : 2 Tahun 2025','Tanggal : 24 Januari 2025','KABUPATEN TAPANULI TENGAH','RINGKASAN APBD TAHUN ANGGARAN 2025']]);
        self::assertSame('ANNEX_RELATION_HOLD',$i->perkadaAnnexCandidate($parent,$wrong,$a,$b)['state']);
        $noBridge=$mk($a,[1=>['Cover'],2=>['PERATURAN BUPATI TAPANULI TENGAH NOMOR 2 TAHUN 2025 TENTANG APBD TAHUN ANGGARAN 2025']]);
        self::assertSame('ANNEX_RELATION_HOLD',$i->perkadaAnnexCandidate($noBridge,$annex,$a,$b)['state']);
    }
    public function testPublicationTemporalScopeAndOfficialJdihAdapter():void
    {
        $registry=new OfficialSourceRegistry;
        $old=$registry->publicationServiceRules('2026-02-01','REGENCY_OR_CITY');
        self::assertSame('TEMPORAL_REVIEW_REQUIRED',$old['state']);
        self::assertSame([],$old['rules']);
        $current=$registry->publicationServiceRules('2026-02-02','REGENCY_OR_CITY');
        self::assertCount(8,$current['rules']);
        self::assertSame('NOT_ASSESSED',$current['artifact_compliance']);
        $rules=array_column($current['rules'],null,'id');
        self::assertSame(6,$rules['PMDN2-35']['interval_months']);
        self::assertContains('OFFICIAL_SOCIAL',$rules['PMDN2-6']['channels']);
        $seed=$registry->get('yogyakarta-bpk-jdih-apbd');
        $html='<h1>Perda Kota Yogyakarta Nomor 10 Tahun 2024 tentang APBD Tahun Anggaran 2025</h1><a href="/Download/374320/Perda%20Kota%20Jogja%20Nomor%2010%20Tahun%202024.pdf">Download</a><a href="https://evil.example/Download/1/x.pdf">Download</a>';
        $r=(new OfficialIndexParser)->parse($html,$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$r['candidates']);self::assertNull($r['candidates'][0]['document_version']);
        self::assertSame('UNASSESSED',$r['candidates'][0]['rights']);
    }
    public function testLocalJdihTitleAndDownloadRequireSameHost():void
    {
        $seed=(new OfficialSourceRegistry)->get('yogyakarta-local-jdih-apbd');
        $html='<table><tr><td>Judul Peraturan</td><td>:</td><td>Peraturan Daerah Kota Yogyakarta Nomor 10 Tahun 2024 tentang APBD Tahun Anggaran 2025</td></tr></table><a href="/index.php/Pages/download_file/l6aWng70k3R3D70k3R3D">2024pd3405010.pdf</a><a href="https://evil.example/asset/naskah/2024pd3405010.pdf">2024pd3405010.pdf</a>';
        $r=(new OfficialIndexParser)->parse($html,$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$r['candidates']);
        self::assertSame('UNASSESSED',$r['candidates'][0]['rights']);
        self::assertNull($r['candidates'][0]['document_version']);
        self::assertSame('https://jdih.jogjakota.go.id/index.php/Pages/download_file/l6aWng70k3R3D70k3R3D',$r['candidates'][0]['url']);
    }
    public function testArchiveAndExplicitObservedLinkRemainCandidates():void
    {
        $r=new OfficialSourceRegistry;$seed=$r->get('gunungkidul-rkpd-archive');
        $a=(new OfficialIndexParser)->parse('<table><tr><td>RKPD Tahun 2025</td><td><a href="https://e-gov.gunungkidulkab.go.id/uploads/2025/00_pemkab/RKPD.pdf">Download</a></td></tr><tr><td>RKPD Tahun 2024</td><td><a href="https://evil.example/a.pdf">Download</a></td></tr></table>',$seed['url'],$seed['allowed_hosts'],$seed['kind']);
        self::assertCount(1,$a['candidates']);self::assertSame('2025',$a['candidates'][0]['catalogue_year']);self::assertNull($a['candidates'][0]['fiscal_year']);
        $seed=$r->get('yogyakarta-local-jdih-apbd');
        self::assertSame('PUBLIC_OFFICIAL_PDF_HEADER_OBSERVED_BYTES_NOT_VERIFIED',$seed['observed_documents'][0]['observation_scope']);
        self::assertSame('UNASSESSED',$seed['rights']);
    }
    public function testObservationHistoryPreservesChangedBytesAndRejectsTampering():void
    {
        $c=new \App\Services\Pi\Discovery\PublicationCandidateCatalogue;
        $files=[];$disk=$this->createMock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->method('exists')->willReturnCallback(static function($p)use(&$files){return isset($files[$p]);});
        $disk->method('get')->willReturnCallback(static function($p)use(&$files){return $files[$p]??null;});
        $disk->method('put')->willReturnCallback(static function($p,$bytes)use(&$files){$files[$p]=$bytes;return true;});
        $item=['kind'=>'DOCUMENT','url'=>'https://bantulkab.go.id/a.pdf'];$key=hash('sha256',$item['kind']."\0".$item['url']);
        $first=['state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','sha256'=>str_repeat('a',64),'extraction_authorized'=>false];
        $p=$c->persistObservation('bantul-ipkd',$key,$item,$first,1,$disk);
        $item['last_success']=$first+['observation_receipt_path'=>$p];
        $second=['state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE','sha256'=>str_repeat('b',64),'extraction_authorized'=>false,'changed'=>true];
        $q=$c->persistObservation('bantul-ipkd',$key,$item,$second,2,$disk);
        $r=json_decode($files[$q],true,64,JSON_THROW_ON_ERROR);
        self::assertSame($p,$r['previous_receipt_path']);self::assertSame($first['sha256'],$r['prior_sha256']);self::assertNotSame($p,$q);
        $files[$p].=' ';
        $this->expectExceptionMessage('OBSERVATION_PREDECESSOR_HASH_HOLD');$c->persistObservation('bantul-ipkd',$key,$item,$second,3,$disk);
    }
    public function testCentralPlanningSeedAndExplicitRegisteredOpdNavigation():void
    {
        $r=new OfficialSourceRegistry;
        $central=$r->get('bappenas-jdih-national-planning');
        self::assertSame('MINISTRY',$central['body_scope']);
        self::assertSame(['jdih.bappenas.go.id'],$central['allowed_hosts']);
        $h=new \App\Services\Pi\Discovery\PublicationIdentityHints;
        self::assertSame(['RPJPN'],$h->classify('Rencana Pembangunan Jangka Panjang Nasional 2025–2045','')['type_candidates']);
        self::assertSame(['RKPD'],$h->classify('Rencana Kerja Pemerintah Daerah 2026','')['type_candidates']);
        self::assertSame(['RKP'],$h->classify('Rencana Kerja Pemerintah 2026','')['type_candidates']);
        $portal=['state'=>'DIRECTORY_PORTAL_CANDIDATE','jurisdiction_code'=>'3471','jurisdiction'=>'Kota Yogyakarta','url'=>'https://jogjakota.go.id'];
        $html='<title>Pemerintah Kota Yogyakarta</title><a href="https://bappeda.jogjakota.go.id/page/index/daftar-informasi-publik">Bappeda DIP</a><a href="https://other.jogjakota.go.id/ppid">PPID</a>';
        $d=$r->portalIndexCandidates($portal,$html,'https://jogjakota.go.id/');
        self::assertSame('PORTAL_NAVIGATION_EVIDENCE',$d['qualification']);
        self::assertSame('EXPLICIT_REGISTERED_CROSS_HOST_CANDIDATE',$d['candidates'][0]['state']);
        self::assertSame('CROSS_HOST_REVIEW_REQUIRED',$d['candidates'][1]['state']);
    }
    public function testOutgoingUrlPolicy():void
    {
        $guard=new SecurePublicationHttp;
        self::assertSame('jogjakota.go.id',$guard->host('https://jogjakota.go.id/ipkd',['jogjakota.go.id']));
        foreach(['http://jogjakota.go.id/ipkd','https://jogjakota.go.id.evil.example/a','https://jogjakota.go.id@evil.example/a','https://127.0.0.1/a','https://jogjakota.go.id:444/a','https://jogjakota.go.id/a#b'] as $url){
            try{$guard->host($url,['jogjakota.go.id']);self::fail('Unexpected URL admission');}catch(\RuntimeException $e){self::assertStringContainsString('HOLD',$e->getMessage());}
        }
    }
}
