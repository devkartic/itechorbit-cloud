<?php

namespace Tests\Feature;

use App\Domain\Organizations\Onboarding;
use App\Domain\Organizations\OrganizationNames;
use App\Domain\Organizations\Ownership;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Websites\WebsiteClaims;
use App\Domain\Websites\WebsiteNames;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PromotionCampaign;
use App\Models\PromotionCode;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Models\WebsiteClaim;
use App\Services\AccessManagement;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkflowConcurrencyTest extends TestCase
{
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // Forked connections commit fixtures: the next transactional test needs a fresh isolated schema.
            RefreshDatabaseState::$migrated = false;
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Native MariaDB and pcntl required.');
        }
        if (! preg_match('/^itoc_test_[a-f0-9]{12}$/D', (string) config('database.connections.mariadb.database'))) {
            $this->fail('Refusing a non-test database.');
        }
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(CatalogSeeder::class);
    }

    /** @return array{Organization,User} */
    private function team(): array
    {
        $org = Organization::create(['name' => 'Native workflow race']);
        $owner = User::factory()->create();
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);

        return [$org, $owner];
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();

        return $user;
    }

    /** @param callable(int):void $operation @return list<string> */
    private function race(callable $operation): array
    {
        $dir = sys_get_temp_dir().'/itoc-workflow-'.bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        DB::disconnect('mariadb');
        $children = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('Cannot fork workflow test');
                }
                if ($pid === 0) {
                    DB::purge('mariadb');
                    touch($dir.'/ready-'.$i);
                    $deadline = microtime(true) + 10;
                    while (! is_file($dir.'/go') && microtime(true) < $deadline) {
                        usleep(1000);
                    }
                    try {
                        $operation($i);
                        $result = 'success';
                    } catch (ValidationException) {
                        $result = 'denied';
                    } catch (\Throwable $error) {
                        $result = 'error:'.get_class($error);
                    }
                    file_put_contents($dir.'/result-'.$i, $result);
                    exit(0);
                }$children[] = $pid;
            }
            $deadline = microtime(true) + 10;
            while ((! is_file($dir.'/ready-0') || ! is_file($dir.'/ready-1')) && microtime(true) < $deadline) {
                usleep(1000);
            }touch($dir.'/go');
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status));
            }
            DB::purge('mariadb');
            $results = [file_get_contents($dir.'/result-0'), file_get_contents($dir.'/result-1')];
            sort($results);

            return $results;
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }rmdir($dir);
            DB::purge('mariadb');
        }
    }

    public function test_parallel_onboarding_cannot_create_duplicate_names_for_one_owner(): void
    {
        $user = User::factory()->create();
        $names = ['Concurrent company', '  CONCURRENT   company  '];
        $this->assertSame(['denied', 'success'], $this->race(fn ($i) => app(Onboarding::class)->create($user, $names[$i])));
        $this->assertSame(1, Organization::where('onboarding_user_id', $user->id)->count());
        $this->assertSame(1, $user->organizations()->count());
    }

    public function test_concurrent_rename_and_creation_cannot_claim_the_same_owner_name(): void
    {
        $user = User::factory()->create();
        $org = app(Onboarding::class)->create($user, 'Original '.bin2hex(random_bytes(6)));
        $target = 'Shared target '.bin2hex(random_bytes(6));
        $result = $this->race(function ($index) use ($user, $org, $target): void {
            if ($index === 0) {
                app(Onboarding::class)->create($user, $target);
            } else {
                DB::transaction(function () use ($org, $target): void {
                    $current = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
                    $current->update(['name' => app(OrganizationNames::class)->forOrganization($current, $target)]);
                }, 3);
            }
        });
        $this->assertSame(['denied', 'success'], $result);
        $this->assertSame(1, $user->organizations()->where('name', $target)->count());
    }

    public function test_concurrent_transfer_and_creation_cannot_give_recipient_duplicate_names(): void
    {
        [$org, $owner] = $this->team();
        $recipient = User::factory()->create();
        $org->users()->attach($recipient->id, ['role_id' => $org->roles()->where('key', 'member')->value('id')]);
        $transfer = app(Ownership::class)->initiate($org, $owner, $recipient);
        $result = $this->race(function ($index) use ($org, $recipient, $transfer): void {
            if ($index === 0) {
                app(Onboarding::class)->create($recipient, $org->name);
            } else {
                app(Ownership::class)->decide($org, $recipient, $transfer->id, true);
            }
        });
        $this->assertSame(['denied', 'success'], $result);
        $owned = $recipient->organizations()->whereHas('memberships', fn ($query) => $query->where('user_id', $recipient->id)->whereHas('role', fn ($role) => $role->where('key', 'owner')))->where('name', $org->name)->count();
        $this->assertSame(1, $owned);
    }

    public function test_competing_checkout_creates_one_open_request_and_one_ownership(): void
    {
        [$org,$owner] = $this->team();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);
        $this->assertSame(['denied', 'success'], $this->race(fn ($i) => app(Purchases::class)->request($org, $owner, $plan, 'race-checkout-'.$i)));
        $this->assertSame(1, $org->productsOwned()->count());
        $this->assertSame(1, PurchaseRequest::where('organization_id', $org->id)->count());
    }

    public function test_duplicate_payment_approval_activates_once(): void
    {
        [$org,$owner] = $this->team();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);
        $purchase = app(Purchases::class)->request($org, $owner, $plan, 'race-payment-123');
        app(Purchases::class)->submit($org, $owner, $purchase->id, 'fixture', 'synthetic-ref');
        $admin = $this->admin();
        $external = 'synthetic-'.bin2hex(random_bytes(12));
        $this->assertSame(['success', 'success'], $this->race(fn ($i) => app(Purchases::class)->review($admin, $purchase->id, 'approved', 'Verified synthetic transaction', 'fixture', $external, 1234, 'USD')));
        $this->assertSame(1, DB::table('payment_transactions')->where('purchase_request_id', $purchase->id)->count());
        $this->assertSame(1, $org->subscriptions()->firstOrFail()->periods()->count());
    }

    public function test_two_organizations_compete_for_one_promotion_redemption(): void
    {
        [$first,$firstOwner] = $this->team();
        [$second,$secondOwner] = $this->team();
        $teams = [[$first, $firstOwner], [$second, $secondOwner]];
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1000, 'USD');
        $plan->update(['is_purchasable' => true]);
        $campaign = PromotionCampaign::create(['name' => 'Native limited campaign', 'type' => 'percentage', 'value' => 10, 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'max_redemptions' => 1, 'per_organization_limit' => 1, 'is_active' => true]);
        $campaign->plans()->attach($plan->id);
        $code = 'RACE-'.strtoupper(bin2hex(random_bytes(8)));
        PromotionCode::create(['promotion_campaign_id' => $campaign->id, 'code' => $code]);
        $this->assertSame(['denied', 'success'], $this->race(fn ($i) => app(Purchases::class)->request($teams[$i][0], $teams[$i][1], $plan, 'promotion-race-'.$i, $code)));
        $this->assertSame(1, $campaign->redemptions()->whereNull('released_at')->count());
    }

    public function test_competing_ownership_requests_leave_one_pending_transfer(): void
    {
        [$org,$owner] = $this->team();
        $members = [];
        for ($i = 0; $i < 2; $i++) {
            $member = User::factory()->create();
            $org->users()->attach($member->id, ['role_id' => $org->roles()->where('key', 'member')->value('id')]);
            $members[] = $member;
        }
        $this->assertSame(['denied', 'success'], $this->race(fn ($i) => app(Ownership::class)->initiate($org, $owner, $members[$i])));
        $this->assertSame(1, $org->ownershipTransfers()->where('state', 'pending')->count());
    }

    public function test_simultaneous_owner_suspension_preserves_the_last_active_owner(): void
    {
        [$org,$owner] = $this->team();
        $other = User::factory()->create();
        $org->users()->attach($other->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $admin = $this->admin();
        $targets = [$owner, $other];
        $this->assertSame(['denied', 'success'], $this->race(fn ($i) => app(AccessManagement::class)->status($admin, null, $targets[$i], false)));
        $this->assertSame(1, $org->memberships()->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->whereHas('user', fn ($q) => $q->where('is_active', true))->count());
    }

    public function test_concurrent_upgrades_create_only_one_adjustment_obligation(): void
    {
        [$org, $owner] = $this->team();
        $standard = Plan::where('code', 'standard')->firstOrFail();
        $service = app(Purchases::class);
        $initial = $service->request($org, $owner, $standard, 'initial-race-upgrade');
        $service->submit($org, $owner, $initial->id, 'fixture', 'synthetic-ref');
        $service->review($this->admin(), $initial->id, 'approved', 'Verified synthetic bank transaction', 'fixture', 'initial-'.$initial->id, $initial->total_minor, $initial->currency);
        $business = Plan::where('code', 'business')->firstOrFail();
        app(ProductCatalog::class)->publish($business, ProductCatalog::defaults(2000, 100), $initial->total_minor + 1000, 'USD');
        $results = $this->race(fn ($i) => app(Purchases::class)->request($org, $owner, $business, 'upgrade-race-'.$i, null, null, 'monthly', 'change'));
        sort($results);
        $this->assertSame(['denied', 'success'], $results);
        $this->assertSame(1, PurchaseRequest::where('organization_id', $org->id)->where('intent', 'change')->count());
        $this->assertSame($standard->id, $org->subscriptions()->firstOrFail()->plan_id);
    }

    public function test_concurrent_renewal_approvals_extend_coverage_once(): void
    {
        [$org, $owner] = $this->team();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $service = app(Purchases::class);
        $admin = $this->admin();
        $initial = $service->request($org, $owner, $plan, 'initial-race-renewal');
        $service->submit($org, $owner, $initial->id, 'fixture', 'synthetic-ref');
        $service->review($admin, $initial->id, 'approved', 'Verified synthetic bank transaction', 'fixture', 'initial-'.$initial->id, $initial->total_minor, $initial->currency);
        $renewal = $service->request($org, $owner, $plan, 'renewal-race-payment', null, null, 'monthly', 'renewal');
        $service->submit($org, $owner, $renewal->id, 'fixture', 'synthetic-ref');
        $this->assertSame(['success', 'success'], $this->race(fn ($i) => app(Purchases::class)->review($admin, $renewal->id, 'approved', 'Verified synthetic renewal transaction', 'fixture', 'renewal-'.$renewal->id, $renewal->total_minor, $renewal->currency)));
        $this->assertSame(2, $org->subscriptions()->firstOrFail()->periods()->count());
        $this->assertSame(1, DB::table('payment_transactions')->where('purchase_request_id', $renewal->id)->count());
    }

    public function test_concurrent_website_rename_and_creation_cannot_claim_the_same_name(): void
    {
        [$org, $owner] = $this->team();
        $site = $org->websites()->create(['name' => 'Original site', 'origin' => 'https://original.example.com']);
        $result = $this->race(function ($index) use ($org, $site): void {
            DB::transaction(function () use ($index, $org, $site): void {
                $name = app(WebsiteNames::class)->forOrganization($org, 'Shared site', $index === 0 ? $site->id : null);
                if ($index === 0) {
                    $site->update(['name' => $name]);
                } else {
                    $org->websites()->create(['name' => $name, 'origin' => 'https://new.example.com']);
                }
            }, 3);
        });
        $this->assertSame(['denied', 'success'], $result);
        $this->assertSame(1, $org->websites()->where('name', 'Shared site')->count());
    }

    public function test_simultaneous_verified_claims_have_only_one_winner(): void
    {
        [$a, $ownerA] = $this->team();
        [$b, $ownerB] = $this->team();
        $sites = [$a->websites()->create(['name' => 'A', 'origin' => 'https://claim.example.com']), $b->websites()->create(['name' => 'B', 'origin' => 'https://claim.example.com'])];
        foreach ($sites as $index => $site) {
            app(WebsiteClaims::class)->issue($site, $index === 0 ? $ownerA : $ownerB);
        }
        $result = $this->race(function ($index) use ($sites): void {
            if (! app(WebsiteClaims::class)->record($sites[$index]->fresh(), true)) {
                throw ValidationException::withMessages(['claim' => 'Another organization holds the claim.']);
            }
        });
        $this->assertSame(['denied', 'success'], $result);
        $this->assertSame(1, WebsiteClaim::where('hostname', 'claim.example.com')->count());
        $this->assertSame(1, collect($sites)->filter(fn ($site) => app(WebsiteClaims::class)->current($site))->count());
    }

    /** @return array{Organization,User,PurchaseRequest} */
    private function pendingMonthlyUpgrade(): array
    {
        [$org, $owner] = $this->team();
        $admin = $this->admin();
        foreach (['standard' => [1000, 50, 500], 'business' => [1500, 100, 800]] as $code => [$responses, $pages, $price]) {
            app(ProductCatalog::class)->publish(Plan::where('code', $code)->firstOrFail(), ProductCatalog::defaults($responses, $pages), $price, 'USD');
        }
        $service = app(Purchases::class);
        $initial = $service->request($org, $owner, Plan::where('code', 'standard')->firstOrFail(), 'initial-race-extra');
        $service->submit($org, $owner, $initial->id, 'bank', 'initial-race-evidence');
        $service->review($admin, $initial->id, 'approved', 'Verified synthetic initial payment', 'bank', 'initial-'.$initial->id, $initial->total_minor, 'USD');
        $upgrade = $service->request($org, $owner, Plan::where('code', 'business')->firstOrFail(), 'upgrade-race-extra', null, null, 'monthly', 'change');
        $service->submit($org, $owner, $upgrade->id, 'bank', 'upgrade-race-evidence');

        return [$org, $admin, $upgrade];
    }

    public function test_duplicate_monthly_upgrade_approval_creates_one_period_and_payment(): void
    {
        [$org, $admin, $purchase] = $this->pendingMonthlyUpgrade();
        $this->assertSame(['success', 'success'], $this->race(fn ($i) => app(Purchases::class)->review($admin, $purchase->id, 'approved', 'Verified synthetic upgrade payment', 'bank', 'upgrade-'.$purchase->id, $purchase->total_minor, 'USD')));
        $this->assertSame(1, DB::table('payment_transactions')->where('purchase_request_id', $purchase->id)->count());
        $this->assertSame(2, $org->subscriptions()->firstOrFail()->periods()->count());
        $this->assertSame(1, $org->usagePeriods()->count());
    }

    public function test_monthly_upgrade_and_usage_reservation_keep_one_usage_window(): void
    {
        [$org, $admin, $purchase] = $this->pendingMonthlyUpgrade();
        $window = $org->usagePeriods()->firstOrFail();
        $this->assertSame(['success', 'success'], $this->race(function ($i) use ($org, $admin, $purchase): void {
            if ($i === 0) {
                app(Purchases::class)->review($admin, $purchase->id, 'approved', 'Verified synthetic upgrade payment', 'bank', 'upgrade-'.$purchase->id, $purchase->total_minor, 'USD');
            } else {
                app(UsageLedger::class)->reserve($org, 'upgrade-concurrent-answer', 'question');
            }
        }));
        $this->assertSame(1, $window->fresh()->reserved);
        $this->assertSame(0, $window->fresh()->used);
        $this->assertSame(1, $org->usagePeriods()->count());
        $this->assertSame($purchase->billing_snapshot['limits']['monthly_responses'], $window->fresh()->response_limit);
    }
}
