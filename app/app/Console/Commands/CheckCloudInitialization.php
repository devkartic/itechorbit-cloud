<?php

namespace App\Console\Commands;

use App\Services\ApplicationDefaultsCheck;
use Illuminate\Console\Command;
use Throwable;

class CheckCloudInitialization extends Command
{
    protected $signature = 'cloud:check-initialization';

    protected $description = 'Read-only verification of application defaults and subscription purchase readiness';

    public function handle(ApplicationDefaultsCheck $check): int
    {
        try {
            $result = $check->inspect();
        } catch (Throwable) {
            $this->error('Unable to inspect application defaults. Check the database connection and run the current migrations. No data changed.');

            return self::FAILURE;
        }
        foreach ($result['notices'] as $notice) {
            $this->warn($notice);
        }
        foreach ($result['errors'] as $error) {
            $this->error($error);
        }
        if ($result['errors'] !== []) {
            $this->error('Initialization check failed. Review the reported defaults before accepting customer activity. No data changed.');

            return self::FAILURE;
        }
        $this->info('Application defaults and subscription purchase configuration are ready. No data changed.');

        return self::SUCCESS;
    }
}
