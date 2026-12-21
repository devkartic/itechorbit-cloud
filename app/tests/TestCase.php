<?php

namespace Tests;

use App\Domain\Purchases\Purchases;
use App\Domain\Websites\WebsiteClaims;
use App\Models\Organization;
use App\Models\PlatformRole;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Website;
use App\Services\Subscriptions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function grantComplimentaryAccess(Organization $organization): Subscription
    {
        $operator = User::factory()->create();
        $operator->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $plan = app(Subscriptions::class)->standard();
        app(Purchases::class)->complimentary($operator, $organization, $plan, 'Explicit synthetic complimentary test fixture');

        return $organization->subscriptions()->where('product_id', $plan->product_id)->latest()->firstOrFail();
    }

    /** Simulates successful proof transport in fixtures; production has no verification bypass. */
    protected function establishWebsiteClaim(Website $site): void
    {
        $site->forceFill(['verification_token' => $site->verification_token ?? bin2hex(random_bytes(32)),
            'verification_challenge_expires_at' => now()->addHours(48), 'verification_consumed_at' => null])->save();
        $this->assertTrue(app(WebsiteClaims::class)->record($site->fresh(), true));
    }
}
