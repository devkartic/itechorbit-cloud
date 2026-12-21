<?php

namespace Tests\Feature;

use App\Access\Catalog;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Services\Access;
use App\Services\BootstrapAdministrator;
use Database\Seeders\CloudDevelopmentUsersSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CloudInitializationTest extends TestCase
{
    use RefreshDatabase;

    public function test_development_initialization_seeds_both_cloud_users_and_required_defaults(): void
    {
        config(['cloud.bootstrap_admin_password' => 'Initialization!Only-Test9']);
        $this->artisan('cloud:initialize')->assertSuccessful();
        $this->assertDatabaseCount('users', 2);
        $user = User::where('email', BootstrapAdministrator::EMAIL)->firstOrFail();
        $cloud = User::where('email', 'dev.kartic@gmail.com')->firstOrFail();
        $this->assertSame('cloud_admin', $cloud->platformRole->key);
        $this->assertTrue($cloud->is_active);
        $this->assertTrue($cloud->hasVerifiedEmail());
        $this->assertTrue(Hash::check(CloudDevelopmentUsersSeeder::PASSWORD, $cloud->password));
        $this->assertNull($cloud->two_factor_secret);
        $this->assertFalse(app(Access::class)->super($cloud));
        $this->assertFalse(app(Access::class)->platform($cloud, 'platform.access.manage'));
        $this->assertSame(BootstrapAdministrator::EMAIL, $user->email);
        $this->assertTrue(Hash::check(CloudDevelopmentUsersSeeder::PASSWORD, $user->password));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertNull($user->two_factor_secret);
        $this->assertGreaterThan(0, $user->auth_version);
        foreach (array_keys(Catalog::platform()) as $permission) {
            $this->assertTrue(app(Access::class)->platform($user, $permission));
        }
        $this->assertDatabaseCount('organizations', 0);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('plans', 3);
        $this->assertDatabaseCount('trial_campaigns', 1);
        $this->assertDatabaseHas('workspace_menus', ['key' => 'security']);
        $this->withSession(['auth.version' => $user->auth_version])->actingAs($user)->get('/administration')->assertRedirect('/settings/security');
    }

    public function test_reinitialization_preserves_accounts_mfa_customizations_and_customer_data(): void
    {
        config(['cloud.bootstrap_admin_password' => 'Initialization!Only-Test9']);
        $this->artisan('cloud:initialize')->assertSuccessful();
        $admin = User::where('email', BootstrapAdministrator::EMAIL)->firstOrFail();
        $cloud = User::where('email', 'dev.kartic@gmail.com')->firstOrFail();
        $cloud->forceFill(['two_factor_secret' => encrypt('cloud-admin-secret'), 'two_factor_confirmed_at' => now()])->save();
        $cloudBefore = $cloud->fresh()->getAttributes();
        $admin->forceFill(['two_factor_secret' => encrypt('existing-secret'), 'two_factor_recovery_codes' => encrypt('["saved-code"]'), 'two_factor_confirmed_at' => now()])->save();
        $before = $admin->fresh()->getAttributes();
        $other = User::factory()->create();
        $organization = Organization::create(['name' => 'Keep customer organization']);
        Plan::where('code', 'standard')->update(['name' => 'Custom plan']);
        DB::table('workspace_menus')->where('key', 'security')->update(['enabled' => false]);
        $counts = [DB::table('plan_versions')->count(), DB::table('audit_events')->count()];
        config(['cloud.bootstrap_admin_password' => null]);
        $this->artisan('cloud:initialize')->assertSuccessful();
        $this->assertSame($before, $admin->fresh()->getAttributes());
        $this->assertSame($cloudBefore, $cloud->fresh()->getAttributes());
        $this->assertNotNull($other->fresh());
        $this->assertNotNull($organization->fresh());
        $this->assertDatabaseHas('plans', ['code' => 'standard', 'name' => 'Custom plan']);
        $this->assertDatabaseHas('workspace_menus', ['key' => 'security', 'enabled' => false]);
        $this->assertSame($counts, [DB::table('plan_versions')->count(), DB::table('audit_events')->count()]);
    }

    public function test_missing_or_weak_production_password_cannot_create_the_administrator(): void
    {
        $this->app->instance('env', 'production');
        foreach ([null, 'weak', 'onlylowercasepassword1234'] as $password) {
            config(['cloud.bootstrap_admin_password' => $password]);
            $this->artisan('cloud:initialize')->assertFailed();
            $this->assertDatabaseCount('users', 0);
        }
    }

    public function test_initialization_does_not_promote_or_reverify_an_existing_account(): void
    {
        $user = User::factory()->unverified()->create(['email' => BootstrapAdministrator::EMAIL]);
        $before = $user->fresh()->getAttributes();
        config(['cloud.bootstrap_admin_password' => 'Initialization!Only-Test9']);
        $this->artisan('cloud:initialize')->assertFailed();
        $this->assertSame($before, $user->fresh()->getAttributes());
    }

    public function test_cloud_admin_email_collision_rolls_back_all_new_seed_accounts(): void
    {
        $existing = User::factory()->create(['email' => 'dev.kartic@gmail.com']);
        $before = $existing->fresh()->getAttributes();
        $this->artisan('cloud:initialize')->assertFailed();
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($before, $existing->fresh()->getAttributes());
        $this->assertDatabaseMissing('users', ['email' => BootstrapAdministrator::EMAIL]);
    }

    public function test_staging_and_production_initialize_only_the_strong_password_bootstrap_account(): void
    {
        foreach (['staging', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            config(['cloud.bootstrap_admin_password' => 'Initialization!Only-Test9']);
            $this->artisan('cloud:initialize')->assertSuccessful();
            $this->assertDatabaseCount('users', 1);
            $user = User::sole();
            $this->assertTrue(Hash::check('Initialization!Only-Test9', $user->password));
            $this->assertFalse(Hash::check(CloudDevelopmentUsersSeeder::PASSWORD, $user->password));
            $this->assertSame('super_admin', $user->platformRole->key);
            $this->assertDatabaseMissing('users', ['email' => 'dev.kartic@gmail.com']);
        }
    }

    public function test_direct_development_seeder_cannot_run_outside_development_environments(): void
    {
        foreach (['staging', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            try {
                app(CloudDevelopmentUsersSeeder::class)->run();
                $this->fail('Development users must not be created outside development.');
            } catch (DomainException) {
                $this->assertDatabaseCount('users', 0);
            }
        }
    }
}
