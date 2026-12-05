<?php
declare(strict_types=1);
use App\Services\Pi\Development\PlanningHeaderColumnEvidence;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
try{
    $p=$argv[1];$sha=hash_file('sha256',$p);
    $r=(new PlanningHeaderColumnEvidence)->readStructuredTables('MEDAN-AMPLAS',$p,$sha,true);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
