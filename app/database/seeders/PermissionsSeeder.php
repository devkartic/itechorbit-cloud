<?php

namespace Database\Seeders;

use App\Access\Catalog;
use App\Models\Permission;
use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (['platform' => Catalog::platform(), 'organization' => Catalog::organization()] as $scope => $definitions) {
                foreach ($definitions as $code => $label) {
                    $permission = Permission::firstOrCreate(['code' => $code], ['scope' => $scope, 'label' => $label]);
                    if ($permission->scope !== $scope) {
                        throw new DomainException('An application permission has an incompatible scope: '.$code.'. Existing records were preserved.');
                    }
                }
            }
        });
    }
}
