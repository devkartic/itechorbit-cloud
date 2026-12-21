<?php

namespace App\Console;

use App\AI\Crawling\CrawlFailure;
use App\AI\Crawling\FetchedPage;
use App\AI\Crawling\OwnershipFetcher;
use App\AI\Crawling\PublicFetcher;
use App\AI\Crawling\WebsiteCrawler;
use App\AI\Ingestion\KnowledgeRevisionQueue;
use App\AI\Rag\CompletionError;
use App\AI\Rag\CompletionService;
use App\AI\Rag\KnowledgeRetriever;
use App\Domain\Purchases\Purchases;
use App\Domain\Websites\WebsiteClaims;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Models\WebsiteSync;
use Database\Seeders\CatalogSeeder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LocalAcceptance
{
    public string $stage = 'guard';

    /** @return array<string,int|string|bool> */
    public function run(): array
    {
        if (! app()->environment('testing') || config('database.default') !== 'mariadb' || ! preg_match('/^itoc_acceptance_[a-f0-9]{12}$/D', (string) config('database.connections.mariadb.database'))) {
            throw new \RuntimeException('Real-service acceptance requires a fresh isolated acceptance schema.');
        }
        $this->stage = 'migrations';
        Artisan::call('migrate', ['--force' => true]);
        (new CatalogSeeder)->run();
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 300, 'queue.connections.database.queue' => 'acceptance', 'ai.crawling_enabled' => true]);
        $owner = User::create(['name' => 'Synthetic acceptance owner', 'email' => 'owner@acceptance.invalid', 'password' => Str::random(64)]);
        $owner->forceFill(['email_verified_at' => now()])->save();
        $admin = User::create(['name' => 'Synthetic acceptance operator', 'email' => 'operator@acceptance.invalid', 'password' => Str::random(64)]);
        $admin->forceFill(['email_verified_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->save();
        $org = Organization::create(['name' => 'Isolated AI acceptance']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        app(Purchases::class)->complimentary($admin, $org, Plan::where('code', 'standard')->firstOrFail(), 'Synthetic isolated real-service acceptance');
        $this->stage = 'controlled-crawl';
        $proof = bin2hex(random_bytes(32));
        $site = $org->websites()->create(['name' => 'Controlled fixture', 'origin' => 'https://acceptance.example.com']);
        $site->forceFill(['verification_token' => $proof, 'verification_challenge_expires_at' => now()->addHours(48)])->save();
        // These adapters exist only in this CLI process and isolated test schema.
        // Web/worker production bindings and SSRF policies are never changed.
        app()->instance(OwnershipFetcher::class, new class($proof) implements OwnershipFetcher
        {
            public function __construct(private string $proof) {}

            public function fetch(string $origin, string $url, int $maximumBytes = 1048576): FetchedPage
            {
                $expected = 'https://acceptance.example.com/itechorbit-verification-'.$this->proof.'.txt';
                if ($origin !== 'https://acceptance.example.com' || $url !== $expected) {
                    throw new CrawlFailure('Fixture proof target rejected');
                }

                return new FetchedPage(200, $url, ['content-type' => 'text/plain'], 'itechorbit-site-verification='.$this->proof);
            }
        });
        app()->instance(PublicFetcher::class, new class implements PublicFetcher
        {
            public function fetch(string $origin, string $url, int $maximumBytes = 1048576): FetchedPage
            {
                if ($origin !== 'https://acceptance.example.com' || ! str_starts_with($url, $origin.'/')) {
                    throw new CrawlFailure('Fixture origin rejected');
                }

                return match (parse_url($url, PHP_URL_PATH)) {
                    '/robots.txt' => new FetchedPage(200, $url, ['content-type' => 'text/plain'], "User-agent: *\nDisallow: /private\n"),
                    '/sitemap.xml' => new FetchedPage(200, $url, ['content-type' => 'application/xml'], '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://acceptance.example.com/support</loc></url></urlset>'),
                    '/' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Demo home</title></head><body>This is a synthetic local acceptance website. <a href="/support">Support</a><a href="/private">Private</a></body></html>'),
                    '/support' => new FetchedPage(200, $url, ['content-type' => 'text/html'], '<html><head><title>Demo support hours</title></head><body>Demo support is available Monday to Friday from 09:00 to 17:00 UTC.</body></html>'),
                    default => throw new CrawlFailure('Unexpected fixture crawl path'),
                };
            }
        });
        $bot = $org->chatbots()->create(['name' => 'Acceptance assistant', 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Synthetic local demo']);
        $sync = WebsiteSync::create(['organization_id' => $org->id, 'chatbot_id' => $bot->id]);
        app(WebsiteCrawler::class)->batch($org->id, $sync->id);
        if ($sync->fresh()->status !== 'completed' || KnowledgeSource::where('organization_id', $org->id)->count() !== 2) {
            throw new \RuntimeException('Controlled crawl acceptance failed');
        }
        $this->stage = 'embedding-index';
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'acceptance', '--stop-when-empty' => true, '--tries' => 1, '--timeout' => 210]);
        if (KnowledgeRevision::where('organization_id', $org->id)->where('status', 'ready')->count() !== 2) {
            throw new \RuntimeException('Real embedding/indexing acceptance failed');
        }
        $this->stage = 'grounded-api';
        $token = 'itoc_'.bin2hex(random_bytes(32));
        $org->apiKeys()->create(['name' => 'Acceptance key', 'token_hash' => hash('sha256', $token), 'scopes' => ['chat:write', 'usage:read'], 'expires_at' => now()->addHour()]);
        $body = ['model' => config('ai.public_model'), 'chatbot_id' => $bot->id, 'messages' => [['role' => 'user', 'content' => 'When is demo support available?']]];
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_IDEMPOTENCY_KEY' => 'acceptance-api-001', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        [$status,$result] = $this->request(config('cloud.api_url').'/v1/chat/completions', $body, $headers);
        if ($status !== 200 || ! ($result['itechorbit']['evidence'] ?? false) || empty($result['itechorbit']['sources'])) {
            throw new \RuntimeException('Real grounded API acceptance failed');
        }
        [$replayStatus,$replay] = $this->request(config('cloud.api_url').'/v1/chat/completions', $body, $headers);
        if ($replayStatus !== 200 || $replay !== $result || $this->usedResponses($org) !== 1) {
            throw new \RuntimeException('API idempotency acceptance failed');
        }
        $this->stage = 'private-studio-preview';
        $started = microtime(true);
        $service = app(CompletionService::class);
        $preview = $service->complete($org, $bot->id, '', 'acceptance-preview-001', 'When is demo support available?', previewUserId: (string) $owner->id);
        $previewMilliseconds = (int) round((microtime(true) - $started) * 1000);
        if (! $preview['itechorbit']['evidence'] || $this->usedResponses($org) !== 2) {
            throw new \RuntimeException('Real private preview/shared-quota acceptance failed');
        }
        $this->stage = 'unsupported-question';
        $unsupported = $service->complete($org, $bot->id, '', 'acceptance-unsupported-001', 'What is the refund policy for a cancelled annual purchase?', previewUserId: (string) $owner->id);
        if ($unsupported['itechorbit']['evidence'] || $unsupported['itechorbit']['sources'] !== [] || $this->usedResponses($org) !== 2) {
            throw new \RuntimeException('Unsupported question must fall back without charging');
        }
        $fallbackReplay = $service->complete($org, $bot->id, '', 'acceptance-unsupported-001', 'What is the refund policy for a cancelled annual purchase?', previewUserId: (string) $owner->id);
        if ($fallbackReplay !== $unsupported) {
            throw new \RuntimeException('Fallback replay acceptance failed');
        }
        $this->stage = 'preview-revocation';
        $org->memberships()->where('user_id', $owner->id)->update(['is_active' => false]);
        $revoked = false;
        try {
            $service->complete($org, $bot->id, '', 'acceptance-preview-001', 'When is demo support available?', previewUserId: (string) $owner->id);
        } catch (CompletionError $error) {
            $revoked = $error->errorCode === 'preview_forbidden';
        }
        if (! $revoked) {
            throw new \RuntimeException('Revoked membership replay must be denied');
        }
        $org->memberships()->where('user_id', $owner->id)->update(['is_active' => true]);
        $this->stage = 'grounded-widget';
        $bot->update(['status' => 'published']);
        [$sessionStatus,$session] = $this->request(config('app.url').'/widget/v1/sessions', ['chatbot_id' => $bot->public_id], ['HTTP_ORIGIN' => $site->origin]);
        if ($sessionStatus !== 201 || ! is_string($session['token'] ?? null)) {
            throw new \RuntimeException('Widget session acceptance failed');
        }
        [$widgetStatus,$widget] = $this->request(config('app.url').'/widget/v1/chat', ['message' => 'When is demo support available?'], ['HTTP_ORIGIN' => $site->origin, 'HTTP_AUTHORIZATION' => 'Bearer '.$session['token'], 'HTTP_IDEMPOTENCY_KEY' => 'acceptance-widget-001']);
        if ($widgetStatus !== 200 || ! ($widget['evidence'] ?? false) || $this->usedResponses($org) !== 3) {
            throw new \RuntimeException('Real widget/shared-quota acceptance failed');
        }

        $this->stage = 'real-cross-organization-retrieval';
        $other = Organization::create(['name' => 'Second isolated website']);
        $other->users()->attach($owner->id, ['role_id' => $other->roles()->where('key', 'owner')->value('id')]);
        app(Purchases::class)->complimentary($admin, $other, Plan::where('code', 'standard')->firstOrFail(), 'Synthetic isolated tenant boundary acceptance');
        $otherSite = $other->websites()->create(['name' => 'Second controlled website', 'origin' => 'https://second.acceptance.example.com']);
        $otherSite->forceFill(['verification_token' => bin2hex(random_bytes(32)), 'verification_challenge_expires_at' => now()->addHours(48)])->save();
        app(WebsiteClaims::class)->record($otherSite->fresh(), true);
        $otherBot = $other->chatbots()->create(['name' => 'Second assistant', 'website_id' => $otherSite->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Second website only']);
        $foreignText = 'Demo support is available every day. SECOND_ORGANIZATION_ONLY_SENTINEL is the private website snapshot marker.';
        $otherSource = KnowledgeSource::create(['organization_id' => $other->id, 'chatbot_id' => $otherBot->id, 'kind' => 'website',
            'canonical_url' => $otherSite->origin.'/support', 'url_hash' => hash('sha256', $otherSite->origin.'/support'),
            'title' => 'Second website support', 'body' => $foreignText, 'content_hash' => hash('sha256', $foreignText)]);
        app(KnowledgeRevisionQueue::class)->enqueue($other, $otherBot->id, $otherSource->id);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'acceptance', '--stop-when-empty' => true, '--tries' => 1, '--timeout' => 210]);
        $retriever = app(KnowledgeRetriever::class);
        $firstEvidence = $retriever->retrieve($org, $bot->id, 'When is demo support available?');
        $secondEvidence = $retriever->retrieve($other, $otherBot->id, 'When is demo support available?');
        if ($firstEvidence->items === [] || $secondEvidence->items === []) {
            throw new \RuntimeException('Both isolated websites must retrieve their own indexed evidence');
        }
        foreach ($firstEvidence->items as $item) {
            if ($item['source_id'] === $otherSource->id || str_contains($item['text'], 'SECOND_ORGANIZATION_ONLY_SENTINEL')) {
                throw new \RuntimeException('Foreign website evidence entered first organization retrieval');
            }
        }
        foreach ($secondEvidence->items as $item) {
            if ($item['source_id'] !== $otherSource->id) {
                throw new \RuntimeException('Second organization retrieved first website data');
            }
        }

        return ['passed' => true, 'chat_model' => (string) config('ai.chat_model'), 'embedding_model' => (string) config('ai.embedding_model'), 'indexed_pages' => 2, 'grounded_api' => true, 'idempotency' => true, 'grounded_widget' => true, 'private_preview' => true, 'preview_latency_ms' => $previewMilliseconds, 'unsupported_fallback' => true, 'fallback_replay' => true, 'preview_revocation' => true, 'shared_quota' => true, 'cross_organization_retrieval_isolated' => true, 'website_only' => true, 'public_crawling_enabled' => false];
    }

    /** Read a fresh value after remote work/transactions, never a memoized model relation.
     *
     * @phpstan-impure
     */
    private function usedResponses(Organization $org): int
    {
        return (int) DB::table('usage_periods')->where('organization_id', $org->id)->sum('used');
    }

    /**
     * @param  array<string,mixed>  $body
     * @param  array<string,string>  $headers
     * @return array{int,array<string,mixed>}
     */
    private function request(string $url, array $body, array $headers): array
    {
        $request = Request::create($url, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', ...$headers], json_encode($body, JSON_THROW_ON_ERROR));
        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $result = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $kernel->terminate($request, $response);

        return [$response->getStatusCode(), $result];
    }
}
