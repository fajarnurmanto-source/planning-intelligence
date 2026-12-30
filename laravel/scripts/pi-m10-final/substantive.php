<?php
declare(strict_types=1);
use App\Services\Pi\Development\M10SubstantiveEvidence as E;
if(PHP_SAPI!=='cli'||$argc!==3)exit(64);
[$self,$root,$out]=$argv;require $root.'/app/Services/Pi/Development/M10SubstantiveEvidence.php';
$read=fn($n)=>json_decode(file_get_contents($out.'/'.$n.'.json'),true,512,JSON_THROW_ON_ERROR);
$r=E::audit($read('forecast-coverage'),$read('m10a'),E::index($root.'/storage/app/pi-m10/r5-runtime-cache'));
$r['blockers']=['forecast_period'=>'REQUIRES_SURVEY_PERIOD_METADATA','forecast_independent'=>'REQUIRES_PRE_OUTCOME_PREDICTION_AND_LATER_RELEASE','sae_independent'=>'REQUIRES_INDEPENDENT_OUTCOMES','sae_national'=>'REQUIRES_MATCHED_DIRECT_RSE_COVARIATES','spatial'=>'REQUIRES_BOUNDARY_VINTAGE_EVIDENCE','m10a'=>'REQUIRES_DEFINITION_AND_PERIOD_EQUIVALENCE','m10c'=>'REQUIRES_EFFECT_COST_AND_AUTHORITY_EVIDENCE'];
file_put_contents($out.'/substantive-evidence.json',json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo json_encode($r);exit(0);
