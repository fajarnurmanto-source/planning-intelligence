<?php
declare(strict_types=1);
namespace App\Jobs\Pi;

use App\Services\Pi\Discovery\PublicationDiscoveryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class DiscoverOfficialPublications implements ShouldQueue
{
    use Queueable;
    public int $tries=3;
    public int $timeout=580;
    public bool $failOnTimeout=true;
    public function __construct(public readonly string $seedId,public readonly int $budget=4){}
    public function backoff():array{return [60,300];}
    public function middleware():array{return [(new WithoutOverlapping('pi-discovery:'.$this->seedId))->releaseAfter(60)->expireAfter(600)];}
    public function handle(PublicationDiscoveryService $service):void
    {
        if(!config('pi_discovery.enabled',false)||!config('pi_discovery.scheduled',false))return;
        $service->run($this->seedId,(bool)config('pi_discovery.scheduled_quarantine',false),$this->budget);
    }
}
