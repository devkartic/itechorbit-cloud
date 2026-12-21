<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_campaigns', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('name', 100);
            $t->string('type', 16);
            $t->unsignedBigInteger('value');
            $t->char('currency', 3)->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->unsignedInteger('max_redemptions');
            $t->unsignedInteger('per_organization_limit')->default(1);
            $t->boolean('is_active')->default(false);
            $t->timestamps();
        });
        foreach (['promotion_plans' => ['plan_id', 'plans'], 'promotion_organizations' => ['organization_id', 'organizations']] as $table => [$key,$target]) {
            Schema::create($table, function (Blueprint $t) use ($key, $target): void {
                $t->foreignUlid('promotion_campaign_id')->constrained()->restrictOnDelete();
                $t->foreignUlid($key)->constrained($target)->restrictOnDelete();
                $t->primary(['promotion_campaign_id', $key]);
            });
        }
        Schema::create('promotion_codes', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promotion_campaign_id')->constrained()->restrictOnDelete();
            $t->string('code', 40)->unique();
            $t->timestamps();
        });
        Schema::create('promotion_redemptions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('promotion_campaign_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('purchase_request_id');
            $t->unsignedBigInteger('discount_minor');
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
            $t->unique('purchase_request_id');
            $t->foreign(['organization_id', 'purchase_request_id'], 'redemption_purchase_tenant')->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
        });
        Schema::create('trial_campaigns', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('plan_id')->constrained('plans')->restrictOnDelete();
            $t->string('code', 40)->unique();
            $t->unsignedInteger('duration_days');
            $t->unsignedInteger('responses_total');
            $t->unsignedInteger('indexed_pages');
            $t->boolean('is_active');
            $t->timestamps();
        });
        Schema::table('subscription_trials', function (Blueprint $t): void {
            $t->foreignUlid('trial_campaign_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::create('notification_deliveries', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('outbox_event_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('state', 16)->default('pending');
            $t->timestamp('sent_at')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamps();
            $t->unique(['outbox_event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Promotion and notification history is retained.');
    }
};
