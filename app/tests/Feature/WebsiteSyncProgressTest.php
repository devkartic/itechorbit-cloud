<?php

namespace Tests\Feature;

use App\AI\Crawling\WebsiteSyncProgress;
use App\AI\Ingestion\IndexIdentity;
use App\Domain\Purchases\Purchases;
use App\Models\Chatbot;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteSync;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class WebsiteSyncProgressTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private Website $site;

    private Chatbot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        config(['ai.enabled' => true, 'ai.embedding_model' => 'fixture:v1', 'ai.embedding_dimensions' => 3, 'ai.collection' => 'sync_fixture', 'ai.qdrant_key' => 'fixture-only', 'ai.chat_model' => 'fixture-chat']);
        $this->owner = User::factory()->create();
        $this->org = Organization::create(['name' => 'Progress owner']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->site = $this->org->websites()->create(['name' => 'Progress website', 'origin' => 'https://progress.example.com']);
        $this->establishWebsiteClaim($this->site);
        $this->bot = $this->org->chatbots()->create(['website_id' => $this->site->id, 'name' => 'Progress assistant', 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome']);
        $admin = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        app(Purchases::class)->complimentary($admin, $this->org, Plan::where('code', 'standard')->firstOrFail(), 'Progress fixture access', $this->site->id);
    }

    private function sync(string $status = 'completed', array $visited = ['/'], array $frontier = []): WebsiteSync
    {
        return WebsiteSync::create(['organization_id' => $this->org->id, 'chatbot_id' => $this->bot->id, 'status' => $status, 'visited' => array_map(fn ($path) => $this->site->origin.$path, $visited), 'frontier' => array_map(fn ($path) => $this->site->origin.$path, $frontier), 'pages' => count($visited)]);
    }

    private function source(string $status = 'ready', string $path = '/help'): KnowledgeSource
    {
        $hash = hash('sha256', $path);
        $source = KnowledgeSource::create(['organization_id' => $this->org->id, 'chatbot_id' => $this->bot->id, 'kind' => 'website', 'title' => 'Help', 'body' => 'Private reference content', 'canonical_url' => $this->site->origin.$path, 'url_hash' => hash('sha256', $path), 'content_hash' => $hash]);
        $identity = IndexIdentity::configured();
        $revision = KnowledgeRevision::create(['organization_id' => $this->org->id, 'chatbot_id' => $this->bot->id, 'source_id' => $source->id, 'title' => 'Help', 'content_hash' => $hash, 'fingerprint' => $identity->fingerprint($hash), 'embedding_model' => $identity->model, 'dimensions' => $identity->dimensions, 'collection' => $identity->collection, 'status' => $status]);
        if ($status === 'ready') {
            $source->update(['active_revision_id' => $revision->id]);
        }

        return $source;
    }

    public function test_not_started_and_unknown_discovery_do_not_claim_completion(): void
    {
        $progress = app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot);
        $this->assertSame('not_started', $progress['state']);
        $this->assertSame(0, $progress['percent']);
        $this->assertFalse($progress['poll']);
        $this->sync('queued', [], []);
        $progress = app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot);
        $this->assertNull($progress['percent']);
        $this->assertTrue($progress['poll']);
    }

    public function test_active_crawl_reports_checked_urls_and_deduplicated_discovery(): void
    {
        $this->sync('crawling', ['/', '/help'], ['/help', '/contact', '/about']);
        $this->source('pending');
        $progress = app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot);
        $this->assertSame(2, $progress['checked']);
        $this->assertSame(4, $progress['discovered']);
        $this->assertSame(50, $progress['crawl_percent']);
        $this->assertSame(25, $progress['percent']);
        $this->assertTrue($progress['poll']);
    }

    public function test_crawl_completion_waits_for_current_indexing_before_one_hundred_percent(): void
    {
        $this->sync();
        $this->source('ready');
        $pending = $this->source('pending', '/contact');
        $service = app(WebsiteSyncProgress::class);
        $progress = $service->inspect($this->org, $this->bot);
        $this->assertSame('indexing', $progress['state']);
        $this->assertSame(75, $progress['percent']);
        $this->assertSame(1, $progress['index']['pending']);
        $revision = KnowledgeRevision::where('source_id', $pending->id)->firstOrFail();
        $revision->update(['status' => 'ready']);
        $pending->update(['active_revision_id' => $revision->id]);
        $progress = $service->inspect($this->org, $this->bot);
        $this->assertSame('completed', $progress['state']);
        $this->assertSame(100, $progress['percent']);
        $this->assertFalse($progress['poll']);
    }

    public function test_old_ready_revision_does_not_hide_new_pending_content(): void
    {
        $this->sync();
        $source = $this->source('ready');
        $source->update(['content_hash' => hash('sha256', 'new content')]);
        $identity = IndexIdentity::configured();
        KnowledgeRevision::create(['organization_id' => $this->org->id, 'chatbot_id' => $this->bot->id, 'source_id' => $source->id, 'title' => 'New content', 'content_hash' => $source->content_hash, 'fingerprint' => $identity->fingerprint($source->content_hash), 'embedding_model' => $identity->model, 'dimensions' => $identity->dimensions, 'collection' => $identity->collection, 'status' => 'pending']);
        $progress = app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot);
        $this->assertSame(0, $progress['index']['ready']);
        $this->assertSame(1, $progress['index']['pending']);
        $this->assertSame('indexing', $progress['state']);
    }

    public function test_failures_and_page_limit_stop_never_show_complete(): void
    {
        $sync = $this->sync('partial', ['/'], ['/more']);
        $this->source('ready');
        $progress = app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot);
        $this->assertSame('limited', $progress['state']);
        $this->assertSame(50, $progress['crawl_percent']);
        $this->assertSame(75, $progress['percent']);
        $this->assertLessThan(100, $progress['percent']);
        $this->assertFalse($progress['poll']);
        $this->actingAs($this->owner)->get('/organizations/'.$this->org->id.'/products/ai-assistant?product_website='.$this->site->id)
            ->assertInertia(fn (Page $page) => $page->component('ProductWorkspace')->where('syncProgress.state', 'limited')->where('syncProgress.checked', 1)->where('syncProgress.discovered', 2)->where('syncProgress.index.ready', 1));
        $sync->update(['status' => 'failed']);
        $this->assertSame('failed', app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot)['state']);
        $sync->update(['status' => 'completed']);
        KnowledgeRevision::where('chatbot_id', $this->bot->id)->update(['status' => 'failed']);
        $this->assertSame('index_failed', app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot)['state']);
    }

    public function test_missing_index_is_actionable_and_does_not_poll_forever(): void
    {
        $this->sync();
        $source = $this->source();
        $source->update(['content_hash' => hash('sha256', 'not queued')]);
        $progress = app(WebsiteSyncProgress::class)->inspect($this->org, $this->bot);
        $this->assertSame('needs_indexing', $progress['state']);
        $this->assertFalse($progress['poll']);
    }

    public function test_progress_is_private_and_cannot_cross_organization_or_website(): void
    {
        $this->sync();
        $this->source();
        $other = $this->org->websites()->create(['name' => 'Other website', 'origin' => 'https://other.example.com']);
        $bot = $this->org->chatbots()->create(['website_id' => $other->id, 'name' => 'Other assistant', 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Hi']);
        $this->assertSame(0, app(WebsiteSyncProgress::class)->inspect($this->org, $bot)['index']['total']);
        $member = User::factory()->create();
        $this->org->users()->attach($member->id, ['role_id' => $this->org->roles()->where('key', 'member')->value('id')]);
        $role = $this->org->roles()->where('key', 'member')->firstOrFail();
        $role->permissions()->detach(Permission::where('code', 'knowledge.view')->value('id'));
        $url = '/organizations/'.$this->org->id.'/chatbots/'.$this->bot->id;
        $this->actingAs($member)->get($url)->assertInertia(fn (Page $page) => $page->where('syncProgress', null));
        $this->get('/organizations/'.$this->org->id.'/products/ai-assistant?product_website='.$this->site->id)->assertInertia(fn (Page $page) => $page->where('syncProgress', null));
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    }
}
