<?php

namespace App\Services;

use App\Access\Catalog;
use App\Models\Organization;
use App\Models\Permission;

final class OrganizationDefaults
{
    public function create(Organization $organization): void
    {
        $permissions = Permission::where('scope', 'organization')->pluck('id', 'code');
        $organization->allowedPermissions()->sync($permissions->values()->all());
        foreach (['owner' => ['Organization owner', 0, array_keys(Catalog::organization())], 'admin' => ['Organization admin', 10, Catalog::expand(['view', 'manage', 'members'])], 'member' => ['Organization member', 20, Catalog::expand(['view'])]] as $key => [$name,$rank,$codes]) {
            $role = $organization->roles()->create(['key' => $key, 'name' => $name, 'rank' => $rank]);
            if ($key === 'owner') {
                $role->forceFill(['is_system' => true])->save();
            }
            $role->permissions()->sync(collect($codes)->map(fn ($code) => $permissions[$code])->all());
        }
    }
}
