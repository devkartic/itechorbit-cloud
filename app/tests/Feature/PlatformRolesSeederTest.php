<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\PlatformRole;
use Database\Seeders\PlatformRolesSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformRolesSeederTest extends TestCase
{
    use RefreshDatabase;

    private function removeDefaults(): void
    {
        foreach (PlatformRole::whereIn('key', ['super_admin', 'cloud_admin'])->get() as $role) {
            $role->permissions()->detach();
            $role->delegablePermissions()->detach();
            $role->delete();
        }
    }

    public function test_missing_roles_are_created_before_users_with_fixed_ids_and_default_permissions(): void
    {
        $this->removeDefaults();
        $this->artisan('cloud:initialize')->assertSuccessful();
        $this->assertDatabaseHas('access_roles', ['id' => 1, 'key' => 'super_admin', 'name' => 'Super admin', 'rank' => 0, 'is_system' => true, 'archived_at' => null]);
        $this->assertDatabaseHas('access_roles', ['id' => 2, 'key' => 'cloud_admin', 'name' => 'Cloud admin', 'rank' => 10, 'is_system' => false, 'archived_at' => null]);
        $this->assertDatabaseHas('users', ['email' => 'kartic.gharami@gmail.com', 'platform_role_id' => 1]);
        $this->assertDatabaseHas('users', ['email' => 'dev.kartic@gmail.com', 'platform_role_id' => 2]);
        $cloud = PlatformRole::findOrFail(2);
        $this->assertEqualsCanonicalizing(['platform.view', 'platform.plan.manage', 'platform.subscriptions.manage', 'platform.organizations.manage', 'platform.organization-roles.manage'], $cloud->permissions()->pluck('code')->all());
        $this->assertFalse($cloud->permissions()->where('code', 'platform.access.manage')->exists());
    }

    public function test_reseeding_preserves_role_metadata_permissions_and_delegation(): void
    {
        $role = PlatformRole::where('key', 'cloud_admin')->firstOrFail();
        $role->update(['name' => 'Custom Cloud operator', 'rank' => 25, 'description' => 'Operator-defined role']);
        $permissions = Permission::where('code', 'platform.view')->pluck('id');
        $role->permissions()->sync($permissions);
        $role->delegablePermissions()->sync($permissions);
        $before = $role->fresh()->getAttributes();
        $this->seed(PlatformRolesSeeder::class);
        $this->seed(PlatformRolesSeeder::class);
        $this->assertSame($before, $role->fresh()->getAttributes());
        $this->assertSame(['platform.view'], $role->permissions()->pluck('code')->all());
        $this->assertSame(['platform.view'], $role->delegablePermissions()->pluck('code')->all());
        $this->assertSame(1, PlatformRole::where('key', 'cloud_admin')->count());
        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_occupied_default_id_blocks_initialization_without_renumbering(): void
    {
        $this->removeDefaults();
        $role = new PlatformRole;
        $role->forceFill(['id' => 1, 'key' => 'custom', 'name' => 'Existing custom role', 'rank' => 30])->save();
        $before = $role->fresh()->getAttributes();
        $this->artisan('cloud:initialize')->assertFailed();
        $this->assertSame($before, $role->fresh()->getAttributes());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('access_roles', ['key' => 'super_admin']);
    }

    public function test_a_role_key_at_another_id_blocks_and_rolls_back_new_roles(): void
    {
        $this->removeDefaults();
        $role = new PlatformRole;
        $role->forceFill(['id' => 9, 'key' => 'cloud_admin', 'name' => 'Existing Cloud admin', 'rank' => 10])->save();
        $this->artisan('cloud:initialize')->assertFailed();
        $this->assertDatabaseHas('access_roles', ['id' => 9, 'key' => 'cloud_admin']);
        $this->assertDatabaseMissing('access_roles', ['id' => 1]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_missing_permissions_roll_back_new_roles(): void
    {
        $this->removeDefaults();
        Permission::where('code', 'platform.organization-roles.manage')->delete();
        try {
            app(PlatformRolesSeeder::class)->run();
            $this->fail('Role creation requires its permission catalog.');
        } catch (DomainException) {
            $this->assertDatabaseMissing('access_roles', ['id' => 1]);
            $this->assertDatabaseMissing('access_roles', ['id' => 2]);
        }
    }

    public function test_archived_roles_are_not_silently_reactivated(): void
    {
        PlatformRole::where('key', 'cloud_admin')->firstOrFail()->forceFill(['archived_at' => now()])->save();
        $this->artisan('cloud:initialize')->assertFailed();
        $this->assertNotNull(PlatformRole::where('key', 'cloud_admin')->firstOrFail()->archived_at);
        $this->assertDatabaseCount('users', 0);
    }
}
