<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Support\LocalMfaBypass;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class WorkspaceContext
{
    public function cloudReady(User $user): bool
    {
        return $user->hasVerifiedEmail() && (! $user->platform_role_id || app(LocalMfaBypass::class)->allows($user) || ($user->two_factor_secret && $user->two_factor_confirmed_at));
    }

    /** @return Collection<int, Organization> */
    public function organizations(User $user): Collection
    {
        $access = app(Access::class);
        $cloud = $this->cloudReady($user) && $access->platform($user, 'platform.organizations.manage');
        $query = $cloud ? Organization::query() : $user->organizations()->wherePivot('is_active', true);

        return $query->where('organizations.is_active', true)->orderBy('name')->get()
            ->filter(fn (Organization $org) => $org->onboarding_status === 'draft'
                ? (string) $org->onboarding_user_id === (string) $user->id
                : ($user->hasVerifiedEmail() && $access->organization($user, $org, 'workspace.view')))->values();
    }

    /** @return array{mode:string,current:Organization|null,organizations:Collection<int,Organization>} */
    public function resolve(Request $request): array
    {
        if ($request->attributes->has('workspace.context')) {
            return $request->attributes->get('workspace.context');
        }
        $organizations = $request->user() ? $this->organizations($request->user()) : collect();
        $id = $request->route('organization');
        $current = is_string($id) ? $organizations->firstWhere('id', $id) : null;
        $context = ['mode' => $current ? 'organization' : 'cloud', 'current' => $current, 'organizations' => $organizations];
        $request->attributes->set('workspace.context', $context);

        return $context;
    }
}
