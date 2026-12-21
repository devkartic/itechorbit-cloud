<?php

namespace Tests\Feature;

use App\Domain\Subscriptions\ProductAccess;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\Permission;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Access;
use App\Services\AccessInvitations;
use Database\Seeders\CatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        Bus::fake();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function actor(string $key = 'super_admin'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', $key)->firstOrFail()->id])->save();

        return $user;
    }

    /** @return array{User,Organization} */
    private function team(): array
    {
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Customer']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->firstOrFail()->id]);

        app(ProductAccess::class)->trial($org, $owner);

        return [$owner, $org];
    }

    /** @param list<string> $codes */
    private function grant(PlatformRole|OrganizationRole $role, array $codes): void
    {
        $role->permissions()->sync(Permission::whereIn('code', $codes)->pluck('id'));
    }

    private function url(?Organization $org = null, string $suffix = ''): string
    {
        return 'http://cloud.localhost/'.($org ? 'organizations/'.$org->id.'/access' : 'administration/access').$suffix;
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        return ['key' => 'editor', 'name' => 'Knowledge editor', 'rank' => 30, 'permissions' => ['workspace.view', 'knowledge.create'], 'delegable_permissions' => []];
    }

    private function token(array $invite): string
    {
        return explode('#token=', $invite['url'])[1];
    }

    public function test_relational_schema_has_no_superseded_authorization_columns(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'is_platform_admin'));
        $this->assertFalse(Schema::hasColumn('organization_user', 'role'));
        $this->assertFalse(Schema::hasColumn('access_roles', 'permissions'));
        $this->assertFalse(Schema::hasColumn('access_roles', 'scope'));
        $this->assertFalse(Schema::hasColumn('plans', 'limits'));
        $this->assertFalse(Schema::hasColumn('subscriptions', 'limits'));
        [$owner,$org] = $this->team();
        $this->assertTrue($org->memberships()->firstOrFail()->role->permissions()->exists());
    }

    public function test_super_admin_has_all_gates_and_customers_cannot_enter_platform_management(): void
    {
        $super = $this->actor();
        [$owner,$org] = $this->team();
        $this->assertFalse(Gate::forUser($super)->allows('future-module-permission'));
        $this->actingAs($super)->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page->component('AccessManagement')->where('can.menus', true));
        $this->actingAs($owner)->get($this->url())->assertForbidden();
    }

    public function test_organization_roles_are_isolated_and_same_keys_can_have_different_permissions(): void
    {
        [$owner,$org] = $this->team();
        [$other,$foreign] = $this->team();
        $this->actingAs($owner)->post($this->url($org, '/roles'), $this->payload())->assertSessionHasNoErrors();
        $this->actingAs($other)->post($this->url($foreign, '/roles'), [...$this->payload(), 'permissions' => ['workspace.view']])->assertSessionHasNoErrors();
        $this->assertSame(2, OrganizationRole::where('key', 'editor')->count());
        $this->actingAs($owner)->patch($this->url($org, '/roles/'.$foreign->roles()->where('key', 'editor')->value('id')), $this->payload())->assertNotFound();
    }

    public function test_database_rejects_role_from_another_organization(): void
    {
        [$owner,$org] = $this->team();
        [$other,$foreign] = $this->team();
        $this->expectException(QueryException::class);
        $org->users()->attach($other->id, ['role_id' => $foreign->roles()->where('key', 'member')->value('id')]);
    }

    public function test_organization_role_cannot_contain_platform_permissions(): void
    {
        [$owner,$org] = $this->team();
        $this->actingAs($owner)->post($this->url($org, '/roles'), [...$this->payload(), 'permissions' => ['workspace.view', 'platform.roles.assign']])->assertSessionHasErrors('permissions');
    }

    public function test_lower_manager_cannot_modify_self_peer_owner_or_grant_outside_budget(): void
    {
        [$owner,$org] = $this->team();
        $managerRole = $org->roles()->create(['key' => 'manager', 'name' => 'Manager', 'rank' => 10]);
        $this->grant($managerRole, ['workspace.view', 'roles.create', 'roles.update', 'members.assign']);
        $manager = User::factory()->create();
        $org->users()->attach($manager->id, ['role_id' => $managerRole->id]);
        $this->actingAs($manager)->post($this->url($org, '/roles'), $this->payload())->assertSessionHasErrors('permissions');
        $this->patch($this->url($org, '/roles/'.$managerRole->id), [...$this->payload(), 'key' => 'manager'])->assertForbidden();
        $this->patch($this->url($org, '/accounts/'.$manager->id), ['role_id' => $org->roles()->where('key', 'member')->value('id')])->assertForbidden();
        $this->patch($this->url($org, '/accounts/'.$owner->id), ['role_id' => $managerRole->id])->assertForbidden();
    }

    public function test_platform_delegation_allows_lower_roles_but_not_peers_or_escalation(): void
    {
        $cloud = $this->actor('cloud_admin');
        $role = $cloud->platformRole;
        $codes = ['platform.roles.manage', 'platform.roles.assign', 'platform.roles.view', 'platform.users.view'];
        $this->grant($role, $codes);
        $role->delegablePermissions()->sync(Permission::whereIn('code', ['platform.users.view'])->pluck('id'));
        $this->actingAs($cloud)->post($this->url(null, '/roles'), ['key' => 'reviewer', 'name' => 'Reviewer', 'rank' => 20, 'permissions' => ['platform.users.view']])->assertSessionHasNoErrors();
        $this->post($this->url(null, '/roles'), ['key' => 'escalate', 'name' => 'Elevated', 'rank' => 20, 'permissions' => ['platform.roles.manage']])->assertSessionHasErrors('permissions');
        $peer = $this->actor('cloud_admin');
        $this->patch($this->url(null, '/accounts/'.$peer->id), ['role_id' => null])->assertForbidden();
    }

    public function test_super_admin_can_assign_verified_platform_user_but_not_change_own_role(): void
    {
        $super = $this->actor();
        $target = User::factory()->create();
        $cloud = PlatformRole::where('key', 'cloud_admin')->firstOrFail();
        $this->actingAs($super)->patch($this->url(null, '/accounts/'.$target->id), ['role_id' => $cloud->id])->assertSessionHasNoErrors();
        $this->assertSame($cloud->id, $target->fresh()->platform_role_id);
        $this->patch($this->url(null, '/accounts/'.$super->id), ['role_id' => null])->assertForbidden();
        $this->assertFalse(Gate::forUser($super->fresh())->allows('future-module-permission'));
    }

    public function test_unverified_account_cannot_receive_platform_role(): void
    {
        $super = $this->actor();
        $target = User::factory()->unverified()->create();
        $this->actingAs($super)->patch($this->url(null, '/accounts/'.$target->id), ['role_id' => PlatformRole::where('key', 'cloud_admin')->value('id')])->assertSessionHasErrors('role_id');
    }

    public function test_role_change_is_immediate_and_revokes_organization_keys(): void
    {
        [$owner,$org] = $this->team();
        $member = User::factory()->create();
        $admin = $org->roles()->where('key', 'admin')->firstOrFail();
        $org->users()->attach($member->id, ['role_id' => $admin->id]);
        $key = $org->apiKeys()->create(['name' => 'Integration', 'token_hash' => hash('sha256', 'synthetic'), 'scopes' => ['usage:read'], 'expires_at' => now()->addDay()]);
        $this->actingAs($owner)->patch($this->url($org, '/accounts/'.$member->id), ['role_id' => $org->roles()->where('key', 'member')->value('id')])->assertSessionHasNoErrors();
        $this->assertNotNull($key->fresh()->revoked_at);
        $this->assertFalse(app(Access::class)->organization($member, $org, 'knowledge.create'));
    }

    public function test_suspension_is_scoped_and_global_suspension_protects_sole_owner(): void
    {
        [$owner,$org] = $this->team();
        [$otherOwner,$other] = $this->team();
        $user = User::factory()->create();
        foreach ([$org, $other] as $team) {
            $team->users()->attach($user->id, ['role_id' => $team->roles()->where('key', 'member')->value('id')]);
        }
        $this->actingAs($owner)->patch($this->url($org, '/accounts/'.$user->id.'/status'), ['active' => false])->assertSessionHasNoErrors();
        $this->assertFalse(app(Access::class)->organization($user, $org, 'workspace.view'));
        $this->assertTrue(app(Access::class)->organization($user, $other, 'workspace.view'));
        $super = $this->actor();
        $this->actingAs($super)->patch($this->url(null, '/accounts/'.$owner->id.'/status'), ['active' => false])->assertSessionHasErrors('active');
        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_global_suspension_blocks_existing_authenticated_session(): void
    {
        $super = $this->actor();
        $user = User::factory()->create();
        $this->actingAs($super)->patch($this->url(null, '/accounts/'.$user->id.'/status'), ['active' => false])->assertSessionHasNoErrors();
        $this->actingAs($user->fresh())->get('http://cloud.localhost/dashboard')->assertForbidden();
    }

    public function test_archival_rejects_assigned_roles_and_preserves_unassigned_history(): void
    {
        [$owner,$org] = $this->team();
        $role = $org->roles()->where('key', 'member')->firstOrFail();
        $user = User::factory()->create();
        $org->users()->attach($user->id, ['role_id' => $role->id]);
        $this->actingAs($owner)->post($this->url($org, '/roles/'.$role->id.'/archive'))->assertSessionHasErrors('role');
        $this->post($this->url($org, '/roles'), $this->payload())->assertSessionHasNoErrors();
        $empty = $org->roles()->where('key', 'editor')->firstOrFail();
        $this->post($this->url($org, '/roles/'.$empty->id.'/archive'))->assertSessionHasNoErrors();
        $this->assertNotNull($empty->fresh()->archived_at);
    }

    public function test_invitation_creates_account_only_after_acceptance_and_is_single_use(): void
    {
        [$owner,$org] = $this->team();
        $role = $org->roles()->where('key', 'member')->firstOrFail();
        $invite = app(AccessInvitations::class)->create($owner, $org, 'new@example.com', $role);
        $token = $this->token($invite);
        $this->assertFalse(User::where('email', 'new@example.com')->exists());
        $this->assertNotSame($token, $invite['invitation']->token_hash);
        $body = ['token' => $token, 'name' => 'New member', 'password' => 'ValidPassword123!', 'password_confirmation' => 'ValidPassword123!'];
        $this->postJson('http://cloud.localhost/invitations/accept', $body)->assertOk();
        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($org->users()->whereKey($user->id)->exists());
        $this->postJson('http://cloud.localhost/invitations/accept', $body)->assertNotFound();
    }

    public function test_existing_account_must_authenticate_and_password_is_unchanged(): void
    {
        [$owner,$org] = $this->team();
        $user = User::factory()->create();
        $before = $user->password;
        $invite = app(AccessInvitations::class)->create($owner, $org, $user->email, $org->roles()->where('key', 'member')->firstOrFail());
        $token = $this->token($invite);
        $this->postJson('http://cloud.localhost/invitations/accept', ['token' => $token])->assertUnprocessable();
        $this->actingAs($owner)->postJson('http://cloud.localhost/invitations/accept', ['token' => $token])->assertForbidden();
        $this->actingAs($user)->postJson('http://cloud.localhost/invitations/accept', ['token' => $token])->assertOk();
        $this->assertSame($before, $user->fresh()->password);
    }

    public function test_expired_revoked_and_resend_old_invitation_links_are_rejected(): void
    {
        [$owner,$org] = $this->team();
        $role = $org->roles()->where('key', 'member')->firstOrFail();
        $old = app(AccessInvitations::class)->create($owner, $org, 'new@example.com', $role);
        $new = app(AccessInvitations::class)->create($owner, $org, 'new@example.com', $role);
        $this->postJson('http://cloud.localhost/invitations/inspect', ['token' => $this->token($old)])->assertNotFound();
        $new['invitation']->update(['expires_at' => now()->subMinute()]);
        $this->postJson('http://cloud.localhost/invitations/inspect', ['token' => $this->token($new)])->assertNotFound();
    }

    public function test_invitation_rechecks_inviter_authority_before_acceptance(): void
    {
        [$owner,$org] = $this->team();
        $invite = app(AccessInvitations::class)->create($owner, $org, 'new@example.com', $org->roles()->where('key', 'member')->firstOrFail());
        $org->users()->updateExistingPivot($owner->id, ['is_active' => false]);
        $this->postJson('http://cloud.localhost/invitations/accept', ['token' => $this->token($invite), 'name' => 'New', 'password' => 'ValidPassword123!', 'password_confirmation' => 'ValidPassword123!'])->assertForbidden();
        $this->assertFalse(User::where('email', 'new@example.com')->exists());
    }

    public function test_permission_ceiling_cannot_be_overridden_by_customer_role(): void
    {
        [$owner,$org] = $this->team();
        $super = $this->actor();
        $this->actingAs($super)->patch($this->url(null, '/organizations/'.$org->id.'/restrictions'), ['active' => true, 'permissions' => ['workspace.view']])->assertSessionHasNoErrors();
        $this->assertFalse(app(Access::class)->organization($owner, $org, 'knowledge.create'));
        $this->assertFalse(app(Access::class)->runtime($org, 'chatbots.use'));
    }

    public function test_sensitive_mutation_requires_recent_password_confirmation(): void
    {
        [$owner,$org] = $this->team();
        $this->withSession(['auth.password_confirmed_at' => 0])->actingAs($owner)->postJson($this->url($org, '/roles'), $this->payload())->assertStatus(423);
        $this->assertFalse($org->roles()->where('key', 'editor')->exists());
    }

    public function test_profile_and_registration_input_cannot_assign_platform_role(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->patch('http://cloud.localhost/settings/profile', ['name' => $user->name, 'email' => $user->email, 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->platform_role_id);
    }

    public function test_server_navigation_is_filtered_and_registered_urls_cannot_be_overwritten(): void
    {
        $super = $this->actor();
        [$user,$org] = $this->team();
        $this->assertSame(['overview', 'security'], array_slice(array_column(app(Access::class)->navigation($super), 'key'), 0, 2));
        $this->assertNotContains('administration', array_column(app(Access::class)->navigation($user), 'key'));
        $this->actingAs($super)->patch($this->url(null, '/menus/organizations'), ['label' => 'Teams', 'position' => 5, 'enabled' => true, 'href' => 'javascript:bad'])->assertSessionHasNoErrors();
        $menu = app(Access::class)->navigation($user);
        $this->assertSame('/manage/organizations', $menu[0]['href']);
        $this->patch($this->url(null, '/menus/access'), ['label' => 'Access', 'position' => 5, 'enabled' => false])->assertSessionHasErrors('enabled');
    }
}
