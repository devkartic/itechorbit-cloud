<?php

namespace Tests\Feature;

use App\Domain\Plans\ProductCatalog;
use App\Models\Plan;
use App\Models\Product;
use Database\Seeders\AiAssistantProductSeeder;
use Database\Seeders\SubscriptionPlansSeeder;
use Database\Seeders\WorkspaceMenusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InitializationCatalogSeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_and_plan_seeders_create_complete_defaults_when_missing(): void
    {
        $legacy = Product::where('code', 'ai-chatbot')->firstOrFail();
        $legacy->update(['code' => 'legacy-assistant']);
        foreach (Plan::where('product_id', $legacy->id)->get() as $plan) {
            $plan->update(['code' => 'legacy-'.$plan->code]);
        }
        $this->seed([AiAssistantProductSeeder::class, SubscriptionPlansSeeder::class]);
        $product = Product::where('code', 'ai-chatbot')->firstOrFail();
        $this->assertSame('iTechOrbit AI Assistant', $product->name);
        $this->assertSame(count(ProductCatalog::MAP), DB::table('product_features')->where('product_id', $product->id)->count());
        foreach (['standard' => [1000, 50], 'business' => [2000, 100], 'pro' => [3000, 150]] as $code => [$responses, $pages]) {
            $plan = Plan::where('product_id', $product->id)->where('code', $code)->firstOrFail();
            $this->assertSame($responses, $plan->limits['monthly_responses']);
            $this->assertSame($pages, $plan->limits['indexed_pages']);
            $this->assertSame(1, $plan->limits['websites']);
            $this->assertSame('monthly', $plan->billing_cycle);
            $terms = ProductCatalog::PLANS[$code];
            $this->assertSame($terms['price_minor'], $plan->price_minor);
            $this->assertSame($terms['currency'], $plan->currency);
            $this->assertSame($terms['available'], $plan->is_purchasable);
            $this->assertSame($terms['available'], $plan->is_active);
            $this->assertSame($terms['available'], $plan->is_public);
            $this->assertSame(1, $plan->versions()->count());
        }
    }

    public function test_reseeding_preserves_custom_product_plan_prices_and_versions(): void
    {
        $product = Product::where('code', 'ai-chatbot')->firstOrFail();
        $product->update(['name' => 'Custom assistant product']);
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $plan->update(['name' => 'Custom Standard', 'is_public' => false, 'price_minor' => 2500, 'currency' => 'USD', 'limits' => ProductCatalog::defaults(1500, 75)]);
        $catalog = app(ProductCatalog::class);
        $versions = $plan->versions()->count();
        $this->seed([AiAssistantProductSeeder::class, SubscriptionPlansSeeder::class]);
        $catalog->seed();
        $plan->refresh();
        $this->assertSame('Custom assistant product', $product->fresh()->name);
        $this->assertSame('Custom Standard', $plan->name);
        $this->assertSame(2500, $plan->price_minor);
        $this->assertSame('USD', $plan->currency);
        $this->assertSame(75, $plan->limits['indexed_pages']);
        $this->assertFalse($plan->is_public);
        $this->assertSame($versions, $plan->versions()->count());
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('plans', 3);
    }

    public function test_workspace_menu_seeder_recreates_missing_application_owned_links(): void
    {
        DB::table('workspace_menus')->delete();
        $this->seed(WorkspaceMenusSeeder::class);
        $this->assertDatabaseCount('workspace_menus', count(WorkspaceMenusSeeder::MENUS));
        foreach (WorkspaceMenusSeeder::MENUS as $menu) {
            $this->assertDatabaseHas('workspace_menus', [...$menu, 'enabled' => true]);
            $this->assertIsArray(config('access.menus.'.$menu['key']));
        }
    }

    public function test_menu_reseeding_preserves_custom_labels_order_disabled_states_and_extra_links(): void
    {
        DB::table('workspace_menus')->where('key', 'security')->update(['label' => 'Custom security', 'position' => 500, 'enabled' => false]);
        DB::table('workspace_menus')->insert(['key' => 'operator-link', 'label' => 'Operator link', 'position' => 600, 'enabled' => false]);
        $before = (array) DB::table('workspace_menus')->where('key', 'security')->first();
        $this->seed(WorkspaceMenusSeeder::class);
        $this->seed(WorkspaceMenusSeeder::class);
        $this->assertSame($before, (array) DB::table('workspace_menus')->where('key', 'security')->first());
        $this->assertDatabaseHas('workspace_menus', ['key' => 'operator-link', 'enabled' => false]);
        $this->assertDatabaseCount('workspace_menus', count(WorkspaceMenusSeeder::MENUS) + 1);
    }

    public function test_cloud_initialization_restores_missing_menus_before_account_creation(): void
    {
        DB::table('workspace_menus')->where('key', 'security')->delete();
        $this->artisan('cloud:initialize')->assertSuccessful();
        $this->assertDatabaseHas('workspace_menus', ['key' => 'security', 'label' => 'Security']);
        $this->assertDatabaseCount('users', 2);
    }
}
