<?php

use App\Access\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->unsignedInteger('auth_version')->default(0));
        foreach (['access_roles', 'organization_roles'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('description', 500)->nullable());
        }
        Schema::create('organization_ownership_transfers', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('initiated_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $t->string('state', 24)->default('pending');
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'state'], 'ownership_transfer_state');
        });
        Schema::create('organization_entitlement_overrides', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->ulid('subscription_period_id');
            $t->foreign(['organization_id', 'subscription_period_id'], 'override_tenant_period')->references(['organization_id', 'id'])->on('subscription_periods')->restrictOnDelete();
            $t->foreignUlid('product_feature_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('value');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('reason', 500);
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'subscription_period_id'], 'override_period_lookup');
        });
        Schema::create('entitlement_events', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('organization_entitlement_override_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('action', 24);
            $t->string('reason', 500);
            $t->timestamps();
        });
        Schema::create('outbox_event_recipients', function (Blueprint $t): void {
            $t->foreignUlid('outbox_event_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->primary(['outbox_event_id', 'user_id']);
        });
        Schema::table('notification_deliveries', function (Blueprint $t): void {
            $t->timestamp('read_at')->nullable();
            $t->timestamp('failed_at')->nullable();
            $t->string('failure_code', 80)->nullable();
        });
        Schema::table('purchase_requests', fn (Blueprint $t) => $t->timestamp('expires_at')->nullable());
        DB::table('purchase_requests')->whereIn('state', ['pending_payment', 'pending_verification', 'information_required', 'under_review'])->update(['expires_at' => now()->addDays(7)]);
        foreach (Catalog::platform() as $code => $label) {
            DB::table('permissions')->updateOrInsert(['code' => $code], ['scope' => 'platform', 'label' => $label]);
        }
        // New organization admin defaults include staff management. Existing roles
        // remain unchanged until their owner explicitly edits their delegation.
        foreach (['notifications' => ['Notifications', 90], 'product-access' => ['Trials & entitlements', 55]] as $key => [$label,$position]) {
            DB::table('workspace_menus')->insertOrIgnore(['key' => $key, 'label' => $label, 'position' => $position, 'enabled' => true]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Ownership, entitlement and delivery history require forward recovery.');
    }
};
