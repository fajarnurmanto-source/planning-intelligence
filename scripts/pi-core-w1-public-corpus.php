<?php
declare(strict_types=1);

use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use Symfony\Component\Process\Process;

// Disposable offline-after-acquisition benchmark. No persistence or redistribution of source contents.
if(PHP_SAPI!=='cli'||!in_array($argc,[2,3],true)||!is_dir($argv[1])||is_link($argv[1])){exit(2);}
$root=dirname(__DIR__);
require $root.'/laravel/vendor/autoload.php';
$manifest=file_get_contents($root.'/laravel/resources/pi/core-w1-public-corpus.json');
$queue=json_decode($manifest,true,32,JSON_THROW_ON_ERROR);
if(($queue['schema']??null)!=='PI_CORE_W1_PUBLIC_CORPUS_V1'){exit(2);}
$scope=$argv[2]??'all';
if(!in_array($scope,['all','office-html'],true))exit(2);
if($scope==='office-html')$queue['documents']=array_values(array_filter($queue['documents'],static fn($d)=>$d['format']!=='pdf'));
$results=[];$formats=[];$acquired=0;$parsed=0;$scored=0;$independent=0;$htmlMatched=0;
foreach($queue['documents'] as $doc){
    $id=$doc['id'];$format=$doc['format'];$url=$doc['url'];
    $file=$argv[1].DIRECTORY_SEPARATOR.$id.'.'.$format;
    $result=['document_id'=>$id,'format'=>$format,'source_url'=>$url,'publisher'=>$doc['publisher'],
        'rights'=>$doc['rights'],'acquisition'=>'HOLD','extraction'=>'NOT_RUN','benchmark'=>'NOT_RUN'];
    try{
        if(!preg_match('/\A[A-Z0-9-]+\z/D',$id)||!in_array($format,['pdf','docx','xlsx','html'],true)
            ||!in_array(parse_url($url,PHP_URL_HOST),['dinsosnakertrans.jogjakota.go.id','data.beraukab.go.id','disperindag.bengkuluprov.go.id','data.kaltimprov.go.id'],true)
            ||parse_url($url,PHP_URL_SCHEME)!=='https'||parse_url($url,PHP_URL_USER)!==null
            ||file_exists($file)||is_link($file)){throw new RuntimeException('PI_CORE_W1_ACQUISITION_GUARD_HOLD');}
        // No redirects, no cookies, no credentials, no authentication bypass.
        $p=new Process(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10',
            '--max-time','40','--max-filesize','83886080','--output',$file,'--write-out','%{http_code}',$url]);
        $p->setTimeout(50);$p->run();
        $result['curl_exit']=$p->getExitCode();$result['http_code']=trim($p->getOutput());
        if(!$p->isSuccessful()||$result['http_code']!=='200'||!is_file($file)||filesize($file)<128||filesize($file)>83886080){
            throw new RuntimeException('PI_CORE_W1_SOURCE_DOWNLOAD_HOLD');
        }
        $fp=fopen($file,'rb');$magic=fread($fp,8);fclose($fp);
        if(($format==='pdf'&&!str_starts_with($magic,'%PDF-'))||(in_array($format,['docx','xlsx'],true)&&!str_starts_with($magic,"PK\x03\x04"))){
            throw new RuntimeException('PI_CORE_W1_SOURCE_MAGIC_HOLD');
        }
        $sha=strtoupper(hash_file('sha256',$file));$result['sha256']=$sha;
        $result['bytes']=filesize($file);$result['acquisition']='OBSERVED_BYTES_NOT_AUTHENTICATED';$acquired++;
        $pages=null;
        if($format==='pdf'){
            $p=new Process(['pdfinfo',$file]);$p->setTimeout(20);$p->run();
            if(!$p->isSuccessful()||!preg_match('/^Pages:\h+(\d+)\h*$/m',$p->getOutput(),$m)){
                throw new RuntimeException('PI_CORE_W1_PDFINFO_HOLD');
            }
            $pages=(int)$m[1];$result['physical_pages']=$pages;
            if($pages!==$doc['expected_pages']){throw new RuntimeException('PI_CORE_W1_PDF_REFERENCE_VERSION_HOLD');}
        }
        if($format==='html'){
            $table=(new \App\Services\Pi\Development\UniversalStructuredAcquisition)->acquire($id,$file,$sha);
            if($table['state']!=='CANDIDATE_ONLY')throw new RuntimeException('PI_CORE_W1_HTML_STRUCTURE_HOLD');
            $result['extraction']='CANDIDATE_CATALOGUE_GENERATED';$result['fragments']=count($table['records']);
            $result['coverage']=$table['coverage'];$parsed++;$formats[$format]=true;
            $pairs=[];foreach($table['records'] as $rec)$pairs[$rec['metadata']['table_locator'].':'.$rec['metadata']['row']][$rec['metadata']['column_start']]=trim($rec['text']);
            $match=false;
            foreach($pairs as $row)if(in_array($doc['html_reference']['label'],$row,true)&&in_array($doc['html_reference']['value'],$row,true))$match=true;
            $result['benchmark']=$match?'SELECTED_PUBLIC_HTML_ROW_MATCH':'SELECTED_PUBLIC_HTML_ROW_HOLD';
            if($match){$scored++;$htmlMatched++;}
            $results[]=$result;echo 'PI_CORE_W1_DOCUMENT='.json_encode($result,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
            continue;
        }
        $reference=null;
        if(in_array($format,['docx','xlsx'],true)){
            $p=new Process(['python3',$root.'/scripts/pi-office-independent-reference.py',$file]);$p->setTimeout(45);
            $p->run();
            if(!$p->isSuccessful()||strlen($p->getOutput())>16000000)throw new RuntimeException('PI_CORE_W1_INDEPENDENT_REFERENCE_HOLD');
            $reference=json_decode($p->getOutput(),true,32,JSON_THROW_ON_ERROR);
            if($reference['sha256']!==$sha)throw new RuntimeException('PI_CORE_W1_REFERENCE_SHA_HOLD');
        }
        $catalogue=(new DocumentEvidenceCatalogue)->read($id,$file,$sha,$pages);
        $result['extraction']='CANDIDATE_CATALOGUE_GENERATED';$result['fragments']=$catalogue['fragment_count'];
        $result['coverage']=$catalogue['coverage'];$parsed++;$formats[$format]=true;
        if($reference!==null){
            $expected=$reference['records'];$actual=[];
            foreach($catalogue['records'] as $rec)$actual[$rec['locator']]=$rec['text_sha256'];
            ksort($expected,SORT_STRING);ksort($actual,SORT_STRING);
            $mergeMatch=true;
            if($format==='xlsx'){
                $ranges=[];foreach($catalogue['coverage']['sheets'] as $name=>$sheet)$ranges[$name]=array_column($sheet['merged_ranges'],'range');
                $mergeMatch=$ranges===$reference['merged_ranges'];
            }
            $result['independent_reference']=['expected'=>count($expected),'actual'=>count($actual),'exact'=>count(array_intersect_assoc($expected,$actual)),
                'missing'=>count(array_diff_key($expected,$actual)),'extra'=>count(array_diff_key($actual,$expected)),'merge_ranges_match'=>$mergeMatch];
            $match=$expected===$actual&&$mergeMatch;
            $result['benchmark']=$match?'INDEPENDENT_XML_EXACT_SUPPORTED_SCOPE_MATCH':'INDEPENDENT_XML_SCOPE_MISMATCH_HOLD';
            $result['reference_limit']='INDEPENDENT_PARSER_CONSISTENCY_NOT_SEMANTIC_GOLD';
            if($match){$scored++;$independent++;}
        }elseif(isset($doc['reference'])){
            // Reference prepared from official visual preview before candidate execution.
            // No byte-pinned visual reference is available: version match remains provisional.
            $checks=[];$positive=0;$hit=0;$negative=0;$false=0;
            foreach($doc['reference']['checks'] as $check){
                $matched=false;
                foreach($catalogue['records'] as $record){
                    if(!str_starts_with($record['locator'],'pdf#page='.$check['page'].'/line=')){continue;}
                    $norm=static fn(string $t):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$t)),'UTF-8');
                    if(str_contains($norm($record['text']),$norm($check['phrase']))){$matched=true;break;}
                }
                if($check['present']){$positive++;if($matched)$hit++;}
                else{$negative++;if($matched)$false++;}
                $checks[]=['page'=>$check['page'],'phrase'=>$check['phrase'],'expected'=>$check['present'],'matched'=>$matched];
            }
            $result['benchmark']='PROVISIONAL_VISUAL_PHRASE_RETRIEVAL_NOT_BYTE_BOUND_GOLD';
            $result['benchmark_scope']=$doc['reference']['scope'];
            $result['positive_checks']=$positive;$result['positive_hits']=$hit;
            $result['negative_checks']=$negative;$result['negative_false_hits']=$false;
            $result['checks']=$checks;$scored++;
        }else{$result['benchmark']='HOLD_INDEPENDENT_REFERENCE_REQUIRED';}
    }catch(Throwable $e){
        $code=$e->getMessage();$result['hold']=preg_match('/\API_[A-Z0-9_]+\z/D',$code)?$code:'PI_CORE_W1_EXECUTION_HOLD';
    }
    // No source bytes or extracted text in public logs. Only observed source metadata and benchmark outcomes.
    $results[]=$result;
    echo 'PI_CORE_W1_DOCUMENT='.json_encode($result,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
}
echo 'PI_CORE_W1_PUBLIC_CORPUS='.json_encode(['schema'=>'PI_CORE_W1_PUBLIC_CORPUS_RECEIPT_V1',
    'manifest_sha256'=>strtoupper(hash('sha256',$manifest)),'expected_documents'=>count($queue['documents']),
    'acquired'=>$acquired,'parsed'=>$parsed,'formats'=>array_keys($formats),'provisional_benchmarks'=>$scored,
    'independent_byte_bound_benchmarks'=>$independent,'semantic_gold_benchmarks'=>0,'html_selected_matches'=>$htmlMatched,'source_rights_admission'=>'NOT_ASSESSED','production_admission'=>'DENIED',
    'results'=>$results],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
exit($parsed===count($queue['documents'])&&($scope==='office-html'?($independent===2&&$htmlMatched===1):$scored>0)?0:1);
