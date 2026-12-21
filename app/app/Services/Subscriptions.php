<?php

namespace App\Services;

use App\Domain\Billing\Billing;
use App\Domain\Billing\Renewals;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class Subscriptions
{
    public function standard(): Plan
    {
        return Plan::where('code', 'standard')->whereHas('product', fn ($query) => $query->where('code', 'ai-chatbot'))->firstOrFail();
    }

    public function request(Organization $organization, User $actor): Subscription
    {
        Gate::forUser($actor)->authorize('subscriptions', $organization);

        return DB::transaction(function () use ($organization, $actor): Subscription {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $plan = $this->standard();
            $ownership = app(ProductAccess::class)->ownership($organization, $plan->product_id);
            $existing = $organization->subscriptions()->where('organization_product_id', $ownership->id)->first();
            if ($existing) {
                return $existing;
            }
            $ownership = app(ProductAccess::class)->ownership($organization, $plan->product_id);
            $subscription = $organization->subscriptions()->create(['product_id' => $plan->product_id, 'plan_id' => $plan->id, 'organization_product_id' => $ownership->id, 'status' => 'pending']);
            Audit::record($actor, $organization, 'subscription.requested', $subscription->id);

            return $subscription;
        }, 3);
    }

    public function active(Organization $organization, ?string $websiteId = null): Subscription
    {
        if (! Organization::whereKey($organization->id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['access' => 'This organization is suspended.']);
        }
        $site = app(ProductWebsite::class)->selected($organization, $websiteId);
        $query = $organization->subscriptions()->whereIn('status', ['active', 'trialing'])
            ->where('period_start', '<=', now())->where('period_end', '>', now())
            ->whereHas('plan.product', fn ($query) => $query->where('code', 'ai-chatbot'));
        if ($site) {
            $query->whereHas('ownership', fn ($q) => $q->where('website_id', $site->id));
        } elseif ($organization->websites()->exists()) {
            throw ValidationException::withMessages(['website' => 'Select a website to use its product subscription.']);
        }
        // Promote already settled future coverage even if the scheduler was delayed.
        $organization->subscriptions()->where('access_kind', 'paid')->whereIn('status', ['active', 'past_due'])
            ->where('period_end', '<=', now())->pluck('id')->each(fn ($id) => app(Renewals::class)->reconcile($id));
        $matches = $query->limit(2)->get();
        $subscription = $matches->count() === 1 ? $matches->first() : null;
        if (! $subscription) {
            throw ValidationException::withMessages(['subscription' => 'An active AI Assistant subscription is required.']);
        }

        return $subscription;
    }

    public function forBot(Organization $organization, string $botId): Subscription
    {
        $bot = $organization->chatbots()->whereKey($botId)->firstOrFail();
        if ($bot->requires_admin_approval && ! $bot->admin_approved_at) {
            throw ValidationException::withMessages(['chatbot' => 'Administrative approval is required before activating this AI Assistant.']);
        }

        return $this->active($organization, app(ProductWebsite::class)->botWebsite($organization, $botId));
    }

    public function activate(Organization $organization, User $actor): Subscription
    {
        Gate::forUser($actor)->authorize('platform.subscriptions.manage');

        app(Purchases::class)->complimentary($actor, $organization, $this->standard(), 'Explicit legacy administrative complimentary grant');

        return $organization->subscriptions()->where('product_id', $this->standard()->product_id)->latest()->firstOrFail();
    }

    public function cancel(Organization $organization, User $actor): void
    {
        Gate::forUser($actor)->authorize('subscriptions', $organization);
        DB::transaction(function () use ($organization, $actor): void {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $ownership = app(ProductAccess::class)->ownership($organization, $this->standard()->product_id);
            $subscription = $organization->subscriptions()->where('organization_product_id', $ownership->id)->firstOrFail();
            app(Billing::class)->settings($organization, $actor, $subscription->id, 'cancel');
            Audit::record($actor, $organization, 'subscription.cancelled', $subscription->id);
        }, 3);
    }
}
