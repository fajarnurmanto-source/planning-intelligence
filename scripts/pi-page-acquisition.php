<?php
declare(strict_types=1);
use App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
if($argc<7||$argc>8){
    fwrite(STDERR,"Usage: php scripts/pi-page-acquisition.php <pdf> <sha256> <pages> <first> <last> <ocr-budget> [visual-page-list]\n");exit(2);
}
try{
    $numbers=[];
    for($i=3;$i<=6;$i++){
        $n=filter_var($argv[$i],FILTER_VALIDATE_INT);if($n===false)throw new RuntimeException('PI_PAGE_CLI_SCOPE_HOLD');$numbers[]=$n;
    }
    [$pages,$first,$last,$budget]=$numbers;$additional=[];
    if($argc===8&&$argv[7]!=='')foreach(explode(',',$argv[7]) as $v){
        $n=filter_var($v,FILTER_VALIDATE_INT);if($n===false)throw new RuntimeException('PI_PAGE_CLI_SCOPE_HOLD');$additional[]=$n;
    }
    $count=0;
    foreach((new UniversalNativeDocumentAcquisition)->pdfPages('PDF-WINDOW',$argv[1],$argv[2],$pages,$first,$last,$budget,$additional) as $page){
        if($page['page']!==$first+$count++)throw new RuntimeException('PI_PAGE_CLI_SEQUENCE_HOLD');
        echo json_encode($page,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
    }
    if($count!==$last-$first+1)throw new RuntimeException('PI_PAGE_CLI_DENOMINATOR_HOLD');
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
