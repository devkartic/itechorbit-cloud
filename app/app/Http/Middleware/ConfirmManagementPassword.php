<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

class ConfirmManagementPassword
{
    public function handle(Request $request, Closure $next): mixed
    {
        $sensitive = in_array($request->route('resource'), ['users', 'roles', 'invitations', 'registration', 'grants', 'plans', 'trials', 'overrides', 'subscriptions', 'promotions', 'ownership', 'support'], true)
            || (in_array($request->route('resource'), ['purchases', 'approvals'], true) && $request->route('administration'));

        return $sensitive ? app(RequirePassword::class)->handle($request, $next) : $next($request);
    }
}
