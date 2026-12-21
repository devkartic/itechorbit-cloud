<?php

namespace Tests\Feature;

use App\Access\Catalog;
use App\Access\Presentation;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Models;
use App\Services\Access;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class ManagementInterfaceTest extends TestCase
{
    use RefreshDatabase;

    private Models\User $admin;

    private Models\User $owner;

    private Models\Organization $org;

    private Models\Chatbot $bot;

    private Models\KnowledgeSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->admin = Models\User::factory()->create();
        $this->admin->forceFill(['platform_role_id' => Models\PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->owner = Models\User::factory()->create();
        $this->org = Models\Organization::create(['name' => 'Management fixture']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        app(Purchases::class)->complimentary($this->admin, $this->org, Models\Plan::where('code', 'standard')->firstOrFail(), 'Management interface acceptance fixture');
        $website = $this->org->websites()->create(['name' => 'Fixture website', 'origin' => 'https://management.example.com']);
        $this->establishWebsiteClaim($website);
        $this->bot = $this->org->chatbots()->create(['website_id' => $website->id, 'name' => 'Fixture assistant', 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome']);
        $this->source = Models\KnowledgeSource::create(['organization_id' => $this->org->id, 'chatbot_id' => $this->bot->id, 'kind' => 'text', 'title' => 'Private fixture', 'body' => 'Private knowledge for this organization.', 'content_hash' => hash('sha256', 'fixture')]);
    }

    private function url(string $resource, bool $tenant = false): string
    {
        return 'http://cloud.localhost/'.($tenant ? 'organizations/'.$this->org->id : 'administration').'/manage/'.$resource;
    }

    public function test_sensitive_editors_confirm_password_before_editing_and_preserve_the_intended_url(): void
    {
        $url = $this->url('roles', true).'/create?return_to='.urlencode('/organizations/'.$this->org->id.'/manage/roles?search=Managed');
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0]);
        $this->get($url)->assertRedirect(route('password.confirm'))->assertSessionHas('url.intended', $url);
        $this->post(route('password.confirm'), ['password' => 'password'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Form')->where('back', '/organizations/'.$this->org->id.'/manage/roles?search=Managed'));
        $this->withSession(['auth.password_confirmed_at' => 0])->get($this->url('knowledge', true).'/create')->assertOk();
    }

    public function test_platform_lists_are_separate_paginated_pages(): void
    {
        $this->actingAs($this->admin);
        foreach (['organizations', 'users', 'roles', 'invitations', 'audit', 'registration', 'plans', 'purchases', 'subscriptions', 'grants', 'trials', 'overrides', 'promotions', 'usage', 'notifications'] as $resource) {
            $this->get($this->url($resource))->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Index')->where('resource', $resource)->where('rows.per_page', 25));
        }
    }

    public function test_customer_lists_and_private_details_are_scoped_to_the_organization(): void
    {
        $this->actingAs($this->owner);
        foreach (['users', 'roles', 'invitations', 'audit', 'purchases', 'subscriptions', 'usage', 'notifications', 'websites', 'chatbots', 'knowledge', 'conversations', 'keys', 'ownership', 'support'] as $resource) {
            $this->get($this->url($resource, true))->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Index')->where('organization.id', $this->org->id));
        }
        $this->get($this->url('knowledge', true).'/'.$this->source->id)->assertOk()->assertSee('Private knowledge for this organization.');
        $other = Models\Organization::create(['name' => 'Foreign organization']);
        $this->get('http://cloud.localhost/organizations/'.$other->id.'/manage/knowledge')->assertNotFound();
        $this->actingAs($this->admin)->get($this->url('knowledge', true))->assertForbidden();
        $this->get($this->url('knowledge'))->assertNotFound();
    }

    public function test_platform_create_and_edit_forms_use_existing_mutation_routes(): void
    {
        $this->actingAs($this->admin);
        foreach (['organizations', 'roles', 'invitations', 'registration', 'grants', 'overrides', 'promotions'] as $resource) {
            $this->get($this->url($resource).'/create')->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Form')->has('fields'));
        }
        foreach (['standard', 'business', 'pro'] as $code) {
            $plan = Models\Plan::where('code', $code)->firstOrFail();
            $this->get($this->url('plans').'/'.$plan->id.'/edit')->assertOk()->assertInertia(fn (Page $page) => $page
                ->where('title', 'Edit plan · '.$plan->name)
                ->where('context', [['label' => 'Product', 'value' => $plan->product->name], ['label' => 'Plan code', 'value' => $code]])
                ->where('backLabel', 'Back to plans')
                ->where('submitLabel', 'Publish updated terms')
                ->where('values.monthly_responses', $plan->limits['monthly_responses'])
                ->where('values.indexed_pages', $plan->limits['indexed_pages'])
                ->where('target', '/administration/commerce/plans/'.$plan->id)
                ->where('method', 'patch'));
        }
        $campaign = Models\TrialCampaign::firstOrFail();
        $this->get($this->url('trials').'/'.$campaign->id.'/edit')->assertOk();
        $role = Models\PlatformRole::create(['key' => 'analyst', 'name' => 'Analyst', 'rank' => 30]);
        $this->get($this->url('roles').'/'.$role->id.'/edit')->assertOk();
        $this->get($this->url('users').'/'.$this->owner->id.'/edit')->assertOk();
        $this->get($this->url('users').'/'.$this->admin->id.'/edit')->assertForbidden();
    }

    public function test_customer_forms_preserve_permissions_and_return_filter_context(): void
    {
        $this->actingAs($this->owner);
        foreach (['roles', 'invitations', 'websites', 'chatbots', 'knowledge', 'keys', 'ownership'] as $resource) {
            $this->get($this->url($resource, true).'/create')->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Form'));
        }
        $this->get($this->url('knowledge', true).'/upload')->assertOk()->assertInertia(fn (Page $page) => $page->where('target', '/organizations/'.$this->org->id.'/chatbots/{chatbot_id}/knowledge/pdf'));
        $back = '/organizations/'.$this->org->id.'/manage/knowledge?search=Private&per_page=50';
        $this->get($this->url('knowledge', true).'/'.$this->source->id.'/edit?return_to='.urlencode($back))->assertOk()->assertInertia(fn (Page $page) => $page->where('back', $back)->where('values.body', $this->source->body));
        $this->get($this->url('knowledge', true).'/create?return_to='.urlencode('https://foreign.example.test/'))->assertOk()->assertInertia(fn (Page $page) => $page->where('back', '/organizations/'.$this->org->id.'/manage/knowledge'));
        $this->get($this->url('support', true).'/create')->assertForbidden();
        $this->get($this->url('roles').'/create')->assertForbidden();
    }

    public function test_search_status_sorting_and_pagination_are_applied_by_the_server(): void
    {
        for ($i = 0; $i < 28; $i++) {
            Models\User::factory()->create(['name' => sprintf('Filtered member %02d', $i)]);
        }
        Models\User::factory()->unverified()->create(['name' => 'Filtered unverified']);
        $this->actingAs($this->admin)->get($this->url('users').'?search=Filtered&state=active&sort=name&direction=desc&per_page=25')
            ->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 28)->has('rows.data', 25)->where('rows.data.0.name', 'Filtered member 27')->where('filters.direction', 'desc')->where('filters.search', 'Filtered')->where('rows.last_page', 2));
        $this->get($this->url('users').'?search=Filtered&state=unverified')->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 1));
        $this->get($this->url('users').'?to='.now()->toDateString())->assertOk();
        $this->get($this->url('users').'?sort=password')->assertSessionHasErrors('sort');
        $this->get($this->url('users').'?per_page=1000')->assertSessionHasErrors('per_page');
        $this->get($this->url('users').'?from=2026-10-31&to=2026-10-01')->assertSessionHasErrors('to');
    }

    public function test_api_key_secrets_are_never_in_list_or_detail_props(): void
    {
        $key = $this->org->apiKeys()->create(['name' => 'Private key fixture', 'token_hash' => hash('sha256', 'never-render-this-hash'), 'scopes' => ['usage:read'], 'expires_at' => now()->addDay()]);
        $this->actingAs($this->owner)->get($this->url('keys', true))->assertOk()->assertDontSee($key->token_hash);
        $this->get($this->url('keys', true).'/'.$key->id)->assertOk()->assertDontSee($key->token_hash);
    }

    public function test_security_is_visible_and_core_menu_cannot_be_disabled(): void
    {
        $this->actingAs($this->admin)->get('http://cloud.localhost/settings/profile')->assertOk()->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => collect($items)->contains(fn ($item) => $item['key'] === 'security' && $item['href'] === '/settings/security')));
        $this->patch('http://cloud.localhost/administration/access/menus/security', ['label' => 'Security', 'position' => 60, 'enabled' => false])->assertSessionHasErrors('enabled');
    }

    public function test_navigation_matches_the_registered_list_permissions_and_administrator_context(): void
    {
        $this->actingAs($this->admin)->get($this->url('organizations'))->assertOk()->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => collect($items)->contains(fn ($item) => $item['key'] === 'organizations' && $item['href'] === '/administration/manage/organizations')));
        foreach (['platform.plans.manage' => ['plans', 'commerce'], 'platform.roles.manage' => ['roles', 'access']] as $permission => [$resource, $menu]) {
            $role = Models\PlatformRole::create(['key' => 'focused_'.$resource, 'name' => 'Focused manager', 'rank' => 30]);
            $role->permissions()->sync(Models\Permission::where('code', $permission)->pluck('id'));
            $this->admin->forceFill(['platform_role_id' => $role->id])->save();
            $this->admin->unsetRelation('platformRole');
            $this->get($this->url($resource))->assertOk()->assertInertia(fn (Page $page) => $page->where('navigation', fn ($items) => collect($items)->contains(fn ($item) => $item['key'] === $menu)));
        }
    }

    public function test_visible_actions_reuse_authorized_routes_with_explicit_presentation_metadata(): void
    {
        $role = $this->org->roles()->create(['key' => 'custom', 'name' => 'Custom role', 'rank' => 50]);
        $this->actingAs($this->owner)->get($this->url('roles', true).'?search=Custom')->assertOk()->assertInertia(fn (Page $page) => $page
            ->where('rows.data.0.actions.0.icon', 'eye')
            ->where('rows.data.0.actions.1.icon', 'pencil')
            ->where('rows.data.0.actions.3.label', 'Archive role')
            ->where('rows.data.0.actions.3.icon', 'archive')
            ->where('rows.data.0.actions.3.destructive', true)
            ->where('rows.data.0.actions.3.confirmation', true)
            ->where('rows.data.0.actions.3.url', '/organizations/'.$this->org->id.'/access/roles/'.$role->id.'/archive'));
        $this->get($this->url('users', true).'?search='.$this->owner->email)->assertOk()->assertInertia(fn (Page $page) => $page->has('rows.data.0.actions', 1));
        $viewer = Models\User::factory()->create();
        $viewerRole = $this->org->roles()->create(['key' => 'readonly', 'name' => 'Read only', 'rank' => 90]);
        $viewerRole->permissions()->sync(Models\Permission::whereIn('code', ['workspace.view', 'knowledge.view'])->pluck('id'));
        $this->org->users()->attach($viewer->id, ['role_id' => $viewerRole->id]);
        $this->actingAs($viewer)->get($this->url('knowledge', true))->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.data.0.actions', fn ($actions) => collect($actions)->every(fn ($action) => ! ($action['destructive'] ?? false))));
    }

    public function test_sidebar_label_migration_only_changes_recognized_defaults(): void
    {
        DB::table('workspace_menus')->where('key', 'overview')->update(['label' => 'Overview', 'position' => 17]);
        DB::table('workspace_menus')->where('key', 'administration')->update(['label' => 'Administration', 'enabled' => false]);
        $migration = require database_path('migrations/2026_10_31_000007_clarify_sidebar_destinations.php');
        $migration->up();
        $this->assertSame('Dashboard', DB::table('workspace_menus')->where('key', 'overview')->value('label'));
        $this->assertSame(17, (int) DB::table('workspace_menus')->where('key', 'overview')->value('position'));
        $this->assertSame('Platform summary', DB::table('workspace_menus')->where('key', 'administration')->value('label'));
        $this->assertFalse((bool) DB::table('workspace_menus')->where('key', 'administration')->value('enabled'));
        DB::table('workspace_menus')->where('key', 'overview')->update(['label' => 'My workspace']);
        DB::table('workspace_menus')->where('key', 'administration')->update(['label' => 'Control center']);
        $migration->up();
        $migration->down();
        $this->assertSame('My workspace', DB::table('workspace_menus')->where('key', 'overview')->value('label'));
        $this->assertSame('Control center', DB::table('workspace_menus')->where('key', 'administration')->value('label'));
    }

    public function test_security_follows_overview_and_access_links_share_one_spaced_group(): void
    {
        $items = app(Access::class)->navigation($this->admin);
        $keys = array_column($items, 'key');
        $this->assertSame('security', $keys[array_search('overview', $keys, true) + 1]);
        foreach (['users', 'access', 'invitations', 'audit', 'access-controls'] as $key) {
            $this->assertSame('Users & Access', collect($items)->firstWhere('key', $key)['section']);
        }
    }

    public function test_short_navigation_labels_preserve_customization_and_menu_settings(): void
    {
        $db = DB::table('workspace_menus');
        $this->assertSame('Registration', (clone $db)->where('key', 'registration')->value('label'));
        $this->assertSame('All organizations', (clone $db)->where('key', 'organizations')->value('label'));
        (clone $db)->where('key', 'registration')->update(['label' => 'Organization registration', 'position' => 7, 'enabled' => false]);
        (clone $db)->where('key', 'organizations')->update(['label' => 'My custom teams']);
        $migration = require database_path('migrations/2026_10_31_000002_shorten_organization_navigation.php');
        $migration->up();
        $this->assertSame('Registration', (clone $db)->where('key', 'registration')->value('label'));
        $this->assertSame('My custom teams', (clone $db)->where('key', 'organizations')->value('label'));
        $this->assertSame(7, (int) (clone $db)->where('key', 'registration')->value('position'));
        $this->assertFalse((bool) (clone $db)->where('key', 'registration')->value('enabled'));
    }

    public function test_access_pages_select_scoped_roles_and_protected_roles_are_read_only(): void
    {
        $this->actingAs($this->owner)->get($this->url('access', true))->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Access')->where('selected', null));
        $role = $this->org->roles()->where('key', 'owner')->firstOrFail();
        $this->get($this->url('access', true).'?role_id='.$role->id)->assertOk()->assertInertia(fn (Page $page) => $page->where('selected.id', $role->id)->where('editable', false)->where('readOnlyReason', 'Protected system roles are read-only.'));
        $other = Models\Organization::create(['name' => 'Foreign access fixture']);
        $this->get($this->url('access', true).'?role_id='.$other->roles()->firstOrFail()->id)->assertNotFound();
        $this->get($this->url('access', true).'?role_id=bad')->assertSessionHasErrors('role_id');
        $this->actingAs($this->admin)->get($this->url('access'))->assertOk()->assertInertia(fn (Page $page) => $page->component('management/Access'));
    }

    public function test_role_details_and_permissions_are_saved_independently(): void
    {
        $base = 'http://cloud.localhost/organizations/'.$this->org->id.'/access';
        $this->actingAs($this->owner)->post($base.'/role-details', ['key' => 'separate', 'name' => 'Separate role', 'rank' => 50, 'permissions' => ['knowledge.update']])->assertSessionHasNoErrors();
        $role = $this->org->roles()->where('key', 'separate')->firstOrFail();
        $this->assertSame(['workspace.view'], $role->permissions()->pluck('code')->all());
        $this->patch($base.'/roles/'.$role->id.'/permissions', ['permissions' => ['workspace.view', 'knowledge.view'], 'name' => 'Forged name', 'rank' => 1])->assertSessionHasNoErrors();
        $this->assertSame('Separate role', $role->fresh()->name);
        $this->assertSame(50, $role->fresh()->rank);
        $key = $this->org->apiKeys()->create(['name' => 'Metadata must not revoke', 'token_hash' => hash('sha256', 'metadata-key'), 'expires_at' => now()->addDay(), 'scopes' => ['usage:read']]);
        $this->patch($base.'/roles/'.$role->id.'/details', ['key' => 'separate', 'name' => 'Renamed role', 'rank' => 55, 'permissions' => [], 'delegable_permissions' => []])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['workspace.view', 'knowledge.view'], $role->permissions()->pluck('code')->all());
        $this->assertSame('Renamed role', $role->fresh()->name);
        $this->assertNull($key->fresh()->revoked_at);
        $this->get($this->url('roles', true).'/'.$role->id.'/edit')->assertOk()->assertInertia(fn (Page $page) => $page->where('fields', fn ($fields) => ! collect($fields)->contains(fn ($field) => $field['name'] === 'permissions')));
        $this->patch($base.'/roles/'.$role->id.'/permissions', ['permissions' => ['knowledge.view']])->assertSessionHasErrors('permissions');
    }

    public function test_access_writes_enforce_view_only_scope_and_archived_role_protection(): void
    {
        $role = $this->org->roles()->create(['key' => 'editable', 'name' => 'Editable', 'rank' => 50]);
        $role->permissions()->sync(Models\Permission::where('code', 'workspace.view')->pluck('id'));
        $viewerRole = $this->org->roles()->create(['key' => 'accessviewer', 'name' => 'Access viewer', 'rank' => 90]);
        $viewerRole->permissions()->sync(Models\Permission::whereIn('code', ['workspace.view', 'roles.view'])->pluck('id'));
        $viewer = Models\User::factory()->create();
        $this->org->users()->attach($viewer->id, ['role_id' => $viewerRole->id]);
        $url = 'http://cloud.localhost/organizations/'.$this->org->id.'/access/roles/'.$role->id.'/permissions';
        $this->actingAs($viewer)->get($this->url('access', true).'?role_id='.$role->id)->assertOk()->assertInertia(fn (Page $page) => $page->where('editable', false));
        $this->patch($url, ['permissions' => ['workspace.view', 'knowledge.view']])->assertForbidden();
        $role->forceFill(['archived_at' => now()])->save();
        $this->actingAs($this->owner)->patch($url, ['permissions' => ['workspace.view']])->assertForbidden();
        $ownerRole = $this->org->roles()->where('key', 'owner')->firstOrFail();
        $ownerUrl = 'http://cloud.localhost/organizations/'.$this->org->id.'/access/roles/'.$ownerRole->id.'/permissions';
        $this->patch($ownerUrl, ['permissions' => ['workspace.view']])->assertForbidden();
        $this->actingAs($this->admin)->get($this->url('access', true))->assertOk();
    }

    public function test_platform_permission_updates_preserve_details_and_delegation_subset(): void
    {
        $base = 'http://cloud.localhost/administration/access';
        $this->actingAs($this->admin)->post($base.'/role-details', ['key' => 'separate', 'name' => 'Separate platform role', 'rank' => 50])->assertSessionHasNoErrors();
        $role = Models\PlatformRole::where('key', 'separate')->firstOrFail();
        $this->assertCount(0, $role->permissions()->get());
        $url = $base.'/roles/'.$role->id.'/permissions';
        $this->patch($url, ['permissions' => ['platform.users.view'], 'delegable_permissions' => ['platform.users.view']])->assertSessionHasNoErrors();
        $this->patch($base.'/roles/'.$role->id.'/details', ['key' => 'separate', 'name' => 'Updated title', 'rank' => 60])->assertSessionHasNoErrors();
        $this->assertSame(['platform.users.view'], $role->delegablePermissions()->pluck('code')->all());
        $this->patch($url, ['permissions' => [], 'delegable_permissions' => ['platform.users.view']])->assertSessionHasErrors('delegable_permissions');
        $this->patch($url, ['permissions' => ['platform.access.manage']])->assertSessionHasErrors('permissions');
        $this->patch($url, ['permissions' => ['knowledge.view']])->assertSessionHasErrors('permissions');
        $role->forceFill(['archived_at' => now()])->save();
        $this->patch($url, ['permissions' => []])->assertForbidden();
    }

    public function test_access_view_is_available_before_password_confirmation_but_writes_are_protected(): void
    {
        $role = $this->org->roles()->create(['key' => 'confirmrole', 'name' => 'Confirm role', 'rank' => 50]);
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0]);
        $url = $this->url('access', true).'?role_id='.$role->id;
        $this->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->where('passwordConfirmed', false));
        $this->patch('http://cloud.localhost/organizations/'.$this->org->id.'/access/roles/'.$role->id.'/permissions', ['permissions' => ['workspace.view']])->assertRedirect(route('password.confirm'));
        $this->get($this->url('access', true).'/confirm?role_id='.$role->id)->assertRedirect(route('password.confirm'))->assertSessionHas('url.intended', $this->url('access', true).'/confirm?role_id='.$role->id);
    }

    public function test_role_details_redirects_preserve_only_safe_roles_list_context(): void
    {
        $base = 'http://cloud.localhost/organizations/'.$this->org->id.'/access/role-details';
        $back = '/organizations/'.$this->org->id.'/manage/roles?search=Safe';
        $this->actingAs($this->owner)->post($base.'?return_to='.urlencode($back), ['key' => 'safeback', 'name' => 'Safe role', 'rank' => 50])->assertRedirect($back)->assertSessionHas('status');
        $this->post($base.'?return_to='.urlencode('https://evil.example/'), ['key' => 'unsafeback', 'name' => 'Another role', 'rank' => 50])->assertRedirect('/organizations/'.$this->org->id.'/manage/roles');
        $this->post($base.'?return_to='.urlencode('//evil.example/organizations/'.$this->org->id.'/manage/roles'), ['key' => 'relativeback', 'name' => 'Relative role', 'rank' => 50])->assertRedirect('/organizations/'.$this->org->id.'/manage/roles');
    }

    public function test_separate_role_menu_migration_preserves_custom_access_settings(): void
    {
        DB::table('workspace_menus')->where('key', 'roles')->delete();
        DB::table('workspace_menus')->where('key', 'access')->update(['label' => 'Custom permissions', 'position' => 9, 'enabled' => false]);
        $migration = require database_path('migrations/2026_10_31_000003_separate_roles_and_access.php');
        $migration->up();
        $this->assertSame('Custom permissions', DB::table('workspace_menus')->where('key', 'access')->value('label'));
        $this->assertSame(9, (int) DB::table('workspace_menus')->where('key', 'roles')->value('position'));
        $this->assertFalse((bool) DB::table('workspace_menus')->where('key', 'roles')->value('enabled'));
    }

    public function test_role_lists_omit_descriptions_but_the_view_page_keeps_them(): void
    {
        $role = $this->org->roles()->create(['key' => 'description', 'name' => 'Description fixture', 'description' => 'Detailed responsibility explanation', 'rank' => 50]);
        $this->actingAs($this->owner)->get($this->url('roles', true).'?search=Description')->assertOk()->assertInertia(fn (Page $page) => $page->where('columns', fn ($columns) => ! collect($columns)->contains(fn ($column) => $column['key'] === 'description'))->missing('rows.data.0.description'));
        $this->get($this->url('roles', true).'/'.$role->id)->assertOk()->assertInertia(fn (Page $page) => $page->where('details', fn ($details) => collect($details)->contains(fn ($detail) => $detail['label'] === 'Description' && $detail['value'] === 'Detailed responsibility explanation')));
    }

    public function test_platform_controls_is_a_dedicated_page_with_scoped_capabilities(): void
    {
        $url = 'http://cloud.localhost/administration/manage/platform-controls';
        $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->component('management/PlatformControls')->where('canNavigation', true)->where('canRestrict', true)->where('tab', 'navigation')->where('menus.1.key', 'security')->where('menus.1.section', 'Workspace'));
        $this->get($url.'?tab=organization&organization_id='.$this->org->id)->assertOk()->assertInertia(fn (Page $page) => $page->where('selected.id', $this->org->id)->has('selected.permissions'));
        $this->get('http://cloud.localhost/administration/access?tab=settings')->assertRedirect('/administration/manage/platform-controls');
        $this->actingAs($this->owner)->get($url)->assertForbidden();
        $role = Models\PlatformRole::create(['key' => 'limits_only', 'name' => 'Limits only', 'rank' => 50]);
        $role->permissions()->sync(Models\Permission::where('code', 'platform.organizations.restrict')->pluck('id'));
        $this->admin->forceFill(['platform_role_id' => $role->id])->save();
        $this->admin->unsetRelation('platformRole');
        $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->where('tab', 'organization')->where('canNavigation', false)->where('menus', []));
        $this->get($url.'?tab=navigation')->assertForbidden();
        $this->patch('http://cloud.localhost/administration/access/menus/getting-started', ['label' => 'Forged', 'position' => 2, 'enabled' => true])->assertForbidden();
    }

    public function test_platform_controls_validate_selection_and_require_password_for_writes(): void
    {
        $url = 'http://cloud.localhost/administration/manage/platform-controls';
        $this->actingAs($this->admin)->get($url.'?tab=unknown')->assertSessionHasErrors('tab');
        $this->get($url.'?module=unknown')->assertSessionHasErrors('module');
        $this->get($url.'?organization_id=bad')->assertSessionHasErrors('organization_id');
        $this->withSession(['auth.password_confirmed_at' => 0])->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->where('passwordConfirmed', false));
        $this->patch('http://cloud.localhost/administration/access/menus/getting-started', ['label' => 'Getting started', 'position' => 60, 'enabled' => true])->assertRedirect(route('password.confirm'));
        $this->get($url.'/confirm?tab=organization&organization_id='.$this->org->id)->assertRedirect(route('password.confirm'));
    }

    public function test_permission_display_names_cover_every_feature_without_changing_codes(): void
    {
        $features = Presentation::features();
        foreach ([Catalog::platform(), Catalog::organization()] as $catalog) {
            $this->assertSame(array_keys($catalog), array_keys(Presentation::labels($catalog)));
            foreach (array_keys($catalog) as $code) {
                $group = substr($code, 0, strrpos($code, '.'));
                $this->assertArrayHasKey($group, $features);
                $this->assertNotEmpty($features[$group]['description']);
            }
        }
        $this->assertSame('API keys', $features['keys']['label']);
        $this->assertSame('Plan pricing & versions', $features['platform.plans']['label']);
    }

    public function test_sidebar_defaults_order_roles_before_access_and_preserve_operator_customizations(): void
    {
        $keys = array_column(app(Access::class)->navigation($this->admin), 'key');
        $this->assertLessThan(array_search('access', $keys, true), array_search('roles', $keys, true));
        $this->assertLessThan(array_search('access-controls', $keys, true), array_search('audit', $keys, true));
        DB::table('workspace_menus')->where('key', 'users')->update(['label' => 'Custom people', 'position' => 25, 'enabled' => false, 'updated_at' => now()->addSecond()]);
        $migration = require database_path('migrations/2026_10_31_000004_organize_sidebar_defaults.php');
        $migration->up();
        $custom = DB::table('workspace_menus')->where('key', 'users')->first();
        $this->assertSame('Custom people', $custom->label);
        $this->assertSame(25, (int) $custom->position);
        $this->assertFalse((bool) $custom->enabled);
        $this->actingAs($this->admin)->get($this->url('roles'))->assertOk()->assertInertia(fn (Page $page) => $page->where('navigation', function ($items) {
            $sections = collect($items)->pluck('section')->unique()->values()->all();

            return $sections === array_values(array_intersect(['Workspace', 'Platform', 'Organizations', 'Users & Access', 'Billing', 'Operations', 'Resources', 'Settings'], $sections));
        }));
    }

    public function test_approvals_queue_separates_submitted_payments_from_purchase_history(): void
    {
        $org = Models\Organization::create(['name' => 'Approval fixture']);
        $org->users()->attach($this->owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $plan = Models\Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);
        $service = app(Purchases::class);
        $purchase = $service->request($org, $this->owner, $plan, 'approval-fixture-0001');
        $this->actingAs($this->admin)->get($this->url('approvals'))->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 0));
        $service->submit($org, $this->owner, $purchase->id, 'bank', 'Approval fixture reference');
        $this->get($this->url('approvals'))->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 1)->where('rows.data.0.state', 'pending_verification')->where('rows.data.0.actions.1.label', 'Review payment'));
        $this->get($this->url('approvals').'/'.$purchase->id.'/edit')->assertOk()->assertInertia(fn (Page $page) => $page->where('target', '/administration/commerce/purchases/'.$purchase->id.'/review?return_to='.rawurlencode('/administration/manage/approvals')));
        $localList = $this->url('approvals');
        foreach (['//evil.example/administration/manage/approvals', '/\\evil.example/administration/manage/approvals'] as $unsafe) {
            $this->from($localList)->post('http://cloud.localhost/administration/commerce/purchases/'.$purchase->id.'/review?return_to='.urlencode($unsafe), ['decision' => 'under_review', 'reason' => 'Checking payment return path validation.'])->assertRedirect($localList);
        }
        $back = '/administration/manage/approvals?organization_id='.$org->id;
        $this->post('http://cloud.localhost/administration/commerce/purchases/'.$purchase->id.'/review?return_to='.urlencode($back), ['decision' => 'information_required', 'reason' => 'More evidence is needed for this payment.'])->assertRedirect($back);
        $this->get($this->url('approvals'))->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 0));
        $this->get($this->url('purchases'))->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 1)->where('rows.data.0.state', 'information_required'));
        $this->get($this->url('approvals').'/'.$purchase->id)->assertNotFound();
        $this->actingAs($this->owner)->get($this->url('approvals'))->assertForbidden();
        $this->get($this->url('approvals', true))->assertNotFound();
    }

    public function test_administration_links_match_their_child_page_permissions(): void
    {
        $role = Models\PlatformRole::create(['key' => 'subs_only', 'name' => 'Subscriptions only', 'rank' => 50]);
        $role->permissions()->sync(Models\Permission::whereIn('code', ['platform.view', 'platform.subscriptions.manage'])->pluck('id'));
        $this->admin->forceFill(['platform_role_id' => $role->id])->save();
        $this->admin->unsetRelation('platformRole');
        $this->actingAs($this->admin)->get('http://cloud.localhost/administration')->assertOk()->assertInertia(fn (Page $page) => $page->where('canActivateSubscriptions', true)->where('canReviewPayments', false)->where('canManagePlan', false));
    }

    public function test_expired_subscriptions_and_grants_filter_by_effective_expiry(): void
    {
        $subscription = $this->org->subscriptions()->firstOrFail();
        $this->travelTo($subscription->period_end->addSecond());
        foreach (['subscriptions', 'grants'] as $resource) {
            $this->actingAs($this->admin)->get($this->url($resource).'?state=expired')->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 1)->where('rows.data.0.state', 'expired'));
            $this->get($this->url($resource).'?state=active')->assertOk()->assertInertia(fn (Page $page) => $page->where('rows.total', 0));
        }
    }

    public function test_conversation_lists_keep_full_answers_on_the_view_page(): void
    {
        $reservation = app(UsageLedger::class)->reserve($this->org, 'conversation-list-summary', 'question', $this->bot->website_id);
        $answer = str_repeat('A complete answer with useful website information. ', 40);
        $completion = Models\ChatCompletion::create(['organization_id' => $this->org->id, 'chatbot_id' => $this->bot->id, 'reservation_id' => $reservation->id, 'status' => 'completed', 'question' => 'What services are available?', 'response' => ['choices' => [['message' => ['content' => $answer]]]], 'history_enabled' => true]);
        $url = $this->url('conversations', true);
        $this->actingAs($this->owner)->get($url)->assertInertia(fn (Page $page) => $page->missing('rows.data.0.response')->where('columns', fn ($columns) => ! collect($columns)->contains(fn ($column) => $column['key'] === 'response')));
        $this->get($url.'/'.$completion->id)->assertInertia(fn (Page $page) => $page->where('details', fn ($details) => collect($details)->contains(fn ($detail) => $detail['label'] === 'Answer' && $detail['value'] === $answer)));
    }
}
