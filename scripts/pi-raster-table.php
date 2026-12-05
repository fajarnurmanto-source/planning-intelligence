<?php
declare(strict_types=1);
use App\Services\Pi\Development\VisualDocumentEvidence;
use App\Services\Pi\Development\PlanningHeaderColumnEvidence;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
if(!in_array($argc,[3,5],true))exit(2);
try{
    $s=new VisualDocumentEvidence;
    $page=$argc===5?filter_var($argv[3],FILTER_VALIDATE_INT):null;
    $pages=$argc===5?filter_var($argv[4],FILTER_VALIDATE_INT):null;
    if($page===false||$pages===false)throw new RuntimeException('PI_RASTER_SCOPE_HOLD');
    $i=$s->read($argv[1],$argv[2],$page,$pages,false,true);
    $r=$s->reconstructGrid($i);
    if($r['state']==='POSITION_CANDIDATE')$r['semantic']=(new PlanningHeaderColumnEvidence)->bindRasterTable($r,$i);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
