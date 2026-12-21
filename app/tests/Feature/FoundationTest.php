<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetAccountPassword as ResetPassword;
use App\Notifications\VerifyAccount as VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guests_are_redirected_to_dashboard_login(): void
    {
        $this->get('http://cloud.localhost/dashboard')->assertRedirect('http://cloud.localhost/login');
        $this->get('http://cloud.localhost/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/Login'));
    }

    public function test_registration_hashes_password_and_requires_verification(): void
    {
        Notification::fake();
        $this->post('http://cloud.localhost/register', [
            'name' => 'Cloud Tester', 'email' => 'CLOUD@example.test',
            'password' => 'StrongPassword!123', 'password_confirmation' => 'StrongPassword!123',
        ])->assertRedirect('/dashboard');
        $user = User::firstOrFail();
        $this->assertSame('cloud@example.test', $user->email);
        $this->assertTrue(Hash::check('StrongPassword!123', $user->password));
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->get('http://cloud.localhost/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Onboarding'));
        $this->postJson('http://cloud.localhost/organizations/unknown/billing/trial')->assertForbidden();
    }

    public function test_weak_password_registration_is_rejected(): void
    {
        $this->post('http://cloud.localhost/register', ['name' => 'Test', 'email' => 'test@example.test',
            'password' => 'password', 'password_confirmation' => 'password'])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_login_logout_and_failed_login(): void
    {
        $user = User::factory()->create(['password' => 'StrongPassword!123']);
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'incorrect'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'StrongPassword!123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->post('http://cloud.localhost/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_login_rate_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('http://cloud.localhost/login', ['email' => 'rate@example.test', 'password' => 'incorrect']);
        }
        $this->postJson('http://cloud.localhost/login', ['email' => 'rate@example.test', 'password' => 'incorrect'])->assertStatus(429);
    }

    public function test_verified_dashboard_shares_only_safe_user_fields(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('http://cloud.localhost/dashboard')->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard')->where('auth.user.email', $user->email)
                ->missing('auth.user.password')->missing('auth.user.remember_token'));
        $this->get('http://cloud.localhost/getting-started')->assertOk();
        $this->get('http://cloud.localhost/api-access')->assertOk();
    }

    public function test_verification_requires_valid_signed_link(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->get('http://cloud.localhost/email/verify/'.$user->id.'/'.sha1($user->email))->assertForbidden();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($url)->assertRedirect('/dashboard?verified=1');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_password_recovery_uses_notification_and_valid_token(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->post('http://cloud.localhost/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->post('http://cloud.localhost/reset-password', ['token' => $notification->token, 'email' => $user->email,
                'password' => 'NewStrongPassword!123', 'password_confirmation' => 'NewStrongPassword!123'])->assertSessionHasNoErrors();

            return true;
        });
        $this->assertTrue(Hash::check('NewStrongPassword!123', $user->fresh()->password));
    }

    public function test_profile_changes_require_reverification_and_cannot_edit_another_user(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user)->patch('http://cloud.localhost/settings/profile', [
            'id' => $other->id, 'name' => 'Updated', 'email' => 'updated@example.test',
        ])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame('Updated', $user->fresh()->name);
        $this->assertNotSame('updated@example.test', $other->fresh()->email);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_password_update_requires_current_password(): void
    {
        $user = User::factory()->create(['password' => 'StrongPassword!123']);
        $this->actingAs($user)->put('http://cloud.localhost/settings/password', [
            'current_password' => 'wrong', 'password' => 'NewStrongPassword!123', 'password_confirmation' => 'NewStrongPassword!123',
        ])->assertSessionHasErrors('current_password');
        $this->put('http://cloud.localhost/settings/password', [
            'current_password' => 'StrongPassword!123', 'password' => 'NewStrongPassword!123', 'password_confirmation' => 'NewStrongPassword!123',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('NewStrongPassword!123', $user->fresh()->password));
    }

    public function test_api_and_dashboard_hosts_have_separate_route_surfaces(): void
    {
        $this->getJson('http://api.localhost/v1')->assertOk()->assertJsonPath('private_api.status', 'usage_available');
        $this->getJson('http://api.localhost/login')->assertNotFound();
        $this->postJson('http://api.localhost/login', [])->assertNotFound();
        $this->getJson('http://api.localhost/dashboard')->assertNotFound();
        $this->getJson('http://cloud.localhost/v1')->assertNotFound();
        $this->getJson('http://foreign.test/dashboard')->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson('http://api.localhost/v1/models')->assertUnauthorized();
    }
}
