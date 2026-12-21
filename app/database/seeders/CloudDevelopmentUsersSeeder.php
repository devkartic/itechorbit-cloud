<?php

namespace Database\Seeders;

use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Audit;
use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CloudDevelopmentUsersSeeder extends Seeder
{
    // Public development fixtures only. Never use these credentials outside local testing.
    public const PASSWORD = 'test@dev#1234';

    public const ACCOUNTS = [
        ['name' => 'Kartic Gharami', 'email' => 'kartic.gharami@gmail.com', 'role_key' => 'super_admin'],
        ['name' => 'Kartic Gharami', 'email' => 'dev.kartic@gmail.com', 'role_key' => 'cloud_admin'],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'development', 'testing'])) {
            throw new DomainException('Development Cloud users may only be seeded in local, development or testing environments.');
        }
        DB::transaction(function (): void {
            foreach (self::ACCOUNTS as $account) {
                $role = PlatformRole::where('key', $account['role_key'])->whereNull('archived_at')->firstOrFail();
                $existing = User::where('email', $account['email'])->lockForUpdate()->first();
                if ($existing) {
                    if (! $existing->is_active || ! $existing->hasVerifiedEmail() || $existing->platform_role_id !== $role->id) {
                        throw new DomainException('A development seed email already belongs to an incompatible account. Existing credentials and roles were preserved; use the reviewed recovery flow.');
                    }

                    // Reinitialization must not rotate passwords, MFA, or authentication epochs.
                    continue;
                }
                $user = new User(['name' => $account['name'], 'email' => $account['email'], 'password' => self::PASSWORD]);
                $user->forceFill(['platform_role_id' => $role->id, 'email_verified_at' => now(), 'is_active' => true,
                    'auth_version' => random_int(1, 2000000000)])->save();
                Audit::record(null, null, 'cloud.development_user.initialized', (string) $user->id);
            }
        });
    }
}
