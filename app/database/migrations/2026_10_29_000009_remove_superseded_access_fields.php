<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('organization_user')->whereNull('role_id')->exists()) {
            throw new RuntimeException('Cannot clean up unmapped memberships.');
        }
        foreach (DB::table('organization_user')->get() as $membership) {
            $role = DB::table('organization_roles')->where('organization_id', $membership->organization_id)->where('id', $membership->role_id)->first();
            if (! $role || $role->key !== $membership->role) {
                throw new RuntimeException('Membership parity check failed.');
            }
        }
        Schema::table('organization_user', function (Blueprint $t): void {
            $t->dropColumn('role');
        });
        Schema::table('users', function (Blueprint $t): void {
            $t->dropColumn('is_platform_admin');
        });
        DB::table('access_roles')->where('scope', 'organization')->delete();
        Schema::table('access_roles', function (Blueprint $t): void {
            $t->dropUnique(['scope', 'key']);
            $t->dropColumn(['scope', 'permissions']);
            $t->unique('key');
        });

        Schema::table('organization_user', function (Blueprint $t): void {
            $t->unsignedBigInteger('role_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Use the reviewed access migration recovery procedure.');
    }
};
