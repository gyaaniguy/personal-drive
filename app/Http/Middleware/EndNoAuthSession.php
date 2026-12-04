<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

// Logs out sessions that OptionalAuth logged in while DISABLE_AUTH was on, once login is back on.
class EndNoAuthSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('app.disable_auth') && $request->hasSession() && $request->session()->has('system_auth')) {
            Auth::guard('web')->logout();
            $request->session()->forget('system_auth');
        }

        return $next($request);
    }
}
