<?php

namespace App\AI\Ingestion;

use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;

final class WithdrawWebsiteKnowledge
{
    /** Call while holding the organization's transaction lock.
     * @param list<string> $sourceIds */
    public function invalidate(Organization $organization, array $sourceIds, bool $disable = false): void
    {
        $ids = KnowledgeSource::where('organization_id', $organization->id)->where('kind', 'website')->whereIn('id', $sourceIds)->pluck('id');
        KnowledgeSource::where('organization_id', $organization->id)->whereIn('id', $ids)->update($disable ? ['enabled' => false, 'active_revision_id' => null] : ['active_revision_id' => null]);
        KnowledgeRevision::where('organization_id', $organization->id)->whereIn('source_id', $ids)->whereIn('status', ['pending', 'indexing'])
            ->update(['status' => 'obsolete', 'lease_token' => null, 'lease_expires_at' => null, 'finished_at' => now()]);
    }
}
