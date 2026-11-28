<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IntegratedRouteRateLimitTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_catalogue_reads_do_not_spend_annex_budget_and_each_limit_is_still_enforced():void
    {
        Http::preventStrayRequests();
        config(['pi.native_annex.enabled'=>false]);
        $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        for($i=0;$i<7;$i++)$this->getJson('/api/qa-superior-r100/official-sources')->assertOk();
        for($i=0;$i<3;$i++)$this->getJson('/api/qa-superior-r106/annex-fiscal-review')
            ->assertStatus(503)->assertJsonPath('code','R106_LOCAL_VERIFIED_PDF_OR_TEXT_LAYER_UNAVAILABLE');
        $this->getJson('/api/qa-superior-r106/annex-fiscal-review')->assertStatus(429)->assertHeader('Retry-After');
        $this->getJson('/api/qa-superior-r100/official-sources')->assertOk();
        $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
        $this->getJson('/api/qa-superior-r106/annex-fiscal-review')->assertStatus(503);
        Http::assertNothingSent();
    }
}
