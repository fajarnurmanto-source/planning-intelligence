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
}
