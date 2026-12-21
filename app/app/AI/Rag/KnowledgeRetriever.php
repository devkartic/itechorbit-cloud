<?php

namespace App\AI\Rag;

use App\AI\Contracts\EmbeddingProvider;
use App\AI\Contracts\VectorSearch;
use App\AI\Ingestion\AuthorizedKnowledge;
use App\AI\Ingestion\EmbeddingInput;
use App\AI\Ingestion\IndexIdentity;
use App\AI\ProviderFailure;
use App\AI\VectorScope;
use App\Domain\Entitlements\ServingAllowance;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Support\InferenceContext;
use Illuminate\Support\Facades\Cache;

final readonly class KnowledgeRetriever
{
    public function __construct(private EmbeddingProvider $embeddings, private VectorSearch $vectors,
        private AuthorizedKnowledge $knowledge) {}

    public function retrieve(Organization $tenant, string $chatbotId, string $question): RetrievedEvidence
    {
        $tenant->chatbots()->whereKey($chatbotId)->firstOrFail();
        app(ServingAllowance::class)->assertWithinLimit($tenant, $chatbotId);
        $identity = IndexIdentity::configured();
        $policy = app(WebsiteKnowledge::class);
        $website = $policy->website($tenant, $chatbotId);
        if (! $website) {
            return new RetrievedEvidence([]);
        }
        $sources = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)
            ->where('kind', 'website')->where('enabled', true)->whereNotNull('active_revision_id')->limit(201)->get();
        if ($sources->count() > 200) {
            throw new ProviderFailure('The knowledge retrieval budget requires operator review.');
        }
        $revisions = KnowledgeRevision::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)
            ->whereIn('id', $sources->pluck('active_revision_id'))->where('status', 'ready')->get()->keyBy('id');
        $scopes = [];
        foreach ($sources as $source) {
            if (! $policy->contains($website, $source)) {
                continue;
            }
            $revision = $revisions->get($source->active_revision_id);
            if (! $revision || $revision->source_id !== $source->id || $identity->fingerprint($revision->content_hash) !== $revision->fingerprint) {
                throw new ProviderFailure('Knowledge requires synchronization before retrieval.');
            }
            $scopes[] = new VectorScope($tenant->id, $chatbotId, $revision->id);
        }
        if ($scopes === []) {
            return new RetrievedEvidence([]);
        }
        $start = microtime(true);
        // Cache embeddings only, with tenant/bot/model/index scope. Never cache answer authorization.
        $key = 'assistant-query-v3:'.hash('sha256', implode("\n", [$tenant->id, $chatbotId, $identity->model, (string) $identity->dimensions, $identity->collection, trim($question)]));
        $vector = Cache::remember($key, (int) config('ai.embedding_cache_seconds', 900), function () use ($question): array {
            $vectors = $this->embeddings->embed([EmbeddingInput::query(trim($question))]);
            if (count($vectors) !== 1) {
                throw new ProviderFailure('Invalid question embedding.');
            }

            return $vectors[0];
        });
        app(InferenceContext::class)->timing('embedding_ms', $start);
        $start = microtime(true);
        $hits = $this->vectors->searchCurrent($scopes, $vector, 8);
        app(InferenceContext::class)->timing('vector_ms', $start);
        $start = microtime(true);
        $ranking = new EvidenceRanking;
        $terms = $ranking->terms($question);
        $lexical = [];
        if ($terms !== []) {
            $query = KnowledgeChunk::query()->where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)
                ->whereIn('revision_id', array_map(fn ($scope) => $scope->revisionId, $scopes));
            $query->where(function ($query) use ($terms): void {
                foreach ($terms as $term) {
                    $query->orWhereRaw('LOWER(text) LIKE ?', ['%'.$term.'%']);
                }
            });
            $expression = implode(' + ', array_fill(0, count($terms), '(CASE WHEN LOWER(text) LIKE ? THEN 1 ELSE 0 END)'));
            foreach ($query->orderByRaw('('.$expression.') DESC', array_map(fn ($term) => '%'.$term.'%', $terms))->orderBy('id')->limit(100)->get() as $chunk) {
                $revision = $revisions->get($chunk->revision_id);
                $lexical[] = ['chunk_id' => $chunk->id, 'revision_id' => $chunk->revision_id,
                    'score' => $ranking->score($question, $revision->title, $chunk->text)];
            }
            usort($lexical, fn ($a, $b) => $b['score'] <=> $a['score']);
        }
        $fused = [];
        foreach ([$hits, array_slice($lexical, 0, 10)] as $list) {
            foreach ($list as $position => $hit) {
                $id = $hit['chunk_id'];
                $scope = new VectorScope($tenant->id, $chatbotId, $hit['revision_id']);
                $fused[$id] ??= ['id' => $scope->pointId($id), 'chunk_id' => $id, 'revision_id' => $hit['revision_id'], 'score' => 1.0, 'rank' => 0.0];
                $fused[$id]['rank'] += 1 / (20 + $position);
            }
        }
        uasort($fused, fn ($a, $b) => $b['rank'] <=> $a['rank']);
        $hits = array_values(array_slice($fused, 0, 10));
        app(InferenceContext::class)->timing('lexical_ms', $start);
        $groups = [];
        foreach ($hits as $hit) {
            $groups[$hit['revision_id']][] = ['id' => $hit['id'], 'chunk_id' => $hit['chunk_id'], 'score' => $hit['score']];
        }
        $byChunk = [];
        foreach ($groups as $revision => $group) {
            foreach ($this->knowledge->resolve($tenant, new VectorScope($tenant->id, $chatbotId, $revision), $group) as $item) {
                $byChunk[$item['chunk_id']] = [...$item, 'revision_id' => $revision];
            }
        }

        return new RetrievedEvidence(array_map(fn (array $hit): array => $byChunk[$hit['chunk_id']], $hits));
    }

    /** @param list<array{chunk_id: string, source_id: string, revision_id: string}> $identities */
    public function revalidate(Organization $tenant, string $chatbotId, array $identities): void
    {
        app(ServingAllowance::class)->assertWithinLimit($tenant, $chatbotId);
        foreach ($identities as $identity) {
            $scope = new VectorScope($tenant->id, $chatbotId, $identity['revision_id']);
            $resolved = $this->knowledge->resolve($tenant, $scope, [['id' => $scope->pointId($identity['chunk_id']), 'chunk_id' => $identity['chunk_id'], 'score' => 1.0]]);
            if ($resolved[0]['source_id'] !== $identity['source_id']) {
                throw new ProviderFailure('The knowledge source has changed.');
            }
        }
    }
}
