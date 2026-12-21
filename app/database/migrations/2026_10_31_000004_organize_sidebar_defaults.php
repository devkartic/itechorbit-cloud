<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $defaults = [
            'overview' => [10, 10], 'security' => [60, 11], 'administration' => [20, 12],
            'registration' => [24, 20], 'organizations' => [40, 21],
            'users' => [25, 30], 'roles' => [30, 31], 'access' => [30, 32], 'invitations' => [60, 33], 'audit' => [45, 34], 'access-controls' => [60, 35],
            'commerce' => [42, 40], 'subscriptions' => [60, 41], 'purchases' => [60, 42], 'trials' => [60, 43], 'grants' => [60, 45], 'product-access' => [55, 46],
            'usage' => [44, 50], 'delivery' => [60, 51], 'getting-started' => [50, 60], 'api' => [60, 61], 'profile' => [70, 70], 'notifications' => [90, 71],
        ];
        // Updated menu rows are operator-owned; migrate only unmodified legacy defaults.
        foreach ($defaults as $key => [$before, $after]) {
            DB::table('workspace_menus')->where('key', $key)->where('position', $before)->whereColumn('created_at', 'updated_at')->update(['position' => $after]);
        }
        foreach (['commerce' => ['Plans & purchases', 'Plans'], 'product-access' => ['Trials & entitlements', 'Feature allowances'], 'usage' => ['Usage & inference', 'Usage'], 'profile' => ['Profile & security', 'Profile']] as $key => [$before, $after]) {
            DB::table('workspace_menus')->where('key', $key)->where('label', $before)->update(['label' => $after]);
        }
        DB::table('workspace_menus')->insertOrIgnore(['key' => 'promotions', 'label' => 'Promotions', 'position' => 44, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Retain customized navigation on application rollback.
    }
};
