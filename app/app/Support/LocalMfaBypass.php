<?php

namespace App\Support;

use App\Models\User;
use App\Services\Access;

final class LocalMfaBypass
{
    public function configured(): bool
    {
        return app()->environment(['local', 'development']) && str_ends_with((string) config('cloud.dashboard_host'), '.local') && config('database.default') === 'mariadb' && config('cloud.local_mfa_bypass_user_ids', []) !== [];
    }

    public function allows(User $user): bool
    {
        return $this->configured() && $user->is_active && $user->hasVerifiedEmail() && in_array((string) $user->id, config('cloud.local_mfa_bypass_user_ids', []), true) && app(Access::class)->super($user);
    }
}
