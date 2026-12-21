<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('organization_products')->get() as $ownership) {
            if (DB::table('websites')->where('organization_id', $ownership->organization_id)->count() > 1) {
                throw new RuntimeException('Review ambiguous legacy website assignments before migrating website-specific contracts.');
            }
        }
        Schema::table('organization_products', function (Blueprint $table): void {
            $table->ulid('website_id')->nullable();
            $table->foreign(['organization_id', 'website_id'], 'ownership_website_fk')->references(['organization_id', 'id'])->on('websites')->restrictOnDelete();
            $table->unique(['organization_id', 'product_id', 'website_id'], 'ownership_website_unique');
        });
        foreach (DB::table('organization_products')->get() as $ownership) {
            $sites = DB::table('websites')->where('organization_id', $ownership->organization_id)->pluck('id');
            if ($sites->count() > 1) {
                throw new RuntimeException('Legacy product ownership has multiple websites. Assign its existing contract to one website before this migration. No contract may be copied to another website.');
            }
            if ($sites->count() === 1) {
                DB::table('organization_products')->where('id', $ownership->id)->update(['website_id' => $sites->first()]);
            }
        }
        Schema::table('organization_products', function (Blueprint $table): void {
            $table->dropUnique(['organization_id', 'product_id']);
        });
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->unique('organization_product_id', 'subscription_ownership_unique');
            $table->dropUnique(['organization_id', 'product_id']);
        });
        Schema::table('api_keys', function (Blueprint $table): void {
            $table->ulid('website_id')->nullable();
            $table->foreign(['organization_id', 'website_id'], 'api_key_website_fk')->references(['organization_id', 'id'])->on('websites')->restrictOnDelete();
        });
        foreach (DB::table('api_keys')->get() as $key) {
            $sites = DB::table('websites')->where('organization_id', $key->organization_id)->pluck('id');
            if ($sites->count() === 1) {
                DB::table('api_keys')->where('id', $key->id)->update(['website_id' => $sites->first()]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Website-specific contracts require backup recovery; automatic merging would lose purchase history.');
    }
};
