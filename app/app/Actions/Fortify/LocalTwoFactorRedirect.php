<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\LocalMfaBypass;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;

class LocalTwoFactorRedirect extends RedirectIfTwoFactorAuthenticatable
{
    public function handle($request, $next)
    {
        $bypass = app(LocalMfaBypass::class);
        if ($bypass->configured()) {
            $candidate = User::where(Fortify::username(), $request->input(Fortify::username()))->first();
            if ($candidate && $bypass->allows($candidate)) {
                // Keep Fortify's password validation and throttling intact.
                $this->validateCredentials($request);

                return $next($request);
            }
        }

        return parent::handle($request, $next);
    }
}
