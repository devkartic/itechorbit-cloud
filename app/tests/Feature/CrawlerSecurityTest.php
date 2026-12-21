<?php

namespace Tests\Feature;

use App\AI\Crawling\CrawlFailure;
use App\AI\Crawling\HtmlKnowledge;
use App\AI\Crawling\PinnedHttpsFetcher;
use App\AI\Crawling\PublicAddress;
use App\AI\Crawling\PublicDns;
use App\AI\Crawling\RobotsRules;
use App\AI\Crawling\SameOriginUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CrawlerSecurityTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function prohibitedAddresses(): iterable
    {
        foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '172.16.0.1', '192.168.1.1', '100.100.100.200', '192.0.2.1',
            '198.18.1.1', '224.0.0.1', '255.255.255.255', '0.0.0.0', '::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8',
            '64:ff9b::a00:1', '2002:7f00:1::', '2001:db8::1', 'fc00::1', 'fe80::1', 'ff00::1', 'not-an-ip'] as $address) {
            yield $address => [$address];
        }
    }

    #[DataProvider('prohibitedAddresses')]
    public function test_private_reserved_metadata_and_translation_ranges_are_denied(string $address): void
    {
        $this->expectException(CrawlFailure::class);
        PublicAddress::validate($address);
    }

    public function test_public_ipv4_and_ipv6_are_accepted(): void
    {
        PublicAddress::validate('8.8.8.8');
        PublicAddress::validate('2606:4700:4700::1111');
        $this->addToAssertionCount(2);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeUrls(): iterable
    {
        foreach (['http://example.com/', 'https://evil.example.org/', '//evil.example.org/', 'https://user:password@example.com/',
            'https://example.com:8443/', 'https://127.0.0.1/', 'https://example.com/private?token=secret', 'file:///etc/passwd',
            'gopher://example.com/', '/%2e%2e/private', '/%2fadmin', '/safe\\admin', "/bad\npath"] as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('unsafeUrls')]
    public function test_url_policy_rejects_redirect_escapes_and_ambiguous_paths(string $url): void
    {
        $this->expectException(CrawlFailure::class);
        SameOriginUrl::normalize('https://example.com', $url);
    }

    public function test_relative_links_are_canonicalized_without_fragments(): void
    {
        $this->assertSame('https://example.com/support', SameOriginUrl::normalize('https://example.com', '../support#faq', 'https://example.com/help/start'));
    }

    public function test_mixed_dns_answers_are_rejected_before_any_connection(): void
    {
        config(['ai.crawling_enabled' => true]);
        $dns = $this->createMock(PublicDns::class);
        $dns->expects($this->once())->method('addresses')->with('example.com')->willReturn(['8.8.8.8', '127.0.0.1']);
        $this->expectException(CrawlFailure::class);
        (new PinnedHttpsFetcher($dns))->fetch('https://example.com', 'https://example.com/');
    }

    public function test_robots_specific_groups_longest_match_allow_ties_and_wildcards(): void
    {
        $robots = new RobotsRules("User-agent: *\nDisallow: /\n\nUser-agent: iTechOrbitBot\nDisallow: /private\nAllow: /private/help\nDisallow: /*.pdf$\nSitemap: https://example.com/sitemap.xml\n");
        $this->assertTrue($robots->allows('https://example.com/public'));
        $this->assertFalse($robots->allows('https://example.com/private'));
        $this->assertTrue($robots->allows('https://example.com/private/help'));
        $this->assertFalse($robots->allows('https://example.com/document.pdf'));
        $this->assertSame(['https://example.com/sitemap.xml'], $robots->sitemaps);
        $ties = new RobotsRules("User-agent: *\nAllow: /same\nDisallow: /same\n");
        $this->assertTrue($ties->allows('https://example.com/same'));
    }

    public function test_html_removes_executable_navigation_and_hidden_content(): void
    {
        $parsed = (new HtmlKnowledge)->extract('<html><head><title>Support</title></head><body><nav>Noise</nav><script>SECRET SCRIPT</script><p hidden>Hidden</p><main>Office hours are 9am–5pm.<a href="/help">Help</a></main></body></html>');
        $this->assertSame('Support', $parsed['title']);
        $this->assertStringContainsString('Office hours', $parsed['text']);
        $this->assertStringNotContainsString('SCRIPT', $parsed['text']);
        $this->assertStringNotContainsString('Hidden', $parsed['text']);
        $this->assertSame(['/help'], $parsed['links']);
    }

    public function test_sitemap_external_entities_are_rejected_without_loading_files(): void
    {
        $this->expectException(CrawlFailure::class);
        (new HtmlKnowledge)->sitemap('<!DOCTYPE urls [<!ENTITY file SYSTEM "file:///etc/passwd">]><urlset><url><loc>&file;</loc></url></urlset>');
    }

    public function test_namespace_sitemaps_and_noindex_meta_are_supported(): void
    {
        $html = new HtmlKnowledge;
        $this->assertSame(['https://example.com/help'], $html->sitemap('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.com/help</loc></url></urlset>'));
        $this->assertTrue($html->extract('<html><head><meta name="robots" content="noindex"></head><body>Private</body></html>')['noindex']);
    }
}
