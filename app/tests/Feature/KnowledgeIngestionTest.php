<?php

namespace Tests\Feature;

use App\AI\Ingestion\AuthorizedKnowledge;
use App\AI\Ingestion\KnowledgeIndexer;
use App\AI\Ingestion\KnowledgeRevisionQueue;
use App\AI\Ingestion\ManualKnowledge;
use App\AI\ProviderFailure;
use App\AI\VectorScope;
use App\Jobs\IndexKnowledge;
use App\Models\Chatbot;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Subscriptions;
use Database\Seeders\CatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class KnowledgeIngestionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Organization $tenant;

    private Chatbot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        Http::preventStrayRequests();
        Bus::fake([IndexKnowledge::class]);
        config(['queue.default' => 'database', 'ai.enabled' => true, 'ai.embedding_model' => 'test-embed:v1',
            'ai.embedding_dimensions' => 3, 'ai.collection' => 'test_embed_v1_3', 'ai.qdrant_key' => 'synthetic-key']);
        $this->owner = User::factory()->create();
        $this->tenant = Organization::create(['name' => 'Knowledge tenant']);
        $this->tenant->users()->attach($this->owner->id, ['role_id' => $this->tenant->roles()->where('key', 'owner')->firstOrFail()->id]);
        $plan = Plan::firstOrFail();
        $plan->update(['price_minor' => 1234, 'currency' => 'USD']);
        $admin = User::factory()->create();
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'platform_role_id' => PlatformRole::where('key', 'cloud_admin')->firstOrFail()->id])->save();
        app(Subscriptions::class)->request($this->tenant, $this->owner);
        $this->grantComplimentaryAccess($this->tenant);
        $website = $this->tenant->websites()->create(['name' => 'Test site', 'origin' => 'https://example.com']);
        $this->establishWebsiteClaim($website);
        $this->bot = $this->tenant->chatbots()->create(['website_id' => $website->id, 'public_id' => (string) Str::ulid(),
            'name' => 'Test assistant', 'welcome_message' => 'Welcome', 'status' => 'draft']);
    }

    private function base(): string
    {
        return 'http://cloud.localhost/organizations/'.$this->tenant->id.'/chatbots/'.$this->bot->id.'/knowledge';
    }

    private function source(string $body = 'Our support hours are 9am to 5pm.'): KnowledgeSource
    {
        return app(ManualKnowledge::class)->save($this->tenant, $this->owner, $this->bot->id, ['title' => 'Support', 'kind' => 'text', 'body' => $body]);
    }

    private function sync(KnowledgeSource $source): KnowledgeRevision
    {
        return app(ManualKnowledge::class)->sync($this->tenant, $this->owner, $this->bot->id, $source->id);
    }

    private function fakeAi(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/embed')
            ? Http::response(['model' => 'test-embed:v1', 'embeddings' => array_fill(0, count($request['input']), [1, 0, 0])])
            : Http::response(['result' => ['status' => 'completed']]));
    }

    private function index(KnowledgeRevision $revision): void
    {
        app(KnowledgeIndexer::class)->index($this->tenant->id, $revision->id);
    }

    public function test_saving_text_is_tenant_owned_and_does_not_dispatch_or_call_ai(): void
    {
        $this->actingAs($this->owner)->post($this->base(), ['title' => 'Support', 'kind' => 'text', 'body' => 'Safe text',
            'organization_id' => (string) Str::ulid(), 'active_revision_id' => (string) Str::ulid(), 'enabled' => false])->assertRedirect();
        $source = KnowledgeSource::firstOrFail();
        $this->assertSame($this->tenant->id, $source->organization_id);
        $this->assertSame($this->bot->id, $source->chatbot_id);
        $this->assertNull($source->active_revision_id);
        $this->assertTrue($source->enabled);
        $this->assertDatabaseHas('audit_events', ['action' => 'knowledge.saved', 'subject_id' => $source->id]);
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_faq_is_validated_and_normalized_without_fetching_links(): void
    {
        $source = app(ManualKnowledge::class)->save($this->tenant, $this->owner, $this->bot->id,
            ['title' => 'Delivery', 'kind' => 'faq', 'question' => 'When?', 'answer' => 'See https://127.0.0.1/private']);
        $this->assertSame("Question: When?\nAnswer: See https://127.0.0.1/private", $source->body);
        Http::assertNothingSent();
        $this->actingAs($this->owner)->postJson($this->base(), ['title' => 'FAQ', 'kind' => 'faq', 'question' => 'Question'])->assertUnprocessable();
    }

    public function test_blank_controls_and_oversized_sources_return_validation_errors(): void
    {
        $this->actingAs($this->owner)->postJson($this->base(), ['title' => 'Control', 'kind' => 'text', 'body' => "\x01\x07"])->assertUnprocessable();
        $this->postJson($this->base(), ['title' => 'Large', 'kind' => 'text', 'body' => str_repeat('x', 8001)])->assertUnprocessable();
        $this->assertDatabaseCount('pro_ac_knowledge_sources', 0);
    }

    public function test_members_can_read_but_cannot_save_sync_or_disable_sources(): void
    {
        $source = $this->source();
        $member = User::factory()->create();
        $this->tenant->users()->attach($member->id, ['role_id' => $this->tenant->roles()->where('key', 'member')->firstOrFail()->id]);
        $this->actingAs($member)->get($this->base())->assertOk()->assertInertia(fn (Assert $page) => $page->component('Knowledge')->has('sources', 1)->where('canManage', false));
        $this->postJson($this->base(), ['title' => 'New', 'kind' => 'text', 'body' => 'Text'])->assertForbidden();
        $this->patchJson($this->base().'/'.$source->id.'/enabled', ['enabled' => false])->assertForbidden();
        $this->postJson($this->base().'/'.$source->id.'/sync')->assertForbidden();
        try {
            app(ManualKnowledge::class)->save($this->tenant, $member, $this->bot->id, ['title' => 'New', 'kind' => 'text', 'body' => 'Text']);
            $this->fail('Internal service must also enforce authorization.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('pro_ac_knowledge_sources', 1);
        }
    }

    public function test_foreign_org_bot_and_source_ids_never_cross_tenant_boundaries(): void
    {
        $source = $this->source();
        $other = User::factory()->create();
        $this->actingAs($other)->get($this->base())->assertNotFound();
        $this->postJson($this->base(), ['title' => 'New', 'kind' => 'text', 'body' => 'Text'])->assertNotFound();
        $this->actingAs($this->owner)->get(str_replace($this->bot->id, (string) Str::ulid(), $this->base()))->assertNotFound();
        $this->patchJson($this->base().'/'.Str::ulid(), ['title' => 'New', 'kind' => 'text', 'body' => 'Text'])->assertNotFound();
        $this->assertSame('Support', $source->fresh()->title);
    }

    public function test_source_budget_is_organization_wide_and_disabled_sources_release_capacity(): void
    {
        $subscription = $this->tenant->subscriptions()->firstOrFail();
        $subscription->update(['limits' => [...$subscription->limits, 'indexed_pages' => 1]]);
        $source = $this->source();
        app(ManualKnowledge::class)->setEnabled($this->tenant, $this->owner, $this->bot->id, $source->id, false);

        $second = $this->source('Second source');
        $this->assertTrue($second->fresh()->enabled);
        $this->assertSame(2, KnowledgeSource::where('organization_id', $this->tenant->id)->count());
        $this->expectException(ValidationException::class);
        app(ManualKnowledge::class)->setEnabled($this->tenant, $this->owner, $this->bot->id, $source->id, true);
    }

    public function test_sync_requires_enabled_ai_and_an_async_queue(): void
    {
        $source = $this->source();
        config(['queue.default' => 'sync']);
        $this->actingAs($this->owner)->postJson($this->base().'/'.$source->id.'/sync')->assertUnprocessable();
        config(['queue.default' => 'database', 'ai.enabled' => false]);
        $this->postJson($this->base().'/'.$source->id.'/sync')->assertUnprocessable();
        $this->assertDatabaseCount('pro_ac_knowledge_revisions', 0);
        Bus::assertNothingDispatched();
    }

    public function test_sync_creates_immutable_chunks_and_dispatches_only_ids_after_commit(): void
    {
        $source = $this->source(str_repeat('Knowledge ', 350));
        $revision = $this->sync($source);
        $this->assertSame('pending', $revision->status);
        $this->assertGreaterThan(1, KnowledgeChunk::where('revision_id', $revision->id)->count());
        Bus::assertDispatched(IndexKnowledge::class, fn (IndexKnowledge $job) => $job->organizationId === $this->tenant->id && $job->revisionId === $revision->id && $job->afterCommit === true);
        $snapshot = KnowledgeChunk::where('revision_id', $revision->id)->firstOrFail()->text;
        app(ManualKnowledge::class)->save($this->tenant, $this->owner, $this->bot->id, ['title' => 'Changed', 'kind' => 'text', 'body' => 'New content'], $source->id);
        $this->assertSame($snapshot, KnowledgeChunk::where('revision_id', $revision->id)->firstOrFail()->text);
    }

    public function test_successful_indexing_promotes_once_and_unchanged_sync_reuses_revision(): void
    {
        $this->fakeAi();
        $source = $this->source();
        $revision = $this->sync($source);
        $this->index($revision);
        $this->assertSame('ready', $revision->fresh()->status);
        $this->assertSame($revision->id, $source->fresh()->active_revision_id);
        $this->assertNull($revision->fresh()->lease_token);
        Http::assertSentCount(2);
        $this->index($revision);
        $this->assertSame($revision->id, $this->sync($source)->id);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('pro_ac_knowledge_revisions', 1);
        Bus::assertDispatchedTimes(IndexKnowledge::class, 1);
    }

    public function test_failed_index_preserves_previous_revision_and_redacts_remote_errors(): void
    {
        $this->fakeAi();
        $source = $this->source();
        $good = $this->sync($source);
        $this->index($good);
        app(ManualKnowledge::class)->save($this->tenant, $this->owner, $this->bot->id, ['title' => 'Updated', 'kind' => 'text', 'body' => 'PRIVATE NEW TEXT'], $source->id);
        $next = $this->sync($source);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('PRIVATE NEW TEXT synthetic-key', 500)]);
        try {
            $this->index($next);
            $this->fail('Index failure must throw a safe exception.');
        } catch (ProviderFailure $e) {
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertSame('failed', $next->fresh()->status);
        $this->assertSame('index_failed', $next->fresh()->failure_code);
        $this->assertSame($good->id, $source->fresh()->active_revision_id);
        $this->fakeAi();
        $retry = $this->sync($source);
        $this->assertSame($next->id, $retry->id);
        $this->index($retry);
        $this->assertSame($next->id, $source->fresh()->active_revision_id);
    }

    public function test_edit_during_remote_indexing_prevents_stale_promotion(): void
    {
        $source = $this->source();
        $revision = $this->sync($source);
        Http::fake(function (Request $request) use ($source) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            app(ManualKnowledge::class)->save($this->tenant, $this->owner, $this->bot->id, ['title' => 'Changed mid-sync', 'kind' => 'text', 'body' => 'Newest content'], $source->id);

            return Http::response(['result' => ['status' => 'completed']]);
        });
        $this->index($revision);
        $this->assertSame('obsolete', $revision->fresh()->status);
        $this->assertNull($source->fresh()->active_revision_id);
    }

    public function test_changed_embedding_identity_makes_queued_revision_obsolete_without_ai_calls(): void
    {
        $revision = $this->sync($this->source());
        config(['ai.collection' => 'new_index_v2']);
        $this->index($revision);
        $this->assertSame('obsolete', $revision->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_suspension_while_indexing_prevents_promotion(): void
    {
        $source = $this->source();
        $revision = $this->sync($source);
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            $this->tenant->subscriptions()->update(['status' => 'suspended']);

            return Http::response(['result' => ['status' => 'completed']]);
        });
        $this->index($revision);
        $this->assertSame('failed', $revision->fresh()->status);
        $this->assertNull($source->fresh()->active_revision_id);
    }

    public function test_expired_worker_lease_cannot_promote_and_is_reclaimable(): void
    {
        $source = $this->source();
        $revision = $this->sync($source);
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            $this->travel(241)->seconds();

            return Http::response(['result' => ['status' => 'completed']]);
        });
        $this->index($revision);
        $this->assertNull($source->fresh()->active_revision_id);
        $this->fakeAi();
        $this->index($revision);
        $this->assertSame('ready', $revision->fresh()->status);
    }

    public function test_foreign_revision_id_cannot_be_indexed_under_another_tenant(): void
    {
        $revision = $this->sync($this->source());
        $foreign = Organization::create(['name' => 'Foreign']);
        $this->expectException(ModelNotFoundException::class);
        app(KnowledgeIndexer::class)->index($foreign->id, $revision->id);
    }

    public function test_authoritative_resolver_loads_sql_content_and_original_website_reference_only(): void
    {
        $this->fakeAi();
        $source = $this->source();
        $source->update(['kind' => 'website', 'canonical_url' => 'https://example.com/support']);
        $this->establishWebsiteClaim($this->tenant->websites()->whereKey($this->bot->website_id)->firstOrFail());
        $revision = app(KnowledgeRevisionQueue::class)->enqueue($this->tenant, $this->bot->id, $source->id, fromCrawl: true);
        $this->index($revision);
        $scope = new VectorScope($this->tenant->id, $this->bot->id, $revision->id);
        $chunk = KnowledgeChunk::where('revision_id', $revision->id)->firstOrFail();
        $hits = [['id' => $scope->pointId($chunk->id), 'chunk_id' => $chunk->id, 'score' => 0.9]];
        $evidence = app(AuthorizedKnowledge::class)->resolve($this->tenant, $scope, $hits);
        $this->assertSame($chunk->text, $evidence[0]['text']);
        $this->assertSame($source->id, $evidence[0]['source_id']);
        $this->assertSame('https://example.com/support', $evidence[0]['reference']);
        app(ManualKnowledge::class)->setEnabled($this->tenant, $this->owner, $this->bot->id, $source->id, false);
        $this->expectException(ModelNotFoundException::class);
        app(AuthorizedKnowledge::class)->resolve($this->tenant, $scope, $hits);
    }

    public function test_resolver_rejects_a_chunk_from_another_revision(): void
    {
        $this->fakeAi();
        $source = $this->source();
        $source->update(['kind' => 'website', 'canonical_url' => 'https://example.com/support']);
        $this->establishWebsiteClaim($this->tenant->websites()->whereKey($this->bot->website_id)->firstOrFail());
        $revision = app(KnowledgeRevisionQueue::class)->enqueue($this->tenant, $this->bot->id, $source->id, fromCrawl: true);
        $this->index($revision);
        $other = $this->sync($this->source('Other source'));
        $this->index($other);
        $scope = new VectorScope($this->tenant->id, $this->bot->id, $revision->id);
        $foreignChunk = KnowledgeChunk::where('revision_id', $other->id)->firstOrFail();
        $this->expectException(ProviderFailure::class);
        app(AuthorizedKnowledge::class)->resolve($this->tenant, $scope,
            [['id' => $scope->pointId($foreignChunk->id), 'chunk_id' => $foreignChunk->id, 'score' => 0.9]]);
    }

    public function test_database_rejects_active_revision_from_another_source(): void
    {
        $first = $this->source();
        $other = $this->sync($this->source('Other source'));
        $this->expectException(QueryException::class);
        $first->update(['active_revision_id' => $other->id]);
    }

    public function test_expired_or_replaced_lease_cannot_activate_a_late_worker(): void
    {
        $source = $this->source();
        $revision = app(KnowledgeRevisionQueue::class)->enqueue($this->tenant, $this->bot->id, $source->id, fromCrawl: true);
        Http::fake(function (Request $request) use ($revision) {
            if (str_ends_with($request->url(), '/api/embed')) {
                return Http::response(['model' => 'test-embed:v1', 'embeddings' => [[1, 0, 0]]]);
            }
            $revision->update(['lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinutes(4)]);

            return Http::response(['result' => ['status' => 'completed']]);
        });
        $this->index($revision);
        $this->assertNull($source->fresh()->active_revision_id);
        $this->assertSame('indexing', $revision->fresh()->status);
    }

    public function test_reference_shows_indexed_snapshot_after_edit_and_rejects_retired_revision(): void
    {
        $this->fakeAi();
        $source = $this->source();
        $old = $this->sync($source);
        $this->index($old);
        app(ManualKnowledge::class)->save($this->tenant, $this->owner, $this->bot->id, ['title' => 'New title', 'kind' => 'text', 'body' => 'Replacement text'], $source->id);
        $url = $this->base().'?source='.$source->id.'&revision='.$old->id;
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reference.title', 'Support')->where('reference.excerpts.0', 'Our support hours are 9am to 5pm.')->where('sources.0.body', 'Replacement text'));
        $this->index($this->sync($source));
        $this->get($url)->assertNotFound();
    }

    public function test_queue_visibility_timeout_cannot_be_shorter_than_indexing_lease(): void
    {
        $source = $this->source();
        config(['queue.connections.database.retry_after' => 90]);
        $this->expectException(ValidationException::class);
        $this->sync($source);
    }

    public function test_sync_rate_limit_is_shared_by_the_organization(): void
    {
        $source = $this->source();
        $this->actingAs($this->owner);
        for ($i = 0; $i < 5; $i++) {
            $this->post($this->base().'/'.$source->id.'/sync')->assertRedirect();
        }
        $otherAdmin = User::factory()->create();
        $this->tenant->users()->attach($otherAdmin->id, ['role_id' => $this->tenant->roles()->where('key', 'admin')->firstOrFail()->id]);
        $this->actingAs($otherAdmin)->postJson($this->base().'/'.$source->id.'/sync')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('pro_ac_knowledge_revisions', 1);
    }

    public function test_source_view_is_paginated_and_reference_filter_is_tenant_scoped(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $last = $this->source('Source '.$i);
        }
        $this->actingAs($this->owner)->get($this->base())->assertOk()->assertInertia(fn (Assert $page) => $page->has('sources', 20)->where('pagination.total', 21));
        $this->get($this->base().'?source='.$last->id)->assertOk()->assertInertia(fn (Assert $page) => $page->has('sources', 1)->where('sources.0.id', $last->id));
        $this->get($this->base().'?source='.Str::ulid())->assertOk()->assertInertia(fn (Assert $page) => $page->has('sources', 0));
    }

    public function test_long_website_pages_index_in_bounded_batches_and_promote_atomically(): void
    {
        $this->fakeAi();
        $source = $this->source();
        $body = str_repeat("A long public paragraph about our published services and customer support.\n", 420);
        $source->update(['kind' => 'website', 'body' => $body, 'content_hash' => hash('sha256', $body)]);
        $revision = app(KnowledgeRevisionQueue::class)->enqueue($this->tenant, $this->bot->id, $source->id, true);
        $this->assertGreaterThan(10, KnowledgeChunk::where('revision_id', $revision->id)->count());
        $this->index($revision);
        $this->assertSame('ready', $revision->fresh()->status);
        $this->assertSame($revision->id, $source->fresh()->active_revision_id);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/embed') && count($request['input']) <= 8);
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/api/embed')) {
                $this->assertLessThanOrEqual(8, count($request['input']));
                $this->assertLessThanOrEqual(24000, array_sum(array_map('mb_strlen', $request['input'])));
            }
        }
    }
}
