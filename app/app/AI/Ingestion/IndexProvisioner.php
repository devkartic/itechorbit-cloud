<?php

namespace App\AI\Ingestion;

use App\AI\Contracts\EmbeddingProvider;
use App\AI\ProviderFailure;
use App\AI\Providers\PrivateJsonClient;

final readonly class IndexProvisioner
{
    public function __construct(private PrivateJsonClient $http, private EmbeddingProvider $embeddings) {}

    public function provision(): void
    {
        $identity = IndexIdentity::configured();
        if (! str_starts_with($identity->collection, 'itoc_')) {
            throw new ProviderFailure('Provision only a workspace-owned collection prefixed itoc_.');
        }
        $probe = $this->embeddings->embed(['Knowledge index compatibility probe.']);
        if (count($probe) !== 1 || count($probe[0]) !== $identity->dimensions) {
            throw new ProviderFailure('Embedding model is incompatible with the configured index.');
        }
        $base = (string) config('ai.qdrant_url');
        $headers = ['api-key' => (string) config('ai.qdrant_key')];
        $path = '/collections/'.$identity->collection;
        $existing = $this->http->request('GET', $base, $path, [], $headers, true);
        if ($existing === []) {
            $created = $this->http->request('PUT', $base, $path, ['vectors' => ['size' => $identity->dimensions, 'distance' => 'Cosine']], $headers);
            if (($created['result'] ?? null) !== true) {
                throw new ProviderFailure('The knowledge collection was not created.');
            }
        } else {
            $vectors = $existing['result']['config']['params']['vectors'] ?? null;
            if (! is_array($vectors) || ($vectors['size'] ?? null) !== $identity->dimensions || ($vectors['distance'] ?? null) !== 'Cosine') {
                throw new ProviderFailure('The existing collection is incompatible. Configure a fresh versioned collection; no data was deleted.');
            }
        }
        foreach (['organization_id', 'chatbot_id', 'revision_id'] as $field) {
            $result = $this->http->request('PUT', $base, $path.'/index?wait=true', ['field_name' => $field, 'field_schema' => 'keyword'], $headers);
            if (($result['result']['status'] ?? null) !== 'completed') {
                throw new ProviderFailure('The knowledge filter index did not complete.');
            }
        }
    }
}
