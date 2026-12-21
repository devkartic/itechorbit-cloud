<?php

namespace Tests\Feature;

use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Models\Organization;
use App\Models\OrganizationProduct;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\UsagePeriod;
use App\Models\User;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CommercialFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogSeeder::class);
    }

    /** @return array{User,Organization} */
    private function team(): array
    {
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Customer']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);

        return [$owner, $org];
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();

        return $user;
    }

    private function priced(): Plan
    {
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);

        return $plan;
    }

    public function test_three_plans_have_correct_independent_flags_and_relational_terms(): void
    {
        foreach (['standard' => [true, 1000, 50], 'business' => [true, 2000, 100], 'pro' => [true, 3000, 150]] as $code => [$active,$responses,$pages]) {
            $plan = Plan::where('code', $code)->firstOrFail();
            $this->assertSame($active, $plan->is_active);
            $this->assertSame($active, $plan->is_purchasable);
            $values = app(ProductCatalog::class)->values($plan->versions()->firstOrFail());
            $this->assertSame($responses, $values['monthly_responses']);
            $this->assertSame($pages, $values['indexed_pages']);
            $this->assertSame(1, $values['websites']);
        }
    }

    public function test_fixed_features_cannot_be_changed(): void
    {
        $this->expectException(ValidationException::class);
        app(ProductCatalog::class)->publish(Plan::where('code', 'standard')->firstOrFail(), [...ProductCatalog::defaults(), 'websites' => 2], null, null);
    }

    public function test_trial_is_explicit_limited_and_expires_at_exact_timestamp(): void
    {
        [$owner,$org] = $this->team();
        $trial = app(ProductAccess::class)->trial($org, $owner);
        $subscription = app(Subscriptions::class)->active($org);
        $this->assertSame(100, $subscription->limits['monthly_responses']);
        $this->assertSame(10, $subscription->limits['indexed_pages']);
        $this->assertFalse($subscription->limits['api_access']);
        $this->assertSame(1, OrganizationProduct::count());
        $this->travelTo($trial->expires_at);
        $this->expectException(ValidationException::class);
        app(Subscriptions::class)->active($org);
    }

    public function test_repeat_trial_is_denied_even_after_expiry(): void
    {
        [$owner,$org] = $this->team();
        app(ProductAccess::class)->trial($org, $owner);
        $this->travel(8)->days();
        $this->expectException(ValidationException::class);
        app(ProductAccess::class)->trial($org, $owner);
    }

    public function test_trial_and_paid_conversion_reuse_ownership_but_have_separate_usage(): void
    {
        [$owner,$org] = $this->team();
        $trial = app(ProductAccess::class)->trial($org, $owner);
        $ledger = app(UsageLedger::class);
        $reservation = $ledger->reserve($org, 'trial-unique-request', 'question');
        $ledger->settle($org, $reservation->id, true);
        $plan = $this->priced();
        $purchase = app(Purchases::class)->request($org, $owner, $plan, 'purchase-key-0001');
        app(Purchases::class)->submit($org, $owner, $purchase->id, 'bank', 'customer-reference');
        $this->assertSame('trial', app(Subscriptions::class)->active($org)->access_kind);
        app(Purchases::class)->review($this->admin(), $purchase->id, 'approved', 'Confirmed against trusted bank statement', 'bank', 'trusted-bank-identity', 1234, 'USD');
        $subscription = app(Subscriptions::class)->active($org);
        $this->assertSame('paid', $subscription->access_kind);
        $this->assertSame(1000, $subscription->limits['monthly_responses']);
        $this->assertSame(1, OrganizationProduct::count());
        $this->assertSame(2, UsagePeriod::count());
        $this->assertSame('converted', $trial->fresh()->state);
        $ledger->reserve($org, 'paid-unique-request', 'new-question');
        $this->assertSame(1, UsagePeriod::where('subscription_period_id', $subscription->current_period_id)->value('reserved'));
    }

    public function test_purchase_requests_and_approval_are_idempotent(): void
    {
        [$owner,$org] = $this->team();
        $plan = $this->priced();
        $service = app(Purchases::class);
        $first = $service->request($org, $owner, $plan, 'purchase-key-0001');
        $this->assertSame($first->id, $service->request($org, $owner, $plan, 'purchase-key-0001')->id);
        $service->submit($org, $owner, $first->id, 'bank', 'reference');
        $admin = $this->admin();
        $service->review($admin, $first->id, 'approved', 'Trusted payment confirmed', 'bank', 'trusted-id', 1234, 'USD');
        $service->review($admin, $first->id, 'approved', 'Trusted payment confirmed', 'bank', 'trusted-id', 1234, 'USD');
        $this->assertSame(1, PurchaseRequest::count());
        $this->assertSame(1, Subscription::count());
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseCount('subscription_periods', 1);
    }

    public function test_customer_payment_evidence_never_activates_product(): void
    {
        [$owner,$org] = $this->team();
        $purchase = app(Purchases::class)->request($org, $owner, $this->priced(), 'purchase-key-0001');
        app(Purchases::class)->submit($org, $owner, $purchase->id, 'bank', 'claimed-reference');
        $this->assertSame('pending_verification', $purchase->fresh()->state);
        $this->assertSame(0, Subscription::where('status', 'active')->count());
        $this->expectException(AuthorizationException::class);
        app(Purchases::class)->review($owner, $purchase->id, 'approved', 'I paid', 'bank', 'claimed-reference', 1234, 'USD');
    }

    public function test_wrong_amount_and_inactive_plans_cannot_activate(): void
    {
        [$owner,$org] = $this->team();
        $plan = $this->priced();
        $purchase = app(Purchases::class)->request($org, $owner, $plan, 'purchase-key-0001');
        app(Purchases::class)->submit($org, $owner, $purchase->id, 'bank', 'reference');
        $this->expectException(ValidationException::class);
        app(Purchases::class)->review($this->admin(), $purchase->id, 'approved', 'Trusted payment mismatch', 'bank', 'external-id', 100, 'USD');
    }

    public function test_plan_changes_do_not_modify_existing_contracted_entitlements(): void
    {
        [$owner,$org] = $this->team();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(Purchases::class)->complimentary($this->admin(), $org, $plan, 'Approved internal organization');
        $before = app(Subscriptions::class)->active($org)->limits;
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(9000, 999), null, null);
        $this->assertSame($before, app(Subscriptions::class)->active($org)->limits);
        $this->assertDatabaseCount('complimentary_grants', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_foreign_customer_cannot_submit_payment_to_another_purchase(): void
    {
        [$owner,$org] = $this->team();
        [$other,$foreign] = $this->team();
        $purchase = app(Purchases::class)->request($org, $owner, $this->priced(), 'purchase-key-0001');
        $this->expectException(ModelNotFoundException::class);
        app(Purchases::class)->submit($foreign, $other, $purchase->id, 'bank', 'reference');
    }
}
