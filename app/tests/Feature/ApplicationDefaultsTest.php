<?php

namespace Tests\Feature;

use App\Access\ApiScopes;
use App\Access\Catalog;
use App\Domain\Plans\ProductCatalog;
use App\Models\ApiKey;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\User;
use App\Services\ApplicationDefaultsCheck;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApplicationDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private function clearFunctionalData(): void
    {
        foreach (['trial_campaigns', 'plan_entitlements', 'plan_versions', 'plans', 'feature_permissions', 'product_features', 'products', 'role_delegable_permissions', 'role_permissions', 'access_roles', 'permissions', 'workspace_menus', 'api_scopes'] as $table) {
            DB::table($table)->delete();
        }
    }

    public function test_seed_rebuilds_functional_data_without_migrations_or_customer_records(): void
    {
        $migrations = DB::table('migrations')->get()->toJson();
        $this->clearFunctionalData();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($migrations, DB::table('migrations')->get()->toJson());
        $this->assertEqualsCanonicalizing(ApiScopes::ALL, DB::table('api_scopes')->pluck('code')->all());
        $this->assertDatabaseCount('permissions', count(Catalog::platform()) + count(Catalog::organization()));
        foreach (['users', 'organizations', 'organization_roles', 'organization_user', 'websites', 'purchase_requests', 'payment_transactions', 'subscriptions', 'usage_periods', 'pro_ac_chatbots', 'pro_ac_knowledge_sources'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame([], app(ApplicationDefaultsCheck::class)->inspect()['errors']);
        $this->artisan('cloud:check-initialization')->assertSuccessful();
    }

    public function test_cloud_initialization_creates_accounts_after_complete_defaults(): void
    {
        $this->clearFunctionalData();
        $this->artisan('cloud:initialize')->assertSuccessful();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('users', ['email' => 'kartic.gharami@gmail.com', 'platform_role_id' => 1]);
        $this->assertDatabaseHas('users', ['email' => 'dev.kartic@gmail.com', 'platform_role_id' => 2]);
        $this->artisan('cloud:check-initialization')->assertSuccessful();
    }

    public function test_approved_prices_and_limits_match_their_published_versions(): void
    {
        $this->seed(DatabaseSeeder::class);
        foreach (['standard' => [500, 1000, 50], 'business' => [800, 2000, 100], 'pro' => [1000, 3000, 150]] as $code => [$price, $responses, $pages]) {
            $plan = Plan::where('code', $code)->firstOrFail();
            $version = $plan->versions()->latest('version')->firstOrFail();
            $this->assertSame($price, $plan->price_minor);
            $this->assertSame($price, $version->price_minor);
            $this->assertSame('USD', $plan->currency);
            $this->assertSame('USD', $version->currency);
            $this->assertSame('monthly', $plan->billing_cycle);
            $this->assertTrue($plan->is_active);
            $this->assertTrue($plan->is_public);
            $this->assertTrue($plan->is_purchasable);
            $this->assertSame($responses, $plan->limits['monthly_responses']);
            $this->assertSame($pages, $plan->limits['indexed_pages']);
            $this->assertSame(1, $plan->limits['websites']);
            $this->assertSame(1, $plan->limits['chatbots']);
            $this->assertSame(6, $plan->limits['sync_interval_hours']);
            foreach (['api_access', 'widget', 'branding', 'staff_roles', 'conversation_history'] as $feature) {
                $this->assertTrue(app(ProductCatalog::class)->values($version)[$feature]);
            }
        }
        $this->assertSame([], app(ApplicationDefaultsCheck::class)->inspect()['notices']);
        $versions = DB::table('plan_versions')->orderBy('id')->get()->toJson();
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('plans', 3);
        $this->assertSame($versions, DB::table('plan_versions')->orderBy('id')->get()->toJson());
    }

    public function test_permission_scope_conflict_rolls_back_initialization_without_creating_users(): void
    {
        Permission::where('code', 'platform.view')->update(['scope' => 'organization']);
        DB::table('workspace_menus')->where('key', 'security')->delete();
        $this->artisan('cloud:initialize')->assertFailed();
        $this->assertDatabaseHas('permissions', ['code' => 'platform.view', 'scope' => 'organization']);
        $this->assertDatabaseMissing('workspace_menus', ['key' => 'security']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_readiness_is_read_only_and_reports_missing_scopes_and_entitlements(): void
    {
        $this->seed(DatabaseSeeder::class);
        DB::table('api_scopes')->where('code', 'chat:write')->delete();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $version = $plan->versions()->latest('version')->firstOrFail();
        DB::table('plan_entitlements')->where('plan_version_id', $version->id)->limit(1)->delete();
        $counts = [DB::table('api_scopes')->count(), DB::table('plan_entitlements')->count()];
        $errors = implode(' ', app(ApplicationDefaultsCheck::class)->inspect()['errors']);
        $this->assertStringContainsString('Missing API scope: chat:write', $errors);
        $this->assertStringContainsString('Incomplete published entitlements for standard', $errors);
        $this->artisan('cloud:check-initialization')->assertFailed();
        $this->assertSame($counts, [DB::table('api_scopes')->count(), DB::table('plan_entitlements')->count()]);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('api_scopes', ['code' => 'chat:write']);
        // Immutable historical versions are reported, never silently reconstructed.
        $this->assertStringContainsString('Incomplete published entitlements', implode(' ', app(ApplicationDefaultsCheck::class)->inspect()['errors']));
    }

    public function test_reseeding_preserves_customer_accounts_role_customizations_and_plan_versions(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Customer data stays']);
        $permission = Permission::where('code', 'platform.view')->firstOrFail();
        $permission->update(['label' => 'Operator label']);
        DB::table('role_permissions')->where('role_id', 2)->delete();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $plan->update(['price_minor' => 22000, 'currency' => 'USD', 'name' => 'Custom Standard']);
        $versions = $plan->versions()->count();
        $this->seed(DatabaseSeeder::class);
        $this->assertNotNull($user->fresh());
        $this->assertNotNull($organization->fresh());
        $this->assertSame('Operator label', $permission->fresh()->label);
        $this->assertDatabaseMissing('role_permissions', ['role_id' => 2]);
        $this->assertSame(22000, $plan->fresh()->price_minor);
        $this->assertSame($versions, $plan->versions()->count());
    }

    public function test_supported_api_scopes_are_shared_by_seeding_and_model_validation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $key = new ApiKey(['scopes' => ApiScopes::ALL]);
        $this->assertSame(ApiScopes::ALL, $key->scopes);
        $this->expectException(\InvalidArgumentException::class);
        new ApiKey(['scopes' => ['admin:all']]);
    }

    public function test_readiness_reports_a_purchasable_plan_without_price(): void
    {
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $plan->versions()->latest('version')->firstOrFail()->update(['price_minor' => null, 'currency' => null]);
        $this->assertStringContainsString('Purchasable plan has no valid published price/currency: standard', implode(' ', app(ApplicationDefaultsCheck::class)->inspect()['errors']));
    }
}
