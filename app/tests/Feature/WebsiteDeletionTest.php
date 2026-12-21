<?php

namespace Tests\Feature;

use App\AI\Contracts\EmbeddingProvider;
use App\AI\Contracts\VectorSearch;
use App\AI\Contracts\WebsiteVectorPurger;
use App\AI\Ingestion\KnowledgeIndexer;
use App\AI\Ingestion\ManualKnowledge;
use App\AI\ProviderFailure;
use App\AI\Providers\QdrantWebsitePurger;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Domain\Websites\WebsiteDeletion;
use App\Jobs\IndexKnowledge;
use App\Jobs\PurgeWebsiteArtifacts;
use App\Models\Chatbot;
use App\Models\ChatCompletion;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteCleanupTask;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WebsiteDeletionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private User $admin;

    private Plan $plan;

    private Website $first;

    private Website $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->org = Organization::create(['name' => 'Two website customer']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->first = $this->org->websites()->create(['name' => 'Website A', 'origin' => 'https://first.example.com']);
        $this->second = $this->org->websites()->create(['name' => 'Website B', 'origin' => 'https://second.example.com']);
        $this->plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($this->plan, ProductCatalog::defaults(1, 10), 1000, 'USD');
        $this->plan->update(['is_active' => true, 'is_public' => true, 'is_purchasable' => true]);
    }

    private function purchase(Website $site): PurchaseRequest
    {
        return app(Purchases::class)->request($this->org, $this->owner, $this->plan, 'purchase-'.$site->id, null, $site->id);
    }

    private function approve(PurchaseRequest $purchase): void
    {
        app(Purchases::class)->submit($this->org, $this->owner, $purchase->id, 'bank', 'reference-'.$purchase->id);
        app(Purchases::class)->review($this->admin, $purchase->id, 'approved', 'Verified individual website payment', 'bank', 'transaction-'.$purchase->id, 1000, 'USD');
    }

    private function bot(Website $site): Chatbot
    {
        $this->establishWebsiteClaim($site);

        return $this->org->chatbots()->create(['website_id' => $site->id, 'name' => $site->name.' Assistant', 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome', 'status' => 'published']);
    }

    public function test_deletion_removes_site_content_and_retains_financial_history(): void
    {
        $first = $this->purchase($this->first);
        $second = $this->purchase($this->second);
        $this->approve($first);
        $this->approve($second);
        $bot = $this->bot($this->first);
        $other = $this->bot($this->second);
        $ledger = app(UsageLedger::class);
        $reservationA = $ledger->reserve($this->org, 'pending-a', 'question-a', $this->first->id);
        $reservationB = $ledger->reserve($this->org, 'pending-b', 'question-b', $this->second->id);
        $this->org->apiKeys()->create(['website_id' => $this->first->id, 'name' => 'A', 'token_hash' => hash('sha256', 'unique-a'), 'scopes' => ['usage:read'], 'expires_at' => now()->addDay()]);
        $result = app(WebsiteDeletion::class)->delete($this->org, $this->first, $this->owner, $this->first->origin);
        $this->assertSame(1, $result['removed']['websites']);
        $this->assertDatabaseMissing('websites', ['id' => $this->first->id]);
        $this->assertDatabaseMissing('pro_ac_chatbots', ['id' => $bot->id]);
        $this->assertDatabaseHas('purchase_requests', ['id' => $first->id]);
        $this->assertDatabaseHas('organization_products', ['id' => $first->organization_product_id, 'website_id' => null, 'state' => 'retired']);
        $this->assertDatabaseCount('payment_transactions', 2);
        $this->assertDatabaseHas('usage_reservations', ['id' => $reservationA->id]);
        $this->assertDatabaseHas('usage_reservations', ['id' => $reservationB->id]);
        $this->assertSame(2, $this->org->usagePeriods()->join('usage_reservations', 'usage_periods.id', '=', 'usage_reservations.usage_period_id')->count());
        $this->assertDatabaseCount('retired_payment_identities', 1);
        $this->assertDatabaseCount('consumed_website_trials', 1);
        $this->assertDatabaseHas('websites', ['id' => $this->second->id]);
        $this->assertDatabaseHas('pro_ac_chatbots', ['id' => $other->id]);
        $this->assertDatabaseHas('purchase_requests', ['id' => $second->id]);
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);
        $this->assertDatabaseHas('plans', ['id' => $this->plan->id]);
        $this->assertDatabaseHas('organizations', ['id' => $this->org->id]);
        foreach (['outbox_events', 'audit_events'] as $table) {
            $this->assertTrue(DB::table($table)->where('subject_id', $first->id)->exists());
        }
    }

    public function test_confirmation_mismatch_is_atomic(): void
    {
        $purchase = $this->purchase($this->first);
        try {
            app(WebsiteDeletion::class)->delete($this->org, $this->first, $this->owner, $this->second->origin);
            $this->fail('Wrong origin accepted');
        } catch (ValidationException) {
            $this->assertDatabaseHas('websites', ['id' => $this->first->id]);
            $this->assertDatabaseHas('purchase_requests', ['id' => $purchase->id]);
        }
    }

    public function test_cloud_governance_and_other_organizations_cannot_delete_private_website(): void
    {
        foreach ([$this->admin, User::factory()->create()] as $actor) {
            try {
                app(WebsiteDeletion::class)->delete($this->org, $this->first, $actor, $this->first->origin);
                $this->fail('Non-member deleted private website');
            } catch (AuthorizationException) {
                $this->assertDatabaseHas('websites', ['id' => $this->first->id]);
            }
        }
    }

    public function test_owner_can_delete_unpaid_site_and_http_requires_confirmation(): void
    {
        $this->actingAs($this->owner)->delete('/organizations/'.$this->org->id.'/websites/'.$this->first->id, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->actingAs($this->owner)->delete('/organizations/'.$this->org->id.'/websites/'.$this->first->id, ['confirmation' => $this->first->origin])->assertRedirect();
        $this->assertDatabaseMissing('websites', ['id' => $this->first->id]);
        $this->assertDatabaseHas('websites', ['id' => $this->second->id]);
    }

    public function test_deleted_paid_site_cannot_restart_free_trial(): void
    {
        $this->approve($this->purchase($this->first));
        app(WebsiteDeletion::class)->delete($this->org, $this->first, $this->owner, $this->first->origin);
        $replacement = $this->org->websites()->create(['name' => 'New registration', 'origin' => $this->first->origin]);
        $this->expectException(ValidationException::class);
        app(ProductAccess::class)->trial($this->org, $this->owner, $replacement->id);
    }

    public function test_cleanup_retries_and_preserves_shared_evidence(): void
    {
        Storage::fake('local');
        $path = 'organizations/'.$this->org->id.'/payments/removed.pdf';
        Storage::disk('local')->put($path, 'evidence');
        $bot = $this->bot($this->first);
        $task = WebsiteCleanupTask::create(['organization_id' => $this->org->id, 'payload' => ['vectors' => ['collection_v1' => [$bot->id]], 'files' => [$path]], 'available_at' => now()]);
        $this->assertStringNotContainsString($bot->id, DB::table('website_cleanup_tasks')->where('id', $task->id)->value('payload'));
        $purger = \Mockery::mock(WebsiteVectorPurger::class);
        $purger->shouldReceive('purge')->once()->with($this->org->id, 'collection_v1', [$bot->id])->andThrow(new \RuntimeException('down'));
        try {
            (new PurgeWebsiteArtifacts($task->id))->handle($purger);
            $this->fail('Unavailable provider reported success');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('website_cleanup_tasks', ['id' => $task->id, 'attempts' => 1]);
            Storage::disk('local')->assertExists($path);
        }
        $this->travel(6)->minutes();
        $purger = \Mockery::mock(WebsiteVectorPurger::class);
        $purger->shouldReceive('purge')->once()->with($this->org->id, 'collection_v1', [$bot->id]);
        (new PurgeWebsiteArtifacts($task->id))->handle($purger);
        $this->assertDatabaseMissing('website_cleanup_tasks', ['id' => $task->id]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_knowledge_cleanup_is_scoped_and_waits_for_indexing_lease(): void
    {
        Bus::fake();
        $a = $this->bot($this->first);
        $b = $this->bot($this->second);
        $revisions = [];
        foreach ([$a, $b] as $bot) {
            $hash = hash('sha256', $bot->id);
            $source = KnowledgeSource::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'kind' => 'text', 'title' => 'Private content', 'body' => 'Private content', 'content_hash' => $hash]);
            $revision = KnowledgeRevision::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'source_id' => $source->id, 'title' => 'Private content', 'content_hash' => $hash, 'fingerprint' => $hash, 'embedding_model' => 'fixture', 'dimensions' => 3, 'collection' => 'shared_collection', 'status' => 'indexing', 'lease_expires_at' => now()->addMinutes(2)]);
            $source->update(['active_revision_id' => $revision->id]);
            KnowledgeChunk::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'revision_id' => $revision->id, 'position' => 0, 'text' => 'Private content', 'content_hash' => $hash]);
            $revisions[] = $revision;
        }
        $result = app(WebsiteDeletion::class)->delete($this->org, $this->first, $this->owner, $this->first->origin);
        $this->assertTrue($result['cleanup_pending']);
        $this->assertDatabaseMissing('pro_ac_knowledge_revisions', ['id' => $revisions[0]->id]);
        $this->assertDatabaseHas('pro_ac_knowledge_revisions', ['id' => $revisions[1]->id]);
        $this->assertDatabaseCount('pro_ac_knowledge_chunks', 1);
        $task = WebsiteCleanupTask::firstOrFail();
        $this->assertSame(['shared_collection' => [$a->id]], $task->payload['vectors']);
        $this->assertTrue($task->available_at->greaterThanOrEqualTo($revisions[0]->lease_expires_at->addSeconds(10)));
    }

    public function test_vector_purge_requires_both_organization_and_assistant_even_if_ai_disabled(): void
    {
        config(['ai.enabled' => false, 'ai.qdrant_key' => 'fixture-only', 'ai.qdrant_url' => 'http://itoc-qdrant:6333']);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['result' => ['status' => 'completed']]));
        $id = (string) Str::ulid();
        app(QdrantWebsitePurger::class)->purge($this->org->id, 'shared_collection', [$id]);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['filter']['must'] === [
            ['key' => 'organization_id', 'match' => ['value' => $this->org->id]],
            ['key' => 'chatbot_id', 'match' => ['any' => [$id]]],
        ]);
        Http::assertSentCount(2);
    }

    public function test_cross_site_completion_is_retained_with_retired_usage_history(): void
    {
        $purchase = $this->purchase($this->first);
        $this->approve($purchase);
        $bot = $this->bot($this->second);
        $reservation = app(UsageLedger::class)->reserve($this->org, 'inconsistent-legacy', 'question', $this->first->id);
        $completion = ChatCompletion::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'reservation_id' => $reservation->id, 'question' => 'Legacy cross-site reference']);
        app(WebsiteDeletion::class)->delete($this->org, $this->first, $this->owner, $this->first->origin);
        $this->assertDatabaseMissing('websites', ['id' => $this->first->id]);
        $this->assertDatabaseHas('pro_ac_chat_completions', ['id' => $completion->id]);
        $this->assertDatabaseHas('usage_reservations', ['id' => $reservation->id]);
        $this->assertDatabaseHas('purchase_requests', ['id' => $purchase->id]);
        $this->assertDatabaseHas('payment_transactions', ['purchase_request_id' => $purchase->id]);
    }

    public function test_stale_index_job_does_not_recreate_deleted_knowledge(): void
    {
        Http::preventStrayRequests();
        $indexer = app(KnowledgeIndexer::class);
        (new IndexKnowledge($this->org->id, (string) Str::ulid()))->handle($indexer);
        $this->assertDatabaseCount('pro_ac_knowledge_revisions', 0);
    }

    public function test_deletion_during_indexing_does_not_leave_failed_queue_references(): void
    {
        Bus::fake();
        config(['ai.enabled' => true, 'queue.default' => 'database', 'queue.connections.database.retry_after' => 300, 'ai.embedding_model' => 'fixture:v1', 'ai.embedding_dimensions' => 3, 'ai.collection' => 'fixture_v1', 'ai.qdrant_key' => 'fixture-only']);
        $this->approve($this->purchase($this->first));
        $bot = $this->bot($this->first);
        $knowledge = app(ManualKnowledge::class);
        $source = $knowledge->save($this->org, $this->owner, $bot->id, ['kind' => 'text', 'title' => 'Reference', 'body' => 'Private website reference content.']);
        $revision = $knowledge->sync($this->org, $this->owner, $bot->id, $source->id);
        $embeddings = \Mockery::mock(EmbeddingProvider::class);
        $embeddings->shouldReceive('embed')->once()->andReturnUsing(function () {
            app(WebsiteDeletion::class)->delete($this->org, $this->first, $this->owner, $this->first->origin);
            throw new ProviderFailure('Provider interrupted after removal');
        });
        $vectors = \Mockery::mock(VectorSearch::class);
        $vectors->shouldNotReceive('upsert');
        $indexer = new KnowledgeIndexer($embeddings, $vectors, app(Subscriptions::class));
        (new IndexKnowledge($this->org->id, $revision->id))->handle($indexer);
        $this->assertDatabaseMissing('websites', ['id' => $this->first->id]);
        $this->assertDatabaseMissing('pro_ac_knowledge_revisions', ['id' => $revision->id]);
        $this->assertDatabaseHas('websites', ['id' => $this->second->id]);
    }
}
