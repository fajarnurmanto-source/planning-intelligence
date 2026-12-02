<?php
declare(strict_types=1);
if($argc!==3)exit(2);
function packages(string $path):array{
    $j=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    $out=[];
    foreach(['packages','packages-dev'] as $scope)foreach($j[$scope] as $p)$out[$p['name']]=[$scope,$p];
    return $out;
}
$a=packages($argv[1]);$b=packages($argv[2]);
$expected=['spatie/crawler'=>'9.4.3','spatie/robots-txt'=>'2.6.0','symfony/dom-crawler'=>'v8.1.10'];
foreach($a as $name=>$p)if(!isset($b[$name])||$b[$name]!==$p)throw new RuntimeException('EXISTING_PACKAGE_CHANGED: '.$name);
$added=array_diff_key($b,$a);
if(count($added)!==count($expected))throw new RuntimeException('UNEXPECTED_PACKAGE_COUNT');
foreach($expected as $name=>$version){
    if(($added[$name][1]['version']??null)!==$version||!in_array('MIT',$added[$name][1]['license']??[],true))throw new RuntimeException('PACKAGE_IDENTITY_HOLD: '.$name);
}
echo "PI_M01_LOCK_DELTA=PASS_3_ADDITIONS_0_EXISTING_CHANGES\n";
