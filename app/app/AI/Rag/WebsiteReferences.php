<?php

namespace App\AI\Rag;

use App\AI\ProviderFailure;
use App\Models\KnowledgeSource;
use App\Models\Organization;

/** Reference destinations are derived from authorized SQL evidence, never stored/model URLs. */
final readonly class WebsiteReferences
{
    public function __construct(private WebsiteKnowledge $policy) {}

    /**
     * @param  list<array<string,mixed>>  $sources
     * @param  list<array{source_id:string,chunk_id:string,revision_id:string}>  $identities
     * @return list<array<string,mixed>>
     */
    public function resolve(Organization $tenant, string $chatbotId, array $sources, array $identities): array
    {
        if ($sources === []) {
            return [];
        }
        $bindings = [];
        foreach ($identities as $identity) {
            $bindings[$identity['source_id'].'|'.$identity['chunk_id']] = $identity['revision_id'];
        }
        $website = $this->policy->website($tenant, $chatbotId);
        $records = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)
            ->whereIn('id', array_column($identities, 'source_id'))->where('enabled', true)->get()->keyBy('id');
        $result = [];
        foreach ($sources as $entry) {
            unset($entry['url']);
            // Historical unstructured references remain labels; never parse an old dashboard URL.
            if (! is_string($entry['source_id'] ?? null) || ! is_string($entry['chunk_id'] ?? null)) {
                $result[] = ['title' => is_string($entry['title'] ?? null) ? $entry['title'] : 'Website reference'];

                continue;
            }
            $revision = $bindings[$entry['source_id'].'|'.$entry['chunk_id']] ?? null;
            $source = $records->get($entry['source_id']);
            if (! $source || ! $revision || $source->active_revision_id !== $revision || ! $this->policy->contains($website, $source)) {
                throw new ProviderFailure('The website reference is no longer authorized.');
            }
            $url = $this->policy->reference($website, $source);
            if ($url !== null) {
                $entry['url'] = $url;
            }
            $result[] = $entry;
        }

        return $result;
    }

    /**
     * Historical answer text stays readable even when its evidence has been retired.
     *
     * @param  array<string,mixed>  $response
     * @param  list<array{source_id:string,chunk_id:string,revision_id:string}>  $identities
     * @return array<string,mixed>
     */
    public function history(Organization $tenant, string $chatbotId, array $response, array $identities): array
    {
        try {
            $response['itechorbit']['sources'] = $this->resolve($tenant, $chatbotId, $response['itechorbit']['sources'] ?? [], $identities);
        } catch (ProviderFailure) {
            $response['itechorbit']['sources'] = array_map(fn ($entry) => ['title' => $entry['title'] ?? 'Website reference'], $response['itechorbit']['sources'] ?? []);
        }

        return $response;
    }
}
