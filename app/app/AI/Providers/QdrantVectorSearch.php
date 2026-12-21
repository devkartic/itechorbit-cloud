<?php

namespace App\AI\Providers;

use App\AI\Contracts\VectorSearch;
use App\AI\ProviderFailure;
use App\AI\VectorScope;
use Illuminate\Support\Str;

final readonly class QdrantVectorSearch implements VectorSearch
{
    public function __construct(private PrivateJsonClient $http) {}

    public function search(VectorScope $scope, array $vector, int $limit = 5): array
    {
        $threshold = config('ai.score_threshold');
        if ($limit < 1 || $limit > 10 || ! is_numeric($threshold) || ! is_finite((float) $threshold) || $threshold < 0 || $threshold > 1) {
            throw new ProviderFailure('Invalid retrieval limits.');
        }
        $response = $this->request('POST', '/points/query', [
            'query' => VectorValidator::validate($vector), 'filter' => $scope->filter(),
            'limit' => $limit, 'score_threshold' => (float) $threshold,
            'with_payload' => ['organization_id', 'chatbot_id', 'revision_id', 'chunk_id'], 'with_vector' => false,
        ]);
        $points = $response['result']['points'] ?? null;
        if (! is_array($points) || ! array_is_list($points) || count($points) > $limit) {
            throw new ProviderFailure('Invalid vector search response.');
        }
        $hits = [];
        $seen = [];
        foreach ($points as $point) {
            if (! is_array($point) || ! is_array($point['payload'] ?? null)) {
                throw new ProviderFailure('Invalid vector search response.');
            }
            foreach ($scope->payload() as $key => $value) {
                if (($point['payload'][$key] ?? null) !== $value) {
                    throw new ProviderFailure('Vector search returned an unauthorized scope.');
                }
            }
            $id = $point['id'] ?? null;
            $chunk = $point['payload']['chunk_id'] ?? null;
            $score = $point['score'] ?? null;
            if (! is_string($id) || ! Str::isUuid($id) || ! is_string($chunk) || ! Str::isUlid($chunk)
                || (! is_float($score) && ! is_int($score)) || ! is_finite((float) $score) || $score < $threshold
                || $id !== $scope->pointId($chunk) || isset($seen[$id]) || isset($seen[$chunk])) {
                throw new ProviderFailure('Invalid vector search hit.');
            }
            $seen[$id] = $seen[$chunk] = true;
            // Text/URLs must be resolved from authorized SQL rows, never vector payloads.
            $hits[] = ['id' => $id, 'chunk_id' => $chunk, 'score' => (float) $score];
        }

        return $hits;
    }

    public function upsert(VectorScope $scope, array $points): void
    {
        if (count($points) < 1 || count($points) > 32) {
            throw new ProviderFailure('Invalid vector indexing batch.');
        }
        $safe = [];
        $seen = [];
        foreach ($points as $point) {
            if (! Str::isUlid($point['chunk_id']) || isset($seen[$point['chunk_id']])) {
                throw new ProviderFailure('Invalid vector indexing point.');
            }
            $seen[$point['chunk_id']] = true;
            $safe[] = ['id' => $scope->pointId($point['chunk_id']), 'vector' => VectorValidator::validate($point['vector']),
                'payload' => [...$scope->payload(), 'chunk_id' => $point['chunk_id']]];
        }
        $result = $this->request('PUT', '/points?wait=true', ['points' => $safe]);
        if (($result['result']['status'] ?? '') !== 'completed') {
            throw new ProviderFailure('Vector indexing did not complete.');
        }
    }

    public function searchCurrent(array $scopes, array $vector, int $limit = 5): array
    {
        if (count($scopes) < 1 || count($scopes) > 200 || $limit < 1 || $limit > 10) {
            throw new ProviderFailure('Invalid current knowledge scope.');
        }
        $first = $scopes[0];
        $allowed = [];
        foreach ($scopes as $scope) {
            if ($scope->organizationId !== $first->organizationId || $scope->chatbotId !== $first->chatbotId || isset($allowed[$scope->revisionId])) {
                throw new ProviderFailure('Invalid mixed knowledge scope.');
            }
            $allowed[$scope->revisionId] = $scope;
        }
        $threshold = config('ai.score_threshold');
        if (! is_numeric($threshold) || ! is_finite((float) $threshold) || $threshold < 0 || $threshold > 1) {
            throw new ProviderFailure('Invalid retrieval threshold.');
        }
        $result = $this->request('POST', '/points/query', [
            'query' => VectorValidator::validate($vector), 'limit' => $limit, 'score_threshold' => (float) $threshold,
            'filter' => ['must' => [
                ['key' => 'organization_id', 'match' => ['value' => $first->organizationId]],
                ['key' => 'chatbot_id', 'match' => ['value' => $first->chatbotId]],
                ['key' => 'revision_id', 'match' => ['any' => array_keys($allowed)]],
            ]], 'with_payload' => ['organization_id', 'chatbot_id', 'revision_id', 'chunk_id'], 'with_vector' => false,
        ]);
        $points = $result['result']['points'] ?? null;
        if (! is_array($points) || ! array_is_list($points) || count($points) > $limit) {
            throw new ProviderFailure('Invalid current vector response.');
        }
        $hits = [];
        $seen = [];
        foreach ($points as $point) {
            $payload = $point['payload'] ?? null;
            $revision = is_array($payload) ? ($payload['revision_id'] ?? null) : null;
            $scope = is_string($revision) ? ($allowed[$revision] ?? null) : null;
            $chunk = $payload['chunk_id'] ?? null;
            $id = $point['id'] ?? null;
            $score = $point['score'] ?? null;
            if (! $scope || ($payload['organization_id'] ?? null) !== $scope->organizationId || ($payload['chatbot_id'] ?? null) !== $scope->chatbotId
                || ! is_string($chunk) || ! Str::isUlid($chunk) || ! is_string($id) || $scope->pointId($chunk) !== $id
                || (! is_float($score) && ! is_int($score)) || ! is_finite((float) $score) || $score < $threshold || isset($seen[$chunk])) {
                throw new ProviderFailure('Unauthorized current vector result.');
            }
            $seen[$chunk] = true;
            $hits[] = ['id' => $id, 'chunk_id' => $chunk, 'revision_id' => $revision, 'score' => (float) $score];
        }

        return $hits;
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload): array
    {
        $collection = (string) config('ai.collection');
        $key = (string) config('ai.qdrant_key');
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $collection) || trim($key) === '') {
            throw new ProviderFailure('Qdrant requires an index and private API key.');
        }

        return $this->http->request($method, (string) config('ai.qdrant_url'), '/collections/'.$collection.$path, $payload, ['api-key' => $key]);
    }
}
