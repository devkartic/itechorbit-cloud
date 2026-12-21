<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->json('metadata')->nullable();
        });
        Schema::create('access_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 16);
            $table->string('key', 16);
            $table->string('name', 80);
            $table->json('permissions');
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->unique(['scope', 'key']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('platform_role_id')->nullable()->constrained('access_roles')->restrictOnDelete();
        });
        $roles = [
            ['platform', 'super_admin', 'Super admin', [], true],
            ['platform', 'cloud_admin', 'Cloud admin', ['platform.view', 'platform.plan.manage', 'platform.subscriptions.manage', 'platform.organizations.manage', 'platform.organization-roles.manage'], false],
            ['organization', 'owner', 'Organization owner', ['view', 'manage', 'members'], true],
            ['organization', 'admin', 'Organization admin', ['view', 'manage'], false],
            ['organization', 'member', 'Organization member', ['view'], false],
        ];
        foreach ($roles as [$scope,$key,$name,$permissions,$system]) {
            DB::table('access_roles')->insert(['scope' => $scope, 'key' => $key, 'name' => $name, 'permissions' => json_encode($permissions), 'is_system' => $system, 'created_at' => now(), 'updated_at' => now()]);
        }
        $cloud = DB::table('access_roles')->where('scope', 'platform')->where('key', 'cloud_admin')->value('id');
        DB::table('users')->where('is_platform_admin', true)->update(['platform_role_id' => $cloud]);
        Schema::create('workspace_menus', function (Blueprint $table): void {
            $table->string('key', 32)->primary();
            $table->string('label', 60);
            $table->unsignedSmallInteger('position');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        foreach (['overview' => 'Overview', 'administration' => 'Administration', 'access' => 'Roles & access', 'organizations' => 'Organizations', 'getting-started' => 'Getting started', 'api' => 'API access', 'profile' => 'Profile & security'] as $key => $label) {
            DB::table('workspace_menus')->insert(['key' => $key, 'label' => $label, 'position' => (DB::table('workspace_menus')->count() + 1) * 10, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Access control rollback requires a reviewed recovery plan; no automatic data deletion.');
    }
};
