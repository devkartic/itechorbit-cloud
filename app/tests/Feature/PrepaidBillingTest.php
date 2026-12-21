<?php

namespace Tests\Feature;

use App\Domain\Billing\Billing;
use App\Domain\Billing\Payments\PaymentGateway;
use App\Domain\Billing\Proration;
use App\Domain\Billing\Renewals;
use App\Domain\Entitlements\ServingAllowance;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Models\Invoice;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PromotionCampaign;
use App\Models\PromotionCode;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\SubscriptionPlanChange;
use App\Models\UsagePeriod;
use App\Models\User;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Carbon\CarbonImmutable;
use Database\Seeders\CatalogSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PrepaidBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-01-01 12:00:00'));
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $this->org = Organization::create(['name' => 'Billing fixture']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        foreach (['standard' => 1000, 'business' => 2000, 'pro' => 3000] as $code => $price) {
            $plan = Plan::where('code', $code)->firstOrFail();
            app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults($price, 50), $price, 'USD', $price * 10);
            $this->assertSame($price * 10, $plan->versions()->latest('version')->firstOrFail()->yearly_price_minor);
        }
    }

    private function purchase(string $code = 'standard', string $intent = 'initial', string $interval = 'monthly'): PurchaseRequest
    {
        return app(Purchases::class)->request($this->org, $this->owner, Plan::where('code', $code)->firstOrFail(), 'key-'.Str::ulid(), null, null, $interval, $intent);
    }

    private function pay(PurchaseRequest $purchase): void
    {
        $service = app(Purchases::class);
        $service->submit($this->org, $this->owner, $purchase->id, 'bank', 'customer reference');
        $service->review($this->admin, $purchase->id, 'approved', 'Independent bank statement verified', 'bank', 'bank-'.$purchase->id, $purchase->total_minor, 'USD');
    }

    private function subscription(): Subscription
    {
        return $this->org->subscriptions()->firstOrFail();
    }

    public function test_purchase_invoice_is_open_until_verified_and_settles_once(): void
    {
        $purchase = $this->purchase();
        $this->assertSame('open', Invoice::firstOrFail()->status);
        $this->assertSame(0, Subscription::count());
        $this->pay($purchase);
        app(Purchases::class)->review($this->admin, $purchase->id, 'approved', 'Duplicate callback safely ignored', 'bank', 'bank-'.$purchase->id, 1000, 'USD');
        $this->assertSame('paid', Invoice::firstOrFail()->status);
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseCount('subscription_periods', 1);
        $this->assertSame($this->subscription()->period_end->timestamp, $this->subscription()->paid_through->timestamp);
    }

    public function test_multiple_upgrades_preserve_renewal_and_usage(): void
    {
        $this->pay($this->purchase());
        $end = $this->subscription()->period_end;
        $reservation = app(UsageLedger::class)->reserve($this->org, 'question-001', 'question');
        app(UsageLedger::class)->settle($this->org, $reservation->id, true);
        $this->travel(10)->days();
        $first = $this->purchase('business', 'change');
        $this->assertSame(678, $first->total_minor);
        $this->assertSame(677, $first->credit_minor);
        $this->pay($first);
        $this->pay($this->purchase('pro', 'change'));
        $this->assertSame($end->timestamp, $this->subscription()->period_end->timestamp);
        $this->assertSame(1, UsagePeriod::count());
        $this->assertSame(1, UsagePeriod::firstOrFail()->used);
        // Two incremental upgrades each add floor(1000 * 21 / 31), preserving used responses.
        $this->assertSame(2354, $this->subscription()->limits['monthly_responses']);
    }

    public function test_failed_adjustment_keeps_effective_plan(): void
    {
        $this->pay($this->purchase());
        $id = $this->subscription()->current_period_id;
        $request = $this->purchase('pro', 'change');
        app(Purchases::class)->submit($this->org, $this->owner, $request->id, 'bank', 'unverified');
        app(Purchases::class)->review($this->admin, $request->id, 'rejected', 'Payment not found in bank statement');
        $this->assertSame($id, $this->subscription()->current_period_id);
        $this->assertSame('void', Invoice::where('purchase_request_id', $request->id)->firstOrFail()->status);
    }

    public function test_early_renewal_preserves_current_period_and_promotes_paid_future_period(): void
    {
        $this->pay($this->purchase());
        $current = $this->subscription();
        $renewal = $this->purchase('standard', 'renewal');
        $this->assertSame($current->period_end->timestamp, $renewal->coverage_start->timestamp);
        $this->pay($renewal);
        $this->assertSame($current->current_period_id, $this->subscription()->current_period_id);
        $this->assertGreaterThan($current->period_end->timestamp, $this->subscription()->paid_through->timestamp);
        $this->travelTo($current->period_end);
        app(Renewals::class)->tick();
        $this->assertSame('active', $this->subscription()->status);
        $this->assertNotSame($current->current_period_id, $this->subscription()->current_period_id);
    }

    public function test_downgrade_is_replaceable_and_prices_next_renewal(): void
    {
        $this->pay($this->purchase('pro'));
        $s = $this->subscription();
        $billing = app(Billing::class);
        $billing->schedule($this->org, $this->owner, $s, Plan::where('code', 'business')->firstOrFail()->latestVersion, 'monthly');
        $billing->schedule($this->org, $this->owner, $s, Plan::where('code', 'standard')->firstOrFail()->latestVersion, 'monthly');
        $this->assertSame(3000, $this->subscription()->limits['monthly_responses']);
        $next = $this->purchase('pro', 'renewal');
        $this->assertSame(1000, $next->total_minor);
        $this->assertSame(1, SubscriptionPlanChange::where('status', 'replaced')->count());
        $this->pay($next);
        $this->travelTo($s->period_end);
        app(Renewals::class)->tick();
        $this->assertSame(1000, $this->subscription()->limits['monthly_responses']);
        $this->assertSame(1, SubscriptionPlanChange::where('status', 'applied')->count());
    }

    public function test_cancellation_preserves_paid_access_and_can_be_reversed(): void
    {
        $this->pay($this->purchase());
        $s = $this->subscription();
        app(Billing::class)->settings($this->org, $this->owner, $s->id, 'cancel');
        $this->assertSame('active', app(Subscriptions::class)->active($this->org)->status);
        app(Billing::class)->settings($this->org, $this->owner, $s->id, 'resume');
        $this->assertFalse($this->subscription()->cancel_at_period_end);
        app(Billing::class)->settings($this->org, $this->owner, $s->id, 'cancel');
        $this->travelTo($s->period_end);
        app(Renewals::class)->tick();
        $this->assertSame('canceled', $this->subscription()->status);
    }

    public function test_unpaid_grace_never_extends_paid_through_then_suspends(): void
    {
        $this->pay($this->purchase());
        $s = $this->subscription();
        $this->travelTo($s->period_end);
        app(Renewals::class)->tick();
        $this->assertSame('past_due', $this->subscription()->status);
        $this->assertSame($s->paid_through->timestamp, $this->subscription()->paid_through->timestamp);
        $this->travel(7)->days();
        app(Renewals::class)->tick();
        $this->assertSame('suspended', $this->subscription()->status);
        $this->pay($this->purchase('standard', 'reactivation'));
        $this->assertSame('active', $this->subscription()->status);
    }

    public function test_yearly_coverage_has_monthly_usage_windows(): void
    {
        $this->pay($this->purchase('standard', 'initial', 'yearly'));
        $s = $this->subscription();
        $this->assertSame('2027-01-01', $s->period_end->format('Y-m-d'));
        $reservation = app(UsageLedger::class)->reserve($this->org, 'question-001', 'question');
        app(UsageLedger::class)->settle($this->org, $reservation->id, true);
        $this->travel(1)->months();
        app(Renewals::class)->tick();
        $reservation = app(UsageLedger::class)->reserve($this->org, 'question-002', 'question');
        $this->assertSame(2, UsagePeriod::count());
        $this->assertSame(1, (int) UsagePeriod::sum('used'));
    }

    public function test_rounding_uses_integer_timestamps(): void
    {
        $money = app(Proration::class);
        $this->assertSame(1, $money->portion(1, 1, 2));
        $this->assertSame(0, $money->portion(1, 0, 2));
        $this->assertSame(100000000, $money->portion(100000000, 31622400, 31622400));
    }

    public function test_monthly_to_yearly_change_preserves_in_progress_usage(): void
    {
        $this->pay($this->purchase());
        $reservation = app(UsageLedger::class)->reserve($this->org, 'before-switch', 'question');
        app(UsageLedger::class)->settle($this->org, $reservation->id, true);
        $this->travel(10)->days();
        $change = $this->purchase('standard', 'change', 'yearly');
        $this->assertSame(9323, $change->total_minor);
        $this->pay($change);
        $this->assertSame('2027-01-11', $this->subscription()->period_end->format('Y-m-d'));
        $this->assertSame(1, UsagePeriod::count());
        $this->assertSame(1, UsagePeriod::firstOrFail()->used);
        $this->travelTo(CarbonImmutable::parse('2026-02-01 12:00:00'));
        app(Renewals::class)->tick();
        $this->assertSame(2, UsagePeriod::count());
        $this->assertSame('2026-02-01', UsagePeriod::latest('starts_at')->firstOrFail()->starts_at->format('Y-m-d'));
    }

    public function test_yearly_to_monthly_change_is_scheduled_and_cancelable(): void
    {
        $this->pay($this->purchase('standard', 'initial', 'yearly'));
        $s = $this->subscription();
        app(Billing::class)->schedule($this->org, $this->owner, $s, Plan::where('code', 'standard')->firstOrFail()->latestVersion, 'monthly');
        $this->assertSame('yearly', $this->subscription()->billing_interval);
        app(Billing::class)->settings($this->org, $this->owner, $s->id, 'cancel_change');
        $this->assertSame(0, SubscriptionPlanChange::where('status', 'scheduled')->count());
        $this->assertSame('canceled', SubscriptionPlanChange::firstOrFail()->status);
    }

    public function test_renewal_reminders_and_obligations_are_idempotent(): void
    {
        $this->pay($this->purchase());
        $s = $this->subscription();
        $this->travelTo($s->period_end->subDays(7));
        app(Renewals::class)->tick();
        app(Renewals::class)->tick();
        $this->assertSame(1, PurchaseRequest::where('intent', 'renewal')->count());
        $this->assertSame(1, OutboxEvent::where('type', 'billing.renewal_reminder')->count());
        $this->assertSame($s->period_end->timestamp, $this->subscription()->paid_through->timestamp);
    }

    public function test_payment_received_during_grace_restores_only_settled_coverage(): void
    {
        $this->pay($this->purchase());
        $s = $this->subscription();
        $this->travelTo($s->period_end);
        app(Renewals::class)->tick();
        $this->assertSame('past_due', $this->subscription()->status);
        $renewal = PurchaseRequest::where('intent', 'renewal')->firstOrFail();
        $this->travel(2)->days();
        $this->pay($renewal);
        $this->assertSame('active', $this->subscription()->status);
        $this->assertNull($this->subscription()->grace_ends_at);
        $this->assertSame($renewal->coverage_end->timestamp, $this->subscription()->paid_through->timestamp);
    }

    public function test_signed_gateway_is_unavailable_without_provider_configuration(): void
    {
        $this->expectException(\LogicException::class);
        app(PaymentGateway::class)->verifiedEvent('{"status":"paid"}', 'untrusted');
    }

    public function test_invoice_financial_values_are_immutable(): void
    {
        $this->purchase();
        $this->expectException(\LogicException::class);
        Invoice::firstOrFail()->update(['total_minor' => 1]);
    }

    public function test_foreign_organization_cannot_cancel_another_subscription(): void
    {
        $this->pay($this->purchase());
        $foreign = Organization::create(['name' => 'Foreign billing customer']);
        $foreign->users()->attach($this->owner->id, ['role_id' => $foreign->roles()->where('key', 'owner')->value('id')]);
        $this->expectException(ModelNotFoundException::class);
        app(Billing::class)->settings($foreign, $this->owner, $this->subscription()->id, 'cancel');
    }

    public function test_customer_assistant_payment_does_not_grant_admin_approval(): void
    {
        $this->pay($this->purchase());
        $site = $this->org->websites()->create(['name' => 'Approval site', 'origin' => 'https://approval.example.com']);
        $this->subscription()->ownership->update(['website_id' => $site->id]);
        $bot = $this->org->chatbots()->create(['website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome']);
        $bot->forceFill(['requires_admin_approval' => true])->save();
        $this->expectException(ValidationException::class);
        app(Subscriptions::class)->forBot($this->org, $bot->id);
    }

    public function test_unverified_invoice_cannot_be_settled_by_calling_billing_directly(): void
    {
        $purchase = $this->purchase();
        $this->expectException(ValidationException::class);
        app(Billing::class)->settle($purchase);
    }

    public function test_invoice_page_is_tenant_scoped_and_printable(): void
    {
        $this->withoutVite();
        $this->purchase();
        $invoice = Invoice::firstOrFail();
        $this->actingAs($this->owner)->get('http://cloud.localhost/organizations/'.$this->org->id.'/billing/invoices/'.$invoice->id)
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Invoice')->where('invoice.total_minor', 1000));
        $other = User::factory()->create();
        $this->actingAs($other)->getJson('http://cloud.localhost/organizations/'.$this->org->id.'/billing/invoices/'.$invoice->id)->assertNotFound();
    }

    public function test_discounted_purchase_does_not_receive_undiscounted_proration_credit(): void
    {
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $campaign = PromotionCampaign::create(['name' => 'Half price fixture', 'type' => 'percentage', 'value' => 50, 'currency' => null, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'max_redemptions' => 1, 'per_organization_limit' => 1, 'is_active' => true]);
        $campaign->plans()->attach($plan->id);
        PromotionCode::create(['promotion_campaign_id' => $campaign->id, 'code' => 'HALF']);
        $initial = app(Purchases::class)->request($this->org, $this->owner, $plan, 'discounted-credit-fixture', 'HALF');
        $this->pay($initial);
        $this->travel(10)->days();
        $period = $this->subscription()->currentPeriod;
        $period->update(['credit_price_minor' => null]);
        try {
            app(Billing::class)->quote($this->subscription()->ownership, Plan::where('code', 'business')->firstOrFail()->latestVersion, 'monthly', 'change');
            $this->fail('Unreconciled historical discount received automatic credit');
        } catch (ValidationException) {
            $this->assertSame(500, $initial->total_minor);
        }
        $period->update(['credit_price_minor' => 500]);
        $upgrade = $this->purchase('business', 'change');
        $this->assertSame(339, $upgrade->credit_minor);
        $this->assertSame(1016, $upgrade->total_minor);
    }

    public function test_over_limit_content_is_retained_and_serving_pauses_until_reduced(): void
    {
        $this->pay($this->purchase());
        $site = $this->org->websites()->create(['name' => 'Retained source fixture', 'origin' => 'https://retained.example.com']);
        $this->subscription()->ownership->update(['website_id' => $site->id]);
        $bot = $this->org->chatbots()->create(['website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome']);
        $source = KnowledgeSource::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'title' => 'Retained content', 'kind' => 'text', 'body' => 'Reference', 'content_hash' => hash('sha256', 'Reference'), 'enabled' => true, 'indexed_units' => 51]);
        try {
            app(ServingAllowance::class)->assertWithinLimit($this->org, $bot->id);
            $this->fail('Over-limit serving was allowed');
        } catch (ValidationException) {
            $this->assertDatabaseHas('pro_ac_knowledge_sources', ['id' => $source->id, 'indexed_units' => 51]);
        }
        $source->update(['enabled' => false]);
        app(ServingAllowance::class)->assertWithinLimit($this->org, $bot->id);
        $this->assertDatabaseHas('pro_ac_knowledge_sources', ['id' => $source->id, 'enabled' => false]);
    }

    public function test_recurring_discount_is_frozen_and_does_not_redeem_twice(): void
    {
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $campaign = PromotionCampaign::create(['name' => 'Recurring fixture', 'type' => 'percentage', 'value' => 50, 'currency' => null, 'duration' => 'recurring', 'duration_months' => 2, 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'max_redemptions' => 1, 'per_organization_limit' => 1, 'is_active' => true]);
        $campaign->plans()->attach($plan->id);
        PromotionCode::create(['promotion_campaign_id' => $campaign->id, 'code' => 'RECURRING']);
        $initial = app(Purchases::class)->request($this->org, $this->owner, $plan, 'recurring-discount-fixture', 'RECURRING');
        $this->pay($initial);
        $campaign->update(['value' => 10, 'is_active' => false]);
        $renewal = $this->purchase('standard', 'renewal');
        $this->assertSame(500, $renewal->total_minor);
        $this->pay($renewal);
        $this->assertDatabaseCount('promotion_redemptions', 1);
        $this->assertDatabaseCount('subscription_discounts', 1);
        $next = $this->purchase('standard', 'renewal');
        $this->assertSame(1000, $next->total_minor);
    }

    public function test_full_price_historical_contract_has_a_verifiable_credit_basis(): void
    {
        $this->pay($this->purchase());
        $this->subscription()->currentPeriod->update(['credit_price_minor' => null]);
        $this->travel(10)->days();
        $upgrade = $this->purchase('business', 'change');
        $this->assertSame(677, $upgrade->credit_minor);
    }
}
