<?php
declare(strict_types=1);
namespace App\Services\PlanningIntelligence;

use PDO;
use RuntimeException;

/** PI is a single-institution deployment: an entire legacy database and file root must have one verified owner. */
final class LegacyTenantBinding
{
    public static function allows(mixed $tenant, mixed $configured): bool
    {
        return is_string($tenant) && is_string($configured)
            && trim($tenant) !== '' && hash_equals($configured, $tenant);
    }

    public static function canonicalRoot(mixed $root): string
    {
        if (!is_string($root) || trim($root) === '' || !is_dir($root) || ($real=realpath($root))===false) {
            throw new RuntimeException('Legacy data root HOLD',503);
        }
        $real=rtrim(str_replace('\\','/',$real),'/');
        return PHP_OS_FAMILY==='Windows' ? strtolower($real) : $real;
    }

    public static function assertRecord(array $records, string $tenant, string $root): void
    {
        if (count($records)!==1 || !self::allows($records[0]['tenant_id']??null,$tenant)
            || !is_string($records[0]['data_root']??null)
            || !hash_equals($root,$records[0]['data_root'])) {
            throw new RuntimeException('Legacy database ownership HOLD',503);
        }
    }

    public static function assertBound(PDO $pdo, string $tenant, mixed $root): void
    {
        // No automatic claim of historical records; the owner marker is only set during verified import.
        try {
            $rows=$pdo->query('SELECT tenant_id, data_root FROM pi_legacy_tenant_binding LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            throw new RuntimeException('Legacy database ownership HOLD',503,$e);
        }
        self::assertRecord($rows,$tenant,self::canonicalRoot($root));
    }
}
