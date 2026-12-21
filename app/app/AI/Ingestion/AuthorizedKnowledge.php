<?php

namespace App\AI\Ingestion;

use App\AI\ProviderFailure;
use App\AI\Rag\WebsiteKnowledge;
use App\AI\VectorScope;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Services\Subscriptions;

final readonly class AuthorizedKnowledge
{
    public function __construct(private Subscriptions $subscriptions) {}

    /**
     * Caller must already authenticate the tenant and authorize the chatbot.
     *
     * @param  list<array{id: string, chunk_id: string, score: float}>  $hits
     * @return list<array{chunk_id: string, source_id: string, title: string, text: string, reference: string}>
     */
    public function resolve(Organization $tenant, VectorScope $scope, array $hits): array
    {
        if ($tenant->id !== $scope->organizationId || count($hits) > 10) {
            throw new ProviderFailure('Unauthorized knowledge scope.');
        }
        $this->subscriptions->forBot($tenant, $scope->chatbotId);
        $tenant->chatbots()->whereKey($scope->chatbotId)->firstOrFail();
        $revision = KnowledgeRevision::where('organization_id', $tenant->id)->where('chatbot_id', $scope->chatbotId)
            ->whereKey($scope->revisionId)->where('status', 'ready')->firstOrFail();
        $source = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $scope->chatbotId)
            ->whereKey($revision->source_id)->where('enabled', true)->where('active_revision_id', $revision->id)->firstOrFail();
        $policy = app(WebsiteKnowledge::class);
        $website = $policy->website($tenant, $scope->chatbotId);
        if (! $policy->contains($website, $source)) {
            throw new ProviderFailure('Answers require current verified knowledge from this AI Assistant website.');
        }
        // A collection/model migration invalidates old retrieval before it can enter a prompt.
        if (IndexIdentity::configured()->fingerprint($revision->content_hash) !== $revision->fingerprint) {
            throw new ProviderFailure('Knowledge index requires synchronization.');
        }
        $chunks = KnowledgeChunk::where('organization_id', $tenant->id)->where('chatbot_id', $scope->chatbotId)
            ->where('revision_id', $revision->id)->whereIn('id', array_column($hits, 'chunk_id'))->get()->keyBy('id');
        $evidence = [];
        $seen = [];
        foreach ($hits as $hit) {
            $chunk = $chunks->get($hit['chunk_id']);
            if (! $chunk || $hit['id'] !== $scope->pointId($hit['chunk_id']) || isset($seen[$chunk->id])
                || ! hash_equals($chunk->content_hash, hash('sha256', $chunk->text))) {
                throw new ProviderFailure('Unauthorized or invalid knowledge chunk.');
            }
            $seen[$chunk->id] = true;
            $evidence[] = ['chunk_id' => $chunk->id, 'source_id' => $source->id, 'title' => $revision->title, 'text' => $chunk->text,
                'reference' => $policy->reference($website, $source) ?? ''];
        }

        return $evidence;
    }
}
