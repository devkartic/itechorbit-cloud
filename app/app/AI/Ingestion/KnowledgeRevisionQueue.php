<?php

namespace App\AI\Ingestion;

use App\Jobs\IndexKnowledge;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Services\Audit;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class KnowledgeRevisionQueue
{
    public function __construct(private Subscriptions $subscriptions, private TextChunker $chunker) {}

    public function enqueue(Organization $tenant, string $chatbotId, string $sourceId, bool $fromCrawl = false): KnowledgeRevision
    {
        return DB::transaction(function () use ($tenant, $chatbotId, $sourceId, $fromCrawl): KnowledgeRevision {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $source = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)->whereKey($sourceId)->firstOrFail();
            $this->subscriptions->forBot($tenant, $chatbotId);
            if ($source->kind === 'website' && ! $fromCrawl) {
                throw ValidationException::withMessages(['knowledge' => 'Use Synchronize website to refresh public pages before indexing them.']);
            }
            if (! $source->enabled) {
                throw ValidationException::withMessages(['knowledge' => 'Enable this source before indexing.']);
            }
            // Never run CPU-heavy indexing inside a web request's transaction.
            if (! in_array(config('queue.default'), ['redis', 'database'], true)) {
                throw ValidationException::withMessages(['knowledge' => 'Knowledge sync requires an asynchronous Redis or database queue.']);
            }
            if ((int) config('queue.connections.'.config('queue.default').'.retry_after') < 300) {
                throw ValidationException::withMessages(['knowledge' => 'Knowledge indexing requires a queue retry interval of at least 300 seconds.']);
            }
            $identity = IndexIdentity::configured();
            $fingerprint = $identity->fingerprint($source->content_hash);
            $revision = KnowledgeRevision::where('organization_id', $tenant->id)->where('source_id', $source->id)->where('fingerprint', $fingerprint)->first();
            if ($revision?->status === 'ready') {
                $source->update(['active_revision_id' => $revision->id]);
                Audit::record(null, $tenant, 'knowledge.index_reused', $revision->id);

                return $revision;
            }
            if ($revision?->status === 'indexing' && $revision->lease_expires_at?->isFuture()) {
                return $revision;
            }
            if (! $revision) {
                $revision = KnowledgeRevision::create(['organization_id' => $tenant->id, 'chatbot_id' => $chatbotId, 'source_id' => $source->id,
                    'title' => $source->title, 'content_hash' => $source->content_hash, 'fingerprint' => $fingerprint,
                    'embedding_model' => $identity->model, 'dimensions' => $identity->dimensions, 'collection' => $identity->collection, 'status' => 'pending']);
                foreach ($this->chunker->split($source->body) as $chunk) {
                    KnowledgeChunk::create(['organization_id' => $tenant->id, 'chatbot_id' => $chatbotId, 'revision_id' => $revision->id,
                        'position' => $chunk['position'], 'text' => $chunk['text'], 'content_hash' => $chunk['hash']]);
                }
            } else {
                $revision->update(['status' => 'pending', 'failure_code' => null, 'lease_token' => null, 'lease_expires_at' => null]);
            }
            // Dispatch again on an explicit retry: a previous broker publish may have failed.
            IndexKnowledge::dispatch($tenant->id, $revision->id)->afterCommit();
            Audit::record(null, $tenant, 'knowledge.sync_requested', $revision->id);

            return $revision;
        }, 3);
    }
}
