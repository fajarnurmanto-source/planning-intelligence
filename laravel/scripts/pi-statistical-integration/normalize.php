<?php
function normalize(array $report,array $catalog):array {
 $out=[];$seen=[];
 foreach($report as $r){$id=$r['id'];if(!isset($catalog[$id])||isset($seen[$id]))throw new RuntimeException('Unknown or duplicate resource');$seen[$id]=true;
 [$year,$indicator,$header,$sha,$dataset]=$catalog[$id];
 if(strtoupper($r['sha256'])!==$sha||$r['state']!=='CANDIDATE_ONLY')throw new RuntimeException('Source identity HOLD');
 if(count($r['rows'])!==1)throw new RuntimeException('Sheet ambiguity');
 foreach($r['rows'] as $sheet=>$rows){
 if(count($rows)!==15||array_map(fn($c)=>$c['text'],$rows[1])!==['A'=>'Kode Kecamatan','B'=>'Kecamatan','C'=>$header])throw new RuntimeException('Schema HOLD');
 $codes=[];for($n=2;$n<=15;$n++){$cells=$rows[$n];foreach(['A','B','C'] as $col){if(!isset($cells[$col])||$cells[$col]['formula']!==false||empty($cells[$col]['locator']))throw new RuntimeException('Cell HOLD');}
 $code=$cells['A']['text'];$name=trim($cells['B']['text']);$value=$cells['C']['text'];
 if(!preg_match('/^3471(?:0[1-9]|1[0-4])$/D',$code)||isset($codes[$code])||$name===''||!preg_match('/^\d+$/D',$value))throw new RuntimeException('Observation HOLD');$codes[$code]=true;
 $out[]=['indicator'=>$indicator,'year'=>$year,'geography_code'=>$code,'geography_label'=>$name,'value_lexeme'=>$value,'unit_candidate'=>$indicator==='TPS'?'unit':'orang','definition_status'=>'UNVERIFIED','resource_id'=>$id,'dataset_id'=>$dataset,'sha256'=>$sha,'sheet'=>$sheet,'locator'=>$cells['C']['locator'],'identity_locators'=>[$cells['A']['locator'],$cells['B']['locator']],'state'=>'CANDIDATE_ONLY'];
 } }
 } if(count($out)!==56||count($seen)!==4)throw new RuntimeException('Incomplete dataset');return $out;
}
$catalog=[
'61e2ce72-8379-4463-a9b0-1d3430b0ee69'=>[2020,'TPS','TPS','B8F01336619DD6B82F6769AF7E4242B720A5C6CBD904AE9C539A9B17FEF82A38','0eeb976a-84dc-441d-a5cb-8b395f76a656'],
'b545b9ec-dc42-41f2-ab1f-a8b1124f5fe9'=>[2021,'TPS','TPS','749AC13CB7362C89E27954F3B5A7DC07BD7B8F712FEA060781AB7866EACB50AE','0eeb976a-84dc-441d-a5cb-8b395f76a656'],
'9bd84571-c86d-48e6-af97-285b03fbcb1c'=>[2020,'Jumlah Penduduk Miskin','Jumlah','821D9B809C2F9E03FCD92D18EDDA3E38678F0B6DB1BEAE694FFE346C771062B6','9d0ebd9e-3c72-48b7-b8a8-47e1131b1e75'],
'16290086-868a-4a9d-838b-21ffdd8e2b82'=>[2021,'Jumlah Penduduk Miskin','Jumlah','801EA44F34BF1FE08080CFA6C14BA65577517D48346D15BAA2D4C53B3177D199','9d0ebd9e-3c72-48b7-b8a8-47e1131b1e75']];
if(($argv[1]??'')==='--test'){ $r=[];foreach($catalog as $id=>$c){$rows=[];for($n=1;$n<=15;$n++){foreach(array_combine(['A','B','C'],$n===1?['Kode Kecamatan','Kecamatan',$c[2]]:[sprintf('3471%02d',$n-1),'Test','0']) as $k=>$v)$rows[$n][$k]=['text'=>$v,'formula'=>false,'locator'=>$k.$n];}$r[]=['id'=>$id,'sha256'=>$c[3],'state'=>'CANDIDATE_ONLY','rows'=>['Sheet1'=>$rows]];} $o=normalize($r,$catalog);if(count($o)!==56||$o[0]['value_lexeme']!=='0')exit(1);$r[0]['rows']['Sheet1'][2]['C']['text']='';try{normalize($r,$catalog);exit(1);}catch(RuntimeException $e){echo "FIXTURE_PASS\n";}exit;}
$dir=getenv('USERPROFILE').'/Downloads';$raw=file_get_contents($dir.'/PI_M10B_XLSX_Evidence.json');$r=json_decode(preg_replace('/^\xEF\xBB\xBF/','',$raw),true,512,JSON_THROW_ON_ERROR);
foreach($r as $x){$p=$dir.'/PI_SatuData_Discovery/Acquired/'.$x['id'].'.xlsx';if(strtoupper(hash_file('sha256',$p))!==strtoupper($x['sha256']))throw new RuntimeException('File hash mismatch');}
$o=normalize($r,$catalog);$path=$dir.'/PI_M10B_XLSX_Observations_'.date('Ymd_His').'.json';$data=json_encode(['evidence_sha256'=>hash('sha256',$raw),'numeric_admission'=>0,'observations'=>$o],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(file_put_contents($path,$data)!==strlen($data))throw new RuntimeException('Write failed');echo 'XLSX_OBSERVATIONS='.count($o)."\nXLSX_NORMALIZATION_SCOPED_PASS; NUMERIC_ADMISSION=0\nREPORT=$path\n";
