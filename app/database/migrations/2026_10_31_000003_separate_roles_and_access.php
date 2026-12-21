<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $access = DB::table('workspace_menus')->where('key', 'access')->first();
        DB::table('workspace_menus')->insertOrIgnore(['key' => 'roles', 'label' => 'Roles', 'position' => $access?->position ?? 30, 'enabled' => $access?->enabled ?? true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('workspace_menus')->where('key', 'access')->whereIn('label', ['Roles & access', 'Roles & permissions'])->update(['label' => 'Access']);
    }

    public function down(): void
    {
        // Retain operator-customized navigation when application images roll back.
    }
};
