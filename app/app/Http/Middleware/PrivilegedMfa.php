<?php

namespace App\Http\Middleware;

use App\Support\LocalMfaBypass;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivilegedMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->platform_role_id && ! app(LocalMfaBypass::class)->allows($user) && (! $user->two_factor_secret || ! $user->two_factor_confirmed_at)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Enroll and confirm two-factor authentication before using Cloud administration.'], 403);
            }

            return redirect('/settings/security')->with('status', 'Set up two-factor authentication before accessing Cloud administration.');
        }

        return $next($request);
    }
}
