<?php

namespace Tests\Feature;

use App\Models\PlatformRole;
use App\Models\User;
use App\Support\LocalMfaBypass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_bypass_is_scoped_to_a_verified_super_admin_and_keeps_password_validation(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['password' => 'SyntheticPassword!123']);
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->app->instance('env', 'development');
        config(['cloud.dashboard_host' => 'cloud.itechorbit.local', 'cloud.local_mfa_bypass_user_ids' => [(string) $user->id]]);
        $this->assertTrue(app(LocalMfaBypass::class)->allows($user));
        // Development enables CSRF middleware, unlike the normal testing environment.
        $token = 'synthetic-local-login-csrf-token';
        $this->withSession(['_token' => $token]);
        $this->post('http://cloud.localhost/login', ['_token' => $token, 'email' => $user->email, 'password' => 'incorrect'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('http://cloud.localhost/login', ['_token' => $token, 'email' => $user->email, 'password' => 'SyntheticPassword!123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_local_bypass_never_applies_to_production_or_cloud_admins(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        config(['cloud.dashboard_host' => 'cloud.itechorbit.local', 'cloud.local_mfa_bypass_user_ids' => [(string) $user->id]]);
        $this->app->instance('env', 'production');
        $this->assertFalse(app(LocalMfaBypass::class)->allows($user));
        $this->app->instance('env', 'development');
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'cloud_admin')->value('id')])->save();
        $this->assertFalse(app(LocalMfaBypass::class)->allows($user));
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'email_verified_at' => null])->save();
        $this->assertFalse(app(LocalMfaBypass::class)->allows($user));
    }

    public function test_local_bypass_passes_enrollment_gate_without_fabricating_confirmation(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $this->app->instance('env', 'development');
        config(['cloud.dashboard_host' => 'cloud.itechorbit.local', 'cloud.local_mfa_bypass_user_ids' => [(string) $user->id]]);
        $this->actingAs($user)->get('http://cloud.localhost/administration')->assertOk();
        $this->assertNull($user->fresh()->two_factor_confirmed_at);
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_privileged_user_can_enroll_confirm_and_sign_in_with_a_single_use_recovery_code(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['password' => 'SyntheticPassword!123']);
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->postJson('http://cloud.localhost/user/two-factor-authentication')->assertSuccessful();
        $user->refresh();
        $this->assertNull($user->two_factor_confirmed_at);
        $code = (new Google2FA)->getCurrentOtp(decrypt($user->two_factor_secret));
        $this->postJson('http://cloud.localhost/user/confirmed-two-factor-authentication', ['code' => $code])->assertSuccessful();
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
        $codes = json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true);
        $recovery = $codes[0];
        $this->post('http://cloud.localhost/logout')->assertRedirect();
        $this->assertGuest();
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'SyntheticPassword!123'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('http://cloud.localhost/two-factor-challenge', ['recovery_code' => $recovery])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertNotContains($recovery, json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true));
        $this->post('http://cloud.localhost/logout')->assertRedirect();
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'SyntheticPassword!123'])->assertRedirect('/two-factor-challenge');
        $this->post('http://cloud.localhost/two-factor-challenge', ['recovery_code' => $recovery])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_invalid_authenticator_code_does_not_authenticate_the_challenged_user(): void
    {
        $user = User::factory()->create(['password' => 'SyntheticPassword!123']);
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
        $this->mock(TwoFactorAuthenticationProvider::class, function ($mock): void {
            $mock->shouldReceive('verify')->once()->andReturn(false);
        });
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'SyntheticPassword!123'])->assertRedirect('/two-factor-challenge');
        $this->postJson('http://cloud.localhost/two-factor-challenge', ['code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertGuest();
    }

    public function test_security_version_invalidates_other_sessions_but_allows_fresh_login(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['password' => 'SyntheticPassword!123']);
        $user->forceFill(['auth_version' => 1])->save();
        $this->actingAs($user)->withSession(['auth.version' => 0])->get('http://cloud.localhost/dashboard')->assertRedirect('/login');
        $this->post('http://cloud.localhost/login', ['email' => $user->email, 'password' => 'SyntheticPassword!123'])->assertRedirect('/dashboard');
        $this->get('http://cloud.localhost/dashboard')->assertOk();
    }
}
