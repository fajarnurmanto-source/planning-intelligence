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
    public function testOutgoingUrlPolicy():void
    {
        $guard=new SecurePublicationHttp;
        self::assertSame('jogjakota.go.id',$guard->host('https://jogjakota.go.id/ipkd',['jogjakota.go.id']));
        foreach(['http://jogjakota.go.id/ipkd','https://jogjakota.go.id.evil.example/a','https://jogjakota.go.id@evil.example/a','https://127.0.0.1/a','https://jogjakota.go.id:444/a','https://jogjakota.go.id/a#b'] as $url){
            try{$guard->host($url,['jogjakota.go.id']);self::fail('Unexpected URL admission');}catch(\RuntimeException $e){self::assertStringContainsString('HOLD',$e->getMessage());}
        }
    }
}
