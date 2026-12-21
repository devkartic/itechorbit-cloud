<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\LocalTwoFactorRedirect;
use App\Actions\Fortify\ResetUserPassword;
use App\Domain\Notifications\Events;
use App\Domain\Organizations\Onboarding;
use App\Services\Audit;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(Login::class, function ($event): void {
            if (request()->hasSession()) {
                request()->session()->put('auth.version', (int) $event->user->auth_version);
            }
        });
        Event::listen(Verified::class, function ($event): void {
            app(Onboarding::class)->verified($event->user);
            Events::record('account.verified', 'account:'.$event->user->id.':verified', null, (string) $event->user->id, [$event->user->id]);
        });
        foreach ([TwoFactorAuthenticationConfirmed::class, TwoFactorAuthenticationDisabled::class, RecoveryCodesGenerated::class] as $eventClass) {
            Event::listen($eventClass, function ($event): void {
                Audit::record($event->user, null, 'security.mfa.changed', (string) $event->user->id);
                Events::record('security.mfa.changed', 'security:'.Str::ulid(), null, (string) $event->user->id, [$event->user->id]);
            });
        }
        Fortify::redirectUserForTwoFactorAuthenticationUsing(LocalTwoFactorRedirect::class);
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
        Fortify::loginView(fn () => Inertia::render('auth/Login'));
        Fortify::registerView(fn () => Inertia::render('auth/Register'));
        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));
        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email, 'token' => $request->route('token'),
        ]));
        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(
            Str::lower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('authentication', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('workspace', fn (Request $request) => Limit::perMinute(60)->by('workspace:'.$request->user()->id));
        RateLimiter::for('key-creation', fn (Request $request) => Limit::perMinute(5)->by('key-creation:'.$request->user()->id));
        RateLimiter::for('knowledge-sync', fn (Request $request) => Limit::perMinute(5)->by('knowledge-sync:'.$request->route('organization')));
        RateLimiter::for('knowledge-api-sync', fn (Request $request) => Limit::perMinute(5)->by('knowledge-sync:'.$request->attributes->get('api.organization')->id));
        RateLimiter::for('widget-public', fn (Request $request) => Limit::perMinute(30)->by('widget-ip:'.$request->ip()));
        RateLimiter::for('public-api', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }
}
