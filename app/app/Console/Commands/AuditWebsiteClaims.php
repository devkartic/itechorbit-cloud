<?php

namespace App\Console\Commands;

use App\Domain\Websites\WebsiteHost;
use App\Models\Website;
use App\Models\WebsiteClaim;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class AuditWebsiteClaims extends Command
{
    protected $signature = 'cloud:audit-website-claims';

    protected $description = 'Read-only audit of global website claims, legacy conflicts and invalid origins';

    public function handle(): int
    {
        $issues = [];
        $groups = [];
        Website::orderBy('id')->chunkById(100, function ($sites) use (&$groups, &$issues): void {
            foreach ($sites as $site) {
                try {
                    $host = WebsiteHost::hostname($site->origin);
                    if ($site->verified_at) {
                        $groups[$host][] = $site->id;
                    }
                } catch (ValidationException) {
                    $issues[] = [$site->id, 'Invalid legacy origin; no claim assigned'];
                }
            }
        });
        foreach ($groups as $host => $ids) {
            $claim = WebsiteClaim::find($host);
            if (! $claim || $claim->status === 'conflict') {
                $issues[$host] = [$host, 'Missing or conflicting claim: '.implode(', ', $ids)];
            }
        }
        WebsiteClaim::where('status', 'conflict')->get()->each(function ($claim) use (&$issues): void {
            if (! isset($issues[$claim->hostname])) {
                // A conflict remains reserved even if a competing website has since been removed.
                $issues[$claim->hostname] = [$claim->hostname, 'Reserved for explicit ownership review'];
            }
        });
        if ($issues !== []) {
            $this->table(['Website/hostname', 'Review required'], array_values($issues));
            $this->warn('No claims or customer records were changed.');

            return self::FAILURE;
        }
        $this->info('No unresolved website claim conflicts or invalid origins. No records changed.');

        return self::SUCCESS;
    }
}
