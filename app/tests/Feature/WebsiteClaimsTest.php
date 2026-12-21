<?php

namespace Tests\Feature;

use App\AI\Crawling\FetchedPage;
use App\AI\Crawling\OwnershipFetcher;
use App\AI\Crawling\WebsiteOwnership;
use App\Domain\Subscriptions\ProductAccess;
use App\Domain\Websites\WebsiteClaims;
use App\Domain\Websites\WebsiteClaimTransfers;
use App\Domain\Websites\WebsiteDeletion;
use App\Domain\Websites\WebsiteHost;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\PlatformRole;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteClaim;
use App\Services\Access;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WebsiteClaimsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
    }

    /** @return array{Organization,User,Website} */
    private function team(string $host = 'example.com'): array
    {
        $org = Organization::create(['name' => 'Claim customer']);
        $owner = User::factory()->create();
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $site = $org->websites()->create(['name' => 'Website', 'origin' => 'https://'.$host]);
        app(WebsiteClaims::class)->issue($site, $owner);

        return [$org, $owner, $site->fresh()];
    }

    private function proof(Website $site, bool $matches = true, ?callable $duringFetch = null): bool
    {
        $fetcher = $this->createStub(OwnershipFetcher::class);
        $token = $site->verification_token;
        $fetcher->method('fetch')->willReturnCallback(function (string $origin, string $url) use ($token, $matches, $duringFetch): FetchedPage {
            if ($duringFetch) {
                $duringFetch();
            }

            return new FetchedPage(200, $url, ['content-type' => 'text/plain'], $matches ? 'itechorbit-site-verification='.$token : 'Proof missing');
        });
        $this->app->instance(OwnershipFetcher::class, $fetcher);

        return app(WebsiteOwnership::class)->verify($site->fresh());
    }

    private function admin(): User
    {
        return User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
    }

    public function test_only_one_organization_can_acquire_a_hostname_despite_both_proving_control(): void
    {
        [$a, $ownerA, $siteA] = $this->team();
        [$b, $ownerB, $siteB] = $this->team();
        $this->assertTrue($this->proof($siteA));
        $this->assertFalse($this->proof($siteB));
        $this->assertTrue(app(WebsiteClaims::class)->current($siteA));
        $this->assertFalse(app(WebsiteClaims::class)->current($siteB));
        $this->assertSame($a->id, WebsiteClaim::firstOrFail()->organization_id);
        $this->assertNotNull($siteB->fresh()->claim_proven_at);
        $this->assertDatabaseCount('website_claims', 1);
    }

    public function test_drafts_and_failed_checks_do_not_reserve_a_hostname(): void
    {
        [, , $site] = $this->team();
        $this->assertFalse($this->proof($site, false));
        $this->assertDatabaseCount('website_claims', 0);
        [, , $other] = $this->team();
        $this->assertTrue($this->proof($other));
    }

    public function test_expired_and_replaced_challenges_cannot_acquire_claims(): void
    {
        [, , $site] = $this->team();
        $site->forceFill(['verification_challenge_expires_at' => now()->subSecond()])->save();
        $this->assertFalse($this->proof($site));
        $this->assertDatabaseCount('website_claims', 0);
        $site->forceFill(['verification_challenge_expires_at' => now()->addHour()])->save();
        $this->assertFalse($this->proof($site, duringFetch: function () use ($site): void {
            $site->forceFill(['verification_token' => str_repeat('f', 64)])->save();
        }));
        $this->assertDatabaseCount('website_claims', 0);
    }

    public function test_transient_failures_keep_the_lease_but_repeated_failures_suspend_without_releasing(): void
    {
        [$org, , $site] = $this->team();
        $this->assertTrue($this->proof($site));
        $expiry = WebsiteClaim::firstOrFail()->expires_at;
        $this->assertFalse($this->proof($site, false));
        $this->assertTrue(app(WebsiteClaims::class)->current($site));
        $this->assertFalse($this->proof($site, false));
        $this->assertSame(1, WebsiteClaim::firstOrFail()->failures);
        $this->travel(1)->hours();
        $this->proof($site, false);
        $this->travel(1)->hours();
        $this->proof($site, false);
        $this->assertFalse(app(WebsiteClaims::class)->current($site));
        $this->assertSame($org->id, WebsiteClaim::firstOrFail()->organization_id);
        $this->assertSame($expiry->timestamp, WebsiteClaim::firstOrFail()->expires_at->timestamp);
        [, , $competitor] = $this->team();
        $this->assertFalse($this->proof($competitor));
        $this->assertTrue($this->proof($site));
        $this->assertTrue(app(WebsiteClaims::class)->current($site));
        $this->assertTrue(AuditEvent::where('action', 'website.claim.restored')->exists());
    }

    public function test_owner_approved_transfer_requires_fresh_proof_and_does_not_move_billing_or_content(): void
    {
        [$a, $ownerA, $siteA] = $this->team();
        [$b, $ownerB, $siteB] = $this->team();
        $this->grantComplimentaryAccess($a);
        $this->grantComplimentaryAccess($b);
        $this->proof($siteA);
        $this->proof($siteB);
        $transfer = app(WebsiteClaimTransfers::class)->request($b, $ownerB, $siteB);
        $subscriptions = Subscription::get()->toArray();
        app(WebsiteClaimTransfers::class)->decide($ownerA, $transfer->id, 'approve', 'Current verified owner approves this transfer');
        $this->assertFalse(app(WebsiteClaims::class)->current($siteA));
        $this->assertTrue(app(WebsiteClaims::class)->current($siteB));
        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame($subscriptions, Subscription::get()->toArray());
        $this->assertNull($siteA->fresh()->verification_token);
        $this->assertSame(2, Website::count());
        app(WebsiteClaimTransfers::class)->decide($ownerA, $transfer->id, 'approve', 'Duplicate approval has no additional effect');
        $this->assertSame(2, WebsiteClaim::firstOrFail()->revision);
    }

    public function test_admin_recovery_respects_the_dispute_window_and_explicit_resolution(): void
    {
        [, $ownerA, $siteA] = $this->team();
        [$b, $ownerB, $siteB] = $this->team();
        $this->proof($siteA);
        $this->proof($siteB);
        $transfer = app(WebsiteClaimTransfers::class)->request($b, $ownerB, $siteB);
        $admin = $this->admin();
        try {
            app(WebsiteClaimTransfers::class)->decide($admin, $transfer->id, 'approve', 'Independent domain control recovery review');
            $this->fail('Administrative recovery bypassed the waiting period');
        } catch (ValidationException) {
            $this->assertSame('pending', $transfer->fresh()->status);
        }
        app(WebsiteClaimTransfers::class)->decide($ownerA, $transfer->id, 'dispute', 'Current owner disputes the website transfer');
        $this->travel(7)->days();
        $this->assertFalse($this->proof($siteB)); // Fresh proof is retained without granting the competing claim.
        try {
            app(WebsiteClaimTransfers::class)->decide($admin, $transfer->id, 'approve', 'Independent domain control recovery review');
            $this->fail('Dispute was not explicitly resolved');
        } catch (ValidationException) {
            $this->assertSame('disputed', $transfer->fresh()->status);
        }
        app(WebsiteClaimTransfers::class)->decide($admin, $transfer->id, 'resolve', 'Dispute resolved using independently reviewed control evidence');
        $this->assertTrue(app(WebsiteClaims::class)->current($siteB));
    }

    public function test_stale_transfer_proof_cannot_activate_a_new_owner(): void
    {
        [, $ownerA, $siteA] = $this->team();
        [$b, $ownerB, $siteB] = $this->team();
        $this->proof($siteA);
        $this->proof($siteB);
        $transfer = app(WebsiteClaimTransfers::class)->request($b, $ownerB, $siteB);
        $this->travel(25)->hours();
        $this->expectException(ValidationException::class);
        app(WebsiteClaimTransfers::class)->decide($ownerA, $transfer->id, 'approve', 'Owner approval without fresh proof must be rejected');
    }

    public function test_claim_conflicts_cannot_be_resolved_by_verification_order(): void
    {
        [$a, $ownerA, $siteA] = $this->team();
        [$b, , $siteB] = $this->team();
        $siteA->forceFill(['verified_at' => now(), 'verification_expires_at' => now()->addDay()])->save();
        $siteB->forceFill(['verified_at' => now(), 'verification_expires_at' => now()->addDay()])->save();
        WebsiteClaim::create(['hostname' => 'example.com', 'status' => 'conflict', 'revision' => 1,
            'legacy_websites' => [['website_id' => $siteA->id, 'organization_id' => $a->id], ['website_id' => $siteB->id, 'organization_id' => $b->id]]]);
        $this->assertFalse($this->proof($siteA));
        $this->assertFalse($this->proof($siteB));
        $this->assertSame('conflict', WebsiteClaim::firstOrFail()->status);
        $this->actingAs($ownerA)->get('http://cloud.localhost/organizations/'.$a->id.'/manage/websites?state=verified')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('rows.total', 0));
        $this->get('http://cloud.localhost/organizations/'.$a->id.'/manage/websites?state=expired')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('rows.total', 1));
        $this->artisan('cloud:audit-website-claims')->assertFailed();
    }

    public function test_normalization_covers_idn_case_default_ports_and_trailing_dot_without_merging_subdomains(): void
    {
        $this->assertSame('xn--bcher-kva.de', WebsiteHost::hostname('https://BÜCHER.de:443/'));
        $this->assertSame('example.com', WebsiteHost::hostname('HTTPS://EXAMPLE.COM./'));
        $this->assertNotSame(WebsiteHost::hostname('https://www.example.com'), WebsiteHost::hostname('https://example.com'));
    }

    public function test_paid_entitlements_do_not_override_a_missing_or_competing_claim(): void
    {
        [$org, , $site] = $this->team();
        $this->grantComplimentaryAccess($org);
        $this->assertFalse(app(Access::class)->runtime($org, 'chatbots.use', $site->id));
        $this->proof($site);
        $this->assertTrue(app(Access::class)->runtime($org, 'chatbots.use', $site->id));
        $this->travel(25)->hours();
        app(WebsiteClaims::class)->tick();
        $this->assertFalse(app(Access::class)->runtime($org, 'chatbots.use', $site->id));
        $this->assertSame('suspended', WebsiteClaim::firstOrFail()->status);
    }

    public function test_deleting_a_website_retains_claim_history_and_allows_proven_reattachment_by_the_incumbent(): void
    {
        [$org, $owner, $site] = $this->team();
        $this->proof($site);
        app(WebsiteDeletion::class)->delete($org, $site, $owner, $site->origin);
        $this->assertSame($org->id, WebsiteClaim::firstOrFail()->organization_id);
        $this->assertNull(WebsiteClaim::firstOrFail()->website_id);
        [, , $competitor] = $this->team();
        $this->assertFalse($this->proof($competitor));
        $replacement = $org->websites()->create(['name' => 'New registration', 'origin' => $site->origin]);
        app(WebsiteClaims::class)->issue($replacement, $owner);
        $this->assertTrue($this->proof($replacement->fresh()));
        $this->assertTrue(app(WebsiteClaims::class)->current($replacement));
        $this->assertTrue(AuditEvent::where('action', 'website.claim.retired')->exists());
    }

    public function test_requester_cannot_approve_their_own_recovery_request_or_read_another_tenants_requests(): void
    {
        [, , $incumbent] = $this->team();
        [$targetOrg, $targetOwner, $target] = $this->team();
        $this->proof($incumbent);
        $this->proof($target);
        $transfer = app(WebsiteClaimTransfers::class)->request($targetOrg, $targetOwner, $target);
        try {
            app(WebsiteClaimTransfers::class)->decide($targetOwner, $transfer->id, 'approve', 'Requester cannot self-approve a domain takeover');
            $this->fail('Requester self-approved');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        [$otherOrg, $otherOwner] = $this->team('other.example.com');
        $this->actingAs($otherOwner)->withSession(['auth.password_confirmed_at' => time()])
            ->postJson('http://cloud.localhost/organizations/'.$otherOrg->id.'/website-claims/'.$transfer->id, ['decision' => 'approve', 'reason' => 'Unrelated organization cannot change this claim'])->assertNotFound();
        $this->assertSame('pending', $transfer->fresh()->status);
    }

    public function test_challenge_can_be_issued_before_payment_but_never_grants_paid_entitlements(): void
    {
        [$org, $owner, $site] = $this->team();
        $this->actingAs($owner)->post('http://cloud.localhost/organizations/'.$org->id.'/websites/'.$site->id.'/challenge')->assertRedirect();
        $this->assertTrue($this->proof($site->fresh()));
        $this->assertSame(0, $org->subscriptions()->count());
        $this->assertFalse(app(Access::class)->runtime($org, 'chatbots.use', $site->id));
    }

    public function test_expired_requests_are_audited_and_do_not_release_the_claim(): void
    {
        [$org, , $incumbent] = $this->team();
        [$targetOrg, $targetOwner, $target] = $this->team();
        $this->proof($incumbent);
        $this->proof($target);
        $transfer = app(WebsiteClaimTransfers::class)->request($targetOrg, $targetOwner, $target);
        $this->travel(31)->days();
        app(WebsiteClaims::class)->tick();
        app(WebsiteClaims::class)->tick();
        $this->assertSame('expired', $transfer->fresh()->status);
        $this->assertSame($org->id, WebsiteClaim::firstOrFail()->organization_id);
        $this->assertSame(2, AuditEvent::where('action', 'website.claim.transfer.expired')->count());
    }

    public function test_out_of_order_proof_responses_cannot_overwrite_a_newer_check(): void
    {
        [, , $site] = $this->team();
        $claims = app(WebsiteClaims::class);
        $old = $claims->begin($site);
        $new = $claims->begin($site);
        $this->assertFalse($claims->record($new, false));
        $this->assertFalse($claims->record($old, true));
        $this->assertDatabaseCount('website_claims', 0);
        $old = $claims->begin($site->fresh());
        $new = $claims->begin($site->fresh());
        $this->assertTrue($claims->record($new, true));
        $this->assertFalse($claims->record($old, false));
        $this->assertTrue($claims->current($site));
        $this->assertSame(0, WebsiteClaim::firstOrFail()->failures);
    }

    public function test_registering_again_does_not_rebind_retired_subscription_history(): void
    {
        [$org, $owner, $site] = $this->team();
        $this->grantComplimentaryAccess($org);
        $ownership = $org->productsOwned()->firstOrFail();
        $this->proof($site);
        app(WebsiteDeletion::class)->delete($org, $site, $owner, $site->origin);
        $replacement = $org->websites()->create(['name' => 'Replacement', 'origin' => $site->origin]);
        $this->assertNull($ownership->fresh()->website_id);
        $this->assertSame('retired', $ownership->fresh()->state);
        app(WebsiteClaims::class)->issue($replacement, $owner);
        $this->assertTrue($this->proof($replacement->fresh()));
        $newOwnership = app(ProductAccess::class)->ownership($org, $ownership->product_id, $replacement->id);
        $this->assertNotSame($ownership->id, $newOwnership->id);
        $this->assertSame(1, $org->subscriptions()->count());
        $this->assertSame('canceled', $org->subscriptions()->firstOrFail()->status);
    }

    public function test_administrative_recovery_requires_an_independent_reviewer(): void
    {
        [, , $incumbent] = $this->team();
        [$org, $requester, $target] = $this->team();
        $requester->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $this->proof($incumbent);
        $this->proof($target);
        $transfer = app(WebsiteClaimTransfers::class)->request($org, $requester, $target);
        $this->travel(7)->days();
        $this->proof($target);
        try {
            app(WebsiteClaimTransfers::class)->decide($requester, $transfer->id, 'approve', 'Administrative requesters cannot approve their own recovery');
            $this->fail('Administrative requester self-approved');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        app(WebsiteClaimTransfers::class)->decide($this->admin(), $transfer->id, 'approve', 'Independent reviewer confirms fresh control and recovery evidence');
        $this->assertSame('completed', $transfer->fresh()->status);
    }

    public function test_competing_website_verification_explains_the_transfer_path_without_granting_ownership(): void
    {
        [, , $incumbent] = $this->team();
        [$org, $owner, $target] = $this->team();
        $this->proof($incumbent);
        $this->assertFalse($this->proof($target));
        $base = 'http://cloud.localhost/organizations/'.$org->id.'/websites/'.$target->id;
        $this->actingAs($owner)->post($base.'/verify')->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->get($base.'/verification')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('claimStatus', 'claimed_elsewhere')->where('verified', false)->where('canRequestTransfer', true));
        $this->assertTrue(app(WebsiteClaims::class)->current($incumbent));
        $this->assertFalse(app(WebsiteClaims::class)->current($target));
    }
}
