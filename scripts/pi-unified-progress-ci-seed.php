<?php
declare(strict_types=1);
require __DIR__.'/pi-unified-inventory-ci-seed.php';
// The UI should present committed progress, not guessed engine progress.
// Synthetic checkpoint data for this browser-only test; actual inference
// and worker restart independently passed in the real PDF workflow.
$dir=$root.'/.pdf-job-'.$b['job_id'];
foreach([1,9] as $start){
    $nums=range($start,min($start+7,9));$pages=[];
    foreach($nums as $n)$pages[]=['page'=>$n,'engine'=>'mineru','blocks'=>[
        ['kind'=>'text','bbox'=>[0,0,10,10],'coordinate_space'=>'NORMALIZED_PAGE','text'=>'Synthetic UI checkpoint '.$n]
    ]];
    $obs=['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>9,'selected_pages'=>$nums,
        'pages'=>$pages,'engines'=>['mineru'=>'4.3.0'],'resource_advisories'=>[]];
    file_put_contents($dir.'/batch-'.$start.'.json',json_encode($obs,JSON_THROW_ON_ERROR));
}
// QA-B is fully extracted and waiting for consolidation. QA-A is partial.
copy($dir.'/batch-1.json',$root.'/.pdf-job-'.$a['job_id'].'/batch-1.json');
// Explicit disposable low-memory observation for the browser contract only.
$partial=$root.'/.pdf-job-'.$a['job_id'];
file_put_contents($partial.'/worker-activity.json',json_encode([
    'phase'=>'EXTRACTING','engine'=>'mineru','pages'=>[8,9],
    'observed_at'=>gmdate('c'),'available_ram_bytes'=>2147483648,'resource_state'=>'LOW'
],JSON_THROW_ON_ERROR));
file_put_contents($temp.'/pi-progress-low-ram-job-path.txt',$partial);
echo "PI_PROGRESS_FIXTURE=8/9,9/9\n";
