<?php

namespace App\AI;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class VectorScope
{
    // Construct only from authorized database records, never from request filters.
    public function __construct(public string $organizationId, public string $chatbotId, public string $revisionId)
    {
        foreach ([$organizationId, $chatbotId, $revisionId] as $id) {
            if (! Str::isUlid($id)) {
                throw new InvalidArgumentException('Vector scope requires three valid ULIDs.');
            }
        }
    }

    /** @return array{organization_id: string, chatbot_id: string, revision_id: string} */
    public function payload(): array
    {
        return ['organization_id' => $this->organizationId, 'chatbot_id' => $this->chatbotId, 'revision_id' => $this->revisionId];
    }

    public function pointId(string $chunkId): string
    {
        if (! Str::isUlid($chunkId)) {
            throw new InvalidArgumentException('Vector point requires a valid chunk ULID.');
        }

        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'itechorbit-cloud/'.implode('/', $this->payload()).'/'.$chunkId)->toString();
    }

    /** @return array{must: list<array{key: string, match: array{value: string}}>} */
    public function filter(): array
    {
        $must = [];
        foreach ($this->payload() as $key => $value) {
            $must[] = ['key' => $key, 'match' => ['value' => $value]];
        }

        return ['must' => $must];
    }
}
