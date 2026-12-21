<?php

namespace App\Services;

use App\Access\Catalog;
use App\Models\AccessInvitation;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\Permission;
use App\Models\PlatformRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccessManagement
{
    public function __construct(private Access $access) {}

    public function require(User $actor, ?Organization $org, string $action): void
    {
        abort_unless($org ? $this->access->organization($actor, $org, $action) : $this->access->platform($actor, 'platform.'.$action), 403);
    }

    /** @return list<string> */
    public function budget(User $actor, ?Organization $org): array
    {
        if (! $org) {
            return $this->access->platformBudget($actor);
        }
        $ceiling = array_values(array_filter($org->allowedPermissions()->pluck('code')->all(), fn ($code) => $this->access->entitled($org, $code)));
        if ($this->access->platform($actor, 'platform.organizations.manage')) {
            // Governance cannot manufacture a customer-content membership.
            // Only authority granted through an existing tenant membership may
            // delegate private content; support sessions never grant delegation.
            $memberCodes = $this->access->membership($actor, $org)?->role?->permissions()->pluck('code')->all() ?? [];

            return array_values(array_filter($ceiling, fn ($code) => ! Catalog::privateOrganizationPermission($code) || in_array($code, $memberCodes, true)));
        }

        return array_values(array_intersect($ceiling, $this->access->membership($actor, $org)?->role?->permissions()->pluck('code')->all() ?? []));
    }

    public function rank(User $actor, ?Organization $org): int
    {
        if ($this->access->super($actor) || ($org && $this->access->platform($actor, 'platform.organizations.manage'))) {
            return -1;
        }

        return $org ? ($this->access->membership($actor, $org)?->role->rank ?? PHP_INT_MAX) : ($actor->platformRole->rank ?? PHP_INT_MAX);
    }

    public function eligible(User $actor, ?Organization $org, PlatformRole|OrganizationRole $role): bool
    {
        if ($role->archived_at || ($org && (! $role instanceof OrganizationRole || $role->organization_id !== $org->id)) || (! $org && ! $role instanceof PlatformRole)) {
            return false;
        }
        if (! $org && $this->access->super($actor)) {
            return true;
        }

        return ! $role->is_system && $role->rank > $this->rank($actor, $org) && array_diff($role->permissions()->pluck('code')->all(), $this->budget($actor, $org)) === [];
    }

    public function manageable(User $actor, ?Organization $org, PlatformRole|OrganizationRole $role): bool
    {
        if (! $org) {
            return ! $role->is_system && $this->access->lowerPlatform($actor, $role);
        }
        if (! $role instanceof OrganizationRole || $role->organization_id !== $org->id || $role->is_system) {
            return false;
        }
        if ($this->access->platform($actor, 'platform.organizations.manage')) {
            return true;
        }
        $own = $this->access->membership($actor, $org)?->role;

        return $own && $role->rank > $own->rank && array_diff($role->permissions()->pluck('code')->all(), $own->permissions()->pluck('code')->all()) === [];
    }

    /** @param array<string,mixed> $data */
    public function saveRoleDetails(User $actor, ?Organization $org, array $data, PlatformRole|OrganizationRole|null $role = null): void
    {
        $this->persistRole($actor, $org, $data, $role, 'details');
    }

    /** @param array<string,mixed> $data */
    public function saveRolePermissions(User $actor, ?Organization $org, array $data, PlatformRole|OrganizationRole $role): void
    {
        $this->persistRole($actor, $org, $data, $role, 'permissions');
    }

    /** @param array<string,mixed> $data */
    public function saveRole(User $actor, ?Organization $org, array $data, PlatformRole|OrganizationRole|null $role = null): void
    {
        $this->persistRole($actor, $org, $data, $role, 'all');
    }

    /** @param array<string,mixed> $data */
    private function persistRole(User $actor, ?Organization $org, array $data, PlatformRole|OrganizationRole|null $role, string $part): void
    {
        $this->require($actor, $org, $org ? ($role ? 'roles.update' : 'roles.create') : 'roles.manage');
        DB::transaction(function () use ($actor, $org, $data, $role, $part): void {
            if ($org) {
                Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            } else {
                PlatformRole::where('key', 'super_admin')->lockForUpdate()->firstOrFail();
            }
            if ($role) {
                $role->refresh();
                abort_if($part !== 'all' && $role->archived_at, 403);
                abort_unless($this->manageable($actor, $org, $role), 403);
            }
            if ($part === 'details') {
                $data['permissions'] = $role ? $role->permissions()->pluck('code')->all() : ($org ? ['workspace.view'] : []);
                $data['delegable_permissions'] = $role instanceof PlatformRole ? $role->delegablePermissions()->pluck('code')->all() : [];
            } elseif ($part === 'permissions') {
                assert($role !== null);
                $data = [...$data, ...$role->only('key', 'name', 'rank', 'description')];
            }
            $codes = $data['permissions'];
            $budget = $this->budget($actor, $org);
            if ($role && $org) {
                $budget = array_values(array_unique([...$budget, ...$role->permissions()->pluck('code')->all()]));
            }
            if (array_diff($codes, $budget) !== [] || ($data['rank'] <= $this->rank($actor, $org)) || in_array('platform.access.manage', $codes, true)) {
                throw ValidationException::withMessages(['permissions' => 'Permissions and rank must remain within your delegation limits.']);
            }
            if ($org && ! in_array('workspace.view', $codes, true)) {
                throw ValidationException::withMessages(['permissions' => 'Workspace viewing is required for customer roles.']);
            }
            $delegable = $org ? [] : ($data['delegable_permissions'] ?? []);
            if (array_diff($delegable, $codes) !== []) {
                throw ValidationException::withMessages(['delegable_permissions' => 'Delegable permissions must be a subset of role permissions.']);
            }
            $query = $org ? $org->roles() : PlatformRole::query();
            if ($query->where('key', $data['key'])->when($role, fn ($q) => $q->where('id', '!=', $role->id))->exists()) {
                throw ValidationException::withMessages(['key' => 'This role key already exists.']);
            }
            if ($role && $role->key !== $data['key']) {
                throw ValidationException::withMessages(['key' => 'Role keys are immutable.']);
            }
            $before = $role?->permissions()->pluck('code')->all() ?? [];
            $values = ['key' => $data['key'], 'name' => $data['name'], 'rank' => $data['rank'], 'description' => $data['description'] ?? null];
            if ($role) {
                $role->update($values);
            } else {
                $role = $org ? $org->roles()->create($values) : PlatformRole::create($values);
            }
            $scope = $org ? 'organization' : 'platform';
            $ids = Permission::where('scope', $scope)->whereIn('code', $codes)->pluck('id');
            if ($ids->count() !== count($codes)) {
                throw ValidationException::withMessages(['permissions' => 'Unknown permission or incorrect scope.']);
            }
            if ($part !== 'details' || $before === []) {
                $role->permissions()->sync($ids);
            }
            if ($part !== 'details' && $role instanceof PlatformRole) {
                $role->delegablePermissions()->sync(Permission::where('scope', 'platform')->whereIn('code', $delegable)->pluck('id'));
            }
            if ($org && $part !== 'details' && $before !== $codes) {
                $org->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }
            Audit::record($actor, $org, 'access.role.saved', (string) $role->id, ['scope' => $scope, 'before' => $before, 'after' => $codes]);
        });
    }

    public function archive(User $actor, ?Organization $org, PlatformRole|OrganizationRole $role): void
    {
        $this->require($actor, $org, $org ? 'roles.archive' : 'roles.manage');
        DB::transaction(function () use ($actor, $org, $role): void {
            if ($org) {
                Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            } else {
                PlatformRole::where('key', 'super_admin')->lockForUpdate()->firstOrFail();
            }
            $role->refresh();
            abort_unless($this->manageable($actor, $org, $role), 403);
            $assigned = $role instanceof OrganizationRole ? $role->memberships()->exists() : $role->users()->exists();
            $pending = AccessInvitation::whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->where($org ? 'organization_role_id' : 'platform_role_id', $role->id)->exists();
            if ($assigned || $pending) {
                throw ValidationException::withMessages(['role' => 'Reassign members and revoke pending invitations before archiving.']);
            }
            $role->forceFill(['archived_at' => now()])->save();
            Audit::record($actor, $org, 'access.role.archived', (string) $role->id);
        });
    }

    public function assign(User $actor, ?Organization $org, User $target, PlatformRole|OrganizationRole|null $role): void
    {
        $this->require($actor, $org, $org ? 'members.assign' : 'roles.assign');
        DB::transaction(function () use ($actor, $org, $target, $role): void {
            if ($org) {
                Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            } else {
                PlatformRole::where('key', 'super_admin')->lockForUpdate()->firstOrFail();
            }
            $actor->refresh();
            $target->refresh();
            $role?->refresh();
            abort_if($actor->id === $target->id, 403, 'You cannot change your own authority.');
            if (! $target->is_active || ! $target->hasVerifiedEmail()) {
                throw ValidationException::withMessages(['role_id' => 'An active verified account is required.']);
            }
            if ($role && ! $this->eligible($actor, $org, $role)) {
                abort(403);
            }
            if ($org) {
                $membership = $org->memberships()->where('user_id', $target->id)->lockForUpdate()->firstOrFail();
                abort_unless($role instanceof OrganizationRole && $this->manageable($actor, $org, $membership->role), 403);
                $before = $membership->role_id;
                $org->users()->updateExistingPivot($target->id, ['role_id' => $role->id]);
                $org->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            } else {
                abort_unless($this->access->lowerPlatform($actor, $role, $target), 403);
                $this->protectLastSuper($target);
                $before = $target->platform_role_id;
                $target->forceFill(['platform_role_id' => $role?->id])->save();
            }
            Audit::record($actor, $org, 'access.assignment.changed', (string) $target->id, ['before_role_id' => $before, 'after_role_id' => $role?->id]);
        });
    }

    public function status(User $actor, ?Organization $org, User $target, bool $active): void
    {
        $this->require($actor, $org, $org ? 'members.suspend' : 'users.suspend');
        DB::transaction(function () use ($actor, $org, $target, $active): void {
            if ($org) {
                Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            } else {
                PlatformRole::where('key', 'super_admin')->lockForUpdate()->firstOrFail();
            }
            $actor->refresh();
            $target->refresh();
            abort_if($actor->id === $target->id, 403);
            if ($org) {
                $membership = $org->memberships()->where('user_id', $target->id)->firstOrFail();
                abort_unless($this->manageable($actor, $org, $membership->role), 403);
                $org->users()->updateExistingPivot($target->id, ['is_active' => $active]);
                $org->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            } else {
                abort_unless($this->access->lowerPlatform($actor, null, $target), 403);
                if (! $active) {
                    $this->protectLastSuper($target);
                    $this->protectOwners($target);
                    foreach ($target->organizations as $organization) {
                        $organization->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                    }
                }$target->forceFill(['is_active' => $active, 'remember_token' => null])->save();
            }
            Audit::record($actor, $org, $active ? 'access.reactivated' : 'access.suspended', (string) $target->id);
        });
    }

    private function protectOwners(User $target): void
    {
        foreach ($target->organizations()->orderBy('organizations.id')->get() as $org) {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $membership = $org->memberships()->where('user_id', $target->id)->with('role')->firstOrFail();
            if ($membership->role->is_system && $org->memberships()->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->whereHas('user', fn ($q) => $q->where('is_active', true))->count() <= 1) {
                throw ValidationException::withMessages(['active' => 'The last active organization owner cannot be suspended.']);
            }
        }
    }

    private function protectLastSuper(User $target): void
    {
        if ($target->platformRole?->key === 'super_admin' && User::where('platform_role_id', $target->platform_role_id)->where('is_active', true)->count() <= 1) {
            throw ValidationException::withMessages(['role_id' => 'The last active super administrator is protected.']);
        }
    }
}
