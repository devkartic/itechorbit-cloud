<?php

namespace App\Actions\Fortify;

use App\Domain\Notifications\Events;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    /** @param array<string, mixed> $input */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, ['password' => ['required', 'string', Password::defaults(), 'confirmed']])->validate();
        $user->forceFill(['password' => $input['password'], 'remember_token' => null, 'auth_version' => $user->auth_version + 1])->save();
        Events::record('security.password.reset', 'security:'.Str::ulid(), null, (string) $user->id, [$user->id]);
    }
}
