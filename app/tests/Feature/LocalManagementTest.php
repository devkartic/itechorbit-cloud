<?php

namespace Tests\Feature;

use App\Domain\Entitlements\Entitlements;
use App\Domain\Notifications\Events;
use App\Domain\Notifications\Lifecycle;
use App\Domain\Organizations\Ownership;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Jobs\DeliverBusinessNotification;
use App\Models\EntitlementEvent;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\OrganizationBranding;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\TrialCampaign;
use App\Models\User;
use App\Services\Access;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LocalManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /** @return array{User,Organization,User} */
    private function team(): array
    {
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Local acceptance']);
        $member = User::factory()->create();
        foreach ([$owner->id => 'owner', $member->id => 'member'] as $id => $key) {
            $org->users()->attach($id, ['role_id' => $org->roles()->where('key', $key)->value('id')]);
        }

        return [$owner, $org, $member];
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();

        return $u;
    }

    public function test_real_service_acceptance_command_refuses_an_ordinary_schema(): void
    {
        $this->artisan('cloud:local-acceptance')->assertExitCode(1);
    }

    public function test_first_branding_visit_returns_database_defaults_and_can_save(): void
    {
        [$owner,$org] = $this->team();
        $url = 'http://cloud.localhost/organizations/'.$org->id.'/branding';
        $this->actingAs($owner)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('branding.theme', 'dark')->where('branding.background_color', '#0f1726')->where('branding.text_color', '#e9eaf5'));
        $this->post($url, ['theme' => 'dark', 'primary_color' => '#9270d3', 'secondary_color' => '#aee8d2', 'background_color' => '#0f1726', 'text_color' => '#e9eaf5'])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_ownership_transfer_requires_recipient_consent_and_preserves_one_owner(): void
    {
        [$owner,$org,$member] = $this->team();
        $service = app(Ownership::class);
        $transfer = $service->initiate($org, $owner, $member);
        $this->assertTrue($service->owner($org, $owner));
        $this->assertFalse($service->owner($org, $member));
        $service->decide($org, $member, $transfer->id, true);
        $service->decide($org, $member, $transfer->id, true);
        $this->assertTrue($service->owner($org, $member));
        $this->assertFalse($service->owner($org, $owner));
        $this->assertSame(1, $org->memberships()->whereHas('role', fn ($q) => $q->where('key', 'owner'))->count());
        $this->assertSame('admin', $org->memberships()->where('user_id', $owner->id)->firstOrFail()->role->key);
    }

    public function test_foreign_owner_and_cloud_governance_cannot_accept_transfer(): void
    {
        [$owner,$org,$member] = $this->team();
        $transfer = app(Ownership::class)->initiate($org, $owner, $member);
        $url = 'http://cloud.localhost/organizations/'.$org->id.'/ownership/'.$transfer->id;
        $this->actingAs($this->admin())->post($url, ['accept' => true])->assertForbidden();
        $other = User::factory()->create();
        $this->actingAs($other)->post($url, ['accept' => true])->assertNotFound();
        $this->assertTrue(app(Ownership::class)->owner($org, $owner));
    }

    public function test_transfer_expires_at_exact_timestamp(): void
    {
        [$owner,$org,$member] = $this->team();
        $transfer = app(Ownership::class)->initiate($org, $owner, $member);
        $this->travelTo($transfer->expires_at);
        $this->expectException(ValidationException::class);
        app(Ownership::class)->decide($org, $member, $transfer->id, true);
    }

    public function test_new_organization_admin_can_manage_lower_staff_roles_without_owner_authority(): void
    {
        [$owner,$org,$member] = $this->team();
        $org->users()->updateExistingPivot($member->id, ['role_id' => $org->roles()->where('key', 'admin')->value('id')]);
        $this->assertTrue(app(Access::class)->organization($member, $org, 'roles.create'));
        $this->assertTrue(app(Access::class)->organization($member, $org, 'members.invite'));
        $this->assertFalse(app(Ownership::class)->owner($org, $member));
    }

    public function test_override_changes_effective_allowance_without_mutating_contract_and_expires(): void
    {
        [$owner,$org] = $this->team();
        $admin = $this->admin();
        app(Purchases::class)->complimentary($admin, $org, Plan::where('code', 'standard')->firstOrFail(), 'Authorized local acceptance grant');
        $subscription = app(Subscriptions::class)->active($org);
        $periodId = $subscription->current_period_id;
        $override = app(Entitlements::class)->grant($org, $admin, 'chatbot.monthly_responses', 1200, 'Temporary allowance for acceptance', now()->addDay());
        $this->assertSame(1200, $subscription->fresh()->limits['monthly_responses']);
        $this->assertSame(1000, (int) $subscription->currentPeriod->features()->where('code', 'chatbot.monthly_responses')->firstOrFail()->pivot->value);
        $reservation = app(UsageLedger::class)->reserve($org, 'override-request', 'payload');
        $this->assertSame(1200, $org->usagePeriods()->firstOrFail()->response_limit);
        $this->travelTo($override->ends_at);
        $this->assertSame(1000, $subscription->fresh()->limits['monthly_responses']);
        $this->assertSame($periodId, $subscription->fresh()->current_period_id);
        $this->assertSame(1, EntitlementEvent::count());
    }

    public function test_trial_caps_cannot_be_overridden(): void
    {
        [$owner,$org] = $this->team();
        app(ProductAccess::class)->trial($org, $owner);
        $this->expectException(ValidationException::class);
        app(Entitlements::class)->grant($org, $this->admin(), 'chatbot.monthly_responses', 200, 'Do not bypass trial limits', now()->addDay());
    }

    public function test_override_rejects_reduction_below_committed_reservations(): void
    {
        [$owner,$org] = $this->team();
        $admin = $this->admin();
        app(Purchases::class)->complimentary($admin, $org, Plan::where('code', 'standard')->firstOrFail(), 'Authorized local acceptance grant');
        app(UsageLedger::class)->reserve($org, 'pending-override', 'payload');
        $this->expectException(ValidationException::class);
        app(Entitlements::class)->grant($org, $admin, 'chatbot.monthly_responses', 0, 'Cannot erase committed allowance', now()->addDay());
    }

    public function test_notifications_are_retry_safe_and_recipient_isolated(): void
    {
        config(['mail.default' => 'array']);
        [$owner,$org,$member] = $this->team();
        Events::record('security.test', 'local-dedup', $org->id, $org->id, [$member->id]);
        app(Lifecycle::class)->tick();
        app(Lifecycle::class)->tick();
        $this->assertSame(2, NotificationDelivery::count());
        $this->assertSame(2, NotificationDelivery::whereNotNull('sent_at')->count());
        $this->assertCount(2, Mail::getSymfonyTransport()->messages());
        $delivery = NotificationDelivery::where('user_id', $owner->id)->firstOrFail();
        $this->actingAs($member)->post('http://cloud.localhost/notifications/'.$delivery->id.'/read')->assertNotFound();
        $this->actingAs($owner)->post('http://cloud.localhost/notifications/'.$delivery->id.'/read')->assertRedirect();
        $this->assertNotNull($delivery->fresh()->read_at);
    }

    public function test_notification_failure_records_safe_code_and_can_be_retried(): void
    {
        config(['mail.default' => 'array']);
        [$owner,$org] = $this->team();
        Events::record('subscription.activated', 'local-failure', $org->id);
        app(Lifecycle::class)->tick();
        $delivery = NotificationDelivery::firstOrFail();
        $delivery->update(['sent_at' => null]);
        (new DeliverBusinessNotification($delivery->id))->failed(new \RuntimeException('Never reveal provider body'));
        $this->assertSame('transport_failed', $delivery->fresh()->failure_code);
        $this->actingAs($this->admin())->post('http://cloud.localhost/administration/notifications/'.$delivery->id.'/retry')->assertRedirect();
        $this->assertNotNull($delivery->fresh()->sent_at);
    }

    public function test_trial_campaign_changes_preserve_existing_terms_and_apply_to_future_trials(): void
    {
        [$owner, $org] = $this->team();
        $trial = app(ProductAccess::class)->trial($org, $owner);
        $originalExpiry = $trial->expires_at;
        $campaign = TrialCampaign::findOrFail($trial->trial_campaign_id);
        $url = 'http://cloud.localhost/administration/product-access/campaigns/'.$campaign->id;
        $terms = ['is_active' => true, 'duration_days' => 3, 'responses_total' => 75, 'indexed_pages' => 5];
        $this->actingAs($owner)->patch($url, $terms)->assertForbidden();
        $this->actingAs($this->admin())->patch($url, $terms)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($trial->fresh()->expires_at->equalTo($originalExpiry));
        $this->assertSame(100, app(Subscriptions::class)->active($org)->limits['monthly_responses']);
        [$nextOwner, $nextOrg] = $this->team();
        $next = app(ProductAccess::class)->trial($nextOrg, $nextOwner);
        $this->assertTrue($next->expires_at->equalTo($next->starts_at->addDays(3)));
        $this->assertSame(75, app(Subscriptions::class)->active($nextOrg)->limits['monthly_responses']);
        $this->assertSame(5, app(Subscriptions::class)->active($nextOrg)->limits['indexed_pages']);
        $this->assertFalse(app(Subscriptions::class)->active($nextOrg)->limits['api_access']);
    }

    public function test_override_history_retains_grant_and_revocation_reasons_with_restricted_access(): void
    {
        [$owner, $org] = $this->team();
        $admin = $this->admin();
        app(Purchases::class)->complimentary($admin, $org, Plan::where('code', 'standard')->firstOrFail(), 'Authorized acceptance grant');
        $override = app(Entitlements::class)->grant($org, $admin, 'chatbot.monthly_responses', 1200, 'Temporary acceptance allowance', now()->addDay());
        app(Entitlements::class)->revoke($org, $admin, $override->id, 'Acceptance allowance no longer needed');
        $this->assertSame(1000, app(Subscriptions::class)->active($org)->limits['monthly_responses']);
        $url = 'http://cloud.localhost/administration/product-access';
        $this->actingAs($owner)->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('overrides.data', 1)
            ->where('overrides.data.0.events.0.action', 'granted')
            ->where('overrides.data.0.events.0.reason', 'Temporary acceptance allowance')
            ->where('overrides.data.0.events.1.action', 'revoked')
            ->where('overrides.data.0.events.1.reason', 'Acceptance allowance no longer needed'));
    }

    public function test_branding_rejects_low_contrast_and_keeps_assets_private(): void
    {
        Storage::fake('local');
        [$owner, $org] = $this->team();
        $url = 'http://cloud.localhost/organizations/'.$org->id.'/branding';
        $this->actingAs($owner)->post($url, ['theme' => 'dark', 'primary_color' => '#9270d3', 'secondary_color' => '#aee8d2', 'background_color' => '#ffffff', 'text_color' => '#ffffff'])->assertSessionHasErrors('text_color');
        $path = 'organizations/'.$org->id.'/branding/logo.png';
        Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII='));
        OrganizationBranding::create(['organization_id' => $org->id, 'logo_path' => $path]);
        $this->get($url.'/assets/logo')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs(User::factory()->create())->get($url.'/assets/logo')->assertNotFound();
        // Branding is governed organization metadata; private knowledge remains separately scoped.
        $this->actingAs($this->admin())->get($url.'/assets/logo')->assertOk();
    }

    public function test_transport_failure_leaves_delivery_retryable_without_marking_it_sent(): void
    {
        [$owner, $org] = $this->team();
        $event = Events::record('subscription.activated', 'transport-fault', $org->id);
        $delivery = NotificationDelivery::create(['outbox_event_id' => $event->id, 'user_id' => $owner->id, 'state' => 'pending']);
        $mailer = app('mail.manager');
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('Synthetic provider failure'));
        $job = new DeliverBusinessNotification($delivery->id);
        try {
            $job->handle();
            $this->fail('Transport failure must reach the queue retry handler.');
        } catch (\RuntimeException $error) {
            $job->failed($error);
        }
        $this->assertNull($delivery->fresh()->sent_at);
        $this->assertSame('failed', $delivery->fresh()->state);
        $this->assertSame('transport_failed', $delivery->fresh()->failure_code);
        $this->assertSame(1, $delivery->fresh()->attempts);
        Mail::swap($mailer);
        config(['mail.default' => 'array']);
        $job->handle();
        $job->handle();
        $this->assertSame('sent', $delivery->fresh()->state);
        $this->assertSame(2, $delivery->fresh()->attempts);
        $this->assertNull($delivery->fresh()->failure_code);
        $this->assertCount(1, Mail::getSymfonyTransport()->messages());
    }
}
