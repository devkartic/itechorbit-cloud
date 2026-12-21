<?php

namespace App\Services;

use App\Access\ApiScopes;
use App\Access\Catalog;
use App\Domain\Plans\ProductCatalog;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\Product;
use App\Models\ProductFeature;
use App\Models\TrialCampaign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ApplicationDefaultsCheck
{
    /** @return array{errors:list<string>,notices:list<string>} */
    public function inspect(): array
    {
        $errors = $notices = [];
        foreach (['permissions', 'api_scopes', 'access_roles', 'role_permissions', 'role_delegable_permissions', 'workspace_menus', 'products', 'product_features', 'feature_permissions', 'plans', 'plan_versions', 'plan_entitlements', 'trial_campaigns'] as $table) {
            if (! Schema::hasTable($table)) {
                $errors[] = 'Missing table: '.$table.'. Run migrations first.';
            }
        }
        if ($errors !== []) {
            return compact('errors', 'notices');
        }
        $permissions = Permission::all()->keyBy('code');
        foreach (['platform' => Catalog::platform(), 'organization' => Catalog::organization()] as $scope => $definitions) {
            foreach ($definitions as $code => $label) {
                if ($permissions->get($code)?->scope !== $scope) {
                    $errors[] = 'Missing or incompatible '.$scope.' permission: '.$code;
                }
            }
        }
        foreach (array_diff(ApiScopes::ALL, DB::table('api_scopes')->pluck('code')->all()) as $code) {
            $errors[] = 'Missing API scope: '.$code;
        }
        foreach (['super_admin' => 1, 'cloud_admin' => 2] as $key => $id) {
            $role = PlatformRole::whereKey($id)->first();
            if (! $role || $role->key !== $key || $role->archived_at !== null) {
                $errors[] = 'Missing, conflicting or archived platform role: '.$key.' (expected ID '.$id.').';
            } elseif ($key === 'cloud_admin' && ! $role->permissions()->exists()) {
                $notices[] = 'Cloud Admin has no permissions. Existing role customizations are preserved; review Access if this is unintended.';
            }
        }
        $menus = DB::table('workspace_menus')->pluck('enabled', 'key');
        foreach (array_keys(config('access.menus')) as $key) {
            if (! $menus->has($key)) {
                $errors[] = 'Missing workspace menu: '.$key;
            }
        }
        $product = Product::where('code', 'ai-chatbot')->first();
        if (! $product) {
            $errors[] = 'Missing AI Assistant product.';

            return compact('errors', 'notices');
        }
        $features = ProductFeature::where('product_id', $product->id)->with('permissions')->get()->keyBy('code');
        foreach (ProductCatalog::MAP as $key => $code) {
            $feature = $features->get($code);
            if (! $feature) {
                $errors[] = 'Missing product feature: '.$code;

                continue;
            }
            $expectedType = is_bool(ProductCatalog::defaults()[$key]) ? 'boolean' : 'integer';
            if ($feature->type !== $expectedType) {
                $errors[] = 'Incompatible product feature type: '.$code;
            }
            foreach (array_diff(ProductCatalog::PERMISSIONS[$code] ?? [], $feature->permissions->pluck('code')->all()) as $permission) {
                $errors[] = 'Missing feature permission mapping: '.$code.' -> '.$permission;
            }
        }
        $purchaseReady = 0;
        foreach (array_keys(ProductCatalog::PLANS) as $code) {
            $plan = Plan::where('product_id', $product->id)->where('code', $code)->first();
            if (! $plan) {
                $errors[] = 'Missing subscription plan: '.$code;

                continue;
            }
            $version = $plan->versions()->latest('version')->first();
            if (! $version || $version->product_id !== $product->id) {
                $errors[] = 'Missing or incompatible published version for plan: '.$code;

                continue;
            }
            $versionFeatures = $version->features;
            $missing = array_diff(array_values(ProductCatalog::MAP), $versionFeatures->where('product_id', $product->id)->pluck('code')->all());
            if ($missing !== []) {
                $errors[] = 'Incomplete published entitlements for '.$code.': '.implode(', ', $missing);
            }
            $validPrice = $version->price_minor !== null && $version->price_minor >= 0
                && preg_match('/^[A-Z]{3}$/D', (string) $version->currency);
            if ($plan->is_active && $plan->is_public && $plan->is_purchasable) {
                if (! $validPrice) {
                    $errors[] = 'Purchasable plan has no valid published price/currency: '.$code;
                } elseif ($missing === []) {
                    $purchaseReady++;
                }
            } else {
                $notices[] = ucfirst($code).' is unavailable for purchase. Configure its price and availability when ready.';
            }
        }
        if ($purchaseReady === 0) {
            $errors[] = 'No purchase-ready subscription plan is available.';
        }
        $trial = TrialCampaign::where('code', 'standard-seven-day')->first();
        if (! $trial || ! Plan::whereKey($trial->plan_id)->where('product_id', $product->id)->exists()
            || $trial->duration_days < 1) {
            $errors[] = 'Missing or incompatible standard trial campaign.';
        } elseif (! $trial->is_active) {
            $notices[] = 'The standard trial campaign is disabled.';
        }

        return compact('errors', 'notices');
    }
}
