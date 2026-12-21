<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', fn (Blueprint $table) => $table->json('excluded_paths')->nullable());
        DB::table('permissions')->insertOrIgnore(['code' => 'websites.update', 'scope' => 'organization', 'label' => 'Manage website name and public crawl rules']);
        $permission = DB::table('permissions')->where('code', 'websites.update')->value('id');
        foreach (DB::table('organizations')->pluck('id') as $org) {
            DB::table('organization_allowed_permissions')->insertOrIgnore(['organization_id' => $org, 'permission_id' => $permission]);
        }
        foreach (DB::table('organization_roles')->where('key', 'owner')->where('is_system', true)->pluck('id') as $role) {
            DB::table('organization_role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Website crawl policy requires a reviewed forward migration.');
    }
};
