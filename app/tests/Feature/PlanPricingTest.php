<?php

namespace Tests\Feature;

use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Models;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlanPricingTest extends TestCase
{
    use RefreshDatabase;

    private Models\User $admin;

    private Models\Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->admin = Models\User::factory()->create();
        $this->admin->forceFill(['platform_role_id' => Models\PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->plan = Models\Plan::where('code', 'standard')->firstOrFail();
    }

    private function url(): string
    {
        return 'http://cloud.localhost/administration/commerce/plans/'.$this->plan->id;
    }

    /** @return array<string,mixed> */
    private function terms(): array
    {
        return ['monthly_responses' => 1200, 'indexed_pages' => 60, 'is_active' => true, 'is_public' => true, 'is_purchasable' => true];
    }

    /** @return array<string,array{string,int}> */
    public static function amounts(): array
    {
        return ['whole' => ['100', 10000], 'two decimals' => ['100.50', 10050], 'one decimal' => ['12.3', 1230], 'subunit' => ['0.99', 99], 'one cent' => ['0.01', 1], 'free' => ['0', 0], 'ceiling' => ['1000000.00', 100000000]];
    }

    #[DataProvider('amounts')]
    public function test_publishing_converts_decimal_prices_exactly_and_defaults_to_usd(string $amount, int $expected): void
    {
        $old = $this->plan->versions()->latest('version')->firstOrFail();
        $count = $this->plan->versions()->count();
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => $amount])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'Plan version published; current contracts preserved.');
        $version = $this->plan->versions()->latest('version')->firstOrFail();
        $this->assertSame($expected, $version->price_minor);
        $this->assertSame('USD', $version->currency);
        $this->assertSame($count + 1, $this->plan->versions()->count());
        $this->assertSame(500, $old->fresh()->price_minor);
        $this->get('http://cloud.localhost/administration/manage/plans/'.$this->plan->id.'/edit')->assertOk()->assertInertia(fn (Page $page) => $page
            ->where('title', 'Edit plan · Standard')
            ->where('values.price_amount', sprintf('%d.%02d', intdiv($expected, 100), $expected % 100))
            ->where('values.currency', 'USD')
            ->where('stayOnSuccess', true));
    }

    /** @return array<string,array{mixed}> */
    public static function invalidAmounts(): array
    {
        return ['negative' => ['-1.00'], 'extra decimals' => ['100.501'], 'over ceiling' => ['1000000.01'], 'text' => ['one hundred'], 'exponent' => ['1e2'], 'comma' => ['1,000.00'], 'array' => [['100']]];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_prices_do_not_publish_and_keep_the_form_context(mixed $amount): void
    {
        $edit = 'http://cloud.localhost/administration/manage/plans/'.$this->plan->id.'/edit';
        $count = $this->plan->versions()->count();
        $this->from($edit)->patch($this->url(), [...$this->terms(), 'price_amount' => $amount, 'currency' => 'USD'])->assertRedirect($edit)->assertSessionHasErrors('price_amount');
        $this->assertSame($count, $this->plan->versions()->count());
        $this->withCookie(config('session.cookie'), session()->getId())->get($edit)->assertOk()->assertInertia(fn (Page $page) => $page->where('title', 'Edit plan · Standard')->has('errors.price_amount'));
    }

    public function test_custom_currency_and_legacy_minor_unit_requests_remain_supported(): void
    {
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => '123.45', 'currency' => 'EUR'])->assertSessionHasNoErrors();
        $version = $this->plan->versions()->latest('version')->firstOrFail();
        $this->assertSame('EUR', $version->currency);
        $this->assertSame(12345, $version->price_minor);
        $this->get('http://cloud.localhost/administration/manage/plans/'.$this->plan->id.'/edit')->assertInertia(fn (Page $page) => $page->where('values.currency', 'EUR'));
        $this->patch($this->url(), [...$this->terms(), 'price_minor' => 1234, 'currency' => 'USD'])->assertSessionHasNoErrors();
        $this->assertSame(1234, $this->plan->versions()->latest('version')->firstOrFail()->price_minor);
        $count = $this->plan->versions()->count();
        foreach (['12.34', null] as $amount) {
            $this->patch($this->url(), [...$this->terms(), 'price_minor' => 1234, 'price_amount' => $amount])->assertSessionHasErrors('price_amount');
        }
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => '12.34', 'currency' => 'usd'])->assertSessionHasErrors('currency');
        $this->assertSame($count, $this->plan->versions()->count());
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => '12.34', 'currency' => ''])->assertSessionHasNoErrors();
        $this->assertSame('USD', $this->plan->versions()->latest('version')->firstOrFail()->currency);
    }

    public function test_unpriced_plans_remain_unavailable_and_active_pricing_is_required_for_purchase(): void
    {
        $this->plan = Models\Plan::create(['product_id' => $this->plan->product_id, 'code' => 'unpriced-fixture', 'name' => 'Unpriced fixture', 'billing_cycle' => 'monthly', 'price_minor' => null, 'currency' => null, 'limits' => ProductCatalog::defaults(), 'is_active' => false, 'is_public' => false, 'is_purchasable' => false]);
        $this->get('http://cloud.localhost/administration/manage/plans/'.$this->plan->id.'/edit')->assertInertia(fn (Page $page) => $page->where('values.price_amount', '')->where('values.currency', 'USD'));
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => '', 'currency' => 'USD', 'is_purchasable' => false])->assertSessionHasNoErrors();
        $version = $this->plan->versions()->latest('version')->firstOrFail();
        $this->assertNull($version->price_minor);
        $this->assertNull($version->currency);
        $this->assertFalse($this->plan->fresh()->is_purchasable);
        $count = $this->plan->versions()->count();
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => ''])->assertSessionHasErrors('is_purchasable');
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => '100.50', 'is_active' => false])->assertSessionHasErrors('is_purchasable');
        $this->assertSame($count, $this->plan->versions()->count());
    }

    public function test_existing_subscription_contract_is_unchanged_and_updates_require_permission_and_password(): void
    {
        $owner = Models\User::factory()->create();
        $org = Models\Organization::create(['name' => 'Pricing customer']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        app(Purchases::class)->complimentary($this->admin, $org, $this->plan, 'Plan pricing contract preservation test');
        $subscription = $org->subscriptions()->firstOrFail();
        $period = $subscription->currentPeriod()->firstOrFail();
        $snapshot = $period->getAttributes();
        $entitlements = $period->features()->pluck('period_entitlements.value', 'product_features.code')->all();
        $this->patch($this->url(), [...$this->terms(), 'price_amount' => '100.50'])->assertSessionHasNoErrors();
        $this->assertSame($snapshot, $period->fresh()->getAttributes());
        $this->assertSame($entitlements, $period->features()->pluck('period_entitlements.value', 'product_features.code')->all());
        $count = $this->plan->versions()->count();
        $this->withSession(['auth.password_confirmed_at' => 0])->patch($this->url(), [...$this->terms(), 'price_amount' => '12.34'])->assertRedirect(route('password.confirm'));
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->patch($this->url(), [...$this->terms(), 'price_amount' => '12.34'])->assertForbidden();
        $this->assertSame($count, $this->plan->versions()->count());
    }
}
