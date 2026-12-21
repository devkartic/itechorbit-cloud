<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $purchases = DB::table('workspace_menus')->where('key', 'purchases')->first();
        DB::table('workspace_menus')->insertOrIgnore(['key' => 'approvals', 'label' => 'Approvals', 'position' => 43, 'enabled' => $purchases?->enabled ?? true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('workspace_menus')->where('key', 'purchases')->where('label', 'Purchases & payments')->update(['label' => 'Purchases']);
    }

    public function down(): void
    {
        // Preserve operator navigation on application rollback.
    }
};
