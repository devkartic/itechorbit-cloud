<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('workspace_menus')->where('key', 'overview')->where('label', 'Overview')->update(['label' => 'Dashboard']);
        DB::table('workspace_menus')->where('key', 'administration')->whereIn('label', ['Administration', 'Administration overview'])->update(['label' => 'Platform summary']);
    }

    public function down(): void
    {
        // Keep operator labels intact when application images are rolled back.
    }
};
