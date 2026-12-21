<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_platform_admin')->default(false);
        });
        Schema::create('organizations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 100);
            $table->timestamps();
        });
        Schema::create('organization_user', function (Blueprint $table): void {
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role', 16);
            $table->timestamps();
            $table->primary(['organization_id', 'user_id']);
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $table->string('code');
            $table->string('name');
            $table->string('billing_cycle', 16)->default('monthly');
            $table->unsignedInteger('price_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->json('limits');
            $table->timestamps();
            $table->unique(['product_id', 'code']);
            $table->unique(['product_id', 'id']);
        });
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('product_id')->constrained()->restrictOnDelete();
            $table->ulid('plan_id');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('price_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->json('limits')->nullable();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->timestamps();
            $table->foreign(['product_id', 'plan_id'])->references(['product_id', 'id'])->on('plans')->restrictOnDelete();
            $table->unique(['organization_id', 'product_id']);
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('websites', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('origin', 255);
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'origin']);
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('chatbots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->ulid('website_id');
            $table->ulid('public_id')->unique();
            $table->string('name', 100);
            $table->string('welcome_message', 500);
            $table->char('brand_color', 7)->default('#9270d3');
            $table->string('status', 16)->default('draft');
            $table->timestamps();
            $table->foreign(['organization_id', 'website_id'])->references(['organization_id', 'id'])->on('websites')->restrictOnDelete();
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('api_keys', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->char('token_hash', 64)->unique();
            $table->json('scopes');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'revoked_at']);
        });
        Schema::create('usage_periods', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->ulid('subscription_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedInteger('response_limit');
            $table->unsignedInteger('reserved')->default(0);
            $table->unsignedInteger('used')->default(0);
            $table->timestamps();
            $table->foreign(['organization_id', 'subscription_id'])->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->unique(['subscription_id', 'starts_at']);
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('usage_reservations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->ulid('usage_period_id');
            $table->char('idempotency_hash', 64);
            $table->char('request_hash', 64);
            $table->string('status', 16)->default('reserved');
            $table->timestamp('expires_at');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->foreign(['organization_id', 'usage_period_id'])->references(['organization_id', 'id'])->on('usage_periods')->restrictOnDelete();
            $table->unique(['usage_period_id', 'idempotency_hash']);
            $table->index(['organization_id', 'status', 'expires_at']);
        });
        Schema::create('audit_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 100);
            $table->string('subject_id', 100)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Destructive down migrations require a separate reviewed recovery plan.
        throw new RuntimeException('This migration preserves SaaS data. Restore to a new isolated database instead.');
    }
};
