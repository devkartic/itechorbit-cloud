<?php

namespace App\AI\Rag;

use App\Domain\Websites\WebsiteClaims;
use App\Models\Chatbot;
use App\Models\Organization;
use App\Models\WidgetSession;
use App\Services\Access;
use App\Services\Subscriptions;
use Illuminate\Validation\ValidationException;

final readonly class WidgetAccess
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function assertPublished(Organization $tenant, string $botId, string $origin): Chatbot
    {
        $bot = $tenant->chatbots()->whereKey($botId)->where('status', 'published')->firstOrFail();
        try {
            $subscription = $this->subscriptions->forBot($tenant, $botId);
            app(Access::class)->requireRuntime($tenant, 'chatbots.use', $bot->website_id);
        } catch (ValidationException) {
            throw new CompletionError('widget_unavailable', 'This assistant is currently unavailable. Please try again later.', 403);
        }
        $bot = $tenant->chatbots()->whereKey($botId)->where('status', 'published')->firstOrFail();
        $site = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
        if (! $subscription->limits['widget'] || ! app(WebsiteClaims::class)->current($site)
            || ! hash_equals($site->origin, $origin)) {
            throw new CompletionError('widget_unavailable', 'This widget is not available for this website.', 403);
        }

        return $bot;
    }

    public function authorize(Organization $tenant, string $botId, string $sessionId): void
    {
        $session = WidgetSession::where('organization_id', $tenant->id)->where('chatbot_id', $botId)->whereKey($sessionId)->where('expires_at', '>', now())->first();
        if (! $session) {
            throw new CompletionError('invalid_widget_session', 'This widget session expired. Reload the widget.', 401);
        }
        $this->assertPublished($tenant, $botId, $session->origin);
    }
}
