<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class UnifiedPdfResourceAdvisoryTest extends TestCase
{
    use LazilyRefreshDatabase;
    public function test_actual_resource_probe_is_advisory_only():void
    {
        $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'analyst']));
        $previous=getenv('PI_UNIFIED_PDF');$python=getenv('PI_UNIFIED_PYTHON');
        try{
            putenv('PI_UNIFIED_PDF=true');
            $r=$this->getJson('/api/document-evidence/resources')->assertOk()->assertJsonPath('advisory_only',true);
            $data=$r->json();self::assertContains($data['state'],['LOW','AVAILABLE']);
            self::assertIsInt($data['available_bytes']);self::assertGreaterThanOrEqual(0,$data['available_bytes']);
            self::assertSame($data['available_bytes']<4*1024**3?'LOW':'AVAILABLE',$data['state']);
            putenv('PI_UNIFIED_PYTHON=__pi_missing_interpreter_for_test__');
            $this->getJson('/api/document-evidence/resources')->assertOk()->assertExactJson(['state'=>'UNKNOWN','available_bytes'=>null,'advisory_only'=>true]);
            putenv('PI_UNIFIED_PDF=false');
            $this->getJson('/api/document-evidence/resources')->assertOk()->assertExactJson(['state'=>'NOT_ENABLED','available_bytes'=>null,'advisory_only'=>true]);
        }finally{
            $previous===false?putenv('PI_UNIFIED_PDF'):putenv('PI_UNIFIED_PDF='.$previous);
            $python===false?putenv('PI_UNIFIED_PYTHON'):putenv('PI_UNIFIED_PYTHON='.$python);
        }
    }
}
