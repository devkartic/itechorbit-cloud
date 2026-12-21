<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ApplicationDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->call([
                PermissionsSeeder::class,
                ApiScopesSeeder::class,
                PlatformRolesSeeder::class,
                WorkspaceMenusSeeder::class,
                CatalogSeeder::class,
            ]);
        });
    }
}
