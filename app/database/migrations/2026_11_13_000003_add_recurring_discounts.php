<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_campaigns', function (Blueprint $t): void {
            $t->string('duration', 16)->default('once');
            $t->unsignedSmallInteger('duration_months')->nullable();
        });
        Schema::create('subscription_discounts', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('subscription_id')->unique();
            $t->foreignUlid('promotion_redemption_id')->unique()->constrained()->restrictOnDelete();
            $t->json('terms');
            $t->timestamp('ends_at');
            $t->timestamps();
            $t->foreign(['organization_id', 'subscription_id'], 'discount_subscription_fk')->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Historical discount terms are retained.');
    }
};
