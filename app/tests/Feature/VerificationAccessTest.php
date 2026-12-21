<?php

namespace Tests\Feature;

use App\Domain\Organizations\Onboarding;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\VerifyAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class VerificationAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        Queue::fake();
        $this->user = User::factory()->unverified()->create(['password' => 'StrongPassword!123']);
        $this->actingAs($this->user);
    }

    public function test_default_pages_remain_readable_without_private_workspace_data(): void
    {
        foreach (['dashboard', 'plans', 'getting-started', 'organizations', 'settings/profile', 'settings/security'] as $path) {
            $this->get('http://cloud.localhost/'.$path)->assertOk()->assertInertia(fn (Page $page) => $page
                ->where('auth.user.email_verified_at', null)
                ->has('workspaceContext.organizations', 0)
                ->where('productWorkspace', null)
                ->where('organizationAssistant.canChat', false));
        }
        $this->assertSame(0, $this->user->organizations()->count());
    }

    public function test_all_business_mutation_routes_require_laravel_email_verification(): void
    {
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! preg_match('#^(organizations(?:/|$)|administration/|notifications/)#', $route->uri()) || array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) === []) {
                continue;
            }
            $this->assertContains('verified', $route->gatherMiddleware(), $route->uri());
            $checked++;
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function test_direct_mutation_requests_are_forbidden_without_business_writes_or_jobs(): void
    {
        $id = (string) Str::ulid();
        $base = '/organizations/'.$id;
        $tables = ['organizations', 'organization_user', 'organization_roles', 'websites', 'pro_ac_chatbots', 'pro_ac_knowledge_sources', 'purchase_requests', 'subscriptions', 'payment_transactions', 'api_keys', 'audit_events'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
        foreach ([['POST', '/organizations'], ['PATCH', $base.'/draft'], ['PATCH', $base.'/settings'], ['POST', $base.'/websites'], ['DELETE', $base.'/websites/'.$id], ['POST', $base.'/chatbots'], ['POST', $base.'/chatbots/'.$id.'/crawl'], ['POST', $base.'/chatbots/'.$id.'/preview'], ['POST', $base.'/api-keys'], ['POST', $base.'/billing/trial'], ['POST', $base.'/billing/purchases'], ['POST', $base.'/access/invitations'], ['PATCH', '/administration/commerce/plans/'.$id], ['POST', '/notifications/'.$id.'/read']] as [$method, $path]) {
            $this->json($method, 'http://cloud.localhost'.$path, ['name' => 'Blocked operation'])->assertForbidden();
        }
        $this->post('http://cloud.localhost/organizations', ['name' => 'Blocked organization'])->assertRedirect(route('verification.notice'));
        $this->get('http://cloud.localhost/administration/manage/organizations/create')->assertRedirect(route('verification.notice'));
        $this->assertSame($before, collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all());
        Queue::assertNothingPushed();
    }

    public function test_onboarding_service_cannot_bypass_the_verification_gate(): void
    {
        try {
            app(Onboarding::class)->create($this->user, 'Forbidden service call');
            $this->fail('Unverified organization creation must be forbidden.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(0, Organization::count());
        Queue::assertNothingPushed();
    }

    public function test_valid_verification_unlocks_creation_without_granting_platform_access(): void
    {
        $expired = URL::temporarySignedRoute('verification.verify', now()->subMinute(), ['id' => $this->user->id, 'hash' => sha1($this->user->email)]);
        $this->get($expired)->assertForbidden();
        $wrong = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $this->user->id, 'hash' => sha1('another@example.test')]);
        $this->get($wrong)->assertForbidden();
        $this->assertFalse($this->user->fresh()->hasVerifiedEmail());
        $valid = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $this->user->id, 'hash' => sha1($this->user->email)]);
        $this->get($valid)->assertRedirect();
        $this->assertTrue($this->user->fresh()->hasVerifiedEmail());
        $this->assertNull($this->user->fresh()->platform_role_id);
        $this->post('http://cloud.localhost/organizations', ['name' => 'Verified business'])->assertRedirect()->assertSessionHasNoErrors();
        $org = Organization::firstOrFail();
        $this->assertSame('ready', $org->onboarding_status);
        $this->assertTrue($this->user->organizations()->whereKey($org->id)->exists());
        $this->getJson('http://cloud.localhost/administration')->assertForbidden();
    }

    public function test_email_correction_is_allowed_but_profile_name_changes_are_blocked(): void
    {
        $oldName = $this->user->name;
        $oldEmail = $this->user->email;
        $oldLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $this->user->id, 'hash' => sha1($oldEmail)]);
        $this->patch('http://cloud.localhost/settings/profile', ['name' => 'Forbidden name', 'email' => 'corrected@example.test'])->assertForbidden();
        $this->assertSame($oldName, $this->user->fresh()->name);
        $this->assertSame($oldEmail, $this->user->fresh()->email);
        $this->patch('http://cloud.localhost/settings/profile', ['email' => 'corrected@example.test', 'platform_role_id' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('corrected@example.test', $this->user->fresh()->email);
        $this->assertSame($oldName, $this->user->fresh()->name);
        $this->assertNull($this->user->fresh()->platform_role_id);
        $this->assertFalse($this->user->fresh()->hasVerifiedEmail());
        Notification::assertSentTo($this->user, VerifyAccount::class);
        $this->get($oldLink)->assertForbidden();
    }

    public function test_changing_a_verified_address_immediately_blocks_organization_changes(): void
    {
        $this->user->markEmailAsVerified();
        $org = app(Onboarding::class)->create($this->user, 'Preserved organization');
        $this->patch('http://cloud.localhost/settings/profile', ['name' => $this->user->name, 'email' => 'replacement@example.test'])->assertSessionHasNoErrors();
        $this->postJson('http://cloud.localhost/organizations', ['name' => 'Blocked second organization'])->assertForbidden();
        $this->patchJson('http://cloud.localhost/organizations/'.$org->id.'/settings', ['name' => 'Forbidden edit'])->assertForbidden();
        $this->assertSame(1, Organization::count());
        $this->assertSame('Preserved organization', $org->fresh()->name);
        $this->assertSame('ready', $org->fresh()->onboarding_status);
    }

    public function test_resending_is_available_and_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('http://cloud.localhost/email/verification-notification')->assertSuccessful();
        }
        $this->postJson('http://cloud.localhost/email/verification-notification')->assertTooManyRequests();
        Notification::assertSentToTimes($this->user, VerifyAccount::class, 6);
        $this->assertFalse($this->user->fresh()->hasVerifiedEmail());
    }

    public function test_password_security_remains_available_before_verification(): void
    {
        $this->put('http://cloud.localhost/settings/password', ['current_password' => 'StrongPassword!123', 'password' => 'NewStrongPassword!456', 'password_confirmation' => 'NewStrongPassword!456'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('NewStrongPassword!456', $this->user->fresh()->password));
        $this->assertFalse($this->user->fresh()->hasVerifiedEmail());
        $this->post('http://cloud.localhost/logout')->assertRedirect();
        $this->assertGuest();
    }
}
