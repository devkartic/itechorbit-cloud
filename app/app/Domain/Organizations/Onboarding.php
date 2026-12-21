<?php

namespace App\Domain\Organizations;

use App\Models\Organization;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;

final class Onboarding
{
    public function create(User $actor, string $name): Organization
    {
        return DB::transaction(function () use ($actor, $name): Organization {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->is_active && $user->hasVerifiedEmail(), 403, 'Verify your email before creating an organization.');
            $name = app(OrganizationNames::class)->forOwner($user, $name);
            $org = new Organization(['name' => $name]);
            $org->forceFill(['onboarding_status' => 'ready', 'onboarding_user_id' => $user->id])->save();
            $org->users()->attach($user->id, ['role_id' => $org->roles()->where('key', 'owner')->firstOrFail()->id]);
            Audit::record($user, $org, 'organization.created', $org->id);

            return $org;
        }, 3);
    }

    public function verified(User $actor): void
    {
        DB::transaction(function () use ($actor): void {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if (! $user->hasVerifiedEmail()) {
                return;
            }
            foreach (Organization::where('onboarding_user_id', $user->id)->where('onboarding_status', 'draft')->lockForUpdate()->get() as $org) {
                $org->forceFill(['onboarding_status' => 'ready'])->save();
                Audit::record($user, $org, 'organization.onboarding.completed', $org->id);
            }
        }, 3);
    }
}
