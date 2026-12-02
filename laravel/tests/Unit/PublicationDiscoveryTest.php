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
    public function testOutgoingUrlPolicy():void
    {
        $guard=new SecurePublicationHttp;
        self::assertSame('jogjakota.go.id',$guard->host('https://jogjakota.go.id/ipkd',['jogjakota.go.id']));
        foreach(['http://jogjakota.go.id/ipkd','https://jogjakota.go.id.evil.example/a','https://jogjakota.go.id@evil.example/a','https://127.0.0.1/a','https://jogjakota.go.id:444/a','https://jogjakota.go.id/a#b'] as $url){
            try{$guard->host($url,['jogjakota.go.id']);self::fail('Unexpected URL admission');}catch(\RuntimeException $e){self::assertStringContainsString('HOLD',$e->getMessage());}
        }
    }
}
