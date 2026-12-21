<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\Website;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteNamesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $this->org = Organization::create(['name' => 'Website names fixture']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->actingAs($this->owner);
    }

    private function url(?Website $site = null): string
    {
        return 'http://cloud.localhost/organizations/'.$this->org->id.'/websites'.($site ? '/'.$site->id.'/settings' : '');
    }

    /** @return array<string,array{string}> */
    public static function duplicateNames(): array
    {
        return ['exact' => ['Main Site'], 'case' => ['MAIN SITE'], 'spaces' => [' Main   Site '], 'unicode spaces' => ["Main\u{00A0}Site"]];
    }

    #[DataProvider('duplicateNames')]
    public function test_creation_blocks_duplicate_names_for_different_domains(string $name): void
    {
        $this->org->websites()->create(['name' => 'Main Site', 'origin' => 'https://first.example.com']);
        $this->postJson($this->url(), ['name' => $name, 'origin' => 'https://second.example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, $this->org->websites()->count());
    }

    public function test_duplicate_domain_variants_are_rejected_even_with_different_names(): void
    {
        $this->postJson($this->url(), ['name' => 'Main Site', 'origin' => 'https://EXAMPLE.com:443/'])->assertRedirect();
        $this->postJson($this->url(), ['name' => 'Different name', 'origin' => 'https://example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('origin');
        $this->assertDatabaseHas('websites', ['organization_id' => $this->org->id, 'origin' => 'https://example.com']);
        $this->assertSame(1, $this->org->websites()->count());
    }

    public function test_rename_rejects_reserved_name_without_changing_settings(): void
    {
        $this->org->websites()->create(['name' => 'Main Site', 'origin' => 'https://first.example.com']);
        $site = $this->org->websites()->create(['name' => 'Other Site', 'origin' => 'https://second.example.com']);
        $this->patchJson($this->url($site), ['name' => ' MAIN site ', 'excluded_paths' => ['/private']])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('Other Site', $site->fresh()->name);
        $this->assertNull($site->fresh()->excluded_paths);
        $this->patchJson($this->url($site), ['name' => ' Other   Site ', 'excluded_paths' => []])->assertRedirect();
        $this->assertSame('Other Site', $site->fresh()->name);
    }

    public function test_names_and_domains_can_be_shared_by_different_organizations(): void
    {
        $this->org->websites()->create(['name' => 'Main Site', 'origin' => 'https://example.com']);
        $other = Organization::create(['name' => 'Other organization']);
        $other->users()->attach($this->owner->id, ['role_id' => $other->roles()->where('key', 'owner')->value('id')]);
        $url = 'http://cloud.localhost/organizations/'.$other->id.'/websites';
        $this->postJson($url, ['name' => 'Main Site', 'origin' => 'https://example.com'])->assertRedirect();
        $this->assertSame(2, Website::where('origin', 'https://example.com')->count());
    }

    public function test_unicode_equivalent_names_and_blank_names_are_rejected(): void
    {
        $this->org->websites()->create(['name' => "Caf\u{00E9} Site", 'origin' => 'https://first.example.com']);
        $this->postJson($this->url(), ['name' => "CAFE\u{0301} SITE", 'origin' => 'https://second.example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($this->url(), ['name' => "\u{00A0}", 'origin' => 'https://second.example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, $this->org->websites()->count());
    }

    public function test_existing_duplicates_can_be_reported_and_renamed_without_deletion(): void
    {
        $first = $this->org->websites()->create(['name' => 'Main Site', 'origin' => 'https://first.example.com']);
        $second = $this->org->websites()->create(['name' => ' MAIN SITE ', 'origin' => 'https://second.example.com']);
        $this->artisan('cloud:check-website-names')->expectsOutputToContain('1 duplicate website name group(s)')->assertFailed();
        $this->patchJson($this->url($first), ['name' => 'Main Site', 'excluded_paths' => []])->assertRedirect();
        $this->patchJson($this->url($second), ['name' => 'Another Site', 'excluded_paths' => []])->assertRedirect();
        $this->artisan('cloud:check-website-names')->expectsOutputToContain('No duplicate website names per organization')->assertSuccessful();
        $this->assertSame(2, $this->org->websites()->count());
    }
}
