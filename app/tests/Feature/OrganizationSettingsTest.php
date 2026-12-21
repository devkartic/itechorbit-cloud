<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class OrganizationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->org = Organization::create(['name' => 'Original organization']);
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        foreach (['owner' => $this->owner, 'member' => $this->member] as $role => $user) {
            $this->org->users()->attach($user->id, ['role_id' => $this->org->roles()->where('key', $role)->value('id')]);
        }
    }

    public function test_owner_edits_only_name_and_updated_name_reaches_workspace_navigation(): void
    {
        $url = '/organizations/'.$this->org->id.'/settings';
        $this->actingAs($this->owner)->get($url)->assertInertia(fn (Page $page) => $page->component('OrganizationSettings')->where('canUpdate', true));
        $this->patch($url, ['name' => 'Updated organization', 'is_active' => false, 'onboarding_status' => 'draft', 'contact_email' => 'attacker@example.com'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('organizations', ['id' => $this->org->id, 'name' => 'Updated organization', 'is_active' => true, 'onboarding_status' => 'ready']);
        $this->assertDatabaseMissing('organizations', ['id' => $this->org->id, 'contact_email' => 'attacker@example.com']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $this->org->id, 'action' => 'organization.details.updated', 'actor_id' => $this->owner->id]);
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('organization.name', 'Updated organization')->where('navigation', fn ($items) => collect($items)->contains(fn ($item) => $item['key'] === 'organization-details')));
        $this->get('/manage/organizations')->assertInertia(fn (Page $page) => $page->where('rows.data.0.name', 'Updated organization')->where('rows.data.0.actions', fn ($actions) => collect($actions)->contains(fn ($action) => $action['label'] === 'Edit')));
    }

    public function test_member_can_read_but_cannot_edit_without_explicit_permission(): void
    {
        $url = '/organizations/'.$this->org->id.'/settings';
        $this->actingAs($this->member)->get($url)->assertInertia(fn (Page $page) => $page->where('canUpdate', false));
        $this->patch($url, ['name' => 'Denied'])->assertForbidden();
        $role = $this->org->roles()->create(['key' => 'details', 'name' => 'Organization editor', 'rank' => 30]);
        $role->permissions()->sync(Permission::whereIn('code', ['workspace.view', 'organization.update'])->pluck('id'));
        $this->org->users()->updateExistingPivot($this->member->id, ['role_id' => $role->id]);
        $this->patch($url, ['name' => 'Authorized editor'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Authorized editor', $this->org->fresh()->name);
    }

    public function test_other_organization_and_revoked_members_cannot_access_details(): void
    {
        $url = '/organizations/'.$this->org->id.'/settings';
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->patch($url, ['name' => 'Foreign change'])->assertNotFound();
        $this->org->users()->updateExistingPivot($this->owner->id, ['is_active' => false]);
        $this->actingAs($this->owner)->patch($url, ['name' => 'Revoked change'])->assertForbidden();
        $this->assertSame('Original organization', $this->org->fresh()->name);
    }

    public function test_name_validation_preserves_original_details(): void
    {
        $url = '/organizations/'.$this->org->id.'/settings';
        foreach (['', str_repeat('x', 101)] as $name) {
            $this->actingAs($this->owner)->patch($url, ['name' => $name])->assertSessionHasErrors('name');
        }
        $this->assertSame('Original organization', $this->org->fresh()->name);
    }
}
