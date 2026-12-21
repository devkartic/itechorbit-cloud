<?php

namespace App\AI\Rag;

use App\AI\Ingestion\IndexIdentity;
use App\Domain\Entitlements\ServingAllowance;
use App\Domain\Websites\WebsiteClaims;
use App\Models\Chatbot;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Services\Subscriptions;
use Illuminate\Validation\ValidationException;

final readonly class ChatbotReadiness
{
    public function __construct(private Subscriptions $subscriptions) {}

    /** @return array{ai_configured:bool,subscription_active:bool,widget_included:bool,website_verified:bool,knowledge:array{total:int,ready:int}|null,can_publish:bool} */
    public function inspect(Organization $tenant, Chatbot $bot, bool $includeKnowledge = true): array
    {
        $configured = false;
        $identity = null;
        try {
            $identity = IndexIdentity::configured();
            $configured = trim((string) config('ai.chat_model')) !== '';
        } catch (ValidationException) {
            // Configuration readiness is deliberately separate from service health.
        }
        $active = $widget = false;
        $servingNotice = null;
        try {
            $subscription = $this->subscriptions->forBot($tenant, $bot->id);
            app(ServingAllowance::class)->assertWithinLimit($tenant, $bot->id);
            $active = true;
            $widget = (bool) $subscription->limits['widget'];
        } catch (ValidationException $error) {
            $servingNotice = collect($error->errors())->flatten()->first();
        }
        $site = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
        $verified = (bool) app(WebsiteClaims::class)->current($site);
        $sources = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)->where('kind', 'website');
        $policy = app(WebsiteKnowledge::class);
        $total = (clone $sources)->count();
        $enabled = $sources->where('enabled', true)->whereNotNull('active_revision_id')->limit(201)->get();
        $revisions = KnowledgeRevision::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)
            ->whereIn('id', $enabled->pluck('active_revision_id'))->where('status', 'ready')->get()->keyBy('id');
        $ready = 0;
        foreach ($enabled as $source) {
            $revision = $revisions->get($source->active_revision_id);
            if ($identity && $revision && $revision->source_id === $source->id
                && $identity->fingerprint($revision->content_hash) === $revision->fingerprint
                && $policy->contains($verified ? $site : null, $source)) {
                $ready++;
            }
        }
        $knowledge = ['total' => $total, 'ready' => $enabled->count() > 200 ? 0 : $ready];

        return ['ai_configured' => $configured, 'subscription_active' => $active, 'serving_notice' => $servingNotice, 'widget_included' => $widget,
            'website_verified' => $verified, 'knowledge' => $includeKnowledge ? $knowledge : null,
            'can_publish' => $configured && $active && $widget && $verified && $knowledge['ready'] > 0];
    }
}
