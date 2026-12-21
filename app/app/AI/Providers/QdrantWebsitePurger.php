<?php

namespace App\AI\Providers;

use App\AI\Contracts\WebsiteVectorPurger;
use App\AI\ProviderFailure;
use Illuminate\Support\Str;

final readonly class QdrantWebsitePurger implements WebsiteVectorPurger
{
    public function __construct(private PrivateJsonClient $http) {}

    public function purge(string $organizationId, string $collection, array $assistantIds): void
    {
        if (! Str::isUlid($organizationId) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $collection)
            || $assistantIds === [] || count($assistantIds) > 200 || trim((string) config('ai.qdrant_key')) === '') {
            throw new ProviderFailure('Invalid scoped cleanup configuration.');
        }
        foreach ($assistantIds as $id) {
            if (! Str::isUlid($id)) {
                throw new ProviderFailure('Invalid cleanup scope.');
            }
        }
        $base = (string) config('ai.qdrant_url');
        $headers = ['api-key' => (string) config('ai.qdrant_key')];
        $path = '/collections/'.$collection;
        if ($this->http->request('GET', $base, $path, [], $headers, allowMissing: true, allowDisabled: true) === []) {
            return;
        }
        $response = $this->http->request('POST', $base, $path.'/points/delete?wait=true', ['filter' => ['must' => [
            ['key' => 'organization_id', 'match' => ['value' => $organizationId]],
            ['key' => 'chatbot_id', 'match' => ['any' => $assistantIds]],
        ]]], $headers, allowDisabled: true);
        if (($response['result']['status'] ?? '') !== 'completed') {
            throw new ProviderFailure('Scoped vector cleanup is incomplete.');
        }
    }
}
