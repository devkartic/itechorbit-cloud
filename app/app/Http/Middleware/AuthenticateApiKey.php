<?php

namespace App\Http\Middleware;

use App\Domain\Websites\WebsiteClaims;
use App\Models\ApiKey;
use App\Models\Organization;
use App\Services\Access;
use App\Services\ProductWebsite;
use App\Services\Subscriptions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $scope = 'usage:read'): Response
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^itoc_[a-f0-9]{64}$/D', $token)) {
            return response()->json(['error' => ['code' => 'invalid_api_key', 'message' => 'A valid bearer API key is required.']], 401);
        }
        $key = ApiKey::where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (! $key) {
            return response()->json(['error' => ['code' => 'invalid_api_key', 'message' => 'A valid bearer API key is required.']], 401);
        }
        if (! in_array($scope, $key->scopes, true)) {
            return response()->json(['error' => ['code' => 'insufficient_scope', 'message' => 'The key does not have the required access scope.']], 403);
        }
        $organization = Organization::findOrFail($key->organization_id);
        $websiteId = $key->website_id;
        if (! $websiteId && $organization->websites()->count() > 1) {
            return response()->json(['error' => ['code' => 'website_key_required', 'message' => 'Create a website-specific API key.']], 403);
        }
        $botId = $request->input('chatbot_id');
        if (is_string($botId)) {
            $bot = $organization->chatbots()->whereKey($botId)->firstOrFail();
            if ($websiteId && $websiteId !== $bot->website_id) {
                return response()->json(['error' => ['code' => 'website_key_mismatch', 'message' => 'This key belongs to another website.']], 403);
            }
            $websiteId = $bot->website_id;
        }
        $ability = match ($scope) {
            'chat:write' => 'chatbots.use', 'knowledge:read' => 'knowledge.view', 'knowledge:write' => str_contains($request->path(), 'sync') ? 'knowledge.sync' : 'knowledge.create', default => 'subscriptions.view'
        };
        if (! app(Access::class)->runtime($organization, $ability, $websiteId)) {
            return response()->json(['error' => ['code' => 'organization_access_disabled', 'message' => 'This organization module is unavailable.']], 403);
        }
        try {
            $subscription = app(Subscriptions::class)->active($organization, $websiteId);
        } catch (ValidationException) {
            return response()->json(['error' => ['code' => 'subscription_required', 'message' => 'An active subscription is required.']], 403);
        }
        $site = app(ProductWebsite::class)->selected($organization, $websiteId);
        if (! $site || ! app(WebsiteClaims::class)->current($site)) {
            return response()->json(['error' => ['code' => 'website_claim_required', 'message' => 'A current verified website claim is required.']], 403);
        }
        if (! $subscription->limits['api_access']) {
            return response()->json(['error' => ['code' => 'api_access_disabled', 'message' => 'API access is disabled for this subscription.']], 403);
        }
        foreach (['api-key:'.$key->id => 60, 'api-organization:'.$organization->id => 120] as $bucket => $limit) {
            // Compare the incremented count so concurrent requests cannot share the last slot.
            if (RateLimiter::hit($bucket, 60) > $limit) {
                return response()->json(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Too many API requests.']], 429)
                    ->header('Retry-After', (string) RateLimiter::availableIn($bucket));
            }
        }
        // Bound writes on busy keys while retaining an approximate activity timestamp.
        ApiKey::whereKey($key->id)
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', now()->subMinute()))
            ->update(['last_used_at' => now()]);
        // Never accept organization/user context from client headers or query parameters.
        $request->attributes->set('api.organization', $organization);
        $request->attributes->set('api.subscription', $subscription);
        $request->attributes->set('api.key', $key);

        return $next($request);
    }
}
