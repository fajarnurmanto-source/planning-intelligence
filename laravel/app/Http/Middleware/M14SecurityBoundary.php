<?php
declare(strict_types=1);
namespace App\Http\Middleware;
use App\Services\Pi\Security\SecurityPolicy as P;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class M14SecurityBoundary
{
    public function handle(Request $request,Closure $next):Response
    {
        // Use matched route identity, not URL strings supplied by callers.
        $route=$request->route();
        $uri=$route?->uri()??'';
        if(!P::protectedRoute($uri))return $next($request);
        $user=$request->user();
        if($user===null){
            if(str_starts_with($uri,'api/')||$request->expectsJson())return $this->deny('AUTH_REQUIRED',401);
            return $this->headers(redirect('/login.html'));
        }
        if(!P::identity($user->tenant_id??null,config('pi.tenant_id'),$user->role??null))return $this->deny('ACCESS_DENIED',403);
        $method=$request->method();
        if(P::credentialWrite($uri,$method)){
            if(!in_array($user->role,P::ADMINS,true)||!P::protectedTransport($request->isSecure(),(string)$request->server('REMOTE_ADDR',''),$request->getHost()))return $this->deny('ACCESS_DENIED',403);
        }
        if(P::cloudRequest($uri,$method)){
            // M11 POST without approval safely returns deterministic result; preserve that flow.
            $attempt=$uri!=='pi/m11-analysis'||$request->boolean('approved_public_evidence');
            if($attempt){
                if(!P::cloudRole($user->role))return $this->deny('ACCESS_DENIED',403);
                if(!P::publicConsent($request->input('approved_public_evidence'))||($uri==='api/ai-r69a/cloud-inference'&&!P::publicConsent($request->input('approved_focus'))))return $this->deny('PUBLIC_EVIDENCE_APPROVAL_REQUIRED',422);
                if(!P::protectedTransport($request->isSecure(),(string)$request->server('REMOTE_ADDR',''),$request->getHost()))return $this->deny('SECURE_TRANSPORT_REQUIRED',403);
            }
        }
        return $this->headers($next($request));
    }
    private function headers(Response $r):Response
    {
        $r->headers->set('Cache-Control','private, no-store');
        $r->headers->set('X-Content-Type-Options','nosniff');
        $r->headers->set('Referrer-Policy','no-referrer');
        return $r;
    }
    private function deny(string $code,int $status):Response
    {
        // Only controlled codes and status, no identity, source, secret or request content.
        try{\Illuminate\Support\Facades\Log::notice('PI_SECURITY_DENIAL',['code'=>$code,'status'=>$status]);}catch(\Throwable){}
        return $this->headers(response()->json(['status'=>'REJECTED','code'=>$code],$status));
    }
}
