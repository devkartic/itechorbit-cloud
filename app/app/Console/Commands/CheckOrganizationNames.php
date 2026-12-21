<?php

namespace App\Console\Commands;

use App\Domain\Organizations\OrganizationNames;
use Illuminate\Console\Command;

class CheckOrganizationNames extends Command
{
    protected $signature = 'cloud:check-organization-names';

    protected $description = 'Read-only report of duplicate organization names for each current owner';

    public function handle(OrganizationNames $names): int
    {
        $duplicates = $names->duplicates();
        if ($duplicates === []) {
            $this->info('No duplicate organization names per owner. No data changed.');

            return self::SUCCESS;
        }
        $this->table(['Owner ID', 'Name', 'Organization IDs'], array_map(fn ($group) => [$group['owner_id'], $group['name'], implode(', ', $group['organization_ids'])], $duplicates));
        $this->warn(count($duplicates).' duplicate name group(s) require review. No data changed.');

        return self::FAILURE;
    }
}
