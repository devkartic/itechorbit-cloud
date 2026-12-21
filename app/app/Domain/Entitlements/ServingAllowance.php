<?php

namespace App\Domain\Entitlements;

use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Services\Subscriptions;
use Illuminate\Validation\ValidationException;

/** Preserve all content; pause serving until enabled indexed units fit the active allowance. */
final class ServingAllowance
{
    public function assertWithinLimit(Organization $org, string $botId): void
    {
        $subscription = app(Subscriptions::class)->forBot($org, $botId);
        $used = (int) KnowledgeSource::where('organization_id', $org->id)->where('chatbot_id', $botId)->where('enabled', true)->sum('indexed_units');
        if ($used > (int) $subscription->limits['indexed_pages']) {
            throw ValidationException::withMessages(['knowledge' => 'Enabled indexed content exceeds this plan. Disable sources or upgrade to restore serving; retained data is not deleted.']);
        }
    }
}
