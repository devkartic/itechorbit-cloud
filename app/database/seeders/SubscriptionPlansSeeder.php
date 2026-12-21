<?php

namespace Database\Seeders;

use App\Domain\Plans\ProductCatalog;
use Illuminate\Database\Seeder;

class SubscriptionPlansSeeder extends Seeder
{
    public function run(): void
    {
        app(ProductCatalog::class)->seedPlans();
    }
}
