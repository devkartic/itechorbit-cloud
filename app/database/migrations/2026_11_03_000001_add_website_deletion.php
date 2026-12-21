<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['code' => 'websites.delete', 'scope' => 'organization', 'label' => 'Delete websites and associated data']);
        $permission = DB::table('permissions')->where('code', 'websites.delete')->value('id');
        // Only system owners receive this new destructive capability automatically.
        foreach (DB::table('organizations')->pluck('id') as $organization) {
            DB::table('organization_allowed_permissions')->insertOrIgnore(['organization_id' => $organization, 'permission_id' => $permission]);
        }
        foreach (DB::table('organization_roles')->where('key', 'owner')->where('is_system', true)->pluck('id') as $role) {
            DB::table('organization_role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
        }
        Schema::create('retired_payment_identities', function (Blueprint $table): void {
            $table->string('method', 40);
            $table->char('external_identity_hash', 64);
            $table->primary(['method', 'external_identity_hash']);
        });
        Schema::create('consumed_website_trials', function (Blueprint $table): void {
            $table->char('fingerprint', 64)->primary();
        });
        Schema::create('website_cleanup_tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->longText('payload');
            $table->timestamp('available_at')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Pending cleanup tasks must finish before a reviewed rollback.');
    }
};
