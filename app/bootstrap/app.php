<?php

use App\Http\Controllers\WidgetController;
use App\Http\Middleware\ActiveAccount;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\OrganizationPermission;
use App\Http\Middleware\PrivilegedMfa;
use App\Http\Middleware\ProtectCloudMfa;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\WidgetCors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::domain(config('cloud.api_host'))
                ->middleware(['api', 'throttle:public-api'])
                ->prefix('v1')->group(base_path('routes/api.php'));
            Route::domain(config('cloud.dashboard_host'))->prefix('widget/v1')->middleware(['api', WidgetCors::class, 'throttle:widget-public'])->group(function (): void {
                Route::options('/{path}', fn () => response()->noContent())->where('path', '.*');
                Route::post('/sessions', [WidgetController::class, 'session']);
                Route::post('/chat', [WidgetController::class, 'chat']);
                Route::post('/chat/status', [WidgetController::class, 'status'])->withoutMiddleware('throttle:widget-public')->middleware('throttle:120,1');
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [ActiveAccount::class, ProtectCloudMfa::class, HandleInertiaRequests::class]);
        $middleware->alias(['privileged.mfa' => PrivilegedMfa::class, 'organization.permission' => OrganizationPermission::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->getHost() === config('cloud.api_host') || $request->expectsJson());
    })->create();
