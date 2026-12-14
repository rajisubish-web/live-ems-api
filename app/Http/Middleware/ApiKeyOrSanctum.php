<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApiKeyOrSanctum
{
    public function handle(Request $request, Closure $next)
    {
        $key = $request->header('X-API-KEY');
        $configuredKey = config('app.api_secret_key');

        // 1. Valid API key present -> log in as the admin user so
        // downstream code (auth()->user(), department scoping, etc.)
        // works exactly like a normal logged-in request.
        if ($key && $configuredKey && hash_equals($configuredKey, $key)) {
            if (!Auth::guard('sanctum')->check()) {
                Auth::loginUsingId(74);
            }
            return $next($request);
        }

        // 2. Otherwise fall back to normal Sanctum auth (existing behavior)
        if (Auth::guard('sanctum')->check()) {
            Auth::shouldUse('sanctum');
            return $next($request);
        }

        return response()->json(['message' => 'Unauthenticated.'], 401);
    }
}
