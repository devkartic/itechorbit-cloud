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
        Schema::create('permissions', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 80)->unique();
            $t->string('scope', 16);
            $t->string('label', 120);
        });
        foreach (['platform' => Catalog::platform(), 'organization' => Catalog::organization()] as $scope => $items) {
            foreach ($items as $code => $label) {
                DB::table('permissions')->insert(['code' => $code, 'scope' => $scope, 'label' => $label]);
            }
        }
        Schema::table('access_roles', function (Blueprint $t): void {
            $t->unsignedInteger('rank')->default(20);
            $t->timestamp('archived_at')->nullable();
        });
        foreach (['role_permissions', 'role_delegable_permissions'] as $name) {
            Schema::create($name, function (Blueprint $t): void {
                $t->foreignId('role_id')->constrained('access_roles')->restrictOnDelete();
                $t->foreignId('permission_id')->constrained()->restrictOnDelete();
                $t->primary(['role_id', 'permission_id']);
            });
        }
        Schema::create('organization_roles', function (Blueprint $t): void {
            $t->id();
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->string('key', 16);
            $t->string('name', 80);
            $t->unsignedInteger('rank')->default(20);
            $t->boolean('is_system')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'key']);
            $t->unique(['organization_id', 'id']);
        });
        Schema::create('organization_role_permissions', function (Blueprint $t): void {
            $t->foreignId('role_id')->constrained('organization_roles')->restrictOnDelete();
            $t->foreignId('permission_id')->constrained()->restrictOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });
        Schema::table('users', function (Blueprint $t): void {
            $t->boolean('is_active')->default(true);
        });
        Schema::table('organizations', function (Blueprint $t): void {
            $t->boolean('is_active')->default(true);
        });
        Schema::create('organization_allowed_permissions', function (Blueprint $t): void {
            $t->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('permission_id')->constrained()->restrictOnDelete();
            $t->primary(['organization_id', 'permission_id']);
        });
        Schema::table('organization_user', function (Blueprint $t): void {
            $t->unsignedBigInteger('role_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreign(['organization_id', 'role_id'])->references(['organization_id', 'id'])->on('organization_roles')->restrictOnDelete();
        });
        $permissions = DB::table('permissions')->pluck('id', 'code');
        foreach (DB::table('access_roles')->where('scope', 'platform')->get() as $role) {
            DB::table('access_roles')->where('id', $role->id)->update(['rank' => $role->key === 'super_admin' ? 0 : 10]);
            foreach (json_decode($role->permissions, true) as $code) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permissions[$code]]);
            }
        }
        $templates = DB::table('access_roles')->where('scope', 'organization')->get();
        foreach (DB::table('organizations')->get() as $org) {
            foreach (Catalog::organization() as $code => $label) {
                DB::table('organization_allowed_permissions')->insert(['organization_id' => $org->id, 'permission_id' => $permissions[$code]]);
            }
            foreach ($templates as $template) {
                $codes = $template->key === 'owner' ? array_keys(Catalog::organization()) : Catalog::expand(json_decode($template->permissions, true));
                $id = DB::table('organization_roles')->insertGetId(['organization_id' => $org->id, 'key' => $template->key, 'name' => $template->name, 'rank' => $template->key === 'owner' ? 0 : ($template->key === 'admin' ? 10 : 20), 'is_system' => $template->key === 'owner', 'created_at' => now(), 'updated_at' => now()]);
                foreach ($codes as $code) {
                    if (isset($permissions[$code])) {
                        DB::table('organization_role_permissions')->insert(['role_id' => $id, 'permission_id' => $permissions[$code]]);
                    }
                }
                DB::table('organization_user')->where('organization_id', $org->id)->where('role', $template->key)->update(['role_id' => $id]);
            }
        }
        if (DB::table('organization_user')->whereNull('role_id')->exists()) {
            throw new RuntimeException('Unmapped membership; migration requires operator review.');
        }
        // Preserve a structured historical snapshot before removing superseded definitions.
        DB::table('audit_events')->insert(['id' => (string) Str::ulid(), 'actor_id' => null, 'organization_id' => null, 'action' => 'access.schema.normalized', 'subject_id' => null, 'metadata' => json_encode(['legacy_roles' => $templates->all()]), 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('access_invitations', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('email');
            $t->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('platform_role_id')->nullable()->constrained('access_roles')->restrictOnDelete();
            $t->unsignedBigInteger('organization_role_id')->nullable();
            $t->foreign(['organization_id', 'organization_role_id'])->references(['organization_id', 'id'])->on('organization_roles')->restrictOnDelete();
            $t->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'email']);
        });
        foreach (['users' => 'Users', 'audit' => 'Audit activity'] as $key => $label) {
            DB::table('workspace_menus')->insert(['key' => $key, 'label' => $label, 'position' => $key === 'users' ? 25 : 45, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Normalized access rollback requires reviewed backup recovery.');
    }
};
