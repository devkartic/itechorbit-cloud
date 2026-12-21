<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UsageController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('api.organization');
        $subscription = $request->attributes->get('api.subscription');
        abort_unless($organization instanceof Organization && $subscription instanceof Subscription, 401);
        $period = $organization->usagePeriods()->where('subscription_id', $subscription->id)
            ->where('subscription_period_id', $subscription->current_period_id)->firstOrFail();

        return response()->json(['object' => 'usage', 'organization_id' => $organization->id, 'website_id' => $subscription->ownership?->website_id,
            'period' => ['starts_at' => $period->starts_at, 'ends_at' => $period->ends_at],
            'responses' => ['used' => $period->used, 'reserved' => $period->reserved, 'limit' => (int) $subscription->limits['monthly_responses']],
            'limits' => $subscription->limits]);
    }
}
