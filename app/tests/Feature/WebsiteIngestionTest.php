<?php

namespace Tests\Feature;

use App\AI\Crawling\FetchedPage;
use App\AI\Crawling\OwnershipFetcher;
use App\AI\Crawling\PublicFetcher;
use App\AI\Crawling\WebsiteCrawler;
use App\AI\Crawling\WebsiteOwnership;
use App\AI\Crawling\WebsiteSyncProgress;
use App\AI\Crawling\WebsiteSyncScheduler;
use App\Domain\Websites\WebsiteClaims;
use App\Domain\Websites\WebsiteClaimTransfers;
use App\Jobs\CrawlWebsite;
use App\Models\Chatbot;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteSync;
use App\Services\Subscriptions;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteIngestionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $tenant;

    private User $owner;

    private Website $website;

    private Chatbot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'cloud_admin')->firstOrFail()->id])->save();
        $this->tenant = Organization::create(['name' => 'Crawl tenant']);
        $this->tenant->users()->attach($this->owner->id, ['role_id' => $this->tenant->roles()->where('key', 'owner')->firstOrFail()->id]);
        Plan::firstOrFail()->update(['price_minor' => 1, 'currency' => 'USD']);
        app(Subscriptions::class)->request($this->tenant, $this->owner);
        $this->grantComplimentaryAccess($this->tenant);
        $this->website = $this->tenant->websites()->create(['name' => 'Example site', 'origin' => 'https://example.com']);
        $this->website->forceFill(['verification_token' => str_repeat('a', 64), 'verification_challenge_expires_at' => now()->addHours(48)])->save();
        $this->bot = $this->tenant->chatbots()->create(['name' => 'Assistant', 'website_id' => $this->website->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome']);
        config(['ai.crawling_enabled' => true, 'ai.enabled' => false, 'queue.default' => 'database']);
        Bus::fake([CrawlWebsite::class]);
    }

    private function base(): string
    {
        return 'http://cloud.localhost/organizations/'.$this->tenant->id;
    }

    private function ownershipProof(bool $verified = true): void
    {
        $fetcher = $this->createStub(OwnershipFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(fn (string $origin, string $url): FetchedPage => new FetchedPage(
            $verified && str_ends_with($url, '/itechorbit-verification-'.str_repeat('a', 64).'.txt') ? 200 : 404,
            $url, ['content-type' => 'text/plain'], $verified ? 'itechorbit-site-verification='.str_repeat('a', 64) : ''
        ));
        $this->app->instance(OwnershipFetcher::class, $fetcher);
    }

    private function fakePages(int $robotsStatus = 200): void
    {
        $fetcher = $this->createStub(PublicFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(function (string $origin, string $url) use ($robotsStatus): FetchedPage {
            $this->assertSame('https://example.com', $origin);
            $this->assertStringStartsWith($origin, $url);
            $path = parse_url($url, PHP_URL_PATH);
            $this->assertNotSame('/private', $path);

            return match ($path) {
                '/robots.txt' => new FetchedPage($robotsStatus, $url, ['content-type' => 'text/plain'], "User-agent: *\nDisallow: /private\n"),
                '/sitemap.xml' => new FetchedPage(404, $url, [], ''),
                '/' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Home</title></head><body>Our business offers customer support.<a href="/faq">FAQ</a><a href="/private">No</a><a href="https://evil.example.org/">External</a></body></html>'),
                '/faq' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>FAQ</title></head><body>Contact support during our business hours.</body></html>'),
                default => throw new \RuntimeException('Unexpected network target'),
            };
        });
        $this->app->instance(PublicFetcher::class, $fetcher);
    }

    public function test_crawl_skips_private_and_owner_exclusions_and_rechecks_old_pages(): void
    {
        $this->ownershipProof();
        $this->website->update(['excluded_paths' => ['/drafts']]);
        foreach (['/gone', '/hidden'] as $path) {
            KnowledgeSource::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id, 'kind' => 'website', 'title' => 'Old public page', 'canonical_url' => $this->website->origin.$path, 'url_hash' => hash('sha256', $this->website->origin.$path), 'body' => 'Previously published public text.', 'content_hash' => hash('sha256', $path)]);
        }
        $fetcher = $this->createStub(PublicFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(fn (string $origin, string $url): FetchedPage => match (parse_url($url, PHP_URL_PATH)) {
            '/robots.txt' => new FetchedPage(200, $url, ['content-type' => 'text/plain'], "User-agent: *\nDisallow:\n"),
            '/sitemap.xml' => new FetchedPage(404, $url, [], ''),
            '/' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Home</title></head><body>Our public services are available.<a href="/account">Account</a><a href="/drafts/offer">Draft</a></body></html>'),
            '/gone' => new FetchedPage(404, $url, [], ''),
            '/hidden' => new FetchedPage(200, $url, ['content-type' => 'text/html', 'x-robots-tag' => 'noindex'], '<html><body>Now private.</body></html>'),
            default => throw new \RuntimeException('An excluded page must never be fetched.'),
        });
        $this->app->instance(PublicFetcher::class, $fetcher);
        $sync = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $sync->id);
        $this->assertSame('completed', $sync->fresh()->status);
        $this->assertSame(1, KnowledgeSource::where('chatbot_id', $this->bot->id)->where('enabled', true)->count());
        $this->assertSame(2, KnowledgeSource::where('chatbot_id', $this->bot->id)->where('enabled', false)->count());
    }

    public function test_claim_transfer_preserves_original_content_and_creates_separate_target_knowledge(): void
    {
        $this->ownershipProof();
        $this->fakePages();
        $first = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $first->id);
        $original = KnowledgeSource::where('organization_id', $this->tenant->id)->orderBy('canonical_url')->get()->map->only(['id', 'body', 'chatbot_id'])->all();
        $this->assertCount(2, $original);
        $other = Organization::create(['name' => 'Independent website tenant']);
        $other->users()->attach($this->owner->id, ['role_id' => $other->roles()->where('key', 'owner')->firstOrFail()->id]);
        app(Subscriptions::class)->request($other, $this->owner);
        $this->grantComplimentaryAccess($other);
        $site = $other->websites()->create(['name' => 'Separate registration', 'origin' => $this->website->origin]);
        $site->forceFill(['verification_token' => str_repeat('a', 64), 'verification_challenge_expires_at' => now()->addHours(48)])->save();
        $bot = $other->chatbots()->create(['name' => 'Other assistant', 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Hello']);
        $fetcher = $this->createStub(PublicFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(fn (string $origin, string $url) => match (parse_url($url, PHP_URL_PATH)) {
            '/robots.txt' => new FetchedPage(200, $url, ['content-type' => 'text/plain'], "User-agent: *\nDisallow:\n"),
            '/sitemap.xml' => new FetchedPage(404, $url, [], ''),
            '/' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Second snapshot</title></head><body>Only the second organization collected this updated website snapshot.</body></html>'),
            default => throw new \RuntimeException('Unexpected fixture URL'),
        });
        $this->app->instance(PublicFetcher::class, $fetcher);
        $this->assertFalse(app(WebsiteOwnership::class)->verify($site->fresh()));
        $transfer = app(WebsiteClaimTransfers::class)->request($other, $this->owner, $site);
        app(WebsiteClaimTransfers::class)->decide($this->owner, $transfer->id, 'approve', 'Synthetic incumbent-approved claim transfer');
        $second = WebsiteSync::create(['organization_id' => $other->id, 'chatbot_id' => $bot->id]);
        app(WebsiteCrawler::class)->batch($other->id, $second->id);
        $this->assertSame('completed', $second->fresh()->status);
        $this->assertSame($original, KnowledgeSource::where('organization_id', $this->tenant->id)->orderBy('canonical_url')->get()->map->only(['id', 'body', 'chatbot_id'])->all());
        $otherSource = KnowledgeSource::where('organization_id', $other->id)->sole();
        $this->assertSame($bot->id, $otherSource->chatbot_id);
        $this->assertStringContainsString('Only the second organization', $otherSource->body);
        $this->assertNotContains($otherSource->id, array_column($original, 'id'));
    }

    public function test_root_file_ownership_proof_is_scoped_and_revoked_when_removed(): void
    {
        $this->ownershipProof();
        $this->actingAs($this->owner)->post($this->base().'/websites/'.$this->website->id.'/verify')->assertRedirect();
        $this->assertNotNull($this->website->fresh()->verified_at);
        $this->assertTrue($this->website->fresh()->verification_expires_at->isFuture());
        $this->ownershipProof(false);
        $this->assertFalse(app(WebsiteOwnership::class)->verify($this->website->fresh()));
        $this->assertTrue(app(WebsiteClaims::class)->current($this->website));
    }

    public function test_unverified_and_foreign_crawls_never_dispatch(): void
    {
        $this->actingAs($this->owner)->postJson($this->base().'/chatbots/'.$this->bot->id.'/crawl')->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson($this->base().'/chatbots/'.$this->bot->id.'/crawl')->assertNotFound();
        Bus::assertNothingDispatched();
    }

    public function test_crawler_discovers_only_allowed_internal_pages_and_reuses_source_identity(): void
    {
        $this->ownershipProof();
        $this->fakePages();
        $sync = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $sync->id);
        $this->assertSame('completed', $sync->fresh()->status);
        $this->assertDatabaseCount('pro_ac_knowledge_sources', 2);
        $source = KnowledgeSource::where('canonical_url', 'https://example.com/faq')->firstOrFail();
        $hash = $source->content_hash;
        $second = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $second->id);
        $this->assertDatabaseCount('pro_ac_knowledge_sources', 2);
        $this->assertSame($hash, $source->fresh()->content_hash);
        $this->assertDatabaseCount('pro_ac_knowledge_revisions', 0); // AI disabled; no accidental inference.
    }

    public function test_ambiguous_robots_response_stops_before_fetching_pages(): void
    {
        $this->ownershipProof();
        $this->fakePages(403);
        $sync = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $sync->id);
        $this->assertSame('failed', $sync->fresh()->status);
        $this->assertDatabaseCount('pro_ac_knowledge_sources', 0);
    }

    public function test_removed_dns_proof_stops_before_http(): void
    {
        $this->ownershipProof(false);
        $fetcher = $this->createMock(PublicFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->app->instance(PublicFetcher::class, $fetcher);
        $sync = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $sync->id);
        $this->assertSame('failed', $sync->fresh()->status);
    }

    private function pdf(string $text): string
    {
        $stream = 'BT /F1 12 Tf 72 720 Td ('.$text.') Tj ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream"];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Root 1 0 R /Size 6 >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    public function test_text_pdf_is_parsed_in_restricted_child_and_saved_as_private_knowledge(): void
    {
        $url = $this->base().'/chatbots/'.$this->bot->id.'/knowledge/pdf';
        $file = UploadedFile::fake()->createWithContent('support.pdf', $this->pdf('Our support team is ready to help.'));
        $this->actingAs($this->owner)->post($url, ['title' => 'PDF support', 'pdf' => $file])->assertRedirect()->assertSessionHasNoErrors();
        $source = KnowledgeSource::where('kind', 'pdf')->firstOrFail();
        $this->assertStringContainsString('Our support team is ready to help.', $source->body);
        $this->assertSame($this->tenant->id, $source->organization_id);
        $this->assertNull($source->active_revision_id);
    }

    public function test_active_pdf_and_non_pdf_uploads_are_rejected(): void
    {
        $url = $this->base().'/chatbots/'.$this->bot->id.'/knowledge/pdf';
        $this->actingAs($this->owner)->postJson($url, ['title' => 'Unsafe', 'pdf' => UploadedFile::fake()->createWithContent('evil.pdf', $this->pdf('Unsafe /JavaScript content'))])->assertUnprocessable();
        $this->postJson($url, ['title' => 'Not PDF', 'pdf' => UploadedFile::fake()->createWithContent('fake.pdf', 'plain text')])->assertUnprocessable();
        $this->assertDatabaseCount('pro_ac_knowledge_sources', 0);
    }

    public function test_scheduled_sync_uses_subscription_interval_and_does_not_duplicate_pending_work(): void
    {
        $this->ownershipProof();
        app(WebsiteOwnership::class)->verify($this->website);
        $scheduler = app(WebsiteSyncScheduler::class);
        $this->assertSame(1, $scheduler->dispatchDue());
        $this->assertSame(0, $scheduler->dispatchDue());
        $sync = WebsiteSync::firstOrFail();
        $sync->update(['status' => 'completed', 'finished_at' => now()]);
        $this->travel(5)->hours();
        $this->assertSame(0, $scheduler->dispatchDue());
        $this->travel(2)->hours();
        $this->assertSame(1, $scheduler->dispatchDue());
        Bus::assertDispatchedTimes(CrawlWebsite::class, 2);
    }

    public function test_crawl_progress_is_checkpointed_before_the_next_page_fetch(): void
    {
        $this->ownershipProof();
        $sync = WebsiteSync::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id]);
        $checkedDuringFetch = false;
        $fetcher = $this->createStub(PublicFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(function (string $origin, string $url) use ($sync, &$checkedDuringFetch): FetchedPage {
            $path = parse_url($url, PHP_URL_PATH);
            if ($path === '/faq') {
                $progress = app(WebsiteSyncProgress::class)->inspect($this->tenant, $this->bot);
                $this->assertSame(1, $progress['checked']);
                $this->assertSame(1, $progress['saved']);
                $this->assertSame('crawling', $progress['state']);
                $this->assertContains($origin.'/', $sync->fresh()->visited);
                $checkedDuringFetch = true;
            }

            return match ($path) {
                '/robots.txt' => new FetchedPage(200, $url, ['content-type' => 'text/plain'], "User-agent: *\nAllow: /\n"),
                '/sitemap.xml' => new FetchedPage(404, $url, [], ''),
                '/' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Home</title></head><body>Our business offers support and professional website services.<a href="/faq">Frequently asked questions</a></body></html>'),
                '/faq' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Help</title></head><body>Our support team helps customers with website questions and services.</body></html>'),
                default => new FetchedPage(404, $url, [], ''),
            };
        });
        $this->app->instance(PublicFetcher::class, $fetcher);
        app(WebsiteCrawler::class)->batch($this->tenant->id, $sync->id);
        $this->assertTrue($checkedDuringFetch);
        $this->assertSame('completed', $sync->fresh()->status);
    }
}
