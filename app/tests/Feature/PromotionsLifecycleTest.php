<?php

namespace Tests\Feature;

use App\Domain\Notifications\Lifecycle;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PromotionCampaign;
use App\Models\PromotionCode;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PromotionsLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogSeeder::class);
        Bus::fake();
    }

    /** @return array{User,Organization,Plan} */
    private function team(): array
    {
        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Customer']);
        $org->users()->attach($user->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1001, 'USD');
        $plan->update(['is_purchasable' => true]);

        return [$user, $org, $plan];
    }

    private function campaign(Plan $plan, string $type = 'percentage', int $value = 10): PromotionCampaign
    {
        $campaign = PromotionCampaign::create(['name' => 'Synthetic campaign', 'type' => $type, 'value' => $value, 'currency' => $type === 'fixed' ? 'USD' : null, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'max_redemptions' => 1, 'per_organization_limit' => 1, 'is_active' => true]);
        $campaign->plans()->attach($plan->id);
        PromotionCode::create(['promotion_campaign_id' => $campaign->id, 'code' => 'SYNTHETIC']);

        return $campaign;
    }

    public function test_percentage_is_integer_and_redemption_is_idempotent(): void
    {
        [$user,$org,$plan] = $this->team();
        $this->campaign($plan);
        $purchase = app(Purchases::class)->request($org, $user, $plan, 'purchase-key-0001', 'synthetic');
        $this->assertSame(100, $purchase->discount_minor);
        $this->assertSame(901, $purchase->total_minor);
        $this->assertSame($purchase->id, app(Purchases::class)->request($org, $user, $plan, 'purchase-key-0001', 'synthetic')->id);
        $this->assertDatabaseCount('promotion_redemptions', 1);
    }

    public function test_fixed_discount_is_capped_at_subtotal(): void
    {
        [$user,$org,$plan] = $this->team();
        $this->campaign($plan, 'fixed', 2000);
        $purchase = app(Purchases::class)->request($org, $user, $plan, 'purchase-key-0001', 'SYNTHETIC');
        $this->assertSame(0, $purchase->total_minor);
    }

    public function test_expired_coupon_rolls_back_purchase_and_redemption(): void
    {
        [$user,$org,$plan] = $this->team();
        $campaign = $this->campaign($plan);
        $campaign->update(['ends_at' => now()]);
        try {
            app(Purchases::class)->request($org, $user, $plan, 'purchase-key-0001', 'SYNTHETIC');
            $this->fail('Expired campaign accepted.');
        } catch (ValidationException) {
        }$this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('promotion_redemptions', 0);
    }

    public function test_lifecycle_is_retry_safe_and_never_deletes_expired_data(): void
    {
        [$user,$org,$plan] = $this->team();
        $trial = app(ProductAccess::class)->trial($org, $user);
        $this->travelTo($trial->expires_at);
        app(Lifecycle::class)->tick();
        app(Lifecycle::class)->tick();
        $this->assertSame('expired', $trial->fresh()->state);
        $count = NotificationDelivery::count();
        $this->assertGreaterThan(0, $count);
        app(Lifecycle::class)->tick();
        $this->assertSame($count, NotificationDelivery::count());
        $this->travel(31)->days();
        app(Lifecycle::class)->tick();
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('subscription_trials', 1);
        $this->assertDatabaseHas('outbox_events', ['type' => 'trial.retention_notice']);
    }
}
