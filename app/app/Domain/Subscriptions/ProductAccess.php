<?php

namespace App\Domain\Subscriptions;

use App\Domain\Plans\ProductCatalog;
use App\Domain\Websites\WebsiteClaims;
use App\Models\Organization;
use App\Models\OrganizationProduct;
use App\Models\OutboxEvent;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionTrial;
use App\Models\TrialCampaign;
use App\Models\UsagePeriod;
use App\Models\User;
use App\Services\Audit;
use App\Services\ProductWebsite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductAccess
{
    public static function trialIdentity(string $organization, string $product, string $origin): string
    {
        return hash('sha256', $organization.'|'.$product.'|'.$origin);
    }

    public function ownership(Organization $org, string $productId, ?string $websiteId = null): OrganizationProduct
    {
        return DB::transaction(function () use ($org, $productId, $websiteId): OrganizationProduct {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $site = app(ProductWebsite::class)->selected($org, $websiteId);
            if (! $site && $org->websites()->exists()) {
                throw ValidationException::withMessages(['website' => 'Select the website for this purchase.']);
            }
            $legacy = $org->productsOwned()->where('product_id', $productId)->whereNull('website_id')->where('state', '!=', 'retired')->first();
            if ($site && $legacy) {
                $legacy->update(['website_id' => $site->id]);

                return $legacy;
            }

            return $org->productsOwned()->where('state', '!=', 'retired')->firstOrCreate(['product_id' => $productId, 'website_id' => $site?->id], ['state' => 'registered']);
        });
    }

    public function trial(Organization $org, User $actor, ?string $websiteId = null): SubscriptionTrial
    {
        Gate::forUser($actor)->authorize('subscriptions', $org);
        if (! $actor->hasVerifiedEmail() || ! $actor->is_active) {
            abort(403);
        }

        return DB::transaction(function () use ($org, $actor, $websiteId): SubscriptionTrial {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $plan = Plan::where('code', 'standard')->whereHas('product', fn ($q) => $q->where('code', 'ai-chatbot'))->where('is_active', true)->firstOrFail();
            $campaign = TrialCampaign::firstOrCreate(['code' => 'standard-seven-day'], ['plan_id' => $plan->id, 'duration_days' => 7, 'responses_total' => 100, 'indexed_pages' => 10, 'is_active' => true]);
            if (! $campaign->is_active) {
                throw ValidationException::withMessages(['trial' => 'Trial campaign is currently unavailable.']);
            }
            $ownership = $this->ownership($org, $plan->product_id, $websiteId);
            $origin = $ownership->website?->origin;
            $usedBefore = $origin && DB::table('consumed_website_trials')->where('fingerprint', self::trialIdentity($org->id, $plan->product_id, $origin))->exists();
            if ($usedBefore || SubscriptionTrial::where('organization_product_id', $ownership->id)->exists() || $ownership->subscriptions()->whereNotNull('period_start')->exists()) {
                throw ValidationException::withMessages(['trial' => 'This website has already used a trial or subscription. Choose a paid plan to continue.']);
            }
            if ($ownership->website && ! app(WebsiteClaims::class)->current($ownership->website)) {
                throw ValidationException::withMessages(['website_id' => 'Verify website ownership before starting your trial. Your trial time will not start until then.']);
            }
            $version = $plan->versions()->latest('version')->firstOrFail();
            $period = $this->activate($org, $ownership, $version, 'trial', [...ProductCatalog::defaults($campaign->responses_total, $campaign->indexed_pages), 'api_access' => false], now()->addDays($campaign->duration_days));
            $trial = SubscriptionTrial::create(['trial_campaign_id' => $campaign->id, 'organization_id' => $org->id, 'organization_product_id' => $ownership->id, 'subscription_period_id' => $period->id, 'state' => 'active', 'starts_at' => $period->starts_at, 'expires_at' => $period->ends_at]);
            OutboxEvent::firstOrCreate(['event_key' => 'trial:'.$trial->id.':activated'], ['organization_id' => $org->id, 'type' => 'trial.activated', 'subject_id' => $trial->id]);
            Audit::record($actor, $org, 'trial.activated', $trial->id);

            return $trial;
        });
    }

    /** Internal transition called only after authorized trial/grant/payment validation.
     * @param array<string,int|bool> $values */
    public function activate(Organization $org, OrganizationProduct $ownership, PlanVersion $version, string $kind, array $values, \DateTimeInterface $end): SubscriptionPeriod
    {
        if (! in_array($kind, ['trial', 'complimentary'], true)) {
            throw ValidationException::withMessages(['payment' => 'Paid access requires verified invoice settlement.']);
        }

        return DB::transaction(function () use ($org, $ownership, $version, $kind, $values, $end): SubscriptionPeriod {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            if ($ownership->organization_id !== $org->id || $ownership->product_id !== $version->product_id || ! $org->fresh()->is_active || $org->fresh()->onboarding_status !== 'ready') {
                abort(403);
            }
            $subscription = Subscription::firstOrCreate(['organization_id' => $org->id, 'product_id' => $ownership->product_id, 'organization_product_id' => $ownership->id], ['plan_id' => $version->plan_id, 'status' => 'pending', 'organization_product_id' => $ownership->id]);
            if ($subscription->period_end?->isFuture() && in_array($subscription->access_kind, ['paid', 'complimentary', 'legacy'], true)) {
                throw ValidationException::withMessages(['subscription' => 'A current contracted period must end before renewal/upgrade activation.']);
            }
            $start = now();
            if ($subscription->access_kind === 'trial' && $kind !== 'trial' && $subscription->current_period_id) {
                $subscription->currentPeriod()->update(['ends_at' => $start]);
                UsagePeriod::where('subscription_period_id', $subscription->current_period_id)->update(['ends_at' => $start]);
            }
            $subscription->update(['organization_product_id' => $ownership->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'access_kind' => $kind, 'status' => $kind === 'trial' ? 'trialing' : 'active', 'limits' => $values, 'price_minor' => 0, 'currency' => $version->currency, 'period_start' => $start, 'period_end' => $end]);
            $period = $subscription->currentPeriod()->firstOrFail();
            UsagePeriod::create(['organization_id' => $org->id, 'subscription_id' => $subscription->id, 'subscription_period_id' => $period->id, 'starts_at' => $start, 'ends_at' => $end, 'response_limit' => $values['monthly_responses']]);
            $subscription->update(['current_period_id' => $period->id]);
            $ownership->update(['state' => 'active']);
            SubscriptionTrial::where('organization_product_id', $ownership->id)->where('state', 'active')->where('subscription_period_id', '!=', $period->id)->update(['state' => 'converted', 'converted_at' => now()]);
            OutboxEvent::firstOrCreate(['event_key' => 'period:'.$period->id.':activated'], ['organization_id' => $org->id, 'type' => 'subscription.activated', 'subject_id' => $period->id]);

            return $period;
        });
    }
}
