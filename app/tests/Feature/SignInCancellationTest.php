<?php

namespace Tests\Feature;

use App\Models\PlatformRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignInCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_mfa_clears_pending_identity_remember_flag_and_intended_destination(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['password' => 'SyntheticPassword!123', 'platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt(json_encode(['synthetic-recovery-code']))]);
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'SyntheticPassword!123', 'remember' => true])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->withSession(['url.intended' => 'http://cloud.localhost/administration'])->post('http://cloud.localhost/two-factor-challenge/cancel')->assertRedirect('http://cloud.localhost/login')->assertSessionMissing('login.id')->assertSessionMissing('login.remember')->assertSessionMissing('url.intended');
        $this->get('http://cloud.localhost/two-factor-challenge')->assertRedirect('http://cloud.localhost/login');
        $this->postJson('http://cloud.localhost/two-factor-challenge', ['recovery_code' => 'synthetic-recovery-code'])->assertStatus(422);
        $this->assertGuest();
        $this->assertSame(['synthetic-recovery-code'], json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true));
    }

    public function test_cancellation_is_csrf_protected_and_never_accepts_get(): void
    {
        $this->app->instance('env', 'development');
        $this->withSession(['login.id' => 123, '_token' => 'synthetic-csrf-token']);
        $this->post('http://cloud.localhost/two-factor-challenge/cancel')->assertStatus(419);
        $this->get('http://cloud.localhost/two-factor-challenge/cancel')->assertStatus(405);
        $this->post('http://cloud.localhost/two-factor-challenge/cancel', ['_token' => 'synthetic-csrf-token'])->assertRedirect('http://cloud.localhost/login')->assertSessionMissing('login.id');
    }

    public function test_stale_guest_cancel_cannot_log_out_authenticated_user_and_enrollment_uses_native_logout(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')]);
        $this->actingAs($user)->post('http://cloud.localhost/two-factor-challenge/cancel')->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->get('http://cloud.localhost/settings/security')->assertOk();
        $this->post('http://cloud.localhost/logout')->assertRedirect();
        $this->assertGuest();
        $this->get('http://cloud.localhost/settings/security')->assertRedirect('http://cloud.localhost/login');
    }
}
