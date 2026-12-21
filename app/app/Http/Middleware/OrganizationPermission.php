<?php

namespace App\Http\Middleware;

use App\Http\Controllers\OrganizationController;
use App\Services\Access;
use App\Services\Audit;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrganizationPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $tenant = OrganizationController::authorized($request, (string) $request->route('organization'));
        abort_unless(app(Access::class)->organization($request->user(), $tenant, $permission), 403);

        if (in_array($permission, ['knowledge.view', 'conversations.view'], true) && ! app(Access::class)->membership($request->user(), $tenant)) {
            Audit::record($request->user(), $tenant, 'support.content.read', null, ['permission' => $permission]);
        }

        return app(TenantContext::class)->run($tenant, fn () => $next($request));
    }
}
