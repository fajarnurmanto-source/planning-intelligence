<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;
use InvalidArgumentException;
/** Private, local, per-user/context draft. No DB, raw analytics, or credentials. */
final class M15DraftStore {
    public const FIELDS=['title','question','evidence','analysis','evaluation','recommendation','conclusion'];
    public static function ownerKey(string $tenant,string $user,array $context):string {
        if($tenant===''||$user==='')throw new InvalidArgumentException('Invalid identity');
        return hash('sha256',json_encode([$tenant,$user,$context['region'],$context['year'],$context['scope']],JSON_THROW_ON_ERROR));
    }
    public static function clean(array $notes):array {
        $out=[];foreach(self::FIELDS as $k){
            $v=$notes[$k]??'';
            if(!is_string($v)||!preg_match('//u',$v)||strlen($v)>($k==='title'?400:8000)||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$v))throw new InvalidArgumentException('Invalid note');
            $out[$k]=$v;
        }return $out;
    }
    public static function empty():array{return ['version'=>0,'updated_at'=>null,'notes'=>self::clean([])];}
    private static function path(string $dir,string $key):string {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key)||is_link($dir))throw new RuntimeException('Invalid draft location');
        return $dir.DIRECTORY_SEPARATOR.$key.'.json';
    }
    private static function readFile(string $file):array {
        if(is_link($file))throw new RuntimeException('Invalid draft file');
        if(!is_file($file))return self::empty();
        if(filesize($file)>65536)throw new RuntimeException('Draft size invalid');
        $d=json_decode((string)file_get_contents($file),true,24,JSON_THROW_ON_ERROR);
        if(!is_array($d)||!is_int($d['version']??null)||$d['version']<1||!is_string($d['updated_at']??null)||!is_array($d['notes']??null))throw new RuntimeException('Draft invalid');
        return ['version'=>$d['version'],'updated_at'=>$d['updated_at'],'notes'=>self::clean($d['notes'])];
    }
    public static function read(string $dir,string $key):array{return self::readFile(self::path($dir,$key));}
    public static function save(string $dir,string $key,int $version,array $notes):array {
        $clean=self::clean($notes);$file=self::path($dir,$key);
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Draft storage unavailable');
        if(is_link($dir)||is_link($file.'.lock'))throw new RuntimeException('Invalid draft storage');
        $lock=fopen($file.'.lock','c+b');if(!$lock)throw new RuntimeException('Draft lock unavailable');
        $tmp=null;
        try{
            if(!flock($lock,LOCK_EX))throw new RuntimeException('Draft lock unavailable');
            $d=self::readFile($file);if($d['version']!==$version)return ['conflict'=>true,'draft'=>$d];
            $d=['version'=>$version+1,'updated_at'=>gmdate('c'),'notes'=>$clean];
            $tmp=tempnam($dir,'draft-');if($tmp===false||$tmp===null)throw new RuntimeException('Draft staging failed');
            $content=json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if(file_put_contents($tmp,$content)!==strlen($content))throw new RuntimeException('Draft write failed');
            @chmod($tmp,0600);
            // Never delete the previous draft to force an overwrite.
            if(!@rename($tmp,$file))throw new RuntimeException('Draft replacement failed');
            $tmp=null;return ['conflict'=>false,'draft'=>$d];
        }finally{if(is_string($tmp)&&is_file($tmp))@unlink($tmp);flock($lock,LOCK_UN);fclose($lock);}
    }
}
