<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Notifications\VerifyAccount;
use App\Services\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Page;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class OnboardingWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function organization(User $user, string $name = 'My business'): Organization
    {
        $org = Organization::create(['name' => $name]);
        $org->users()->attach($user->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);

        return $org;
    }

    private function legacyDraft(User $user): Organization
    {
        $org = $this->organization($user, 'Existing draft');
        $org->forceFill(['onboarding_status' => 'draft', 'onboarding_user_id' => $user->id])->save();

        return $org;
    }

    public function test_sidebar_uses_one_feature_named_destination_for_each_workspace(): void
    {
        $owner = User::factory()->create();
        $org = $this->organization($owner);
        $check = function ($items, string $label, string $href, bool $platform = false): bool {
            $items = collect($items);
            $workspace = $items->where('section', 'Workspace')->values();

            return $workspace->pluck('label')->all() === [$label, 'Security']
                && $workspace[0]['href'] === $href
                && $items->where('label', 'Platform summary')->count() === ($platform ? 1 : 0)
                && $items->every(fn ($item) => ($item['section'] === 'AI Assistant' || ! str_contains(strtolower($item['label']), 'overview')) && $item['section'] !== 'Overview');
        };
        $this->actingAs($owner)->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => $check($items, 'Dashboard', '/dashboard')));
        $this->get('http://cloud.localhost/organizations/'.$org->id.'/overview')->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => $check($items, 'Dashboard', '/organizations/'.$org->id.'/overview')));
        $admin = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($admin)->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => $check($items, 'Dashboard', '/dashboard', true)));
        $draftOwner = User::factory()->unverified()->create();
        $draft = $this->legacyDraft($draftOwner);
        $this->actingAs($draftOwner);
        $this->get('http://cloud.localhost/organizations/'.$draft->id.'/overview')->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => $check($items, 'Organization setup', '/organizations/'.$draft->id.'/overview')));
    }

    public function test_registration_needs_no_organization_and_exploration_precedes_verification(): void
    {
        Notification::fake();
        $this->post('http://cloud.localhost/register', ['name' => 'New customer', 'email' => 'new@example.test', 'password' => 'SyntheticPassword!123', 'password_confirmation' => 'SyntheticPassword!123'])->assertRedirect('/dashboard');
        $user = User::where('email', 'new@example.test')->firstOrFail();
        Notification::assertSentTo($user, VerifyAccount::class);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->platform_role_id);
        $this->assertNull($user->two_factor_secret);
        $this->assertSame(0, $user->organizations()->count());
        $this->get('http://cloud.localhost/dashboard')->assertOk()->assertInertia(fn (Page $page) => $page->component('Onboarding')->where('needsMfa', false));
        $this->get('http://cloud.localhost/plans')->assertOk()->assertInertia(fn (Page $page) => $page->component('Plans')->has('plans'));
        $this->get('http://cloud.localhost/settings/profile')->assertOk();
        $this->post('http://cloud.localhost/email/verification-notification')->assertRedirect();
    }

    public function test_unverified_users_cannot_create_or_rename_existing_drafts_or_use_services(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->post('http://cloud.localhost/organizations', ['name' => 'Blocked business', 'is_active' => true, 'onboarding_status' => 'ready'])->assertRedirect(route('verification.notice'));
        $this->assertSame(0, Organization::count());
        $draft = $this->legacyDraft($user);
        $base = 'http://cloud.localhost/organizations/'.$draft->id;
        $this->get($base.'/overview')->assertOk()->assertInertia(fn (Page $page) => $page->component('Onboarding')->where('workspaceContext.mode', 'organization')->where('organization.id', $draft->id)->missing('subscription'));
        $this->patch($base.'/draft', ['name' => 'Forbidden rename'])->assertRedirect(route('verification.notice'));
        $this->patchJson($base.'/draft', ['name' => 'Forbidden rename'])->assertForbidden();
        $this->assertSame('Existing draft', $draft->fresh()->name);
        foreach (['/billing/trial', '/billing/purchases', '/websites', '/api-keys', '/access/invitations'] as $path) {
            $this->postJson($base.$path, [])->assertForbidden();
        }
        $this->getJson('http://cloud.localhost/administration')->assertForbidden();
        $this->assertSame(0, $draft->productsOwned()->count());
        $this->assertFalse(app(Access::class)->runtime($draft, 'workspace.view'));
        $other = User::factory()->create();
        $this->actingAs($other)->get($base.'/overview')->assertNotFound();
        $this->patch($base.'/draft', ['name' => 'Foreign change'])->assertNotFound();
    }

    public function test_verification_promotes_only_own_draft_preserves_suspension_and_returns_to_intended_page(): void
    {
        $user = User::factory()->unverified()->create();
        $draft = $this->legacyDraft($user);
        $this->actingAs($user);
        $other = Organization::create(['name' => 'Other draft']);
        $other->forceFill(['onboarding_status' => 'draft', 'onboarding_user_id' => User::factory()->unverified()->create()->id])->save();
        $draft->forceFill(['is_active' => false])->save();
        $this->get('http://cloud.localhost/plans')->assertOk();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->withSession(['url.intended' => 'http://cloud.localhost/plans'])->get($url)->assertRedirect('http://cloud.localhost/plans');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('ready', $draft->fresh()->onboarding_status);
        $this->assertFalse($draft->fresh()->is_active);
        $this->assertSame('draft', $other->fresh()->onboarding_status);
        $this->assertSame(0, $draft->subscriptions()->count());
        $this->get($url)->assertRedirect();
        $this->assertSame(0, $draft->productsOwned()->count());
    }

    public function test_bad_or_expired_verification_cannot_promote_drafts(): void
    {
        $user = User::factory()->unverified()->create();
        $this->legacyDraft($user);
        $this->actingAs($user);
        $url = URL::temporarySignedRoute('verification.verify', now()->subMinute(), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($url)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame('draft', Organization::firstOrFail()->onboarding_status);
    }

    public function test_cloud_user_without_organizations_starts_at_aggregate_and_must_enroll_for_admin_data(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $foreign = $this->organization(User::factory()->create(), 'Customer business');
        $this->actingAs($admin)->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->component('Onboarding')->where('needsMfa', true)->has('workspaceContext.organizations', 0));
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->component('Dashboard')->where('workspaceContext.mode', 'cloud')->where('workspaceContext.current', null)->has('workspaceContext.organizations', 1));
        $this->get('http://cloud.localhost/organizations/'.$foreign->id.'/overview')->assertInertia(fn (Page $page) => $page->where('workspaceContext.current.id', $foreign->id)->where('workspaceContext.mode', 'organization')->where('navigation', fn ($items) => collect($items)->every(fn ($item) => ! str_starts_with($item['href'], '/administration'))));
        $this->assertSame(0, $admin->organizations()->count());
    }

    public function test_switcher_and_summaries_exclude_foreign_revoked_disabled_and_unpermitted_memberships(): void
    {
        $user = User::factory()->create();
        $first = $this->organization($user, 'First');
        $second = $this->organization($user, 'Second');
        $foreign = $this->organization(User::factory()->create(), 'Private foreign');
        $revoked = $this->organization($user, 'Revoked');
        $revoked->memberships()->update(['is_active' => false]);
        $disabled = $this->organization($user, 'Suspended');
        $disabled->forceFill(['is_active' => false])->save();
        $this->actingAs($user)->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->where('summary.organizations', 2)->has('organizationAccess', 2)->has('workspaceContext.organizations', 2)->where('workspaceContext.current', null));
        foreach ([$first, $second, $first] as $org) {
            $this->get('http://cloud.localhost/organizations/'.$org->id.'/overview')->assertInertia(fn (Page $page) => $page->where('organization.id', $org->id)->where('workspaceContext.current.id', $org->id));
        }
        foreach ([$foreign, $revoked, $disabled] as $org) {
            $this->get('http://cloud.localhost/organizations/'.$org->id.'/overview')->assertNotFound();
        }
        $first->memberships()->first()->role->permissions()->detach();
        $this->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->where('summary.organizations', 1)->has('workspaceContext.organizations', 1));
        $this->get('http://cloud.localhost/organizations/'.$first->id.'/overview')->assertNotFound();
    }

    public function test_email_change_preserves_organizations_but_blocks_service_actions_again(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $org = $this->organization($user);
        $this->actingAs($user)->patch('http://cloud.localhost/settings/profile', ['name' => $user->name, 'email' => 'changed@example.test'])->assertRedirect();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame('ready', $org->fresh()->onboarding_status);
        $this->assertSame(1, $user->organizations()->count());
        Notification::assertSentTo($user, VerifyAccount::class);
        $this->postJson('http://cloud.localhost/organizations/'.$org->id.'/billing/trial')->assertForbidden();
        $this->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page->component('Onboarding'));
    }

    public function test_customer_can_enroll_regenerate_and_disable_mfa_but_cloud_role_cannot_disable(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->postJson('http://cloud.localhost/user/two-factor-authentication')->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()])->postJson('http://cloud.localhost/user/two-factor-authentication')->assertSuccessful();
        $code = (new Google2FA)->getCurrentOtp(decrypt($user->fresh()->two_factor_secret));
        $this->postJson('http://cloud.localhost/user/confirmed-two-factor-authentication', ['code' => $code])->assertSuccessful();
        $old = json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true);
        $this->getJson('http://cloud.localhost/user/two-factor-recovery-codes')->assertJsonCount(8);
        $this->postJson('http://cloud.localhost/user/two-factor-recovery-codes')->assertSuccessful();
        $this->assertNotSame($old, json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true));
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'cloud_admin')->value('id')])->save();
        $this->deleteJson('http://cloud.localhost/user/two-factor-authentication')->assertForbidden();
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
        $user->forceFill(['platform_role_id' => null])->save();
        $this->deleteJson('http://cloud.localhost/user/two-factor-authentication')->assertSuccessful();
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertNull($user->fresh()->two_factor_recovery_codes);
    }

    public function test_aggregate_hides_metrics_and_billing_without_permission_and_plans_exclude_private_entries(): void
    {
        $user = User::factory()->create();
        $org = $this->organization($user);
        $role = $org->memberships()->first()->role;
        $role->permissions()->sync(Permission::where('code', 'workspace.view')->pluck('id'));
        $this->actingAs($user)->get('http://cloud.localhost/dashboard')->assertInertia(fn (Page $page) => $page
            ->where('summary.organizations', 1)->where('summary.websites', null)->where('summary.chatbots', null)->where('summary.api_keys', null)
            ->where('operational.active_subscriptions', null)->where('operational.used_responses', null)
            ->where('organizationAccess.0.canBilling', false)->where('organizationAccess.0.subscription', null));
        $this->get('http://cloud.localhost/organizations/'.$org->id.'/overview')->assertInertia(fn (Page $page) => $page->has('counts', 0)->where('subscription', null));
        Plan::query()->update(['is_public' => false]);
        $this->get('http://cloud.localhost/plans')->assertInertia(fn (Page $page) => $page->has('plans', 0));
    }

    public function test_password_reset_link_is_single_use_and_preserves_mfa(): void
    {
        $user = User::factory()->create(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $secret = $user->two_factor_secret;
        $token = Password::broker()->createToken($user);
        $input = ['email' => $user->email, 'token' => $token, 'password' => 'NewSyntheticPassword!123', 'password_confirmation' => 'NewSyntheticPassword!123'];
        $this->post('http://cloud.localhost/reset-password', $input)->assertSessionHasNoErrors();
        $this->assertSame($secret, $user->fresh()->two_factor_secret);
        $this->assertEquals(1, $user->fresh()->auth_version);
        $this->post('http://cloud.localhost/reset-password', $input)->assertSessionHasErrors('email');
    }

    public function test_operator_recovery_requires_apply_and_reason_and_revokes_sessions_without_removing_role(): void
    {
        $user = User::factory()->create(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'cloud_admin')->value('id')]);
        $this->artisan('cloud:reset-mfa', ['email' => $user->email])->assertSuccessful();
        $this->assertNotNull($user->fresh()->two_factor_secret);
        $this->artisan('cloud:reset-mfa', ['email' => $user->email, '--apply' => true])->assertFailed();
        $this->artisan('cloud:reset-mfa', ['email' => $user->email, '--apply' => true, '--reason' => 'Verified operator case TEST-001'])->assertSuccessful();
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertEquals(1, $user->fresh()->auth_version);
        $this->assertNotNull($user->fresh()->platform_role_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'security.mfa.operator_reset', 'subject_id' => (string) $user->id]);
    }
}
