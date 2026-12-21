<?php

namespace App\AI\Crawling;

use App\AI\Ingestion\IndexIdentity;
use App\AI\Rag\WebsiteKnowledge;
use App\Models\Chatbot;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\WebsiteSync;
use App\Services\Subscriptions;
use Illuminate\Validation\ValidationException;

final class WebsiteSyncProgress
{
    /** @return array{state:string,percent:int|null,poll:bool,checked:int,discovered:int,saved:int,limit:int|null,crawl_percent:int|null,index:array{total:int,ready:int,pending:int,failed:int,waiting:int,percent:int},updated_at:string|null,coverage:array{skipped:int,failed:int,truncated:int}} */
    public function inspect(Organization $organization, Chatbot $bot): array
    {
        abort_unless($bot->organization_id === $organization->id, 404);
        $site = $organization->websites()->whereKey($bot->website_id)->firstOrFail();
        $sync = WebsiteSync::where('organization_id', $organization->id)->where('chatbot_id', $bot->id)->latest()->orderByDesc('id')->first();
        $limit = null;
        try {
            $limit = min(200, (int) app(Subscriptions::class)->forBot($organization, $bot->id)->limits['indexed_pages']);
        } catch (ValidationException) {
        }
        $visited = array_unique($sync->visited ?? []);
        $discovered = count(array_unique([...$visited, ...($sync->frontier ?? [])]));
        $checked = count($visited);
        $active = $sync && in_array($sync->status, ['queued', 'crawling'], true);
        $target = $discovered;
        $crawlPercent = $target > 0 ? min(100, (int) floor(100 * $checked / $target)) : null;
        if ($active && $crawlPercent !== null) {
            $crawlPercent = min(99, $crawlPercent);
        } elseif ($sync && $sync->status === 'completed') {
            $crawlPercent = 100;
        }

        $sources = KnowledgeSource::where('organization_id', $organization->id)->where('chatbot_id', $bot->id)
            ->where('kind', 'website')->where('enabled', true)->get(['id', 'organization_id', 'chatbot_id', 'kind', 'canonical_url', 'content_hash', 'active_revision_id'])->filter(fn ($source) => app(WebsiteKnowledge::class)->contains($site, $source));
        $index = ['total' => $sources->count(), 'ready' => 0, 'pending' => 0, 'failed' => 0, 'waiting' => 0, 'percent' => 0];
        $configured = false;
        try {
            $identity = IndexIdentity::configured();
            $configured = true;
            $fingerprints = $sources->map(fn ($source) => $identity->fingerprint($source->content_hash));
            $revisions = KnowledgeRevision::where('organization_id', $organization->id)->where('chatbot_id', $bot->id)
                ->whereIn('source_id', $sources->pluck('id'))->whereIn('fingerprint', $fingerprints)->get()->keyBy('source_id');
            foreach ($sources as $source) {
                $revision = $revisions->get($source->id);
                if ($revision && $revision->fingerprint === $identity->fingerprint($source->content_hash)) {
                    $key = match ($revision->status) {
                        'ready' => $source->active_revision_id === $revision->id ? 'ready' : 'waiting',
                        'pending', 'indexing' => 'pending',
                        'failed' => 'failed',
                        default => 'waiting',
                    };
                    $index[$key]++;
                } else {
                    $index['waiting']++;
                }
            }
        } catch (ValidationException) {
            $index['waiting'] = $index['total'];
        }
        $index['percent'] = $index['total'] > 0 ? (int) floor(100 * $index['ready'] / $index['total']) : 0;
        $state = match (true) {
            $sync === null => 'not_started',
            (bool) $active => $sync->status === 'queued' ? 'queued' : 'crawling',
            $sync->status === 'failed' => 'failed',
            $sync->status === 'partial' => 'limited',
            ! $configured => 'unavailable',
            $index['pending'] > 0 => 'indexing',
            $index['failed'] > 0 => 'index_failed',
            $index['total'] === 0 => 'empty',
            $index['waiting'] > 0 => 'needs_indexing',
            default => 'completed',
        };
        $percent = $sync ? ($crawlPercent !== null ? min(99, (int) floor(($crawlPercent + $index['percent']) / 2)) : ($active ? null : 0)) : 0;
        if ($state === 'completed') {
            $percent = 100;
        }

        return ['state' => $state, 'percent' => $percent, 'poll' => (bool) $active || $index['pending'] > 0,
            'checked' => $checked, 'discovered' => $discovered, 'saved' => $sync ? $sync->pages : 0, 'limit' => $limit,
            'coverage' => ['skipped' => (int) ($sync->skipped_pages ?? 0), 'failed' => (int) ($sync->failed_pages ?? 0), 'truncated' => (int) ($sync->truncated_pages ?? 0)],
            'crawl_percent' => $crawlPercent, 'index' => $index, 'updated_at' => $sync?->updated_at?->toIso8601String()];
    }
}
