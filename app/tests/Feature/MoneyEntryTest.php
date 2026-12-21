<?php

namespace Tests\Feature;

use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Models;
use App\Support\MoneyAmount;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MoneyEntryTest extends TestCase
{
    use RefreshDatabase;

    private Models\User $admin;

    private Models\User $owner;

    private Models\Organization $org;

    private Models\Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->admin = Models\User::factory()->create(['platform_role_id' => Models\PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->owner = Models\User::factory()->create();
        $this->org = Models\Organization::create(['name' => 'Money entry customer']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->plan = Models\Plan::where('code', 'standard')->firstOrFail();
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public static function amounts(): array
    {
        return [['5', 500], ['10', 1000], ['1.50', 150], ['0.29', 29]];
    }

    private function purchase(int $minor): Models\PurchaseRequest
    {
        app(ProductCatalog::class)->publish($this->plan, ProductCatalog::defaults(), $minor, 'USD');
        $site = $this->org->websites()->create(['name' => 'Money website', 'origin' => 'https://money.example.com']);
        $purchase = app(Purchases::class)->request($this->org, $this->owner, $this->plan->fresh(), 'money-entry-purchase', null, $site->id);
        app(Purchases::class)->submit($this->org, $this->owner, $purchase->id, 'bank', 'customer-reference');

        return $purchase;
    }

    private function review(): array
    {
        return ['decision' => 'approved', 'reason' => 'Verified independent bank transaction', 'method' => 'bank', 'external_identity' => 'trusted-transaction', 'currency' => 'USD', 'trusted_source_confirmed' => true];
    }

    #[DataProvider('amounts')]
    public function test_review_uses_normal_amounts_and_records_exact_minor_units(string $amount, int $minor): void
    {
        $purchase = $this->purchase($minor);
        $this->post('/administration/commerce/purchases/'.$purchase->id.'/review', [...$this->review(), 'amount' => $amount])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $purchase->fresh()->state);
        $this->assertDatabaseHas('payment_transactions', ['external_identity_hash' => hash('sha256', 'trusted-transaction'), 'amount_minor' => $minor]);
        $this->assertSame($amount === '5' ? '5.00' : ($amount === '10' ? '10.00' : $amount), MoneyAmount::decimal($minor));
    }

    public function test_bad_review_values_never_allocate_payment_and_legacy_remains_exact(): void
    {
        $purchase = $this->purchase(500);
        $url = '/administration/commerce/purchases/'.$purchase->id.'/review';
        foreach (['-5', '5.001', '5e0', '1000000.01', '', ['5']] as $amount) {
            $this->post($url, [...$this->review(), 'amount' => $amount])->assertSessionHasErrors('amount');
        }
        $this->post($url, [...$this->review(), 'amount' => '5', 'amount_minor' => 500])->assertSessionHasErrors('amount');
        foreach ([['amount' => '4'], ['amount' => '5', 'currency' => 'EUR'], ['amount' => '5', 'external_identity' => null], ['amount' => '5', 'trusted_source_confirmed' => false]] as $invalid) {
            $this->post($url, array_replace($this->review(), $invalid))->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertNotSame('approved', $purchase->fresh()->state);
        $this->actingAs($this->owner)->post($url, [...$this->review(), 'amount' => '5'])->assertForbidden();
        $this->actingAs($this->admin)->post($url, [...$this->review(), 'amount_minor' => 500])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payment_transactions', ['amount_minor' => 500]);
    }

    public function test_yearly_price_uses_decimal_amount_and_supports_clearing_and_legacy(): void
    {
        $url = '/administration/commerce/plans/'.$this->plan->id;
        $terms = ['monthly_responses' => 1000, 'indexed_pages' => 50, 'is_active' => true, 'is_public' => true, 'is_purchasable' => true, 'price_amount' => '5'];
        $this->patch($url, [...$terms, 'yearly_price_amount' => '50.29'])->assertSessionHasNoErrors();
        $this->assertSame(5029, $this->plan->versions()->latest('version')->firstOrFail()->yearly_price_minor);
        foreach (['-1', '1.001', '1e2', '1000000.01'] as $amount) {
            $this->patch($url, [...$terms, 'yearly_price_amount' => $amount])->assertSessionHasErrors('yearly_price_amount');
        }
        $this->patch($url, [...$terms, 'yearly_price_amount' => '50', 'yearly_price_minor' => 5000])->assertSessionHasErrors('yearly_price_amount');
        $this->patch($url, [...$terms, 'yearly_price_minor' => 6000])->assertSessionHasNoErrors();
        $this->assertSame(6000, $this->plan->versions()->latest('version')->firstOrFail()->yearly_price_minor);
        $this->patch($url, [...$terms, 'yearly_price_amount' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->plan->versions()->latest('version')->firstOrFail()->yearly_price_minor);
    }

    private function promotion(): array
    {
        return ['name' => 'Fixed discount', 'type' => 'fixed', 'currency' => 'USD', 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String(), 'max_redemptions' => 10, 'per_organization_limit' => 1, 'is_active' => true, 'code' => 'MONEYTEST', 'plan_ids' => [$this->plan->id]];
    }

    public function test_fixed_discounts_and_percentages_keep_their_distinct_units(): void
    {
        $url = '/administration/promotions';
        foreach (['0', '-5', '5.001', '5e0', '1000000.01'] as $amount) {
            $this->post($url, [...$this->promotion(), 'amount' => $amount])->assertSessionHasErrors('amount');
        }
        $this->post($url, [...$this->promotion(), 'amount' => '5', 'value' => 500])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('promotion_campaigns', 0);
        $this->post($url, [...$this->promotion(), 'amount' => '5.29'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotion_campaigns', ['type' => 'fixed', 'value' => 529]);
        $this->post($url, [...$this->promotion(), 'code' => 'LEGACY', 'value' => 500])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotion_campaigns', ['type' => 'fixed', 'value' => 500]);
        $this->post($url, [...$this->promotion(), 'code' => 'PERCENT', 'type' => 'percentage', 'value' => 5])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('promotion_campaigns', ['type' => 'percentage', 'value' => 5]);
        $this->post($url, [...$this->promotion(), 'code' => 'BADPERCENT', 'type' => 'percentage', 'value' => 101])->assertSessionHasErrors('value');
        $this->post($url, [...$this->promotion(), 'code' => 'MIXED', 'type' => 'percentage', 'value' => 5, 'amount' => '5'])->assertSessionHasErrors('amount');
    }
}
