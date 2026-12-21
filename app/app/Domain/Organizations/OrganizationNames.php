<?php

namespace App\Domain\Organizations;

use App\Models\Organization;
use App\Models\User;
use App\Support\ResourceNames;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class OrganizationNames
{
    public function display(string $name, string $field = 'name'): string
    {
        return ResourceNames::display($name, 'organization', $field);
    }

    public function normalized(string $name): string
    {
        return ResourceNames::key($name);
    }

    public function forOwner(User $owner, string $name, ?string $except = null, string $field = 'name'): string
    {
        $this->requireTransaction();
        $name = $this->display($name, $field);
        User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
        // A locking read sees committed names even when the caller already opened a repeatable-read snapshot.
        $organizations = $this->owned($owner->id)->orderBy('organizations.id')->lockForUpdate()->get();
        foreach ($organizations as $organization) {
            if ($organization->id !== $except && $this->normalized($organization->name) === $this->normalized($name)) {
                throw ValidationException::withMessages([$field => 'This owner already has an organization with this name. Choose a different name.']);
            }
        }

        return $name;
    }

    public function forOrganization(Organization $organization, string $name): string
    {
        $this->requireTransaction();
        $name = $this->display($name);
        if ($this->normalized($organization->name) === $this->normalized($name)) {
            return $name;
        }
        $ownerIds = $organization->memberships()->whereHas('role', fn ($query) => $query->where('key', 'owner'))->orderBy('user_id')->lockForUpdate()->pluck('user_id');
        foreach ($ownerIds as $ownerId) {
            $this->forOwner(User::findOrFail($ownerId), $name, $organization->id);
        }

        return $name;
    }

    /** @return list<array{owner_id:int,name:string,organization_ids:list<string>}> */
    public function duplicates(): array
    {
        $ownerIds = DB::table('organization_user')->join('organization_roles', 'organization_roles.id', '=', 'organization_user.role_id')
            ->where('organization_roles.key', 'owner')->distinct()->orderBy('organization_user.user_id')->pluck('organization_user.user_id');
        $duplicates = [];
        foreach ($ownerIds as $ownerId) {
            $groups = [];
            foreach ($this->owned($ownerId)->orderBy('organizations.id')->get() as $organization) {
                $key = $this->normalized($organization->name);
                $groups[$key] ??= ['owner_id' => $ownerId, 'name' => Str::squish($organization->name), 'organization_ids' => []];
                $groups[$key]['organization_ids'][] = $organization->id;
            }
            foreach ($groups as $group) {
                if (count($group['organization_ids']) > 1) {
                    $duplicates[] = $group;
                }
            }
        }

        return $duplicates;
    }

    private function owned(int $ownerId): Builder
    {
        return DB::table('organizations')->join('organization_user', 'organization_user.organization_id', '=', 'organizations.id')
            ->join('organization_roles', 'organization_roles.id', '=', 'organization_user.role_id')
            ->whereColumn('organization_roles.organization_id', 'organizations.id')
            ->where('organization_user.user_id', $ownerId)->where('organization_roles.key', 'owner')
            ->select('organizations.id', 'organizations.name');
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Organization name changes must be checked inside their write transaction.');
        }
    }
}
