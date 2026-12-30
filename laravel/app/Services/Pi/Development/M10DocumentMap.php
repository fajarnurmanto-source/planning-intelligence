<?php
namespace App\Services\Pi\Development;
final class M10DocumentMap {
 public function __construct(private readonly RegulatoryBackboneLifecycle $backbone) {}
 public function read(int $year, string $asOf, string $region): array {
  $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$asOf);
  if(!$date || $date->format('Y-m-d')!==$asOf || $year<2000 || $year>2100) throw new \InvalidArgumentException('INVALID_PERIOD');
  $b=$this->backbone->read(['year'=>$year,'as_of'=>$asOf,'jurisdiction'=>$region]);
  $rules=[['RPJPN','RPJPD','12(1)'],['RTRW','RPJPD','12(1)'],['RPJPD','RPJMD','12(2)'],['RTRW','RPJMD','12(2)'],['RPJMN','RPJMD','12(2)'],['RPJMD','RKPD','12(3)'],['RKP','RKPD','12(3)'],['RPJMD','RENSTRA','13(1)'],['RENSTRA','RENJA','13(2)'],['RKPD','RENJA','13(2)']];
  return ['schema'=>'PI_M10A_NORMATIVE_MAP_V1','region'=>$region,'year'=>$year,'as_of'=>$asOf,'backbone_sha256'=>$b['source_registry_sha256'],'backbone_case_available'=>$b['result_count']===1,'temporal_rules'=>$b['case']['temporal_rules']??[],'rules'=>array_map(fn($r)=>['from'=>$r[0],'to'=>$r[1],'locator'=>'Permendagri 86/2017 Pasal '.$r[2],'status'=>'REVIEW_REQUIRED'], $rules),'legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'local_rules'=>$this->localRules($region,$asOf)];
 }
 public function localRules(string $region,string $asOf): array {
  if($region!=='ID-DIY-YOG') return [];
  $a=[];
  $add=function($from,$to,$relation,$locator,$page,$sha,$effective) use (&$a,$asOf) {
   $a[]=compact('from','to','relation','locator','page','sha','effective')+['status'=>$asOf<$effective?'NOT_YET_EFFECTIVE':'SOURCE_PROVISION_VERIFIED'];
  };
  $pd='9c3052743e381be65cec9a4bac539d950aa4967d30d5401c96602fba962b30b2';
  $md='04999c70b891d985c23149227e5d90c244981ca8c5a145133f785f55cc03962e';
  $add('RPJPD','RPJMD','PEDOMAN','Perda 4/2024 Pasal 5',3,$pd,'2025-01-01');
  $add('RPD','RPJMD','TRANSISI_SAMPAI_PENETAPAN','Perda 4/2024 Pasal 7',3,$pd,'2025-01-01');
  foreach(['RKPD','RENSTRA','RENJA'] as $to) $add('RPJMD',$to,'PEDOMAN','Perda 2/2025 Pasal 2(4)',3,$md,'2025-08-15');
  foreach(['RPJMD_DIY','RTRW','RPJMD_KABUPATEN_SEKITAR'] as $from) $add($from,'RPJMD','MEMPERHATIKAN','Perda 2/2025 Pasal 2(3)',3,$md,'2025-08-15');
  $add('RPJMD','TARGET_2030','TARGET_TRANSISI_BUKAN_PERPANJANGAN_PERIODE','Perda 2/2025 Lampiran Bab V',401,$md,'2025-08-15');
  return $a;
 }
 public function transitionContext(string $region,string $asOf,int $targetYear): string {
  if($region!=='ID-DIY-YOG') return 'OUT_OF_SCOPE';
  if($asOf<'2025-01-01') return 'PRIOR_RPJPD_REVIEW';
  if($asOf<'2025-08-15') return 'RPD_TRANSITION';
  if($targetYear===2030) return 'TRANSITION_TARGET_NEXT_ADMINISTRATION';
  return $targetYear>=2025 && $targetYear<=2029?'RPJMD_PERIOD':'OUT_OF_SCOPE';
 }
 public function screen(array $doc,string $region,int $year): string {
  if(!isset($doc['region'],$doc['start'],$doc['end'])) return 'HOLD_IDENTITY';
  if($doc['region']!==$region) return 'WRONG_REGION';
  if($year<$doc['start'] || $year>$doc['end']) return 'WRONG_PERIOD';
  return 'CANDIDATE_REVIEW_REQUIRED';
 }
}
