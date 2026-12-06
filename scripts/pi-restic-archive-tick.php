<?php
/** Provider CLI only: run with the existing PI scheduler service identity.
 * No HTTP route, tenant-supplied path, secrets, automatic activation or DB change.
 * Existing archive writer lock serializes the snapshot with product writes.
 */
declare(strict_types=1);
use App\Services\Pi\Development\DocumentEvidenceReplay;
use Symfony\Component\Process\Process;

if(PHP_SAPI!=='cli'||PHP_OS_FAMILY!=='Windows'||$argc!==1){
    fwrite(STDERR,"PI_RESTIC_PROVIDER_CLI_SCOPE_HOLD\n");exit(3);
}
try{
    $root='D:/Research/PlanningIntelligence/planning-intelligence-v0.0-starter/planning-intelligence-v0.0/laravel';
    $ops='D:/Research/PlanningIntelligence/PI_OPERATIONS';
    $script=$ops.'/pi-restic-operations.ps1';
    // Explicit administrator-installed script pin outside the web/runtime root.
    $policyPath=$ops.'/restic-provider-policy.json';
    if(!is_file($policyPath)||is_link($policyPath)||filesize($policyPath)>16384)
        throw new RuntimeException('PI_RESTIC_PROVIDER_POLICY_HOLD');
    $policy=json_decode(file_get_contents($policyPath),true,16,JSON_THROW_ON_ERROR);
    if(($policy['enabled']??null)!==true||!is_string($policy['script_sha256']??null)
        ||!preg_match('/\A[A-F0-9]{64}\z/D',$policy['script_sha256'])
        ||!is_file($script)||is_link($script)||strtoupper(hash_file('sha256',$script))!==$policy['script_sha256'])
        throw new RuntimeException('PI_RESTIC_PROVIDER_POLICY_HOLD');
    require $root.'/vendor/autoload.php';
    $app=require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if(config('pi.document_evidence.enabled',false)!==true)
        throw new RuntimeException('PI_RESTIC_ARCHIVE_DISABLED_HOLD');
    $tenant=config('pi.document_evidence.qualification_tenant');
    if(!is_string($tenant)||$tenant===''||($policy['tenant_sha256']??null)!==hash('sha256',$tenant))
        throw new RuntimeException('PI_RESTIC_TENANT_POLICY_HOLD');
    $limit=filter_var(config('pi.document_evidence.archive_quota_bytes'),FILTER_VALIDATE_INT);
    $warning=filter_var(config('pi.document_evidence.warning_percent'),FILTER_VALIDATE_INT);
    if(!$limit||!$warning)throw new RuntimeException('PI_RESTIC_CAPACITY_POLICY_HOLD');
    $service=app(DocumentEvidenceReplay::class);
    $archive=$service->tenantArchiveRoot($tenant,false,false);
    $ps=getenv('SystemRoot').'/System32/WindowsPowerShell/v1.0/powershell.exe';
    if(!is_file($ps))throw new RuntimeException('PI_RESTIC_POWERSHELL_HOLD');
    $result=$service->withArchiveCapacity($archive,$limit,$warning,0,
        static function(callable $reserve)use($ps,$script,$archive):array{
            $process=new Process([$ps,'-NoProfile','-NonInteractive','-File',$script,'-Mode','BackupTenant','-TenantRoot',$archive]);
            $process->setTimeout(3600);
            $process->run();
            if(!$process->isSuccessful()||strlen($process->getOutput())>65536)
                throw new RuntimeException('PI_RESTIC_TENANT_BACKUP_HOLD');
            $receipt=json_decode($process->getOutput(),true,16,JSON_THROW_ON_ERROR);
            if(($receipt['state']??null)!=='TENANT_ARCHIVE_SNAPSHOT_OBSERVED')
                throw new RuntimeException('PI_RESTIC_TENANT_BACKUP_HOLD');
            return ['state'=>'TENANT_ARCHIVE_SNAPSHOT_OBSERVED','receipt'=>$receipt];
        });
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),PHP_EOL;
}catch(Throwable $e){
    $reason=$e->getMessage();
    echo json_encode(['state'=>'HOLD','reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$reason)?$reason:'PI_RESTIC_PROVIDER_BACKUP_HOLD',
        'production_admission'=>'DENIED'],JSON_THROW_ON_ERROR),PHP_EOL;
    exit(3);
}
