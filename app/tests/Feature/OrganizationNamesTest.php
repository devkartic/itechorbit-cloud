<?php

namespace Tests\Feature;

use App\Domain\Organizations\Onboarding;
use App\Domain\Organizations\OrganizationNames;
use App\Domain\Organizations\Ownership;
use App\Models;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrganizationNamesTest extends TestCase
{
    use RefreshDatabase;

    private Models\User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        Notification::fake();
        $this->owner = Models\User::factory()->create();
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function business(Models\User $owner, string $name): Models\Organization
    {
        return app(Onboarding::class)->create($owner, $name);
    }

    private function admin(): Models\User
    {
        return Models\User::factory()->create(['platform_role_id' => Models\PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
    }

    /** @return array<string,array{string}> */
    public static function duplicateNames(): array
    {
        return ['exact' => ['Acme Ltd'], 'case' => ['ACME LTD'], 'leading/trailing' => ['  Acme Ltd  '], 'repeated spaces' => ['Acme   Ltd'], 'unicode spaces' => ["Acme\u{00A0}Ltd"]];
    }

    #[DataProvider('duplicateNames')]
    public function test_creation_rejects_normalized_duplicates_without_related_writes(string $name): void
    {
        $this->business($this->owner, 'Acme Ltd');
        $tables = ['organizations', 'organization_user', 'organization_roles', 'audit_events', 'organization_products'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
        $this->postJson('http://cloud.localhost/organizations', ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame($before, collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all());
    }

    public function test_names_are_normalized_for_display_and_unicode_case_matching(): void
    {
        $org = $this->business($this->owner, '  Straße   Team  ');
        $this->assertSame('Straße Team', $org->name);
        $this->postJson('http://cloud.localhost/organizations', ['name' => 'STRASSE TEAM'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Models\Organization::count());
    }

    public function test_unicode_equivalent_names_cannot_create_duplicate_organizations(): void
    {
        $this->business($this->owner, "Caf\u{00E9} Team");
        $this->postJson('http://cloud.localhost/organizations', ['name' => "CAFE\u{0301} TEAM"])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Models\Organization::count());
    }

    public function test_different_owners_and_non_owner_members_can_use_the_same_name(): void
    {
        $org = $this->business($this->owner, 'Shared business name');
        $other = Models\User::factory()->create();
        $org->users()->attach($other->id, ['role_id' => $org->roles()->where('key', 'member')->value('id')]);
        $second = $this->business($other, 'Shared business name');
        $this->assertNotSame($org->id, $second->id);
        $this->assertSame([], app(OrganizationNames::class)->duplicates());
    }

    public function test_inactive_organizations_and_owner_memberships_still_reserve_names(): void
    {
        $org = $this->business($this->owner, 'Reserved name');
        $org->update(['is_active' => false]);
        $org->users()->updateExistingPivot($this->owner->id, ['is_active' => false]);
        $this->postJson('http://cloud.localhost/organizations', ['name' => 'reserved name'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Models\Organization::count());
    }

    public function test_name_changes_check_the_organizations_owner_even_when_a_staff_member_edits(): void
    {
        $org = $this->business($this->owner, 'Original business');
        $this->business($this->owner, 'Reserved name');
        $staff = Models\User::factory()->create();
        $role = $org->roles()->create(['key' => 'editor', 'name' => 'Organization editor', 'rank' => 30]);
        $role->permissions()->sync(Models\Permission::whereIn('code', ['workspace.view', 'organization.update'])->pluck('id'));
        $org->users()->attach($staff->id, ['role_id' => $role->id]);
        $this->actingAs($staff)->patchJson('http://cloud.localhost/organizations/'.$org->id.'/settings', ['name' => 'RESERVED NAME'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('Original business', $org->fresh()->name);
        $this->actingAs($this->owner)->patch('http://cloud.localhost/organizations/'.$org->id.'/settings', ['name' => ' Original   business '])->assertSessionHasNoErrors();
        $this->assertSame('Original business', $org->fresh()->name);
    }

    public function test_draft_updates_use_the_same_owner_name_rule(): void
    {
        $org = $this->business($this->owner, 'Legacy draft');
        $this->business($this->owner, 'Reserved name');
        $org->forceFill(['onboarding_status' => 'draft'])->save();
        $this->patchJson('http://cloud.localhost/organizations/'.$org->id.'/draft', ['name' => 'Reserved name'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('Legacy draft', $org->fresh()->name);
    }

    public function test_transfer_cannot_create_duplicates_for_recipient_and_preserves_existing_ownership(): void
    {
        $org = $this->business($this->owner, 'Acme');
        $recipient = Models\User::factory()->create();
        $org->users()->attach($recipient->id, ['role_id' => $org->roles()->where('key', 'member')->value('id')]);
        $this->business($recipient, 'ACME');
        $transfer = app(Ownership::class)->initiate($org, $this->owner, $recipient);
        $before = DB::table('audit_events')->count();
        $this->actingAs($recipient)->postJson('http://cloud.localhost/organizations/'.$org->id.'/ownership/'.$transfer->id, ['accept' => true])->assertUnprocessable()->assertJsonValidationErrors('transfer');
        $this->assertSame('pending', $transfer->fresh()->state);
        $this->assertTrue(app(Ownership::class)->owner($org, $this->owner));
        $this->assertFalse(app(Ownership::class)->owner($org, $recipient));
        $this->assertSame($before, DB::table('audit_events')->count());
    }

    public function test_transferred_organizations_use_the_current_owner_rather_than_original_creator(): void
    {
        $org = $this->business($this->owner, 'Transferred business');
        $this->business($this->owner, 'Original owners reserved name');
        $recipient = Models\User::factory()->create();
        $org->users()->attach($recipient->id, ['role_id' => $org->roles()->where('key', 'member')->value('id')]);
        $this->business($recipient, 'Current owners reserved name');
        $transfer = app(Ownership::class)->initiate($org, $this->owner, $recipient);
        app(Ownership::class)->decide($org, $recipient, $transfer->id, true);
        $this->actingAs($recipient)->patchJson('http://cloud.localhost/organizations/'.$org->id.'/settings', ['name' => 'Current owners reserved name'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patch('http://cloud.localhost/organizations/'.$org->id.'/settings', ['name' => 'Original owners reserved name'])->assertSessionHasNoErrors();
        $this->assertSame('Original owners reserved name', $org->fresh()->name);
        $this->assertEquals($this->owner->id, $org->onboarding_user_id);
    }

    public function test_initial_owner_invitation_conflict_leaves_invitation_and_memberships_unchanged(): void
    {
        $this->business($this->owner, 'Reserved company');
        $pending = Models\Organization::create(['name' => 'RESERVED company']);
        $admin = $this->admin();
        $token = str_repeat('a', 64);
        $invite = Models\AccessInvitation::create(['email' => $this->owner->email, 'organization_id' => $pending->id, 'organization_role_id' => $pending->roles()->where('key', 'owner')->value('id'), 'invited_by' => $admin->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        $registration = Models\OrganizationRegistrationRequest::create(['organization_id' => $pending->id, 'access_invitation_id' => $invite->id, 'created_by' => $admin->id, 'state' => 'owner_invited']);
        $this->postJson('http://cloud.localhost/invitations/accept', ['token' => $token])->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->assertNull($invite->fresh()->accepted_at);
        $this->assertSame('owner_invited', $registration->fresh()->state);
        $this->assertSame(0, $pending->memberships()->count());
        $this->assertSame(2, Models\Organization::count());
    }

    public function test_admin_registration_rejects_existing_owner_conflict_before_creating_records(): void
    {
        $this->business($this->owner, 'Reserved company');
        $this->actingAs($this->admin())->postJson('http://cloud.localhost/administration/registration-requests', ['name' => 'reserved COMPANY', 'contact_email' => $this->owner->email])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Models\Organization::count());
        $this->assertDatabaseCount('access_invitations', 0);
        $this->assertDatabaseCount('organization_registration_requests', 0);
    }

    public function test_legacy_duplicates_are_reported_without_changes_and_unchanged_names_remain_valid(): void
    {
        $first = $this->business($this->owner, 'Existing company');
        $second = Models\Organization::create(['name' => 'EXISTING COMPANY']);
        $second->users()->attach($this->owner->id, ['role_id' => $second->roles()->where('key', 'owner')->value('id')]);
        $before = $second->fresh()->getAttributes();
        $this->artisan('cloud:check-organization-names')->expectsOutputToContain('1 duplicate name group(s)')->assertFailed();
        $this->assertSame($before, $second->fresh()->getAttributes());
        $this->assertSame(2, Models\Organization::count());
        $this->patch('http://cloud.localhost/organizations/'.$first->id.'/settings', ['name' => 'Existing company'])->assertSessionHasNoErrors();
        $this->patch('http://cloud.localhost/organizations/'.$second->id.'/settings', ['name' => 'Distinct company'])->assertSessionHasNoErrors();
        $this->artisan('cloud:check-organization-names')->expectsOutputToContain('No duplicate organization names per owner')->assertSuccessful();
    }
}
