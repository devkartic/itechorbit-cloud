<?php

use App\Domain\Plans\ProductCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $contracts = DB::table('subscriptions')->whereNotNull('limits')->get();
        $legacyPlans = DB::table('plans')->get(['id', 'limits']);
        DB::table('audit_events')->insert(['id' => (string) Str::ulid(), 'actor_id' => null, 'organization_id' => null, 'action' => 'entitlements.schema.normalized', 'subject_id' => null, 'metadata' => json_encode(['legacy_plan_terms' => $legacyPlans->all()]), 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('plans', function (Blueprint $t): void {
            $t->dropColumn('limits');
        });
        Schema::table('subscriptions', function (Blueprint $t): void {
            $t->dropColumn('limits');
        });
        app(ProductCatalog::class)->seed();
        foreach ($contracts as $contract) {
            if ($contract->current_period_id || ! $contract->period_start || ! $contract->period_end) {
                continue;
            }
            $version = DB::table('plan_versions')->where('plan_id', $contract->plan_id)->orderByDesc('version')->first();
            $id = (string) Str::ulid();
            $values = json_decode($contract->limits, true);
            DB::table('subscription_periods')->insert(['id' => $id, 'organization_id' => $contract->organization_id, 'subscription_id' => $contract->id, 'plan_version_id' => $version?->id, 'starts_at' => $contract->period_start, 'ends_at' => $contract->period_end, 'access_kind' => 'legacy', 'price_minor' => $contract->price_minor, 'currency' => $contract->currency, 'created_at' => now(), 'updated_at' => now()]);
            foreach (DB::table('product_features')->where('product_id', $contract->product_id)->get() as $feature) {
                $key = array_search($feature->code, ProductCatalog::MAP, true);
                if ($key !== false) {
                    DB::table('period_entitlements')->insert(['organization_id' => $contract->organization_id, 'subscription_period_id' => $id, 'product_feature_id' => $feature->id, 'value' => (int) ($values[$key] ?? ProductCatalog::defaults()[$key])]);
                }
            }
            DB::table('subscriptions')->where('id', $contract->id)->update(['current_period_id' => $id]);
            DB::table('usage_periods')->where('subscription_id', $contract->id)->where('starts_at', $contract->period_start)->update(['subscription_period_id' => $id]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Contract snapshots require reviewed forward recovery.');
    }
};
