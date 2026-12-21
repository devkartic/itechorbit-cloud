<?php

namespace Database\Seeders;

use App\Services\BootstrapAdministrator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CloudInitializationSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->call(DatabaseSeeder::class);
            if (app()->environment(['local', 'development', 'testing'])) {
                $this->call(CloudDevelopmentUsersSeeder::class);
            } else {
                app(BootstrapAdministrator::class)->initialize();
            }
        });
    }
}
