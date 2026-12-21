<?php

use App\Access\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        foreach (Catalog::platform() as $code => $label) {
            DB::table('permissions')->updateOrInsert(['code' => $code], ['scope' => 'platform', 'label' => $label]);
        }
        Schema::table('plans', function (Blueprint $t): void {
            $t->boolean('is_active')->default(true);
            $t->boolean('is_public')->default(true);
            $t->boolean('is_purchasable')->default(false);
        });
        Schema::create('product_features', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $t->string('code', 80);
            $t->string('type', 16);
            $t->boolean('is_fixed');
            $t->timestamps();
            $t->unique(['product_id', 'code']);
            $t->unique(['product_id', 'id']);
        });
        Schema::create('feature_permissions', function (Blueprint $t): void {
            $t->foreignUlid('product_feature_id')->constrained()->restrictOnDelete();
            $t->foreignId('permission_id')->constrained()->restrictOnDelete();
            $t->primary(['product_feature_id', 'permission_id']);
        });
        Schema::create('plan_versions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('plan_id')->constrained('plans')->restrictOnDelete();
            $t->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->unsignedBigInteger('price_minor')->nullable();
            $t->char('currency', 3)->nullable();
            $t->timestamps();
            $t->unique(['plan_id', 'version']);
            $t->unique(['product_id', 'id']);
            $t->foreign(['product_id', 'plan_id'])->references(['product_id', 'id'])->on('plans')->restrictOnDelete();
        });
        Schema::create('plan_entitlements', function (Blueprint $t): void {
            $t->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $t->ulid('plan_version_id');
            $t->ulid('product_feature_id');
            $t->unsignedBigInteger('value');
            $t->primary(['plan_version_id', 'product_feature_id']);
            $t->foreign(['product_id', 'plan_version_id'])->references(['product_id', 'id'])->on('plan_versions')->restrictOnDelete();
            $t->foreign(['product_id', 'product_feature_id'])->references(['product_id', 'id'])->on('product_features')->restrictOnDelete();
        });
        Schema::create('organization_products', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $t->string('state', 24)->default('registered');
            $t->timestamps();
            $t->unique(['organization_id', 'product_id']);
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'product_id', 'id'], 'ownership_tenant_product');
        });
        Schema::table('subscriptions', function (Blueprint $t): void {
            $t->ulid('organization_product_id')->nullable();
            $t->ulid('plan_version_id')->nullable();
            $t->string('access_kind', 16)->default('legacy');
            $t->foreign(['organization_id', 'product_id', 'organization_product_id'], 'subscription_ownership')->references(['organization_id', 'product_id', 'id'])->on('organization_products')->restrictOnDelete();
            $t->foreign(['product_id', 'plan_version_id'])->references(['product_id', 'id'])->on('plan_versions')->restrictOnDelete();
        });
        Schema::create('subscription_periods', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('subscription_id');
            $t->foreignUlid('plan_version_id')->nullable()->constrained()->restrictOnDelete();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->string('access_kind', 16);
            $t->unsignedBigInteger('price_minor')->nullable();
            $t->char('currency', 3)->nullable();
            $t->timestamps();
            $t->index(['subscription_id', 'starts_at']);
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
        Schema::table('subscriptions', function (Blueprint $t): void {
            $t->ulid('current_period_id')->nullable();
            $t->foreign(['organization_id', 'current_period_id'])->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
        Schema::table('usage_periods', function (Blueprint $t): void {
            $t->dropUnique(['subscription_id', 'starts_at']);
            $t->ulid('subscription_period_id')->nullable()->unique();
            $t->foreign(['organization_id', 'subscription_period_id'])->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
        Schema::create('period_entitlements', function (Blueprint $t): void {
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('subscription_period_id');
            $t->foreignUlid('product_feature_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('value');
            $t->primary(['subscription_period_id', 'product_feature_id'], 'period_feature_pk');
            $t->foreign(['organization_id', 'subscription_period_id'], 'period_entitlements_bf80a203550f_foreign')->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
        Schema::create('subscription_trials', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('organization_product_id');
            $t->ulid('subscription_period_id');
            $t->string('state', 16);
            $t->timestamp('starts_at');
            $t->timestamp('expires_at');
            $t->timestamp('converted_at')->nullable();
            $t->timestamps();
            $t->unique('organization_product_id');
            $t->foreign(['organization_id', 'organization_product_id'], 'subscription_trials_db43c56d1e80_foreign')->references(['organization_id', 'id'])->on('organization_products')->restrictOnDelete();
            $t->foreign(['organization_id', 'subscription_period_id'], 'subscription_trials_4b3c1d18c602_foreign')->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
        Schema::create('purchase_requests', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $t->ulid('organization_product_id');
            $t->ulid('plan_version_id');
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->char('idempotency_hash', 64);
            $t->char('request_hash', 64);
            $t->string('state', 32);
            $t->unsignedBigInteger('subtotal_minor');
            $t->unsignedBigInteger('discount_minor')->default(0);
            $t->unsignedBigInteger('total_minor');
            $t->char('currency', 3);
            $t->string('review_reason', 500)->nullable();
            $t->timestamps();
            $t->unique(['organization_product_id', 'idempotency_hash'], 'purchase_idempotency');
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'product_id', 'organization_product_id'], 'purchase_ownership')->references(['organization_id', 'product_id', 'id'])->on('organization_products')->restrictOnDelete();
            $t->foreign(['product_id', 'plan_version_id'])->references(['product_id', 'id'])->on('plan_versions')->restrictOnDelete();
        });
        Schema::create('payment_submissions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('purchase_request_id');
            $t->string('method', 40);
            $t->string('reference', 160);
            $t->string('evidence_path')->nullable();
            $t->timestamps();
            $t->foreign(['organization_id', 'purchase_request_id'])->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
        });
        Schema::create('payment_verifications', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('purchase_request_id');
            $t->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $t->string('decision', 24);
            $t->string('reason', 500);
            $t->timestamps();
            $t->foreign(['organization_id', 'purchase_request_id'], 'payment_verifications_d2a9d2cdb5b3_foreign')->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
        });
        Schema::create('payment_transactions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('purchase_request_id');
            $t->string('method', 40);
            $t->char('external_identity_hash', 64);
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->timestamps();
            $t->unique(['method', 'external_identity_hash'], 'payment_external_unique');
            $t->unique('purchase_request_id');
            $t->foreign(['organization_id', 'purchase_request_id'])->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
        });
        Schema::create('complimentary_grants', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('subscription_period_id');
            $t->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $t->string('reason', 500);
            $t->timestamps();
            $t->foreign(['organization_id', 'subscription_period_id'], 'complimentary_grants_73f5090acfc0_foreign')->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
        Schema::create('outbox_events', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('event_key', 160)->unique();
            $t->string('type', 64);
            $t->string('subject_id', 64);
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
            $t->index(['processed_at', 'created_at']);
        });
        Schema::create('organization_branding', function (Blueprint $t): void {
            $t->foreignUlid('organization_id')->primary()->constrained()->restrictOnDelete();
            $t->string('theme', 16)->default('dark');
            foreach (['primary' => '#9270d3', 'secondary' => '#aee8d2', 'background' => '#0f1726', 'text' => '#e9eaf5'] as $key => $value) {
                $t->char($key.'_color', 7)->default($value);
            }$t->string('logo_path')->nullable();
            $t->string('favicon_path')->nullable();
            $t->timestamps();
        });
        DB::table('workspace_menus')->insert(['key' => 'commerce', 'label' => 'Plans & purchases', 'position' => 42, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        // Preserve old contracts without fabricating payment evidence.
        foreach (DB::table('subscriptions')->get() as $subscription) {
            $ownership = (string) Str::ulid();
            $existing = DB::table('organization_products')->where('organization_id', $subscription->organization_id)->where('product_id', $subscription->product_id)->value('id');
            if (! $existing) {
                DB::table('organization_products')->insert(['id' => $ownership, 'organization_id' => $subscription->organization_id, 'product_id' => $subscription->product_id, 'state' => 'registered', 'created_at' => now(), 'updated_at' => now()]);
            }DB::table('subscriptions')->where('id', $subscription->id)->update(['organization_product_id' => $existing ?? $ownership]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Commercial history is retained; use reviewed forward recovery.');
    }
};
