<?php

namespace Database\Seeders;

use App\Access\ApiScopes;
use App\Models\ApiScope;
use Illuminate\Database\Seeder;

class ApiScopesSeeder extends Seeder
{
    public function run(): void
    {
        foreach (ApiScopes::ALL as $code) {
            ApiScope::firstOrCreate(['code' => $code]);
        }
    }
}
