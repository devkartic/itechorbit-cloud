<?php

namespace App\Services;

use App\Models\PlatformRole;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

final class BootstrapAdministrator
{
    public const EMAIL = 'kartic.gharami@gmail.com';

    public function validatePassword(): string
    {
        $password = (string) config('cloud.bootstrap_admin_password');
        Validator::make(['password' => $password], [
            'password' => ['required', Password::min(16)->mixedCase()->numbers()->symbols()],
        ])->validate();

        return $password;
    }

    public function initialize(): void
    {
        DB::transaction(function (): void {
            $user = User::where('email', self::EMAIL)->lockForUpdate()->first();
            if ($user) {
                if (! app(Access::class)->super($user) || ! $user->hasVerifiedEmail()) {
                    throw new DomainException('The bootstrap email already belongs to an inactive, unverified or non-super-admin account. Use the existing operator recovery commands; initialization does not change existing account security.');
                }

                return;
            }
            $password = $this->validatePassword();
            $role = PlatformRole::where('key', 'super_admin')->whereNull('archived_at')->firstOrFail();
            $user = new User(['name' => 'Kartic Gharami', 'email' => self::EMAIL, 'password' => $password]);
            // Operator-provisioned account. MFA enrollment still applies on first sign-in.
            // A new epoch rejects old Redis sessions if a SQL reset reused the user ID.
            $user->forceFill(['platform_role_id' => $role->id, 'email_verified_at' => now(), 'auth_version' => random_int(1, 2000000000)])->save();
            Audit::record(null, null, 'cloud.administrator.initialized', (string) $user->id);
        });
    }
}
