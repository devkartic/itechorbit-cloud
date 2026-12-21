<?php

namespace Tests\Feature;

use App\Domain\Billing\Billing;
use App\Domain\Entitlements\Entitlements;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Websites\WebsiteDeletion;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Website;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class SubscriptionUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private User $admin;

    private Website $site;

    private Plan $business;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        foreach (['standard' => [1000, 50, 500], 'business' => [1500, 100, 800], 'pro' => [2000, 150, 1000]] as $code => [$responses, $pages, $price]) {
            app(ProductCatalog::class)->publish(Plan::where('code', $code)->firstOrFail(), ProductCatalog::defaults($responses, $pages), $price, 'USD', $price * 10);
        }
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->org = Organization::create(['name' => 'Upgrade customer']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->site = $this->org->websites()->create(['name' => 'Customer website', 'origin' => 'https://upgrade.example.com']);
        $this->business = Plan::where('code', 'business')->firstOrFail();
        $purchase = app(Purchases::class)->request($this->org, $this->owner, Plan::where('code', 'standard')->firstOrFail(), 'initial-purchase', null, $this->site->id);
        $this->approve($purchase);
        $this->subscription = $this->org->subscriptions()->firstOrFail();
        $this->travel(15)->days();
    }

    /** @return array<string,mixed> */
    private function preview(?Plan $plan = null): array
    {
        return app(Billing::class)->preview($this->subscription->fresh()->ownership, ($plan ?? $this->business)->latestVersion, 'monthly', $this->owner);
    }

    /** @param array<string,mixed>|null $quote */
    private function request(?array $quote = null, string $key = 'upgrade-request', ?Plan $plan = null): PurchaseRequest
    {
        $quote ??= $this->preview($plan);

        return app(Purchases::class)->request($this->org, $this->owner, $plan ?? $this->business, $key, null, $this->site->id, 'monthly', 'change', $quote['total_minor'], $quote['quote_token']);
    }

    private function approve(PurchaseRequest $purchase, ?string $transaction = null): void
    {
        if ($purchase->state === 'pending_payment') {
            app(Purchases::class)->submit($this->org, $this->owner, $purchase->id, 'bank', 'evidence-'.$purchase->id);
        }
        app(Purchases::class)->review($this->admin, $purchase->id, 'approved', 'Verified exact quote and payment', 'bank', $transaction ?? 'transaction-'.$purchase->id, $purchase->total_minor, 'USD');
    }

    public function test_upgrade_uses_invoices_and_preserves_cycle_history_usage_and_reservations(): void
    {
        $ledger = app(UsageLedger::class);
        $used = $ledger->reserve($this->org, 'used-response', 'question-a', $this->site->id);
        $ledger->settle($this->org, $used->id, true);
        $reserved = $ledger->reserve($this->org, 'in-flight-response', 'question-b', $this->site->id);
        $window = $this->org->usagePeriods()->firstOrFail();
        $before = $this->subscription->fresh();
        $period = $before->currentPeriod->only('plan_version_id', 'starts_at', 'ends_at', 'price_minor');
        $features = $before->currentPeriod->features->map(fn ($f) => $f->pivot->value)->all();
        $quote = $this->preview();
        $this->assertSame(150, $quote['total_minor']);
        $this->assertSame(250, $quote['additional_responses']);
        $this->assertSame(1250, $quote['limits']['monthly_responses']);
        $purchase = $this->request($quote);
        $this->assertSame($purchase->id, $this->request($quote)->id);
        $this->assertSame('open', Invoice::where('purchase_request_id', $purchase->id)->firstOrFail()->status);
        $this->approve($purchase);
        $after = $before->fresh();
        $this->assertTrue($before->period_end->equalTo($after->period_end));
        $this->assertEquals($period, $before->currentPeriod->fresh()->only('plan_version_id', 'starts_at', 'ends_at', 'price_minor'));
        $this->assertSame($features, $before->currentPeriod->fresh()->features->map(fn ($f) => $f->pivot->value)->all());
        $this->assertSame(1250, $after->limits['monthly_responses']);
        $this->assertSame(100, $after->limits['indexed_pages']);
        $this->assertSame($window->id, $this->org->usagePeriods()->firstOrFail()->id);
        $this->assertDatabaseHas('usage_periods', ['id' => $window->id, 'used' => 1, 'reserved' => 1, 'response_limit' => 1250]);
        $this->assertSame($reserved->id, $ledger->reserve($this->org, 'in-flight-response', 'question-b', $this->site->id)->id);
        $ledger->settle($this->org, $reserved->id, true);
        app(Purchases::class)->review($this->admin, $purchase->id, 'approved', 'Duplicate approval is harmless');
        $this->assertDatabaseCount('subscription_periods', 2);
        $this->assertDatabaseCount('usage_periods', 1);
        $this->assertDatabaseCount('payment_transactions', 2);
        $this->assertSame('paid', Invoice::where('purchase_request_id', $purchase->id)->firstOrFail()->status);
    }

    public function test_confirmed_quote_keeps_price_and_allowance_for_twenty_four_hours(): void
    {
        $quote = $this->preview();
        $this->travel(2)->hours();
        app(ProductCatalog::class)->publish($this->business, ProductCatalog::defaults(5000, 500), 2000, 'USD', 20000);
        $purchase = $this->request($quote);
        $this->assertSame(150, $purchase->total_minor);
        $this->assertSame($quote['expires_at'], $purchase->expires_at->toIso8601String());
        $this->approve($purchase);
        $this->assertSame(1250, $this->subscription->fresh()->limits['monthly_responses']);
        $this->assertSame(800, $this->subscription->fresh()->price_minor);
    }

    public function test_expired_submitted_quote_cannot_allocate_payment(): void
    {
        $purchase = $this->request();
        app(Purchases::class)->submit($this->org, $this->owner, $purchase->id, 'bank', 'late-evidence');
        $this->travel(24)->hours();
        try {
            $this->approve($purchase->fresh());
            $this->fail('Expired quote approved');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_transactions', 1);
            $this->assertSame('open', Invoice::where('purchase_request_id', $purchase->id)->firstOrFail()->status);
        }
    }

    public function test_stale_subscription_and_changed_preview_total_are_rejected(): void
    {
        $quote = $this->preview();
        $this->subscription->update(['status' => 'suspended']);
        $this->expectException(ValidationException::class);
        $this->request($quote);
    }

    public function test_successive_upgrades_add_only_prorated_extra_responses(): void
    {
        $this->approve($this->request());
        $this->travel(1)->hours();
        $pro = Plan::where('code', 'pro')->firstOrFail();
        $quote = $this->preview($pro);
        $this->assertSame(249, $quote['additional_responses']);
        $this->approve($this->request($quote, 'second-upgrade', $pro));
        $this->assertSame(1499, $this->subscription->fresh()->limits['monthly_responses']);
        $this->assertDatabaseCount('usage_periods', 1);
    }

    public function test_zero_total_requires_approval_without_fabricated_payment(): void
    {
        $this->travelTo($this->subscription->period_end->subSeconds(10));
        $quote = $this->preview();
        $purchase = $this->request($quote);
        $this->assertSame(0, $purchase->total_minor);
        $this->assertSame('pending_verification', $purchase->state);
        $this->assertTrue($purchase->expires_at->equalTo($this->subscription->period_end));
        try {
            app(Billing::class)->settle($purchase);
            $this->fail('Unapproved zero invoice settled');
        } catch (ValidationException) {
            $this->assertDatabaseCount('subscription_periods', 1);
        }
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->timestamp])->post('/administration/commerce/purchases/'.$purchase->id.'/review', ['decision' => 'approved', 'reason' => 'Approve rounded zero amount upgrade'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('approved', $purchase->fresh()->state);
        $this->assertSame('paid', Invoice::where('purchase_request_id', $purchase->id)->firstOrFail()->status);
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertSame(100, $this->subscription->fresh()->limits['indexed_pages']);
    }

    public function test_zero_total_information_request_can_be_resubmitted_without_evidence(): void
    {
        $this->travelTo($this->subscription->period_end->subMinutes(10));
        $purchase = $this->request();
        app(Purchases::class)->review($this->admin, $purchase->id, 'information_required', 'Confirm your intended plan please');
        $this->actingAs($this->owner)->post('/organizations/'.$this->org->id.'/billing/purchases/'.$purchase->id.'/payment')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('pending_verification', $purchase->fresh()->state);
        $this->assertSame(0, $purchase->submissions()->count());
    }

    public function test_http_preview_and_confirmation_use_server_price_and_frozen_quote(): void
    {
        $response = $this->actingAs($this->owner)->getJson('/organizations/'.$this->org->id.'/billing/preview?'.http_build_query(['subscription_id' => $this->subscription->id, 'plan_id' => $this->business->id, 'billing_interval' => 'monthly']))->assertOk()->assertJsonPath('total_minor', 150);
        $quote = $response->json();
        $this->actingAs($this->owner)->post('/organizations/'.$this->org->id.'/billing/purchases', ['website_id' => $this->site->id, 'plan_id' => $this->business->id, 'idempotency_key' => 'http-upgrade', 'intent' => 'change', 'billing_interval' => 'monthly', 'expected_total_minor' => 150, 'quote_token' => $quote['quote_token'], 'total_minor' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(150, PurchaseRequest::where('intent', 'change')->firstOrFail()->total_minor);
    }

    public function test_foreign_and_unverified_users_cannot_preview_or_confirm(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/organizations/'.$this->org->id.'/billing/preview?'.http_build_query(['subscription_id' => $this->subscription->id, 'plan_id' => $this->business->id, 'billing_interval' => 'monthly']))->assertNotFound();
        $this->owner->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($this->owner)->post('/organizations/'.$this->org->id.'/billing/purchases', [])->assertRedirect('/email/verify');
    }

    public function test_customer_and_default_cloud_admin_cannot_approve(): void
    {
        $purchase = $this->request();
        foreach ([$this->owner, User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'cloud_admin')->value('id')])] as $user) {
            try {
                app(Purchases::class)->review($user, $purchase->id, 'approved', 'Unauthorized upgrade approval');
                $this->fail('Unauthorized approval');
            } catch (AuthorizationException) {
                $this->assertSame('pending_payment', $purchase->fresh()->state);
            }
        }
    }

    public function test_temporary_overrides_keep_expiry_when_usage_moves_to_the_new_period(): void
    {
        app(Entitlements::class)->grant($this->org, $this->admin, 'chatbot.monthly_responses', 1800, 'Temporary support allowance', now()->addHours(2), $this->site->id);
        $purchase = $this->request();
        $this->assertSame(1250, $purchase->billing_snapshot['limits']['monthly_responses']);
        $this->approve($purchase);
        $this->assertSame(1800, $this->subscription->fresh()->limits['monthly_responses']);
        $this->travel(3)->hours();
        $this->assertSame(1250, $this->subscription->fresh()->limits['monthly_responses']);
    }

    public function test_review_form_identifies_zero_total_upgrade_without_payment_fields(): void
    {
        $this->travelTo($this->subscription->period_end->subMinutes(10));
        $purchase = $this->request();
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->timestamp])->get('/administration/manage/purchases/'.$purchase->id.'/edit')->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Form')->where('values.upgrade_from', 'Standard')->where('values.upgrade_to', 'Business')->has('fields', 7));
    }

    public function test_website_deletion_retires_financial_ownership_and_retains_other_sites(): void
    {
        $this->approve($this->request());
        $other = $this->org->websites()->create(['name' => 'Retained site', 'origin' => 'https://retained.example.com']);
        app(WebsiteDeletion::class)->delete($this->org, $this->site, $this->owner, $this->site->origin);
        $this->assertDatabaseCount('purchase_requests', 2);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseHas('organization_products', ['id' => $this->subscription->organization_product_id, 'website_id' => null, 'state' => 'retired']);
        $this->assertDatabaseHas('websites', ['id' => $other->id]);
    }

    public function test_duplicate_requests_are_blocked_and_cancelled_quotes_can_be_replaced(): void
    {
        $purchase = $this->request();
        try {
            $this->request(null, 'second-open-upgrade');
            $this->fail('Duplicate open invoice created');
        } catch (ValidationException) {
            $this->assertDatabaseCount('invoices', 2);
        }
        app(Purchases::class)->cancel($this->org, $this->owner, $purchase->id);
        $this->assertNotSame($purchase->id, $this->request(null, 'replacement-upgrade')->id);
    }

    public function test_confirmation_rejects_expired_or_other_users_quote_tokens(): void
    {
        $quote = $this->preview();
        $this->travel(24)->hours();
        $this->expectException(ValidationException::class);
        $this->request($quote);
    }

    public function test_frozen_quote_token_cannot_be_used_by_another_authorized_owner(): void
    {
        $quote = $this->preview();
        $other = User::factory()->create();
        $this->org->users()->attach($other->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->expectException(ValidationException::class);
        app(Purchases::class)->request($this->org, $other, $this->business, 'other-owner-quote', null, $this->site->id, 'monthly', 'change', $quote['total_minor'], $quote['quote_token']);
    }

    public function test_confirmation_rejects_a_changed_displayed_amount(): void
    {
        $quote = $this->preview();
        $this->expectException(ValidationException::class);
        app(Purchases::class)->request($this->org, $this->owner, $this->business, 'tampered-price', null, $this->site->id, 'monthly', 'change', 1, $quote['quote_token']);
    }
}
