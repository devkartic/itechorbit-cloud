<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['registration' => ['Organization registration', 'Registration'], 'organizations' => ['Organizations', 'All organizations']] as $key => [$before, $after]) {
            DB::table('workspace_menus')->where('key', $key)->where('label', $before)->update(['label' => $after]);
        }
    }

    public function down(): void
    {
        // Preserve operator labels when rolling application images back.
    }
};
