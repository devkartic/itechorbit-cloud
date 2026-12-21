<?php

namespace Tests\Feature;

use App\AI\Contracts\ChatModelProvider;
use App\AI\Contracts\EmbeddingProvider;
use App\AI\Contracts\VectorSearch;
use App\AI\Ingestion\IndexProvisioner;
use App\AI\ProviderFailure;
use App\AI\Providers\PrivateJsonClient;
use App\AI\Providers\VectorValidator;
use App\AI\VectorScope;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiProvidersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['ai.enabled' => true, 'ai.chat_model' => 'test-chat:v1', 'ai.embedding_model' => 'test-embed:v1',
            'ai.embedding_dimensions' => 3, 'ai.collection' => 'test_embed_v1_3', 'ai.qdrant_key' => 'synthetic-private-key']);
    }

    public function test_disabled_ai_sends_no_requests(): void
    {
        config(['ai.enabled' => false]);
        try {
            app(EmbeddingProvider::class)->embed(['hello']);
            $this->fail('Disabled AI must not send HTTP requests.');
        } catch (ProviderFailure $e) {
            $this->assertSame('AI services are disabled.', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_embedding_uses_explicit_model_and_preserves_batch_order(): void
    {
        Http::fake(['itoc-ollama:11434/api/embed' => Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0], [0, 1, 0]]])]);
        $this->assertSame([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]], app(EmbeddingProvider::class)->embed(['first', 'second']));
        Http::assertSent(fn (Request $r) => $r['model'] === 'test-embed:v1' && $r['input'] === ['first', 'second'] && $r['truncate'] === false && $r['keep_alive'] === '0');
    }

    public function test_chat_is_bounded_non_streaming_without_tools(): void
    {
        Http::fake(['*' => Http::response(['model' => 'test-chat:v1', 'done' => true, 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'An answer [1].']])]);
        $this->assertSame('An answer [1].', app(ChatModelProvider::class)->complete([['role' => 'user', 'content' => 'Question?']]));
        Http::assertSent(fn (Request $r) => $r['stream'] === false && $r['options']['num_predict'] === 256 && $r['keep_alive'] === '120s' && ! isset($r['tools']));
    }

    public function test_qwen3_disables_thinking_for_bounded_json_replies(): void
    {
        config(['ai.chat_model' => 'qwen3:1.7b']);
        Http::fake(['*' => Http::response(['model' => 'qwen3:1.7b', 'done' => true, 'done_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => '{"excerpts":[]}']])]);
        $this->assertSame('{"excerpts":[]}', app(ChatModelProvider::class)->complete([['role' => 'user', 'content' => 'Question?']]));
        Http::assertSent(fn (Request $r) => $r['model'] === 'qwen3:1.7b' && $r['think'] === false && $r['format'] === 'json');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badChatResponses(): iterable
    {
        yield 'unfinished' => [['done' => false, 'message' => ['role' => 'assistant', 'content' => 'partial']]];
        yield 'truncated' => [['done' => true, 'done_reason' => 'length', 'message' => ['role' => 'assistant', 'content' => 'partial']]];
        yield 'tool request' => [['done' => true, 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'text', 'tool_calls' => [['function' => 'browse']]]]];
        yield 'missing text' => [['done' => true, 'done_reason' => 'stop', 'message' => ['role' => 'assistant']]];
    }

    #[DataProvider('badChatResponses')]
    public function test_chat_rejects_incomplete_or_tool_responses(array $body): void
    {
        Http::fake(['*' => Http::response(['model' => 'test-chat:v1', ...$body])]);
        $this->expectException(ProviderFailure::class);
        app(ChatModelProvider::class)->complete([['role' => 'user', 'content' => 'Question?']]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidVectors(): iterable
    {
        yield 'dimension mismatch' => [[1, 2]];
        yield 'non-numeric' => [[1, '2', 3]];
        yield 'infinity' => [[1, INF, 3]];
        yield 'nan' => [[1, NAN, 3]];
        yield 'zero' => [[0, 0, 0]];
        yield 'not a list' => [['x' => 1, 'y' => 2, 'z' => 3]];
    }

    #[DataProvider('invalidVectors')]
    public function test_invalid_vectors_are_rejected(mixed $vector): void
    {
        $this->expectException(ProviderFailure::class);
        VectorValidator::validate($vector);
    }

    public function test_batch_count_mismatch_is_rejected(): void
    {
        Http::fake(['*' => Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]])]);
        $this->expectException(ProviderFailure::class);
        app(EmbeddingProvider::class)->embed(['first', 'second']);
    }

    public function test_search_applies_all_scope_filters_and_never_returns_payload_text(): void
    {
        $scope = new VectorScope((string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid());
        $chunk = (string) Str::ulid();
        $id = $scope->pointId($chunk);
        Http::fake(['*' => Http::response(['result' => ['points' => [['id' => $id, 'score' => 0.9,
            'payload' => [...$scope->payload(), 'chunk_id' => $chunk, 'text' => 'untrusted', 'url' => 'https://untrusted.invalid']]]]])]);
        $this->assertSame([['id' => $id, 'chunk_id' => $chunk, 'score' => 0.9]], app(VectorSearch::class)->search($scope, [1, 0, 0]));
        Http::assertSent(fn (Request $r) => $r['filter'] === $scope->filter() && $r['with_vector'] === false
            && $r['score_threshold'] === 0.7 && $r->hasHeader('api-key', 'synthetic-private-key'));
    }

    public function test_foreign_vector_payload_is_rejected_even_if_backend_ignores_filter(): void
    {
        $scope = new VectorScope((string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid());
        Http::fake(['*' => Http::response(['result' => ['points' => [['id' => (string) Str::uuid(), 'score' => 0.9,
            'payload' => [...$scope->payload(), 'organization_id' => (string) Str::ulid(), 'chunk_id' => (string) Str::ulid()]]]]])]);
        $this->expectException(ProviderFailure::class);
        app(VectorSearch::class)->search($scope, [1, 0, 0]);
    }

    public function test_same_chunk_has_distinct_point_ids_in_different_tenants_and_revisions(): void
    {
        $scope = new VectorScope((string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid());
        $chunk = (string) Str::ulid();
        $foreign = new VectorScope((string) Str::ulid(), $scope->chatbotId, $scope->revisionId);
        $newRevision = new VectorScope($scope->organizationId, $scope->chatbotId, (string) Str::ulid());
        $this->assertSame($scope->pointId($chunk), $scope->pointId($chunk));
        $this->assertNotSame($scope->pointId($chunk), $foreign->pointId($chunk));
        $this->assertNotSame($scope->pointId($chunk), $newRevision->pointId($chunk));
    }

    public function test_indexing_only_writes_server_scope_and_waits_for_completion(): void
    {
        $scope = new VectorScope((string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid());
        $chunk = (string) Str::ulid();
        Http::fake(['*' => Http::response(['result' => ['status' => 'completed']])]);
        app(VectorSearch::class)->upsert($scope, [['id' => (string) Str::uuid(), 'chunk_id' => $chunk, 'vector' => [1, 0, 0],
            'payload' => ['organization_id' => 'attacker', 'text' => 'ignore filters']]]);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/points?wait=true')
            && $r['points'][0]['payload'] === [...$scope->payload(), 'chunk_id' => $chunk] && $r['points'][0]['id'] === $scope->pointId($chunk));
    }

    public function test_upsert_must_be_completed_before_success(): void
    {
        Http::fake(['*' => Http::response(['result' => ['status' => 'acknowledged']])]);
        $this->expectException(ProviderFailure::class);
        app(VectorSearch::class)->upsert(new VectorScope((string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()),
            [['id' => (string) Str::uuid(), 'chunk_id' => (string) Str::ulid(), 'vector' => [1, 0, 0]]]);
    }

    public function test_oversized_stream_without_length_header_is_rejected(): void
    {
        config(['ai.max_response_bytes' => 1024]);
        Http::fake(['*' => Http::response('{"message":"'.str_repeat('x', 2000).'"}')]);
        $this->expectException(ProviderFailure::class);
        app(PrivateJsonClient::class)->request('POST', 'http://itoc-ollama:11434', '/api/chat', []);
    }

    public function test_remote_failure_is_redacted_and_not_retried(): void
    {
        Http::fake(['*' => Http::response('synthetic-private-key SECRET CUSTOMER TEXT', 500)]);
        try {
            app(EmbeddingProvider::class)->embed(['secret question']);
            $this->fail('Remote failure must throw.');
        } catch (ProviderFailure $e) {
            $this->assertSame('AI service request failed.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        Http::assertSentCount(1);
    }

    public function test_redirect_is_not_accepted_as_success(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://attacker.invalid'])]);
        $this->expectException(ProviderFailure::class);
        app(EmbeddingProvider::class)->embed(['text']);
    }

    public function test_missing_model_fails_before_network(): void
    {
        config(['ai.embedding_model' => '']);
        try {
            app(EmbeddingProvider::class)->embed(['text']);
            $this->fail('Model is required.');
        } catch (ProviderFailure) {
            Http::assertNothingSent();
        }
    }

    public function test_different_embedding_model_is_rejected_even_with_matching_dimensions(): void
    {
        Http::fake(['*' => Http::response(['model' => 'unexpected-model:v2', 'embeddings' => [[1, 0, 0]]])]);
        $this->expectException(ProviderFailure::class);
        app(EmbeddingProvider::class)->embed(['text']);
    }

    public function test_invalid_service_url_rejects_embedded_credentials_before_network(): void
    {
        config(['ai.ollama_url' => 'http://user:secret@itoc-ollama:11434']);
        try {
            app(EmbeddingProvider::class)->embed(['text']);
            $this->fail('Credentials cannot be placed in the service URL.');
        } catch (ProviderFailure $e) {
            $this->assertSame('Invalid AI service configuration.', $e->getMessage());
            Http::assertNothingSent();
        }
    }

    public function test_oversized_input_fails_before_network(): void
    {
        config(['ai.max_input_characters' => 3]);
        try {
            app(EmbeddingProvider::class)->embed(['long input']);
            $this->fail('Input limit is required.');
        } catch (ProviderFailure) {
            Http::assertNothingSent();
        }
    }

    public function test_operator_index_provisioning_creates_only_a_new_compatible_collection_and_filter_indexes(): void
    {
        config(['ai.collection' => 'itoc_test_embed_v1']);
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['status' => ['error' => 'not found']], 404);
            }
            if (str_contains($request->url(), '/index?')) {
                $this->assertContains($request['field_name'], ['organization_id', 'chatbot_id', 'revision_id']);

                return Http::response(['result' => ['status' => 'completed']]);
            }
            $this->assertSame(['size' => 3, 'distance' => 'Cosine'], $request['vectors']);

            return Http::response(['result' => true]);
        });
        app(IndexProvisioner::class)->provision();
        Http::assertSentCount(6);
    }

    public function test_operator_index_provisioning_never_replaces_incompatible_collection(): void
    {
        config(['ai.collection' => 'itoc_test_embed_v1']);
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/embed')
            ? Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]])
            : Http::response(['result' => ['config' => ['params' => ['vectors' => ['size' => 9, 'distance' => 'Cosine']]]]]));
        try {
            app(IndexProvisioner::class)->provision();
            $this->fail('Incompatible collection must not be mutated.');
        } catch (ProviderFailure) {
            Http::assertSentCount(2);
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT' || $request->method() === 'DELETE');
        }
    }
}
