<?php

namespace App\Console\Commands;

use App\Domain\Websites\WebsiteNames;
use Illuminate\Console\Command;

class CheckWebsiteNames extends Command
{
    protected $signature = 'cloud:check-website-names';

    protected $description = 'Report duplicate website names within organizations without changing any records';

    public function handle(WebsiteNames $names): int
    {
        $groups = $names->duplicates();
        if ($groups === []) {
            $this->info('No duplicate website names per organization.');

            return self::SUCCESS;
        }
        $this->error(count($groups).' duplicate website name group(s). No records changed.');
        foreach ($groups as $group) {
            $this->line('Organization '.$group['organization_id'].': '.implode(', ', $group['website_ids']));
        }

        return self::FAILURE;
    }
}
