<?php

namespace Tests\Feature;

use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Jobs\CrawlWebsite;
use App\Models;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class BillingCatalogTest extends TestCase
{
    use RefreshDatabase;

    private Models\Organization $org;

    private Models\User $owner;

    private Models\User $admin;

    private Models\Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->owner = Models\User::factory()->create();
        $this->admin = Models\User::factory()->create(['platform_role_id' => Models\PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->org = Models\Organization::create(['name' => 'Billing customer']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->plan = Models\Plan::where('code', 'standard')->firstOrFail();
        $this->actingAs($this->owner);
    }

    public function test_unverified_site_cannot_start_trial_and_offer_uses_campaign_values(): void
    {
        $site = $this->org->websites()->create(['name' => 'Trial website', 'origin' => 'https://trial.example.com']);
        Models\TrialCampaign::where('code', 'standard-seven-day')->update(['duration_days' => 14, 'responses_total' => 200, 'indexed_pages' => 20]);
        $this->get($this->url())->assertOk()->assertInertia(fn (Page $page) => $page->where('trialOffer.duration_days', 14)
            ->where('trialOffer.responses_total', 200)->where('trialOffer.indexed_pages', 20)->where('trialEligible', true)->where('setup.verified', false));
        $this->postJson($this->url().'/trial', ['website_id' => $site->id])->assertUnprocessable()->assertJsonValidationErrors('website_id');
        $this->assertSame(0, Models\SubscriptionTrial::count());
        $this->establishWebsiteClaim($site);
        $this->post($this->url().'/trial', ['website_id' => $site->id])->assertRedirect('/organizations/'.$this->org->id.'/billing?product_website='.$site->id)
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($message) => str_contains($message, '14-day trial'));
        $trial = Models\SubscriptionTrial::firstOrFail();
        $this->assertSame(14, (int) $trial->starts_at->diffInDays($trial->expires_at));
        $this->get($this->url())->assertInertia(fn (Page $page) => $page->where('trialEligible', false)->where('usage.response_limit', 200));
    }

    public function test_creating_assistant_automatically_queues_indexing_without_bypassing_approval(): void
    {
        $site = $this->org->websites()->create(['name' => 'Automatic setup', 'origin' => 'https://setup.example.com']);
        $this->establishWebsiteClaim($site);
        app(ProductAccess::class)->trial($this->org, $this->owner, $site->id);
        config(['ai.crawling_enabled' => true, 'queue.default' => 'database', 'queue.connections.database.retry_after' => 300]);
        Queue::fake();
        $this->post('http://cloud.localhost/organizations/'.$this->org->id.'/chatbots', ['website_id' => $site->id, 'welcome_message' => 'Hello', 'brand_color' => '#123456'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $bot = $this->org->chatbots()->firstOrFail();
        $this->assertTrue((bool) $bot->requires_admin_approval);
        $this->assertNull($bot->admin_approved_at);
        Queue::assertPushed(CrawlWebsite::class, 1);
        $this->get($this->url())->assertInertia(fn (Page $page) => $page->where('setup.approvalPending', true)->where('setup.botId', $bot->id));
    }

    private function url(): string
    {
        return 'http://cloud.localhost/organizations/'.$this->org->id.'/billing';
    }

    public function test_zero_website_billing_is_a_valid_catalog_without_site_specific_data(): void
    {
        $this->get($this->url())->assertOk()->assertInertia(fn (Page $page) => $page->component('Commerce')
            ->where('organization.id', $this->org->id)->where('website', null)->has('websites', 0)
            ->where('canRegisterWebsite', true)->has('plans', 3)
            ->where('plans', fn ($plans) => collect($plans)->every(fn ($plan) => $plan['product']['id'] === $this->plan->product_id && $plan['product']['name'] === $this->plan->product->name && $plan['billing_cycle'] === 'monthly'))
            ->where('subscription', null)->where('trial', null)->where('usage', null)->has('entitlementHistory', 0)->has('purchases.data', 0));
        $this->postJson($this->url().'/purchases', ['plan_id' => $this->plan->id, 'idempotency_key' => 'no-website-purchase'])->assertUnprocessable()->assertJsonValidationErrors('website_id');
        $this->postJson($this->url().'/trial')->assertUnprocessable()->assertJsonValidationErrors('website_id');
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('organization_products', 0);
    }

    public function test_global_and_billing_cards_use_the_same_latest_published_product_terms(): void
    {
        $oldPrice = $this->plan->price_minor;
        $version = app(ProductCatalog::class)->publish($this->plan, ProductCatalog::defaults(1234, 42), 10050, 'EUR');
        $this->assertSame($oldPrice, $this->plan->fresh()->price_minor);
        foreach (['http://cloud.localhost/plans', $this->url()] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->where('plans', function ($plans) use ($version): bool {
                $plan = collect($plans)->firstWhere('id', $this->plan->id);

                return $plan['version_id'] === $version->id && $plan['price_minor'] === 10050 && $plan['currency'] === 'EUR'
                    && $plan['limits']['monthly_responses'] === 1234 && $plan['limits']['indexed_pages'] === 42
                    && $plan['product']['code'] === 'ai-chatbot' && $plan['product']['name'] === $this->plan->product->name;
            }));
        }
    }

    public function test_one_website_is_selected_automatically_and_purchase_is_bound_to_it(): void
    {
        $site = $this->org->websites()->create(['name' => 'Only website', 'origin' => 'https://only.example.test']);
        $this->get($this->url())->assertOk()->assertInertia(fn (Page $page) => $page->where('website.id', $site->id)->where('canPurchase', true)->has('websites', 1));
        $this->post($this->url().'/purchases', ['website_id' => $site->id, 'plan_id' => $this->plan->id, 'idempotency_key' => 'single-website-purchase'])->assertRedirect()->assertSessionHasNoErrors();
        $purchase = Models\PurchaseRequest::firstOrFail();
        $this->assertSame($site->id, $purchase->ownership->website_id);
        $this->get($this->url())->assertInertia(fn (Page $page) => $page->has('purchases.data', 1));
    }

    public function test_multiple_websites_require_selection_and_never_fall_back_to_another_sites_billing(): void
    {
        $first = $this->org->websites()->create(['name' => 'First website', 'origin' => 'https://first.example.com']);
        $second = $this->org->websites()->create(['name' => 'Second website', 'origin' => 'https://second.example.test']);
        $this->establishWebsiteClaim($first);
        app(ProductAccess::class)->trial($this->org, $this->owner, $first->id);
        app(Purchases::class)->request($this->org, $this->owner, $this->plan, 'first-website-purchase', null, $first->id);
        app(Purchases::class)->complimentary($this->admin, $this->org, $this->plan, 'Independent second website billing fixture', $second->id);
        $this->get($this->url())->assertOk()->assertInertia(fn (Page $page) => $page->where('website', null)->has('websites', 2)->where('subscription', null)->where('trial', null)->where('usage', null)->has('entitlementHistory', 0)->has('purchases.data', 0));
        $this->get($this->url().'?product_website='.$first->id)->assertOk()->assertInertia(fn (Page $page) => $page->where('website.id', $first->id)->where('subscription.access_kind', 'trial')->where('trial.state', 'active')->has('purchases.data', 1));
        $this->get($this->url().'?product_website='.$second->id)->assertOk()->assertInertia(fn (Page $page) => $page->where('website.id', $second->id)->where('subscription.access_kind', 'complimentary')->where('trial', null)->has('purchases.data', 0));
    }

    public function test_foreign_websites_are_rejected_for_billing_and_trial_requests(): void
    {
        $foreign = Models\Organization::create(['name' => 'Foreign billing']);
        $site = $foreign->websites()->create(['name' => 'Private website', 'origin' => 'https://foreign.example.test']);
        $this->get($this->url().'?product_website='.$site->id)->assertNotFound();
        $this->postJson($this->url().'/trial', ['website_id' => $site->id])->assertNotFound();
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_inactive_or_hidden_plans_remain_available_only_to_administration(): void
    {
        $this->plan->update(['is_public' => false]);
        $this->get('http://cloud.localhost/plans')->assertInertia(fn (Page $page) => $page->has('plans', 2));
        $this->get($this->url())->assertInertia(fn (Page $page) => $page->has('plans', 2));
        $this->actingAs($this->admin)->get('http://cloud.localhost/administration/commerce')->assertOk()->assertInertia(fn (Page $page) => $page->has('plans', 3)->where('canManagePlans', true));
        $this->plan->update(['is_public' => true, 'is_active' => false]);
        $this->actingAs($this->owner)->get('http://cloud.localhost/plans')->assertInertia(fn (Page $page) => $page->has('plans', 2));
    }

    public function test_read_only_members_can_compare_but_cannot_purchase_or_register_websites(): void
    {
        $reader = Models\User::factory()->create();
        $role = $this->org->roles()->create(['key' => 'billing_reader', 'name' => 'Billing reader']);
        $role->permissions()->sync(Models\Permission::where('scope', 'organization')->whereIn('code', ['workspace.view', 'subscriptions.view'])->pluck('id'));
        $this->org->users()->attach($reader->id, ['role_id' => $role->id]);
        $this->actingAs($reader)->get($this->url())->assertOk()->assertInertia(fn (Page $page) => $page->where('canPurchase', false)->where('canRegisterWebsite', false)->has('plans', 3));
        $this->postJson($this->url().'/purchases', ['plan_id' => $this->plan->id, 'idempotency_key' => 'reader-must-not-purchase'])->assertForbidden();
        $unverified = Models\User::factory()->unverified()->create();
        $this->actingAs($unverified)->get('http://cloud.localhost/plans')->assertOk()->assertInertia(fn (Page $page) => $page->has('plans', 3));
        $this->getJson($this->url())->assertForbidden();
    }

    public function test_unpriced_plan_details_remain_readable_without_inventing_a_price(): void
    {
        app(ProductCatalog::class)->publish($this->plan, ProductCatalog::defaults(), null, null);
        $this->plan->update(['is_purchasable' => false]);
        $this->get($this->url())->assertOk()->assertInertia(fn (Page $page) => $page->where('plans', function ($plans): bool {
            $plan = collect($plans)->firstWhere('id', $this->plan->id);

            return $plan['price_minor'] === null && $plan['currency'] === null && $plan['is_purchasable'] === false;
        }));
    }
}
