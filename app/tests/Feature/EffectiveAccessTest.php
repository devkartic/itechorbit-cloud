<?php

namespace Tests\Feature;

use App\Domain\Subscriptions\ProductAccess;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Access;
use App\Services\AccessInvitations;
use App\Services\AccessManagement;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EffectiveAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_trial_preserves_management_and_history_but_denies_product_writes(): void
    {
        $this->seed(CatalogSeeder::class);
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Expiry boundary']);
        $role = $org->roles()->where('key', 'owner')->firstOrFail();
        $org->users()->attach($owner->id, ['role_id' => $role->id]);
        $trial = app(ProductAccess::class)->trial($org, $owner);
        $access = app(Access::class);
        $this->assertTrue($access->organization($owner, $org, 'knowledge.create'));
        $this->assertFalse($access->organization($owner, $org, 'keys.create'));
        $stored = $role->permissions()->count();
        $this->travelTo($trial->expires_at);
        foreach (['workspace.view', 'branding.update', 'websites.create', 'members.view', 'subscriptions.manage', 'knowledge.view', 'conversations.view'] as $code) {
            $this->assertTrue($access->organization($owner, $org, $code), $code);
        }
        foreach (['chatbots.use', 'chatbots.update', 'knowledge.create', 'knowledge.sync', 'keys.create'] as $code) {
            $this->assertFalse($access->organization($owner, $org, $code), $code);
        }
        $this->assertSame($stored, $role->permissions()->count());
    }

    public function test_relational_permission_binding_requires_every_feature_in_contract(): void
    {
        $this->seed(CatalogSeeder::class);
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Relational requirements']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        app(ProductAccess::class)->trial($org, $owner);
        $permission = Permission::where('code', 'knowledge.create')->firstOrFail();
        $this->assertTrue($permission->features()->where('code', 'chatbot.max_indexed_pages')->exists());
        $this->assertTrue(app(Access::class)->organization($owner, $org, 'knowledge.create'));
        $api = Permission::where('code', 'keys.create')->firstOrFail()->features()->firstOrFail();
        $permission->features()->attach($api->id);
        $this->assertFalse(app(Access::class)->organization($owner, $org, 'knowledge.create'));
    }

    public function test_cloud_metadata_access_does_not_grant_private_content_or_coarse_knowledge_write(): void
    {
        $this->seed(CatalogSeeder::class);
        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Support boundary']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        app(ProductAccess::class)->trial($org, $owner);
        $admin = User::factory()->create();
        $admin->forceFill(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $access = app(Access::class);
        $this->assertTrue($access->organization($admin, $org, 'workspace.view'));
        foreach (['knowledge.view', 'conversations.view', 'knowledge', 'knowledge.update', 'conversations.export'] as $code) {
            $this->assertFalse($access->organization($admin, $org, $code), $code);
        }
        $this->assertFalse($access->support($admin, $org, ['knowledge.view', 'knowledge.update']));
        $budget = app(AccessManagement::class)->budget($admin, $org);
        $this->assertNotContains('knowledge.view', $budget);
        $this->assertNotContains('conversations.view', $budget);
        $this->assertContains('workspace.view', $budget);
        $this->assertFalse(app(AccessManagement::class)->eligible($admin, $org, $org->roles()->where('key', 'member')->firstOrFail()));
        try {
            app(AccessInvitations::class)->create($admin, $org, 'synthetic-customer@example.invalid', $org->roles()->where('key', 'member')->firstOrFail());
            $this->fail('Cloud governance must not manufacture a private-content membership.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }
}
