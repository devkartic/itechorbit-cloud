<?php

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Chatbot;
use App\Models\ChatCompletion;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\UsagePeriod;
use App\Models\Website;
use Illuminate\Validation\ValidationException;

/** Request-local website selection; never trusts a website outside the organization. */
final class ProductWebsite
{
    public function selected(Organization $org, ?string $explicit = null): ?Website
    {
        $request = request();
        // Resource routes determine their own website, never a mutable session.
        if ($explicit === null && (string) $request->route('organization') === (string) $org->id) {
            $bot = $request->route('chatbot');
            if (is_string($bot)) {
                $record = $org->chatbots()->whereKey($bot)->firstOrFail();

                return $org->websites()->whereKey($record->website_id)->firstOrFail();
            }
            $site = $request->route('website');
            if (is_string($site)) {
                return $org->websites()->whereKey($site)->firstOrFail();
            }
        }
        if ($explicit === null && (string) $request->route('organization') === (string) $org->id) {
            $resource = $request->route('resource');
            $record = $request->route('record');
            $models = ['websites' => Website::class, 'chatbots' => Chatbot::class, 'knowledge' => KnowledgeSource::class, 'conversations' => ChatCompletion::class, 'keys' => ApiKey::class, 'usage' => UsagePeriod::class];
            if (is_string($resource) && is_string($record) && isset($models[$resource])) {
                $item = $models[$resource]::where('organization_id', $org->id)->whereKey($record)->firstOrFail();
                $siteId = match ($resource) {
                    'websites' => $item->id,
                    'chatbots', 'keys' => $item->website_id,
                    'knowledge', 'conversations' => $this->botWebsite($org, $item->chatbot_id),
                    'usage' => $org->subscriptions()->whereKey($item->subscription_id)->firstOrFail()->ownership?->website_id,
                };
                if ($siteId) {
                    return $org->websites()->whereKey($siteId)->firstOrFail();
                }
            }
            if ($request->query('chatbot_id')) {
                return $org->websites()->whereKey($this->botWebsite($org, (string) $request->query('chatbot_id')))->firstOrFail();
            }
        }
        $id = $explicit ?? $request->route('productWebsite') ?? $request->query('product_website') ?? ((string) $request->route('organization') === (string) $org->id ? $request->input('website_id') : null);
        if ($id !== null && (! is_string($id) || $id === '')) {
            throw ValidationException::withMessages(['website' => 'Choose a valid website.']);
        }
        if ($id !== null) {
            return $org->websites()->whereKey($id)->firstOrFail();
        }
        $sites = $org->websites()->limit(2)->get();

        return $sites->count() === 1 ? $sites->first() : null;
    }

    /** @return array<string,mixed>|null */
    public function state(Organization $org): ?array
    {
        $user = request()->user();
        if (! $user || ! collect(['websites.view', 'chatbots.view', 'subscriptions.view'])->contains(fn ($permission) => app(Access::class)->organization($user, $org, $permission))) {
            return null;
        }
        $selected = $this->selected($org);

        return ['name' => 'AI Assistant', 'code' => 'ai-chatbot', 'base' => '/organizations/'.$org->id.'/products/ai-assistant',
            'websites' => $org->websites()->orderBy('name')->get(['id', 'name', 'origin']),
            'current' => $selected?->only('id', 'name', 'origin')];
    }

    public function botWebsite(Organization $org, string $botId): string
    {
        return (string) $org->chatbots()->whereKey($botId)->firstOrFail()->website_id;
    }
}
