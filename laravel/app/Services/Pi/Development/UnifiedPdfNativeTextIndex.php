<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;


/** Native lexical candidate in the existing durable PDF job, never an archive or semantic admission. */
final class UnifiedPdfNativeTextIndex
{
    private const MAX_BYTES=128*1024*1024;
    private const MAX_ROW=4*1024*1024;
    public static function enabled():bool{return getenv('PI_UNIFIED_NATIVE_TEXT_INDEX')==='true';}

    public function exists(string $dir):bool
    {
        return is_dir($dir.'/native-text-index')&&!is_link($dir.'/native-text-index');
    }

    private function scan(string $path,array $meta,?int $selected=null):array
    {
        clearstatcache(true,$path);
        if(!is_file($path)||is_link($path)||filesize($path)>self::MAX_BYTES)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_FILE');
        $f=fopen($path,'rb');if(!$f)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_FILE');
        $digest=hash_init('sha256');$bytes=0;
        $read=static function()use($f,$digest,&$bytes):array{
            $line=fgets($f,self::MAX_ROW+1);
            if($line===false||!str_ends_with($line,"\n")||($bytes+=strlen($line))>self::MAX_BYTES)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_ROW');
            hash_update($digest,$line);
            return json_decode($line,true,32,JSON_THROW_ON_ERROR);
        };
        try{
            $h=$read();$n=$meta['physical_pages'];$sha=$meta['source_sha256'];
            if(($h['schema']??null)!=='PI_NATIVE_TEXT_INDEX_V1'||($h['source_sha256']??null)!==$sha
                ||($h['physical_pages']??null)!==$n||($h['scope']??null)!=='NATIVE_TEXT_ONLY'
                ||!in_array($h['engine']??null,['pymupdf','poppler'],true)||!is_string($h['engine_version']??null)
                ||!preg_match('/\A[0-9A-Za-z.+-]{1,64}\z/D',$h['engine_version'])
                ||($h['numeric_admission']??null)!==0||($h['production_admission']??null)!=='DENIED')
                throw new RuntimeException('PI_NATIVE_TEXT_INDEX_SCOPE');
            $nonempty=0;$page=null;
            for($i=1;$i<=$n;$i++){
                $r=$read();
                if(($r['page']??null)!==$i||($r['locator']??null)!=='pdf#page='.$i
                    ||!is_string($r['text']??null)||($r['text_sha256']??null)!==strtoupper(hash('sha256',$r['text']))
                    ||!in_array($r['state']??null,['NATIVE_TEXT_CANDIDATE','NO_NATIVE_TEXT_OBSERVED'],true))
                    throw new RuntimeException('PI_NATIVE_TEXT_INDEX_PAGE');
                if($r['state']==='NATIVE_TEXT_CANDIDATE')$nonempty++;
                if($i===$selected)$page=$r;
            }
            $end=$read();
            if(($end['schema']??null)!=='PI_NATIVE_TEXT_INDEX_END_V1'||($end['pages']??null)!==$n
                ||($end['nonempty_pages']??null)!==$nonempty||fgetc($f)!==false)
                throw new RuntimeException('PI_NATIVE_TEXT_INDEX_COVERAGE');
            return $h+['pages'=>$n,'nonempty_pages'=>$nonempty,'index_sha256'=>strtoupper(hash_final($digest)),
                'bytes'=>$bytes,'state'=>'VERIFIED_NATIVE_TEXT_CANDIDATE','selected_page'=>$page];
        }finally{fclose($f);}
    }

    public function generate(string $source,array $meta,string $out):void
    {
        $n=$meta['physical_pages'];$sha=$meta['source_sha256'];
        if(!is_int($n)||$n<1||$n>10000||!is_file($source)||is_link($source)||filesize($source)>80*1024*1024||strtoupper(hash_file('sha256',$source))!==$sha)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_SOURCE');
        $raw=tempnam(sys_get_temp_dir(),'pi-poppler-');
        if($raw===false)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_TEMP');
        try{
            $ok=false;$deadline=microtime(true)+120;
            foreach((new NativePdfAnnexIntelligence)->extractorCommands($source,getenv('PI_PDFTOTEXT')?:null) as $candidate){
                $argv=$candidate['argv'];
                if(str_starts_with($candidate['label'],'WSL'))continue;
                $proc=@proc_open($argv,[0=>['pipe','r'],1=>['file',$raw,'wb'],2=>['file',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null','w']],$pipes,null,null,['bypass_shell'=>true]);
                if(!is_resource($proc))continue;
                fclose($pipes[0]);$exit=-1;
                try{while(true){$st=proc_get_status($proc);if(!$st['running']){$exit=$st['exitcode'];break;}clearstatcache(true,$raw);if(microtime(true)>$deadline||filesize($raw)>self::MAX_BYTES){proc_terminate($proc);throw new RuntimeException('PI_NATIVE_TEXT_INDEX_LIMIT');}usleep(20000);}}finally{proc_close($proc);}
                if($exit===0){$ok=true;break;}
            }
            clearstatcache(true,$raw);
            if(!$ok||filesize($raw)>self::MAX_BYTES)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_POPPLER');
            $body=file_get_contents($raw);if($body===false||!preg_match('//u',$body)||!str_ends_with($body,"\f"))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_ENCODING');
            $pages=explode("\f",$body);array_pop($pages);unset($body);
            if(count($pages)!==$n)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_COVERAGE');
            $f=fopen($out,'wb');if(!$f)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_WRITE');
            $bytes=0;$nonempty=0;
            $emit=static function(array $row)use($f,&$bytes):void{$line=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";if(strlen($line)>self::MAX_ROW||($bytes+=strlen($line))>self::MAX_BYTES||fwrite($f,$line)!==strlen($line))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_LIMIT');};
            try{
                $emit(['schema'=>'PI_NATIVE_TEXT_INDEX_V1','source_sha256'=>$sha,'physical_pages'=>$n,'engine'=>'poppler','engine_version'=>'unknown','scope'=>'NATIVE_TEXT_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED']);
                foreach($pages as $i=>$text){$text=str_replace("\r\n","\n",$text);$present=trim($text)!=='';$nonempty+=(int)$present;$emit(['page'=>$i+1,'locator'=>'pdf#page='.($i+1),'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'state'=>$present?'NATIVE_TEXT_CANDIDATE':'NO_NATIVE_TEXT_OBSERVED']);}
                if(strtoupper(hash_file('sha256',$source))!==$sha)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_SOURCE');
                $emit(['schema'=>'PI_NATIVE_TEXT_INDEX_END_V1','pages'=>$n,'nonempty_pages'=>$nonempty]);
            }finally{fclose($f);}
        }finally{unlink($raw);}
    }

    /** Generate outside tenant capacity lock. Caller holds the existing job lock. */
    public function build(string $root,string $dir,array $meta,string $source,int $limit,int $warning):array
    {
        $target=$dir.'/native-text-index';
        if($this->exists($dir))return $this->inspect($dir,$meta);
        if(file_exists($target)||is_link($target))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_PATH');
        $tmp=tempnam(sys_get_temp_dir(),'pi-native-text-');
        if($tmp===false)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_TEMP');
        try{
            if(DIRECTORY_SEPARATOR!=='\\'&&!chmod($tmp,0600))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_MODE');
            $this->generate($source,$meta,$tmp);
            $receipt=$this->scan($tmp,$meta);unset($receipt['selected_page']);
            return (new DocumentEvidenceReplay)->withArchiveCapacity($root,$limit,$warning,0,function(callable $reserve)use($dir,$target,$tmp,$meta,$source,$receipt):array{
                if(file_exists($target)||is_link($target))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_PATH');
                if(strtoupper(hash_file('sha256',$source))!==$meta['source_sha256'])throw new RuntimeException('PI_NATIVE_TEXT_INDEX_SOURCE');
                $raw=json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                $reserve($receipt['bytes']+strlen($raw));
                $stage=$dir.'/.native-text-stage-'.bin2hex(random_bytes(12));
                if(!mkdir($stage,0700))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_STAGE');
                try{
                    if(!copy($tmp,$stage.'/pages.jsonl')||file_put_contents($stage.'/manifest.json',$raw,LOCK_EX)!==strlen($raw))
                        throw new RuntimeException('PI_NATIVE_TEXT_INDEX_WRITE');
                    foreach(['pages.jsonl','manifest.json'] as $name)
                        if(DIRECTORY_SEPARATOR!=='\\'&&!chmod($stage.'/'.$name,0600))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_MODE');
                    if(strtoupper(hash_file('sha256',$stage.'/pages.jsonl'))!==$receipt['index_sha256']||!rename($stage,$target))
                        throw new RuntimeException('PI_NATIVE_TEXT_INDEX_COMMIT');
                    return $receipt;
                }finally{
                    if(is_dir($stage)){foreach(['pages.jsonl','manifest.json'] as $name)if(is_file($stage.'/'.$name))unlink($stage.'/'.$name);rmdir($stage);}
                }
            });
        }finally{if(is_file($tmp))unlink($tmp);}
    }

    public function inspect(string $dir,array $meta,?int $page=null):array
    {
        $target=$dir.'/native-text-index';$manifest=$target.'/manifest.json';
        if(!$this->exists($dir)||!is_file($manifest)||is_link($manifest)||filesize($manifest)>16384)
            throw new RuntimeException('PI_NATIVE_TEXT_INDEX_UNAVAILABLE');
        if($page!==null&&($page<1||$page>$meta['physical_pages']))throw new RuntimeException('PI_NATIVE_TEXT_INDEX_PAGE');
        $expected=json_decode(file_get_contents($manifest),true,32,JSON_THROW_ON_ERROR);
        $actual=$this->scan($target.'/pages.jsonl',$meta,$page);
        $summary=$actual;unset($summary['selected_page']);
        if($summary!==$expected)throw new RuntimeException('PI_NATIVE_TEXT_INDEX_INTEGRITY');
        return $actual;
    }
}
