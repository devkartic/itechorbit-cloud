<?php

namespace App\AI\Ingestion;

use App\AI\Crawling\WebsiteCrawlPolicy;
use App\Models\ApiKey;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\User;
use App\Services\Access;
use App\Services\Audit;
use App\Services\ProductWebsite;
use App\Services\Subscriptions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class ManualKnowledge
{
    public function __construct(private Subscriptions $subscriptions, private TextChunker $chunker) {}

    /** @param array<string, mixed> $input */
    public function save(Organization $tenant, User|ApiKey $actor, string $chatbotId, array $input, ?string $sourceId = null): KnowledgeSource
    {
        return DB::transaction(function () use ($tenant, $actor, $chatbotId, $input, $sourceId): KnowledgeSource {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $this->authorize($tenant, $actor, $sourceId === null ? 'knowledge.create' : 'knowledge.update', $chatbotId);
            $chatbot = $tenant->chatbots()->whereKey($chatbotId)->firstOrFail();
            $source = $sourceId === null ? null : KnowledgeSource::where('organization_id', $tenant->id)
                ->where('chatbot_id', $chatbot->id)->whereKey($sourceId)->firstOrFail();
            $data = Validator::make($input, ['title' => 'required|string|max:120', 'kind' => 'required|in:text,faq',
                'body' => 'required_if:kind,text|nullable|string|max:8000', 'question' => 'required_if:kind,faq|nullable|string|max:500',
                'answer' => 'required_if:kind,faq|nullable|string|max:7000'])->validate();
            $title = trim($data['title']);
            $body = $data['kind'] === 'faq' ? 'Question: '.trim($data['question'])."\nAnswer: ".trim($data['answer']) : trim($data['body']);
            if ($title === '' || ! mb_check_encoding($title, 'UTF-8') || mb_strlen($body) > 8000 || ! mb_check_encoding($body, 'UTF-8')) {
                throw ValidationException::withMessages(['body' => 'A title and bounded UTF-8 knowledge text are required.']);
            }
            try {
                $this->chunker->split($body);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['body' => 'Knowledge must contain bounded, valid text.']);
            }
            $subscription = $this->subscriptions->forBot($tenant, $chatbotId);
            // Manual text/FAQ entries each consume one indexed-page slot, for enabled entries.
            if ($source === null && KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)->where('enabled', true)->sum('indexed_units') >= $subscription->limits['indexed_pages']) {
                throw ValidationException::withMessages(['knowledge' => 'Knowledge source allowance reached.']);
            }
            $source ??= new KnowledgeSource(['organization_id' => $tenant->id, 'chatbot_id' => $chatbot->id]);
            $source->fill(['title' => $title, 'kind' => $data['kind'], 'body' => $body,
                'content_hash' => hash('sha256', $title."\n".$data['kind']."\n".$body)]);
            $source->save();
            Audit::record($actor instanceof User ? $actor : null, $tenant, 'knowledge.saved', $source->id);

            return $source;
        }, 3);
    }

    public function setEnabled(Organization $tenant, User|ApiKey $actor, string $chatbotId, string $sourceId, bool $enabled): void
    {
        DB::transaction(function () use ($tenant, $actor, $chatbotId, $sourceId, $enabled): void {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $this->authorize($tenant, $actor, 'knowledge.update', $chatbotId);
            $source = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)->whereKey($sourceId)->firstOrFail();
            if ($enabled && $source->kind === 'website') {
                $site = $tenant->websites()->findOrFail(app(ProductWebsite::class)->botWebsite($tenant, $chatbotId));
                if (! app(WebsiteCrawlPolicy::class)->allows($site, (string) $source->canonical_url)) {
                    throw ValidationException::withMessages(['knowledge' => 'Remove the website crawl exclusion before enabling this page.']);
                }
            }
            if ($enabled) {
                $this->subscriptions->forBot($tenant, $chatbotId);
            }
            if ($enabled && ! $source->enabled) {
                $subscription = $this->subscriptions->forBot($tenant, $chatbotId);
                if (KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)->where('enabled', true)->sum('indexed_units') + $source->indexed_units > $subscription->limits['indexed_pages']) {
                    throw ValidationException::withMessages(['knowledge' => 'Indexed-page allowance reached.']);
                }
            }
            $source->update(['enabled' => $enabled]);
            if ($source->kind === 'website') {
                app(WithdrawWebsiteKnowledge::class)->invalidate($tenant, [$source->id], ! $enabled);
            }
            Audit::record($actor instanceof User ? $actor : null, $tenant, $enabled ? 'knowledge.enabled' : 'knowledge.disabled', $source->id);
        }, 3);
    }

    public function sync(Organization $tenant, User|ApiKey $actor, string $chatbotId, string $sourceId): KnowledgeRevision
    {
        return DB::transaction(function () use ($tenant, $actor, $chatbotId, $sourceId): KnowledgeRevision {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $this->authorize($tenant, $actor, 'knowledge.sync', $chatbotId);

            return app(KnowledgeRevisionQueue::class)->enqueue($tenant, $chatbotId, $sourceId);
        }, 3);
    }

    private function authorize(Organization $tenant, User|ApiKey $actor, string $permission, string $chatbotId): void
    {
        $websiteId = app(ProductWebsite::class)->botWebsite($tenant, $chatbotId);
        app(Access::class)->requireRuntime($tenant, $permission, $websiteId);
        if ($actor instanceof User) {
            if (! app(Access::class)->organization($actor, $tenant, $permission, $websiteId)) {
                throw new AuthorizationException('Organization permission required.');
            }

            return;
        }
        $key = $tenant->apiKeys()->whereKey($actor->id)->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (! $key || ($key->website_id && $key->website_id !== $websiteId) || (! $key->website_id && $tenant->websites()->count() > 1) || ! in_array('knowledge:write', $key->scopes, true)
            || ! $this->subscriptions->forBot($tenant, $chatbotId)->limits['api_access']) {
            throw new AuthorizationException('A current knowledge management key is required.');
        }
    }
}
