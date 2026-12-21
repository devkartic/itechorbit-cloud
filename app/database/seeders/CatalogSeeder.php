<?php

namespace Database\Seeders;

use App\Models\Plan;
use App\Models\TrialCampaign;
use Illuminate\Database\Seeder;

class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([AiAssistantProductSeeder::class, SubscriptionPlansSeeder::class]);
        TrialCampaign::firstOrCreate(['code' => 'standard-seven-day'], ['plan_id' => Plan::where('code', 'standard')->firstOrFail()->id, 'duration_days' => 7, 'responses_total' => 100, 'indexed_pages' => 10, 'is_active' => true]);
    }
}
