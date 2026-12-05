<?php
declare(strict_types=1);
// Existing archive engine, read-only operator observation. No Laravel bootstrap,
// storage creation, database access, network, or write admission.
use App\Services\Pi\Development\DocumentEvidenceReplay;
if($argc!==4){
    fwrite(STDERR,"Usage: php scripts/pi-archive-capacity-readonly.php <existing-tenant-root> <quota-bytes> <warning-percent>\n");
    exit(2);
}
try{
    $root=$argv[1];$limit=filter_var($argv[2],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $warning=filter_var($argv[3],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
    if($limit===false||$warning===false||!is_dir($root)||is_link($root))
        throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_OR_ROOT_HOLD');
    $canonical=realpath($root);
    $normalize=static function(string $p):string{
        $p=rtrim(str_replace('\\','/',$p),'/');
        return DIRECTORY_SEPARATOR==='\\'?strtolower($p):$p;
    };
    // Explicit existing absolute root only; do not resolve aliases/junctions.
    if($canonical===false||$normalize($canonical)!==$normalize($root))
        throw new RuntimeException('PI_ARCHIVE_CAPACITY_ROOT_HOLD');
    require dirname(__DIR__).'/laravel/vendor/autoload.php';
    $r=(new DocumentEvidenceReplay)->archiveCapacityStatus($canonical,$limit,$warning);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit($r['state']==='OVER_LIMIT_REVIEW_REQUIRED'?3:0);
}catch(Throwable $e){
    $code=$e->getMessage();
    fwrite(STDERR,(preg_match('/\API_ARCHIVE_[A-Z0-9_]+_HOLD\z/D',$code)?$code:'PI_ARCHIVE_CAPACITY_OBSERVATION_HOLD').PHP_EOL);
    exit(2);
}
