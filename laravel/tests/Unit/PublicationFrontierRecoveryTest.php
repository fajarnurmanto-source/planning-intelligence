<?php
declare(strict_types=1);
namespace Tests\Unit;
use App\Services\Pi\Discovery\PublicationFrontier;
use PHPUnit\Framework\TestCase;
final class PublicationFrontierRecoveryTest extends TestCase
{
    public function testPendingAcquisitionPrecedesDueRefresh():void
    {
        $frontier=new PublicationFrontier;
        $state=['items'=>[]];
        $frontier->enqueue($state,'DOCUMENT','https://example.org/old.pdf');
        $old=array_key_first($state['items']);
        $frontier->complete($state,$old,['sha256'=>str_repeat('a',64)],100);
        $frontier->enqueue($state,'DOCUMENT','https://example.org/new.pdf');
        $new=array_key_last($state['items']);
        self::assertSame([$new,$old],array_keys($frontier->due($state,'DOCUMENT',2,700000)));
        self::assertSame([$new],array_keys($frontier->due($state,'DOCUMENT',1,700000)));
    }
    public function testResolvedPdfPrecedesUnprocessedLandingPages():void
    {
        $f=new PublicationFrontier;$s=['items'=>[]];
        $f->enqueue($s,'DOCUMENT','https://example.org/detail.html');
        $f->enqueue($s,'DOCUMENT','https://example.org/direct.pdf',['parent_url'=>'https://example.org/detail.html','landing_page_sha256'=>str_repeat('a',64)],1);
        self::assertSame('https://example.org/direct.pdf',array_values($f->due($s,'DOCUMENT',1,100))[0]['url']);
    }
    public function testCatalogueObservationDoesNotGrowOccurrenceProvenance():void
    {
        $f=new PublicationFrontier;$s=['items'=>[]];$url='https://example.org/a.pdf';
        $p=['index_url'=>'https://example.org/index','label'=>'APBD','url'=>$url,'index_year'=>2025,'index_sha256'=>str_repeat('a',64),'catalogue_receipt_path'=>'pi/discovery/index/first.json'];
        $f->enqueue($s,'DOCUMENT',$url,$p);
        $p['index_sha256']=str_repeat('b',64);$p['catalogue_receipt_path']='pi/discovery/index/second.json';
        $f->enqueue($s,'DOCUMENT',$url,$p);
        $item=array_values($s['items'])[0];self::assertCount(1,$item['provenance']);
        $v=array_values($item['provenance'])[0];
        self::assertSame('pi/discovery/index/first.json',$v['first_catalogue_receipt_path']);
        self::assertSame('pi/discovery/index/second.json',$v['catalogue_receipt_path']);
        $p['index_url']='https://example.org/other-index';$f->enqueue($s,'DOCUMENT',$url,$p);
        self::assertCount(2,array_values($s['items'])[0]['provenance']);
    }
    public function testFailedRefreshPreservesPriorIdentity():void
    {
        $frontier=new PublicationFrontier;
        $state=['items'=>[]];
        $frontier->enqueue($state,'DOCUMENT','https://example.org/a.pdf',['source'=>'index']);
        $key=array_key_first($state['items']);
        $success=['sha256'=>str_repeat('a',64),'state'=>'DOCUMENT_HASH_VERIFIED_QUARANTINE'];
        $frontier->complete($state,$key,$success,100);
        $frontier->fail($state,$key,'TRANSFER_TIMEOUT',200);
        self::assertSame($success,$state['items'][$key]['last_success']);
        self::assertSame('TRANSFER_TIMEOUT',$state['items'][$key]['last_result']['reason']);
        self::assertSame('RETRY',$state['items'][$key]['status']);
        self::assertSame([], $frontier->due($state,'DOCUMENT',1,201));
        self::assertArrayHasKey($key,$frontier->due($state,'DOCUMENT',1,321));
    }

    public function testChildIndexRefreshReplacesOccurrenceWithoutGrowingLineage():void
    {
        $f=new PublicationFrontier;$s=['items'=>[]];$url='https://example.org/ipkd/2026/';
        $p=['found_on'=>'https://example.org/ipkd/','index_sha256'=>str_repeat('a',64),'parent_index_receipt_path'=>'first'];
        $f->enqueue($s,'INDEX',$url,$p,1);
        $p['index_sha256']=str_repeat('b',64);$p['parent_index_receipt_path']='second';
        $f->enqueue($s,'INDEX',$url,$p,1);
        $item=array_values($s['items'])[0];self::assertCount(1,$item['provenance']);
        self::assertSame('second',array_values($item['provenance'])[0]['parent_index_receipt_path']);
    }
}
