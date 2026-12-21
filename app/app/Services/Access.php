<?php

namespace App\Services;

use App\Access\Catalog;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Websites\WebsiteClaims;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\PlatformRole;
use App\Models\ProductFeature;
use App\Models\SupportAccessSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Access
{
    public function super(User $user): bool
    {
        return $user->is_active && $user->platformRole()->whereNull('archived_at')->where('key', 'super_admin')->exists();
    }

    public function platform(User $user, string $permission): bool
    {
        if (! $user->is_active) {
            return false;
        }
        if ($this->super($user)) {
            return true;
        }
        if ($permission === 'platform.access.manage') {
            return false;
        }

        return $user->platformRole()->whereNull('archived_at')->whereHas('permissions', fn ($q) => $q->whereIn('code', Catalog::platformEquivalents($permission)))->exists();
    }

    public function organization(User $user, Organization $tenant, string $permission, ?string $websiteId = null): bool
    {
        if (! $user->is_active || ! $user->hasVerifiedEmail() || ! $tenant->is_active || $tenant->onboarding_status !== 'ready') {
            return false;
        }
        $codes = Catalog::expand([$permission]);
        // A coarse legacy ability means any relevant action; exact routes enforce exact actions.
        $codes = array_values(array_filter($tenant->allowedPermissions()->whereIn('code', $codes)->pluck('code')->all(), fn ($code) => $this->entitled($tenant, $code, $websiteId)));
        if ($codes === []) {
            return false;
        }
        $private = count(array_filter($codes, fn ($code) => Catalog::privateOrganizationPermission($code))) > 0;
        $publicCodes = array_filter($codes, fn ($code) => ! Catalog::privateOrganizationPermission($code));
        if ($publicCodes !== [] && $this->platform($user, 'platform.organizations.manage')) {
            return true;
        }
        if ($private && in_array($permission, ['knowledge.view', 'conversations.view'], true) && $this->support($user, $tenant, [$permission])) {
            return true;
        }
        $membership = $tenant->memberships()->where('user_id', $user->id)->where('is_active', true)->with('role')->first();

        return $membership && $membership->role && ! $membership->role->archived_at && $membership->role->permissions()->whereIn('code', $codes)->exists();
    }

    /** @param list<string> $codes */
    public function support(User $user, Organization $tenant, array $codes): bool
    {
        if ($codes === [] || array_diff($codes, ['knowledge.view', 'conversations.view']) !== []) {
            return false;
        }
        if (! $user->two_factor_confirmed_at || ! $user->two_factor_secret || ! $this->platform($user, 'platform.organizations.manage')) {
            return false;
        }
        $session = SupportAccessSession::where('organization_id', $tenant->id)->where('requested_by', $user->id)->whereNotNull('approved_at')->whereNull('revoked_at')->where('expires_at', '>', now())->whereHas('permissions', fn ($q) => $q->whereIn('code', $codes), '=', count(array_unique($codes)))->whereHas('approver', fn ($q) => $q->where('is_active', true))->first();
        if (! $session) {
            return false;
        }

        return $tenant->memberships()->where('user_id', $session->approved_by)->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->exists();
    }

    public function runtime(Organization $tenant, string $permission, ?string $websiteId = null): bool
    {
        return Organization::whereKey($tenant->id)->where('is_active', true)->where('onboarding_status', 'ready')->exists() && $tenant->allowedPermissions()->where('code', $permission)->exists() && $this->entitled($tenant, $permission, $websiteId);
    }

    public function entitled(Organization $tenant, string $permission, ?string $websiteId = null): bool
    {
        $productAction = preg_match('/^(websites|chatbots|knowledge|keys|conversations)\./', $permission) === 1;
        if (! $productAction || in_array($permission, ['websites.create', 'websites.update', 'websites.delete', 'websites.verify'], true) || str_ends_with($permission, '.view')) {
            return true;
        }
        try {
            $subscription = app(Subscriptions::class)->active($tenant, $websiteId);
        } catch (ValidationException) {
            return false;
        }
        if (in_array($permission, ['chatbots.use', 'knowledge.sync', 'keys.create'], true)) {
            $site = app(ProductWebsite::class)->selected($tenant, $websiteId);
            if (! $site || ! app(WebsiteClaims::class)->current($site)) {
                return false;
            }
        }
        $required = ProductFeature::where('product_id', $subscription->product_id)->whereHas('permissions', fn ($q) => $q->where('code', $permission))->pluck('code');
        $values = $subscription->limits ?? [];
        foreach ($required as $code) {
            $key = array_search($code, ProductCatalog::MAP, true);
            if ($key === false || (int) ($values[$key] ?? 0) <= 0) {
                return false;
            }
        }

        return true;
    }

    public function requireRuntime(Organization $tenant, string $permission, ?string $websiteId = null): void
    {
        if (! $this->runtime($tenant, $permission, $websiteId)) {
            throw ValidationException::withMessages(['access' => 'This organization or module is disabled by the platform.']);
        }
    }

    public function membership(User $user, Organization $tenant): ?OrganizationMembership
    {
        return $tenant->memberships()->where('user_id', $user->id)->where('is_active', true)->first();
    }

    public function console(User $user): bool
    {
        return $this->super($user) || $this->platform($user, 'platform.roles.view') || $this->platform($user, 'platform.roles.manage');
    }

    /** @return list<string> */
    public function platformBudget(User $user): array
    {
        $codes = $this->super($user) ? array_keys(Catalog::platform()) : $user->platformRole?->delegablePermissions()->pluck('code')->all() ?? [];

        return array_values(array_unique(array_merge([], ...array_map(Catalog::platformEquivalents(...), $codes))));
    }

    public function lowerPlatform(User $actor, ?PlatformRole $role, ?User $target = null): bool
    {
        if ($target?->id === $actor->id) {
            return false;
        }
        if ($this->super($actor)) {
            return true;
        }
        $own = $actor->platformRole;
        if (! $own || ! $actor->is_active || ($target && $target->platformRole && ($target->platformRole->rank <= $own->rank || array_diff($target->platformRole->permissions()->pluck('code')->all(), $this->platformBudget($actor)) !== []))) {
            return false;
        }

        return ! $role || (! $role->is_system && ! $role->archived_at && $role->rank > $own->rank && array_diff($role->permissions()->pluck('code')->all(), $this->platformBudget($actor)) === []);
    }

    /** @return list<array{key:string,label:string,href:string,icon:string,section:string}> */
    public function navigation(User $user): array
    {
        $items = [];
        foreach (DB::table('workspace_menus')->where('enabled', true)->orderBy('position')->orderBy('key')->get() as $menu) {
            $definition = config('access.menus.'.$menu->key);
            if (! is_array($definition)) {
                continue;
            }$permission = $definition['permission'] ?? null;
            if ($permission === 'access-console' ? ! $this->console($user) : ($permission && ! $this->platform($user, $permission))) {
                continue;
            }
            $alternatives = $definition['any_permissions'] ?? null;
            if (is_array($alternatives)) {
                $allowed = false;
                foreach ($alternatives as $code) {
                    if (is_string($code) && $this->platform($user, $code)) {
                        $allowed = true;
                        break;
                    }
                }
                if (! $allowed) {
                    continue;
                }
            }
            $items[] = ['key' => $menu->key, 'label' => $menu->label, 'href' => $definition['href'], 'icon' => $definition['icon'], 'section' => $definition['section']];
        }

        $security = array_values(array_filter($items, fn ($item) => $item['key'] === 'security'));
        $items = array_values(array_filter($items, fn ($item) => $item['key'] !== 'security'));
        if ($security !== []) {
            $security[0]['section'] = 'Workspace';
            $index = array_search('overview', array_column($items, 'key'), true);
            array_splice($items, $index === false ? 0 : $index + 1, 0, $security);
        }
        foreach ($items as &$item) {
            if (in_array($item['key'], ['users', 'roles', 'access', 'invitations', 'audit', 'access-controls'], true)) {
                $item['section'] = 'Users & Access';
            }
        }
        unset($item);

        return $items;
    }
}
