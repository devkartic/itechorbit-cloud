<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\PlatformRole;
use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PlatformRolesSeeder extends Seeder
{
    public const ROLES = [
        ['id' => 1, 'key' => 'super_admin', 'name' => 'Super admin', 'is_system' => true, 'rank' => 0],
        ['id' => 2, 'key' => 'cloud_admin', 'name' => 'Cloud admin', 'is_system' => false, 'rank' => 10],
    ];

    private const CLOUD_ADMIN_PERMISSIONS = [
        'platform.view', 'platform.plan.manage', 'platform.subscriptions.manage',
        'platform.organizations.manage', 'platform.organization-roles.manage',
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::ROLES as $definition) {
                $byId = PlatformRole::whereKey($definition['id'])->lockForUpdate()->first();
                $byKey = PlatformRole::where('key', $definition['key'])->lockForUpdate()->first();
                if (($byId && $byId->key !== $definition['key']) || ($byKey && (int) $byKey->id !== $definition['id'])) {
                    throw new DomainException('Platform role IDs conflict with the initialization defaults. Existing roles were preserved; review the role mapping before initialization.');
                }
                if ($byId) {
                    if ($byId->archived_at !== null) {
                        throw new DomainException('A required platform role is archived. Initialization does not reactivate existing roles.');
                    }

                    // Labels, rank, flags and permission customizations belong to the operator.
                    continue;
                }
                $role = new PlatformRole;
                $role->forceFill([...$definition, 'archived_at' => null, 'description' => null])->save();
                if ($role->key === 'cloud_admin') {
                    $permissions = Permission::where('scope', 'platform')->whereIn('code', self::CLOUD_ADMIN_PERMISSIONS)->pluck('id');
                    if ($permissions->count() !== count(self::CLOUD_ADMIN_PERMISSIONS)) {
                        throw new DomainException('Required platform permissions are missing. Run the database migrations before initialization.');
                    }
                    $role->permissions()->sync($permissions);
                }
            }
        }, 3);
    }
}
