<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use Illuminate\Http\Request;
final class M10Cp06Http {
 public static function handle(Request $r,string $mode){
  abort_unless(app()->environment('local')&&in_array($r->server('REMOTE_ADDR'),['127.0.0.1','::1'],true),403);
  $region=$r->query('region','3471');$year=$r->query('year','2025');$scope=$r->query('scope','district');
  abort_unless(is_string($region)&&preg_match('/^[0-9]{4}$/D',$region)&&is_string($year)&&preg_match('/^[0-9]{4}$/D',$year)&&(int)$year>=1900&&(int)$year<=2100&&is_string($scope)&&in_array($scope,['district','province','national'],true),422);
  $d=$r->query('domain','');$a=$r->query('action','');abort_unless(is_string($d)&&is_string($a)&&strlen($d)<80&&strlen($a)<80,422);
  if(in_array($mode,['analysis','preview'],true))abort_unless($scope==='district',422);
  $q=M10Cp06Policy::query(storage_path('app/pi-m10/extended-read-model.json'),storage_path('app/pi-m10/product/policy.json'),$region,(int)$year,$scope,$d,$a,$mode);
  if($d!==''||$a!=='')return response()->json($q,$q['permitted']?200:403)->header('Cache-Control','no-store');
  if($r->query('format')==='json')return response()->json($q)->header('Cache-Control','no-store');
  $view=['product'=>'pi-m10-product','analysis'=>'pi-m10-analysis','extended'=>'pi-m10-extended','preview'=>'pi-m10-evaluation'][$mode];
  return response()->view($view,[$mode==='product'?'q':'result'=>$q])->header('Cache-Control','no-store');
 }
}
