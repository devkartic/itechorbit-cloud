<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\PlatformRole;
use App\Models\SupportAccessSession;
use App\Models\User;
use App\Services\Access;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivilegedSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function admin(bool $mfa = true): User
    {
        $user = User::factory()->create();
        $user->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => $mfa ? encrypt('JBSWY3DPEHPK3PXP') : null, 'two_factor_confirmed_at' => $mfa ? now() : null])->save();

        return $user;
    }

    /** @return array{User,Organization} */
    private function team(): array
    {
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Private customer']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);

        return [$owner, $org];
    }

    public function test_privileged_account_without_confirmed_mfa_cannot_access_cloud(): void
    {
        $user = $this->admin(false);
        $this->actingAs($user)->get('http://cloud.localhost/administration/access')->assertRedirect('/settings/security');
        $this->getJson('http://cloud.localhost/administration/access')->assertForbidden();
        $this->get('http://cloud.localhost/settings/security')->assertOk();
    }

    public function test_no_silent_super_admin_private_content_access(): void
    {
        [$owner,$org] = $this->team();
        $admin = $this->admin();
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'knowledge.view'));
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'conversations.view'));
        $this->assertTrue(app(Access::class)->platform($admin, 'platform.roles.assign'));
    }

    public function test_owner_approved_support_is_read_only_and_revocable(): void
    {
        [$owner,$org] = $this->team();
        $admin = $this->admin();
        $base = 'http://cloud.localhost/organizations/'.$org->id.'/support-access';
        $this->actingAs($admin)->post($base, ['reason' => 'Investigate incorrect knowledge answer', 'permissions' => ['knowledge.view']])->assertSessionHasNoErrors();
        $session = SupportAccessSession::firstOrFail();
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'knowledge.view'));
        $this->actingAs($owner)->patch($base.'/'.$session->id, ['approve' => true])->assertSessionHasNoErrors();
        $this->assertTrue(app(Access::class)->organization($admin, $org, 'knowledge.view'));
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'knowledge.update'));
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'conversations.view'));
        $this->patch($base.'/'.$session->id, ['approve' => false])->assertSessionHasNoErrors();
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'knowledge.view'));
    }

    public function test_support_cannot_be_approved_by_requester_or_foreign_owner_and_expires_exactly(): void
    {
        [$owner,$org] = $this->team();
        [$other,$foreign] = $this->team();
        $admin = $this->admin();
        $org->users()->attach($admin->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $session = new SupportAccessSession(['reason' => 'Review issue safely', 'expires_at' => now()->addHour()]);
        $session->organization()->associate($org);
        $session->requester()->associate($admin);
        $session->save();
        $session->permissions()->sync(Permission::where('code', 'knowledge.view')->pluck('id'));
        $base = 'http://cloud.localhost/organizations/'.$org->id.'/support-access/'.$session->id;
        $this->actingAs($admin)->patch($base, ['approve' => true])->assertForbidden();
        $this->actingAs($other)->patch($base, ['approve' => true])->assertNotFound();
        $this->actingAs($owner)->patch($base, ['approve' => true])->assertSessionHasNoErrors();
        $org->users()->detach($admin->id);
        $this->assertTrue(app(Access::class)->organization($admin, $org, 'knowledge.view'));
        $this->travel(1)->hours();
        $this->assertFalse(app(Access::class)->organization($admin, $org, 'knowledge.view'));
    }

    public function test_context_clears_after_failed_operation(): void
    {
        [$owner,$org] = $this->team();
        $context = app(TenantContext::class);
        try {
            $context->run($org, fn () => throw new \RuntimeException('Synthetic'));
        } catch (\RuntimeException) {
        }$this->expectException(\LogicException::class);
        $context->get();
    }
}
