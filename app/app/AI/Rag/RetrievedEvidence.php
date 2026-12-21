<?php

namespace App\AI\Rag;

final readonly class RetrievedEvidence
{
    /** @param list<array{chunk_id: string, source_id: string, title: string, text: string, reference: string, revision_id: string}> $items */
    public function __construct(public array $items) {}

    /** @return list<array{chunk_id: string, source_id: string, revision_id: string}> */
    public function identities(): array
    {
        return array_map(fn (array $item): array => ['chunk_id' => $item['chunk_id'], 'source_id' => $item['source_id'], 'revision_id' => $item['revision_id']], $this->items);
    }
}
