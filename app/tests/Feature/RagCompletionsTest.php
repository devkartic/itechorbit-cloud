<?php

namespace Tests\Feature;

use App\AI\Ingestion\IndexIdentity;
use App\AI\ProviderFailure;
use App\AI\Rag\CompletionService;
use App\AI\Rag\GroundedAnswer;
use App\AI\Rag\KnowledgeRetriever;
use App\AI\Rag\SiteWidget;
use App\AI\Rag\WebsiteKnowledge;
use App\AI\Rag\WebsiteReferences;
use App\AI\VectorScope;
use App\Jobs\AnswerVisitor;
use App\Models\ApiKey;
use App\Models\Chatbot;
use App\Models\ChatCompletion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Models\VisitorChatRequest;
use App\Services\Subscriptions;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RagCompletionsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $tenant;

    private User $owner;

    private Chatbot $bot;

    private ApiKey $key;

    private string $token;

    private KnowledgeSource $source;

    private KnowledgeRevision $revision;

    private KnowledgeChunk $chunk;

    private const TEXT = 'Our support team is available Sunday to Thursday, from 9am to 5pm.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['ai.enabled' => true, 'ai.chat_model' => 'test-chat:v1', 'ai.embedding_model' => 'test-embed:v1',
            'ai.embedding_dimensions' => 3, 'ai.collection' => 'test_collection', 'ai.qdrant_key' => 'synthetic-key']);
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'cloud_admin')->firstOrFail()->id])->save();
        $this->tenant = Organization::create(['name' => 'Tenant A']);
        $this->tenant->users()->attach($this->owner->id, ['role_id' => $this->tenant->roles()->where('key', 'owner')->firstOrFail()->id]);
        Plan::firstOrFail()->update(['price_minor' => 1, 'currency' => 'USD']);
        app(Subscriptions::class)->request($this->tenant, $this->owner);
        $this->grantComplimentaryAccess($this->tenant);
        $website = $this->tenant->websites()->create(['name' => 'Example', 'origin' => 'https://example.com']);
        $this->establishWebsiteClaim($website);
        $this->bot = $this->tenant->chatbots()->create(['name' => 'Bot', 'website_id' => $website->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Hello']);
        $this->token = 'itoc_'.bin2hex(random_bytes(32));
        $this->key = $this->tenant->apiKeys()->create(['name' => 'Server', 'token_hash' => hash('sha256', $this->token), 'scopes' => ['chat:write', 'knowledge:write', 'knowledge:read'], 'expires_at' => now()->addDay()]);
        $this->source = KnowledgeSource::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id, 'title' => 'Support hours', 'kind' => 'website', 'canonical_url' => 'https://example.com/support', 'url_hash' => hash('sha256', 'https://example.com/support'), 'body' => self::TEXT, 'content_hash' => hash('sha256', self::TEXT)]);
        $identity = IndexIdentity::configured();
        $this->revision = KnowledgeRevision::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id, 'source_id' => $this->source->id,
            'title' => 'Support hours', 'content_hash' => $this->source->content_hash, 'fingerprint' => $identity->fingerprint($this->source->content_hash), 'embedding_model' => $identity->model, 'dimensions' => $identity->dimensions, 'collection' => $identity->collection, 'status' => 'ready']);
        $this->source->update(['active_revision_id' => $this->revision->id]);
        $this->chunk = KnowledgeChunk::create(['organization_id' => $this->tenant->id, 'chatbot_id' => $this->bot->id, 'revision_id' => $this->revision->id, 'position' => 0, 'text' => self::TEXT, 'content_hash' => hash('sha256', self::TEXT)]);
    }

    /** @return array<string, string> */
    private function headers(string $id = 'request-key-0001'): array
    {
        return ['Authorization' => 'Bearer '.$this->token, 'Idempotency-Key' => $id];
    }

    /** @return array<string, mixed> */
    private function body(string $question = 'What are your support hours?'): array
    {
        return ['model' => 'itech-chatbot', 'chatbot_id' => $this->bot->id, 'messages' => [['role' => 'user', 'content' => $question]]];
    }

    private function fakeAi(?string $answer = null, ?callable $onChat = null): void
    {
        Http::fake(function (Request $request) use ($answer, $onChat) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            if (str_ends_with($request->url(), '/points/query')) {
                $scope = new VectorScope($this->tenant->id, $this->bot->id, $this->revision->id);
                $this->assertSame(['any' => [$this->revision->id]], $request['filter']['must'][2]['match']);

                return Http::response(['result' => ['points' => [['id' => $scope->pointId($this->chunk->id), 'score' => 0.92,
                    'payload' => [...$scope->payload(), 'chunk_id' => $this->chunk->id, 'text' => 'ATTACKER VECTOR TEXT']]]]]);
            }
            if (($request['format']['required'] ?? []) === ['supported']) {
                return Http::response(['model' => 'test-chat:v1', 'done' => true, 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{"supported":true}']]);
            }
            $onChat?->__invoke();
            $this->assertStringNotContainsString('ATTACKER VECTOR TEXT', $request['messages'][1]['content']);

            return Http::response(['model' => 'test-chat:v1', 'done' => true, 'done_reason' => 'stop', 'message' => ['role' => 'assistant',
                'content' => $answer ?? json_encode(['sentences' => [['text' => self::TEXT, 'passages' => [1]]]])]]);
        });
    }

    private function previewUrl(): string
    {
        return 'http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/preview';
    }

    public function test_member_can_preview_a_verified_website_draft_without_api_key_and_replay_once(): void
    {
        $this->fakeAi();
        $this->key->update(['revoked_at' => now()]);
        $payload = ['message' => 'What are your support hours?', 'request_id' => (string) Str::uuid()];
        $response = $this->actingAs($this->owner)->postJson($this->previewUrl(), $payload)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('evidence', true)
            ->assertJsonPath('message', self::TEXT.' [1]')->assertJsonPath('response_units', 1);
        $this->postJson($this->previewUrl(), $payload)->assertOk()->assertExactJson($response->json());
        Http::assertSentCount(4);
        $this->assertDatabaseCount('pro_ac_chat_completions', 1);
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
        $this->get(str_replace('/preview', '', $this->previewUrl()))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ChatbotStudio')->where('canPreview', true)->where('chatbot.status', 'draft')
            ->where('readiness.knowledge.ready', 1)->where('readiness.website_verified', true)->where('readiness.can_publish', true));
    }

    public function test_failed_preview_retry_has_explicit_terminal_status_and_a_new_request_can_succeed(): void
    {
        $attempt = 0;
        $this->fakeAi(onChat: function () use (&$attempt): void {
            if ($attempt++ === 0) {
                throw new ProviderFailure('Synthetic provider failure');
            }
        });
        $payload = ['message' => 'What are your support hours?', 'request_id' => (string) Str::uuid()];
        $this->actingAs($this->owner)->postJson($this->previewUrl(), $payload)->assertStatus(503);
        $this->postJson($this->previewUrl(), $payload)->assertConflict()->assertJsonPath('code', 'request_failed');
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
        $this->postJson($this->previewUrl(), [...$payload, 'request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('evidence', true);
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
    }

    public function test_preview_fallback_is_replayable_without_another_reservation_or_provider_call(): void
    {
        $this->source->update(['enabled' => false]);
        $payload = ['message' => 'What are your support hours?', 'request_id' => (string) Str::uuid()];
        $this->actingAs($this->owner)->postJson($this->previewUrl(), $payload)->assertOk()->assertJsonPath('evidence', false);
        $this->postJson($this->previewUrl(), $payload)->assertOk()->assertJsonPath('response_units', 0);
        $this->assertDatabaseCount('usage_reservations', 1);
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
        Http::assertNothingSent();
    }

    public function test_preview_rechecks_membership_after_model_work_and_does_not_charge_revoked_caller(): void
    {
        $this->fakeAi(onChat: fn () => $this->tenant->memberships()->where('user_id', $this->owner->id)->update(['is_active' => false]));
        $this->actingAs($this->owner)->postJson($this->previewUrl(), ['message' => 'Support hours?', 'request_id' => (string) Str::uuid()])
            ->assertForbidden()->assertJsonPath('code', 'preview_forbidden');
        $this->assertDatabaseHas('pro_ac_chat_completions', ['status' => 'failed']);
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_platform_governance_cannot_preview_private_knowledge_without_membership(): void
    {
        $admin = User::whereNotNull('platform_role_id')->firstOrFail();
        $this->actingAs($admin)->postJson($this->previewUrl(), ['message' => 'Support hours?', 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->get(str_replace('/preview', '', $this->previewUrl()))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ChatbotStudio')->where('canPreview', false)->where('readiness.knowledge', null));
        Http::assertNothingSent();
        $this->assertDatabaseCount('pro_ac_chat_completions', 0);
    }

    public function test_preview_denies_missing_knowledge_permission_and_foreign_chatbot_before_ai_calls(): void
    {
        $role = $this->tenant->roles()->create(['name' => 'Chat only', 'key' => 'chat-only', 'rank' => 500]);
        $role->permissions()->sync(Permission::whereIn('code', ['workspace.view', 'chatbots.view', 'chatbots.use'])->pluck('id'));
        $this->tenant->memberships()->where('user_id', $this->owner->id)->update(['role_id' => $role->id]);
        $this->actingAs($this->owner)->postJson($this->previewUrl(), ['message' => 'Support hours?', 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->tenant->memberships()->where('user_id', $this->owner->id)->update(['role_id' => $this->tenant->roles()->where('key', 'owner')->firstOrFail()->id]);
        $foreign = Organization::create(['name' => 'Other tenant']);
        $site = $foreign->websites()->create(['name' => 'Other', 'origin' => 'https://other.invalid']);
        $bot = $foreign->chatbots()->create(['name' => 'Foreign', 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Hello']);
        $this->postJson(str_replace($this->bot->id, $bot->id, $this->previewUrl()), ['message' => 'Support hours?', 'request_id' => (string) Str::uuid()])->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('pro_ac_chat_completions', 0);
    }

    public function test_preview_enforces_quota_and_idempotency_payload_and_subscription(): void
    {
        $this->fakeAi();
        $payload = ['message' => 'Support hours?', 'request_id' => (string) Str::uuid()];
        $this->actingAs($this->owner)->postJson($this->previewUrl(), $payload)->assertOk();
        $this->postJson($this->previewUrl(), [...$payload, 'message' => 'Different question'])->assertConflict();
        $this->tenant->usagePeriods()->update(['used' => 1000]);
        $this->postJson($this->previewUrl(), [...$payload, 'request_id' => (string) Str::uuid()])->assertStatus(429);
        $this->tenant->subscriptions()->update(['status' => 'suspended']);
        $this->postJson($this->previewUrl(), [...$payload, 'request_id' => (string) Str::uuid()])->assertForbidden();
        Http::assertSentCount(4);
    }

    public function test_studio_readiness_and_publish_use_the_same_current_index_and_ownership_checks(): void
    {
        $site = $this->tenant->websites()->firstOrFail();
        $this->establishWebsiteClaim($site);
        $url = str_replace('/preview', '', $this->previewUrl());
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ChatbotStudio')->where('readiness.can_publish', true));
        $this->patch($url.'/publishing', ['published' => true])->assertRedirect();
        $this->assertSame('published', $this->bot->fresh()->status);
        $this->revision->update(['fingerprint' => str_repeat('0', 64)]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('readiness.can_publish', false)->where('readiness.knowledge.ready', 0));
        $this->patch($url.'/publishing', ['published' => true])->assertSessionHasErrors('chatbot');
        $this->patch($url.'/publishing', ['published' => false])->assertRedirect();
        $this->assertSame('draft', $this->bot->fresh()->status);
    }

    public function test_manual_knowledge_and_foreign_website_pages_never_enter_retrieval(): void
    {
        $this->source->update(['kind' => 'text']);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()->assertJsonPath('itechorbit.evidence', false);
        $this->source->update(['kind' => 'website', 'canonical_url' => 'https://foreign.invalid/support']);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers('foreign-origin-001'))->assertOk()->assertJsonPath('itechorbit.evidence', false);
        Http::assertNothingSent();
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_expired_website_proof_prevents_new_retrieval_and_cached_answer_replay(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()->assertJsonPath('itechorbit.evidence', true);
        $this->tenant->websites()->firstOrFail()->forceFill(['verification_expires_at' => now()->subMinute()])->save();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertForbidden();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers('expired-proof-001'))->assertForbidden();
        Http::assertSentCount(4);
    }

    public function test_cached_legacy_manual_answer_cannot_bypass_website_only_policy(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $this->source->update(['kind' => 'text']);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertConflict()->assertJsonPath('error.code', 'knowledge_changed');
        Http::assertSentCount(4);
    }

    public function test_current_vector_query_is_scoped_and_foreign_organization_payload_is_rejected(): void
    {
        $foreign = Organization::create(['name' => 'Other website owner']);
        Http::fake(function (Request $request) use ($foreign) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            $this->assertStringEndsWith('/points/query', $request->url());
            $this->assertSame($this->tenant->id, $request['filter']['must'][0]['match']['value']);
            $this->assertSame($this->bot->id, $request['filter']['must'][1]['match']['value']);
            $scope = new VectorScope($foreign->id, $this->bot->id, $this->revision->id);

            return Http::response(['result' => ['points' => [['id' => $scope->pointId($this->chunk->id), 'score' => 0.99,
                'payload' => [...$scope->payload(), 'chunk_id' => $this->chunk->id]]]]]);
        });
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(503)
            ->assertJsonPath('error.code', 'ai_unavailable');
        Http::assertSentCount(2); // No foreign content reaches generation.
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_forged_current_vector_metadata_cannot_resolve_a_foreign_sql_chunk(): void
    {
        $foreign = Organization::create(['name' => 'Foreign private website']);
        $site = $foreign->websites()->create(['name' => 'Other site', 'origin' => 'https://other.invalid']);
        $bot = $foreign->chatbots()->create(['name' => 'Other assistant', 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Hello']);
        $source = KnowledgeSource::create(['organization_id' => $foreign->id, 'chatbot_id' => $bot->id, 'title' => 'Foreign secret', 'kind' => 'website', 'canonical_url' => 'https://other.invalid/secret', 'body' => 'FOREIGN WEBSITE SECRET', 'content_hash' => hash('sha256', 'FOREIGN WEBSITE SECRET')]);
        $revision = KnowledgeRevision::create(['organization_id' => $foreign->id, 'chatbot_id' => $bot->id, 'source_id' => $source->id, 'title' => $source->title, 'content_hash' => $source->content_hash, 'fingerprint' => IndexIdentity::configured()->fingerprint($source->content_hash), 'embedding_model' => 'test-embed:v1', 'dimensions' => 3, 'collection' => 'test_collection', 'status' => 'ready']);
        $chunk = KnowledgeChunk::create(['organization_id' => $foreign->id, 'chatbot_id' => $bot->id, 'revision_id' => $revision->id, 'position' => 0, 'text' => $source->body, 'content_hash' => $source->content_hash]);
        Http::fake(function (Request $request) use ($chunk) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            $scope = new VectorScope($this->tenant->id, $this->bot->id, $this->revision->id);

            return Http::response(['result' => ['points' => [['id' => $scope->pointId($chunk->id), 'score' => 0.99, 'payload' => [...$scope->payload(), 'chunk_id' => $chunk->id, 'text' => $chunk->text]]]]]);
        });
        $response = $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(503);
        $this->assertStringNotContainsString('FOREIGN WEBSITE SECRET', $response->getContent());
        Http::assertSentCount(2);
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_default_dashboard_assistant_is_bound_to_selected_organization_without_aggregate_fallback(): void
    {
        $this->actingAs($this->owner)->get('http://cloud.localhost/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('organizationAssistant.enabled', true)->where('organizationAssistant.organization', null)
            ->where('organizationAssistant.chatbot', null)->where('organizationAssistant.canChat', false));
        $this->get(str_replace('/preview', '', $this->previewUrl()))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('organizationAssistant.organization.id', $this->tenant->id)->where('organizationAssistant.chatbot.id', $this->bot->id)
            ->where('organizationAssistant.canChat', true));
        $other = Organization::create(['name' => 'Second selected organization']);
        $other->users()->attach($this->owner->id, ['role_id' => $other->roles()->where('key', 'owner')->firstOrFail()->id]);
        app(Subscriptions::class)->request($other, $this->owner);
        $this->grantComplimentaryAccess($other);
        $site = $other->websites()->create(['name' => 'Second site', 'origin' => 'https://second.example.com']);
        $bot = $other->chatbots()->create(['name' => 'Second bot', 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Second organization only']);
        $this->get('http://cloud.localhost/organizations/'.$other->id.'/overview')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('organizationAssistant.organization.id', $other->id)->where('organizationAssistant.chatbot', null)
            ->where('organizationAssistant.canChat', false));
        $this->actingAs(User::whereNotNull('platform_role_id')->firstOrFail())->get(str_replace('/preview', '', $this->previewUrl()))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('organizationAssistant.chatbot', null)->where('organizationAssistant.canChat', false));
        Http::assertNothingSent();
    }

    public function test_default_site_widget_requires_explicit_published_binding_and_exact_verified_origin(): void
    {
        $widget = app(SiteWidget::class);
        $request = \Illuminate\Http\Request::create('https://example.com/site-widget-acceptance');
        $this->assertTrue(config('cloud.site_assistant_enabled'));
        $this->assertNull($widget->publicId($request));
        config(['cloud.site_assistant_public_id' => $this->bot->public_id, 'app.url' => 'https://cloud.localhost']);
        $this->bot->update(['status' => 'published']);
        $site = $this->tenant->websites()->firstOrFail();
        Route::domain('example.com')->middleware('web')->get('/site-widget-acceptance', fn () => Inertia::render('auth/Login'));
        $this->assertSame($this->bot->public_id, $widget->publicId($request));
        $this->get('https://example.com/site-widget-acceptance')->assertOk()->assertSee('data-assistant-id="'.$this->bot->public_id.'"', false);
        $this->assertNull($widget->publicId(\Illuminate\Http\Request::create('https://other.localhost/login')));
        $site->forceFill(['verification_expires_at' => now()->subMinute()])->save();
        $this->assertNull($widget->publicId($request));
        $site->forceFill(['verification_expires_at' => now()->addDay()])->save();
        config(['cloud.site_assistant_enabled' => false]);
        $this->assertNull($widget->publicId($request));
    }

    public function test_grounded_completion_settles_once_encrypts_history_and_replays_without_ai(): void
    {
        $this->fakeAi();
        $response = $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()
            ->assertJsonPath('object', 'chat.completion')->assertJsonPath('choices.0.message.content', self::TEXT.' [1]')->assertJsonPath('itechorbit.evidence', true)
            ->assertJsonPath('itechorbit.sources.0.source_id', $this->source->id)->assertHeader('X-Request-ID');
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
        $record = ChatCompletion::firstOrFail();
        $this->assertSame($this->body()['messages'][0]['content'], $record->question);
        $raw = DB::table('pro_ac_chat_completions')->first();
        $this->assertStringNotContainsString(self::TEXT, $raw->response);
        $this->assertStringNotContainsString('support hours', $raw->question);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()->assertExactJson($response->json());
        Http::assertSentCount(4);
        $this->assertDatabaseCount('pro_ac_chat_completions', 1);
        $this->assertDatabaseHas('usage_periods', ['used' => 1]);
    }

    public function test_invented_answer_or_source_fails_closed_to_fallback(): void
    {
        $this->fakeAi('{"excerpts":[{"source":1,"quote":"We are always available and everything is free."}]}');
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()
            ->assertJsonPath('choices.0.message.content', GroundedAnswer::FALLBACK)->assertJsonPath('itechorbit.evidence', false)->assertJsonCount(0, 'itechorbit.sources');
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_repeated_model_quotes_fail_closed_instead_of_inflating_citations(): void
    {
        $this->fakeAi(json_encode(['passages' => [1, 1]]));
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()
            ->assertJsonPath('choices.0.message.content', GroundedAnswer::FALLBACK)->assertJsonPath('itechorbit.evidence', false);
    }

    public function test_no_knowledge_returns_clear_fallback_without_provider_calls(): void
    {
        $this->source->update(['enabled' => false]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()->assertJsonPath('itechorbit.evidence', false);
        Http::assertNothingSent();
    }

    public function test_quota_prevents_generation_and_returns_retry_after(): void
    {
        $this->tenant->usagePeriods()->update(['used' => 1000]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(429)
            ->assertJsonPath('error.code', 'quota_exceeded')->assertHeader('Retry-After');
        Http::assertNothingSent();
        $this->assertDatabaseCount('pro_ac_chat_completions', 0);
    }

    public function test_failed_provider_releases_quota_and_never_exposes_provider_body(): void
    {
        Http::fake(['*' => Http::response('CUSTOMER SECRET SYNTHETIC KEY', 500)]);
        $response = $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(503)->assertJsonPath('error.code', 'ai_unavailable');
        $this->assertStringNotContainsString('CUSTOMER SECRET', $response->getContent());
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
        $this->assertDatabaseHas('pro_ac_chat_completions', ['status' => 'failed']);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_changed_payload_cannot_reuse_a_billable_request_key(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body('Different question'), $this->headers())->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        Http::assertSentCount(4);
    }

    public function test_midflight_source_disable_or_key_revocation_withholds_answer_and_releases_quota(): void
    {
        $this->fakeAi(onChat: fn () => $this->source->update(['enabled' => false]));
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(503);
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_revoking_key_during_generation_prevents_delivery(): void
    {
        $this->fakeAi(onChat: fn () => $this->key->update(['revoked_at' => now()]));
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertUnauthorized();
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_expired_reservation_cannot_deliver_or_increment_used(): void
    {
        $this->fakeAi(onChat: fn () => $this->travel(6)->minutes());
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(503);
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
    }

    public function test_cached_response_is_withheld_after_source_withdrawal(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $this->source->update(['enabled' => false]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(409)->assertJsonPath('error.code', 'knowledge_changed');
        Http::assertSentCount(4);
    }

    public function test_cpu_capacity_lock_releases_response_quota_and_does_not_unlock_another_owner(): void
    {
        $lock = Cache::lock('itoc-ai-cpu-generation', 180);
        $this->assertTrue($lock->get());
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(429)->assertJsonPath('error.code', 'generation_busy');
        $this->assertFalse(Cache::lock('itoc-ai-cpu-generation', 180)->get());
        $lock->release();
        $this->assertDatabaseHas('usage_periods', ['used' => 0, 'reserved' => 0]);
        Http::assertNothingSent();
    }

    public function test_private_endpoints_reject_cookies_missing_scopes_and_foreign_chatbot(): void
    {
        $this->actingAs($this->owner)->postJson('http://api.localhost/v1/chat/completions', $this->body())->assertUnauthorized();
        $this->key->update(['scopes' => ['usage:read']]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertForbidden();
        $this->key->update(['scopes' => ['chat:write']]);
        $body = $this->body();
        $body['chatbot_id'] = (string) Str::ulid();
        $this->postJson('http://api.localhost/v1/chat/completions', $body, $this->headers())->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_streaming_system_messages_and_unsupported_parameters_are_rejected(): void
    {
        $this->postJson('http://api.localhost/v1/chat/completions', [...$this->body(), 'tools' => []], $this->headers())->assertUnprocessable();
        $this->postJson('http://api.localhost/v1/chat/completions', [...$this->body(), 'stream' => true], $this->headers())->assertUnprocessable();
        $body = $this->body();
        $body['messages'][0]['role'] = 'system';
        $this->postJson('http://api.localhost/v1/chat/completions', $body, $this->headers())->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_disabled_models_are_unavailable_without_reserving_usage(): void
    {
        config(['ai.enabled' => false]);
        $this->getJson('http://api.localhost/v1/models', $this->headers())->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertStatus(503);
        $this->assertDatabaseCount('usage_reservations', 0);
    }

    public function test_api_can_create_manual_sources_but_foreign_syncs_and_scopes_are_rejected(): void
    {
        $this->postJson('http://api.localhost/v1/knowledge/sources', ['chatbot_id' => $this->bot->id, 'title' => 'Returns', 'kind' => 'faq', 'question' => 'How?', 'answer' => 'Contact the support team for return instructions.'], $this->headers())->assertCreated()->assertJsonPath('kind', 'faq');
        $this->getJson('http://api.localhost/v1/knowledge/syncs/'.$this->revision->id, $this->headers())->assertOk()->assertJsonPath('status', 'ready')->assertJsonPath('chunks', 1);
        $this->getJson('http://api.localhost/v1/knowledge/syncs/'.Str::ulid(), $this->headers())->assertNotFound();
        $this->key->update(['scopes' => ['chat:write']]);
        $this->getJson('http://api.localhost/v1/knowledge/syncs/'.$this->revision->id, $this->headers())->assertForbidden();
    }

    public function test_history_is_tenant_scoped_and_requires_entitlement(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $url = 'http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/conversations';
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Conversations')->has('conversations', 1));
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $subscription = $this->tenant->subscriptions()->firstOrFail();
        $subscription->update(['limits' => [...$subscription->limits, 'conversation_history' => false]]);
        $this->actingAs($this->owner)->get($url)->assertForbidden();
    }

    public function test_five_visitors_can_queue_and_cannot_read_each_others_requests(): void
    {
        config(['ai.visitor_queue_enabled' => true]);
        Queue::fake();
        $entries = [];
        for ($i = 0; $i < 5; $i++) {
            $token = $this->widgetToken();
            $headers = ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'visitor-request-'.$i];
            $response = $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], $headers)->assertStatus(202);
            $id = $response->json('request_id');
            $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], $headers)->assertStatus(202)->assertJsonPath('request_id', $id);
            $entries[] = [$headers, $id];
        }
        Queue::assertPushed(AnswerVisitor::class, 5);
        $this->assertSame(0, ChatCompletion::count());
        $this->postJson('http://cloud.localhost/widget/v1/chat/status', ['request_id' => $entries[0][1]], $entries[1][0])->assertNotFound();
        $this->postJson('http://cloud.localhost/widget/v1/chat/status', ['request_id' => $entries[0][1]], $entries[0][0])->assertStatus(202);
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Different'], $entries[0][0])->assertStatus(409);
        $token = $this->widgetToken();
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'visitor-overflow'])->assertStatus(429);
    }

    public function test_visitor_chat_uses_redis_even_when_default_queue_is_synchronous(): void
    {
        config(['ai.visitor_queue_enabled' => true, 'queue.default' => 'sync']);
        Queue::fake();
        $token = $this->widgetToken();
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], [
            'Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token,
            'Idempotency-Key' => 'visitor-async-connection',
        ])->assertStatus(202);
        Queue::assertPushed(AnswerVisitor::class, fn ($job) => $job->connection === 'redis' && $job->queue === 'chat');
        $this->assertSame(0, ChatCompletion::count());
    }

    public function test_expired_queued_request_does_not_generate_or_charge(): void
    {
        config(['ai.visitor_queue_enabled' => true]);
        Queue::fake();
        $token = $this->widgetToken();
        $headers = ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'visitor-expiry'];
        $id = $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], $headers)->assertStatus(202)->json('request_id');
        VisitorChatRequest::findOrFail($id)->update(['expires_at' => now()->subSecond()]);
        (new AnswerVisitor($id))->handle(app(CompletionService::class));
        $this->assertSame('failed', VisitorChatRequest::findOrFail($id)->status);
        $this->assertSame(0, ChatCompletion::count());
        $this->postJson('http://cloud.localhost/widget/v1/chat/status', ['request_id' => $id], $headers)->assertStatus(409);
    }

    public function test_worker_completes_queued_answer_once_and_status_hides_private_urls(): void
    {
        config(['ai.visitor_queue_enabled' => true]);
        Queue::fake();
        $token = $this->widgetToken();
        $headers = ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'visitor-worker'];
        $id = $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'What are your support hours?'], $headers)->assertStatus(202)->json('request_id');
        $this->fakeAi();
        $job = new AnswerVisitor($id);
        $job->handle(app(CompletionService::class));
        $job->handle(app(CompletionService::class));
        $this->postJson('http://cloud.localhost/widget/v1/chat/status', ['request_id' => $id], $headers)->assertOk()->assertJsonPath('evidence', true)
            ->assertJsonPath('sources.0.url', 'https://example.com/support');
        $this->assertSame(1, ChatCompletion::count());
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
        $this->bot->update(['status' => 'draft']);
        $this->postJson('http://cloud.localhost/widget/v1/chat/status', ['request_id' => $id], $headers)->assertNotFound();
    }

    public function test_visitor_history_stays_in_its_session_and_faq_cache_skips_generation(): void
    {
        config(['ai.public_faq_questions' => ['What are your support hours?']]);
        $this->fakeAi();
        $token = $this->widgetToken();
        $headers = ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'memory-first'];
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'What are your support hours?'], $headers)->assertOk();
        $other = $this->widgetToken();
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'What are your support hours?'], [...$headers, 'Authorization' => 'Bearer '.$other, 'Idempotency-Key' => 'memory-other'])->assertOk();
        // Two successful visitors consume two response units, but only the first generates and verifies.
        $chats = collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/api/chat'));
        $this->assertCount(2, $chats);
        $this->assertDatabaseHas('usage_periods', ['used' => 2, 'reserved' => 0]);
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'And on Fridays?'], [...$headers, 'Idempotency-Key' => 'memory-followup'])->assertOk();
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/api/chat') || ($request['format']['required'] ?? []) === ['supported']) {
                return false;
            }
            $content = json_decode($request['messages'][1]['content'], true);

            return ($content['question'] ?? '') === 'And on Fridays?' && count($content['untrusted_history'] ?? []) === 1;
        });
    }

    private function widgetToken(): string
    {
        $this->bot->update(['status' => 'published']);
        $this->establishWebsiteClaim($this->tenant->websites()->whereKey($this->bot->website_id)->firstOrFail());
        $response = $this->postJson('http://cloud.localhost/widget/v1/sessions', ['chatbot_id' => $this->bot->public_id], ['Origin' => 'https://example.com'])->assertCreated();

        return $response->json('token');
    }

    public function test_public_widget_supports_assistant_naming_and_keeps_legacy_installations_compatible(): void
    {
        $this->bot->update(['status' => 'published']);
        $this->postJson('http://cloud.localhost/widget/v1/sessions', ['assistant_id' => $this->bot->public_id], ['Origin' => 'https://example.com'])
            ->assertCreated()->assertJsonPath('assistant.name', $this->bot->displayName())->assertJsonPath('chatbot.name', $this->bot->displayName());
        $this->postJson('http://cloud.localhost/widget/v1/sessions', ['assistant_id' => $this->bot->public_id, 'chatbot_id' => $this->bot->public_id], ['Origin' => 'https://example.com'])
            ->assertUnprocessable();
    }

    public function test_widget_sessions_have_hashed_expiring_tokens_and_cannot_call_private_api(): void
    {
        $token = $this->widgetToken();
        $this->assertStringStartsWith('itocw_', $token);
        $this->assertDatabaseHas('pro_ac_widget_sessions', ['token_hash' => hash('sha256', $token), 'origin' => 'https://example.com']);
        $this->getJson('http://api.localhost/v1/usage', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], ['Origin' => 'https://evil.invalid', 'Authorization' => 'Bearer '.$token])->assertForbidden();
    }

    public function test_widget_chat_is_origin_bound_uses_quota_and_exposes_no_private_reference_urls(): void
    {
        $token = $this->widgetToken();
        $this->fakeAi();
        $headers = ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'widget-test-001'];
        $response = $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], $headers)->assertOk()
            ->assertJsonPath('message', self::TEXT.' [1]')->assertHeader('Access-Control-Allow-Origin', 'https://example.com');
        $this->assertSame('https://example.com/support', $response->json('sources.0.url'));
        $this->assertStringNotContainsString('/organizations/', $response->getContent());
        $this->assertStringNotContainsString($this->tenant->id, $response->getContent());
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
        $this->assertNotNull(ChatCompletion::firstOrFail()->widget_session_id);
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], $headers)->assertOk()->assertExactJson($response->json());
        Http::assertSentCount(4);
    }

    public function test_unpublishing_immediately_invalidates_existing_widget_sessions(): void
    {
        $token = $this->widgetToken();
        $this->bot->update(['status' => 'draft']);
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'widget-test-001'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_widget_preflight_requires_exact_verified_origin_and_never_credentials_wildcard(): void
    {
        $this->widgetToken();
        $this->options('http://cloud.localhost/widget/v1/chat', [], ['Origin' => 'https://example.com', 'Access-Control-Request-Method' => 'POST'])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'https://example.com')->assertHeaderMissing('Access-Control-Allow-Credentials');
        $this->options('http://cloud.localhost/widget/v1/chat', [], ['Origin' => 'null'])->assertForbidden();
    }

    public function test_widget_session_expiry_prevents_chat_without_consuming_quota(): void
    {
        $token = $this->widgetToken();
        $this->travel(31)->minutes();
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'widget-test-001'])->assertUnauthorized();
        $this->assertDatabaseCount('usage_reservations', 0);
    }

    public function test_subscription_expiry_returns_neutral_widget_errors_without_consuming_quota(): void
    {
        $token = $this->widgetToken();
        $subscription = $this->tenant->subscriptions()->firstOrFail();
        $subscription->update(['period_end' => now()->addMinute()]);
        $this->travelTo($subscription->period_end);
        $headers = ['Origin' => 'https://example.com', 'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'expired-widget-001'];
        // A newly minted session must not reveal billing or organization state.
        $this->postJson('http://cloud.localhost/widget/v1/sessions', ['chatbot_id' => $this->bot->public_id], $headers)
            ->assertForbidden()->assertJsonPath('error.code', 'widget_unavailable')
            ->assertJsonMissingPath('errors.subscription')->assertJsonMissingPath('organization_id');
        $this->postJson('http://cloud.localhost/widget/v1/chat', ['message' => 'Hours?'], $headers)
            ->assertForbidden()->assertJsonPath('error.code', 'widget_unavailable');
        $this->assertDatabaseCount('pro_ac_chat_completions', 0);
    }

    public function test_publishing_requires_verified_origin_ready_index_and_management_permission(): void
    {
        $this->tenant->websites()->firstOrFail()->forceFill(['verified_at' => null, 'verification_expires_at' => null])->save();
        $url = 'http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/publishing';
        $this->actingAs($this->owner)->patchJson($url, ['published' => true])->assertUnprocessable();
        $site = $this->tenant->websites()->whereKey($this->bot->website_id)->firstOrFail();
        $this->establishWebsiteClaim($site);
        $this->revision->update(['status' => 'pending']);
        $this->patchJson($url, ['published' => true])->assertUnprocessable();
        $this->revision->update(['status' => 'ready']);
        $this->patch($url, ['published' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('published', $this->bot->fresh()->status);
        $this->actingAs(User::factory()->create())->patchJson($url, ['published' => false])->assertNotFound();
    }

    public function test_lexical_retrieval_can_find_authorized_evidence_when_semantic_search_misses(): void
    {
        $this->fakeAi();
        Http::fake(['*/points/query' => Http::response(['result' => ['points' => []]])]);
        $knowledge = app(KnowledgeRetriever::class)->retrieve($this->tenant, $this->bot->id, 'Support hours');
        $this->assertSame([$this->chunk->id], array_column($knowledge->items, 'chunk_id'));
        $this->source->update(['enabled' => false]);
        $this->assertSame([], app(KnowledgeRetriever::class)->retrieve($this->tenant, $this->bot->id, 'Support hours')->items);
    }

    public function test_query_embeddings_are_cached_but_website_evidence_is_revalidated(): void
    {
        $this->fakeAi();
        $retriever = app(KnowledgeRetriever::class);
        $first = $retriever->retrieve($this->tenant, $this->bot->id, 'Support hours');
        $retriever->retrieve($this->tenant, $this->bot->id, 'Support hours');
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/api/embed')));
        $this->source->update(['enabled' => false]);
        $this->expectException(\Throwable::class);
        $retriever->revalidate($this->tenant, $this->bot->id, $first->identities());
    }

    public function test_completion_diagnostics_contain_timings_and_reason_without_passages(): void
    {
        $this->fakeAi('{"sentences":[]}');
        $this->actingAs($this->owner)->postJson($this->previewUrl(), ['message' => 'Support hours', 'request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('evidence', false);
        $diagnostics = ChatCompletion::firstOrFail()->diagnostics;
        $this->assertArrayHasKey('retrieval_ms', $diagnostics);
        $this->assertArrayHasKey('generation_ms', $diagnostics);
        $this->assertArrayHasKey('total_ms', $diagnostics);
        $this->assertStringNotContainsString(self::TEXT, json_encode($diagnostics));
        $this->assertArrayHasKey('outcome', $diagnostics);
    }

    public function test_private_preview_answers_with_text_and_original_website_references(): void
    {
        $this->fakeAi();
        $this->actingAs($this->owner)->postJson($this->previewUrl(), ['message' => 'What are your support hours?', 'request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('message', self::TEXT.' [1]')->assertJsonPath('sources.0.url', 'https://example.com/support');
    }

    public function test_legacy_cached_reference_is_projected_without_rewriting_history_or_recharging(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $completion = ChatCompletion::firstOrFail();
        $response = $completion->response;
        $legacy = 'http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/knowledge?source='.$this->source->id.'#indexed-reference';
        $response['itechorbit']['sources'][0]['url'] = $legacy;
        $completion->update(['response' => $response]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()
            ->assertJsonPath('itechorbit.sources.0.url', 'https://example.com/support')
            ->assertJsonPath('choices.0.message.content', self::TEXT.' [1]');
        $this->actingAs($this->owner)->get('http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/conversations')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('chatbot.website_origin', 'https://example.com')
            ->where('conversations.0.response.itechorbit.sources.0.url', 'https://example.com/support'));
        $this->assertSame($legacy, $completion->fresh()->response['itechorbit']['sources'][0]['url']);
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
        Http::assertSentCount(4);
        $this->source->update(['enabled' => false]);
        $this->get('http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/conversations')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('conversations.0.response.choices.0.message.content', self::TEXT.' [1]')
            ->where('conversations.0.response.itechorbit.sources.0', ['title' => 'Support hours']));
    }

    public function test_legacy_unstructured_reference_remains_a_label_without_an_internal_link(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $completion = ChatCompletion::firstOrFail();
        $response = $completion->response;
        $response['itechorbit']['sources'] = [['title' => 'Support hours', 'url' => 'http://cloud.localhost/private/knowledge']];
        $completion->update(['response' => $response]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk()
            ->assertJsonPath('itechorbit.sources.0.title', 'Support hours')->assertJsonMissingPath('itechorbit.sources.0.url');
    }

    public function test_replay_cannot_attach_a_foreign_source_to_authorized_answer_evidence(): void
    {
        $this->fakeAi();
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertOk();
        $completion = ChatCompletion::firstOrFail();
        $response = $completion->response;
        $response['itechorbit']['sources'][0]['source_id'] = (string) Str::ulid();
        $completion->update(['response' => $response]);
        $this->postJson('http://api.localhost/v1/chat/completions', $this->body(), $this->headers())->assertConflict()->assertJsonPath('error.code', 'knowledge_changed');
        $this->assertDatabaseHas('usage_periods', ['used' => 1, 'reserved' => 0]);
    }

    public function test_cloud_indexed_record_urls_are_never_public_references_even_on_same_host(): void
    {
        config(['app.url' => 'https://EXAMPLE.com']);
        $this->source->update(['canonical_url' => 'https://example.com/organizations/org/chatbots/bot/knowledge']);
        $policy = app(WebsiteKnowledge::class);
        $site = $this->tenant->websites()->whereKey($this->bot->website_id)->firstOrFail();
        $this->assertNull($policy->reference($site, $this->source));
    }

    public function test_reference_projection_preserves_api_citation_order_and_chunk_metadata(): void
    {
        $references = [
            ['source_id' => $this->source->id, 'chunk_id' => $this->chunk->id, 'title' => 'First passage', 'url' => '/private/one'],
            ['source_id' => $this->source->id, 'chunk_id' => $this->chunk->id, 'title' => 'Second passage', 'url' => '/private/two'],
        ];
        $result = app(WebsiteReferences::class)->resolve($this->tenant, $this->bot->id, $references, [['source_id' => $this->source->id, 'chunk_id' => $this->chunk->id, 'revision_id' => $this->revision->id]]);
        $this->assertSame(['First passage', 'Second passage'], array_column($result, 'title'));
        $this->assertSame(['https://example.com/support', 'https://example.com/support'], array_column($result, 'url'));
        $this->assertSame($this->chunk->id, $result[1]['chunk_id']);
    }
}
