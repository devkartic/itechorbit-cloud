<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['code' => 'organization.update', 'scope' => 'organization', 'label' => 'Edit organization details']);
        $permission = DB::table('permissions')->where('code', 'organization.update')->value('id');
        foreach (DB::table('organizations')->pluck('id') as $organization) {
            DB::table('organization_allowed_permissions')->insertOrIgnore(['organization_id' => $organization, 'permission_id' => $permission]);
        }
        foreach (DB::table('organization_roles')->where('key', 'owner')->where('is_system', true)->pluck('id') as $role) {
            DB::table('organization_role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Permission changes require a reviewed forward migration.');
    }
};
