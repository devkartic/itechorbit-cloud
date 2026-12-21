<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\BootstrapAdministrator;
use Database\Seeders\CloudDevelopmentUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CloudResetTest extends TestCase
{
    // No enclosing transaction: migrate:fresh intentionally exercises real DDL.
    // tests/bootstrap.php requires an isolated, randomly named test schema/user.
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        config(['cloud.bootstrap_admin_password' => 'Initialization!Only-Test9']);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_reset_is_preview_only_by_default(): void
    {
        $user = User::factory()->create();
        $this->artisan('cloud:reset')->assertSuccessful();
        $this->assertNotNull($user->fresh());
    }

    public function test_reset_is_blocked_in_production_and_staging(): void
    {
        $user = User::factory()->create();
        foreach (['production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            $this->artisan('cloud:reset', ['--apply' => true])->assertFailed();
        }
        $this->assertNotNull($user->fresh());
    }

    public function test_reset_rejects_noninteractive_execution(): void
    {
        $user = User::factory()->create();
        $this->artisan('cloud:reset', ['--apply' => true, '--no-interaction' => true])->assertFailed();
        $this->assertNotNull($user->fresh());
    }

    public function test_wrong_database_confirmation_cancels_reset(): void
    {
        $user = User::factory()->create();
        $this->artisan('cloud:reset', ['--apply' => true])
            ->expectsQuestion('Type the exact database name to confirm deletion', 'wrong_database')
            ->assertSuccessful();
        $this->assertNotNull($user->fresh());
    }

    public function test_declining_final_confirmation_cancels_reset(): void
    {
        $user = User::factory()->create();
        $this->artisan('cloud:reset', ['--apply' => true])
            ->expectsQuestion('Type the exact database name to confirm deletion', DB::connection()->getDatabaseName())
            ->expectsConfirmation('Delete all data in this database and initialize Cloud?', 'no')
            ->assertSuccessful();
        $this->assertNotNull($user->fresh());
    }

    public function test_confirmed_development_reset_rebuilds_required_data_and_both_cloud_users(): void
    {
        config(['cloud.bootstrap_admin_password' => null]);
        $previousUser = User::factory()->create(['email' => 'removed@example.com']);
        Organization::create(['name' => 'Remove this organization']);
        $this->artisan('cloud:reset', ['--apply' => true])
            ->expectsQuestion('Type the exact database name to confirm deletion', DB::connection()->getDatabaseName())
            ->expectsConfirmation('Delete all data in this database and initialize Cloud?', 'yes')
            ->assertSuccessful();
        $this->assertDatabaseCount('users', 2);
        $super = User::where('email', BootstrapAdministrator::EMAIL)->firstOrFail();
        $cloud = User::where('email', 'dev.kartic@gmail.com')->firstOrFail();
        $this->assertSame('super_admin', $super->platformRole->key);
        $this->assertSame('cloud_admin', $cloud->platformRole->key);
        foreach ([$super, $cloud] as $user) {
            $this->assertGreaterThan($previousUser->id, $user->id);
            $this->assertTrue(Hash::check(CloudDevelopmentUsersSeeder::PASSWORD, $user->password));
            $this->assertTrue($user->hasVerifiedEmail());
            $this->assertNull($user->two_factor_secret);
            $this->assertGreaterThan(0, $user->auth_version);
        }
        foreach (['organizations', 'organization_user', 'organization_roles', 'websites', 'pro_ac_chatbots', 'pro_ac_knowledge_sources', 'subscriptions', 'purchase_requests', 'api_keys', 'pro_ac_widget_sessions', 'password_reset_tokens', 'sessions', 'jobs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('access_roles', ['key' => 'cloud_admin']);
        $this->assertDatabaseHas('permissions', ['code' => 'platform.access.manage']);
        $this->assertDatabaseHas('workspace_menus', ['key' => 'access']);
        $this->assertDatabaseCount('plans', 3);
        $this->assertDatabaseCount('trial_campaigns', 1);
        $this->assertGreaterThan(0, $super->auth_version);
    }
}
