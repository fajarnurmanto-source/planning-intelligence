<?php
declare(strict_types=1);
namespace App\Services\Pi\Security;

final class SecurityPolicy
{
    public const ROLES=['viewer','analyst','reviewer','institution_admin','superadmin'];
    public const ADMINS=['institution_admin','superadmin'];
    public static function protectedRoute(string $uri):bool
    {
        $uri=trim($uri,'/');
        return (str_starts_with($uri,'api/')||str_starts_with($uri,'pi/'))&&!in_array($uri,['api/auth/setup-status','api/auth/login'],true);
    }
    public static function identity(mixed $tenant,mixed $configured,mixed $role):bool
    {
        return is_string($tenant)&&is_string($configured)&&$tenant!==''&&$configured!==''&&trim($tenant)===$tenant&&trim($configured)===$configured&&hash_equals($configured,$tenant)&&is_string($role)&&in_array($role,self::ROLES,true);
    }
    public static function cloudRole(mixed $role):bool
    {
        return in_array($role,['analyst','reviewer','institution_admin','superadmin'],true);
    }
    public static function cloudRequest(string $uri,string $method):bool
    {
        return $method==='POST'&&in_array(trim($uri,'/'),['api/ai-r69a/cloud-inference','pi/m11-analysis'],true);
    }
    public static function credentialWrite(string $uri,string $method):bool
    {
        return in_array($method,['PUT','DELETE','PATCH','POST'],true)&&str_starts_with(trim($uri,'/'),'api/ai-r69a/provider-settings');
    }
    public static function protectedTransport(bool $secure,string $peer,string $host):bool
    {
        return $secure||(in_array($peer,['127.0.0.1','::1'],true)&&in_array(strtolower($host),['localhost','127.0.0.1','::1','[::1]'],true));
    }
    public static function publicConsent(mixed $value):bool
    {
        return in_array($value,[true,1,'1','true','on','yes'],true);
    }
}
