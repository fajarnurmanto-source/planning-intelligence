<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Robots\RobotsTxt;

/** Deny by default. Pinned public IPv4/IPv6, TLS, bounded transfer, no proxy or automatic redirects. */
final class SecurePublicationHttp
{
    public const AGENT='PlanningIntelligence';
    private array $robots=[];
    public function host(string $url,array $allowed):string
    {
        if(strlen($url)>4096||preg_match('/[\x00-\x20\x7f\\\\]/',$url))throw new \RuntimeException('URL_SYNTAX_HOLD');
        $p=parse_url($url);
        if(!is_array($p)||($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['port'])||isset($p['fragment']))throw new \RuntimeException('URL_SCHEME_AUTHORITY_HOLD');
        $host=strtolower($p['host']??'');
        if(!in_array($host,$allowed,true)||!preg_match('/\A[a-z0-9.-]+\z/D',$host)||filter_var($host,FILTER_VALIDATE_IP))throw new \RuntimeException('URL_HOST_HOLD');
        return $host;
    }
    /** Remaining natural rate window, not a reset or override. */
    public function cooldownSeconds(string $url,array $allowed):int
    {
        return max(0,RateLimiter::availableIn('pi-discovery:'.hash('sha256',$this->host($url,$allowed))));
    }
    public function get(string $url,array $allowed,int $max=8000000,$sink=null):array
    {
        if($max<1||$max>($sink===null?33554432:134217728)||($sink!==null&&!is_resource($sink)))throw new \RuntimeException('TRANSFER_LIMIT_HOLD');
        $requested=$url;$trail=[];
        for($i=0;$i<=3;$i++){
            $host=$this->host($url,$allowed);
            $this->checkRobots($url,$host,$allowed);
            if($sink!==null&&(!ftruncate($sink,0)||!rewind($sink)))throw new \RuntimeException('SPOOL_RESET_HOLD');
            $r=$this->one($url,$host,$max,$sink);
            $trail[]=['url'=>$url,'status'=>$r['status']];
            if(in_array($r['status'],[301,302,303,307,308],true)){
                if($i===3||count($r['headers']['location']??[])!==1)throw new \RuntimeException('REDIRECT_LIMIT_OR_AMBIGUITY');
                $url=(string)UriResolver::resolve(new Uri($url),new Uri($r['headers']['location'][0]))->withFragment('');
                continue;
            }
            return $r+['requested_url'=>$requested,'final_url'=>$url,'redirect_trail'=>$trail];
        }
        throw new \RuntimeException('REDIRECT_LIMIT');
    }
    private function checkRobots(string $url,string $host,array $allowed):void
    {
        if(!isset($this->robots[$host])){
            $robotsUrl='https://'.$host.'/robots.txt';
            $this->host($robotsUrl,$allowed);
            $r=$this->one($robotsUrl,$host,512000);
            if($r['status']===404||$r['status']===410)$content='';
            elseif($r['status']===200&&str_starts_with(strtolower($r['headers']['content-type'][0]??''),'text/plain'))$content=$r['body'];
            else throw new \RuntimeException('ROBOTS_UNAVAILABLE_OR_RESTRICTED');
            $this->robots[$host]=new RobotsTxt(str_replace(["\r\n","\r","\n"],["\n","\n",PHP_EOL],$content));
        }
        $robots=$this->robots[$host];
        if(!$robots->allows($url,self::AGENT)||!$robots->allows($url,'*'))throw new \RuntimeException('ROBOTS_DISALLOWED');
        $delay=max((float)($robots->crawlDelay(self::AGENT)??0),(float)($robots->crawlDelay('*')??0));
        if($delay>2)throw new \RuntimeException('ROBOTS_LONG_DELAY_DEFER');
        if($delay>0)usleep((int)ceil($delay*1000000));
    }
    private function one(string $url,string $host,int $max,$sink=null):array
    {
        if(!extension_loaded('curl')||!defined('FILTER_FLAG_GLOBAL_RANGE'))throw new \RuntimeException('SECURE_TRANSPORT_UNAVAILABLE');
        $key='pi-discovery:'.hash('sha256',$host);
        if(RateLimiter::tooManyAttempts($key,12))throw new \RuntimeException('DOMAIN_RATE_LIMIT');
        RateLimiter::hit($key,60);
        $records=@dns_get_record($host,DNS_A|DNS_AAAA);
        if(!is_array($records))throw new \RuntimeException('DNS_LOOKUP_FAILED');
        $ips=array_values(array_unique(array_merge(array_column($records,'ip'),array_column($records,'ipv6'))));
        if(!$ips)throw new \RuntimeException('DNS_NO_PUBLIC_ADDRESS');
        foreach($ips as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE))throw new \RuntimeException('DNS_NONPUBLIC_HOLD');
        // Prefer IPv4 for existing deployments; IPv6-only sources remain eligible.
        usort($ips,static fn($a,$b)=>(int)str_contains($a,':')<=>(int)str_contains($b,':'));
        $ip=$ips[0];$ipv6=str_contains($ip,':');
        $pin=$ipv6?'['.$ip.']':$ip;
        $body='';$size=0;$hash=hash_init('sha256');$headers=[];$headerBytes=0;$limitReason=null;
        $ch=curl_init($url);
        if($ch===false)throw new \RuntimeException('CURL_INIT_HOLD');
        try{
            $ok=curl_setopt_array($ch,[
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
                CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_RESOLVE=>[$host.':443:'.$pin],
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_IPRESOLVE=>$ipv6?CURL_IPRESOLVE_V6:CURL_IPRESOLVE_V4,
                CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>$sink===null?30:90,CURLOPT_USERAGENT=>self::AGENT,
                CURLOPT_HTTPHEADER=>['Accept-Encoding: identity','Accept: */*'],
                CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$headers,&$headerBytes,&$limitReason):int{
                    $n=strlen($line);$headerBytes+=$n;if($headerBytes>65536){$limitReason='HEADER_SIZE_LIMIT';return 0;}
                    if(str_starts_with($line,'HTTP/'))$headers=[];
                    elseif(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$headers[strtolower(trim($k))][]=trim($v);}
                    return $n;
                },
                CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$size,$hash,$sink,$max,&$limitReason):int{
                    $n=strlen($chunk);
                    if($size+$n>$max){$limitReason='BODY_SIZE_LIMIT';return 0;}
                    if($sink===null)$body.=$chunk;
                    elseif(fwrite($sink,$chunk)!==$n){$limitReason='SPOOL_WRITE_HOLD';return 0;}
                    hash_update($hash,$chunk);$size+=$n;return $n;
                },
            ]);
            if(!$ok)throw new \RuntimeException('TRANSPORT_CONFIGURATION_HOLD');
            if(curl_exec($ch)===false){
                $reason=$limitReason??match(curl_errno($ch)){
                    6=>'DNS_RESOLUTION_FAILED',7=>'CONNECTION_FAILED',18=>'PARTIAL_TRANSFER',28=>'TRANSFER_TIMEOUT',
                    35,51,58,59,60,77,83,90,91=>'TLS_VERIFICATION_OR_HANDSHAKE_HOLD',
                    default=>'TRANSFER_FAILED_CURL_'.curl_errno($ch),
                };
                throw new \RuntimeException($reason);
            }
            $actual=curl_getinfo($ch,CURLINFO_PRIMARY_IP);
            if(!is_string($actual)||inet_pton($actual)!==inet_pton($ip))throw new \RuntimeException('DNS_PIN_MISMATCH');
            $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
            if(isset($headers['content-encoding'])&&$headers['content-encoding']!==['identity'])throw new \RuntimeException('CONTENT_ENCODING_HOLD');
            if($sink!==null&&(!fflush($sink)||!rewind($sink)))throw new \RuntimeException('SPOOL_FLUSH_HOLD');
            return ['status'=>$status,'headers'=>$headers,'body'=>$body,'size'=>$size,'sha256'=>hash_final($hash)];
        }finally{curl_close($ch);}
    }
}
