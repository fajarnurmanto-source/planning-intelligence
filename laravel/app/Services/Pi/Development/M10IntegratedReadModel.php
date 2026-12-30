<?php
namespace App\Services\Pi\Development;
final class M10IntegratedReadModel {
 public function __construct(private array $data) {}
 public static function load(string $path): self { return new self(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR)); }
 public function query(string $region,int $year): array {
  if (!preg_match('/^[0-9]{4}$/D',$region)||$year<1900||$year>2100) throw new \InvalidArgumentException('Invalid region/year');
  $d=$this->data; $local=$region==='3471'; $filter=fn($r)=>$r['key'][0]===$region && (int)$r['key'][1]===$year;
  return ['region'=>$region,'year'=>$year,'scope'=>'EXPLORATORY_READ_ONLY','statistics'=>array_values(array_filter($d['statistics'],$filter)), 'trends'=>array_values(array_filter($d['trends'],fn($r)=>(string)$r['key'][2]===$region && in_array($year,$r['years'],true))), 'forecast_evidence'=>array_values(array_filter($d['forecasts'],fn($r)=>(string)$r['key'][2]===$region && max($r['years'])===$year)), 'spatial_context'=>array_values(array_filter($d['spatial'],fn($r)=>(int)$r['series'][0]===$year)), 'evaluation'=>$local?array_values(array_filter($d['evaluation'],fn($r)=>(int)$r['year']===$year)):[], 'problems'=>$local?array_values(array_filter($d['problems'],fn($r)=>(int)$r['year']===$year)):[], 'candidates'=>$local&&$year===2025?$d['candidates']:[], 'portfolio'=>['status'=>'ABSTAIN_NO_ELIGIBLE_OPTIONS','selected'=>[]], 'holds'=>$d['summary']['holds'],'production_admission'=>false];
 }
}
