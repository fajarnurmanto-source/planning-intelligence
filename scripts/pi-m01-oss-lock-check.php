<?php
declare(strict_types=1);
if($argc!==3)exit(2);
function packages(string $path):array{
    $j=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    $out=[];
    foreach(['packages','packages-dev'] as $scope)foreach($j[$scope] as $p)$out[$p['name']]=[$scope,$p];
    return $out;
}
function canonical(mixed $v):mixed{
    if(!is_array($v))return $v;
    if(!array_is_list($v))ksort($v);
    return array_map('canonical',$v);
}
$a=packages($argv[1]);$b=packages($argv[2]);
$expected=['spatie/crawler'=>'9.4.3','spatie/robots-txt'=>'2.6.0','symfony/dom-crawler'=>'v8.1.10'];
foreach($a as $name=>$p){
    if(!isset($b[$name])||$p[0]!==$b[$name][0])throw new RuntimeException('EXISTING_PACKAGE_SCOPE_CHANGED: '.$name);
    foreach(['version','source','dist','require','require-dev','conflict','replace','provide','autoload','autoload-dev','bin','type','extra','license'] as $field){
        if(canonical($p[1][$field]??null)!==canonical($b[$name][1][$field]??null))throw new RuntimeException('EXISTING_PACKAGE_IDENTITY_CHANGED: '.$name.':'.$field);
    }
    // Original full package records will be retained, even if Composer normalizes metadata.
    if(canonical($p[1])!==canonical($b[$name][1]))echo 'PI_M01_EXISTING_METADATA_DIFF='.$name.PHP_EOL;
}
$added=array_diff_key($b,$a);
if(count($added)!==count($expected))throw new RuntimeException('UNEXPECTED_PACKAGE_COUNT');
foreach($expected as $name=>$version){
    if(($added[$name][1]['version']??null)!==$version||$added[$name][0]!=='packages'||!in_array('MIT',$added[$name][1]['license']??[],true))throw new RuntimeException('PACKAGE_IDENTITY_HOLD: '.$name);
}
$lock=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
echo 'PI_M01_LOCK_CONTENT_HASH='.$lock['content-hash'].PHP_EOL;
foreach($added as $p)echo 'PI_M01_LOCK_ADD='.base64_encode(json_encode($p[1],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)).PHP_EOL;
echo "PI_M01_LOCK_DELTA=PASS_3_ADDITIONS_0_EXISTING_IDENTITY_CHANGES\n";
