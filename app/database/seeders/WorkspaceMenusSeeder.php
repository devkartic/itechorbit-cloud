<?php

namespace Database\Seeders;

use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class WorkspaceMenusSeeder extends Seeder
{
    public const MENUS = [
        ['key' => 'overview', 'label' => 'Dashboard', 'position' => 10],
        ['key' => 'security', 'label' => 'Security', 'position' => 11],
        ['key' => 'administration', 'label' => 'Platform summary', 'position' => 12],
        ['key' => 'registration', 'label' => 'Registration', 'position' => 20],
        ['key' => 'organizations', 'label' => 'All organizations', 'position' => 21],
        ['key' => 'users', 'label' => 'Users', 'position' => 30],
        ['key' => 'roles', 'label' => 'Roles', 'position' => 31],
        ['key' => 'access', 'label' => 'Access', 'position' => 32],
        ['key' => 'invitations', 'label' => 'Invitations', 'position' => 33],
        ['key' => 'audit', 'label' => 'Audit activity', 'position' => 34],
        ['key' => 'access-controls', 'label' => 'Platform controls', 'position' => 35],
        ['key' => 'commerce', 'label' => 'Plans', 'position' => 40],
        ['key' => 'subscriptions', 'label' => 'Subscriptions', 'position' => 41],
        ['key' => 'purchases', 'label' => 'Purchases', 'position' => 42],
        ['key' => 'approvals', 'label' => 'Approvals', 'position' => 43],
        ['key' => 'trials', 'label' => 'Trial campaigns', 'position' => 43],
        ['key' => 'promotions', 'label' => 'Promotions', 'position' => 44],
        ['key' => 'grants', 'label' => 'Complimentary access', 'position' => 45],
        ['key' => 'product-access', 'label' => 'Feature allowances', 'position' => 46],
        ['key' => 'usage', 'label' => 'Usage', 'position' => 50],
        ['key' => 'delivery', 'label' => 'Mail delivery', 'position' => 51],
        ['key' => 'getting-started', 'label' => 'Getting started', 'position' => 60],
        ['key' => 'api', 'label' => 'API access', 'position' => 61],
        ['key' => 'profile', 'label' => 'Profile', 'position' => 70],
        ['key' => 'notifications', 'label' => 'Notifications', 'position' => 90],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::MENUS as $menu) {
                if (! is_array(config('access.menus.'.$menu['key']))) {
                    throw new DomainException('A workspace menu has no application-owned route definition.');
                }
                // Existing labels, positions and disabled states are operator-owned.
                DB::table('workspace_menus')->insertOrIgnore([...$menu, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }
}
