<?php
declare(strict_types=1);
use App\Services\Pi\Development\VisualDocumentEvidence;
use App\Services\Pi\Development\PlanningHeaderColumnEvidence;
// Optional isolated QA: borrow only Composer dependencies from an existing
// vendor tree. Resolve every App class from this candidate checkout, never
// from the owner application's classmap. No Laravel bootstrap or writes.
$qaAutoload=null;
if(isset($argv[1])&&str_starts_with($argv[1],'--qa-autoload=')){
    $qaAutoload=substr($argv[1],strlen('--qa-autoload='));
    array_splice($argv,1,1);$argc--;
}
if($qaAutoload===null)require dirname(__DIR__).'/laravel/vendor/autoload.php';
else{
    if(PHP_SAPI!=='cli'||!is_file($qaAutoload)||is_link($qaAutoload)
        ||basename($qaAutoload)!=='autoload.php'||basename(dirname($qaAutoload))!=='vendor')
        throw new RuntimeException('PI_RASTER_QA_AUTOLOAD_HOLD');
    require $qaAutoload;
    foreach(get_declared_classes() as $class)
        if(str_starts_with($class,'App\\'))throw new RuntimeException('PI_RASTER_QA_PRELOADED_APP_HOLD');
    $root=realpath(dirname(__DIR__).'/laravel/app');
    if($root===false)throw new RuntimeException('PI_RASTER_QA_CANDIDATE_ROOT_HOLD');
    spl_autoload_register(static function(string $class)use($root):void{
        if(!str_starts_with($class,'App\\'))return;
        $relative=substr($class,4);
        if(!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/D',$relative))
            throw new RuntimeException('PI_RASTER_QA_CLASS_SCOPE_HOLD');
        $file=$root.DIRECTORY_SEPARATOR.str_replace('\\',DIRECTORY_SEPARATOR,$relative).'.php';
        $real=realpath($file);
        if($real===false||is_link($file)||!str_starts_with($real,$root.DIRECTORY_SEPARATOR))
            throw new RuntimeException('PI_RASTER_QA_CANDIDATE_CLASS_HOLD');
        require $real;
    },true,true);
}
$originalView=end($argv)==='--original-cell-view';
$cellView=$originalView||end($argv)==='--cell-view';if($cellView){array_pop($argv);$argc--;}
if(!in_array($argc,[3,5],true))exit(2);
try{
    $s=new VisualDocumentEvidence;
    $page=$argc===5?filter_var($argv[3],FILTER_VALIDATE_INT):null;
    $pages=$argc===5?filter_var($argv[4],FILTER_VALIDATE_INT):null;
    if($page===false||$pages===false)throw new RuntimeException('PI_RASTER_SCOPE_HOLD');
    $i=$s->read($argv[1],$argv[2],$page,$pages,false,true,$cellView,$originalView?'ORIGINAL_GRAYSCALE':'GRID_CLEANED_DEFAULT');
    $r=$s->reconstructGrid($i);
    if($r['state']==='POSITION_CANDIDATE')$r['semantic']=(new PlanningHeaderColumnEvidence)->bindRasterTable($r,$i);
    if($cellView){
        // Retain complete original page inventory including held text, not only IDs.
        $r['whole_page_inventory']=$i;unset($r['whole_page_inventory']['cell_ocr_observation']);
        if($r['state']==='POSITION_CANDIDATE'){
            $base=$r;unset($base['semantic'],$base['whole_page_inventory']);
            $r['cell_view']=$s->cellOcrView($i,$base);
            if($r['cell_view']['state']==='ALTERNATE_CANDIDATES_ONLY')
                $r['target_pairs']=(new PlanningHeaderColumnEvidence)->bindTargetPairs($r['cell_view'],$base);
        }
    }
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
