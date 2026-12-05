<?php
declare(strict_types=1);
use App\Services\Pi\Development\VisualDocumentEvidence;
use App\Services\Pi\Development\DocumentEvidenceReplay;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
try{
    $s=new DocumentEvidenceReplay;
    if($argc===7&&$argv[1]==='capture'){
        $i=(new VisualDocumentEvidence)->read($argv[3],$argv[4],(int)$argv[5],(int)$argv[6],false,true,true);
        $r=$s->persist($argv[2],$argv[3],$i);
    }elseif($argc===5&&$argv[1]==='replay')$r=$s->replay($argv[2],$argv[3],$argv[4]);
    else exit(2);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
