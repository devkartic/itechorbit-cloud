<?php

namespace Tests\Feature;

use App\Access\ApiScopes;
use App\AI\Crawling\FetchedPage;
use App\AI\Crawling\OwnershipFetcher;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Notifications\VerifyAccount;
use App\Services\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class CleanInstallationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_registration_organization_website_payment_and_api_access_after_clean_initialization(): void
    {
        $this->withoutVite();
        Notification::fake();
        $this->artisan('cloud:initialize')->assertSuccessful();
        $this->post('http://cloud.localhost/register', ['name' => 'Fresh customer', 'email' => 'fresh-customer@example.com', 'password' => 'Registration!Only-Test7', 'password_confirmation' => 'Registration!Only-Test7'])->assertRedirect('/dashboard');
        $customer = User::where('email', 'fresh-customer@example.com')->firstOrFail();
        Notification::assertSentTo($customer, VerifyAccount::class);
        $this->assertNull($customer->platform_role_id);
        $this->assertFalse($customer->hasVerifiedEmail());
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $customer->id, 'hash' => sha1($customer->email)]);
        $this->get($url)->assertRedirect();
        $customer->refresh();
        $this->assertTrue($customer->hasVerifiedEmail());
        $this->post('http://cloud.localhost/organizations', ['name' => 'Fresh customer organization'])->assertSessionHasNoErrors()->assertRedirect();
        $org = Organization::where('name', 'Fresh customer organization')->firstOrFail();
        $this->assertSame('owner', $org->memberships()->where('user_id', $customer->id)->firstOrFail()->role->key);
        $this->assertSame(3, $org->roles()->count());
        $base = 'http://cloud.localhost/organizations/'.$org->id;
        $this->post($base.'/websites', ['name' => 'Fresh website', 'origin' => 'https://fresh-customer.example.com'])->assertSessionHasNoErrors()->assertRedirect();
        $site = $org->websites()->sole();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $this->post($base.'/billing/purchases', ['website_id' => $site->id, 'plan_id' => $plan->id, 'idempotency_key' => 'fresh-purchase-001'])->assertSessionHasNoErrors()->assertRedirect();
        $purchase = PurchaseRequest::where('organization_id', $org->id)->sole();
        $this->assertSame(500, $purchase->total_minor);
        $this->post($base.'/billing/purchases/'.$purchase->id.'/payment', ['method' => 'bank', 'reference' => 'Synthetic customer bank reference'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('pending_verification', $purchase->fresh()->state);
        $admin = User::where('email', 'kartic.gharami@gmail.com')->firstOrFail();
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->withSession(['auth.version' => $admin->auth_version, 'auth.password_confirmed_at' => time()])->actingAs($admin)
            ->post('http://cloud.localhost/administration/commerce/purchases/'.$purchase->id.'/review', ['decision' => 'approved', 'reason' => 'Verified against the synthetic bank statement', 'method' => 'bank', 'external_identity' => 'synthetic-clean-install-payment-001', 'amount_minor' => 500, 'currency' => 'USD', 'trusted_source_confirmed' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('approved', $purchase->fresh()->state);
        $this->assertDatabaseHas('payment_transactions', ['organization_id' => $org->id, 'purchase_request_id' => $purchase->id, 'amount_minor' => 500, 'currency' => 'USD']);
        $subscription = app(Subscriptions::class)->active($org, $site->id);
        $this->assertSame('paid', $subscription->access_kind);
        $this->assertSame(1000, $subscription->limits['monthly_responses']);
        $this->assertSame(50, $subscription->limits['indexed_pages']);
        $this->withSession(['auth.version' => $customer->auth_version])->actingAs($customer);
        $this->post($base.'/websites/'.$site->id.'/challenge')->assertSessionHasNoErrors()->assertRedirect();
        $site->refresh();
        $fetcher = $this->createStub(OwnershipFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(fn (string $origin, string $url) => new FetchedPage(200, $url, ['content-type' => 'text/plain'], 'itechorbit-site-verification='.$site->verification_token));
        $this->app->instance(OwnershipFetcher::class, $fetcher);
        $this->post($base.'/websites/'.$site->id.'/verify')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($site->fresh()->verified_at);
        $this->post($base.'/chatbots', ['website_id' => $site->id, 'name' => 'Fresh website AI Assistant', 'welcome_message' => 'How can I help?', 'brand_color' => '#7542cc'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, $org->chatbots()->where('website_id', $site->id)->count());
        $this->postJson($base.'/api-keys', ['name' => 'Fresh website API', 'expires_in_days' => 30, 'scopes' => ApiScopes::ALL])->assertCreated();
        $this->postJson($base.'/api-keys', ['name' => 'Invalid scope', 'expires_in_days' => 30, 'scopes' => ['admin:all']])->assertUnprocessable();
        $outsider = User::factory()->create();
        $this->withSession(['auth.version' => $outsider->auth_version])->actingAs($outsider)->get($base.'/overview')->assertNotFound();
        $this->post($base.'/billing/purchases', ['website_id' => $site->id, 'plan_id' => $plan->id, 'idempotency_key' => 'foreign-purchase-001'])->assertNotFound();
    }
}
