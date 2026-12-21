<?php

namespace Tests\Feature;

use App\AI\Crawling\WebsiteCrawlPolicy;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\User;
use App\Models\Website;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class WebsiteCrawlControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_policy_has_no_google_requirement_and_blocks_private_encoded_and_owner_paths(): void
    {
        $site = new Website(['origin' => 'https://example.com', 'excluded_paths' => ['/internal']]);
        $policy = new WebsiteCrawlPolicy;
        foreach (['/', '/services', '/accounting-services', '/internal-tools'] as $path) {
            $this->assertTrue($policy->allows($site, 'https://example.com'.$path), $path);
        }
        foreach (['/account', '/en/ADMIN/users', '/%61ccount/profile', '/internal', '/internal/team', '/checkout'] as $path) {
            $this->assertFalse($policy->allows($site, 'https://example.com'.$path), $path);
        }
        $this->assertFalse($policy->allows($site, 'https://other.example.com/services'));
    }

    public function test_owner_can_edit_name_and_rules_but_other_users_cannot(): void
    {
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $org = Organization::create(['name' => 'Owner organization']);
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        $site = $org->websites()->create(['name' => 'example.com', 'origin' => 'https://example.com']);
        $bot = $org->chatbots()->create(['name' => 'Old AI Assistant', 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Hello']);
        $source = KnowledgeSource::create(['organization_id' => $org->id, 'chatbot_id' => $bot->id, 'kind' => 'website', 'title' => 'Internal', 'canonical_url' => 'https://example.com/internal', 'url_hash' => hash('sha256', 'https://example.com/internal'), 'body' => 'Internal content', 'content_hash' => hash('sha256', 'Internal content')]);
        $revision = KnowledgeRevision::create(['organization_id' => $org->id, 'chatbot_id' => $bot->id, 'source_id' => $source->id, 'title' => 'Internal', 'content_hash' => $source->content_hash, 'fingerprint' => hash('sha256', 'revision'), 'embedding_model' => 'fixture:v1', 'dimensions' => 3, 'collection' => 'fixture', 'status' => 'ready']);
        $pending = KnowledgeRevision::create(['organization_id' => $org->id, 'chatbot_id' => $bot->id, 'source_id' => $source->id, 'title' => 'Internal', 'content_hash' => $source->content_hash, 'fingerprint' => hash('sha256', 'pending'), 'embedding_model' => 'fixture:v1', 'dimensions' => 3, 'collection' => 'fixture', 'status' => 'indexing', 'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinutes(5)]);
        $source->update(['active_revision_id' => $revision->id]);
        $url = '/organizations/'.$org->id.'/websites/'.$site->id.'/settings';
        $this->actingAs($outsider)->patch($url, ['name' => 'Denied', 'excluded_paths' => []])->assertNotFound();
        $this->actingAs($owner)->get($url)->assertInertia(fn (Page $page) => $page->component('WebsiteSettings'));
        $this->patch($url, ['name' => 'Example', 'excluded_paths' => []])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($revision->id, $source->fresh()->active_revision_id);
        $this->assertSame('Example AI Assistant', $bot->fresh()->displayName());
        $this->assertSame('https://example.com', $site->fresh()->origin);
        $this->patch($url, ['name' => 'Example', 'excluded_paths' => ['/internal']])->assertSessionHasNoErrors();
        $this->assertSame('obsolete', $pending->fresh()->status);
        $this->assertNull($pending->fresh()->lease_token);
        $this->assertFalse($source->fresh()->enabled);
        $this->assertNull($source->fresh()->active_revision_id);
        foreach (['https://evil.test', '//evil.test', '/a?token=x', '/a#fragment', '/../secret'] as $path) {
            $this->patch($url, ['name' => 'Example', 'excluded_paths' => [$path]])->assertSessionHasErrors('excluded_paths');
        }
    }
}
