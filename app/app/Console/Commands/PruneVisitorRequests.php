<?php

namespace App\Console\Commands;

use App\Models\VisitorChatRequest;
use Illuminate\Console\Command;

class PruneVisitorRequests extends Command
{
    protected $signature = 'cloud:prune-visitor-requests';

    protected $description = 'Remove stale temporary visitor payloads in bounded batches';

    public function handle(): int
    {
        $cutoff = now()->subHour();
        $deleted = 0;
        do {
            $ids = VisitorChatRequest::where('updated_at', '<', $cutoff)
                ->orderBy('updated_at')->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            // Recheck age in case a selected request was refreshed concurrently.
            $deleted += VisitorChatRequest::whereIn('id', $ids)->where('updated_at', '<', $cutoff)->delete();
        } while ($ids->count() === 500);

        $this->info('Stale visitor requests removed: '.$deleted);

        return self::SUCCESS;
    }
}
