<?php

namespace App\Console\Commands;

use Database\Seeders\CloudInitializationSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetCloud extends Command
{
    protected $signature = 'cloud:reset {--apply : Rebuild the configured application database after interactive confirmation}';

    protected $description = 'Optional destructive database reset and initialization, restricted to local/development/testing';

    public function handle(): int
    {
        if (! app()->environment(['local', 'development', 'testing'])) {
            $this->error('Cloud reset is blocked outside local, development and testing environments.');

            return self::FAILURE;
        }
        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        $this->warn('Target: '.$connection->getName().' / '.$connection->getConfig('host').' / '.$database);
        $this->warn('Reset drops ALL tables on this connection, reruns migrations and seeds essential defaults plus the development Super Admin and Cloud Admin. Back up first and stop workers/scheduler. Files, Redis and vector storage are not erased.');
        if (! $this->option('apply')) {
            $this->info('Preview only. No data changed. To reset, run cloud:reset --apply interactively.');

            return self::SUCCESS;
        }
        if (! $this->input->isInteractive()) {
            $this->error('Interactive confirmation is required. There is no force option.');

            return self::FAILURE;
        }
        if ($this->ask('Type the exact database name to confirm deletion') !== $database || ! $this->confirm('Delete all data in this database and initialize Cloud?', false)) {
            $this->info('Reset cancelled. No data changed.');

            return self::SUCCESS;
        }
        // Keep the user ID high-water mark so retained Redis sessions cannot
        // resolve to new accounts after this SQL-only reset.
        $nextUserId = 1;
        if ($connection->getSchemaBuilder()->hasTable('users')) {
            $metadata = $connection->selectOne('SELECT AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$database, 'users']);
            $nextUserId = max(1, (int) ($metadata->next_id ?? 1), (int) $connection->table('users')->max('id') + 1);
        }
        $status = $this->call('migrate:fresh', ['--database' => $connection->getName(), '--force' => true]);
        if ($status === self::SUCCESS) {
            $connection->statement('ALTER TABLE users AUTO_INCREMENT = '.(int) $nextUserId);
            $status = $this->call('db:seed', ['--class' => CloudInitializationSeeder::class, '--force' => true]);
        }
        if ($status !== self::SUCCESS) {
            $this->error('Reset did not complete. Keep services stopped and restore the backup or resolve the migration error.');

            return self::FAILURE;
        }
        $this->info('Reset complete. Seeded kartic.gharami@gmail.com as Super Admin and dev.kartic@gmail.com as Cloud Admin. MFA enrollment is required on sign-in.');

        return self::SUCCESS;
    }
}
