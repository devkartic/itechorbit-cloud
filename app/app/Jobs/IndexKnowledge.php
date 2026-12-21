<?php

namespace App\Jobs;

use App\AI\Ingestion\KnowledgeIndexer;
use App\Models\KnowledgeRevision;
use App\Models\Organization;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IndexKnowledge implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 210;

    /** Only opaque IDs enter queue payloads, never knowledge text or credentials. */
    public function __construct(public string $organizationId, public string $revisionId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        // Also exceeds the 240-second lease after a worker/process timeout.
        return [300, 600];
    }

    public function handle(KnowledgeIndexer $indexer): void
    {
        if (! KnowledgeRevision::where('organization_id', $this->organizationId)->whereKey($this->revisionId)->first(['id'])) {
            return;
        }
        try {
            app(TenantContext::class)->run(Organization::findOrFail($this->organizationId), fn () => $indexer->index($this->organizationId, $this->revisionId));
        } catch (\Throwable $exception) {
            if (KnowledgeRevision::where('organization_id', $this->organizationId)->whereKey($this->revisionId)->exists()) {
                throw $exception;
            }
        }
    }
}
