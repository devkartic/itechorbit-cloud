<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $t): void {
            $t->unsignedBigInteger('yearly_price_minor')->nullable();
        });
        Schema::table('subscriptions', function (Blueprint $t): void {
            $t->string('billing_interval', 12)->default('monthly');
            $t->timestamp('paid_through')->nullable()->index();
            $t->timestamp('grace_ends_at')->nullable();
            $t->boolean('auto_renew')->default(false);
            $t->boolean('administratively_suspended')->default(false);
            $t->boolean('cancel_at_period_end')->default(false);
            $t->timestamp('canceled_at')->nullable();
            $t->timestamp('ended_at')->nullable();
        });
        // Populate only the new coverage marker; existing period dates and historical records stay intact.
        DB::table('subscriptions')->where('access_kind', 'paid')->whereNotNull('period_end')->update(['paid_through' => DB::raw('period_end')]);
        Schema::table('subscription_periods', function (Blueprint $t): void {
            $t->string('billing_interval', 12)->default('monthly');
            $t->timestamp('superseded_at')->nullable();
            $t->unsignedBigInteger('credit_price_minor')->nullable();
        });
        Schema::table('usage_periods', function (Blueprint $t): void {
            $t->dropUnique(['subscription_period_id']);
            $t->unique(['subscription_period_id', 'starts_at'], 'usage_subscription_window');
        });
        Schema::table('purchase_requests', function (Blueprint $t): void {
            $t->string('intent', 24)->default('initial');
            $t->string('billing_interval', 12)->default('monthly');
            $t->timestamp('coverage_start')->nullable();
            $t->timestamp('coverage_end')->nullable();
            $t->ulid('base_period_id')->nullable();
            $t->foreign(['organization_id', 'base_period_id'], 'purchase_base_period')->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
            $t->char('cycle_key', 64)->nullable()->unique();
            $t->unsignedBigInteger('credit_minor')->default(0);
            $t->json('billing_snapshot')->nullable();
        });
        Schema::create('invoices', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('purchase_request_id')->unique();
            $t->string('status', 16)->default('open');
            $t->char('currency', 3);
            $t->unsignedBigInteger('subtotal_minor');
            $t->unsignedBigInteger('credit_minor')->default(0);
            $t->unsignedBigInteger('discount_minor')->default(0);
            $t->unsignedBigInteger('tax_minor')->default(0);
            $t->unsignedBigInteger('total_minor');
            $t->json('snapshot');
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->foreign(['organization_id', 'purchase_request_id'])->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
            $t->index(['organization_id', 'status']);
        });
        Schema::create('invoice_items', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('invoice_id')->constrained()->restrictOnDelete();
            $t->string('description');
            $t->bigInteger('amount_minor');
            $t->timestamps();
        });
        Schema::create('subscription_plan_changes', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('subscription_id');
            $t->foreignUlid('from_plan_version_id')->constrained('plan_versions')->restrictOnDelete();
            $t->foreignUlid('to_plan_version_id')->constrained('plan_versions')->restrictOnDelete();
            $t->string('billing_interval', 12);
            $t->string('status', 24);
            $t->timestamp('effective_at');
            $t->timestamp('applied_at')->nullable();
            $t->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign(['organization_id', 'subscription_id'], 'plan_change_subscription_fk')->references(['organization_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $t->index(['subscription_id', 'status']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Billing history is retained. Use reviewed forward recovery.');
    }
};
