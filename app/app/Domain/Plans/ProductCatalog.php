<?php

namespace App\Domain\Plans;

use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Product;
use App\Models\ProductFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductCatalog
{
    // Initial commercial configuration. Existing plans and versions are never overwritten.
    public const PLANS = [
        'standard' => ['responses' => 1000, 'pages' => 50, 'price_minor' => 500, 'currency' => 'USD', 'available' => true],
        'business' => ['responses' => 2000, 'pages' => 100, 'price_minor' => 800, 'currency' => 'USD', 'available' => true],
        'pro' => ['responses' => 3000, 'pages' => 150, 'price_minor' => 1000, 'currency' => 'USD', 'available' => true],
    ];

    public const MAP = ['websites' => 'chatbot.max_websites', 'chatbots' => 'chatbot.max_bots', 'monthly_responses' => 'chatbot.monthly_responses', 'indexed_pages' => 'chatbot.max_indexed_pages', 'sync_interval_hours' => 'chatbot.sync_interval_hours', 'api_access' => 'chatbot.api_access', 'widget' => 'chatbot.widget', 'conversation_history' => 'chatbot.conversation_history', 'branding' => 'organization.branding', 'staff_roles' => 'organization.staff_roles'];

    public const PERMISSIONS = [
        'chatbot.max_websites' => ['websites.create', 'websites.verify'],
        'chatbot.max_bots' => ['chatbots.create', 'chatbots.update', 'chatbots.publish'],
        'chatbot.monthly_responses' => ['chatbots.use'],
        'chatbot.max_indexed_pages' => ['knowledge.create', 'knowledge.update', 'knowledge.upload', 'knowledge.sync'],
        'chatbot.api_access' => ['keys.create', 'keys.revoke'],
        'chatbot.conversation_history' => ['conversations.export'],
    ];

    /** @return array<string,int|bool> */
    public static function defaults(int $responses = 1000, int $pages = 50): array
    {
        return ['websites' => 1, 'chatbots' => 1, 'monthly_responses' => $responses, 'indexed_pages' => $pages, 'sync_interval_hours' => 6, 'api_access' => true, 'widget' => true, 'conversation_history' => true, 'branding' => true, 'staff_roles' => true];
    }

    public function seed(): void
    {
        DB::transaction(function (): void {
            $this->seedProduct();
            $this->seedPlans();
        });
    }

    public function seedProduct(): void
    {
        DB::transaction(function (): void {
            $product = Product::firstOrCreate(['code' => 'ai-chatbot'], ['name' => 'iTechOrbit AI Assistant']);
            foreach (self::MAP as $key => $code) {
                $feature = ProductFeature::firstOrCreate(['product_id' => $product->id, 'code' => $code], ['type' => is_bool(self::defaults()[$key]) ? 'boolean' : 'integer', 'is_fixed' => ! in_array($key, ['monthly_responses', 'indexed_pages'], true)]);
                $feature->permissions()->syncWithoutDetaching(Permission::where('scope', 'organization')->whereIn('code', self::PERMISSIONS[$code] ?? [])->pluck('id'));
            }
        });
    }

    public function seedPlans(): void
    {
        DB::transaction(function (): void {
            $product = Product::where('code', 'ai-chatbot')->firstOrFail();
            foreach (self::PLANS as $code => $terms) {
                $responses = $terms['responses'];
                $pages = $terms['pages'];
                $plan = Plan::firstOrCreate(['product_id' => $product->id, 'code' => $code], ['name' => ucfirst($code), 'billing_cycle' => 'monthly', 'price_minor' => $terms['price_minor'], 'currency' => $terms['currency'], 'limits' => array_diff_key(self::defaults($responses, $pages), ['branding' => true, 'staff_roles' => true]), 'is_active' => $terms['available'], 'is_public' => $terms['available'], 'is_purchasable' => $terms['available']]);
                if (! $plan->versions()->exists()) {
                    $this->publish($plan, self::defaults($responses, $pages), $plan->price_minor, $plan->currency);
                }
            }
        });
    }

    /** @return array<int,array<string,mixed>> */
    public function listing(bool $publicOnly = true): array
    {
        return Plan::with(['product', 'latestVersion.features'])
            ->when($publicOnly, fn ($query) => $query->where('is_active', true)->where('is_public', true))
            ->orderBy('name')->get()->map(function (Plan $plan): array {
                $version = $plan->latestVersion;

                return [
                    ...$plan->only('id', 'name', 'code', 'billing_cycle', 'is_active', 'is_public', 'is_purchasable'),
                    'product' => $plan->product->only('id', 'code', 'name'),
                    'version_id' => $version?->id,
                    'yearly_price_minor' => $version?->yearly_price_minor,
                    'price_minor' => $version?->price_minor,
                    'currency' => $version?->currency,
                    'limits' => $version ? $this->values($version) : [],
                ];
            })->all();
    }

    /** @param array<string,int|bool> $values */
    public function publish(Plan $plan, array $values, ?int $price, ?string $currency, ?int $yearlyPrice = null): PlanVersion
    {
        if (array_diff(array_keys($values), array_keys(self::MAP)) !== []) {
            throw ValidationException::withMessages(['limits' => 'Unknown feature.']);
        }
        $values = [...self::defaults(), ...$values];
        foreach (['websites' => 1, 'chatbots' => 1, 'sync_interval_hours' => 6, 'api_access' => true, 'branding' => true, 'staff_roles' => true, 'widget' => true, 'conversation_history' => true] as $key => $fixed) {
            if ($values[$key] !== $fixed) {
                throw ValidationException::withMessages(['limits' => 'Fixed product capabilities cannot be changed.']);
            }
        }
        if (! is_int($values['monthly_responses']) || ! is_int($values['indexed_pages']) || $values['monthly_responses'] < 0 || $values['monthly_responses'] > 100000000 || $values['indexed_pages'] < 0 || $values['indexed_pages'] > 1000000) {
            throw ValidationException::withMessages(['limits' => 'Invalid configurable feature limit.']);
        }
        if (($price === null) !== ($currency === null) || ($price !== null && ($price < 0 || $price > 100000000)) || ($currency !== null && ! preg_match('/^[A-Z]{3}$/D', $currency))) {
            throw ValidationException::withMessages(['price' => 'Configure a valid price and currency together.']);
        }

        if ($yearlyPrice !== null && ($yearlyPrice < 0 || $yearlyPrice > 100000000 || $currency === null)) {
            throw ValidationException::withMessages(['yearly_price_minor' => 'Annual price requires a valid currency and bounded minor units.']);
        }

        return DB::transaction(function () use ($plan, $values, $price, $currency, $yearlyPrice): PlanVersion {
            Plan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $version = $plan->versions()->create(['product_id' => $plan->product_id, 'version' => ($plan->versions()->max('version') ?? 0) + 1, 'price_minor' => $price, 'currency' => $currency, ...($yearlyPrice === null ? [] : ['yearly_price_minor' => $yearlyPrice])]);
            $features = ProductFeature::where('product_id', $plan->product_id)->pluck('id', 'code');
            $pivot = [];
            foreach (self::MAP as $key => $code) {
                $pivot[$features[$code]] = ['product_id' => $plan->product_id, 'value' => (int) $values[$key]];
            }
            $version->features()->sync($pivot);

            return $version;
        });
    }

    /** @return array<string,int|bool> */
    public function values(PlanVersion $version): array
    {
        $result = [];
        foreach ($version->features as $feature) {
            $key = array_search($feature->code, self::MAP, true);
            if ($key !== false) {
                $result[$key] = $feature->type === 'boolean' ? (bool) $feature->getRelation('pivot')->getAttribute('value') : (int) $feature->getRelation('pivot')->getAttribute('value');
            }
        }

        return $result;
    }
}
