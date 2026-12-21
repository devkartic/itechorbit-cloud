<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProtectCloudMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('two-factor.disable') && $request->user()?->platform_role_id) {
            abort(403, 'Cloud-role accounts must keep two-factor authentication enabled.');
        }

        return $next($request);
    }
}
