<?php

namespace App\AI\Rag;

use App\Services\ProductWebsite;
use App\Services\WorkspaceContext;
use Illuminate\Http\Request;

final readonly class OrganizationAssistant
{
    public function __construct(private WorkspaceContext $context, private PreviewAccess $access, private ChatbotReadiness $readiness) {}

    /** @return array<string,mixed> */
    public function configuration(Request $request): array
    {
        $result = ['enabled' => (bool) config('cloud.site_assistant_enabled'), 'organization' => null, 'chatbot' => null,
            'canChat' => false, 'setupUrl' => '/organizations', 'notice' => 'Select an organization to chat using its own website.'];
        if (! $request->user() || ! $result['enabled']) {
            return $result;
        }
        $org = $this->context->resolve($request)['current'];
        if (! $org) {
            return $result;
        }
        $result['organization'] = $org->only('id', 'name');
        $result['setupUrl'] = '/organizations/'.$org->id.'/overview';
        $site = app(ProductWebsite::class)->selected($org);
        if (! $site) {
            $result['setupUrl'] = '/organizations/'.$org->id.'/products/ai-assistant';
            $result['notice'] = 'Choose a website in AI Assistant to use its own knowledge and subscription.';

            return $result;
        }
        $result['setupUrl'] = '/organizations/'.$org->id.'/products/ai-assistant?product_website='.$site->id;
        if (! $this->access->allows($request->user(), $org)) {
            $result['notice'] = 'Your role or subscription does not currently allow private website answers for this organization.';

            return $result;
        }
        $bots = $org->chatbots()->where('website_id', $site->id);
        $selected = $request->route('chatbot');
        $bot = $selected ? $bots->whereKey($selected)->first() : $bots->orderByRaw("CASE WHEN status = 'published' THEN 0 ELSE 1 END")->orderBy('id')->first();
        if (! $bot) {
            $result['setupUrl'] = '/organizations/'.$org->id.'/products/ai-assistant?product_website='.$site->id;
            $result['notice'] = 'Create this website’s AI Assistant and verify ownership to start chatting.';

            return $result;
        }
        $result['chatbot'] = [...$bot->only('id', 'welcome_message'), 'name' => $bot->displayName(), 'website_name' => $site->name, 'website_origin' => $site->origin];
        $result['setupUrl'] = '/organizations/'.$org->id.'/chatbots/'.$bot->id;
        $state = $this->readiness->inspect($org, $bot);
        $result['canChat'] = $state['ai_configured'] && $state['subscription_active'] && $state['website_verified'] && ($state['knowledge']['ready'] ?? 0) > 0;
        $result['notice'] = $result['canChat'] ? 'Answers use only this organization’s verified website. Each question is independent.'
            : 'Verify this organization’s website and index its pages in the AI Assistant studio. AI must be configured by the platform.';

        return $result;
    }
}
