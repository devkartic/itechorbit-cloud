<?php

namespace Tests\Feature;

use App\Domain\Billing\Billing;
use App\Models\ApiKey;
use App\Models\AuditEvent;
use App\Models\Chatbot;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SaasFoundationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private Organization $tenant;

    private Organization $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'cloud_admin')->firstOrFail()->id])->save();
        $this->tenant = Organization::create(['name' => 'Tenant A']);
        $this->tenant->users()->attach($this->owner->id, ['role_id' => $this->tenant->roles()->where('key', 'owner')->firstOrFail()->id]);
        $this->foreign = Organization::create(['name' => 'Tenant B']);
        $this->foreign->users()->attach(User::factory()->create()->id, ['role_id' => $this->foreign->roles()->where('key', 'owner')->firstOrFail()->id]);
    }

    private function url(string $suffix = ''): string
    {
        return 'http://cloud.localhost/organizations/'.$this->tenant->id.$suffix;
    }

    private function activate(?Organization $tenant = null): Subscription
    {
        $tenant ??= $this->tenant;
        $plan = Plan::firstOrFail();
        $plan->update(['price_minor' => 1234, 'currency' => 'USD']); // synthetic test data only
        $actor = $tenant->users()->wherePivot('role_id', $tenant->roles()->where('key', 'owner')->firstOrFail()->id)->firstOrFail();
        app(Subscriptions::class)->request($tenant, $actor);

        return $this->grantComplimentaryAccess($tenant);
    }

    public function test_catalog_seeds_one_product_and_three_plans_and_preserves_configuration(): void
    {
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('plans', 3);
        $plan = Plan::firstOrFail();
        $this->assertSame(500, $plan->price_minor);
        $this->assertSame('monthly', $plan->billing_cycle);
        $this->assertSame(1000, $plan->limits['monthly_responses']);
        $plan->update(['price_minor' => 321, 'currency' => 'GBP', 'limits' => [...$plan->limits, 'indexed_pages' => 7]]);
        $this->seed(CatalogSeeder::class);
        $this->assertSame(321, $plan->fresh()->price_minor);
        $this->assertSame(7, $plan->fresh()->limits['indexed_pages']);
    }

    public function test_owner_creation_and_tenant_lists_do_not_leak_foreign_organizations(): void
    {
        $this->actingAs($this->owner)->get('http://cloud.localhost/organizations')->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('Organizations')->has('organizations', 1)->where('organizations.0.id', $this->tenant->id));
        $this->post('http://cloud.localhost/organizations', ['name' => 'New business', 'is_platform_admin' => true])->assertRedirect();
        $new = Organization::where('name', 'New business')->firstOrFail();
        $this->assertSame('owner', $new->users()->firstOrFail()->getRelation('pivot')->role->key);
        $this->assertNull($this->owner->fresh()->platform_role_id);
        $this->get('http://cloud.localhost/organizations/'.$this->foreign->id)->assertNotFound();
        $this->get($this->url())->assertOk();
    }

    public function test_foreign_tenant_mutations_return_404_and_do_not_create_data(): void
    {
        $this->actingAs($this->owner);
        foreach (['/subscription', '/websites', '/chatbots', '/api-keys'] as $suffix) {
            $this->post('http://cloud.localhost/organizations/'.$this->foreign->id.$suffix, [])->assertNotFound();
        }
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('websites', 0);
    }

    public function test_read_only_members_cannot_manage_resources_or_members(): void
    {
        $member = User::factory()->create();
        $this->tenant->users()->attach($member->id, ['role_id' => $this->tenant->roles()->where('key', 'member')->firstOrFail()->id]);
        $this->actingAs($member)->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canManage', false)->where('canManageMembers', false)->has('apiKeys', 0)->has('members', 0));
        foreach (['/subscription', '/websites', '/chatbots', '/api-keys'] as $suffix) {
            $this->post($this->url($suffix), [])->assertForbidden();
        }
    }

    public function test_owner_invites_existing_accounts_without_silently_adding_membership(): void
    {
        Bus::fake();
        $member = User::factory()->create();
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->owner)->postJson($this->url('/access/invitations'), ['email' => $member->email, 'role_id' => $this->tenant->roles()->where('key', 'member')->value('id')])->assertCreated();
        $this->assertFalse($this->tenant->users()->whereKey($member->id)->exists());
        $this->assertSame('owner', $this->tenant->users()->whereKey($this->owner->id)->firstOrFail()->getRelation('pivot')->role->key);
        $this->actingAs($member)->postJson($this->url('/access/invitations'), ['email' => 'other@example.com'])->assertNotFound();
    }

    public function test_subscription_request_is_pending_idempotent_and_has_no_price_until_admin_configures_it(): void
    {
        $this->actingAs($this->owner)->post($this->url('/subscription'))->assertSessionHasNoErrors();
        $this->post($this->url('/subscription'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertSame('pending', Subscription::firstOrFail()->status);
        $this->post($this->url('/websites'), ['name' => 'Site', 'origin' => 'https://example.com'])->assertSessionHasNoErrors();
        $this->assertSame('pending', Subscription::firstOrFail()->status);
        $this->actingAs($this->admin)->post('http://cloud.localhost/administration/organizations/'.$this->tenant->id.'/activate')->assertGone();
    }

    public function test_activation_snapshots_limits_and_billing_period_without_automatic_renewal(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 31)->startOfDay());
        $subscription = $this->activate();
        $this->assertSame('2026-02-28', $subscription->period_end->format('Y-m-d'));
        $plan = Plan::firstOrFail();
        $plan->update(['price_minor' => 9999, 'limits' => [...$plan->limits, 'monthly_responses' => 2]]);
        $this->assertSame(0, $subscription->fresh()->price_minor);
        $this->assertSame('complimentary', $subscription->fresh()->access_kind);
        $this->assertSame(1000, $subscription->fresh()->limits['monthly_responses']);
        $this->travelTo($subscription->period_end);
        $this->expectException(ValidationException::class);
        app(Subscriptions::class)->active($this->tenant);
    }

    public function test_administration_requires_explicit_privilege_and_records_plan_edits(): void
    {
        $this->actingAs($this->owner)->get('http://cloud.localhost/administration')->assertForbidden();
        $plan = Plan::firstOrFail();
        $this->patch('http://cloud.localhost/administration/plan', ['price_minor' => 100, 'currency' => 'USD', 'limits' => $plan->limits])->assertForbidden();
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])->patch('http://cloud.localhost/administration/plan', [
            'price_minor' => 2000, 'currency' => 'USD', 'limits' => [...$plan->limits, 'indexed_pages' => 42],
        ])->assertSessionHasNoErrors();
        $this->assertSame(42, $plan->fresh()->limits['indexed_pages']);
        $this->assertTrue(AuditEvent::where('action', 'plan.updated')->where('actor_id', $this->admin->id)->exists());
        $this->patch('http://cloud.localhost/administration/plan', ['price_minor' => -1, 'currency' => 'usd', 'limits' => []])->assertSessionHasErrors();
    }

    public function test_websites_are_unverified_separately_licensed_and_never_accept_ssrf_origins(): void
    {
        $this->activate();
        $this->actingAs($this->owner);
        foreach (['http://example.com', 'https://127.0.0.1', 'https://localhost', 'https://x.internal', 'https://example.com:8443', 'https://user:pass@example.com', 'https://example.com/path'] as $origin) {
            $this->post($this->url('/websites'), ['name' => 'Bad site', 'origin' => $origin])->assertSessionHasErrors('origin');
        }
        $this->post($this->url('/websites'), ['organization_id' => $this->foreign->id, 'name' => 'Valid site', 'origin' => 'https://Example.COM/', 'verified_at' => now()])->assertSessionHasNoErrors();
        $site = $this->tenant->websites()->firstOrFail();
        $this->assertSame('https://example.com', $site->origin);
        $this->assertNull($site->verified_at);
        $this->post($this->url('/websites'), ['name' => 'Extra site', 'origin' => 'https://other.com'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->foreign->websites()->count());
    }

    public function test_chatbots_reject_foreign_website_and_cannot_be_published_from_client_input(): void
    {
        $this->activate();
        $foreignWebsite = $this->foreign->websites()->create(['name' => 'Other', 'origin' => 'https://other.com']);
        $data = ['name' => 'Assistant', 'welcome_message' => 'Welcome', 'brand_color' => '#9270d3', 'website_id' => $foreignWebsite->id];
        $this->actingAs($this->owner)->post($this->url('/chatbots'), $data)->assertNotFound();
        $website = $this->tenant->websites()->create(['name' => 'Own', 'origin' => 'https://example.com']);
        $this->post($this->url('/chatbots'), [...$data, 'website_id' => $website->id, 'status' => 'published'])->assertSessionHasNoErrors();
        $this->assertSame('draft', $this->tenant->chatbots()->firstOrFail()->status);
        $this->post($this->url('/chatbots'), [...$data, 'website_id' => $website->id])->assertSessionHasErrors('chatbot');
    }

    public function test_database_rejects_cross_tenant_chatbot_parent_even_outside_controller(): void
    {
        $website = $this->foreign->websites()->create(['name' => 'Other', 'origin' => 'https://other.com']);
        $this->expectException(QueryException::class);
        Chatbot::create(['organization_id' => $this->tenant->id, 'website_id' => $website->id, 'public_id' => (string) Str::ulid(),
            'name' => 'Bad', 'welcome_message' => 'Welcome', 'brand_color' => '#9270d3']);
    }

    private function verifiedApiSite(): void
    {
        $site = $this->tenant->websites()->create(['name' => 'API fixture website', 'origin' => 'https://api-fixture.example.com']);
        $this->establishWebsiteClaim($site);
    }

    public function test_keys_are_hashed_shown_only_on_creation_and_revocable(): void
    {
        $this->activate();
        $this->verifiedApiSite();
        $response = $this->actingAs($this->owner)->postJson($this->url('/api-keys'), ['name' => 'Server', 'expires_in_days' => 30])->assertCreated();
        $token = $response->json('token');
        $key = ApiKey::firstOrFail();
        $this->assertSame(hash('sha256', $token), $key->getRawOriginal('token_hash'));
        $this->assertStringNotContainsString($token, json_encode($key->getAttributes()));
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->has('apiKeys', 1)->missing('apiKeys.0.token_hash')->missing('token'));
        $this->getJson('http://api.localhost/v1/usage')->assertUnauthorized(); // session alone is insufficient
        $this->withToken($token)->getJson('http://api.localhost/v1/usage?organization_id='.$this->foreign->id)
            ->assertOk()->assertJsonPath('organization_id', $this->tenant->id)->assertJsonPath('responses.limit', 1000);
        $this->assertNotNull($key->fresh()->last_used_at);
        $this->post($this->url('/api-keys/'.$key->id.'/revoke'))->assertSessionHasNoErrors();
        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertUnauthorized();
    }

    public function test_key_expiry_scope_and_subscription_entitlement_are_enforced(): void
    {
        $subscription = $this->activate();
        $this->verifiedApiSite();
        $token = 'itoc_'.str_repeat('a', 64);
        $key = $this->tenant->apiKeys()->create(['name' => 'Key', 'token_hash' => hash('sha256', $token), 'scopes' => [], 'expires_at' => now()->addDay()]);
        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertForbidden()->assertJsonPath('error.code', 'insufficient_scope');
        $key->update(['scopes' => ['usage:read'], 'expires_at' => now()->subSecond()]);
        $this->getJson('http://api.localhost/v1/usage')->assertUnauthorized();
        $key->update(['expires_at' => now()->addDay()]);
        $subscription->update(['limits' => [...$subscription->limits, 'api_access' => false]]);
        $this->getJson('http://api.localhost/v1/usage')->assertForbidden()->assertJsonPath('error.code', 'api_access_disabled');
        $subscription->update(['status' => 'cancelled']);
        $this->getJson('http://api.localhost/v1/usage')->assertForbidden()->assertJsonPath('error.code', 'subscription_required');
    }

    public function test_foreign_api_key_cannot_be_revoked(): void
    {
        $this->activate();
        $key = $this->foreign->apiKeys()->create(['name' => 'Other', 'token_hash' => hash('sha256', 'foreign-key'), 'scopes' => ['usage:read'], 'expires_at' => now()->addDay()]);
        $this->actingAs($this->owner)->post($this->url('/api-keys/'.$key->id.'/revoke'))->assertNotFound();
        $this->assertNull($key->fresh()->revoked_at);
    }

    public function test_quota_reservation_is_idempotent_and_cannot_exceed_last_allowance(): void
    {
        $subscription = $this->activate();
        $period = $this->tenant->usagePeriods()->firstOrFail();
        $subscription->update(['limits' => [...$subscription->limits, 'monthly_responses' => 1]]);
        $ledger = app(UsageLedger::class);
        $reservation = $ledger->reserve($this->tenant, 'request-one', 'payload-one');
        $this->assertSame($reservation->id, $ledger->reserve($this->tenant, 'request-one', 'payload-one')->id);
        try {
            $ledger->reserve($this->tenant, 'request-two', 'payload-two');
            $this->fail('Quota should be exhausted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quota', $exception->errors());
        }
        $this->assertSame(1, $period->fresh()->reserved);
        $ledger->settle($this->tenant, $reservation->id, true);
        $ledger->settle($this->tenant, $reservation->id, true);
        $this->assertSame(1, $period->fresh()->used);
        $this->assertSame(0, $period->fresh()->reserved);
        $this->assertSame($reservation->id, $ledger->reserve($this->tenant, 'request-one', 'payload-one')->id);
    }

    public function test_reservations_reject_changed_payload_foreign_settlement_and_release_failures(): void
    {
        $this->activate();
        $ledger = app(UsageLedger::class);
        $reservation = $ledger->reserve($this->tenant, 'same-key', 'first-payload');
        try {
            $ledger->reserve($this->tenant, 'same-key', 'changed-payload');
            $this->fail('Fingerprint mismatch accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('request', $exception->errors());
        }
        try {
            $ledger->settle($this->foreign, $reservation->id, true);
            $this->fail('Foreign settlement accepted');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        $ledger->settle($this->tenant, $reservation->id, false);
        $this->assertSame(0, $this->tenant->usagePeriods()->firstOrFail()->used);
        $this->assertSame('released', $reservation->fresh()->status);
    }

    public function test_expired_reservations_are_reconciled_without_deleting_usage_history(): void
    {
        $this->activate();
        $ledger = app(UsageLedger::class);
        $reservation = $ledger->reserve($this->tenant, 'expired-key', 'payload');
        $this->travel(6)->minutes();
        $this->assertSame(1, $ledger->releaseExpired($this->tenant));
        $this->assertSame(0, $ledger->releaseExpired($this->tenant));
        $this->assertSame('released', $ledger->settle($this->tenant, $reservation->id, true)->status);
        $this->assertDatabaseCount('usage_reservations', 1);
        $this->assertSame(0, $this->tenant->usagePeriods()->firstOrFail()->reserved);
    }

    public function test_suspension_denies_new_usage_but_preserves_prior_settlement(): void
    {
        $this->activate();
        $ledger = app(UsageLedger::class);
        $reservation = $ledger->reserve($this->tenant, 'in-flight', 'payload');
        $this->tenant->subscriptions()->update(['status' => 'suspended']);
        $ledger->settle($this->tenant, $reservation->id, true);
        $this->assertSame(1, $this->tenant->usagePeriods()->firstOrFail()->used);
        $this->expectException(ValidationException::class);
        $ledger->reserve($this->tenant, 'new-request', 'payload');
    }

    public function test_renewal_creates_new_period_and_cancel_reinstatement_does_not_reset_quota(): void
    {
        $subscription = $this->activate();
        $ledger = app(UsageLedger::class);
        $reservation = $ledger->reserve($this->tenant, 'same-key', 'payload');
        $ledger->settle($this->tenant, $reservation->id, true);
        app(Subscriptions::class)->cancel($this->tenant, $this->owner);
        app(Billing::class)->settings($this->tenant, $this->owner, $subscription->id, 'resume');
        $this->assertSame(1, $this->tenant->usagePeriods()->count());
        $this->assertSame(1, $this->tenant->usagePeriods()->firstOrFail()->used);
        $this->travelTo($subscription->period_end->addSecond());
        $plan = Plan::firstOrFail();
        $plan->update(['limits' => [...$plan->limits, 'monthly_responses' => 2]]);
        $this->grantComplimentaryAccess($this->tenant);
        $this->assertSame(2, $this->tenant->usagePeriods()->count());
        $next = $ledger->reserve($this->tenant, 'same-key', 'payload');
        $this->assertNotSame($reservation->id, $next->id);
        $period = $this->tenant->usagePeriods()->whereKey($next->usage_period_id)->firstOrFail();
        $this->assertSame(2, $period->response_limit);
        $this->assertSame(0, $period->used);
    }

    public function test_dashboard_aggregates_only_memberships(): void
    {
        $this->foreign->websites()->create(['name' => 'Private foreign site', 'origin' => 'https://foreign.com']);
        $this->actingAs($this->owner)->get('http://cloud.localhost/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('summary.organizations', 1)->where('summary.websites', 0)->where('summary.chatbots', 0));
    }

    public function test_bearer_rate_limit_is_scoped_and_returns_retry_after(): void
    {
        $this->activate();
        $this->verifiedApiSite();
        $token = 'itoc_'.str_repeat('b', 64);
        $key = $this->tenant->apiKeys()->create(['name' => 'Rate test', 'token_hash' => hash('sha256', $token),
            'scopes' => ['usage:read'], 'expires_at' => now()->addDay()]);
        for ($index = 0; $index < 59; $index++) {
            RateLimiter::hit('api-key:'.$key->id, 60);
        }
        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertOk();
        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limit_exceeded')->assertHeader('Retry-After');
    }

    public function test_api_activity_timestamp_is_coalesced_and_eventually_refreshed(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->activate();
        $this->verifiedApiSite();
        $token = 'itoc_'.str_repeat('e', 64);
        $previous = now()->subSeconds(30);
        $key = $this->tenant->apiKeys()->create(['name' => 'Activity test', 'token_hash' => hash('sha256', $token),
            'scopes' => ['usage:read'], 'expires_at' => now()->addDay(), 'last_used_at' => $previous]);

        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertOk();
        $this->assertTrue($key->fresh()->last_used_at->equalTo($previous));
        $this->travel(31)->seconds();
        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertOk();
        $this->assertTrue($key->fresh()->last_used_at->equalTo(now()));
    }

    public function test_login_has_report_only_content_security_policy(): void
    {
        $response = $this->get('http://cloud.localhost/login');
        $response->assertOk()->assertHeader('Content-Security-Policy-Report-Only');
        $this->assertStringContainsString("object-src 'none'", $response->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function test_owner_offboarding_revokes_tenant_access_and_integration_keys(): void
    {
        $member = User::factory()->create();
        $this->tenant->users()->attach($member->id, ['role_id' => $this->tenant->roles()->where('key', 'admin')->firstOrFail()->id]);
        $key = $this->tenant->apiKeys()->create(['name' => 'Shared', 'token_hash' => hash('sha256', 'shared'),
            'scopes' => ['usage:read'], 'expires_at' => now()->addDay()]);
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->owner)->patch($this->url('/access/accounts/'.$this->owner->id.'/status'), ['active' => false])->assertForbidden();
        $this->patch($this->url('/access/accounts/'.$member->id.'/status'), ['active' => false])->assertSessionHasNoErrors();
        $this->assertNotNull($key->fresh()->revoked_at);
        $this->actingAs($member)->get($this->url())->assertForbidden();
        $this->assertTrue($this->tenant->users()->whereKey($this->owner->id)->exists());
    }
}
