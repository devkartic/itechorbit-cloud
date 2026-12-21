<?php

namespace App\AI\Ingestion;

use App\AI\Contracts\EmbeddingProvider;
use App\AI\Contracts\VectorSearch;
use App\AI\ProviderFailure;
use App\AI\Providers\VectorValidator;
use App\AI\VectorScope;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Services\Access;
use App\Services\ProductWebsite;
use App\Services\Subscriptions;
use App\Support\InferenceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class KnowledgeIndexer
{
    public function __construct(private EmbeddingProvider $embeddings, private VectorSearch $vectors, private Subscriptions $subscriptions) {}

    public function index(string $organizationId, string $revisionId): void
    {
        $claim = $this->claim($organizationId, $revisionId);
        if ($claim === null) {
            return;
        }
        [$revision, $token] = $claim;
        app(InferenceContext::class)->setRevision($revision);
        try {
            $identity = IndexIdentity::configured();
            if ($identity->fingerprint($revision->content_hash) !== $revision->fingerprint) {
                $this->finish($revision, $token, 'obsolete', 'index_changed');

                return;
            }
            $chunks = KnowledgeChunk::where('organization_id', $organizationId)->where('chatbot_id', $revision->chatbot_id)
                ->where('revision_id', $revisionId)->orderBy('position')->get();
            if ($chunks->isEmpty() || $chunks->count() > 64) {
                throw new ProviderFailure('Invalid knowledge chunk snapshot.');
            }
            $scope = new VectorScope($organizationId, $revision->chatbot_id, $revisionId);
            foreach ($chunks->chunk(8) as $batch) {
                $texts = [];
                foreach ($batch as $chunk) {
                    if (! hash_equals($chunk->content_hash, hash('sha256', $chunk->text))) {
                        throw new ProviderFailure('Invalid knowledge chunk snapshot.');
                    }
                    $texts[] = EmbeddingInput::document($revision->title."\n".$chunk->text);
                }
                $vectors = $this->embeddings->embed($texts);
                if (count($vectors) !== $batch->count()) {
                    throw new ProviderFailure('Incomplete knowledge embeddings.');
                }
                $points = [];
                foreach ($batch->values() as $i => $chunk) {
                    $points[] = ['chunk_id' => $chunk->id, 'vector' => VectorValidator::validate($vectors[$i])];
                }
                $this->vectors->upsert($scope, $points);
            }
            // All remote I/O is outside SQL locks. A fenced promotion prevents late workers
            // from replacing newer revisions after a lease expires, edit, or cancellation.
            DB::transaction(function () use ($revision, $token): void {
                $tenant = Organization::whereKey($revision->organization_id)->lockForUpdate()->firstOrFail();
                $current = KnowledgeRevision::where('organization_id', $tenant->id)->whereKey($revision->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== 'indexing' || $current->lease_token !== $token || ! $current->lease_expires_at?->isFuture()) {
                    return;
                }
                $source = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $revision->chatbot_id)->whereKey($revision->source_id)->firstOrFail();
                try {
                    $this->subscriptions->forBot($tenant, $revision->chatbot_id);
                    app(Access::class)->requireRuntime($tenant, 'knowledge.sync', app(ProductWebsite::class)->botWebsite($tenant, $revision->chatbot_id));
                    $identity = IndexIdentity::configured();
                } catch (ValidationException) {
                    $this->finish($revision, $token, 'failed', 'access_or_config_changed');

                    return;
                }
                if (! $source->enabled || $source->content_hash !== $revision->content_hash || $identity->fingerprint($source->content_hash) !== $revision->fingerprint) {
                    $this->finish($revision, $token, 'obsolete', 'source_changed');

                    return;
                }
                $this->finish($revision, $token, 'ready');
                $source->update(['active_revision_id' => $revision->id]);
            }, 3);
        } catch (Throwable) {
            $this->finish($revision, $token, 'failed', 'index_failed');
            // No source text or provider exception chain in queue/failed-job logs.
            throw new ProviderFailure('Knowledge indexing failed; retry after checking the private AI services.');
        } finally {
            app(InferenceContext::class)->clear();
        }
    }

    /** @return array{KnowledgeRevision, string}|null */
    private function claim(string $organizationId, string $revisionId): ?array
    {
        return DB::transaction(function () use ($organizationId, $revisionId): ?array {
            $tenant = Organization::whereKey($organizationId)->lockForUpdate()->firstOrFail();
            $revision = KnowledgeRevision::where('organization_id', $organizationId)->whereKey($revisionId)->lockForUpdate()->firstOrFail();
            if (in_array($revision->status, ['ready', 'obsolete'], true)) {
                return null;
            }
            if ($revision->status === 'indexing' && $revision->lease_expires_at?->isFuture()) {
                throw new ProviderFailure('Knowledge indexing is already in progress.');
            }
            $source = KnowledgeSource::where('organization_id', $organizationId)->where('chatbot_id', $revision->chatbot_id)->whereKey($revision->source_id)->firstOrFail();
            if (! $source->enabled || $source->content_hash !== $revision->content_hash) {
                $revision->update(['status' => 'obsolete', 'failure_code' => 'source_changed', 'finished_at' => now()]);

                return null;
            }
            try {
                $this->subscriptions->forBot($tenant, $revision->chatbot_id);
                app(Access::class)->requireRuntime($tenant, 'knowledge.sync', app(ProductWebsite::class)->botWebsite($tenant, $revision->chatbot_id));
            } catch (ValidationException) {
                $revision->update(['status' => 'failed', 'failure_code' => 'subscription_inactive', 'finished_at' => now()]);

                return null;
            }
            $token = (string) Str::uuid();
            $revision->update(['status' => 'indexing', 'failure_code' => null, 'lease_token' => $token,
                'lease_expires_at' => now()->addSeconds(240), 'finished_at' => null]);

            return [$revision, $token];
        }, 3);
    }

    private function finish(KnowledgeRevision $revision, string $token, string $status, ?string $code = null): void
    {
        KnowledgeRevision::where('organization_id', $revision->organization_id)->whereKey($revision->id)
            ->where('status', 'indexing')->where('lease_token', $token)
            ->update(['status' => $status, 'failure_code' => $code, 'lease_token' => null, 'lease_expires_at' => null, 'finished_at' => now()]);
    }
}
