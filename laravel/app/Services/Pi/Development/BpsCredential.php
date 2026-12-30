<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class BpsCredential {
 public const NAMES=['BPS_API_KEY','PI_BPS_API_KEY','PI_M10_BPS_API_KEY','PI_BPS_EPHEMERAL_KEY','BPS_WEBAPI_KEY','BPS_KEY','BPS_API_TOKEN'];
 public static function candidates(): array {
  $out=[];
  $add=static function($v,$source)use(&$out){if(is_string($v)&&preg_match('/^[A-Za-z0-9_-]+$/D',trim($v))&&strlen(trim($v))>=8&&!in_array(trim($v),array_column($out,'key'),true))$out[]=['key'=>trim($v),'source'=>$source];};
  foreach(['services.bps.key','services.bps.api_key','bps.api_key','bps.key','pi.bps.api_key','pi.bps.key'] as $n)if(function_exists('config'))$add(config($n),'config:'.$n);
  foreach(self::NAMES as $n){$add(getenv($n),'process:'.$n);$add($_ENV[$n]??null,'env:'.$n);$add($_SERVER[$n]??null,'server:'.$n);}
  if(function_exists('base_path')&&class_exists(\Dotenv\Dotenv::class)){
   try{$p=base_path('.env');if(is_file($p)){$v=\Dotenv\Dotenv::parse(file_get_contents($p));foreach(self::NAMES as $n)$add($v[$n]??null,'dotenv:'.$n);}}catch(\Throwable $e){}
  }
  return $out;
 }
 public static function resolve(): string {return self::candidates()[0]['key']??'';}
}
