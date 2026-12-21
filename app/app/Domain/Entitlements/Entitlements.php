<?php

namespace App\Domain\Entitlements;

use App\Domain\Notifications\Events;
use App\Domain\Plans\ProductCatalog;
use App\Models\EntitlementEvent;
use App\Models\EntitlementOverride;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\ProductFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Audit;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class Entitlements
{
    /**
     * @param  array<string,int|bool>  $base
     * @return array<string,int|bool>
     */
    public function effective(Subscription $subscription, array $base): array
    {
        if (! $subscription->current_period_id) {
            return $base;
        }
        foreach (EntitlementOverride::where('organization_id', $subscription->organization_id)->where('subscription_period_id', $subscription->current_period_id)->whereNull('revoked_at')->where('starts_at', '<=', now())->where('ends_at', '>', now())->with('feature')->orderBy('created_at')->orderBy('id')->get() as $override) {
            $key = array_search($override->feature->code, ProductCatalog::MAP, true);
            if ($key !== false) {
                $base[$key] = $override->value;
            }
        }

        return $base;
    }

    public function grant(Organization $org, User $actor, string $code, int $value, string $reason, \DateTimeInterface $expires, ?string $websiteId = null): EntitlementOverride
    {
        Gate::forUser($actor)->authorize('platform.entitlements.manage');

        return DB::transaction(function () use ($org, $actor, $code, $value, $reason, $expires, $websiteId): EntitlementOverride {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $subscription = app(Subscriptions::class)->active($org, $websiteId);
            if (! in_array($subscription->access_kind, ['paid', 'complimentary'], true) || ! in_array($code, ['chatbot.monthly_responses', 'chatbot.max_indexed_pages'], true) || $value < 0 || $value > ($code === 'chatbot.monthly_responses' ? 100000000 : 1000000) || strlen(trim($reason)) < 10 || $expires <= now() || $expires > $subscription->period_end) {
                throw ValidationException::withMessages(['override' => 'Only bounded response/page limits for a current paid or complimentary period may be overridden, with a reason and expiry within that period.']);
            }
            $feature = ProductFeature::where('product_id', $subscription->product_id)->where('code', $code)->firstOrFail();
            $period = $org->usagePeriods()->where('subscription_period_id', $subscription->current_period_id)->lockForUpdate()->firstOrFail();
            $minimum = $code === 'chatbot.monthly_responses' ? $period->used + $period->reserved : (int) KnowledgeSource::where('organization_id', $org->id)->whereIn('chatbot_id', $org->chatbots()->where('website_id', $subscription->ownership->website_id)->select('id'))->where('enabled', true)->sum('indexed_units');
            if ($value < $minimum) {
                throw ValidationException::withMessages(['value' => 'The allowance cannot be below committed usage or retained indexed content.']);
            }
            foreach (EntitlementOverride::where('organization_id', $org->id)->where('subscription_period_id', $subscription->current_period_id)->where('product_feature_id', $feature->id)->whereNull('revoked_at')->get() as $previous) {
                $previous->update(['revoked_at' => now()]);
                EntitlementEvent::create(['organization_id' => $org->id, 'organization_entitlement_override_id' => $previous->id, 'actor_id' => $actor->id, 'action' => 'superseded', 'reason' => $reason]);
            }
            $override = EntitlementOverride::create(['organization_id' => $org->id, 'subscription_period_id' => $subscription->current_period_id, 'product_feature_id' => $feature->id, 'value' => $value, 'created_by' => $actor->id, 'reason' => $reason, 'starts_at' => now(), 'ends_at' => $expires]);
            EntitlementEvent::create(['organization_id' => $org->id, 'organization_entitlement_override_id' => $override->id, 'actor_id' => $actor->id, 'action' => 'granted', 'reason' => $reason]);
            if ($code === 'chatbot.monthly_responses') {
                $period->update(['response_limit' => $value]);
            }
            Audit::record($actor, $org, 'entitlement.override.granted', $override->id, ['feature' => $code, 'value' => $value, 'reason' => $reason]);
            Events::record('entitlement.changed', 'override:'.$override->id.':granted', $org->id, $override->id);

            return $override;
        }, 3);
    }

    public function revoke(Organization $org, User $actor, string $id, string $reason): void
    {
        Gate::forUser($actor)->authorize('platform.entitlements.manage');
        DB::transaction(function () use ($org, $actor, $id, $reason): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $override = EntitlementOverride::where('organization_id', $org->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($override->revoked_at) {
                return;
            }
            $subscription = $override->period->subscription;
            if ($subscription->current_period_id === $override->subscription_period_id && $override->ends_at->isFuture()) {
                $base = (int) $override->period->features()->whereKey($override->product_feature_id)->firstOrFail()->getRelation('pivot')->getAttribute('value');
                $used = $override->feature->code === 'chatbot.monthly_responses' ? $org->usagePeriods()->where('subscription_period_id', $subscription->current_period_id)->selectRaw('used + reserved AS committed')->firstOrFail()->getAttribute('committed') : KnowledgeSource::where('organization_id', $org->id)->whereIn('chatbot_id', $org->chatbots()->where('website_id', $subscription->ownership->website_id)->select('id'))->where('enabled', true)->sum('indexed_units');
                if ($base < $used) {
                    throw ValidationException::withMessages(['override' => 'The contracted allowance is below committed usage; retain the override until expiry or reduce retained content first.']);
                }
            }
            $override->update(['revoked_at' => now()]);
            EntitlementEvent::create(['organization_id' => $org->id, 'organization_entitlement_override_id' => $id, 'actor_id' => $actor->id, 'action' => 'revoked', 'reason' => $reason]);
            Audit::record($actor, $org, 'entitlement.override.revoked', $id, ['reason' => $reason]);
            Events::record('entitlement.changed', 'override:'.$id.':revoked', $org->id, $id);
        }, 3);
    }
}
