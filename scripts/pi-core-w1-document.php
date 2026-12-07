<?php
declare(strict_types=1);

use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\DocumentEvidenceBenchmark;

// Explicit offline, local document and owner-observed pin only.
// Usage: php scripts/pi-core-w1-document.php DOCUMENT_ID FILE SHA256 [PDF_PAGE_COUNT_OR_DASH] [REFERENCE_JSON]
try{
    $internal=end($argv)==='--internal-references';if($internal){array_pop($argv);$argc--;}
    if(PHP_SAPI!=='cli'||$argc<4||$argc>6){throw new RuntimeException('PI_CORE_W1_ARGUMENT_HOLD');}
    $root=dirname(__DIR__);
    require $root.'/laravel/vendor/autoload.php';
    $pageCount=null;
    if(strtolower(pathinfo($argv[2],PATHINFO_EXTENSION))==='pdf'){
        if(!isset($argv[4])||!preg_match('/\A[1-9][0-9]{0,4}\z/D',$argv[4])||(int)$argv[4]>10000){
            throw new RuntimeException('PI_CORE_W1_INDEPENDENT_PDF_PAGE_COUNT_REQUIRED');
        }
        $pageCount=(int)$argv[4];
    }elseif(isset($argv[4])&&$argv[4]!=='-'){throw new RuntimeException('PI_CORE_W1_ARGUMENT_HOLD');}
    // Freeze and hash reference before invoking prediction; no reference generated from predictions.
    $reference=null;$referenceSha=null;
    if(isset($argv[5])){
        if(!is_file($argv[5])||is_link($argv[5])||filesize($argv[5])>10_000_000){
            throw new RuntimeException('PI_CORE_W1_REFERENCE_FILE_HOLD');
        }
        $raw=file_get_contents($argv[5]);
        $reference=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($reference)){throw new RuntimeException('PI_CORE_W1_REFERENCE_FILE_HOLD');}
        $referenceSha=strtoupper(hash('sha256',$raw));
    }
    $catalogue=(new DocumentEvidenceCatalogue)->read($argv[1],$argv[2],$argv[3],$pageCount);
    $result=['catalogue'=>$catalogue,'network_requests'=>0,'production_admission'=>'DENIED'];
    if($internal)$result['internal_table_references']=(new \App\Services\Pi\Development\PlanningNarrativeStructure)->tableReferences($catalogue);
    if($reference!==null){
        $result['benchmark']=(new DocumentEvidenceBenchmark)->evaluate($catalogue,$reference);
        $result['reference_receipt_sha256']=$referenceSha;
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}catch(Throwable $e){
    $code=$e->getMessage();
    fwrite(STDERR,(preg_match('/\API_[A-Z0-9_]+\z/D',$code)?$code:'PI_CORE_W1_EXECUTION_HOLD').PHP_EOL);
    exit(2);
}
