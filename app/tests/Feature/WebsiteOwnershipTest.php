<?php

namespace Tests\Feature;

use App\AI\Crawling\CrawlFailure;
use App\AI\Crawling\FetchedPage;
use App\AI\Crawling\OwnershipFetcher;
use App\AI\Crawling\PinnedHttpsFetcher;
use App\AI\Crawling\PinnedOwnershipFetcher;
use App\AI\Crawling\PublicDns;
use App\AI\Crawling\WebsiteOwnership;
use App\Domain\Purchases\Purchases;
use App\Domain\Websites\WebsiteClaims;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteClaim;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private Website $site;

    private Organization $org;

    /** @var list<string> */
    private array $requested = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->org = Organization::create(['name' => 'HTTP verification customer']);
        $this->site = $this->org->websites()->create(['name' => 'Verified website', 'origin' => 'https://example.com']);
        $this->site->forceFill(['verification_token' => str_repeat('a', 64), 'verification_challenge_expires_at' => now()->addHours(48)])->save();
    }

    /** @param array<string,FetchedPage> $responses */
    private function responses(array $responses): WebsiteOwnership
    {
        $fetcher = $this->createStub(OwnershipFetcher::class);
        $fetcher->method('fetch')->willReturnCallback(function (string $origin, string $url, int $budget) use ($responses): FetchedPage {
            $this->assertSame($this->site->origin, $origin);
            $this->assertContains($budget, [1024, 524288]);
            $this->requested[] = $url;

            return $responses[$url] ?? new FetchedPage(404, $url, ['content-type' => 'text/plain'], 'Not found');
        });
        $this->app->instance(OwnershipFetcher::class, $fetcher);

        return app(WebsiteOwnership::class);
    }

    private function owner(): User
    {
        $this->seed(CatalogSeeder::class);
        $owner = User::factory()->create();
        $admin = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')]);
        $this->org->users()->attach($owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        app(Purchases::class)->complimentary($admin, $this->org, Plan::where('code', 'standard')->firstOrFail(), 'HTTP verification synthetic fixture', $this->site->id);

        return $owner;
    }

    public function test_html_meta_proof_coexists_with_google_bing_and_other_organization_tags(): void
    {
        config(['ai.crawling_enabled' => false]);
        $html = '<html><head><meta name="google-site-verification" content="keep-google"><meta name="msvalidate.01" content="keep-bing"><meta name="itechorbit-site-verification" content="'.str_repeat('b', 64).'"><meta content="'.str_repeat('a', 64).'" name="itechorbit-site-verification"></head><body>Homepage</body></html>';
        $ownership = $this->responses([$this->site->origin.'/' => new FetchedPage(200, $this->site->origin.'/', ['content-type' => 'text/html; charset=UTF-8'], $html)]);
        $this->assertTrue($ownership->verify($this->site));
        $this->assertNotNull($this->site->fresh()->verified_at);
        $this->assertTrue($this->site->fresh()->verification_expires_at->isFuture());
        $this->assertCount(2, $this->requested);
        $this->assertStringContainsString('/itechorbit-verification-', $this->requested[0]);
        $this->assertSame($this->site->origin.'/', $this->requested[1]);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidMeta(): iterable
    {
        $token = str_repeat('a', 64);
        yield 'Google is independent' => ['<html><head><meta name="google-site-verification" content="'.$token.'"></head></html>'];
        yield 'Bing is independent' => ['<html><head><meta name="msvalidate.01" content="'.$token.'"></head></html>'];
        yield 'other site token' => ['<html><head><meta name="itechorbit-site-verification" content="'.str_repeat('b', 64).'"></head></html>'];
        yield 'body tag' => ['<html><head><title>Page</title></head><body><meta name="itechorbit-site-verification" content="'.$token.'"></body></html>'];
        yield 'comment tag' => ['<html><head><!-- <meta name="itechorbit-site-verification" content="'.$token.'"> --></head></html>'];
        yield 'script string' => ['<html><head><script>const proof=\'<meta name="itechorbit-site-verification" content="'.$token.'">\';</script></head></html>'];
        yield 'token substring' => ['<html><head><meta name="itechorbit-site-verification" content="'.$token.'extra"></head></html>'];
    }

    #[DataProvider('invalidMeta')]
    public function test_unrelated_or_misplaced_tags_never_verify(string $html): void
    {
        $ownership = $this->responses([$this->site->origin.'/' => new FetchedPage(200, $this->site->origin.'/', ['content-type' => 'text/html'], $html)]);
        $this->assertFalse($ownership->verify($this->site));
        $this->assertNull($this->site->fresh()->verified_at);
    }

    public function test_unique_root_file_verifies_without_fetching_any_other_verification_file(): void
    {
        $ownership = $this->responses([]);
        $proof = $ownership->instructions($this->site);
        $ownership = $this->responses([$proof['file_url'] => new FetchedPage(200, $proof['file_url'], ['content-type' => 'text/plain; charset=UTF-8'], $proof['file_content']."\r\n")]);
        $this->assertTrue($ownership->verify($this->site));
        $this->assertSame([$proof['file_url']], $this->requested);
        $other = $this->org->websites()->create(['name' => 'Another website', 'origin' => 'https://second.example.com']);
        $other->forceFill(['verification_token' => str_repeat('b', 64), 'verification_challenge_expires_at' => now()->addHours(48)])->save();
        $this->assertNotSame($proof['file_name'], $ownership->instructions($other)['file_name']);
    }

    /** @return iterable<string,array{int,string,string}> */
    public static function invalidFiles(): iterable
    {
        yield 'wrong token' => [200, 'text/plain', 'itechorbit-site-verification='.str_repeat('b', 64)];
        yield 'HTML soft 404' => [200, 'text/html', 'itechorbit-site-verification='.str_repeat('a', 64)];
        yield 'redirect' => [302, 'text/plain', 'itechorbit-site-verification='.str_repeat('a', 64)];
        yield 'not found' => [404, 'text/plain', 'itechorbit-site-verification='.str_repeat('a', 64)];
        yield 'extra content' => [200, 'text/plain', 'itechorbit-site-verification='.str_repeat('a', 64).' extra'];
    }

    #[DataProvider('invalidFiles')]
    public function test_invalid_root_files_cannot_verify(int $status, string $type, string $body): void
    {
        $ownership = $this->responses([]);
        $proof = $ownership->instructions($this->site);
        $ownership = $this->responses([$proof['file_url'] => new FetchedPage($status, $proof['file_url'], ['content-type' => $type], $body)]);
        $this->assertFalse($ownership->verify($this->site));
    }

    public function test_repeated_missing_proof_suspends_but_preserves_claim_history(): void
    {
        $this->establishWebsiteClaim($this->site);
        $this->assertFalse($this->responses([])->verify($this->site->fresh()));
        $this->assertTrue(app(WebsiteClaims::class)->current($this->site));
        $this->travel(1)->hours();
        $this->responses([])->verify($this->site->fresh());
        $this->travel(1)->hours();
        $this->responses([])->verify($this->site->fresh());
        $this->assertFalse(app(WebsiteClaims::class)->current($this->site));
        $this->assertNotNull($this->site->fresh()->verified_at);
        $this->assertSame($this->org->id, WebsiteClaim::firstOrFail()->organization_id);
    }

    public function test_verification_page_and_download_are_scoped_and_serve_exact_instructions(): void
    {
        $owner = $this->owner();
        $base = 'http://cloud.localhost/organizations/'.$this->org->id.'/websites/'.$this->site->id;
        $this->actingAs($owner)->get($base.'/verification')->assertInertia(fn (Page $page) => $page->component('WebsiteVerification')->where('proof.meta_tag', '<meta name="itechorbit-site-verification" content="'.str_repeat('a', 64).'">'));
        $this->get($base.'/verification-file')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private')->assertContent('itechorbit-site-verification='.str_repeat('a', 64)."\n");
        $foreign = Organization::create(['name' => 'Foreign organization']);
        $site = $foreign->websites()->create(['name' => 'Other website', 'origin' => 'https://foreign.example.com']);
        $this->get('http://cloud.localhost/organizations/'.$this->org->id.'/websites/'.$site->id.'/verification-file')->assertNotFound();
        $this->actingAs(User::factory()->create())->get($base.'/verification')->assertNotFound();
    }

    public function test_verification_transport_still_blocks_mixed_private_dns_when_crawling_is_disabled(): void
    {
        config(['ai.crawling_enabled' => false]);
        $dns = $this->createMock(PublicDns::class);
        $dns->expects($this->once())->method('addresses')->with('example.com')->willReturn(['8.8.8.8', '127.0.0.1']);
        $this->expectException(CrawlFailure::class);
        (new PinnedOwnershipFetcher(new PinnedHttpsFetcher($dns)))->fetch('https://example.com', 'https://example.com/itechorbit-verification-fixture.txt', 1024);
    }
}
