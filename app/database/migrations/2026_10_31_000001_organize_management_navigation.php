<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['grants' => 'Complimentary access', 'access-controls' => 'Platform controls', 'security' => 'Security', 'invitations' => 'Invitations', 'trials' => 'Trial campaigns', 'subscriptions' => 'Subscriptions', 'purchases' => 'Purchases & payments', 'delivery' => 'Mail delivery'] as $key => $label) {
            DB::table('workspace_menus')->insertOrIgnore(['key' => $key, 'label' => $label, 'position' => 60, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Preserve operator-customized menu records. Older releases ignore unknown keys.
    }
};
